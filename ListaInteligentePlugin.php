<?php

namespace App\Plugins\ListaInteligentePlugin;

use App\Libraries\Plugins\BasePlugin;
use App\Models\PluginMigrationModel;
use App\Plugins\ListaInteligentePlugin\Libraries\Cola;
use App\Plugins\ListaInteligentePlugin\Libraries\Envio;
use CodeIgniter\Events\Events;
use Config\Database;

/**
 * Lista Inteligente (https://www.listainteligente.com.ar) compares a store's
 * prices with the supermarkets of its province (Argentina's official price
 * program, Precios Claros / SEPA) and lets the store publish them in the app.
 *
 * Only for stores in Argentina (currency ARS or an America/Argentina timezone).
 * Sends ONLY barcode, item name, final retail price and item id of active items
 * (and barcode, name and id of deleted ones), and only after the user's explicit
 * consent. No costs, stock, customers or sales.
 *
 * Copyright (c) 2026 Hernán Arroyo — support is provided by the plugin author,
 * not by opensourcepos.
 */
class ListaInteligentePlugin extends BasePlugin
{
    /** Allowlist for saveSettings(): a crafted form post cannot write other keys. */
    private const EDITABLE_SETTINGS = ['auto_sync'];

    /** Automatic-update bookkeeping (see Libraries/Cola.php), kept in one setting. */
    private const QUEUE_STATE = ['last_send' => 0, 'retry_at' => 0, 'last_ok' => 0, 'last_error' => ''];

    public function getPluginId(): string
    {
        return 'listainteligente';
    }

    public function getPluginName(): string
    {
        return 'Lista Inteligente';
    }

    public function getPluginDescription(): string
    {
        return lang('ListaInteligentePlugin.description');
    }

    public function getVersion(): string
    {
        return '1.1.0';
    }

    public function registerEvents(): void
    {
        Events::on('item_saved', [$this, 'onItemsChanged']);
        Events::on('item_deleted', [$this, 'onItemsChanged']);
        Events::on('view:module_icon_listainteligente', [$this, 'injectModuleIcon']);
        // The item form is open whenever someone edits items, also for employees
        // without access to the plugin's page: it keeps the queue moving.
        Events::on('view:item_form_dialog_buttons', [$this, 'injectQueueTimer']);
    }

    public function install(): bool
    {
        $this->log('info', 'Installing Lista Inteligente plugin');

        // A random id for this OSPOS install. It is linked to the store the first
        // time the owner signs in from the comparison page, so later uploads and
        // automatic updates need no API key.
        if ($this->getSetting('installation_id', '') === '') {
            $this->setSetting('installation_id', bin2hex(random_bytes(16)));
        }
        $this->setSetting('consent', $this->getSetting('consent', '0'));
        $this->setSetting('auto_sync', $this->getSetting('auto_sync', '0'));

        // Top menu and Office: on every page its icon also runs the queue timer.
        $this->registerModule('listainteligente', 150, 'both');

        return true;
    }

    public function uninstall(): bool
    {
        Database::forge()->dropTable(Cola::TABLE, true);
        (new PluginMigrationModel())->setVersion($this->getPluginId(), 0);

        return true;
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    public function getSettings(): array
    {
        return [
            'auto_sync' => $this->getSetting('auto_sync', '0'),
            'consent'   => $this->getSetting('consent', '0'),
        ];
    }

    public function getConfigViewData(): array
    {
        return ['available' => Envio::available()];
    }

    public function saveSettings(array $settings): bool
    {
        $normalized = [];
        foreach (self::EDITABLE_SETTINGS as $key) {
            $normalized[$key] = empty($settings[$key]) ? '0' : '1';
        }

        return parent::saveSettings($normalized);
    }

    public function installationId(): string
    {
        return (string) $this->getSetting('installation_id', '');
    }

    public function hasConsent(): bool
    {
        return $this->getSetting('consent', '0') === '1';
    }

    public function giveConsent(): void
    {
        $this->setSetting('consent', '1');
    }

    /** Automatic updates apply: turned on, with consent, in Argentina. */
    public function autoSyncOn(): bool
    {
        return $this->getSetting('auto_sync', '0') === '1' && $this->hasConsent() && Envio::available();
    }

    public function queueState(): array
    {
        $saved = json_decode((string) $this->getSetting('queue_state', ''), true);

        return array_merge(self::QUEUE_STATE, is_array($saved) ? array_intersect_key($saved, self::QUEUE_STATE) : []);
    }

    public function saveQueueState(array $changes): void
    {
        $this->setSetting('queue_state', array_merge($this->queueState(), array_intersect_key($changes, self::QUEUE_STATE)));
    }

    public function injectModuleIcon(): void
    {
        echo $this->renderView('module_icon');
        $this->injectQueueTimer();
    }

    /**
     * Once per page: a timer in the browser that asks OSPOS to send the queue
     * every minute, in the background, so nobody waits for it.
     */
    public function injectQueueTimer(): void
    {
        static $done = false;
        if ($done || $this->getSetting('auto_sync', '0') !== '1') {
            return;
        }
        $done = true;
        echo $this->renderView('queue_timer');
    }

    /**
     * Keeps published prices up to date: items saved (form or CSV import) or
     * deleted are only queued here, so the save never waits; Cola sends them in
     * the background. The server ignores them until this OSPOS is linked to a
     * store. Never blocks or breaks the save.
     */
    public function onItemsChanged(array $itemIds, array $pluginData = [], array $context = []): void
    {
        if ($this->autoSyncOn()) {
            Cola::add($itemIds);
        }
    }
}
