<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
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
