<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Query;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\Tests\Support\Article;
use Maniaba\Translatable\Tests\Support\ArticleModel;
use Maniaba\Translatable\Tests\Support\ErpModel;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\Tests\Support\TestDatabase;
use Maniaba\Translatable\TranslationService;

final class ManualTranslationTest extends CIUnitTestCase
{
    private Translatable $translations;
    private TranslationService $service;
    private static ?TestDatabase $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        \Config\Services::resetSingle('translatable');
        Events::simulate(false);
        if (! getenv('TRANSLATABLE_MYSQL_SOCKET') && ! getenv('TRANSLATABLE_MYSQL_HOST')) {
            self::markTestSkipped('Set TRANSLATABLE_MYSQL_HOST or TRANSLATABLE_MYSQL_SOCKET for the MySQL integration suite.');
        }

        $initialize = self::$database === null;
        self::$database ??= new TestDatabase('tr_' . bin2hex(random_bytes(5)) . '_');
        Factories::injectMock('config', Database::class, self::$database);

        $this->translations = new Translatable();
        $this->translations->DBGroup = 'localization';
        $this->translations->table = 'stored_translations';
        $binding = ['fields' => ['title', 'body'], 'sourceLocaleField' => 'language'];
        $this->translations->entities = [PortalModel::class => $binding, ErpModel::class => $binding];
        $this->translations->supportedLocales = ['de', 'de-CH', 'ar', 'en'];
        Factories::injectMock('config', Translatable::class, $this->translations);
        $this->service = service('translatable');

        if ($initialize) {
            foreach (['portal', 'erp'] as $group) {
                $forge = Database::forge($group);
                $forge->addField([
                    'article_id' => ['type' => 'INT'],
                    'title' => ['type' => 'TEXT'],
                    'body' => ['type' => 'TEXT', 'null' => true],
                    'language' => ['type' => 'VARCHAR', 'constraint' => 64],
                    'deleted_at' => ['type' => 'DATETIME', 'null' => true],
                ]);
                $forge->addPrimaryKey('article_id');
                self::assertTrue($forge->createTable('articles'));
            }

            self::assertTrue(service('migrations')->setNamespace('Maniaba\\Translatable')->latest('localization'));
        }
    }

    public function testSameSourceKeyInTwoDatabasesAndIdempotentUpsert(): void
    {
        $id = $this->sourceRecords();
        $portal = $this->service->reference(new PortalModel(), '000' . $id);
        $erp = $this->service->reference(new ErpModel(), $id);

        self::assertSame('tests', $portal->dbConnection);
        self::assertSame((string) $id, $portal->entityId);
        self::assertSame('erp', $erp->dbConnection);
        self::assertSame($portal->entityType, $erp->entityType);

        $stored = $this->service->putMany($portal, 'DE_ch', ['title' => 'Grüezi', 'body' => '']);
        $this->service->put($erp, 'de-CH', 'title', 'Ersatzteile');
        $repeat = $this->service->put($portal, 'de-CH', 'title', 'Grüezi');
        self::assertSame($stored[0]->id, $repeat->id);
        self::assertSame($stored[0]->toRawArray()['created_at'], $repeat->toRawArray()['created_at']);
        self::assertCount(2, $this->service->listTranslations($portal));
        self::assertSame('', $this->service->find($portal, 'de-CH', 'body')->translated_value);
        self::assertSame('Ersatzteile', $this->service->find($erp, 'de-CH', 'title')->translated_value);
        self::assertSame('Portal', (new PortalModel())->find($id)['title']);

        self::assertTrue($this->service->delete($portal, 'de-CH', 'title'));
        self::assertFalse($this->service->delete($portal, 'de-CH', 'title'));
        self::assertSame(1, $this->service->deleteLocale($portal, 'de-CH'));
        self::assertSame([], $this->service->listTranslations($portal));
        self::assertCount(1, $this->service->listTranslations($erp));
    }

    public function testWritesJoinTheOwnersTransaction(): void
    {
        $id = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $db = Database::connect('localization');
        self::assertTrue($db->transBegin());
        try {
            $this->service->putMany($reference, 'ar', ['title' => 'أهلاً', 'body' => 'مثال']);
            self::assertSame(1, $db->transDepth);
            self::assertCount(2, $this->service->listTranslations($reference));
            $observer = Database::connect('localization', false);
            self::assertSame(0, $observer->table($this->translations->table)->where('entity_id', $id)->countAllResults());
        } finally {
            self::assertTrue($db->transRollback());
        }
        self::assertSame([], $this->service->listTranslations($reference));
    }

    public function testConcurrentUpsertsKeepOneCompleteSubmission(): void
    {
        $id = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $children = [];

        try {
            foreach (['eins', 'zwei'] as $value) {
                $process = proc_open(
                    [PHP_BINARY, __DIR__ . '/../Support/ConcurrentWrite.php', self::$database->localization['DBPrefix'], (string) $id, $value],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                );
                self::assertIsResource($process);
                $children[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 5);
                self::assertSame("ready\n", fgets($pipes[1]), stream_get_meta_data($pipes[1])['timed_out'] ? 'Worker timed out.' : '');
            }

            foreach ($children as [, $pipes]) {
                fwrite($pipes[0], "start\n");
            }

            foreach ($children as [$process, $pipes]) {
                stream_set_timeout($pipes[2], 10);
                $message = stream_get_contents($pipes[2]);
                self::assertFalse(stream_get_meta_data($pipes[2])['timed_out'], 'Concurrent write timed out.');
                self::assertSame(0, proc_close($process), $message);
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
        self::assertCount(2, $saved);
        self::assertContains($saved[0]->translated_value, ['eins', 'zwei']);
        self::assertSame($saved[0]->translated_value, $saved[1]->translated_value);
    }

    public function testRepositoryRollsBackIfTheWriteCannotFinish(): void
    {
        $id = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);
        $listener = function (Query $query): void {
            $sql = $query->getQuery();
            if (str_contains($sql, 'ON DUPLICATE KEY UPDATE') && str_contains($sql, $this->translations->table)) {
                throw new DatabaseException('Simulated failure after database write.');
            }
        };
        Events::on('DBQuery', $listener);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Titel', 'body' => 'Text']);
            self::fail('The failed write returned successfully.');
        } catch (StorageFailure) {
            self::assertSame(0, Database::connect('localization')->transDepth);
            self::assertSame([], $this->service->listTranslations($reference));
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testRegisteredModelAliasUsesTheCanonicalSource(): void
    {
        $this->translations->entities[ArticleModel::class] = ['aliasOf' => PortalModel::class];
        $id = $this->sourceRecords();
        $model = new ArticleModel();
        $reference = $this->service->reference(new PortalModel(), $id);
        $this->service->put($reference, 'de', 'title', 'Titel');

        self::assertEquals($reference, $model->find($id)->translationReference());
        self::assertSame('Titel', $model->find($id)->translated('title', 'de'));
    }

    public function testStaleWritePreservesManualTranslation(): void
    {
        $id = $this->sourceRecords();
        $model = new PortalModel();
        $reference = $this->service->reference($model, $id);
        $hashes = $this->service->sourceHashes($reference, ['title']);
        $this->service->put($reference, 'de', 'title', 'Manuell');
        $model->update($id, ['title' => 'Nova verzija']);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Veraltet', 'body' => 'Text'], $hashes);
            self::fail('The service accepted an obsolete source fingerprint.');
        } catch (SourceRevisionConflict) {
            self::assertSame('Manuell', $this->service->find($reference, 'de', 'title')->translated_value);
            self::assertNull($this->service->find($reference, 'de', 'body'));
        }
    }

    public function testSoftDeletedSourceRemainsStoredAndIsIneligibleForWrites(): void
    {
        $id = $this->sourceRecords();
        $model = new PortalModel();
        $reference = $this->service->reference($model, $id);
        $this->service->put($reference, 'de', 'title', 'Titel');
        $model->update($id, ['deleted_at' => '2026-12-18 00:00:00']);

        self::assertCount(1, $this->service->listTranslations($reference));
        try {
            $this->service->put($reference, 'de', 'title', 'Änderung');
            self::fail('The source query included a soft-deleted record.');
        } catch (SourceNotFound) {
            self::assertSame(1, $this->service->deleteAll($reference));
        }
    }

    public function testInjectedUnsharedConnectionRequiresAnExplicitBinding(): void
    {
        $this->expectException(InvalidDefinition::class);
        $this->service->reference(new PortalModel(Database::connect('erp', false)), 42);
    }

    public function testInvalidSubmissionDoesNotWriteAnyFields(): void
    {
        $id = $this->sourceRecords();
        $reference = $this->service->reference(new PortalModel(), $id);

        try {
            $this->service->putMany($reference, 'de', ['title' => 'Titel', 'body' => chr(255)]);
            self::fail('The service accepted invalid UTF-8.');
        } catch (InvalidTranslation) {
            self::assertSame([], $this->service->listTranslations($reference));
        }
    }

    public function testEntityReadsBatchLazilyAndKeepOriginalsAndCallbacks(): void
    {
        [$service, $model] = $this->entityIntegration();
        $ids = $this->datasetRows(100);
        $reference = $service->reference($model, $ids[0]);
        $service->putMany($reference, 'de', ['title' => 'Titel', 'body' => '']);
        $count = 0;
        $listener = $this->translationSelectListener($count);

        try {
            $articles = $model->find($ids);
            $first = $articles[0];
            $original = $first->toArray();
            $dirty = $first->hasChanged();
            self::assertCount(100, $articles);
            self::assertSame('PORTAL', $first->title);
            self::assertTrue($first->inspected);
            self::assertSame(0, $count);
            self::assertSame('PORTAL', $first->translated('title', 'bs'));
            self::assertSame(0, $count);
            self::assertSame('Titel', $first->getTranslation('title', 'de'));
            self::assertSame(1, $count);

            foreach ($articles as $article) {
                $article->translated('title', 'de');
                $article->toLocalizedArray('de');
            }
            self::assertSame('', $first->toLocalizedArray('de')['body']);
            self::assertSame($original, $first->toArray());
            self::assertSame($dirty, $first->hasChanged());
            self::assertSame(1, $count);
            self::assertNull($first->getTranslation('title', 'en'));
            self::assertNull($articles[99]->getTranslation('body', 'en'));
            self::assertSame(2, $count);

            $other = $model->where('article_id', $ids[1])->first();
            self::assertInstanceOf(Article::class, $other);
            self::assertNull($other->getTranslation('title', 'de'));
            self::assertSame(3, $count);
            self::assertSame([], $model->where('article_id', 0)->findAll());
            self::assertSame(3, $count);
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testDeferredFallbackStalenessAndRefresh(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id = $this->sourceRecords();
        $reference = $service->reference($model, $id);
        $service->putMany($reference, 'de', ['title' => 'Titel', 'body' => 'Text']);
        $model->update($id, ['title' => 'Verzija 2']);

        $entity = $model->find($id);
        self::assertNull($entity->getTranslation('title', 'de'));
        self::assertNull($entity->getTranslation('body', 'de-CH'));
        self::assertSame('Text', $entity->translated('body', 'de-CH'));
        self::assertSame('VERZIJA 2', $entity->translated('title', 'de-CH'));
        $dataset = $service->dataset($model, $model->asArray()->where('article_id', $id)->findAll());
        self::assertSame('Verzija 2', $dataset->localized('de')[0]['title']);
        $service->put($reference, 'de', 'title', 'Neu');
        self::assertSame('Verzija 2', $dataset->localized('de')[0]['title']);
        $dataset->refresh();
        self::assertSame('Neu', $dataset->localized('de')[0]['title']);

        $this->translations->stalePolicy = 'use_stale';
        $this->entityIntegration();
        $model->update($id, ['language' => 'hr']);
        self::assertSame('Neu', $model->find($id)->translated('title', 'de'));
    }

    public function testChunkCountDeduplicatesIdsAndKeepsSourcesSeparate(): void
    {
        $ids = $this->datasetRows(1200);
        $model = new PortalModel();
        $rows = $model->find($ids);
        $count = 0;
        $listener = $this->translationSelectListener($count);

        try {
            $dataset = $this->service->dataset($model, [...$rows, $rows[0]]);
            $dataset->preload('de');
            $dataset->preload('DE');
            self::assertCount(1201, $dataset->localized('de'));
            self::assertSame(3, $count);

            $id = $this->sourceRecords();
            $erp = new ErpModel();
            $this->service->put($this->service->reference($erp, $id), 'de', 'title', 'ERP Titel');
            $mixed = $this->service->datasetFrom([
                ['model' => $model, 'rows' => [$model->find($id)]],
                ['model' => $erp, 'rows' => [(object) $erp->find($id)]],
            ]);
            $local = $mixed->localized('de');
            self::assertSame('Portal', $local[0]['title']);
            self::assertSame('ERP Titel', $local[1]['title']);
            self::assertSame(6, $count); // One upsert readback and two dataset groups.
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    public function testProjectionDoesNotTreatAnOmittedFieldAsNull(): void
    {
        [, $model] = $this->entityIntegration();
        $id = $this->sourceRecords();
        $article = $model->select('article_id, title, language')->find($id);
        self::assertSame('PORTAL', $article->title);
        $this->expectException(IncompleteProjection::class);
        $article->translated('body', 'de');
    }

    public function testCloneAndSerializedEntityLoseTheirTranslationBinding(): void
    {
        [$service, $model] = $this->entityIntegration();
        $id = $this->sourceRecords();
        $article = $model->find($id);
        $service->put($article->translationReference(), 'de', 'title', 'Private translation');
        self::assertSame('Private translation', $article->translated('title', 'de'));
        $serialized = serialize($article);
        self::assertStringNotContainsString('Private translation', $serialized);

        foreach ([clone $article, unserialize($serialized)] as $detached) {
            self::assertSame($article->toArray(), $detached->toArray());
            try {
                $detached->translationReference();
                self::fail('The entity still points to the original dataset.');
            } catch (UnboundEntity) {
                self::assertSame('PORTAL', $detached->title);
            }
        }
    }

    /** @return array{TranslationService, ArticleModel} */
    private function entityIntegration(): array
    {
        unset($this->translations->entities[PortalModel::class]);
        $this->translations->entities[ArticleModel::class] = [];
        $this->translations->fallbackLocales = ['de-CH' => ['de']];
        // Fallback policy is validated when the service is constructed.
        $service = \Maniaba\Translatable\Config\Services::translatable(false);
        \Config\Services::injectMock('translatable', $service);

        return [$service, new ArticleModel()];
    }

    private function translationSelectListener(int &$count): \Closure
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

    /** @return list<int> */
    private function datasetRows(int $count): array
    {
        $start = random_int(1, 2_000_000_000 - $count);
        $ids = range($start, $start + $count - 1);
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
            self::assertTrue(Database::connect($group)->table('articles')->insert([
                'article_id' => $id,
                'title' => $title,
                'body' => 'Izvorni tekst',
                'language' => 'bs',
            ]));
        }

        return $id;
    }
}
