<?php

namespace App\Plugins\ListaInteligentePlugin\Libraries;

use App\Plugins\ListaInteligentePlugin\ListaInteligentePlugin;
use Config\Database;
use Throwable;

/**
 * The queue of items waiting to be sent, and the one rule that sends it.
 *
 * Saving or deleting an item only writes its id here (one small insert), so the
 * save never waits for the network. The queue is sent in the background by
 * process(): at most once per minute, and after a failure it waits 5 minutes
 * before trying again. Items saved again while a send is in flight stay queued.
 */
class Cola
{
    public const TABLE         = 'listainteligente_cola';
    public const EVERY_SECONDS = 60;
    public const RETRY_SECONDS = 300;
    /** Items per send; a bigger queue drains over the following minutes. */
    public const BATCH = 2000;

    private const LOCK = 'listainteligente_cola';

    /**
     * Queues these items (saved or deleted: process() tells which). Never throws,
     * so it can never break an item save.
     *
     * @param int[] $itemIds
     */
    public static function add(array $itemIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if ($ids === []) {
            return;
        }

        try {
            $db    = Database::connect();
            $table = $db->prefixTable(self::TABLE);
            $now   = self::microtime();
            $rows  = implode(',', array_map(static fn (int $id): string => "({$id}, {$now})", $ids));
            $db->query("INSERT INTO {$table} (item_id, queued) VALUES {$rows} ON DUPLICATE KEY UPDATE queued = VALUES(queued)");
        } catch (Throwable $e) {
            log_message('error', 'Lista Inteligente: could not queue items: ' . $e->getMessage());
        }
    }

    public static function pending(): int
    {
        try {
            return Database::connect()->table(self::TABLE)->countAllResults();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Sends the queue if it is due. Returns what happened, for the status page:
     * 'off', 'empty', 'wait', 'busy', 'sent' or 'failed'.
     */
    public static function process(ListaInteligentePlugin $plugin): string
    {
        if (! $plugin->autoSyncOn()) {
            return 'off';
        }
        $now   = time();
        $state = $plugin->queueState();
        if ($now < $state['retry_at'] || $now - $state['last_send'] < self::EVERY_SECONDS) {
            return 'wait';
        }

        $db = Database::connect();
        // Two open OSPOS tabs can ask at the same moment: only one sends.
        if ((int) ($db->query('SELECT GET_LOCK(?, 0) AS got', [self::LOCK])->getRowArray()['got'] ?? 0) !== 1) {
            return 'busy';
        }

        try {
            $queued = $db->table(self::TABLE)->select('item_id, queued')
                ->orderBy('queued')->limit(self::BATCH)->get()->getResultArray();
            if ($queued === []) {
                return 'empty';
            }
            $ids = array_map('intval', array_column($queued, 'item_id'));

            $plugin->saveQueueState(['last_send' => $now]);
            $error = self::send($ids, $plugin->installationId());
            if ($error !== null) {
                $plugin->saveQueueState(['retry_at' => $now + self::RETRY_SECONDS, 'last_error' => $error]);

                return 'failed';
            }

            // Only what was sent: an item saved again meanwhile has a newer time.
            foreach ($queued as $row) {
                $db->table(self::TABLE)->where('item_id', (int) $row['item_id'])
                    ->where('queued <=', $row['queued'])->delete();
            }
            $plugin->saveQueueState(['retry_at' => 0, 'last_error' => '', 'last_ok' => $now]);

            return 'sent';
        } catch (Throwable $e) {
            $plugin->saveQueueState(['retry_at' => $now + self::RETRY_SECONDS, 'last_error' => $e->getMessage()]);
            log_message('error', 'Lista Inteligente: queue send failed: ' . $e->getMessage());

            return 'failed';
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }
    }

    /**
     * Sends prices of saved items and removals of deleted ones. Returns null when
     * the server answered (even if it ignored them, e.g. the store has not
     * published yet: they are not retried), or the error when it did not.
     */
    private static function send(array $ids, string $installationId): ?string
    {
        $calls = [
            '/articulos' => [Envio::PRICE_COLUMNS, Envio::items($ids)],
            '/bajas'     => [Envio::REMOVED_COLUMNS, Envio::removed($ids)],
        ];
        foreach ($calls as $path => [$columns, $rows]) {
            if ($rows === []) {
                continue;
            }
            $response = Envio::send($path, Envio::csv($columns, $rows), $installationId, 20);
            if (! array_key_exists('ok', $response)) {
                return (string) ($response['error'] ?? $response['motivo'] ?? 'no response');
            }
            if (empty($response['ok'])) {
                log_message('info', "Lista Inteligente: {$path} not applied: " . ($response['motivo'] ?? ''));
            }
        }

        return null;
    }

    /** Microseconds, so two saves in the same second still order correctly. */
    private static function microtime(): int
    {
        return (int) floor(microtime(true) * 1_000_000);
    }
}
