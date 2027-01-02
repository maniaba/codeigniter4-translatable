<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use Closure;
use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Query;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Filters\CITestStreamFilter;
use Config\App;
use Config\Database;
use Config\Migrations;
use Config\Services as AppServices;
use Error;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\ConnectionAwareTranslationRepositoryInterface;
use Maniaba\Translatable\Database\StorageMigrations;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Enums\TranslationWriteKindEnum;
use Maniaba\Translatable\Events\TranslationDeleted;
use Maniaba\Translatable\Events\TranslationSaved;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\BatchTranslationFailed;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\TranslationValidationFailed;
use Maniaba\Translatable\Exceptions\TranslationVersionConflict;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\Repositories\TranslationRepositoryResolver;
use Maniaba\Translatable\Tests\Support\Article;
use Maniaba\Translatable\Tests\Support\ArticleModel;
use Maniaba\Translatable\Tests\Support\ErpModel;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\InjectedPortalModel;
use Maniaba\Translatable\Tests\Support\NullableArticleModel;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\Tests\Support\ScopedPortalModel;
use Maniaba\Translatable\Tests\Support\SearchKeyModel;
use Maniaba\Translatable\Tests\Support\StringKeyModel;
use Maniaba\Translatable\Tests\Support\TestDatabase;
use Maniaba\Translatable\Tests\Support\ValidatedArticleModel;
use Maniaba\Translatable\TranslationService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ManualTranslationTest extends CIUnitTestCase
{
    private Translatable $translations;
    private TranslationService $service;
    private static ?TestDatabase $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        AppServices::resetSingle('translatable');
        AppServices::resetSingle('translatableRequests');
        Events::simulate(false);
        if (TestDatabase::mysql() === null) {
            $this->markTestSkipped(TestDatabase::skipReason());
        }

        $initialize = self::$database === null;
        self::$database ??= new TestDatabase('tr_' . bin2hex(random_bytes(5)) . '_');
        Factories::injectMock('config', Database::class, self::$database);

        $this->translations                   = new Translatable();
        $this->translations->table            = 'stored_translations';
        $this->translations->supportedLocales = ['de', 'de-CH', 'ar', 'en'];
        Factories::injectMock('config', Translatable::class, $this->translations);
        $this->service = service('translatable');

        if ($initialize) {
            foreach (['portal', 'erp'] as $group) {
                $forge = Database::forge($group);
                $forge->addField([
                    'article_id' => ['type' => 'BIGINT', 'auto_increment' => true],
                    'title'      => ['type' => 'TEXT'],
                    'body'       => ['type' => 'TEXT', 'null' => true],
                    'language'   => ['type' => 'VARCHAR', 'constraint' => 64],
                    'deleted_at' => ['type' => 'DATETIME', 'null' => true],
                ]);
                $forge->addPrimaryKey('article_id');
                $this->assertTrue($forge->createTable('articles'));
            }

            $forge = Database::forge('tests');
            $forge->addField([
                'external_id' => ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin'],
                'title'       => ['type' => 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
            ]);
            $forge->addPrimaryKey('external_id');
            $this->assertTrue($forge->createTable('search_articles'));

            // Each source connection holds its own translation table. The portal group shares the tests database,
            // and localization serves a custom resolver that stores translations on another connection.
            foreach (['tests', 'erp', 'localization'] as $group) {
                (new StorageMigrations(Database::connect($group), $group))->migrate();
            }
        }
    }

    public function testSameSourceKeyInTwoDatabasesAndIdempotentUpsert(): void
    {
        $id     = $this->sourceRecords();
        $portal = $this->service->reference(new PortalModel(), '000' . $id);
        $erp    = $this->service->reference(new ErpModel(), $id);

        $this->assertSame('tests', $portal->dbConnection);
        $this->assertSame((string) $id, $portal->entityId);
        $this->assertSame('erp', $erp->dbConnection);
        $this->assertSame($portal->entityType, $erp->entityType);

        $stored = $this->service->putMany($portal, 'DE_ch', ['title' => 'Grüezi', 'body' => '']);
        $this->service->put($erp, 'de-CH', 'title', 'Ersatzteile');
        $repeat = $this->service->put($portal, 'de-CH', 'title', 'Grüezi');
        $this->assertSame($stored[0]->id, $repeat->id);
        $this->assertSame($stored[0]->toRawArray()['created_at'], $repeat->toRawArray()['created_at']);
        $this->assertCount(2, $this->service->listTranslations($portal));
        $this->assertSame('', $this->service->find($portal, 'de-CH', 'body')->translated_value);
        $this->assertSame('Ersatzteile', $this->service->find($erp, 'de-CH', 'title')->translated_value);
        $this->assertSame('Portal', (new PortalModel())->find($id)['title']);

        $this->assertTrue($this->service->delete($portal, 'de-CH', 'title'));
        $this->assertFalse($this->service->delete($portal, 'de-CH', 'title'));
        $this->assertSame(1, $this->service->deleteLocale($portal, 'de-CH'));
        $this->assertSame([], $this->service->listTranslations($portal));
        $this->assertCount(1, $this->service->listTranslations($erp));
    }

    public function testTranslationEventsDescribeCommittedChangesAndSkipNoOps(): void
    {
        $reference = $this->service->reference(new ArticleModel(), $this->sourceRecords());
        $observer  = Database::connect('tests', false);
        $visible   = fn (): int => $observer->table($this->translations->table)
            ->where('entity_id', $reference->entityId)
            ->countAllResults();
        $saved   = [];
        $deleted = [];
        $counts  = [];
        $onSaved = static function (TranslationSaved $event) use (&$saved, &$counts, $visible): void {
            $saved[]  = $event;
            $counts[] = $visible();
        };
        $onDeleted = static function (TranslationDeleted $event) use (&$deleted, &$counts, $visible): void {
            $deleted[] = $event;
            $counts[]  = $visible();
        };
        Events::on(TranslationSaved::name(), $onSaved);
        Events::on(TranslationDeleted::name(), $onDeleted);

        try {
            $this->service->putMany($reference, 'DE', ['title' => 'Titel', 'body' => 'Text']);
            $created = $this->service->putIfMissing($reference, 'en', 'title', 'Title');
            $this->assertInstanceOf(Translation::class, $created);
            $this->assertNull($this->service->putIfMissing($reference, 'en', 'title', 'Skipped'));
            $this->service->put($reference, 'en', 'title', 'Updated title', expectedVersion: $created->version);
            $this->assertSame([], $this->service->putMany($reference, 'ar', []));

            $this->assertCount(3, $saved);
            $this->assertSame($reference, $saved[0]->reference);
            $this->assertSame(['de' => ['title', 'body']], $saved[0]->fieldsByLocale);
            $this->assertSame(TranslationWriteKindEnum::Upserted, $saved[0]->kind);
            $this->assertSame(TranslationWriteKindEnum::Created, $saved[1]->kind);
            $this->assertSame(TranslationWriteKindEnum::Updated, $saved[2]->kind);

            $this->assertTrue($this->service->delete($reference, 'DE', 'title'));
            $this->assertFalse($this->service->delete($reference, 'de', 'title'));
            $this->assertSame(1, $this->service->deleteLocale($reference, 'de'));
            $this->assertSame(1, $this->service->deleteAll($reference));
            $this->assertSame(0, $this->service->deleteAll($reference));
            $this->assertSame([
                [$reference, 'de', 'title', 1],
                [$reference, 'de', null, 1],
                [$reference, null, null, 1],
            ], array_map(static fn (TranslationDeleted $event): array => [
                $event->reference, $event->locale, $event->field, $event->affectedRows,
            ], $deleted));
            $this->assertSame([2, 3, 3, 2, 1, 0], $counts);
        } finally {
            Events::removeListener(TranslationSaved::name(), $onSaved);
            Events::removeListener(TranslationDeleted::name(), $onDeleted);
        }
    }

    #[DataProvider('provideModelTranslationEventRunsAfterBothWritesCommit')]
    public function testModelTranslationEventRunsAfterBothWritesCommit(bool $sharedStorage): void
    {
        if (! $sharedStorage) {
            $this->useSeparateStorage();
        }

        $model           = new ArticleModel();
        $id              = $this->sourceRecords();
        $sourceObserver  = Database::connect('tests', false);
        $storageObserver = Database::connect($sharedStorage ? 'tests' : 'localization', false);
        $events          = [];
        $listener        = function (TranslationSaved $event) use (&$events, $id, $sourceObserver, $storageObserver): void {
            $events[] = $event;
            $this->assertSame('Novi naslov', $sourceObserver->table('articles')->where('article_id', $id)->get()->getRow()->title);
            $this->assertSame(2, $storageObserver->table($this->translations->table)->where('entity_id', $id)->countAllResults());
        };
        Events::on(TranslationSaved::name(), $listener);

        try {
            $this->assertTrue($model->withTranslations('de', ['title' => 'Titel'])
                ->withTranslations('en', ['title' => 'Title'])
                ->update($id, ['title' => 'Novi naslov']));
            $this->assertCount(1, $events);
            $this->assertSame(['de' => ['title'], 'en' => ['title']], $events[0]->fieldsByLocale);
        } finally {
            Events::removeListener(TranslationSaved::name(), $listener);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideModelTranslationEventRunsAfterBothWritesCommit(): iterable
    {
        yield 'shared storage connection' => [true];

        yield 'separate storage connection' => [false];
    }

    public function testCallerOwnedTransactionsDoNotDispatchTranslationEvents(): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $db        = Database::connect('tests');
        $this->service->put($reference, 'de', 'title', 'Vorher');

        $listener = function (): never {
            $this->fail('An event was emitted for a caller-owned transaction.');
        };
        $this->assertTrue($db->transBegin());
        Events::on(TranslationSaved::name(), $listener);
        Events::on(TranslationDeleted::name(), $listener);

        try {
            $this->assertTrue($model->withTranslations('en', ['title' => 'Draft'])->update($id, ['title' => 'Nacrt']));
            $this->assertTrue($this->service->delete($reference, 'de', 'title'));
        } finally {
            Events::removeListener(TranslationSaved::name(), $listener);
            Events::removeListener(TranslationDeleted::name(), $listener);
            $this->assertTrue($db->transRollback());
        }

        $this->assertSame('Vorher', $this->service->find($reference, 'de', 'title')?->translated_value);
        $this->assertNull($this->service->find($reference, 'en', 'title'));
    }

    public function testWritesJoinTheOwnersTransaction(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $db        = Database::connect('tests');
        $this->assertTrue($db->transBegin());

        try {
            $this->service->putMany($reference, 'ar', ['title' => 'أهلاً', 'body' => 'مثال']);
            $this->assertSame(1, $db->transDepth);
            $this->assertCount(2, $this->service->listTranslations($reference));
            $observer = Database::connect('tests', false);
            $this->assertSame(0, $observer->table($this->translations->table)->where('entity_id', $id)->countAllResults());
        } finally {
            $this->assertTrue($db->transRollback());
        }
        $this->assertSame([], $this->service->listTranslations($reference));
    }

    public function testFailedModelReadReportsStorageFailureInsideAnApplicationTransaction(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $stored    = $this->service->put($reference, 'de', 'title', 'Titel');
        $db        = Database::connect('tests');

        $missing        = clone $this->translations;
        $missing->table = 'unmigrated_translations';
        $service        = new TranslationService(new TranslationRepositoryResolver($missing), $missing);
        $this->assertTrue($db->transBegin());

        try {
            $service->find($reference, 'de', 'title');
            $this->fail('A failed query must report a storage failure.');
        } catch (StorageFailure $e) {
            // An unmigrated connection names its table, its database and the command that creates the table.
            $this->assertSame(lang('Translatable.storageTableMissing', [$db->prefixTable('unmigrated_translations'), 'translatable_portal']), $e->getMessage());
            $this->assertFalse($db->transStatus());
            $this->assertSame(1, $db->transDepth);
        } finally {
            $this->assertTrue($db->transRollback());
            $db->resetTransStatus();
        }

        $this->assertSame($stored->id, $this->service->find($reference, 'de', 'title')->id);
    }

    public function testFailedWritesNameTheMissingTable(): void
    {
        $model          = new PortalModel();
        $id             = $this->sourceRecords();
        $reference      = $this->service->reference($model, $id);
        $missing        = clone $this->translations;
        $missing->table = 'unmigrated_translations';
        $service        = new TranslationService(new TranslationRepositoryResolver($missing), $missing);
        $expected       = lang('Translatable.storageTableMissing', [$model->db->prefixTable('unmigrated_translations'), 'translatable_portal']);
        $writes         = [
            'upsert'        => static fn () => $service->put($reference, 'de', 'title', 'Titel'),
            'guarded write' => static fn () => $service->putIfMissing($reference, 'de', 'title', 'Titel'),
            'batch'         => static fn () => $service->putBatch($model, 'de', [$id => ['title' => 'Titel']]),
        ];

        // Each write runs in a package transaction, where CI4 returns false instead of throwing.
        foreach ($writes as $path => $write) {
            try {
                $write();
                $this->fail("The {$path} succeeded without a table.");
            } catch (BatchTranslationFailed|StorageFailure $e) {
                $failure = $e instanceof BatchTranslationFailed ? $e->getPrevious() : $e;
                $this->assertInstanceOf(StorageFailure::class, $failure, $path);
                $this->assertSame($expected, $failure->getMessage(), $path);
                $this->assertSame(0, $model->db->transDepth, $path);
            }
        }
    }

    public function testATablePrefixSwitchUsesTheTableOfTheCurrentPrefix(): void
    {
        $model     = new PortalModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $this->service->put($reference, 'de', 'title', 'Mandant A');
        $db     = $model->db;
        $prefix = $db->DBPrefix;

        // A second tenant uses the same connection with its own prefix, source table and translation table.
        $db->setPrefix($prefix . 't2_');

        try {
            $forge = Database::forge($db);
            $forge->addField([
                'article_id' => ['type' => 'BIGINT'],
                'title'      => ['type' => 'TEXT'],
                'body'       => ['type' => 'TEXT', 'null' => true],
                'language'   => ['type' => 'VARCHAR', 'constraint' => 64],
                'deleted_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('article_id');
            $this->assertTrue($forge->createTable('articles'));
            $this->assertTrue($db->table('articles')->insert(['article_id' => $id, 'title' => 'Tenant', 'language' => 'bs']));
            (new StorageMigrations($db, 'tests'))->migrate();

            $this->assertNull($this->service->find($reference, 'de', 'title'));
            $this->service->put($reference, 'de', 'title', 'Mandant B');
            $this->assertSame('Mandant B', $this->service->find($reference, 'de', 'title')?->translated_value);
            // A CI4 model keeps its prefixed table too, so each tenant reads its source through a fresh model.
            $tenant = new PortalModel();
            $this->assertSame('Mandant B', $this->service->dataset($tenant, [$tenant->asArray()->find($id)])->localized('de')[0]['title']);

            $db->setPrefix($prefix);
            $this->assertSame('Mandant A', $this->service->find($reference, 'de', 'title')?->translated_value);
            $first = new PortalModel();
            $this->assertSame('Mandant A', $this->service->dataset($first, [$first->asArray()->find($id)])->localized('de')[0]['title']);
        } finally {
            $db->setPrefix($prefix . 't2_');

            foreach (['articles', $this->translations->table, config(Migrations::class)->table] as $table) {
                Database::forge($db)->dropTable($table, true);
            }
            $db->setPrefix($prefix);
        }
    }

    public function testSourcesSharingALogicalNameKeepTheirOwnConnections(): void
    {
        $id     = $this->sourceRecords();
        $portal = CatalogPortalArticle::bind();
        $erp    = CatalogErpArticle::bind();
        $this->service->put($this->service->reference($portal, $id), 'de', 'title', 'Portal DE');
        $this->service->put($this->service->reference($erp, $id), 'de', 'title', 'ERP DE');

        $dataset = $this->service->datasetFrom([
            ['model' => $portal, 'rows' => [$portal->asArray()->find($id)]],
            ['model' => $erp, 'rows' => [$erp->asArray()->find($id)]],
        ]);
        $this->assertSame(['Portal DE', 'ERP DE'], array_column($dataset->localized('de'), 'title'));

        $connections = $this->service->storageConnections([CatalogPortalArticle::class, CatalogErpArticle::class]);
        $this->assertSame([['catalog', $portal->db], ['catalog', $erp->db]], $connections);
    }

    public function testModelReadPropagatesApplicationErrors(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $error     = new Error('Application query listener failed.');
        $listener  = static fn () => throw $error;
        Events::on('DBQuery', $listener);

        try {
            $this->service->find($reference, 'de', 'title');
            $this->fail('The read must propagate the application error.');
        } catch (Error $caught) {
            $this->assertSame($error, $caught);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testTranslationDatesUseTheApplicationTimezoneAndPreserveMicrosecondsOnUpsert(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $timezone  = date_default_timezone_get();
        date_default_timezone_set('Europe/Sarajevo');

        try {
            $created = '2026-12-18 10:20:30.123456';
            $updated = '2026-12-18 10:20:32.654321';

            Time::setTestNow($created);
            $this->service->put($reference, 'de', 'title', 'Titel');
            Time::setTestNow($updated);
            $translation = $this->service->put($reference, 'de', 'title', 'Neuer Titel');

            $this->assertInstanceOf(Time::class, $translation->created_at);
            $this->assertInstanceOf(Time::class, $translation->updated_at);
            $this->assertSame('Europe/Sarajevo', $translation->created_at->getTimezone()->getName());
            $this->assertSame('Europe/Sarajevo', $translation->updated_at->getTimezone()->getName());
            $this->assertSame($created, $translation->created_at->format('Y-m-d H:i:s.u'));
            $this->assertSame($updated, $translation->updated_at->format('Y-m-d H:i:s.u'));
            $this->assertSame($created, $translation->toRawArray()['created_at']);
            $this->assertSame($updated, $translation->toRawArray()['updated_at']);
        } finally {
            Time::setTestNow();
            date_default_timezone_set($timezone);
        }
    }

    public function testModelDeletesOnlyTheRequestedFieldOrLocale(): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $otherId   = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $other     = $this->service->reference($model, $otherId);
        $erp       = $this->service->reference(new ErpModel(), $id);
        $this->service->putMany($reference, 'de-CH', ['title' => 'Titel', 'body' => 'Text']);
        $this->service->put($reference, 'en', 'title', 'Title');
        $this->service->put($other, 'de-CH', 'title', 'Anderer Artikel');
        $this->service->put($erp, 'de-CH', 'title', 'ERP Titel');

        $this->assertTrue($model->deleteTranslation($id, 'DE_ch', 'title'));
        $this->assertFalse($model->deleteTranslation($id, 'de-CH', 'title'));
        $this->assertSame('Text', $model->find($id)->getTranslation('body', 'de-CH'));
        $this->assertSame(1, $model->deleteTranslations($id, 'de-CH'));
        $this->assertSame(0, $model->deleteTranslations($id, 'de-CH'));
        $this->assertNull($model->find($id)->getTranslation('body', 'de-CH'));

        $this->assertSame('Title', $model->find($id)->getTranslation('title', 'en'));
        $this->assertSame('Anderer Artikel', $model->find($otherId)->getTranslation('title', 'de-CH'));
        $this->assertSame('ERP Titel', $this->service->find($erp, 'de-CH', 'title')->translated_value);
        $this->assertSame('PORTAL', $model->find($id)->title);
    }

    public function testConcurrentUpsertsKeepOneCompleteSubmission(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $this->runConcurrentWriters($id);

        $saved = $this->service->listTranslations($reference, 'de');
        $this->assertCount(2, $saved);
        $this->assertContains($saved[0]->translated_value, ['eins', 'zwei']);
        $this->assertSame($saved[0]->translated_value, $saved[1]->translated_value);
    }

    public function testConcurrentGuardsAllowExactlyOneInsertAndOneVersionedUpdate(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $this->assertEqualsCanonicalizing(['saved', 'exists'], $this->runConcurrentWriters($id, 'missing'));

        $before = $this->service->find($reference, 'de', 'title');
        $this->assertEqualsCanonicalizing(['saved', 'conflict'], $this->runConcurrentWriters($id, $before->version));
        $after = $this->service->find($reference, 'de', 'title');
        $this->assertSame($before->id, $after->id);
        $this->assertNotSame($before->version, $after->version);
        $this->assertCount(1, $this->service->listTranslations($reference, 'de'));
    }

    public function testVersionGuardsAlsoProtectAgainstAnUnconditionalManualEdit(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $first     = $this->service->putIfMissing($reference, 'de', 'title', '');
        $this->assertSame('', $first?->translated_value);
        $this->assertNull($this->service->putIfMissing($reference, 'de', 'title', 'Imported'));
        $manual = $this->service->putMany($reference, 'de', ['title' => 'Manual edit'])[0];
        $this->assertNotSame($first->version, $manual->version);

        try {
            $this->service->put($reference, 'de', 'title', 'Old draft', expectedVersion: $first->version);
            $this->fail('A changed translation was overwritten.');
        } catch (TranslationVersionConflict) {
            $this->assertSame('Manual edit', $this->service->find($reference, 'de', 'title')?->translated_value);
        }
    }

    public function testGuardedWriteJoinsTheStorageTransaction(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $before    = $this->service->put($reference, 'de', 'title', 'Before');
        $db        = Database::connect('tests');
        $this->assertTrue($db->transBegin());

        try {
            $this->service->put($reference, 'de', 'title', 'Draft', expectedVersion: $before->version);
            $this->assertSame(1, $db->transDepth);
            $this->assertSame('Draft', $this->service->find($reference, 'de', 'title')?->translated_value);
        } finally {
            $this->assertTrue($db->transRollback());
        }
        $this->assertSame($before->version, $this->service->find($reference, 'de', 'title')?->version);
    }

    /**
     * @return list<string>
     */
    private function runConcurrentWriters(int $id, string $guard = ''): array
    {
        $children = [];
        $results  = [];

        try {
            foreach (['eins', 'zwei'] as $value) {
                $process = proc_open(
                    [PHP_BINARY, SUPPORTPATH . 'ConcurrentWrite.php', self::$database->portal['DBPrefix'], (string) $id, $value, $guard],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                );
                $this->assertIsResource($process);
                $children[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 5);
                $this->assertSame("ready\n", fgets($pipes[1]), stream_get_meta_data($pipes[1])['timed_out'] ? 'Worker timed out.' : '');
            }

            foreach ($children as [, $pipes]) {
                fwrite($pipes[0], "start\n");
            }

            foreach ($children as [$process, $pipes]) {
                stream_set_timeout($pipes[1], 10);
                stream_set_timeout($pipes[2], 10);
                $results[] = trim(stream_get_contents($pipes[1]));
                $message   = stream_get_contents($pipes[2]);
                $this->assertFalse(stream_get_meta_data($pipes[2])['timed_out'], 'Concurrent write timed out.');
                $this->assertSame(0, proc_close($process), $message);
            }
        } finally {
            foreach ($children as [$process, $pipes]) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }

                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
            }
        }

        return $results;
    }

    public function testRepositoryRollsBackIfTheWriteCannotFinish(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $listener  = function (Query $query): void {
            $sql = $query->getQuery();
            if (str_contains($sql, 'ON DUPLICATE KEY UPDATE') && str_contains($sql, $this->translations->table)) {
                throw new DatabaseException('Simulated failure after database write.');
            }
        };
        Events::on('DBQuery', $listener);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Titel', 'body' => 'Text']);
            $this->fail('The failed write returned successfully.');
        } catch (StorageFailure) {
            $this->assertSame(0, Database::connect('tests')->transDepth);
            $this->assertSame([], $this->service->listTranslations($reference));
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testRegisteredModelAliasUsesTheCanonicalSource(): void
    {
        $id        = $this->sourceRecords();
        $model     = new ArticleModel();
        $reference = $this->service->reference(new PortalModel(), $id);
        $this->service->put($reference, 'de', 'title', 'Titel');

        $aliasReference = $model->find($id)->translationReference();
        $this->assertSame($reference->dbConnection, $aliasReference->dbConnection);
        $this->assertSame($reference->entityType, $aliasReference->entityType);
        $this->assertSame($reference->entityId, $aliasReference->entityId);
        $this->assertSame('Titel', $model->find($id)->translated('title', 'de'));
    }

    public function testStaleWritePreservesManualTranslation(): void
    {
        $id        = $this->sourceRecords();
        $model     = new PortalModel();
        $reference = $this->service->reference($model, $id);
        $hashes    = $this->service->sourceHashes($reference, ['title']);
        $this->service->put($reference, 'de', 'title', 'Manuell');
        $model->update($id, ['title' => 'Nova verzija']);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Veraltet', 'body' => 'Text'], $hashes);
            $this->fail('The service accepted an obsolete source fingerprint.');
        } catch (SourceRevisionConflict) {
            $this->assertSame('Manuell', $this->service->find($reference, 'de', 'title')->translated_value);
            $this->assertNull($this->service->find($reference, 'de', 'body'));
        }
    }

    public function testSoftDeletedSourceRemainsStoredAndIsIneligibleForWrites(): void
    {
        $id        = $this->sourceRecords();
        $model     = new PortalModel();
        $reference = $this->service->reference($model, $id);
        $this->service->put($reference, 'de', 'title', 'Titel');
        $model->update($id, ['deleted_at' => '2026-12-18 00:00:00']);

        $this->assertCount(1, $this->service->listTranslations($reference));

        try {
            $this->service->put($reference, 'de', 'title', 'Änderung');
            $this->fail('The source query included a soft-deleted record.');
        } catch (SourceNotFound) {
            $this->assertSame(1, $this->service->deleteAll($reference));
        }
    }

    public function testInjectedUnsharedConnectionRequiresAnExplicitBinding(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->service->reference(new PortalModel(Database::connect('erp', false)), 42);
    }

    public function testReferenceResolvesInAFreshServiceWithoutDiscoveringOtherModels(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new ErpModel(), $id);
        $service   = single_service('translatable');

        $this->assertSame(ErpModel::class, $reference->modelClass);
        $service->put($reference, 'de', 'title', 'ERP Titel');
        $this->assertSame('ERP Titel', $this->service->find($reference, 'de', 'title')->translated_value);
    }

    public function testReferenceRejectsAConnectionThatDoesNotMatchTheAttributedModel(): void
    {
        $id = $this->sourceRecords();

        $this->expectException(InvalidTranslation::class);
        $this->service->put(new EntityReference('erp', 'articles', (string) $id, PortalModel::class), 'de', 'title', 'Titel');
    }

    public function testReferenceRejectsAnIdentityWithoutItsModel(): void
    {
        $this->expectException(InvalidTranslation::class);
        $this->service->find(new EntityReference('erp', 'articles', '42'), 'de', 'title');
    }

    public function testTwoModelsCannotClaimTheSameIdentityWithoutAnAlias(): void
    {
        $this->service->reference(new PortalModel(), 42);

        $this->expectException(InvalidDefinition::class);
        $this->service->reference(new ScopedPortalModel(), 42);
    }

    public function testTrustedFactoryCanReverseResolveAnInjectedConnection(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(InjectedPortalModel::forErpStorage(), $id);
        $row       = $this->service->put($reference, 'de', 'title', 'Ersatzteile');

        $this->assertSame('erp-catalog', $reference->dbConnection);
        $this->assertSame(TranslationService::sourceHash('bs', 'ERP'), $row->source_hash);
    }

    public function testHashUpgradeCommandUsesTheRegisteredSourceFactory(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(InjectedPortalModel::forErpStorage(), $id);
        $saved     = $this->service->put($reference, 'de', 'title', 'Ersatzteile');
        $legacy    = hash('sha256', '["v1","bs","ERP"]');
        $this->assertTrue(Database::connect('erp')->table($this->translations->table)
            ->where('id', $saved->id)->update(['source_hash' => $legacy]));

        CITestStreamFilter::registration();
        CITestStreamFilter::addOutputFilter();

        try {
            $status = service('commands')->run('translatable:upgrade-hashes', [InjectedPortalModel::class]);
            $this->assertSame(EXIT_SUCCESS, $status);
            $this->assertStringContainsString(lang('Translatable.sourceHashUpgradePass', [InjectedPortalModel::class, 1]), CITestStreamFilter::$buffer);
        } finally {
            CITestStreamFilter::removeOutputFilter();
        }

        $stored = $this->service->find($reference, 'de', 'title');
        $this->assertSame(TranslationService::sourceHash('bs', 'ERP'), $stored?->source_hash);
        $this->assertSame($saved->version, $stored->version);
    }

    public function testSourceScopeAppliesToPersistedWrites(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new ScopedPortalModel(), $id);

        $this->expectException(SourceNotFound::class);
        $this->service->put($reference, 'de', 'title', 'Titel');
    }

    public function testStringPrimaryKeysPreserveLeadingZerosAndCase(): void
    {
        $forge = Database::forge('portal');
        $forge->addField([
            'external_id' => ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
            'title'       => ['type' => 'TEXT'],
        ]);
        $forge->addPrimaryKey('external_id');
        $this->assertTrue($forge->createTable('external_articles'));

        $model = new StringKeyModel();

        foreach (['00042', '42', 'Ž', 'ž'] as $key) {
            $inserted = $model->withTranslations('de', ['title' => $key])
                ->insert(['external_id' => $key, 'title' => 'Original']);
            $this->assertSame($key, $inserted);
        }

        foreach (['00042', '42', 'Ž', 'ž'] as $key) {
            $reference = $this->service->reference($model, $key);
            $this->assertSame($key, $this->service->find($reference, 'de', 'title')->translated_value);
        }
    }

    public function testInvalidSubmissionDoesNotWriteAnyFields(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Titel', 'body' => chr(255)]);
            $this->fail('The service accepted invalid UTF-8.');
        } catch (InvalidTranslation) {
            $this->assertSame([], $this->service->listTranslations($reference));
        }
    }

    public function testTranslationValidationUsesModelRulesAndLocaleOverridesOnSubmittedFields(): void
    {
        $model     = new ValidatedArticleModel();
        $reference = $this->service->reference($model, $this->sourceRecords());

        // The field override permits empty body text. Model rules for omitted title do not run.
        $this->assertSame('', $this->service->putMany($reference, 'de', ['body' => ''])[0]->translated_value);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'X', 'body' => 'Updated']);
            $this->fail('The existing model rule was not applied to a translated title.');
        } catch (TranslationValidationFailed $failure) {
            $this->assertSame('de', $failure->locale);
            $this->assertSame(['title' => 'Supply a longer title.'], $failure->errors);
            $this->assertSame('', $this->service->find($reference, 'de', 'body')?->translated_value);
        }

        $this->assertSame('Longer than eight', $this->service->put($reference, 'de', 'body', 'Longer than eight')->translated_value);

        try {
            $this->service->put($reference, 'de-CH', 'body', 'Longer than eight');
            $this->fail('The locale override was not applied.');
        } catch (TranslationValidationFailed $failure) {
            $this->assertSame('de-CH', $failure->locale);
            $this->assertArrayHasKey('body', $failure->errors);
            $this->assertNull($this->service->find($reference, 'de-CH', 'body'));
        }
    }

    public function testTranslationValidationRunsBeforeTheModelWriteAndKeepsALocalizedDraft(): void
    {
        $model = new ValidatedArticleModel();
        $id    = $this->sourceRecords();

        try {
            $model->withTranslations('de', ['title' => 'Guter Titel'])
                ->withTranslations('de-CH', ['body' => 'Longer than eight'])
                ->update($id, ['title' => 'Original edit']);
            $this->fail('A model write ran before validating all translation locales.');
        } catch (TranslationValidationFailed $failure) {
            $this->assertSame('de-CH', $failure->locale);
            $this->assertSame('PORTAL', $model->find($id)->title);
            $this->assertSame([], $this->service->listTranslations($this->service->reference($model, $id)));
        }

        /** @var Article $article */
        $article       = $model->find($id);
        $article->body = 'Longer than eight';

        try {
            $model->saveLocalized($article, 'de-CH');
            $this->fail('The localized draft skipped translation validation.');
        } catch (TranslationValidationFailed $failure) {
            $this->assertArrayHasKey('body', $failure->errors);
            $this->assertSame('Longer than eight', $article->body);
        }
        $article->body = 'Kurz';
        $this->assertTrue($model->saveLocalized($article, 'de-CH'));
        $this->assertSame('Kurz', $article->translated('body', 'de-CH'));
    }

    public function testEntityReadsBatchLazilyAndKeepOriginalsAndCallbacks(): void
    {
        [$service, $model] = $this->entityIntegration();
        $ids               = $this->datasetRows(100);
        $reference         = $service->reference($model, $ids[0]);
        $service->putMany($reference, 'de', ['title' => 'Titel', 'body' => '']);
        $count    = 0;
        $listener = $this->translationSelectListener($count);

        try {
            $articles = $model->find($ids);
            $first    = $articles[0];
            $original = $first->toArray();
            $dirty    = $first->hasChanged();
            $this->assertCount(100, $articles);
            $this->assertSame('PORTAL', $first->title);
            $this->assertTrue($first->inspected);
            $this->assertSame(0, $count);
            $this->assertSame('PORTAL', $first->translated('title', 'bs'));
            $this->assertSame(0, $count);
            $this->assertSame('Titel', $first->getTranslation('title', 'de'));
            $this->assertSame(1, $count);

            foreach ($articles as $article) {
                $article->translated('title', 'de');
                $article->toLocalizedArray('de');
            }
            $this->assertSame('', $first->toLocalizedArray('de')['body']);
            $this->assertSame($original, $first->toArray());
            $this->assertSame($dirty, $first->hasChanged());
            $this->assertSame(1, $count);
            $this->assertNull($first->getTranslation('title', 'en'));
            $this->assertNull($articles[99]->getTranslation('body', 'en'));
            $this->assertSame(2, $count);

            $other = $model->where('article_id', $ids[1])->first();
            $this->assertInstanceOf(Article::class, $other);
            $this->assertNull($other->getTranslation('title', 'de'));
            $this->assertSame(3, $count);
            $this->assertSame([], $model->where('article_id', 0)->findAll());
            $this->assertSame(3, $count);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testCoverageReportsTheExactStatusAndTheLanguageDisplayed(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id                = $this->sourceRecords();
        $reference         = $service->reference($model, $id);
        $service->putMany($reference, 'de-CH', ['title' => 'Grüezi', 'body' => '']);
        $this->assertTrue($model->update($id, ['title' => 'Novi naslov']));
        $service->put($reference, 'de', 'title', 'Neuer Titel');

        /** @var Article $article */
        $article = $model->find($id);
        $count   = 0;
        $listen  = $this->translationSelectListener($count);

        try {
            $this->assertSame(TranslationStatusEnum::Source, $article->translationCoverage('title', 'bs')->status);
            $this->assertSame(0, $count);

            $coverage = $article->translationCoverage('title', 'de_ch');
            $this->assertSame(TranslationStatusEnum::Stale, $coverage->status);
            $this->assertSame('de-CH', $coverage->requestedLocale);
            $this->assertSame('de', $coverage->displayLocale);
            $this->assertSame('Neuer Titel', $article->translated('title', 'de-CH'));
            $this->assertSame(TranslationStatusEnum::Current, $article->translationCoverage('body', 'de-CH')->status);
            $this->assertSame('', $article->translated('body', 'de-CH'));
            $this->assertSame(2, $count);

            $coverage = $article->translationCoverage('title', 'en');
            $this->assertSame(TranslationStatusEnum::Missing, $coverage->status);
            $this->assertSame('bs', $coverage->displayLocale);
        } finally {
            Events::removeListener('DBQuery', $listen);
        }
    }

    public function testModelInsertSaveAndUpdateStoreTranslationsForTheNativeIds(): void
    {
        $model = new ArticleModel();
        $id    = $model
            ->withTranslations('de', ['title' => 'Titel', 'body' => 'Text'])
            ->withTranslations('ar', ['title' => 'عنوان'])
            ->insert(['title' => 'Izvor', 'body' => 'Sadržaj', 'language' => 'bs']);

        $this->assertNotFalse($id);
        $reference = $this->service->reference($model, $id);
        $this->assertCount(3, $this->service->listTranslations($reference));
        $this->assertSame('عنوان', $this->service->find($reference, 'ar', 'title')->translated_value);

        $article        = $model->find($id);
        $article->title = 'Novi izvor';
        $this->assertTrue($model->withTranslations('de', ['title' => 'Neuer Titel'])->save($article));
        $this->assertSame('Neuer Titel', $model->find($id)->translated('title', 'de'));
        $this->assertSame('Text', $model->find($id)->translated('body', 'de'));
        $this->assertSame('NOVI IZVOR', $model->find($id)->title);

        $this->assertTrue($model->withTranslations('de', ['title' => 'Überarbeitet'])->update($id, ['title' => 'Novi izvor']));
        $this->assertSame('Überarbeitet', $this->service->find($reference, 'de', 'title')->translated_value);

        $this->assertTrue($model->withTranslations('en', ['title' => 'Second'])->save(
            new Article(['title' => 'Drugi', 'language' => 'bs']),
        ));
        $second = $this->service->reference($model, $model->getInsertID());
        $this->assertSame('Second', $this->service->find($second, 'en', 'title')->translated_value);
        $this->assertNull($this->service->find($second, 'de', 'title'));
    }

    #[DataProvider('provideSaveLocalizedUsesTheSameLocaleAsReads')]
    public function testSaveLocalizedUsesTheSameLocaleAsReads(?string $defaultLocale, string $target, string $other): void
    {
        $this->translations->defaultLocale = $defaultLocale;
        [$service, $model]                 = $this->entityIntegration();

        /** @var Article $article */
        $article   = $model->find($this->sourceRecords());
        $reference = $article->translationReference();
        $original  = $article->toRawArray();
        $service->putMany($reference, $target, ['title' => 'Title', 'body' => 'Previous body']);

        $request = AppServices::incomingrequest(config(App::class), false);
        $request->setLocale('en');
        AppServices::injectMock('request', $request);
        $wasCli = is_cli();
        is_cli(false);

        try {
            $this->assertSame('Previous body', $article->getTranslation('body'));
            $article->body = 'Changed body text';
            $this->assertTrue($model->saveLocalized($article));
            $this->assertSame($original, $article->toRawArray());
            $this->assertFalse($article->hasChanged('body'));
            $this->assertSame('Changed body text', $article->getTranslation('body'));
            $this->assertSame('Title', $article->getTranslation('title'));
            $this->assertNull($service->find($reference, $other, 'body'));

            $article->body = 'Explicit translation';
            $this->assertTrue($model->saveLocalized($article, $other));
            $this->assertSame('Explicit translation', $article->getTranslation('body', $other));
            $this->assertSame('Izvorni tekst', $model->find($reference->entityId)->body);
            $this->assertSame('Changed body text', $service->find($reference, $target, 'body')->translated_value);

            /** @var Article $article */
            $article       = $model->find($reference->entityId);
            $article->body = 'Nova izvorna vrijednost';
            $this->assertTrue($model->save($article));
            $this->assertSame('Nova izvorna vrijednost', $model->find($reference->entityId)->body);
            $this->assertSame('Changed body text', $service->find($reference, $target, 'body')->translated_value);
        } finally {
            is_cli($wasCli);
            AppServices::resetSingle('request');
        }
    }

    /**
     * @return iterable<string, array{?string, string, string}>
     */
    public static function provideSaveLocalizedUsesTheSameLocaleAsReads(): iterable
    {
        yield 'package default' => ['de', 'de', 'en'];

        yield 'request locale' => [null, 'en', 'de'];
    }

    public function testNullableSourcePreservesNullAndTracksTheOriginalRevision(): void
    {
        $model = model(NullableArticleModel::class, false);
        $id    = $model->insert(['title' => 'Naslov', 'language' => 'bs', 'body' => null]);
        $ref   = $this->service->reference($model, $id);
        $hash  = TranslationService::sourceHash('bs', null);
        $this->assertSame(['body' => $hash], $this->service->sourceHashes($ref, ['body']));
        $stored = $this->service->putIfMissing($ref, 'en', 'body', '', $hash);
        $this->assertSame('', $model->find($id)->translated('body', 'en'));
        $this->service->put($ref, 'en', 'body', 'Optional note', $hash, $stored->version);
        $article = $model->find($id);
        $this->assertNull($article->translated('body', 'bs'));
        $this->assertSame('Optional note', $article->translated('body', 'en'));
        $this->assertTrue($this->service->delete($ref, 'en', 'body'));
        $this->assertNull($model->find($id)->translated('body', 'en'));

        $this->service->putMany($ref, 'en', ['body' => 'Draft', 'title' => 'Title']);
        $model->update($id, ['body' => 'Napomena']);
        $article = $model->find($id);
        $this->assertSame(TranslationStatusEnum::Stale, $article->translationCoverage('body', 'en')->status);
        $this->assertSame('Napomena', $article->translated('body', 'en'));
        $this->assertSame('Title', $article->translated('title', 'en'));

        $this->expectException(SourceRevisionConflict::class);
        $this->service->put($ref, 'en', 'body', 'Late edit', $hash);
    }

    public function testNullableSourceModelWritesRestoreNullAndRequireASelectedColumn(): void
    {
        $model = model(NullableArticleModel::class, false);
        $id    = $model->withTranslations('en', ['body' => 'Initial'])
            ->insert(['title' => 'Naslov', 'language' => 'bs', 'body' => null]);

        /** @var Article $article */
        $article = $model->find($id);
        $this->assertSame('Initial', $article->translated('body', 'en'));
        $article->body = 'Changed';
        $this->assertTrue($model->saveLocalized($article, 'en'));
        $this->assertNull($article->toRawArray()['body']);
        $this->assertFalse($article->hasChanged('body'));
        $this->assertSame('Changed', $article->translated('body', 'en'));
        $this->assertNull($model->find($id)->body);

        $partial       = $model->select('article_id, language')->find($id);
        $partial->body = 'Missing from source snapshot';
        $this->expectException(IncompleteProjection::class);
        $model->saveLocalized($partial, 'en');
    }

    public function testNullSourceStillRequiresExplicitOptIn(): void
    {
        $model = model(ArticleModel::class, false);
        $id    = $model->insert(['title' => 'Naslov', 'language' => 'bs', 'body' => null]);
        $ref   = $this->service->reference($model, $id);

        try {
            $this->service->putMany($ref, 'en', ['title' => 'Title', 'body' => 'Optional note']);
            $this->fail('A null source outside the allowlist was translated.');
        } catch (InvalidTranslation $error) {
            $this->assertSame(lang('Translatable.nullSource', ['body']), $error->getMessage());
            $this->assertSame([], $this->service->listTranslations($ref));
        }

        try {
            $this->service->putMany($ref, 'en', ['body' => 'Optional note'], ['body' => TranslationService::sourceHash('bs', 'Older text')]);
            $this->fail('A stale fingerprint hid the missing nullable declaration.');
        } catch (InvalidTranslation $error) {
            $this->assertSame(lang('Translatable.nullSource', ['body']), $error->getMessage());
        }
        $article       = $model->find($id);
        $article->body = 'Draft';
        $this->expectException(InvalidTranslation::class);
        $model->saveLocalized($article, 'en');
    }

    public function testSaveLocalizedInTheSourceLocaleUsesNativeModelValidationAndSave(): void
    {
        [, $model] = $this->entityIntegration();
        $id        = $this->sourceRecords();

        /** @var Article $article */
        $article = $model->find($id);
        $model->setValidationRule('body', 'required|min_length[3]');

        $article->body = 'X';
        $this->assertFalse($model->saveLocalized($article, 'bs'));
        $this->assertSame('Izvorni tekst', $model->find($id)->body);

        $article->body = 'Novi original';
        $this->assertTrue($model->saveLocalized($article, 'bs'));
        $this->assertSame('Novi original', $model->find($id)->body);
        $this->assertSame([], $this->service->listTranslations($article->translationReference()));
    }

    public function testSaveLocalizedUsesTheCliDefaultAndRejectsAnOlderSourceSnapshot(): void
    {
        $app                = new App();
        $app->defaultLocale = 'en';
        Factories::injectMock('config', App::class, $app);
        [$service, $model] = $this->entityIntegration();
        $id                = $this->sourceRecords();

        /** @var Article $article */
        $article   = $model->find($id);
        $reference = $article->translationReference();
        $service->put($reference, 'en', 'body', 'Existing translation');

        $article->body = 'Draft';
        $this->assertTrue($model->update($id, ['body' => 'Novi original']));

        try {
            $model->saveLocalized($article);
            $this->fail('An edit for an older source revision was saved.');
        } catch (SourceRevisionConflict) {
            $this->assertSame('Draft', $article->body);
            $this->assertSame('Existing translation', $service->find($reference, 'en', 'body')->translated_value);
        }

        /** @var Article $article */
        $article       = $model->find($id);
        $article->body = 'Revised translation';
        $this->assertTrue($model->saveLocalized($article));
        $this->assertSame('Revised translation', $service->find($reference, 'en', 'body')->translated_value);
    }

    public function testSaveLocalizedRejectsAnEditIfTheOriginalLanguageChanges(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id                = $this->sourceRecords();

        /** @var Article $article */
        $article       = $model->find($id);
        $article->body = 'Draft';
        $this->assertTrue($model->update($id, ['language' => 'en']));

        // Test the former source locale and the new source locale as edit targets.
        foreach (['bs', 'en'] as $locale) {
            try {
                $model->saveLocalized($article, $locale);
                $this->fail('An edit prepared for the former source language was saved.');
            } catch (SourceRevisionConflict) {
                $this->assertSame('Izvorni tekst', $model->find($id)->body);
                $this->assertSame([], $service->listTranslations($article->translationReference()));
            }
        }
    }

    public function testSaveLocalizedRejectsMixedChangesBeforeWriting(): void
    {
        [$service, $model] = $this->entityIntegration();

        /** @var Article $article */
        $article           = $model->find($this->sourceRecords());
        $article->body     = 'Draft';
        $article->language = 'de';

        try {
            $model->saveLocalized($article, 'en');
            $this->fail('An original field was included with a translation edit.');
        } catch (InvalidTranslation $exception) {
            $this->assertSame(lang('Translatable.mixedLocalizedWrite', ['language']), $exception->getMessage());
            $this->assertSame([], $service->listTranslations($article->translationReference()));
            $this->assertSame('Draft', $article->body);
            $this->assertSame('bs', $model->find($article->translationReference()->entityId)->language);
        }
    }

    public function testSaveLocalizedKeepsTheDraftWhenStorageFails(): void
    {
        [$service, $model] = $this->entityIntegration();

        /** @var Article $article */
        $article       = $model->find($this->sourceRecords());
        $reference     = $article->translationReference();
        $article->body = 'Draft';

        $missing        = clone $this->translations;
        $missing->table = 'unmigrated_translations';
        AppServices::injectMock('translatable', new TranslationService(new TranslationRepositoryResolver($missing), $missing));

        try {
            $model->saveLocalized($article, 'en');
            $this->fail('A translation write to a missing storage table succeeded.');
        } catch (StorageFailure) {
            $this->assertSame('Draft', $article->body);
            $this->assertTrue($article->hasChanged('body'));
            $this->assertSame([], $service->listTranslations($reference));
        } finally {
            AppServices::injectMock('translatable', $service);
        }

        $this->assertTrue($model->saveLocalized($article, 'en'));
        $this->assertSame('Draft', $service->find($reference, 'en', 'body')->translated_value);
    }

    public function testSaveLocalizedRequiresABoundEntity(): void
    {
        [, $model] = $this->entityIntegration();
        $article   = new Article(['article_id' => $this->sourceRecords(), 'body' => 'Draft']);

        $this->expectException(UnboundEntity::class);
        $model->saveLocalized($article, 'en');
    }

    public function testSaveLocalizedRejectsPreviouslySetModelAndBuilderData(): void
    {
        $id = $this->sourceRecords();

        foreach ([true, false] as $useModel) {
            $model = new ArticleModel();

            /** @var Article $article */
            $article       = $model->find($id);
            $article->body = 'Draft';
            ($useModel ? $model : $model->builder())->set('language', 'en');

            try {
                $model->saveLocalized($article, 'en');
                $this->fail('A localized entity save accepted data staged outside the entity.');
            } catch (InvalidTranslation $exception) {
                $this->assertSame(lang('Translatable.scopedModelWrite'), $exception->getMessage());
                $this->assertSame([], $this->service->listTranslations($article->translationReference()));
            }
        }
    }

    public function testFailedValidationDoesNotPassTranslationsToTheNextModelWrite(): void
    {
        $model = new ArticleModel();
        $model->setValidationRule('title', 'required|min_length[3]');
        $pending = $model->withTranslations('de', ['title' => 'Titel']);
        $this->assertFalse($pending->insert(['title' => 'X', 'language' => 'bs']));

        $id = $model->insert(['title' => 'Novi izvor', 'language' => 'bs']);
        $this->assertNotFalse($id);
        $this->assertNull($this->service->find($this->service->reference($model, $id), 'de', 'title'));

        $this->expectException(InvalidTranslation::class);
        $pending->update($id, ['title' => 'Izmjena']);
    }

    public function testScopedBuilderUpdateCannotAttachTranslationsToAnUnmatchedRow(): void
    {
        $model = new ArticleModel();
        $id    = $this->sourceRecords();

        try {
            $model->where('language', 'hr')->withTranslations('de', ['title' => 'Titel'])->update($id, ['title' => 'Izmjena']);
            $this->fail('The model accepted extra filters for a write with translations.');
        } catch (InvalidTranslation) {
            $reference = $this->service->reference(new ArticleModel(), $id);
            $this->assertNull($this->service->find($reference, 'de', 'title'));
            $this->assertSame('PORTAL', (new ArticleModel())->find($id)->title);
        }
    }

    public function testInvalidSourceHashRollsBackModelUpdateBeforeAnyLocaleIsWritten(): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);

        try {
            $model->withTranslations('de', ['title' => 'Titel'])
                ->withTranslations('en', ['title' => 'Title'], ['title' => TranslationService::sourceHash('bs', 'Portal')])
                ->update($id, ['title' => 'Novi izvor']);
            $this->fail('The model accepted a stale source fingerprint.');
        } catch (SourceRevisionConflict) {
            $this->assertSame('PORTAL', $model->find($id)->title);
            $this->assertSame([], $this->service->listTranslations($reference));
        }
    }

    public function testModelWriteRejectsAnAlteredBuilderTable(): void
    {
        $model = new ArticleModel();
        $model->builder()->from('unexpected_table', true);

        $this->expectException(InvalidTranslation::class);
        $model->withTranslations('de', ['title' => 'Titel'])->insert(['title' => 'Izvor', 'language' => 'bs']);
    }

    public function testBuilderTestModeCannotPublishTranslations(): void
    {
        $id        = $this->sourceRecords();
        $model     = new ArticleModel();
        $reference = $this->service->reference($model, $id);
        $model->builder()->testMode();

        try {
            $model->withTranslations('de', ['title' => 'Titel'])->update($id, ['title' => 'Izmjena']);
            $this->fail('A simulated write created a translation.');
        } catch (InvalidTranslation) {
            $this->assertSame([], $this->service->listTranslations($reference));
        }
    }

    public function testSeparateStorageRejectsAnOpenSourceTransaction(): void
    {
        $this->useSeparateStorage();
        $id    = $this->sourceRecords();
        $model = new ArticleModel();
        $db    = Database::connect('tests');
        $this->assertTrue($db->transBegin());

        try {
            $model->withTranslations('de', ['title' => 'Titel'])->update($id, ['title' => 'Izmjena']);
            $this->fail('The model accepted a write with an open transaction on a separate source connection.');
        } catch (InvalidTranslation) {
            $this->assertSame(1, $db->transDepth);
            $this->assertSame('PORTAL', $model->find($id)->title);
        } finally {
            $this->assertTrue($db->transRollback());
        }
    }

    #[DataProvider('provideTranslationWriteFailureRollsBackOwnedTransactions')]
    public function testTranslationWriteFailureRollsBackOwnedTransactions(bool $shared, string $expectedTitle): void
    {
        if (! $shared) {
            $this->useSeparateStorage();
        }

        $id        = $this->sourceRecords();
        $model     = new ArticleModel();
        $reference = $this->service->reference($model, $id);
        $listener  = function (Query $query): void {
            if (str_contains($query->getQuery(), 'ON DUPLICATE KEY UPDATE')
                && str_contains($query->getQuery(), $this->translations->table)
            ) {
                throw new DatabaseException('Simulated failure after the translation upsert.');
            }
        };
        Events::on('DBQuery', $listener);
        $onSaved = function (): never {
            $this->fail('A rolled-back write emitted translation.saved.');
        };
        Events::on(TranslationSaved::name(), $onSaved);

        try {
            $model->withTranslations('de', ['title' => 'Titel'])
                ->withTranslations('en', ['title' => 'Title'])
                ->update($id, ['title' => 'Novi izvor']);
            $this->fail('The storage failure was hidden.');
        } catch (StorageFailure) {
            $this->assertSame(0, $model->db->transDepth);
            $this->assertSame(0, Database::connect($shared ? 'tests' : 'localization')->transDepth);
            $this->assertSame([], $this->service->listTranslations($reference));
            $this->assertSame($expectedTitle, $model->find($id)->title);
        } finally {
            Events::removeListener('DBQuery', $listener);
            Events::removeListener(TranslationSaved::name(), $onSaved);
        }
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideTranslationWriteFailureRollsBackOwnedTransactions(): iterable
    {
        yield 'separate source already committed' => [false, 'NOVI IZVOR'];

        yield 'shared source rolled back with translations' => [true, 'PORTAL'];
    }

    #[DataProvider('provideModelWritesJoinAnExistingTransactionOnSharedStorage')]
    public function testModelWritesJoinAnExistingTransactionOnSharedStorage(bool $useCustomRepository): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $db        = Database::connect('tests');
        if ($useCustomRepository) {
            $native = new TranslationRepository(new TranslationModel($db, $this->translations));
            $custom = $this->createMock(ConnectionAwareTranslationRepositoryInterface::class);
            $custom->expects($this->once())->method('usesConnection')->with($this->identicalTo($db))->willReturn(true);
            $custom->expects($this->once())->method('upsertMany')->willReturnCallback($native->upsertMany(...));
            $custom->method('listTranslations')->willReturnCallback($native->listTranslations(...));
            $this->service = new TranslationService(new FixedRepositoryResolver($custom), $this->translations);
            AppServices::injectMock('translatable', $this->service);
        }
        $this->assertTrue($db->transBegin());

        try {
            $this->assertTrue($model->withTranslations('de', ['title' => 'Titel'])
                ->withTranslations('en', ['title' => 'Title'])
                ->update($id, ['title' => 'Novi izvor']));
            $this->assertSame(1, $db->transDepth);
            $this->assertCount(2, $this->service->listTranslations($reference));
            $this->assertSame('NOVI IZVOR', $model->find($id)->title);
        } finally {
            $this->assertTrue($db->transRollback());
        }

        $this->assertSame([], $this->service->listTranslations($reference));
        $this->assertSame('PORTAL', $model->find($id)->title);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideModelWritesJoinAnExistingTransactionOnSharedStorage(): iterable
    {
        yield 'built-in repository' => [false];

        yield 'custom repository' => [true];
    }

    public function testLocalizedValueFiltersAndOrdersBeforePagination(): void
    {
        $model   = new PortalModel();
        $current = $this->sourceRecords();
        $stale   = $this->sourceRecords();
        $missing = $this->sourceRecords();
        $ids     = [$current, $stale, $missing];
        $this->service->put($this->service->reference($model, $current), 'en', 'body', 'Windows');
        $this->service->put($this->service->reference($model, $stale), 'en', 'body', 'Garage');
        $model->update($stale, ['body' => 'Garaža']);
        $model->update($missing, ['body' => 'Vrata']);
        $value = $this->service->localizedValue($model, 'body', 'en');

        foreach (['Garaža', 'Vrata', 'Windows'] as $offset => $expected) {
            $page = $model->select('article_id')->select($value->with("{$value} AS display_text"))
                ->whereIn('article_id', $ids)
                ->orderBy((string) $value, 'ASC', false)
                ->paginate(1, 'localized', $offset + 1);

            $this->assertSame([$expected], array_column($page, 'display_text'));
            $this->assertSame(3, $model->pager->getTotal('localized'));
        }

        $this->assertSame([], $model->whereIn('article_id', $ids)->like($value, 'Garage')->findAll());
        $this->assertSame([], $model->where('article_id', $current)->like($value, 'Izvorni')->findAll());
        $page = $model->whereIn('article_id', $ids)->like($value, 'Vrata')->paginate(1, 'localized', 1);
        $this->assertSame($missing, (int) $page[0]['article_id']);
        $this->assertSame(1, $model->pager->getTotal('localized'));
    }

    public function testLocalizedValueConvertsTheOriginalOnlyOnRequest(): void
    {
        $model = new PortalModel();
        $id    = $this->sourceRecords();
        $model->update($id, ['body' => 'Vrata']);
        $value = $this->service->localizedValue($model, 'body', 'en');
        // The fallback fingerprint still converts the original for hashing. The displayed original is not collated.
        $this->assertStringNotContainsString('COLLATE', (string) $value);
        $this->assertSame($id, (int) $model->where('article_id', $id)->like($value, 'vrata')->first()['article_id']);

        $db    = $model->db;
        $table = $db->escapeIdentifiers($db->prefixTable('articles'));
        $db->query("ALTER TABLE {$table} MODIFY `body` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NULL");

        try {
            try {
                $model->where('article_id', $id)->like($value, 'vrata')->first();
                $this->fail('MySQL must reject mixed collations without a conversion.');
            } catch (DatabaseException $exception) {
                $this->assertStringContainsString('Illegal mix of collations', $exception->getMessage());
            }

            $converted = $this->service->localizedValue($model, 'body', 'en', convertOriginal: true);
            $this->assertStringContainsString('COLLATE utf8mb4_unicode_ci', (string) $converted);
            // The failed query leaves its conditions on the model builder, so use a fresh model.
            $this->assertSame($id, (int) (new PortalModel())->where('article_id', $id)->like($converted, 'vrata')->first()['article_id']);
        } finally {
            $db->query("ALTER TABLE {$table} MODIFY `body` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
        }
    }

    public function testLocalizedValueConvertsTheOriginalForTheFixedSourceLocale(): void
    {
        $model = model(SearchKeyModel::class, false);
        $this->assertTrue($model->builder()->insert(['external_id' => 'fixed', 'title' => 'Vrata']));

        $plain     = $this->service->localizedValue($model, 'title', 'bs');
        $converted = $this->service->localizedValue($model, 'title', 'bs', convertOriginal: true);
        $this->assertNull($model->where('external_id', 'fixed')->like($plain, 'vrata')->first());
        $this->assertSame('Vrata', $model->where('external_id', 'fixed')->like($converted, 'vrata')->first()['title']);
    }

    public function testLocalizedValuePreservesAliasesBoundSearchAndJsonEncoding(): void
    {
        $model  = new PortalModel();
        $id     = $this->sourceRecords();
        $second = $this->sourceRecords();
        $text   = "Čć 🏠 漢字\t\r\n\"a/b\" \x00\x1F\v\f\u{2028}\u{2029}\\u2028 \\";
        $model->update([$id, $second], ['language' => 'bs-Latn-BA', 'body' => $text]);
        $this->service->put($this->service->reference($model, $id), 'de-CH', 'body', "100%_! ' :language:");
        $this->service->put($this->service->reference($model, $second), 'de-CH', 'body', "100ab! ' :language:");

        $builder = $model->db->table('articles localized_row');
        $aliases = $model->db->aliasedTables;
        $value   = $this->service->localizedValue($model, 'body', 'DE_ch', 'localized_row');
        $this->assertSame($aliases, $model->db->aliasedTables);
        $rows = $builder->select($value->with("{$value} AS display_text"))
            ->whereIn('localized_row.article_id', [$id, $second])
            ->where('language', 'bs-Latn-BA')
            ->like($value, "100!%!_!! ' :language:")
            ->get()->getResultArray();

        $this->assertSame(["100%_! ' :language:"], array_column($rows, 'display_text'));
    }

    public function testLocalizedValueMatchesDeferredFallbackAndStalePolicies(): void
    {
        $this->translations->fallbackLocales = ['de-CH' => ['de', 'en']];
        $this->translations->defaultLocale   = 'de-CH';
        $model                               = new PortalModel();
        $id                                  = $this->sourceRecords();
        $ref                                 = $this->service->reference($model, $id);
        $this->service->put($ref, 'de-CH', 'body', 'Stale');
        $model->update($id, ['body' => 'Current']);
        $this->service->put($ref, 'de', 'body', '');
        $this->service->put($ref, 'en', 'body', 'Third');

        foreach (['fallback' => '', 'use_stale' => 'Stale'] as $policy => $expected) {
            $this->translations->stalePolicy = $policy;
            AppServices::resetSingle('translatable');
            $service = service('translatable');
            $value   = $service->localizedValue($model, 'body');
            $source  = $model->find($id);
            $this->assertSame($expected, $service->dataset($model, [$source])->localized()[0]['body']);
            $this->assertSame($expected, $model->select($value->with("{$value} AS display_text"))->find($id)['display_text']);
        }

        // Only the outer CASE compares the requested locale; each fallback keeps its own skip.
        $this->assertSame(1, substr_count((string) $value, "'de-CH' THEN"), (string) $value);
        $this->assertSame(2, substr_count((string) $value, 'THEN NULL ELSE'), (string) $value);

        $model->update($id, ['language' => 'de-CH']);
        $this->assertSame('Current', $model->select($value->with("{$value} AS display_text"))->find($id)['display_text']);
    }

    public function testNonCanonicalSourceLocaleIsRejected(): void
    {
        $model = new PortalModel();
        $id    = $this->sourceRecords();
        $model->update($id, ['language' => 'DE_ch']);
        $message = lang('Translatable.nonCanonicalSourceLocale', ['language', 'DE_ch', 'de-CH']);

        foreach ([
            fn (): mixed => $this->service->dataset($model, $model->asArray()->where('article_id', $id)->findAll())->localized('en'),
            fn (): mixed => $this->service->put($this->service->reference($model, $id), 'en', 'title', 'Title'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('A non-canonical source locale must be rejected.');
            } catch (InvalidTranslation $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testLocalizedValueDistinguishesMissingAndTranslatedNullSource(): void
    {
        $model = new PortalModel();
        $id    = $this->sourceRecords();
        $model->update($id, ['body' => null]);
        $value = $this->service->localizedValue($model, 'body', 'de');
        $this->assertNotNull($model->where($value->with("{$value} IS NULL"))->find($id));

        $repository = new TranslationRepository(new TranslationModel($model->db, $this->translations));
        $repository->upsertMany([new Translation([
            'entity_type'      => 'articles',
            'entity_id'        => (string) $id,
            'locale'           => 'de',
            'field_name'       => 'body',
            'translated_value' => 'Text',
            'source_locale'    => 'bs',
            'source_hash'      => TranslationService::sourceHash('bs', null),
        ])]);
        $this->assertSame('Text', $model->select($value->with("{$value} AS display_text"))->find($id)['display_text']);
        $model->update($id, ['body' => '']);
        $this->assertSame('', $model->select($value->with("{$value} AS display_text"))->find($id)['display_text']);
    }

    public function testLocalizedValueRejectsDifferentConnections(): void
    {
        $this->useSeparateStorage();
        $this->expectException(InvalidTranslation::class);
        $this->expectExceptionMessage(lang('Translatable.translationFilterConnection'));
        $this->service->localizedValue(new PortalModel(), 'title', 'de');
    }

    public function testLocalizedValueRejectsSqlInTableAlias(): void
    {
        $this->expectException(InvalidTranslation::class);
        $this->expectExceptionMessage(lang('Translatable.invalidIdentifier', ['tableAlias']));
        $this->service->localizedValue(new PortalModel(), 'title', 'de', 'article.body');
    }

    public function testWhereTranslationFiltersPrefixedModelsByStoredValueAndSource(): void
    {
        $id            = $this->sourceRecords();
        $otherId       = $this->sourceRecords();
        $otherLocaleId = $this->sourceRecords();
        $model         = new ArticleModel();
        $value         = "Titel ':language:' \\ 100%";

        $this->service->put($this->service->reference($model, $id), 'de-CH', 'title', $value);
        $this->service->put($this->service->reference($model, $otherLocaleId), 'en', 'title', $value);
        $this->service->put($this->service->reference(new ErpModel(), $otherId), 'de-CH', 'title', $value);
        $model->update($id, ['title' => 'Izmijenjeni original']);

        $query = $model->where('language', 'bs')->whereTranslation('title', $value, 'DE_ch');
        $this->assertSame($model, $query);
        $this->assertStringContainsString('EXISTS (SELECT 1', (clone $query->builder())->getCompiledSelect(false));

        $articles = $query->findAll();
        $this->assertSame([$id], array_map(static fn (Article $article): int => (int) $article->article_id, $articles));
        $this->assertSame('IZMIJENJENI ORIGINAL', $articles[0]->translated('title', 'de-CH'));
    }

    public function testLikeTranslationEscapesWildcardsAndPreservesJoinAliasesAndPagination(): void
    {
        $id      = $this->sourceRecords();
        $otherId = $this->sourceRecords();
        $model   = new ArticleModel();
        $this->service->put($this->service->reference($model, $id), 'de', 'title', '100%_! Beispiel');
        $this->service->put($this->service->reference($model, $otherId), 'de', 'title', '100ab! Beispiel');

        $articles = $model->select('articles.*')
            ->join('articles lookup_article', 'lookup_article.article_id = articles.article_id')
            ->likeTranslation('title', '100%_!', 'after', 'de')
            ->where('lookup_article.language', 'bs')
            ->paginate(1, 'translated', 1);

        $this->assertCount(1, $articles);
        $this->assertSame($id, (int) $articles[0]->article_id);
        $this->assertSame(1, $model->pager->getTotal('translated'));
    }

    public function testTranslationFiltersKeepTextualPrimaryKeysDistinct(): void
    {
        $model = new SearchKeyModel();

        foreach (['42', '00042', '42 ', 'Ž', 'ž'] as $id) {
            Database::connect('tests')->table('search_articles')->insert(['external_id' => $id, 'title' => 'Izvor']);
        }
        $this->service->put($this->service->reference($model, '42'), 'de', 'title', 'Numerisch');
        $this->service->put($this->service->reference($model, 'Ž'), 'de', 'title', 'Buchstabe');

        $this->assertSame(['42'], array_column($model->whereTranslation('title', 'Numerisch', 'de')->findAll(), 'external_id'));
        $this->assertSame(['Ž'], array_column($model->whereTranslation('title', 'Buchstabe', 'de')->findAll(), 'external_id'));
    }

    public function testTranslationFiltersKeepAdjacentBigintKeysDistinct(): void
    {
        $db    = Database::connect('tests');
        $model = new ArticleModel();
        $key   = '-9007199254740993';

        foreach ([$key, '-9007199254740992'] as $id) {
            $db->table('articles')->insert(['article_id' => $id, 'title' => 'Izvor', 'language' => 'bs']);
        }

        $this->service->put($this->service->reference($model, $key), 'de', 'title', 'Genau');
        $matches = $model->whereTranslation('title', 'Genau', 'de')->asArray()->findAll();

        $this->assertSame([$key], array_map(strval(...), array_column($matches, 'article_id')));
    }

    public function testTranslationFiltersRejectDifferentGroupsBeforeQuerying(): void
    {
        $this->useSeparateStorage();
        $model    = new ArticleModel();
        $queries  = 0;
        $listener = static function () use (&$queries): void {
            $queries++;
        };
        Events::on('DBQuery', $listener);

        try {
            foreach (['whereTranslation', 'likeTranslation'] as $filter) {
                try {
                    $model->{$filter}('title', 'Titel', locale: 'de');
                    $this->fail('Translation filters must reject a different database group.');
                } catch (InvalidTranslation $e) {
                    $this->assertSame(lang('Translatable.translationFilterConnection'), $e->getMessage());
                }
            }

            $this->assertSame(0, $queries);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testPutBatchReadsWritesAndReloadsInBoundedChunks(): void
    {
        $this->translations->batchSize = 25;
        $model                         = new ArticleModel();

        foreach ([1 => 1, 25 => 1, 51 => 3] as $count => $chunks) {
            $ids     = $this->datasetRows($count);
            $values  = array_fill_keys($ids, ['title' => 'Title', 'body' => '']);
            $queries = ['source' => 0, 'write' => 0, 'reload' => 0];
            $events  = [];
            $onQuery = static function (Query $query) use (&$queries): void {
                $sql = $query->getQuery();
                if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'articles')) {
                    $queries[str_contains($sql, 'stored_translations') ? 'reload' : 'source']++;
                } elseif (str_starts_with($sql, 'INSERT') && str_contains($sql, 'stored_translations')) {
                    $queries['write']++;
                }
            };
            $onSaved = function (TranslationSaved $event) use (&$events, $model): void {
                $this->assertSame(0, $model->db->transDepth);
                $events[] = $event->reference->entityId;
                $this->assertSame(['en' => ['title', 'body']], $event->fieldsByLocale);
            };
            Events::on('DBQuery', $onQuery);
            Events::on(TranslationSaved::name(), $onSaved);

            try {
                $saved = $this->service->putBatch($model, 'EN', $values);
            } finally {
                Events::removeListener('DBQuery', $onQuery);
                Events::removeListener(TranslationSaved::name(), $onSaved);
            }

            $this->assertSame(['source' => $chunks, 'write' => $chunks, 'reload' => $chunks], $queries);
            $this->assertSame($ids, array_keys($saved));
            $this->assertSame(array_map(strval(...), $ids), $events);
            $this->assertSame('', $saved[$ids[0]]['body']->translated_value);
        }
    }

    public function testPutBatchChecksGuardsAndPreservesOmittedFields(): void
    {
        $model   = new ArticleModel();
        [$a, $b] = $this->datasetRows(2);
        $model->update($b, ['language' => 'de']);
        $initial = $this->service->putBatch($model, 'en', [$a => ['title' => 'Old', 'body' => 'Keep']]);
        $title   = $initial[$a]['title'];
        $events  = [];
        $onSaved = static function (TranslationSaved $event) use (&$events): void {
            $events[] = [$event->reference->entityId, $event->kind, $event->fieldsByLocale];
        };
        Events::on(TranslationSaved::name(), $onSaved);

        try {
            $saved = $this->service->putBatch(
                $model,
                'en',
                [$a => ['title' => 'Updated'], $b => ['title' => 'Created', 'body' => 'Body']],
                [$a => ['title' => $title->source_hash]],
                [$a => ['title' => $title->version], $b => ['title' => null]],
            );
        } finally {
            Events::removeListener(TranslationSaved::name(), $onSaved);
        }

        $this->assertSame([
            [(string) $a, TranslationWriteKindEnum::Updated, ['en' => ['title']]],
            [(string) $b, TranslationWriteKindEnum::Upserted, ['en' => ['body']]],
            [(string) $b, TranslationWriteKindEnum::Created, ['en' => ['title']]],
        ], $events);

        $this->assertSame('Updated', $saved[$a]['title']->translated_value);
        $this->assertNotSame($title->version, $saved[$a]['title']->version);
        $this->assertSame('de', $saved[$b]['title']->source_locale);
        $this->assertSame('Body', $saved[$b]['body']->translated_value);
        $this->assertSame('Keep', $this->service->find($this->service->reference($model, $a), 'en', 'body')?->translated_value);

        foreach ([null, $title->version] as $guard) {
            try {
                $this->service->putBatch($model, 'en', [$a => ['title' => 'Conflict']], expectedVersions: [$a => ['title' => $guard]]);
                $this->fail('A mismatched translation guard must reject the batch.');
            } catch (BatchTranslationFailed $error) {
                $this->assertSame((string) $a, $error->entityId);
                $this->assertSame(['title'], $error->fields);
                $this->assertInstanceOf(TranslationVersionConflict::class, $error->getPrevious());
            }
        }

        $this->assertSame('Updated', $this->service->find($this->service->reference($model, $a), 'en', 'title')?->translated_value);
    }

    public function testPutBatchRejectsAConcurrentEditAfterItsSourceRead(): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $before    = $this->service->put($reference, 'en', 'title', 'Before');
        $other     = new TranslationRepository(new TranslationModel(Database::connect('portal'), $this->translations));
        $this->assertNotSame($model->db, Database::connect('portal'));
        $changed = false;
        $writer  = static function (Query $query) use (&$changed, $other, $before): void {
            if (! $changed && str_contains($query->getQuery(), 'articles')) {
                $changed                 = true;
                $draft                   = clone $before;
                $draft->translated_value = 'Concurrent';
                $other->updateIfVersion($draft, $before->version);
            }
        };
        Events::on('DBQuery', $writer);

        try {
            $this->service->putBatch($model, 'en', [$id => ['body' => 'Discard', 'title' => 'Draft']], expectedVersions: [$id => ['title' => $before->version]]);
            $this->fail('A concurrent edit must not be overwritten.');
        } catch (BatchTranslationFailed $error) {
            $this->assertInstanceOf(TranslationVersionConflict::class, $error->getPrevious());
        } finally {
            Events::removeListener('DBQuery', $writer);
        }

        $this->assertTrue($changed);
        $this->assertSame('Concurrent', $this->service->find($reference, 'en', 'title')?->translated_value);
        $this->assertNull($this->service->find($reference, 'en', 'body'));
    }

    public function testPutBatchRollsBackEarlierChunksAndJoinsCallerTransactions(): void
    {
        $this->translations->batchSize = 1;
        $model                         = new ArticleModel();
        [$a, $b]                       = $this->datasetRows(2);
        $values                        = [$a => ['title' => 'New'], $b => ['title' => 'Other']];
        $first                         = $this->service->reference($model, $a);
        $noEvent                       = function (): never {
            $this->fail('A failed or uncommitted batch must stay silent.');
        };
        Events::on(TranslationSaved::name(), $noEvent);

        try {
            try {
                $this->service->putBatch($model, 'en', $values, [$b => ['title' => str_repeat('a', 64)]]);
                $this->fail('Expected a source conflict in the last chunk.');
            } catch (BatchTranslationFailed $error) {
                $this->assertSame((string) $b, $error->entityId);
                $this->assertInstanceOf(SourceRevisionConflict::class, $error->getPrevious());
            }
            $this->assertNull($this->service->find($first, 'en', 'title'));

            $this->assertTrue($model->db->transBegin());

            try {
                $this->service->putBatch($model, 'en', $values);
                $this->assertSame('New', $this->service->find($first, 'en', 'title')?->translated_value);

                try {
                    $this->service->putBatch($model, 'en', $values, expectedVersions: [$b => ['title' => null]]);
                    $this->fail('A guarded create cannot overwrite an existing translation.');
                } catch (BatchTranslationFailed $error) {
                    $this->assertInstanceOf(TranslationVersionConflict::class, $error->getPrevious());
                    $this->assertSame(1, $model->db->transDepth);
                }
            } finally {
                $this->assertTrue($model->db->transRollback());
            }
        } finally {
            Events::removeListener(TranslationSaved::name(), $noEvent);
        }

        $this->assertNull($this->service->find($first, 'en', 'title'));
    }

    public function testPutBatchRejectsUnscopedInvalidOrDuplicateRecords(): void
    {
        $model   = new ScopedPortalModel();
        [$a, $b] = $this->datasetRows(2);
        $model->update($a, ['language' => 'en']);

        foreach ([
            [$model, 'de', [$a => ['title' => 'Text'], $b => ['title' => 'Hidden']], $b, SourceNotFound::class],
            [$model, 'en', [$a => ['body' => 'Original']], $a, InvalidTranslation::class],
            [$model, 'de', [$a => ['body' => 'One'], '0' . $a => ['body' => 'Two']], $a, InvalidTranslation::class],
            [new ValidatedArticleModel(), 'de-CH', [$b => ['body' => 'Far too long']], $b, TranslationValidationFailed::class],
        ] as [$source, $locale, $values, $id, $cause]) {
            try {
                $this->service->putBatch($source, $locale, $values);
                $this->fail('Invalid input must reject the batch.');
            } catch (BatchTranslationFailed $error) {
                $this->assertSame((string) $id, $error->entityId);
                $this->assertInstanceOf($cause, $error->getPrevious());
            }
        }
    }

    public function testPutBatchWritesRowsInIdentityOrder(): void
    {
        $model   = new ArticleModel();
        [$a, $b] = $this->datasetRows(2);
        $writes  = [];
        $onQuery = static function (Query $query) use (&$writes): void {
            if (str_starts_with($query->getQuery(), 'INSERT') && str_contains($query->getQuery(), 'stored_translations')) {
                $writes[] = $query->getQuery();
            }
        };
        Events::on('DBQuery', $onQuery);

        try {
            $this->service->putBatch($model, 'en', [$b => ['title' => 'B title', 'body' => 'B body'], $a => ['title' => 'A title']]);
        } finally {
            Events::removeListener('DBQuery', $onQuery);
        }

        // Overlapping batches lock duplicate keys in the same order regardless of the caller's order.
        $this->assertCount(1, $writes);
        $expected = ["{$a}\0title" => 'A title', "{$b}\0body" => 'B body', "{$b}\0title" => 'B title'];
        ksort($expected, SORT_STRING);
        $positions = array_map(static fn (string $value): int => (int) strpos($writes[0], "'{$value}'"), $expected);
        $sorted    = $positions;
        sort($sorted);
        $this->assertSame($sorted, array_values($positions), $writes[0]);
    }

    public function testPutBatchRejectsSeparateStorage(): void
    {
        $this->useSeparateStorage();
        $this->expectException(InvalidTranslation::class);
        $this->service->putBatch(new ArticleModel(), 'de', [1 => ['title' => 'Titel']]);
    }

    public function testDeleteBatchRemovesOnlyTheSelectedPairsInBoundedChunks(): void
    {
        $this->translations->batchSize = 25;
        $model                         = new ArticleModel();

        foreach ([1 => 1, 25 => 1, 51 => 3] as $count => $chunks) {
            $ids = $this->datasetRows($count);
            $this->service->putBatch($model, 'en', array_fill_keys($ids, ['title' => 'Title', 'body' => 'Body']));
            $this->service->putBatch($model, 'de', array_fill_keys($ids, ['title' => 'Titel']));
            // Alternate the cleared field so each record keeps the other one.
            $selected = [];

            foreach ($ids as $index => $id) {
                $selected[$id] = [$index % 2 === 0 ? 'title' : 'body'];
            }
            $queries = ['read' => 0, 'claim' => 0, 'delete' => 0];
            $events  = [];
            $onQuery = static function (Query $query) use (&$queries): void {
                $sql = $query->getQuery();
                if (str_contains($sql, 'stored_translations')) {
                    if (str_starts_with($sql, 'SELECT')) {
                        $queries['read']++;
                    } elseif (str_starts_with($sql, 'UPDATE')) {
                        $queries['claim']++;
                    } elseif (str_starts_with($sql, 'DELETE')) {
                        $queries['delete']++;
                    }
                }
            };
            $onDeleted = function (TranslationDeleted $event) use (&$events, $model): void {
                $this->assertSame(0, $model->db->transDepth);
                $events[] = [$event->reference->entityId, $event->locale, $event->field, $event->affectedRows];
            };
            Events::on('DBQuery', $onQuery);
            Events::on(TranslationDeleted::name(), $onDeleted);

            try {
                $deleted = $this->service->deleteBatch($model, 'EN', $selected);
            } finally {
                Events::removeListener('DBQuery', $onQuery);
                Events::removeListener(TranslationDeleted::name(), $onDeleted);
            }

            $this->assertSame(['read' => $chunks, 'claim' => $chunks, 'delete' => $chunks], $queries);
            $this->assertSame($selected, $deleted);
            $this->assertSame(array_map(static fn (int $id): array => [(string) $id, 'en', $selected[$id][0], 1], $ids), $events);

            foreach ($ids as $id) {
                $reference = $this->service->reference($model, $id);
                $kept      = $selected[$id][0] === 'title' ? 'body' : 'title';
                $this->assertNull($this->service->find($reference, 'en', $selected[$id][0]));
                $this->assertNotNull($this->service->find($reference, 'en', $kept));
                $this->assertSame('Titel', $this->service->find($reference, 'de', 'title')?->translated_value);
            }
        }
    }

    public function testDeleteBatchSkipsAbsentPairsAndKeepsOtherRecords(): void
    {
        $model   = new ArticleModel();
        [$a, $b] = $this->datasetRows(2);
        $this->service->putBatch($model, 'en', [$a => ['title' => 'A title', 'body' => 'A body'], $b => ['title' => 'B title', 'body' => 'B body']]);

        // Clearing title on one record and body on another preserves body on the first and title on the second.
        $this->assertSame([$a => ['title'], $b => ['body']], $this->service->deleteBatch($model, 'en', [$a => ['title'], $b => ['body']]));
        $this->assertSame('A body', $this->service->find($this->service->reference($model, $a), 'en', 'body')?->translated_value);
        $this->assertSame('B title', $this->service->find($this->service->reference($model, $b), 'en', 'title')?->translated_value);

        $deletes = 0;
        $onQuery = static function (Query $query) use (&$deletes): void {
            $deletes += (int) str_starts_with($query->getQuery(), 'DELETE');
        };
        $noEvent = function (): never {
            $this->fail('Absent translations must not be reported as deleted.');
        };
        Events::on('DBQuery', $onQuery);
        Events::on(TranslationDeleted::name(), $noEvent);

        try {
            $this->assertSame([], $this->service->deleteBatch($model, 'en', [$a => ['title'], $b => ['body']]));
            $this->assertSame([], $this->service->deleteBatch($model, 'en', []));
        } finally {
            Events::removeListener('DBQuery', $onQuery);
            Events::removeListener(TranslationDeleted::name(), $noEvent);
        }
        $this->assertSame(0, $deletes);

        // A partial batch reports only the stored pairs.
        $this->assertSame([$b => ['title']], $this->service->deleteBatch($model, 'en', [$a => ['title'], $b => ['title']]));
        $this->assertCount(1, $this->service->listTranslations($this->service->reference($model, $a)));
        $this->assertSame([], $this->service->listTranslations($this->service->reference($model, $b)));
    }

    public function testDeleteBatchChecksVersionsAndRollsBackEarlierChunks(): void
    {
        $this->translations->batchSize = 1;
        $model                         = new ArticleModel();
        [$a, $b]                       = $this->datasetRows(2);
        $saved                         = $this->service->putBatch($model, 'en', [$a => ['title' => 'A title', 'body' => 'A body'], $b => ['title' => 'B title']]);
        $first                         = $this->service->reference($model, $a);
        $noEvent                       = function (): never {
            $this->fail('A failed or uncommitted batch deletion must stay silent.');
        };
        Events::on(TranslationDeleted::name(), $noEvent);

        try {
            foreach ([$saved[$a]['title']->version, str_repeat('0', 32)] as $version) {
                try {
                    // The stale guard is in the last chunk, so the first chunk must be rolled back.
                    $this->service->deleteBatch($model, 'en', [$a => ['body'], $b => ['title']], [$b => ['title' => $version]]);
                    $this->fail('A mismatched guard must reject the batch.');
                } catch (BatchTranslationFailed $error) {
                    $this->assertSame((string) $b, $error->entityId);
                    $this->assertSame(['title'], $error->fields);
                    $this->assertInstanceOf(TranslationVersionConflict::class, $error->getPrevious());
                }
                $this->assertSame('A body', $this->service->find($first, 'en', 'body')?->translated_value);
            }

            try {
                $this->service->deleteBatch($model, 'de', [$a => ['title']], [$a => ['title' => $saved[$a]['title']->version]]);
                $this->fail('A guard for an absent translation is a conflict.');
            } catch (BatchTranslationFailed $error) {
                $this->assertInstanceOf(TranslationVersionConflict::class, $error->getPrevious());
            }

            $this->assertTrue($model->db->transBegin());

            try {
                $this->assertSame([$a => ['title', 'body']], $this->service->deleteBatch($model, 'en', [$a => ['title', 'body']], [$a => ['title' => $saved[$a]['title']->version]]));
                $this->assertNull($this->service->find($first, 'en', 'title'));
                $this->assertSame(1, $model->db->transDepth);
            } finally {
                $this->assertTrue($model->db->transRollback());
            }
        } finally {
            Events::removeListener(TranslationDeleted::name(), $noEvent);
        }

        $this->assertSame('A title', $this->service->find($first, 'en', 'title')?->translated_value);
        $this->assertSame('B title', $this->service->find($this->service->reference($model, $b), 'en', 'title')?->translated_value);
    }

    public function testDeleteBatchNeverRemovesAChangeMadeAfterItsRead(): void
    {
        $model = new ArticleModel();
        $other = new TranslationRepository(new TranslationModel(Database::connect('portal'), $this->translations));
        $edit  = static function (EntityReference $reference) use ($other): void {
            $current                 = $other->find($reference, 'en', 'title');
            $draft                   = clone $current;
            $draft->translated_value = 'Concurrent';
            $other->updateIfVersion($draft, $current->version);
        };
        $remove = static function (EntityReference $reference, string $field) use ($other): void {
            $other->delete($reference, 'en', $field);
        };

        foreach (['REPEATABLE READ', 'READ COMMITTED'] as $isolation) {
            $model->db->query("SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}");

            try {
                foreach ([
                    'guarded edit'      => [true, $edit, 'title', TranslationVersionConflict::class, 'Concurrent', 'Body'],
                    'unguarded edit'    => [false, $edit, null, StorageFailure::class, 'Concurrent', 'Body'],
                    'guarded removal'   => [true, static fn (EntityReference $reference) => $remove($reference, 'title'), 'title', TranslationVersionConflict::class, null, 'Body'],
                    'unguarded removal' => [false, static fn (EntityReference $reference) => $remove($reference, 'body'), null, StorageFailure::class, 'Before', null],
                ] as $case => [$guard, $change, $field, $expected, $title, $body]) {
                    $id        = $this->sourceRecords();
                    $reference = $this->service->reference($model, $id);
                    $version   = $this->service->put($reference, 'en', 'title', 'Before')->version;
                    $this->service->put($reference, 'en', 'body', 'Body');
                    $changed = false;
                    $writer  = static function (Query $query) use (&$changed, $change, $reference): void {
                        if (! $changed && str_starts_with($query->getQuery(), 'SELECT') && str_contains($query->getQuery(), 'stored_translations')) {
                            $changed = true;
                            $change($reference);
                        }
                    };
                    Events::on('DBQuery', $writer);

                    try {
                        $this->service->deleteBatch($model, 'en', [$id => ['title', 'body']], $guard ? [$id => ['title' => $version]] : []);
                        $this->fail("{$isolation}, {$case}: a change after the read must reject the batch.");
                    } catch (BatchTranslationFailed $error) {
                        $this->assertSame([(string) $id, [$field]], [$error->entityId, $error->fields], "{$isolation}, {$case}");
                        $this->assertInstanceOf($expected, $error->getPrevious(), "{$isolation}, {$case}");
                    } catch (StorageFailure $error) {
                        $this->assertSame($expected, $error::class, "{$isolation}, {$case}");
                    } finally {
                        Events::removeListener('DBQuery', $writer);
                    }

                    $this->assertTrue($changed, "{$isolation}, {$case}");
                    $this->assertSame($title, $this->service->find($reference, 'en', 'title')?->translated_value, "{$isolation}, {$case}");
                    $this->assertSame($body, $this->service->find($reference, 'en', 'body')?->translated_value, "{$isolation}, {$case}");
                }
            } finally {
                $model->db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
        }
    }

    public function testBatchIdsAreValidatedBeforeTheFirstChunk(): void
    {
        $this->translations->batchSize = 1;
        $model                         = new ArticleModel();
        $id                            = $this->sourceRecords();
        $reference                     = $this->service->reference($model, $id);
        $this->service->put($reference, 'en', 'title', 'Kept');
        $writes  = 0;
        $onQuery = static function (Query $query) use (&$writes): void {
            $writes += (int) preg_match('/\A(INSERT|UPDATE|DELETE)/', $query->getQuery());
        };
        Events::on('DBQuery', $onQuery);
        $this->assertTrue($model->db->transBegin());

        try {
            foreach (['18446744073709551616' => InvalidTranslation::class, 'x1' => InvalidTranslation::class] as $invalid => $cause) {
                foreach ([
                    fn () => $this->service->deleteBatch($model, 'en', [$id => ['title'], $invalid => ['title']]),
                    fn () => $this->service->putBatch($model, 'en', [$id => ['title' => 'Changed'], $invalid => ['title' => 'Other']]),
                ] as $batch) {
                    try {
                        $batch();
                        $this->fail('An invalid ID must reject the batch before the first chunk.');
                    } catch (BatchTranslationFailed $error) {
                        $this->assertSame([(string) $invalid, ['title']], [$error->entityId, $error->fields]);
                        $this->assertInstanceOf($cause, $error->getPrevious());
                    }
                }
            }
            $this->assertSame(0, $writes);
            $this->assertSame('Kept', $this->service->find($reference, 'en', 'title')?->translated_value);
        } finally {
            Events::removeListener('DBQuery', $onQuery);
            $this->assertTrue($model->db->transRollback());
        }
    }

    public function testDeleteBatchRejectsInvalidOrDuplicateSelections(): void
    {
        $model   = new ArticleModel();
        [$a, $b] = $this->datasetRows(2);
        $version = $this->service->put($this->service->reference($model, $a), 'en', 'title', 'Kept')->version;

        foreach ([
            [[$a => ['title', 'title']], [], InvalidTranslation::class],
            [[$a => ['title'], '0' . $a => ['body']], [], InvalidTranslation::class],
            [[$a => ['language']], [], InvalidTranslation::class],
            [[$a => []], [], InvalidTranslation::class],
            [[$a => ['title' => 'title']], [], InvalidTranslation::class],
            [[$a => ['title']], [$a => ['body' => $version]], InvalidTranslation::class],
            [[$a => ['title']], [$a => ['title' => 'stale']], InvalidTranslation::class],
        ] as [$fields, $guards, $cause]) {
            try {
                $this->service->deleteBatch($model, 'en', $fields, $guards);
                $this->fail('Invalid input must reject the batch deletion.');
            } catch (BatchTranslationFailed $error) {
                $this->assertSame((string) $a, $error->entityId);
                $this->assertInstanceOf($cause, $error->getPrevious());
            }
        }

        try {
            $this->service->deleteBatch($model, 'en', [$a => ['title']], [$b => ['title' => $version]]);
            $this->fail('Guards must identify submitted records.');
        } catch (InvalidTranslation $error) {
            $this->assertSame(lang('Translatable.invalidTranslationBatch'), $error->getMessage());
        }

        $this->assertSame('Kept', $this->service->find($this->service->reference($model, $a), 'en', 'title')?->translated_value);
    }

    public function testDeleteBatchRejectsSeparateStorage(): void
    {
        $this->useSeparateStorage();
        $this->expectExceptionMessage(lang('Translatable.batchDeletionStorage'));
        $this->service->deleteBatch(new ArticleModel(), 'de', [1 => ['title']]);
    }

    /**
     * A custom resolver that keeps the translations on a connection other than the source's.
     */
    private function useSeparateStorage(): void
    {
        $repository    = new TranslationRepository(new TranslationModel(Database::connect('localization'), $this->translations));
        $this->service = new TranslationService(new FixedRepositoryResolver($repository), $this->translations);
        AppServices::injectMock('translatable', $this->service);
    }

    public function testBatchAndSqlProjectionRespectOptionalNullSources(): void
    {
        $model = model(NullableArticleModel::class, false);
        $id    = $this->sourceRecords();
        $model->update($id, ['body' => null]);
        $this->service->putBatch($model, 'en', [$id => ['body' => 'New text']]);
        $value = $this->service->localizedValue($model, 'body', 'en');
        $query = static fn (): string => $model->select($value->with("{$value} AS displayed"))->asArray()->find($id)['displayed'];
        $this->assertSame('New text', $query());
        $model->update($id, ['body' => 'Izvor']);
        $this->assertSame('Izvor', $query());
    }

    public function testDeferredFallbackStalenessAndRefresh(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id                = $this->sourceRecords();
        $reference         = $service->reference($model, $id);
        $service->putMany($reference, 'de', ['title' => 'Titel', 'body' => 'Text']);
        $model->update($id, ['title' => 'Verzija 2']);

        $entity = $model->find($id);
        $this->assertNull($entity->getTranslation('title', 'de'));
        $this->assertNull($entity->getTranslation('body', 'de-CH'));
        $this->assertSame('Text', $entity->translated('body', 'de-CH'));
        $this->assertSame('VERZIJA 2', $entity->translated('title', 'de-CH'));
        $dataset = $service->dataset($model, $model->asArray()->where('article_id', $id)->findAll());
        $this->assertSame('Verzija 2', $dataset->localized('de')[0]['title']);
        $service->put($reference, 'de', 'title', 'Neu');
        $this->assertSame('Verzija 2', $dataset->localized('de')[0]['title']);
        $dataset->refresh();
        $this->assertSame('Neu', $dataset->localized('de')[0]['title']);

        $this->translations->stalePolicy = 'use_stale';
        $this->entityIntegration();
        $model->update($id, ['language' => 'hr']);
        $this->assertSame('Neu', $model->find($id)->translated('title', 'de'));
    }

    public function testCopyCurrentTranslationsToIndependentDrafts(): void
    {
        $this->translations->stalePolicy  = 'use_stale';
        $model                            = model(PortalModel::class, false);
        $service                          = $this->service;
        [$first, $second, $draft, $other] = $this->datasetRows(4);
        $copies                           = [$first => $draft, $second => $other];
        $source                           = $service->putBatch($model, 'en', [
            $first  => ['body' => '', 'title' => 'Old'],
            $second => ['body' => 'Second'],
        ]);
        $model->update($first, ['title' => 'Changed']);
        $rows     = $model->find([$first, $second]);
        $dataset  = $service->dataset($model, $rows);
        $count    = 0;
        $listener = $this->translationSelectListener($count);

        try {
            $values = $hashes = $versions = [];

            foreach ($rows as $row) {
                $id          = (int) $row['article_id'];
                $destination = $copies[$id];
                $ref         = $service->reference($model, $id);

                foreach (['title', 'body'] as $field) {
                    if ($dataset->coverage($ref, $field, 'en')->status !== TranslationStatusEnum::Current) {
                        continue;
                    }
                    $values[$destination][$field]   = $dataset->getTranslation($ref, $field, 'en');
                    $hashes[$destination][$field]   = TranslationService::sourceHash($row['language'], $row[$field]);
                    $versions[$destination][$field] = null;
                }
            }
            $this->assertSame(1, $count);
            $this->assertSame([$draft => ['body' => ''], $other => ['body' => 'Second']], $values);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }

        $db = $model->db;
        $this->assertTrue($db->transBegin());

        try {
            $saved = $service->putBatch($model, 'en', $values, $hashes, $versions);
            $this->assertNotSame($source[$first]['body']->version, $saved[$draft]['body']->version);
            $this->assertSame('', $saved[$draft]['body']->translated_value);
            $this->assertSame('Second', $saved[$other]['body']->translated_value);
            $this->assertNull($service->find($service->reference($model, $draft), 'en', 'title'));
        } finally {
            $this->assertTrue($db->transRollback());
        }
        $this->assertNull($service->find($service->reference($model, $draft), 'en', 'body'));

        $edited = $service->reference($model, $other);
        $service->put($edited, 'en', 'body', 'Manual revision');

        try {
            $service->putBatch($model, 'en', $values, $hashes, $versions);
            $this->fail('A copy retry must preserve an independent edit.');
        } catch (BatchTranslationFailed $failure) {
            $this->assertInstanceOf(TranslationVersionConflict::class, $failure->getPrevious());
        }
        $this->assertSame('Manual revision', $service->find($edited, 'en', 'body')->translated_value);
        $this->assertNull($service->find($service->reference($model, $draft), 'en', 'body'));

        // The destination fingerprint protects the copy without locking the originals.
        $model->update($draft, ['body' => 'Edited destination']);

        try {
            $service->putBatch($model, 'en', [$draft => $values[$draft]], [$draft => $hashes[$draft]], [$draft => $versions[$draft]]);
            $this->fail('A changed destination must reject the copied translation.');
        } catch (BatchTranslationFailed $failure) {
            $this->assertSame((string) $draft, $failure->entityId);
            $this->assertInstanceOf(SourceRevisionConflict::class, $failure->getPrevious());
        }
        $this->assertNull($service->find($service->reference($model, $draft), 'en', 'body'));
    }

    public function testChunkCountDeduplicatesIdsAndKeepsSourcesSeparate(): void
    {
        $ids      = $this->datasetRows(1200);
        $model    = new PortalModel();
        $rows     = $model->find($ids);
        $count    = 0;
        $listener = $this->translationSelectListener($count);

        try {
            $dataset = $this->service->dataset($model, [...$rows, $rows[0]]);
            $dataset->preload('de');
            $dataset->preload('DE');
            $this->assertCount(1201, $dataset->localized('de'));
            $this->assertSame(3, $count);

            $id  = $this->sourceRecords();
            $erp = new ErpModel();
            $this->service->put($this->service->reference($erp, $id), 'de', 'title', 'ERP Titel');
            $mixed = $this->service->datasetFrom([
                ['model' => $model, 'rows' => [$model->find($id)]],
                ['model' => $erp, 'rows' => [(object) $erp->find($id)]],
            ]);
            $local = $mixed->localized('de');
            $this->assertSame('Portal', $local[0]['title']);
            $this->assertSame('ERP Titel', $local[1]['title']);
            $this->assertSame(6, $count); // One upsert readback and two dataset groups.
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testProjectionDoesNotTreatAnOmittedFieldAsNull(): void
    {
        [, $model] = $this->entityIntegration();
        $id        = $this->sourceRecords();
        $article   = $model->select('article_id, title, language')->find($id);
        $this->assertSame('PORTAL', $article->title);
        $this->expectException(IncompleteProjection::class);
        $article->translated('body', 'de');
    }

    public function testCloneAndSerializedEntityLoseTheirTranslationBinding(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id                = $this->sourceRecords();
        $article           = $model->find($id);
        $service->put($article->translationReference(), 'de', 'title', 'Private translation');
        $this->assertSame('Private translation', $article->translated('title', 'de'));
        $serialized = serialize($article);
        $this->assertStringNotContainsString('Private translation', $serialized);

        foreach ([clone $article, unserialize($serialized)] as $detached) {
            $this->assertSame($article->toArray(), $detached->toArray());

            try {
                $detached->translationReference();
                $this->fail('The entity still points to the original dataset.');
            } catch (UnboundEntity) {
                $this->assertSame('PORTAL', $detached->title);
            }
        }
    }

    /**
     * @return array{TranslationService, ArticleModel}
     */
    private function entityIntegration(): array
    {
        $this->translations->fallbackLocales = ['de-CH' => ['de']];
        // Fallback policy is validated when the service is constructed.
        $service = single_service('translatable');
        AppServices::injectMock('translatable', $service);

        return [$service, new ArticleModel()];
    }

    private function translationSelectListener(int &$count): Closure
    {
        $listener = function (Query $query) use (&$count): void {
            $sql = $query->getQuery();
            if (preg_match('/\bSELECT\b/i', $sql) === 1 && str_contains($sql, $this->translations->table)) {
                $count++;
            }
        };
        Events::on('DBQuery', $listener);

        return $listener;
    }

    /**
     * @return list<int>
     */
    private function datasetRows(int $count): array
    {
        $start = random_int(1, 2_000_000_000 - $count);
        $ids   = range($start, $start + $count - 1);
        Database::connect('portal')->table('articles')->insertBatch(array_map(
            static fn (int $id): array => ['article_id' => $id, 'title' => 'Portal', 'body' => 'Body', 'language' => 'bs'],
            $ids,
        ));

        return $ids;
    }

    public function testEntityReadsReportRequestedTranslationsForGuardedWrites(): void
    {
        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $stored    = $this->service->put($reference, 'de', 'title', 'Portal DE');
        $this->assertTrue($model->builder()->where('article_id', $id)->update(['title' => 'Portal neu']));

        $events   = [];
        $listener = static function (TranslationsRequested $event) use (&$events): void {
            $events[] = $event;
        };
        Events::on(TranslationsRequested::name(), $listener);

        try {
            $article = $model->find($id);
            $this->assertNull($article->getTranslation('title', 'de'));
            $this->assertNull($article->getTranslation('body', 'de'));
            $this->assertSame([], $events);

            Events::trigger('post_system');
            $this->assertCount(1, $events);
            [$title, $body] = $events[0]->translations;
            $hashes         = $this->service->sourceHashes($reference, ['title', 'body']);
            $this->assertSame([TranslationStatusEnum::Stale, $stored->version, $hashes['title']], [$title->status, $title->storedVersion, $title->sourceHash]);
            $this->assertSame([TranslationStatusEnum::Missing, null, $hashes['body']], [$body->status, $body->storedVersion, $body->sourceHash]);
            // ArticleModel is an alias, so the reference names the registered model.
            $this->assertSame([PortalModel::class, 'de'], [$body->reference->modelClass, $body->locale]);

            // An editor updates the stale title before the worker runs. The source hash still matches.
            $this->service->put($reference, 'de', 'title', 'Redaktion');

            // The reported fingerprint and version guard the translations a worker writes back.
            try {
                $this->service->put($title->reference, $title->locale, $title->field, 'Portal neu DE', $title->sourceHash, $title->storedVersion);
                $this->fail('The worker overwrote the editor\'s translation.');
            } catch (TranslationVersionConflict) {
                $this->assertSame('Redaktion', $this->service->find($reference, 'de', 'title')?->translated_value);
            }
            $this->assertNotNull($this->service->putIfMissing($body->reference, $body->locale, $body->field, 'Quelltext', $body->sourceHash));

            $article = $model->find($id);
            $this->assertSame(['Redaktion', 'Quelltext'], [$article->getTranslation('title', 'de'), $article->getTranslation('body', 'de')]);
            Events::trigger('post_system');
            $this->assertCount(1, $events);
        } finally {
            Events::removeListener(TranslationsRequested::name(), $listener);
        }
    }

    private function sourceRecords(): int
    {
        $id = random_int(1, 2_000_000_000);

        foreach (['portal' => 'Portal', 'erp' => 'ERP'] as $group => $title) {
            $this->assertTrue(Database::connect($group)->table('articles')->insert([
                'article_id' => $id,
                'title'      => $title,
                'body'       => 'Izvorni tekst',
                'language'   => 'bs',
            ]));
        }

        return $id;
    }
}

#[TranslationAttribute(key: 'portal_catalog', fields: ['title', 'body'], sourceLocaleField: 'language', sourceConnection: 'catalog', sourceFactory: [self::class, 'bind'])]
final class CatalogPortalArticle extends PortalModel
{
    public static function bind(): self
    {
        return new self(Database::connect('portal'));
    }
}

#[TranslationAttribute(key: 'erp_catalog', fields: ['title', 'body'], sourceLocaleField: 'language', sourceConnection: 'catalog', sourceFactory: [self::class, 'bind'])]
final class CatalogErpArticle extends PortalModel
{
    public static function bind(): self
    {
        return new self(Database::connect('erp'));
    }
}
