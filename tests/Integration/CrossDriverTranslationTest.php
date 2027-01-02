<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Query;
use CodeIgniter\Events\Events;
use CodeIgniter\Model;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Filters\CITestStreamFilter;
use Config\Database;
use Config\Migrations;
use Config\Services;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Database\Migrations\RemoveTranslationConnection;
use Maniaba\Translatable\Database\StorageMigrations;
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Enums\FilterDriverEnum;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Events\TranslationDeleted;
use Maniaba\Translatable\Events\TranslationSaved;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\BatchTranslationFailed;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\TranslationVersionConflict;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\Tests\Support\Article;
use Maniaba\Translatable\Tests\Support\DriverFixtureTrait;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\LimitedStore;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;
use Maniaba\Translatable\TranslationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Model, transaction, event, dataset and batch behavior on the driver of the CI4 tests group.
 *
 * @internal
 */
#[Group('drivers')]
final class CrossDriverTranslationTest extends CIUnitTestCase
{
    use DriverFixtureTrait;

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testModelWritesCommitAndRollBackWithTheirOriginal(string $driver): void
    {
        [$db, $service, $model] = $this->boot($driver);
        $reference              = $service->reference($model, 1);
        $saved                  = [];
        $onSaved                = static function (TranslationSaved $event) use (&$saved): void {
            $saved[] = $event->fieldsByLocale;
        };
        Events::on(TranslationSaved::name(), $onSaved);

        try {
            $this->assertTrue($model->withTranslations('de', ['title' => 'Erster'])->update(1, ['title' => 'Prvi novi']));
            $this->assertSame([['de' => ['title']]], $saved);
            $this->assertSame(['Prvi novi', 'Erster'], [$this->original($db, 1), $service->find($reference, 'de', 'title')?->translated_value]);

            // A caller-owned transaction keeps both writes pending and publishes no event.
            $this->assertTrue($db->transBegin());
            $this->assertTrue($model->withTranslations('en', ['title' => 'First'])->update(1, ['title' => 'Nacrt']));
            $this->assertTrue($db->transRollback());
            $this->assertCount(1, $saved);
            $this->assertSame('Prvi novi', $this->original($db, 1));
            $this->assertNull($service->find($reference, 'en', 'title'));

            // A failed translation write rolls the original back with it.
            $table    = $db->prefixTable('translations');
            $listener = static function (Query $query) use ($table): void {
                $sql = ltrim($query->getQuery());
                if (str_contains($sql, $table) && preg_match('/\A(?:INSERT|MERGE)\b/i', $sql) === 1) {
                    throw new DatabaseException('Simulated failure after the translation write.');
                }
            };
            Events::on('DBQuery', $listener);

            try {
                $model->withTranslations('de', ['title' => 'Verworfen'])->update(1, ['title' => 'Fehler']);
                $this->fail('The storage failure was hidden.');
            } catch (StorageFailure) {
                $this->assertSame(0, $db->transDepth);
            } finally {
                Events::removeListener('DBQuery', $listener);
            }
            $this->assertSame(['Prvi novi', 'Erster'], [$this->original($db, 1), $service->find($reference, 'de', 'title')?->translated_value]);
            $this->assertCount(1, $saved);

            // An entity edited in a target locale stores a translation and keeps its original.
            $article        = $model->find(1);
            $article->title = 'Zweiter';
            $this->assertTrue($model->saveLocalized($article, 'de'));
            $this->assertSame(['Prvi novi', 'Zweiter'], [$this->original($db, 1), $model->find(1)->translated('title', 'de')]);
        } finally {
            Events::removeListener(TranslationSaved::name(), $onSaved);
        }
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testDatasetsApplyFallbackStalenessAndRefresh(string $driver): void
    {
        [$db, $service, $model] = $this->boot($driver);
        $reference              = $service->reference($model, 1);
        $service->put($reference, 'de', 'title', 'Titel');

        $dataset = $service->dataset($model, $model->asArray()->whereIn('source_id', [1, 2])->orderBy('source_id')->findAll());
        $this->assertSame(['Titel', 'Drugi'], array_column($dataset->localized('de-CH'), 'title'));
        $coverage = $dataset->coverage($reference, 'title', 'de-CH');
        $this->assertSame([TranslationStatusEnum::Missing, 'de'], [$coverage->status, $coverage->displayLocale]);

        $service->put($reference, 'de', 'title', 'Neuer Titel');
        $this->assertSame('Titel', $dataset->localized('de')[0]['title']);
        $dataset->refresh('de');
        $this->assertSame('Neuer Titel', $dataset->localized('de')[0]['title']);

        // A changed original makes the stored translation stale, so the fallback policy shows the original.
        $this->assertTrue($db->table('probe_num')->where('source_id', 1)->update(['title' => 'Prvi izmijenjen']));
        $entity = $model->find(1);
        $this->assertSame(TranslationStatusEnum::Stale, $entity->translationCoverage('title', 'de')->status);
        // The original passes through the entity getter, which upper-cases it.
        $this->assertSame('PRVI IZMIJENJEN', $entity->translated('title', 'de'));
        $this->assertNull($entity->getTranslation('title', 'de'));
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testAWriteIsPreparedFromTheStoredRowsOfADataset(string $driver): void
    {
        [$db, $service, $model, $config] = $this->boot($driver);
        $config->batchSize               = 2;

        foreach ([1, 2, 3] as $id) {
            $service->put($service->reference($model, $id), 'en', 'title', "Title {$id}");
        }
        // The original of record 2 changes, so its translation is stale and no longer displayed.
        $this->assertTrue($db->table('probe_num')->where('source_id', 2)->update(['title' => 'Drugi novi']));

        $requested = 0;
        $onRequest = static function () use (&$requested): void {
            $requested++;
        };
        $table   = $db->prefixTable('translations');
        $selects = 0;
        $onQuery = static function (Query $query) use (&$selects, $table): void {
            if (str_contains($query->getQuery(), $table) && preg_match('/\A\s*SELECT\b/i', $query->getQuery()) === 1) {
                $selects++;
            }
        };
        Events::on(TranslationsRequested::name(), $onRequest);
        Events::on('DBQuery', $onQuery);

        try {
            // An editor cleared record 2 and changed records 1 and 3. The stored rows give the removals and guards.
            $rows    = $model->asArray()->orderBy('source_id')->findAll();
            $dataset = $service->dataset($model, $rows);
            $cleared = [2 => true];
            $remove  = [];
            $guards  = [];

            foreach ($rows as $row) {
                $id     = (int) $row['source_id'];
                $stored = $dataset->stored($service->reference($model, $id), 'title', 'en');
                $this->assertNotNull($stored);
                $fresh = hash_equals(TranslationService::sourceHash('bs', $row['title']), $stored->source_hash);
                $this->assertSame($id !== 2, $fresh);
                if (isset($cleared[$id])) {
                    $remove[$id] = ['title'];
                }
                $guards[$id]['title'] = $stored->version;
            }
            // Three records in chunks of two need two translation reads and no read per record.
            $this->assertSame(2, $selects);
        } finally {
            Events::removeListener('DBQuery', $onQuery);
        }

        try {
            // A bound entity offers the same read, and reports neither the stale row nor, after the removal, the missing one.
            $this->assertSame($guards[2]['title'], $model->find(2)->storedTranslation('title', 'en')?->version);
            $this->assertSame([2 => ['title']], $service->deleteBatch($model, 'en', $remove, array_intersect_key($guards, $remove)));
            $this->assertNull($model->find(2)->storedTranslation('title', 'en'));

            $values = [1 => ['title' => 'Title 1 edited'], 3 => ['title' => 'Title 3 edited']];
            // Oracle cannot update the matched version in CI4's MERGE, so its batch update runs without the guard.
            $versions = FilterDriverEnum::supportsVersionedBatchUpdate($driver) ? array_intersect_key($guards, $values) : [];
            $service->putBatch($model, 'en', $values, expectedVersions: $versions);
            $entity = $model->find(1);
            $this->assertSame('Title 1 edited', $entity->storedTranslation('title', 'en')?->translated_value);
            $this->assertNull($entity->storedTranslation('title', 'bs'));

            $this->assertSame(0, $requested);
            $this->assertSame(0, $service->flushRequestedTranslations());
        } finally {
            Events::removeListener(TranslationsRequested::name(), $onRequest);
        }

        $this->assertNull($service->find($service->reference($model, 2), 'en', 'title'));
        $this->assertSame('Title 3 edited', $service->find($service->reference($model, 3), 'en', 'title')?->translated_value);
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testBatchDeletionChecksVersionsAndRollsBack(string $driver): void
    {
        [, $service, $model] = $this->boot($driver);
        $versions            = [];

        foreach ([1, 2, 3] as $id) {
            $versions[$id] = $service->put($service->reference($model, $id), 'en', 'title', "Title {$id}")->version;
        }
        $deleted  = [];
        $onDelete = static function (TranslationDeleted $event) use (&$deleted): void {
            $deleted[] = $event->reference->entityId;
        };
        Events::on(TranslationDeleted::name(), $onDelete);

        try {
            try {
                $service->deleteBatch($model, 'en', [1 => ['title'], 2 => ['title']], [2 => ['title' => str_repeat('0', 32)]]);
                $this->fail('A stale version guard removed translations.');
            } catch (BatchTranslationFailed $e) {
                $this->assertSame(['2', TranslationVersionConflict::class], [$e->entityId, $e->getPrevious()::class]);
            }
            $this->assertSame([], $deleted);
            $this->assertCount(3, array_filter([1, 2, 3], static fn (int $id): bool => $service->find($service->reference($model, $id), 'en', 'title') !== null));

            $this->assertSame([1 => ['title'], 2 => ['title']], $service->deleteBatch($model, 'en', [1 => ['title'], 2 => ['title']], [2 => ['title' => $versions[2]]]));
            $this->assertSame(['1', '2'], $deleted);
            $this->assertSame('Title 3', $service->find($service->reference($model, 3), 'en', 'title')?->translated_value);
        } finally {
            Events::removeListener(TranslationDeleted::name(), $onDelete);
        }
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testAnEditAfterTheReadIsNeverOverwrittenOrRemoved(string $driver): void
    {
        [$db, $service, $model, $config] = $this->boot($driver);
        $reference                       = $service->reference($model, 1);
        $before                          = $service->put($reference, 'en', 'title', 'Before');

        // Another session edits the row after the batch read it. An in-memory SQLite database has no second session,
        // so there the edit happens before the batch with the version captured earlier.
        $edit = static function () use ($db, $config, $before, $driver): void {
            $other                   = new TranslationRepository(new TranslationModel($driver === 'SQLite3' ? $db : Database::connect('indexedFilters', false), $config));
            $draft                   = clone $before;
            $draft->translated_value = 'Concurrent';
            $other->updateIfVersion($draft, $before->version);
        };
        $table    = $db->prefixTable('translations');
        $edited   = false;
        $listener = static function (Query $query) use (&$edited, $edit, $table): void {
            if (! $edited && str_contains($query->getQuery(), $table) && preg_match('/\A\s*SELECT\b/i', $query->getQuery()) === 1) {
                $edited = true;
                $edit();
            }
        };
        if ($driver === 'SQLite3') {
            $edit();
        } else {
            Events::on('DBQuery', $listener);
        }

        try {
            foreach (['deletion' => static fn () => $service->deleteBatch($model, 'en', [1 => ['title']], [1 => ['title' => $before->version]]),
                'update'         => static fn () => $service->putBatch($model, 'en', [1 => ['title' => 'Batch']], expectedVersions: [1 => ['title' => $before->version]]),
            ] as $path => $write) {
                try {
                    $write();
                    $this->fail("The {$path} ignored the later edit.");
                } catch (BatchTranslationFailed $e) {
                    $this->assertInstanceOf(TranslationVersionConflict::class, $e->getPrevious(), $path);
                } catch (InvalidTranslation $e) {
                    // Oracle cannot update the matched version in the MERGE that CI4 compiles, as documented.
                    $this->assertSame(['update', lang('Translatable.batchVersionDriver', [$driver])], [$path, $e->getMessage()]);
                    $this->assertFalse(FilterDriverEnum::supportsVersionedBatchUpdate($driver));
                }
            }
        } finally {
            Events::removeListener('DBQuery', $listener);
        }

        $this->assertSame('Concurrent', $service->find($reference, 'en', 'title')?->translated_value);
        $this->assertSame(0, $db->transDepth);
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testValuesBeyondTheColumnLimitAreRejectedBeforeTheWrite(string $driver): void
    {
        [$db, $service, $model] = $this->boot($driver);
        // The package table, not the narrower fixture, defines the column limit.
        Database::forge($db)->dropTable('translations');
        (new StorageMigrations($db, 'indexedFilters'))->migrate();
        $reference = $service->reference($model, 1);
        // Multibyte text reaches the Oracle byte limit before its character count.
        $fits  = str_repeat('ž', TranslationSchema::ORACLE_VALUE_BYTES / 2);
        $large = $fits . 'a';

        $this->assertSame($fits, $service->put($reference, 'de', 'title', $fits)->translated_value);
        $this->assertSame($fits, $service->find($reference, 'de', 'title')?->translated_value);

        if (TranslationSchema::valueLimit($driver) === null) {
            $this->assertSame($large, $service->put($reference, 'de', 'title', $large)->translated_value);

            return;
        }

        foreach (['put'   => static fn () => $service->put($reference, 'de', 'title', $large),
            'model write' => static fn () => $model->withTranslations('de', ['title' => $large])->update(1, ['title' => 'Prvi novi']),
        ] as $path => $write) {
            try {
                $write();
                $this->fail("The {$path} accepted a value beyond the column limit.");
            } catch (InvalidTranslation $e) {
                $this->assertSame(lang('Translatable.storeValueLimit', ['title', (string) TranslationSchema::ORACLE_VALUE_BYTES]), $e->getMessage(), $path);
            }
        }
        $this->assertSame($fits, $service->find($reference, 'de', 'title')?->translated_value);
        $this->assertSame('Prvi', $this->original($db, 1));
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testLongTableNamesGetDistinctKeyNamesWithinTheLimit(string $driver): void
    {
        // A 62-byte ASCII name exceeds the MySQL and PostgreSQL limits once suffixed. The multibyte name has 62 bytes
        // but fewer characters, so MySQL and SQL Server keep the names that 3.0.0 created, while PostgreSQL shortens
        // them at a character boundary.
        [$db, , $model, $config] = $this->boot($driver);

        foreach (['x' => 1, 'č' => 2] as $character => $width) {
            $config->table = 'translations_' . str_repeat($character, intdiv(62 - strlen($db->DBPrefix) - strlen('translations_'), $width));
            Services::resetSingle('translatable');
            $service    = service('translatable');
            $migrations = new StorageMigrations($db, 'indexedFilters');
            $migrations->migrate();

            $table = $db->prefixTable($config->table);
            $keys  = $this->packageKeys($db, $config->table);
            // Oracle adds the index of its unique constraint over both ID columns.
            $this->assertCount($driver === 'OCI8' ? 5 : 4, array_unique($keys), $character);

            foreach ($keys as $key) {
                $this->assertTrue(mb_check_encoding($key, 'UTF-8'), $key);
                $this->assertTrue(TranslationSchema::identifierFits($driver, $key), $key);
                // A name within the limit is the 3.0.0 name, so existing tables keep theirs.
                $plain = $table . substr($key, strrpos($key, '_'));
                if (TranslationSchema::identifierFits($driver, $plain)) {
                    $this->assertSame($plain, $key);
                }
            }

            $reference = $service->reference($model, 1);
            $service->put($reference, 'de', 'title', 'Titel');
            $this->assertNull($service->putIfMissing($reference, 'de', 'title', 'Duplicate'));

            // The rollback starts from the names the table has and restores the same ones.
            require_once dirname(__DIR__, 2) . '/src/Database/Migrations/2027-01-03-000001_RemoveTranslationConnection.php';
            $removal = new RemoveTranslationConnection(Database::forge($db));
            $removal->down();
            $removal->up();
            $this->assertSame($keys, $this->packageKeys($db, $config->table), $character);
            $this->assertSame([], $migrations->pending());
            $this->assertSame('Titel', $service->find($reference, 'de', 'title')?->translated_value);
            Database::forge($db)->dropTable($config->table);
        }
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testTheTranslationStoreDefinesTheValueLimit(string $driver): void
    {
        [$db, , $model, $config] = $this->boot($driver);
        $native                  = new TranslationRepository(new TranslationModel($db, $config));

        // A store that holds 8 bytes, like an Oracle store behind a source on another driver.
        $limited = new TranslationService(new FixedRepositoryResolver(new LimitedStore($native, 8)), $config);
        Services::injectMock('translatable', $limited);
        $reference = $limited->reference($model, 1);

        try {
            $model->withTranslations('de', ['title' => 'Neunbytes'])->update(1, ['title' => 'Prvi novi']);
            $this->fail('The model write accepted a value beyond the store limit.');
        } catch (InvalidTranslation $e) {
            $this->assertSame(lang('Translatable.storeValueLimit', ['title', '8']), $e->getMessage());
        }
        // The value is rejected before the original is written.
        $this->assertSame('Prvi', $this->original($db, 1));
        $this->assertNull($limited->find($reference, 'de', 'title'));
        $this->assertSame('Achtbyte', $limited->put($reference, 'de', 'title', 'Achtbyte')->translated_value);

        // A store without a limit receives what maxValueBytes allows, whatever the source driver.
        $unlimited = new TranslationService(new FixedRepositoryResolver(new LimitedStore($native, null)), $config);
        $long      = str_repeat('a', TranslationSchema::ORACLE_VALUE_BYTES + 1);
        if ($driver !== 'OCI8') {
            $this->assertSame($long, $unlimited->put($reference, 'de', 'title', $long)->translated_value);

            return;
        }

        // The Oracle fixture column itself is narrower, so the store, not the service, rejects the value.
        $this->expectException(StorageFailure::class);
        $unlimited->put($reference, 'de', 'title', $long);
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testStorageCommandsRejectMissingPackageColumnsWithoutChanges(string $driver): void
    {
        [$db]  = $this->boot($driver);
        $forge = Database::forge($db);
        $base  = [
            'id'               => ['type' => 'INT', 'auto_increment' => true],
            'entity_type'      => ['type' => 'VARCHAR', 'constraint' => 128],
            'entity_id'        => ['type' => 'INT', 'null' => true],
            'entity_id_string' => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
            'locale'           => ['type' => 'VARCHAR', 'constraint' => 64],
            'field_name'       => ['type' => 'VARCHAR', 'constraint' => 128],
            'translated_value' => ['type' => 'VARCHAR', 'constraint' => 1000],
            'source_locale'    => ['type' => 'VARCHAR', 'constraint' => 64],
            'source_hash'      => ['type' => 'VARCHAR', 'constraint' => 64],
        ];
        $row = ['entity_type' => 'probe_num', 'entity_id' => 1, 'locale' => 'de', 'field_name' => 'title', 'translated_value' => 'Titel', 'source_locale' => 'bs', 'source_hash' => str_repeat('a', 64)];

        // An application-managed table without the version and timestamps, and a 2.x table that also keeps db_connection.
        foreach (['application' => false, '2.x' => true] as $layout => $legacy) {
            $forge->dropTable('translations', true);
            $forge->addField($legacy ? ['db_connection' => ['type' => 'VARCHAR', 'constraint' => 64]] + $base : $base);
            $forge->addPrimaryKey('id');
            $forge->addKey($legacy ? ['db_connection', 'entity_type', 'entity_id'] : ['entity_type', 'entity_id'], false, false, 'lookup');
            $this->assertTrue($forge->createTable('translations'), $layout);
            $this->assertTrue($db->table('translations')->insert(($legacy ? ['db_connection' => 'indexedFilters'] : []) + $row), $layout);
            $before = $this->tableState($db);

            $expected = lang('Translatable.storageColumns', ['indexedFilters', $db->getDatabase(), 'version, created_at, updated_at']);
            $this->assertSame([EXIT_ERROR, $expected], $this->spark('translatable:check-storage'), $layout);
            $this->assertSame([EXIT_ERROR, $expected], $this->spark('translatable:migrate'), $layout);
            // The rejected table keeps its columns, data, indexes and migration history.
            $this->assertSame($before, $this->tableState($db), $layout);
        }

        if ($driver !== 'Postgre') {
            return;
        }

        // PostgreSQL: a same-named table with every column in another schema, or a quoted "VERSION", is not the table.
        $schema = 'other_' . bin2hex(random_bytes(3));
        $other  = $db->escapeIdentifiers($schema) . '.' . $db->escapeIdentifiers($db->prefixTable('translations'));
        $db->query('CREATE SCHEMA ' . $db->escapeIdentifiers($schema));

        try {
            $db->query("CREATE TABLE {$other} (" . implode(', ', array_map(static fn (string $column): string => '"' . $column . '" TEXT', TranslationSchema::COLUMNS)) . ')');
            $db->query('ALTER TABLE ' . $db->escapeIdentifiers($db->prefixTable('translations')) . ' ADD COLUMN "VERSION" TEXT');
            $this->assertSame(['version', 'created_at', 'updated_at'], (new StorageMigrations($db, 'indexedFilters'))->missingColumns());
        } finally {
            $db->query('DROP SCHEMA ' . $db->escapeIdentifiers($schema) . ' CASCADE');
        }
    }

    #[DataProvider('provideDrivers')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testSparkCommandsAdoptCreateAndCheckTheTable(string $driver): void
    {
        [$db, $service, $model] = $this->boot($driver);
        $name                   = $db->getDatabase();

        // The application-managed fixture table already has the 3.0 layout and is adopted.
        $this->assertSame([EXIT_SUCCESS, lang('Translatable.storageCurrent', ['indexedFilters', $name])], $this->spark('translatable:check-storage'));
        $this->assertSame([EXIT_SUCCESS, lang('Translatable.storageMigrated', ['indexedFilters', $name])], $this->spark('translatable:migrate'));

        Database::forge($db)->dropTable('translations');
        [$status, $output] = $this->spark('translatable:check-storage');
        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString('CreateTranslationsTable', $output);

        $this->assertSame(EXIT_SUCCESS, $this->spark('translatable:migrate')[0]);
        $this->assertSame(EXIT_SUCCESS, $this->spark('translatable:check-storage')[0]);
        $service->put($service->reference($model, 2), 'de', 'title', 'Zweiter');
        $this->assertSame(['2'], array_map(strval(...), array_column($model->asArray()->whereTranslation('title', 'Zweiter', 'de')->findAll(), 'source_id')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDrivers(): iterable
    {
        // The CI4 tests group selects the driver through database.tests.*; its default is SQLite in memory.
        $driver = (new Database())->tests['DBDriver'];

        yield $driver => [$driver];
    }

    /**
     * @return array{BaseConnection<mixed, mixed>, TranslationService, CrossDriverNote, Translatable}
     */
    private function boot(string $driver): array
    {
        $config                   = $this->installDatabaseConfig($driver);
        $config->supportedLocales = ['de', 'de-CH', 'en'];
        $config->fallbackLocales  = ['de-CH' => ['de']];
        $db                       = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');
        $this->assertTrue($db->table('probe_num')->insertBatch([
            ['source_id' => 1, 'title' => 'Prvi'],
            ['source_id' => 2, 'title' => 'Drugi'],
            ['source_id' => 3, 'title' => 'Treci'],
        ]) === 3);

        return [$db, service('translatable'), new CrossDriverNote(), $config];
    }

    /**
     * Columns, rows, index names and package history of the translation table, to compare before and after a command.
     *
     * @param BaseConnection<mixed, mixed> $db
     *
     * @return array<string, mixed>
     */
    private function tableState(BaseConnection $db): array
    {
        $db->resetDataCache();
        $history = config(Migrations::class)->table;
        $indexes = array_keys($db->getIndexData('translations'));
        sort($indexes);

        return [
            'columns' => $db->getFieldNames('translations'),
            'rows'    => $db->table('translations')->orderBy('id')->get()->getResultArray(),
            'indexes' => $indexes,
            'history' => $db->tableExists($db->DBPrefix . $history, false)
                ? $db->table($history)->where('namespace', StorageMigrations::NAMESPACE)->countAllResults()
                : 0,
        ];
    }

    /**
     * The package key names on the table, without the primary key.
     *
     * @param BaseConnection<mixed, mixed> $db
     *
     * @return list<string>
     */
    private function packageKeys(BaseConnection $db, string $table): array
    {
        $db->resetDataCache();
        $keys = [];

        foreach ($db->getIndexData($table) as $name => $index) {
            if (! in_array('id', $index->fields, true)) {
                $keys[] = (string) $name;
            }
        }
        sort($keys);

        return $keys;
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function original(BaseConnection $db, int $id): string
    {
        return (string) $db->table('probe_num')->select('title')->where('source_id', $id)->get()->getRow()->title;
    }

    /**
     * @return array{int, string}
     */
    private function spark(string $command): array
    {
        CITestStreamFilter::registration();
        CITestStreamFilter::addOutputFilter();
        CITestStreamFilter::addErrorFilter();

        try {
            $status = service('commands')->run($command, [CrossDriverNote::class]);
            // The first line is the Spark banner. The last one is the command's message without CLI colors.
            $output = (string) preg_replace('/\e\[[0-9;]*m/', '', CITestStreamFilter::$buffer);
            $lines  = array_values(array_filter(array_map(trim(...), explode("\n", $output))));

            return [$status, (string) end($lines)];
        } finally {
            CITestStreamFilter::removeOutputFilter();
            CITestStreamFilter::removeErrorFilter();
        }
    }
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs')]
final class CrossDriverNote extends Model
{
    use UseTranslatableModelTrait;

    protected $DBGroup          = 'indexedFilters';
    protected $table            = 'probe_num';
    protected $primaryKey       = 'source_id';
    protected $useAutoIncrement = false;
    protected $returnType       = Article::class;
    protected $allowedFields    = ['title'];
}
