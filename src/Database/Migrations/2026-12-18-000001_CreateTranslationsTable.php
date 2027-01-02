<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Database\BaseMigration;
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Exceptions\StorageFailure;

final class CreateTranslationsTable extends BaseMigration
{
    public function up(): void
    {
        if ($this->db->getPlatform() !== 'MySQLi') {
            // PostgreSQL, SQL Server, SQLite and Oracle create the same layout through driver-specific DDL.
            $connection = $this->forge->getConnection();
            assert($connection instanceof BaseConnection);
            (new TranslationSchema($connection, $this->table))->create();

            return;
        }

        // MySQLi Forge accepts these fixed type declarations without a separate collation attribute.
        $identifier = ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'];
        $locale     = ['type' => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin'];

        $this->forge->addField([
            'id'               => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'db_connection'    => ['type' => 'VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
            'entity_type'      => $identifier,
            'entity_id'        => ['type' => 'DECIMAL', 'constraint' => '20,0', 'null' => true],
            'entity_id_string' => ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin', 'null' => true],
            'locale'           => $locale,
            'field_name'       => $identifier,
            'translated_value' => ['type' => 'LONGTEXT'],
            'source_locale'    => $locale,
            'source_hash'      => ['type' => 'CHAR(64) CHARACTER SET ascii COLLATE ascii_bin'],
            'version'          => ['type' => 'CHAR(32) CHARACTER SET ascii COLLATE ascii_bin'],
            'created_at'       => ['type' => 'DATETIME', 'constraint' => 6],
            'updated_at'       => ['type' => 'DATETIME', 'constraint' => 6],
        ]);
        $this->forge->addField('CHECK ((entity_id IS NULL) <> (entity_id_string IS NULL))');
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'], 'uq_translation');
        $this->forge->addUniqueKey(['db_connection', 'entity_type', 'entity_id_string', 'locale', 'field_name'], 'uq_translation_string');
        $this->forge->addKey(['db_connection', 'entity_type', 'locale', 'entity_id'], false, false, 'ix_translation_dataset');
        $this->forge->addKey(['db_connection', 'entity_type', 'locale', 'entity_id_string'], false, false, 'ix_translation_dataset_string');

        if (! $this->forge->createTable($this->table, false, [
            'ENGINE'                => 'InnoDB',
            'DEFAULT CHARACTER SET' => 'utf8mb4',
            'COLLATE'               => self::MYSQL_TEXT_COLLATION,
        ])) {
            throw StorageFailure::because('storageFailure');
        }
    }

    public function down(): void
    {
        $this->forge->dropTable($this->table, true);
    }
}
