<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Maniaba\Translatable\Database\BaseMigration;
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Exceptions\StorageFailure;

/**
 * Removes db_connection, because each source connection now holds its own translation table.
 */
final class RemoveTranslationConnection extends BaseMigration
{
    private const array KEYS = [
        'uq_translation'                => ['UNIQUE KEY', 'entity_id', true],
        'uq_translation_string'         => ['UNIQUE KEY', 'entity_id_string', true],
        'ix_translation_dataset'        => ['KEY', 'entity_id', false],
        'ix_translation_dataset_string' => ['KEY', 'entity_id_string', false],
    ];

    public function up(): void
    {
        $table = $this->connection()->prefixTable($this->table);
        // Both ends of the leading key column differ when the table holds rows for several connections. The check reads
        // two index entries and stops before any change.
        $rows = $this->db->table($this->table)->select('MIN(db_connection) AS first, MAX(db_connection) AS last', false)->get();
        if ($rows === false) {
            throw StorageFailure::because('storageFailure');
        }
        $bounds = array_change_key_case((array) $rows->getRowArray());
        if (($bounds['first'] ?? null) !== ($bounds['last'] ?? null)) {
            throw StorageFailure::because('storageConnectionSplit', [$table]);
        }

        if ($this->db->getPlatform() !== 'MySQLi') {
            (new TranslationSchema($this->connection(), $this->table))->removeConnection();

            return;
        }

        // One online ALTER rebuilds the table once instead of once per key.
        $this->alter(['DROP COLUMN `db_connection`'], false);
    }

    public function down(): void
    {
        $name = $this->connectionName();
        if ($this->db->getPlatform() !== 'MySQLi') {
            (new TranslationSchema($this->connection(), $this->table))->restoreConnection($name);

            return;
        }

        $this->run(
            'ALTER TABLE ' . $this->connection()->escapeIdentifiers($this->connection()->prefixTable($this->table))
            . " ADD COLUMN `db_connection` VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' AFTER `id`",
        );
        if ($this->db->table($this->table)->set('db_connection', $name)->update() === false) {
            throw StorageFailure::because('storageFailure');
        }
        $this->alter(['ALTER COLUMN `db_connection` DROP DEFAULT'], true);
    }

    /**
     * Rebuild the identity keys with or without the leading db_connection column.
     *
     * @param list<string> $change
     */
    private function alter(array $change, bool $withConnection): void
    {
        $clauses = [];

        foreach (array_keys(self::KEYS) as $name) {
            $clauses[] = "DROP INDEX `{$name}`";
        }
        $clauses = [...$clauses, ...$change];
        $prefix  = $withConnection ? '`db_connection`, ' : '';

        foreach (self::KEYS as $name => [$type, $idColumn, $identity]) {
            $columns   = $identity ? "`entity_type`, `{$idColumn}`, `locale`, `field_name`" : "`entity_type`, `locale`, `{$idColumn}`";
            $clauses[] = "ADD {$type} `{$name}` ({$prefix}{$columns})";
        }

        $this->run(
            'ALTER TABLE ' . $this->connection()->escapeIdentifiers($this->connection()->prefixTable($this->table)) . ' '
            . implode(', ', $clauses) . ', ALGORITHM=INPLACE, LOCK=NONE',
        );
    }

    /**
     * With DBDebug disabled CI4 returns false instead of throwing, so CI4 must not record an incomplete change.
     */
    private function run(string $sql): void
    {
        if ($this->db->query($sql) === false) {
            throw StorageFailure::because('storageFailure');
        }
    }

    /**
     * @return BaseConnection<mixed, mixed>
     */
    private function connection(): BaseConnection
    {
        return $this->forge->getConnection();
    }

    /**
     * The configured group whose shared connection runs this rollback, stored as the 2.x source connection.
     */
    private function connectionName(): string
    {
        $config = config(Database::class);

        foreach (get_object_vars($config) as $name => $group) {
            if (is_array($group) && isset($group['DBDriver']) && Database::connect($name) === $this->db) {
                return $name;
            }
        }

        throw StorageFailure::because('storageConnectionName', [$this->connection()->prefixTable($this->table)]);
    }
}
