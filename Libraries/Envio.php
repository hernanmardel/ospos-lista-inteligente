<?php

namespace App\Plugins\ListaInteligentePlugin\Libraries;

use Config\Database;
use Config\Services;
use Throwable;

/**
 * Everything that reads items and talks to Lista Inteligente, in one place.
 * Read-only on the OSPOS items.
 */
class Envio
{
    /** Fixed: the plugin never sends data anywhere else. */
    public const SERVER = 'https://compra-inteligente.duckdns.org/carga/api/ospos';

    /** CSV columns of an item price row and of a removed item row. */
    public const PRICE_COLUMNS   = ['codigo', 'nombre', 'precio', 'id'];
    public const REMOVED_COLUMNS = ['codigo', 'nombre', 'id'];

    /**
     * Lista Inteligente compares against Argentine supermarkets only: available
     * when OSPOS is set to currency ARS or an America/Argentina timezone.
     */
    public static function available(): bool
    {
        $rows = Database::connect()->table('app_config')
            ->whereIn('key', ['currency_code', 'timezone'])
            ->get()->getResultArray();
        $config = array_column($rows, 'value', 'key');

        return strtoupper(trim($config['currency_code'] ?? '')) === 'ARS'
            || str_starts_with($config['timezone'] ?? '', 'America/Argentina');
    }

    /**
     * Active items, with or without barcode: barcode ('' for items sold loose or
     * without one), name, FINAL retail price (what the customer pays) and the
     * OSPOS item id, which identifies items without a barcode. If "Tax Included"
     * is off, Retail Price excludes taxes and OSPOS adds them at checkout, so the
     * item's taxes are added here too.
     *
     * @param int[]|null $itemIds Only these items (null = all).
     */
    public static function items(?array $itemIds = null): array
    {
        $items = self::read($itemIds, false);
        if ($items === []) {
            return [];
        }

        $db          = Database::connect();
        $taxIncluded = (bool) ($db->table('app_config')->where('key', 'tax_included')->get()->getRowArray()['value'] ?? 0);
        $taxes       = [];
        if (! $taxIncluded) {
            $rows = $db->table('items_taxes')
                ->select('item_id, SUM(percent) AS total')
                ->whereIn('item_id', array_column($items, 'item_id'))
                ->groupBy('item_id')
                ->get()->getResultArray();
            foreach ($rows as $row) {
                $taxes[(int) $row['item_id']] = (float) $row['total'];
            }
        }

        $result = [];
        foreach ($items as $item) {
            $price    = (float) $item['unit_price'] * (1 + ($taxes[(int) $item['item_id']] ?? 0) / 100);
            $result[] = [
                trim((string) $item['item_number']),
                $item['name'],
                number_format($price, 2, '.', ''),
                (string) $item['item_id'],
            ];
        }

        return $result;
    }

    /**
     * Deleted items among these ids: barcode, name and item id, so the store's
     * published price is removed (an item without a barcode is known by its
     * name). OSPOS only marks items as deleted, so they are still there.
     *
     * @param int[] $itemIds
     */
    public static function removed(array $itemIds): array
    {
        return array_map(
            static fn (array $item): array => [trim((string) $item['item_number']), $item['name'], (string) $item['item_id']],
            self::read($itemIds, true)
        );
    }

    /** How many active items there are, and how many of them have a barcode. */
    public static function counts(): array
    {
        $row = Database::connect()->table('items')
            ->select("COUNT(*) AS total, SUM(item_number IS NOT NULL AND TRIM(item_number) <> '') AS barcode")
            ->where('deleted', 0)
            ->get()->getRowArray();

        return ['total' => (int) ($row['total'] ?? 0), 'barcode' => (int) ($row['barcode'] ?? 0)];
    }

    /** The one query on items: the given ids (null = all), active or deleted. */
    private static function read(?array $itemIds, bool $deleted): array
    {
        if ($itemIds === []) {
            return [];
        }
        $builder = Database::connect()->table('items')
            ->select('item_id, item_number, name, unit_price')
            ->where('deleted', $deleted ? 1 : 0);
        if ($itemIds !== null) {
            $builder->whereIn('item_id', array_map('intval', $itemIds));
        }

        return $builder->get()->getResultArray();
    }

    public static function csv(array $columns, array $rows): string
    {
        $file = fopen('php://temp', 'r+');
        fputcsv($file, $columns);
        foreach ($rows as $row) {
            fputcsv($file, $row);
        }
        rewind($file);
        $data = stream_get_contents($file);
        fclose($file);

        return $data;
    }

    /**
     * Posts a CSV to Lista Inteligente. Returns the decoded JSON response, or
     * ['error' => ...] when the server cannot be reached or does not answer
     * with JSON (so callers can tell "not sent" from "sent and answered").
     */
    public static function send(string $path, string $csv, string $installationId, int $timeout = 120): array
    {
        try {
            $response = Services::curlrequest(['timeout' => $timeout, 'connect_timeout' => 10, 'http_errors' => false])
                ->post(self::SERVER . $path . '?origen=ospos&nombre=articulos.csv', [
                    'body'    => $csv,
                    'headers' => [
                        'Content-Type'  => 'text/csv',
                        'X-Instalacion' => $installationId,
                    ],
                ]);
            $json = json_decode((string) $response->getBody(), true);

            return is_array($json) ? $json : ['error' => lang('ListaInteligentePlugin.cannot_connect')];
        } catch (Throwable $e) {
            log_message('error', 'Lista Inteligente: ' . $e->getMessage());

            return ['error' => lang('ListaInteligentePlugin.cannot_connect')];
        }
    }
}
