<?php

declare(strict_types=1);

namespace App\Plugins\ListaInteligentePlugin\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;

/**
 * Queue of items waiting to be sent (see Libraries/Cola.php): one row per item,
 * with the time it was last queued. Dropped by ListaInteligentePlugin::uninstall();
 * `down()` is never called by the PluginManager, so it is not defined.
 */
class CreateColaTable
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Forge $forge,
    ) {
    }

    public function up(): void
    {
        $this->forge->addField([
            'item_id' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
            // Microseconds since the epoch.
            'queued'  => ['type' => 'BIGINT', 'unsigned' => true],
        ]);
        $this->forge->addKey('item_id', true);
        $this->forge->addKey('queued');
        $this->forge->createTable('listainteligente_cola', true);
    }
}
