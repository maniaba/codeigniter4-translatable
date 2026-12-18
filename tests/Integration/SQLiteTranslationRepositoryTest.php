<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * @internal
 */
#[RequiresPhpExtension('sqlite3')]
final class SQLiteTranslationRepositoryTest extends CIUnitTestCase
{
    public function testInjectedModelUsesAnApplicationManagedSchema(): void
    {
        $database = new class () extends Database {
            public array $translationSqlite;

            public function __construct()
            {
                parent::__construct();

                $this->translationSqlite = $this->tests;
            }
        };
        Factories::injectMock('config', Database::class, $database);

        $config          = new Translatable();
        $config->DBGroup = 'translationSqlite';
        $model           = new TranslationModel($config);
        $repository      = new TranslationRepository($model);
        $reference       = new EntityReference('source', 'articles', '42');

        try {
            $repository->find($reference, 'ar', 'title');
            $this->fail('A missing table must cause a storage failure.');
        } catch (StorageFailure) {
            $this->assertSame('SQLite3', $model->db->getPlatform());
        }

        $identity = ['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'];
        $text     = [...$identity, 'translated_value', 'source_locale', 'source_hash', 'created_at', 'updated_at'];
        $forge    = Database::forge('translationSqlite');
        $forge->addField(['id' => ['type' => 'INTEGER', 'auto_increment' => true]] + array_fill_keys($text, ['type' => 'TEXT']));
        $forge->addPrimaryKey('id');
        $forge->addUniqueKey($identity);
        $this->assertTrue($forge->createTable($config->table));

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
        $this->assertCount(1, $repository->fetchBatch('source', 'articles', ['42'], 'de', ['title']));
        $this->assertSame(1, $repository->delete($reference, 'de'));
        $this->assertSame([], $repository->listTranslations($reference));
    }
}
