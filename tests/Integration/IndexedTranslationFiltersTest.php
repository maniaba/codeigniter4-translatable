<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Filters\CITestStreamFilter;
use Config\Database;
use Config\Migrations;
use Config\Services;
use InvalidArgumentException;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Database\Migrations\CreateTranslationsTable;
use Maniaba\Translatable\Database\Migrations\RemoveTranslationConnection;
use Maniaba\Translatable\Database\StorageMigrations;
use Maniaba\Translatable\Definition\EntityRegistry;
use Maniaba\Translatable\Enums\FilterDriverEnum;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Exceptions\BatchTranslationFailed;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\TranslationVersionConflict;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\IndexedNumberSource;
use Maniaba\Translatable\Tests\Support\IndexedTextSource;
use Maniaba\Translatable\TranslationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * @internal
 */
final class IndexedTranslationFiltersTest extends CIUnitTestCase
{
    private const string WRAPPED_IDENTITY = '/\b(?:LOWER|UPPER|CAST|CONVERT|REPLACE)\s*\(\s*[`"\[]?localized_\w+[`"\]]?\.[`"\[]?(?:entity_type|entity_id|entity_id_string|locale|field_name)\b/i';

    #[DataProvider('provideFiltersUseTheTypedIdentityIndexes')]
    public function testFiltersUseTheTypedIdentityIndexes(string $driver): void
    {
        $config = $this->installDatabaseConfig($driver);
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');

        $large = $driver === 'MySQLi' ? '18446744073709551615' : '9007199254740993';
        $near  = $driver === 'MySQLi' ? '18446744073709551614' : '9007199254740992';
        $value = 'Needle 100%_!';
        $cases = [
            [new IndexedNumberSource(), $large, $near, 'entity_id', 'ix_probe_num'],
            [new IndexedTextSource(), '00042', '42', 'entity_id_string', 'ix_probe_text'],
        ];

        $service    = service('translatable');
        $repository = new TranslationRepository(new TranslationModel(Database::connect('indexedFilters'), $config));
        $registry   = new EntityRegistry($config);

        foreach ($cases as [$model, $id, $otherId, $column]) {
            $table     = (string) $model->__get('table');
            $reference = $service->reference($model, $id);
            $other     = $service->reference($model, $otherId);
            $this->assertSame($column === 'entity_id' ? PrimaryKeyTypeEnum::Integer : PrimaryKeyTypeEnum::String, $reference->primaryKeyType);
            $db->table($table)->insertBatch([
                ['source_id' => $reference->idForQuery($driver), 'title' => 'Original'],
                ['source_id' => $other->idForQuery($driver), 'title' => 'Other original'],
            ]);
            $translation = $service->put($reference, 'de', 'title', $value);
            $this->assertSame($id, $translation->entity_id);
            $this->assertSame($translation->id, $service->put($reference, 'de', 'title', $value)->id);
            $this->assertSame($id, (string) $translation->toRawArray()[$column]);
            $this->assertNull($translation->toRawArray()[$column === 'entity_id' ? 'entity_id_string' : 'entity_id']);
            $service->put($other, 'de', 'title', 'Needle 100ab!');
            $this->assertSame($id, $service->find($reference, 'de', 'title')?->entity_id);
            $this->assertSame(
                $value,
                $service->dataset($model, [['source_id' => $id, 'title' => 'Original']])->localized('de')[0]['title'],
            );

            $this->seedOtherTranslations($db, $table, $column);
            $repository->checkIdSchema($registry->forModel($model)->filterSource());
        }

        // Collect statistics with both key types present in the shared table.
        $this->refreshStatistics($db);

        foreach ($cases as [$model, $id, $otherId, , $index]) {
            $table     = (string) $model->__get('table');
            $reference = $service->reference($model, $id);
            $other     = $service->reference($model, $otherId);
            $sourceIds = [$reference->idForQuery($driver), $other->idForQuery($driver)];
            $idField   = $table . '.source_id';
            $query     = $model->whereIn($idField, $sourceIds)->whereTranslation('title', $value, 'de');
            $sql       = $query->builder()->getCompiledSelect(false);
            $this->assertDoesNotMatchRegularExpression('/\b(?:CAST|COLLATE|UTL_RAW)\b/i', $sql);
            $this->assertStringContainsString($index, strtolower($this->explain($db, $sql)), $sql);
            $this->assertSame([$id], array_map(strval(...), array_column($query->asArray()->findAll(), 'source_id')));

            $query = $model->whereIn($idField, $sourceIds)->likeTranslation('title', '100%_!', locale: 'de');
            $sql   = $query->builder()->getCompiledSelect(false);
            $this->assertDoesNotMatchRegularExpression('/\b(?:CAST|COLLATE|UTL_RAW)\b/i', $sql);
            $this->assertStringContainsString($index, strtolower($this->explain($db, $sql)), $sql);
            $this->assertSame([$id], array_map(strval(...), array_column($query->asArray()->findAll(), 'source_id')));

            foreach (self::localizedPolicies($driver) as $policy) {
                $text = $this->localizedService($repository, $config, $policy)->localizedValue($model, 'title', 'de');
                // Functions may wrap the original or the source language, never an indexed identity column.
                $this->assertDoesNotMatchRegularExpression(self::WRAPPED_IDENTITY, (string) $text);
                $this->assertDoesNotMatchRegularExpression('/\b(?:ORDER BY|LIMIT|FETCH|TOP)\b/i', (string) $text);
                $query = $model->whereIn($idField, $sourceIds)->like($text, '100!%!_!!');
                $sql   = $query->builder()->getCompiledSelect(false);
                $this->assertStringContainsString($index, strtolower($this->explain($db, $sql)), $sql);
                if ($driver === 'MySQLi') {
                    $this->assertFullIdentityLookup($db, $sql);
                }
                $this->assertSame([$id], array_map(strval(...), array_column($query->asArray()->findAll(), 'source_id')), $policy);
            }

            $this->assertTrue($service->delete($reference, 'de', 'title'));
            // Oracle treats an empty string literal as NULL.
            $storedValue = $driver === 'OCI8' ? 'Stored title' : '';
            $service->put($other, 'de', 'title', $storedValue);
            $present = $model->whereIn($idField, $sourceIds)->whereHasTranslation('title', 'de')->asArray()->findAll();
            $missing = $model->whereIn($idField, $sourceIds)->whereMissingTranslation('title', 'de')->asArray()->findAll();
            $this->assertSame([$otherId], array_map(strval(...), array_column($present, 'source_id')));
            $this->assertSame([$id], array_map(strval(...), array_column($missing, 'source_id')));
            $this->assertNull($service->find($reference, 'de', 'title'));
            $this->assertSame($storedValue, $service->find($other, 'de', 'title')?->translated_value);
            $created = $service->putIfMissing($reference, 'de', 'title', 'Created');
            $this->assertSame('Created', $created?->translated_value);
            $this->assertNull($service->putIfMissing($reference, 'de', 'title', 'Overwrite'));
            $this->assertSame($created->version, $service->find($reference, 'de', 'title')?->version);
            $existing = $service->find($other, 'de', 'title');
            $edited   = $service->put($other, 'de', 'title', 'Edited', expectedVersion: $existing->version);
            $this->assertSame('Edited', $edited->translated_value);
            $this->assertNotSame($existing->version, $edited->version);
        }
    }

    #[DataProvider('provideFiltersUseTheTypedIdentityIndexes')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testLocalizedValueFingerprintMatchesSourceHash(string $driver): void
    {
        $config = $this->installDatabaseConfig($driver);
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');

        $model      = new IndexedNumberSource();
        $repository = new TranslationRepository(new TranslationModel(Database::connect('indexedFilters'), $config));
        $service    = $this->localizedService($repository, $config, 'fallback');
        // PostgreSQL text cannot contain NUL. The MySQL suite covers it separately.
        $original = "Čć 🏠 漢字\t\r\n\"a/b\" \x1F\v\f\u{2028}\u{2029}\\u2028 \\/ end";
        $db->table('probe_num')->insert(['source_id' => 7, 'title' => $original]);
        $reference = $service->reference($model, 7);
        $service->put($reference, 'de', 'title', 'Übersetzt');

        if (! in_array('fallback', self::localizedPolicies($driver), true)) {
            $this->expectException(InvalidTranslation::class);
            $this->expectExceptionMessage(lang('Translatable.localizedValueDriver', [$driver, 'fallback']));
        }

        $text = $service->localizedValue($model, 'title', 'de');
        $row  = $model->select($text->with("{$text} AS display_title"))->asArray()->find(7);
        $this->assertSame('Übersetzt', $row['display_title']);

        $db->table('probe_num')->where('source_id', 7)->update(['title' => $original . '.']);
        $row = $model->select($text->with("{$text} AS display_title"))->asArray()->find(7);
        // The SQL Server client does not round-trip every control character, so compare with the stored original.
        $this->assertSame($model->asArray()->find(7)['title'], $row['display_title']);
        $this->assertStringEndsWith('end.', $row['display_title']);
    }

    #[DataProvider('provideFiltersUseTheTypedIdentityIndexes')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testUpgradeReplacesOnlyVerifiedLegacySourceHashes(string $driver): void
    {
        $config            = $this->installDatabaseConfig($driver);
        $config->batchSize = 2;
        $db                = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');

        $model     = new IndexedNumberSource();
        $service   = service('translatable');
        $originals = [7 => 'Seven "a/b"', 8 => "Eight \u{2028}", 9 => 'Nine', 10 => 'Untranslated'];

        foreach ($originals as $id => $title) {
            $db->table('probe_num')->insert(['source_id' => $id, 'title' => $title]);
        }

        foreach ([7, 8, 9] as $id) {
            $service->put($service->reference($model, $id), 'de', 'title', "Titel {$id}");
            $service->put($service->reference($model, $id), 'en', 'title', "Title {$id}");
        }

        // Simulate 1.x storage: each row holds the v1 hash of the original it was translated from.
        foreach ([7, 8, 9] as $id) {
            $legacy = hash('sha256', json_encode(['v1', 'bs', $originals[$id]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $db->table('translations')->where('entity_id', $id)->update(['source_hash' => $legacy]);
        }
        $version = $service->find($service->reference($model, 7), 'de', 'title')?->version;
        $db->table('probe_num')->where('source_id', 9)->update(['title' => 'Nine changed']);
        $rows = static fn (): array => array_map(
            static fn (int $id): array => ['source_id' => $id, 'title' => (string) $db->table('probe_num')->where('source_id', $id)->get()->getRow()->title],
            array_keys($originals),
        );
        $this->assertSame(TranslationStatusEnum::Stale, $service->dataset($model, $rows())->coverage($service->reference($model, 7), 'title', 'de')->status);

        $this->assertSame(4, $service->upgradeSourceHashes($model));
        CITestStreamFilter::registration();
        CITestStreamFilter::addOutputFilter();

        try {
            command('translatable:upgrade-hashes ' . addslashes(IndexedNumberSource::class));
            $this->assertStringContainsString(lang('Translatable.sourceHashUpgradePass', [IndexedNumberSource::class, 0]), CITestStreamFilter::$buffer);
        } finally {
            CITestStreamFilter::removeOutputFilter();
        }

        $dataset = $service->dataset($model, $rows());

        foreach ([7 => TranslationStatusEnum::Current, 8 => TranslationStatusEnum::Current, 9 => TranslationStatusEnum::Stale] as $id => $status) {
            foreach (['de', 'en'] as $locale) {
                $this->assertSame($status, $dataset->coverage($service->reference($model, $id), 'title', $locale)->status, "{$id} {$locale}");
            }
        }
        $stored = $service->find($service->reference($model, 7), 'de', 'title');
        $this->assertSame(TranslationService::sourceHash('bs', $originals[7]), $stored?->source_hash);
        $this->assertSame($version, $stored->version);
    }

    #[DataProvider('provideFiltersUseTheTypedIdentityIndexes')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPutBatchWritesThroughTheTypedIdentityIndexes(string $driver): void
    {
        $config = $this->installDatabaseConfig($driver);
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');
        $service = service('translatable');

        foreach ([[new IndexedNumberSource(), ['7', '8', '9']], [new IndexedTextSource(), ['00042', '42', 'Ž']]] as [$model, $ids]) {
            $table = (string) $model->__get('table');

            foreach ($ids as $id) {
                $db->table($table)->insert(['source_id' => $service->reference($model, $id)->idForQuery($driver), 'title' => 'Original ' . $id]);
            }
            [$first, $second, $third] = $ids;

            $saved = $service->putBatch($model, 'de', [$second => ['title' => 'Zwei'], $first => ['title' => 'Eins']]);
            $this->assertSame('Eins', $saved[$first]['title']->translated_value);
            $this->assertSame($second, $saved[$second]['title']->entity_id);

            $version = $saved[$first]['title']->version;
            if (FilterDriverEnum::supportsVersionedBatchUpdate($driver)) {
                $updated = $service->putBatch($model, 'de', [$first => ['title' => 'Eins neu']], expectedVersions: [$first => ['title' => $version]]);
                $this->assertNotSame($version, $updated[$first]['title']->version);
                $this->assertSame('Eins neu', $service->find($service->reference($model, $first), 'de', 'title')?->translated_value);

                try {
                    $service->putBatch($model, 'de', [$first => ['title' => 'Late']], expectedVersions: [$first => ['title' => $version]]);
                    $this->fail('A stale version guard must reject the batch.');
                } catch (BatchTranslationFailed $failure) {
                    $this->assertInstanceOf(TranslationVersionConflict::class, $failure->getPrevious());
                }
            } else {
                try {
                    $service->putBatch($model, 'de', [$first => ['title' => 'Eins neu']], expectedVersions: [$first => ['title' => $version]]);
                    $this->fail('Version-guarded batch updates require a driver that can update the matched version.');
                } catch (InvalidTranslation $error) {
                    $this->assertSame(lang('Translatable.batchVersionDriver', [$driver]), $error->getMessage());
                }
                $this->assertSame($version, $service->find($service->reference($model, $first), 'de', 'title')?->version);
            }

            $created = $service->putBatch($model, 'de', [$third => ['title' => 'Drei']], expectedVersions: [$third => ['title' => null]]);
            $this->assertSame('Drei', $created[$third]['title']->translated_value);

            try {
                $service->putBatch($model, 'de', [$third => ['title' => 'Again']], expectedVersions: [$third => ['title' => null]]);
                $this->fail('A create-only guard must preserve the existing translation.');
            } catch (BatchTranslationFailed $failure) {
                $this->assertInstanceOf(TranslationVersionConflict::class, $failure->getPrevious());
            }
            $this->assertSame('Drei', $service->find($service->reference($model, $third), 'de', 'title')?->translated_value);

            // An existing identity fails the whole create-only batch, including the missing row.
            $service->putBatch($model, 'fr', [$second => ['title' => 'Deux']], expectedVersions: [$second => ['title' => null]]);

            try {
                $service->putBatch($model, 'fr', [$third => ['title' => 'Trois'], $second => ['title' => 'Encore']], expectedVersions: [$third => ['title' => null], $second => ['title' => null]]);
                $this->fail('A mixed create-only batch must not write the missing row.');
            } catch (BatchTranslationFailed $failure) {
                $this->assertSame($second, $failure->entityId);
                $this->assertInstanceOf(TranslationVersionConflict::class, $failure->getPrevious());
            }
            $this->assertNull($service->find($service->reference($model, $third), 'fr', 'title'));
            $this->assertSame('Deux', $service->find($service->reference($model, $second), 'fr', 'title')?->translated_value);

            // Batch deletion removes exact pairs through the typed identity and keeps other locales.
            $this->assertSame([$first => ['title'], $third => ['title']], $service->deleteBatch($model, 'de', [$first => ['title'], $third => ['title']]));
            $french = $service->find($service->reference($model, $second), 'fr', 'title');
            $this->assertSame([$second => ['title']], $service->deleteBatch($model, 'fr', [$second => ['title'], $third => ['title']], [$second => ['title' => $french?->version]]));
            $this->assertNull($service->find($service->reference($model, $first), 'de', 'title'));
            $this->assertNull($service->find($service->reference($model, $second), 'fr', 'title'));
            $this->assertSame('Zwei', $service->find($service->reference($model, $second), 'de', 'title')?->translated_value);
        }
    }

    /**
     * Drivers whose localized SQL values are verified for each stale policy.
     *
     * @return list<string>
     */
    private static function localizedPolicies(string $driver): array
    {
        return in_array($driver, ['MySQLi', 'Postgre', 'SQLSRV'], true) ? ['fallback', 'use_stale'] : ['use_stale'];
    }

    private function localizedService(TranslationRepository $repository, Translatable $config, string $policy): TranslationService
    {
        $config              = clone $config;
        $config->stalePolicy = $policy;

        return new TranslationService(new FixedRepositoryResolver($repository), $config);
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function assertFullIdentityLookup(BaseConnection $db, string $sql): void
    {
        $plan = (string) $db->query('EXPLAIN FORMAT=JSON ' . $sql)->getRowArray()['EXPLAIN'];
        $this->assertMatchesRegularExpression('/"used_key_parts":\s*\[[^\]]*"locale"[^\]]*"field_name"/', $plan, $plan);
        $this->assertStringNotContainsString('"using_filesort": true', $plan, $plan);
    }

    #[DataProvider('provideFiltersUseTheTypedIdentityIndexes')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPackageMigrationsUpgradeRollBackAndInstall(string $driver): void
    {
        $config = $this->installDatabaseConfig($driver);
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db, legacy: true);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');
        $migrations = new StorageMigrations($db, 'indexedFilters');
        $tables     = dirname(__DIR__, 2) . '/src/Database/Migrations/';
        require_once $tables . '2026-12-18-000001_CreateTranslationsTable.php';
        require_once $tables . '2027-01-03-000001_RemoveTranslationConnection.php';
        if ($driver === 'MySQLi') {
            (new CreateTranslationsTable(Database::forge($db)))->up();
        }

        // A 2.x table holds rows of its source connection.
        $db->table('probe_text')->insert(['source_id' => '00042', 'title' => 'Original']);
        $this->assertTrue($db->table('translations')->insert([
            'db_connection' => 'indexedFilters', 'entity_type' => 'probe_text', 'entity_id' => null, 'entity_id_string' => '00042',
            'locale'        => 'de', 'field_name' => 'title', 'translated_value' => 'Titel', 'source_locale' => 'bs',
            'source_hash'   => TranslationService::sourceHash('bs', 'Original'), 'version' => str_repeat('a', 32),
            'created_at'    => '2027-01-03 00:00:00.000000', 'updated_at' => '2027-01-03 00:00:00.000000',
        ]));
        $this->assertSame([RemoveTranslationConnection::class], array_values(array_diff($migrations->pending(), [CreateTranslationsTable::class])));

        $migrations->migrate();
        $this->assertSame([], $migrations->pending());
        $this->assertStorage($db, $config, false);

        $removal = new RemoveTranslationConnection(Database::forge($db));
        $removal->down();
        $this->assertTrue(in_array('db_connection', array_map(strtolower(...), $this->freshFieldNames($db)), true));
        $this->assertSame(['indexedFilters'], array_column($db->table('translations')->select('db_connection')->get()->getResultArray(), 'db_connection'));
        $removal->up();
        $this->assertStorage($db, $config, false);

        // A full rollback drops the table, and a fresh installation creates the 3.0 layout.
        (new MigrationRunner(config(Migrations::class), $db))->setNamespace(StorageMigrations::NAMESPACE)->regress(0);
        $this->assertFalse($db->tableExists($db->DBPrefix . 'translations', false));
        $this->assertSame([CreateTranslationsTable::class, RemoveTranslationConnection::class], $migrations->pending());
        $migrations->migrate();
        $this->assertSame([], $migrations->pending());
        $this->assertStorage($db, $config, true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFiltersUseTheTypedIdentityIndexes(): iterable
    {
        // The CI4 tests group selects the driver through database.tests.*; its default is SQLite in memory.
        $driver = (new Database())->tests['DBDriver'];

        yield $driver => [$driver];
    }

    /**
     * The migrated table has no db_connection, passes the ID schema check and serves reads, writes and filters.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    private function assertStorage(BaseConnection $db, Translatable $config, bool $fresh): void
    {
        $this->assertFalse(in_array('db_connection', array_map(strtolower(...), $this->freshFieldNames($db)), true));
        $repository = new TranslationRepository(new TranslationModel($db, $config));
        $registry   = new EntityRegistry($config);
        $service    = new TranslationService(new FixedRepositoryResolver($repository), $config);
        $text       = new IndexedTextSource();
        $reference  = $service->reference($text, '00042');

        foreach ([$text, new IndexedNumberSource()] as $model) {
            $repository->checkIdSchema($registry->forModel($model)->filterSource());
        }
        if ($fresh) {
            $this->assertNull($service->find($reference, 'de', 'title'));
            $service->put($reference, 'de', 'title', 'Titel');
        }
        $this->assertSame('Titel', $service->find($reference, 'de', 'title')?->translated_value);
        $this->assertSame(['00042'], array_column($text->whereTranslation('title', 'Titel', 'de')->asArray()->findAll(), 'source_id'));
        $this->assertNull($service->putIfMissing($reference, 'de', 'title', 'Duplicate'));
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     *
     * @return list<string>
     */
    private function freshFieldNames(BaseConnection $db): array
    {
        $db->resetDataCache();

        return $db->getFieldNames('translations');
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testUpgradeReadsOnlyMetadataAndSkipsAConcurrentEdit(): void
    {
        $config = $this->installDatabaseConfig('SQLite3');
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db);
        $repository = new TranslationRepository(new TranslationModel(Database::connect('indexedFilters'), $config));
        $service    = new TranslationService(new FixedRepositoryResolver($repository), $config);
        $reference  = $service->reference(new IndexedTextSource(), '00042');
        $db->table('probe_text')->insert(['source_id' => '00042', 'title' => 'Original']);
        $saved = $service->put($reference, 'de', 'title', 'Titel');

        $rows = $repository->fetchAllLocales($reference->entityType, ['00042'], ['title'], $reference->primaryKeyType);
        $this->assertCount(1, $rows);
        $this->assertSame('00042', $rows[0]->entity_id);
        $this->assertSame($saved->version, $rows[0]->version);
        $this->assertArrayNotHasKey('translated_value', $rows[0]->toRawArray());

        $edited = $service->put($reference, 'de', 'title', 'Neuer Titel');
        $this->assertSame(0, $repository->replaceSourceHashes([['translation' => $rows[0], 'sourceHash' => str_repeat('0', 64)]]));
        $full = $repository->fetchBatch($reference->entityType, ['00042'], 'de', ['title'], $reference->primaryKeyType);
        $this->assertSame($edited->source_hash, $full[0]->source_hash);
        $this->assertSame('Neuer Titel', $full[0]->translated_value);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testFailedUpgradeRollsBackThePageAndReportsCommandFailure(): void
    {
        $config = $this->installDatabaseConfig('SQLite3', debug: false);
        $db     = Database::connect('indexedFilters');
        $this->createSchema($db);
        Factories::injectMock('config', Translatable::class, $config);
        Services::resetSingle('translatable');

        // CI4 splits updateBatch() after 100 rows. Reject the second statement in the same page.
        $sources = [];
        $values  = [];

        foreach (range(1, 101) as $id) {
            $sources[]   = ['source_id' => $id, 'title' => 'Original'];
            $values[$id] = ['title' => 'Titel'];
        }
        $db->table('probe_num')->insertBatch($sources);
        service('translatable')->putBatch(new IndexedNumberSource(), 'de', $values);
        $legacy = hash('sha256', '["v1","bs","Original"]');
        $this->assertTrue($db->table('translations')->update(['source_hash' => $legacy]));
        $table = $db->prefixTable('translations');
        $this->assertTrue($db->query("CREATE TRIGGER reject_hash BEFORE UPDATE OF source_hash ON {$table}
            WHEN OLD.id = 101 BEGIN SELECT RAISE(ABORT, 'reject hash'); END"));

        CITestStreamFilter::registration();
        CITestStreamFilter::addErrorFilter();
        CITestStreamFilter::addOutputFilter();

        try {
            $status = service('commands')->run('translatable:upgrade-hashes', [IndexedNumberSource::class]);
            $this->assertSame(EXIT_ERROR, $status);
            $this->assertStringContainsString(lang('Translatable.storageFailure'), CITestStreamFilter::$buffer);
        } finally {
            CITestStreamFilter::removeOutputFilter();
            CITestStreamFilter::removeErrorFilter();
        }

        $this->assertSame(101, $db->table('translations')->where('source_hash', $legacy)->countAllResults());
        $this->assertSame(0, $db->transDepth);
        $this->assertTrue($db->transStatus());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testSchemaCheckRejectsAnIncompatibleSourceCollation(): void
    {
        $config = $this->installDatabaseConfig('SQLite3');
        $db     = Database::connect('indexedFilters');
        $db->query('CREATE TABLE ' . $db->prefixTable('probe_text') . ' (source_id TEXT COLLATE NOCASE PRIMARY KEY)');
        $db->query('CREATE TABLE ' . $db->prefixTable('translations') . ' (entity_id INTEGER, entity_id_string TEXT COLLATE BINARY)');
        $model      = new IndexedTextSource();
        $repository = new TranslationRepository(new TranslationModel(Database::connect('indexedFilters'), $config));

        $this->expectException(InvalidDefinition::class);
        $this->expectExceptionMessage('text nocase');
        $repository->checkIdSchema((new EntityRegistry($config))->forModel($model)->filterSource());
    }

    private function installDatabaseConfig(string $driver, bool $debug = true): Translatable
    {
        $database = new class () extends Database {
            public array $indexedFilters;
        };
        $settings = [
            'DBDriver' => $driver,
            'DBPrefix' => 'it' . bin2hex(random_bytes(3)) . '_',
            'DBDebug'  => $debug,
            'charset'  => match ($driver) {
                'OCI8'   => 'AL32UTF8',
                'MySQLi' => 'utf8mb4',
                default  => 'UTF8',
            },
        ];
        if ($driver === 'SQLite3') {
            $settings['database'] = ':memory:';
        } else {
            $settings['schema'] = $driver === 'Postgre' ? 'public' : 'dbo';
        }
        // CI4 applies database.tests.* from the environment to the tests group of the application config.
        $database->indexedFilters = array_replace((new Database())->tests, $settings);
        Factories::injectMock('config', Database::class, $database);

        $config        = new Translatable();
        $config->table = 'translations';

        return $config;
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function createSchema(BaseConnection $db, bool $legacy = false): void
    {
        $driver = $db->getPlatform();
        if ($driver === 'MySQLi') {
            $db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ANSI_QUOTES')");
        }
        [$serial, $number, $sourceNumber, $text, $value, $date] = match ($driver) {
            'MySQLi'  => ['BIGINT AUTO_INCREMENT PRIMARY KEY', 'DECIMAL(20,0)', 'BIGINT UNSIGNED', 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin', 'LONGTEXT', 'DATETIME(6)'],
            'SQLite3' => ['INTEGER PRIMARY KEY', 'INTEGER', 'INTEGER', 'TEXT COLLATE BINARY', 'TEXT', 'TEXT'],
            'Postgre' => ['BIGSERIAL PRIMARY KEY', 'BIGINT', 'BIGINT', 'VARCHAR(128) COLLATE "C"', 'TEXT', 'TIMESTAMP(6)'],
            'SQLSRV'  => ['BIGINT IDENTITY PRIMARY KEY', 'BIGINT', 'BIGINT', 'NVARCHAR(256) COLLATE Latin1_General_100_BIN2', 'NVARCHAR(MAX)', 'DATETIME2(6)'],
            'OCI8'    => ['NUMBER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY', 'NUMBER(20,0)', 'NUMBER(20,0)', 'VARCHAR2(128 CHAR)', 'VARCHAR2(1000 CHAR)', 'VARCHAR2(32)'],
            default   => throw new InvalidArgumentException($driver),
        };
        $isOracle = $driver === 'OCI8';
        $isSqlSrv = $driver === 'SQLSRV';
        $strType  = $isOracle ? 'VARCHAR2' : 'VARCHAR';
        $padding  = $isSqlSrv ? ', CHECK (DATALENGTH(source_id) = DATALENGTH(RTRIM(source_id)))' : '';
        if ($isOracle) {
            $db->query("ALTER SESSION SET NLS_COMP = 'BINARY'");
            $db->query("ALTER SESSION SET NLS_SORT = 'BINARY'");
        }

        foreach (['probe_num' => $sourceNumber, 'probe_text' => $text] as $table => $keyType) {
            $name  = $db->escapeIdentifiers($db->prefixTable($table));
            $check = $table === 'probe_text' ? $padding : '';
            $db->query("CREATE TABLE {$name} (\"source_id\" {$keyType} PRIMARY KEY, \"title\" {$value} NOT NULL{$check})");
        }

        // The 2.x layout of MySQL is the package migration. Other drivers used this application-managed table.
        if ($legacy && $driver === 'MySQLi') {
            return;
        }

        $table        = $db->escapeIdentifiers($db->prefixTable('translations'));
        $leading      = $legacy ? '"db_connection", ' : '';
        $connection   = $legacy ? "\"db_connection\" {$strType}(64) NOT NULL," : '';
        $oracleUnique = $isOracle ? ", UNIQUE ({$leading}\"entity_type\", \"entity_id\", \"entity_id_string\", \"locale\", \"field_name\")" : '';
        $db->query("CREATE TABLE {$table} (
            \"id\" {$serial},
            {$connection}
            \"entity_type\" {$strType}(128) NOT NULL,
            \"entity_id\" {$number} NULL,
            \"entity_id_string\" {$text} NULL,
            \"locale\" {$strType}(64) NOT NULL,
            \"field_name\" {$strType}(128) NOT NULL,
            \"translated_value\" {$value} NOT NULL,
            \"source_locale\" {$strType}(64) NOT NULL,
            \"source_hash\" {$strType}(64) NOT NULL,
            \"version\" {$strType}(32) NOT NULL,
            \"created_at\" {$date} NOT NULL,
            \"updated_at\" {$date} NOT NULL,
            CHECK ((\"entity_id\" IS NULL AND \"entity_id_string\" IS NOT NULL)
                OR (\"entity_id\" IS NOT NULL AND \"entity_id_string\" IS NULL)){$oracleUnique}
        )");

        $unique = $isOracle ? '' : 'UNIQUE ';

        foreach (['ix_probe_num' => 'entity_id', 'ix_probe_text' => 'entity_id_string'] as $name => $column) {
            $index  = $db->escapeIdentifiers($db->prefixTable($name));
            $filter = $isSqlSrv ? " WHERE {$column} IS NOT NULL" : '';
            $db->query("CREATE {$unique}INDEX {$index} ON {$table} ({$leading}\"entity_type\", \"{$column}\", \"locale\", \"field_name\"){$filter}");
        }
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function seedOtherTranslations(BaseConnection $db, string $entityType, string $column): void
    {
        $rows = [];

        foreach (range(1, 1500) as $id) {
            $rows[] = [$column => $column === 'entity_id' ? $id : 'extra_' . $id] + [
                'entity_type'      => $entityType,
                'entity_id'        => null,
                'entity_id_string' => null,
                'locale'           => 'de',
                'field_name'       => 'title',
                'translated_value' => 'Needle 100%_!',
                'source_locale'    => 'bs',
                'source_hash'      => str_repeat('0', 64),
                'version'          => str_repeat('0', 32),
                'created_at'       => '2026-12-18 00:00:00',
                'updated_at'       => '2026-12-18 00:00:00',
            ];
        }
        $db->table('translations')->insertBatch($rows);
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function refreshStatistics(BaseConnection $db): void
    {
        foreach (['probe_num', 'probe_text', 'translations'] as $name) {
            $table = $db->escapeIdentifiers($db->prefixTable($name));
            // DDL here only touches the isolated, randomly prefixed test tables.
            match ($db->getPlatform()) {
                'MySQLi' => $db->query("ANALYZE TABLE {$table}"),
                'SQLSRV' => $db->query("UPDATE STATISTICS {$table}"),
                'OCI8'   => $db->query('BEGIN DBMS_STATS.GATHER_TABLE_STATS(USER, ?); END;', [$table]),
                default  => $db->query("ANALYZE {$table}"),
            };
        }
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function explain(BaseConnection $db, string $sql): string
    {
        if ($db->getPlatform() === 'SQLSRV') {
            $db->query('SET SHOWPLAN_XML ON');

            try {
                return (string) json_encode($db->query($sql)->getResultArray(), JSON_THROW_ON_ERROR);
            } finally {
                $db->query('SET SHOWPLAN_XML OFF');
            }
        }

        if ($db->getPlatform() === 'OCI8') {
            $db->query('EXPLAIN PLAN FOR ' . $sql);

            return (string) json_encode($db->query("SELECT plan_table_output FROM TABLE(DBMS_XPLAN.DISPLAY(NULL, NULL, 'BASIC +PREDICATE'))")->getResultArray(), JSON_THROW_ON_ERROR);
        }

        $prefix = match ($db->getPlatform()) {
            'MySQLi'  => 'EXPLAIN FORMAT=JSON ',
            'Postgre' => 'EXPLAIN (FORMAT JSON) ',
            default   => 'EXPLAIN QUERY PLAN ',
        };

        return (string) json_encode($db->query($prefix . $sql)->getResultArray(), JSON_THROW_ON_ERROR);
    }
}
