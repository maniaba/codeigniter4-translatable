<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use Config\Database;
use Maniaba\Translatable\Exceptions\StorageFailure;

final class CreateTranslationsTable extends Migration
{
    private readonly string $table;

    /**
     * @param Forge<BaseConnection<mixed, mixed>>|null $forge
     */
    public function __construct(?Forge $forge = null)
    {
        $config        = config('Translatable');
        $this->table   = $config->tableName();
        $this->DBGroup = $config->DBGroup ?? config(Database::class)->defaultGroup;

        parent::__construct($forge);
    }

    public function up(): void
    {
        if ($this->db->getPlatform() !== 'MySQLi') {
            throw StorageFailure::because('storageDriver');
        }

        // MySQLi Forge accepts these fixed type declarations without a separate collation attribute.
        $identifier = ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'];
        $locale     = ['type' => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin'];

        $this->forge->addField([
            'id'               => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'db_connection'    => ['type' => 'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
            'entity_type'      => $identifier,
            'entity_id'        => $identifier,
            'locale'           => $locale,
            'field_name'       => $identifier,
            'translated_value' => ['type' => 'LONGTEXT'],
            'source_locale'    => $locale,
            'source_hash'      => ['type' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin'],
            'created_at'       => ['type' => 'DATETIME', 'constraint' => 6],
            'updated_at'       => ['type' => 'DATETIME', 'constraint' => 6],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'], 'uq_translation');
        $this->forge->addKey(['db_connection', 'entity_type', 'locale', 'entity_id'], false, false, 'ix_translation_dataset');

        if (! $this->forge->createTable($this->table, false, [
            'ENGINE'                => 'InnoDB',
            'DEFAULT CHARACTER SET' => 'utf8mb4',
            'COLLATE'               => 'utf8mb4_unicode_ci',
        ])) {
            throw StorageFailure::because('storageFailure');
        }
    }

    public function down(): void
    {
        $this->forge->dropTable($this->table, true);
    }
}
