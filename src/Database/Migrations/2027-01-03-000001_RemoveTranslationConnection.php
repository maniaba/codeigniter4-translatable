<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database\Migrations;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Maniaba\Translatable\Database\BaseMigration;
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Exceptions\StorageFailure;

/**
 * Removes db_connection from a 2.x table, because each source connection now holds its own translation table.
 * A table created by the current CreateTranslationsTable has no such column and is left unchanged.
 */
final class RemoveTranslationConnection extends BaseMigration
{
    public function up(): void
    {
        $schema = $this->schema();
        // New identity keys without the column would merge records of different connections.
        if ($schema->hasConnection() && $schema->holdsSeveralConnections()) {
            throw StorageFailure::because('storageConnectionSplit', [$this->connection()->prefixTable($this->table)]);
        }

        $schema->removeConnection();
    }

    public function down(): void
    {
        $this->schema()->restoreConnection($this->connectionName());
    }

    private function schema(): TranslationSchema
    {
        return new TranslationSchema($this->connection(), $this->table);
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
        foreach (get_object_vars(config(Database::class)) as $name => $group) {
            if (is_array($group) && isset($group['DBDriver']) && Database::connect($name) === $this->db) {
                return $name;
            }
        }

        throw StorageFailure::because('storageConnectionName', [$this->connection()->prefixTable($this->table)]);
    }
}
