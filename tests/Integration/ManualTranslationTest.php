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
use Config\Database;
use Config\Services as AppServices;
use Error;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\Tests\Support\Article;
use Maniaba\Translatable\Tests\Support\ArticleModel;
use Maniaba\Translatable\Tests\Support\ErpModel;
use Maniaba\Translatable\Tests\Support\InjectedPortalModel;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\Tests\Support\ScopedPortalModel;
use Maniaba\Translatable\Tests\Support\SearchKeyModel;
use Maniaba\Translatable\Tests\Support\StringKeyModel;
use Maniaba\Translatable\Tests\Support\TestDatabase;
use Maniaba\Translatable\TranslationService;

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
        Events::simulate(false);
        if (! getenv('TRANSLATABLE_MYSQL_SOCKET') && ! getenv('TRANSLATABLE_MYSQL_HOST')) {
            $this->markTestSkipped('Set TRANSLATABLE_MYSQL_HOST or TRANSLATABLE_MYSQL_SOCKET for the MySQL integration suite.');
        }

        $initialize = self::$database === null;
        self::$database ??= new TestDatabase('tr_' . bin2hex(random_bytes(5)) . '_');
        Factories::injectMock('config', Database::class, self::$database);

        $this->translations                   = new Translatable();
        $this->translations->DBGroup          = 'localization';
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

            $this->assertTrue(service('migrations')->setNamespace('Maniaba\\Translatable')->latest('localization'));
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

    public function testWritesJoinTheOwnersTransaction(): void
    {
        $id        = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $db        = Database::connect('localization');
        $this->assertTrue($db->transBegin());

        try {
            $this->service->putMany($reference, 'ar', ['title' => 'أهلاً', 'body' => 'مثال']);
            $this->assertSame(1, $db->transDepth);
            $this->assertCount(2, $this->service->listTranslations($reference));
            $observer = Database::connect('localization', false);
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
        $db        = Database::connect('localization');

        $missing        = clone $this->translations;
        $missing->table = 'unmigrated_translations';
        $service        = new TranslationService(new TranslationRepository(new TranslationModel($missing)), $missing);
        $this->assertTrue($db->transBegin());

        try {
            $service->find($reference, 'de', 'title');
            $this->fail('A failed query must report a storage failure.');
        } catch (StorageFailure) {
            $this->assertFalse($db->transStatus());
            $this->assertSame(1, $db->transDepth);
        } finally {
            $this->assertTrue($db->transRollback());
            $db->resetTransStatus();
        }

        $this->assertSame($stored->id, $this->service->find($reference, 'de', 'title')->id);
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

    public function testTranslationDatesAreReadAsUtcAndPreserveMicrosecondsOnUpsert(): void
    {
        $reference = $this->service->reference(new PortalModel(), $this->sourceRecords());
        $timezone  = date_default_timezone_get();
        date_default_timezone_set('Europe/Sarajevo');

        try {
            $created = '2026-12-18 10:20:30.123456';
            $updated = '2026-12-18 10:20:32.654321';

            $entity = new Translation(['created_at' => $created, 'updated_at' => null]);
            $this->assertSame($created . ' UTC', $entity->created_at?->format('Y-m-d H:i:s.u T'));
            $this->assertNull($entity->updated_at);
            $this->assertFalse(isset($entity->updated_at));
            $entity->updated_at = Time::parse('2026-12-18 11:20:32.654321', 'Europe/Sarajevo');
            $this->assertSame($updated . ' UTC', $entity->updated_at?->format('Y-m-d H:i:s.u T'));
            $this->assertTrue(isset($entity->updated_at));

            Time::setTestNow($created, 'UTC');
            $this->service->put($reference, 'de', 'title', 'Titel');
            Time::setTestNow($updated, 'UTC');
            $translation = $this->service->put($reference, 'de', 'title', 'Neuer Titel');

            $this->assertInstanceOf(Time::class, $translation->created_at);
            $this->assertInstanceOf(Time::class, $translation->updated_at);
            $this->assertSame('UTC', $translation->created_at->getTimezone()->getName());
            $this->assertSame('UTC', $translation->updated_at->getTimezone()->getName());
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
        $children  = [];

        try {
            foreach (['eins', 'zwei'] as $value) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__ . '/../Support/ConcurrentWrite.php', self::$database->localization['DBPrefix'], (string) $id, $value],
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
                stream_set_timeout($pipes[2], 10);
                $message = stream_get_contents($pipes[2]);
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

        $saved = $this->service->listTranslations($reference, 'de');
        $this->assertCount(2, $saved);
        $this->assertContains($saved[0]->translated_value, ['eins', 'zwei']);
        $this->assertSame($saved[0]->translated_value, $saved[1]->translated_value);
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
            $this->assertSame(0, Database::connect('localization')->transDepth);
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

    public function testSeparateStorageRollsBackAllLocalesIfTheWriteCannotFinish(): void
    {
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

        try {
            $model->withTranslations('de', ['title' => 'Titel'])
                ->withTranslations('en', ['title' => 'Title'])
                ->update($id, ['title' => 'Novi izvor']);
            $this->fail('The storage failure was hidden.');
        } catch (StorageFailure) {
            $this->assertSame([], $this->service->listTranslations($reference));
            $this->assertSame('NOVI IZVOR', $model->find($id)->title);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testModelWritesJoinAnExistingTransactionOnSharedStorage(): void
    {
        $this->useSharedStorage();

        $model     = new ArticleModel();
        $id        = $this->sourceRecords();
        $reference = $this->service->reference($model, $id);
        $db        = Database::connect('tests');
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

    public function testWhereTranslationFiltersPrefixedModelsByStoredValueAndSource(): void
    {
        $this->useSharedStorage();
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
        $this->useSharedStorage();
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
        $this->useSharedStorage();
        $forge = Database::forge('tests');
        $forge->addField([
            'external_id' => ['type' => 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin'],
            'title'       => ['type' => 'TEXT'],
        ]);
        $forge->addPrimaryKey('external_id');
        $this->assertTrue($forge->createTable('search_articles'));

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
        $this->useSharedStorage();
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

    private function useSharedStorage(): void
    {
        $this->translations->DBGroup = 'tests';
        $this->translations->table   = 'shared_translations';
        $migration                   = AppServices::migrations(null, null, false);
        $this->assertTrue($migration->setNamespace('Maniaba\\Translatable')->latest('tests'));
        AppServices::resetSingle('translatable');
        $this->service = service('translatable');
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
