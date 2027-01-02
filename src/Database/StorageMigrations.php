<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use Config\Migrations;
use RuntimeException;

/**
 * @internal Runs and inspects the package migrations on one source connection.
 */
final readonly class StorageMigrations
{
    public const string NAMESPACE = 'Maniaba\Translatable';

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    public function __construct(private BaseConnection $db)
    {
    }

    /**
     * Apply the missing package migrations. The migration history is kept in this connection's database.
     */
    public function migrate(): void
    {
        $runner = $this->runner();
        $runner->setSilent(false);

        // Without a group filter the history covers every group that migrated this database.
        if (! $runner->latest()) {
            throw new RuntimeException(lang('Migrations.generalFault'));
        }
    }

    /**
     * The package migrations missing from this database, by class name, without creating the history table.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        $expected = [];

        foreach ($this->runner()->findMigrations() as $migration) {
            $expected[$migration->class] = true;
        }

        $table = config(Migrations::class)->table;
        if ($this->db->tableExists($table)) {
            $applied = $this->db->table($table)->select('class')->where('namespace', self::NAMESPACE)->get()->getResultArray();

            foreach ($applied as $row) {
                unset($expected[$row['class']]);
            }
        }

        return array_keys($expected);
    }

    private function runner(): MigrationRunner
    {
        return (new MigrationRunner(config(Migrations::class), $this->db))->setNamespace(self::NAMESPACE);
    }
}
