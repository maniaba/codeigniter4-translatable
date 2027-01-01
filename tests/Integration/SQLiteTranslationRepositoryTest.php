<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Query;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Database;
use Config\Services;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationFilterRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\Tests\Support\SQLiteSearchKeyModel;
use Maniaba\Translatable\TranslationService;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * @internal
 */
#[RequiresPhpExtension('sqlite3')]
final class SQLiteTranslationRepositoryTest extends CIUnitTestCase
{
    public function testInjectedModelUsesAnApplicationManagedSchema(): void
    {
        $this->useSqliteGroups();

        $config                = new Translatable();
        $config->DBGroup       = 'translationSqlite';
        $config->defaultLocale = 'DE';
        $model                 = new TranslationModel($config);
        $repository            = new TranslationRepository($model);
        $reference             = new EntityReference('source', 'articles', '42');

        try {
            $repository->find($reference, 'ar', 'title');
            $this->fail('A missing table must cause a storage failure.');
        } catch (StorageFailure) {
            $this->assertSame('SQLite3', $model->db->getPlatform());
        }

        $forge = $this->createTranslationTable('translationSqlite', $config->table);

        $translation = new Translation([
            'db_connection'    => 'source',
            'entity_type'      => 'articles',
            'entity_id'        => '42',
            'locale'           => 'de',
            'field_name'       => 'title',
            'translated_value' => 'Titel',
            'source_locale'    => 'en',
            'source_hash'      => str_repeat('a', 64),
        ]);
        [$first] = $repository->upsertMany([$translation]);
        $this->assertSame('Titel', $model->find($first->id)->translated_value);

        $translation->translated_value = 'Neuer Titel';
        [$updated]                     = $repository->upsertMany([$translation]);
        $this->assertSame($first->id, $updated->id);
        $this->assertSame('Neuer Titel', $repository->find($reference, 'de', 'title')->translated_value);
        $this->assertCount(1, $repository->fetchBatch('source', 'articles', ['42'], 'de', ['title'], $reference->primaryKeyType));

        try {
            $repository->delete($reference, field: 'title');
            $this->fail('A field-specific delete ran without a locale.');
        } catch (InvalidTranslation $exception) {
            $this->assertSame(lang('Translatable.deleteFieldRequiresLocale', ['title']), $exception->getMessage());
            $this->assertSame('Neuer Titel', $repository->find($reference, 'de', 'title')->translated_value);
        }

        $this->assertSame(1, $repository->delete($reference, 'de'));
        $this->assertSame([], $repository->listTranslations($reference));

        $forge->addField(['external_id' => ['type' => 'TEXT'], 'title' => ['type' => 'TEXT']]);
        $forge->addPrimaryKey('external_id');
        $this->assertTrue($forge->createTable('articles'));

        foreach (['42', '42 ', '00042', 'Ž', 'ž'] as $id) {
            $model->db->table('articles')->insert(['external_id' => $id, 'title' => 'Original']);
        }

        $service = new TranslationService($repository, $config);
        Services::injectMock('translatable', $service);
        $source = new SQLiteSearchKeyModel();

        try {
            $service->localizedValue($source, 'title');
            $this->fail('SQLite has no built-in SHA-256 for the fallback freshness check.');
        } catch (InvalidTranslation $exception) {
            $this->assertSame(lang('Translatable.localizedValueDriver', ['SQLite3', 'fallback']), $exception->getMessage());
        }
        $service->put($service->reference($source, '42'), 'de', 'title', 'Titel');
        $service->put($service->reference($source, 'Ž'), 'de', 'title', '100%_! Titel');
        $service->put($service->reference($source, '00042'), 'fr', 'title', 'Titel');
        $service->put($service->reference($source, 'ž'), 'fr', 'title', '100%_! Titel');

        $customRepository = $this->createMock(TranslationRepositoryInterface::class);
        $customRepository->expects($this->once())->method('upsertMany')->willReturnCallback(static fn (array $rows): array => $rows);
        $customService = new TranslationService($customRepository, $config);
        $prepared      = $customService->put($customService->reference($source, '00042'), 'fr', 'title', 'Titel');
        $this->assertSame('00042', $prepared->entity_id);
        $this->assertNull($prepared->toRawArray()['entity_id']);
        $this->assertSame('00042', $prepared->toRawArray()['entity_id_string']);
        $customRepository->expects($this->once())->method('fetchBatch')
            ->with('translationSqlite', 'articles', ['00042'], 'fr', ['title'], PrimaryKeyTypeEnum::String)
            ->willReturn([$prepared]);
        $dataset = $customService->dataset($source, [['external_id' => '00042', 'title' => 'Original']]);
        $this->assertSame('Titel', $dataset->localized('fr')[0]['title']);

        $filterRepository = $this->createMock(TranslationFilterRepositoryInterface::class);
        $filterRepository->expects($this->once())->method('matchingTranslation')->with(
            $this->callback(static fn (TranslationFilterSource $binding): bool => $binding->database === $source->db
                && $binding->dbConnection === 'translationSqlite' && $binding->entityType === 'articles'
                && $binding->table === 'articles' && $binding->primaryKey === 'external_id'
                && $binding->primaryKeyType === PrimaryKeyTypeEnum::String),
            'fr',
            'title',
            null,
            null,
            true,
        )->willReturn(new RawSql('1 = 0'));
        Services::injectMock('translatable', new TranslationService($filterRepository, $config));
        $this->assertSame([], $source->whereMissingTranslation('title', 'fr')->asArray()->findAll());
        Services::injectMock('translatable', $service);

        $this->assertSame(['42'], array_column($source->whereTranslation('title', 'Titel')->findAll(), 'external_id'));
        $this->assertSame(['Ž'], array_column($source->likeTranslation('title', '100%_!', 'AFTER')->findAll(), 'external_id'));
        $this->assertSame(['00042'], array_column($source->whereTranslation('title', 'Titel', locale: 'fr')->findAll(), 'external_id'));
        $this->assertSame(['ž'], array_column($source->likeTranslation('title', '100%_!', locale: 'fr')->findAll(), 'external_id'));

        $app                   = new App();
        $app->defaultLocale    = 'fr';
        $app->supportedLocales = ['de', 'fr'];
        $config->defaultLocale = null;
        Factories::injectMock('config', App::class, $app);

        $this->assertSame(['00042'], array_column($source->whereTranslation('title', 'Titel')->findAll(), 'external_id'));
        $this->assertSame(['ž'], array_column($source->likeTranslation('title', '100%_!')->findAll(), 'external_id'));

        $request = Services::incomingrequest($app, false);
        $request->setLocale('de');
        Services::injectMock('request', $request);
        $wasCli = is_cli();
        is_cli(false);

        try {
            $this->assertSame(['42'], array_column($source->whereTranslation('title', 'Titel')->findAll(), 'external_id'));
            $this->assertSame(['Ž'], array_column($source->likeTranslation('title', '100%_!')->findAll(), 'external_id'));
        } finally {
            is_cli($wasCli);
            Services::resetSingle('request');
        }

        $this->expectException(InvalidTranslation::class);
        $this->expectExceptionMessage(lang('Translatable.invalidLikeSide', ['invalid']));
        $source->likeTranslation('title', 'Titel', 'invalid');
    }

    public function testBatchDeletionBoundsGuardedPredicatesAtTheDefaultBatchSize(): void
    {
        $this->useSqliteGroups();
        $config          = new Translatable();
        $config->DBGroup = 'batchSqlite';
        $config->table   = 'batch_translations';
        $this->assertSame(500, $config->batchSize);
        $this->createTranslationTable('batchSqlite', $config->table);
        $model      = new TranslationModel($config);
        $repository = new TranslationRepository($model);
        $now        = '2027-01-01 00:00:00.000000';
        $rows       = [];
        $references = [];
        $fieldsById = [];
        $guards     = [];

        // One chunk at the default batch size with two guarded fields per record.
        foreach (range(1, $config->batchSize) as $id) {
            $references[$id] = new EntityReference('source', 'articles', (string) $id);
            $fieldsById[$id] = ['title', 'body'];

            foreach ($fieldsById[$id] as $field) {
                $version             = bin2hex(random_bytes(16));
                $guards[$id][$field] = $version;
                $rows[]              = [
                    'db_connection' => 'source', 'entity_type' => 'articles', 'entity_id' => $id, 'entity_id_string' => null,
                    'locale'        => 'de', 'field_name' => $field, 'translated_value' => 'Text', 'source_locale' => 'en',
                    'source_hash'   => str_repeat('a', 64), 'version' => $version, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        $this->assertTrue($model->db->table($config->table)->insertBatch($rows) > 0);
        $this->assertSame(1000, $model->db->table($config->table)->countAllResults());

        $statements = ['UPDATE' => 0, 'DELETE' => 0];
        $onQuery    = static function (Query $query) use (&$statements): void {
            $verb = strtok($query->getQuery(), ' ');
            if (isset($statements[$verb])) {
                $statements[$verb]++;
            }
        };
        Events::on('DBQuery', $onQuery);
        $this->assertTrue($model->db->transBegin());

        try {
            $deleted = $repository->deleteBatch($references, 'de', $fieldsById, $guards);
            $this->assertTrue($model->db->transCommit());
        } finally {
            Events::removeListener('DBQuery', $onQuery);
            if ($model->db->transDepth > 0) {
                $model->db->transRollback();
            }
        }

        $this->assertSame($fieldsById, $deleted);
        $this->assertSame(0, $model->db->table($config->table)->countAllResults());
        // 1000 guarded pairs are claimed in statements of 200 pairs and deleted in one statement.
        $this->assertSame(['UPDATE' => 5, 'DELETE' => 1], $statements);
    }

    private function useSqliteGroups(): void
    {
        $database = new class () extends Database {
            public array $translationSqlite;
            public array $batchSqlite;

            public function __construct()
            {
                parent::__construct();

                $this->translationSqlite = $this->tests;
                $this->batchSqlite       = $this->tests;
            }
        };
        Factories::injectMock('config', Database::class, $database);
    }

    private function createTranslationTable(string $group, string $table): Forge
    {
        $identity = ['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'];
        $text     = ['db_connection', 'entity_type', 'locale', 'field_name', 'translated_value', 'source_locale', 'source_hash', 'version', 'created_at', 'updated_at'];
        $forge    = Database::forge($group);
        $forge->addField([
            'id'               => ['type' => 'INTEGER', 'auto_increment' => true],
            'entity_id'        => ['type' => 'INTEGER', 'null' => true],
            'entity_id_string' => ['type' => 'TEXT', 'null' => true],
        ] + array_fill_keys($text, ['type' => 'TEXT']));
        $forge->addField('CHECK ((entity_id IS NULL) <> (entity_id_string IS NULL))');
        $forge->addPrimaryKey('id');
        $forge->addUniqueKey($identity);
        $forge->addUniqueKey(['db_connection', 'entity_type', 'entity_id_string', 'locale', 'field_name']);
        $this->assertTrue($forge->createTable($table));

        return $forge;
    }
}
