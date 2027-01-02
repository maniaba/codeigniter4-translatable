<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\I18n\Time;
use Config\Migrations;
use Maniaba\Translatable\Database\Migrations\CreateTranslationsTable;
use Maniaba\Translatable\Database\Migrations\RemoveTranslationConnection;
use Maniaba\Translatable\Exceptions\StorageFailure;

/**
 * @internal Runs and inspects the package migrations on one source connection.
 *
 * The history is kept in that connection's database under the source's logical group name. Before 3.0 the package
 * migration could also be run with `spark migrate -g`, which creates the table in that group's database but records
 * the history in the default database. The history is therefore reconciled with the physical table first.
 */
final readonly class StorageMigrations
{
    public const string NAMESPACE = 'Maniaba\Translatable';
    private const string CREATE   = CreateTranslationsTable::class;
    private const string REMOVE   = RemoveTranslationConnection::class;

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    public function __construct(private BaseConnection $db, private string $group)
    {
    }

    /**
     * Apply the missing package migrations and confirm that none remain.
     */
    public function migrate(): void
    {
        // Reject an existing table with another layout before the history or the table changes.
        $this->assertColumns();
        $runner = $this->runner();
        $runner->setSilent(false);
        $this->reconcile($runner);

        if (! $runner->latest($this->group)) {
            throw StorageFailure::because('storageFailure');
        }

        // latest() also reports success when another process holds the migration lock.
        $pending = $this->pending();
        if ($pending !== []) {
            throw StorageFailure::because('storageIncomplete', [$this->group, $this->db->getDatabase(), implode(', ', $pending)]);
        }

        $this->assertColumns();
    }

    private function assertColumns(): void
    {
        $missing = $this->missingColumns();
        if ($missing !== []) {
            throw StorageFailure::because('storageColumns', [$this->group, $this->db->getDatabase(), implode(', ', $missing)]);
        }
    }

    /**
     * Package columns absent from an existing table. A missing table is reported by pending() instead.
     *
     * @return list<string>
     */
    public function missingColumns(): array
    {
        $table = config('Translatable')->table;
        if (! $this->db->tableExists($this->db->DBPrefix . $table, false)) {
            return [];
        }

        return (new TranslationSchema($this->db, $table))->missingColumns();
    }

    /**
     * The package migrations missing from this database, by class name. Nothing is written.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        [$add, $stale] = $this->differences();
        $applied       = $stale ? [] : array_fill_keys($this->history(), true);
        $pending       = [];

        foreach ($this->migrations() as $migration) {
            if (! isset($applied[$migration->class]) && ! in_array($migration->class, $add, true)) {
                $pending[] = $migration->class;
            }
        }

        return $pending;
    }

    /**
     * Record the migrations that the physical table already reflects, and drop history for a table that is absent.
     */
    private function reconcile(MigrationRunner $runner): void
    {
        [$add, $stale] = $this->differences();
        if ($add === [] && ! $stale) {
            return;
        }

        $runner->ensureTable();
        $table = config(Migrations::class)->table;
        if ($stale && $this->db->table($table)->where(['namespace' => self::NAMESPACE, 'group' => $this->group])->delete() === false) {
            throw StorageFailure::because('storageFailure');
        }

        $batch = $runner->getLastBatch() + 1;

        foreach ($this->migrations() as $migration) {
            if (in_array($migration->class, $add, true) && ! $this->db->table($table)->insert([
                'version'   => $migration->version,
                'class'     => $migration->class,
                'group'     => $this->group,
                'namespace' => self::NAMESPACE,
                'time'      => Time::now()->getTimestamp(),
                'batch'     => $batch,
            ])) {
                throw StorageFailure::because('storageFailure');
            }
        }
    }

    /**
     * Migrations to record because the table already reflects them, and whether the recorded history is stale.
     *
     * @return array{list<string>, bool}
     */
    private function differences(): array
    {
        $history = $this->history();
        $table   = $this->db->DBPrefix . config('Translatable')->table;

        // An uncached lookup matches the literal name, so it needs the connection prefix.
        if (! $this->db->tableExists($table, false)) {
            return [[], in_array(self::CREATE, $history, true)];
        }

        $this->db->resetDataCache();
        $add = in_array(self::CREATE, $history, true) ? [] : [self::CREATE];
        if (! in_array('db_connection', $this->db->getFieldNames(config('Translatable')->table), true) && ! in_array(self::REMOVE, $history, true)) {
            $add[] = self::REMOVE;
        }

        return [$add, false];
    }

    /**
     * Package migrations recorded in this database for the source's group, without creating the history table.
     *
     * @return list<string>
     */
    private function history(): array
    {
        $table = config(Migrations::class)->table;
        if (! $this->db->tableExists($this->db->DBPrefix . $table, false)) {
            return [];
        }

        $rows = $this->db->table($table)->select('class')->where(['namespace' => self::NAMESPACE, 'group' => $this->group])->get();
        if ($rows === false) {
            throw StorageFailure::because('storageFailure');
        }

        return array_column($rows->getResultArray(), 'class');
    }

    /**
     * @return list<object{version: string, class: string}>
     */
    private function migrations(): array
    {
        /** @var list<object{version: string, class: string}> */
        return array_values($this->runner()->findMigrations());
    }

    private function runner(): MigrationRunner
    {
        return (new MigrationRunner(config(Migrations::class), $this->db))->setNamespace(self::NAMESPACE)->setGroup($this->group);
    }
}
