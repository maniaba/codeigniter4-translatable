<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Migration;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Model;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Filters\CITestStreamFilter;
use Config\Database;
use Config\Migrations;
use Config\Services as AppServices;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Database\Migrations\CreateTranslationsTable;
use Maniaba\Translatable\Database\Migrations\RemoveTranslationConnection;
use Maniaba\Translatable\Database\StorageMigrations;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Tests\Support\TestDatabase;

/**
 * @internal
 */
final class MigrationGroupTest extends CIUnitTestCase
{
    private const string TABLE     = 'migrated_translations';
    private const array MIGRATIONS = [
        CreateTranslationsTable::class,
        RemoveTranslationConnection::class,
    ];

    private static ?Database $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (TestDatabase::mysql() === null) {
            $this->markTestSkipped(TestDatabase::skipReason());
        }

        self::$database ??= new class (new TestDatabase('mg_' . bin2hex(random_bytes(5)) . '_')) extends Database {
            public array $migrationSource;
            public array $migrationOther;

            public function __construct(TestDatabase $base)
            {
                parent::__construct();

                $this->migrationSource = $base->portal;
                $this->migrationOther  = $base->erp;
                $this->defaultGroup    = 'migrationSource';
            }
        };
        Factories::injectMock('config', Database::class, self::$database);

        $config        = new Translatable();
        $config->table = self::TABLE;
        Factories::injectMock('config', Translatable::class, $config);
        AppServices::resetSingle('translatable');
    }

    protected function tearDown(): void
    {
        foreach (['migrationSource', 'migrationOther'] as $group) {
            $db = Database::connect($group);
            (new MigrationRunner(config(Migrations::class), $db))->setNamespace(StorageMigrations::NAMESPACE)->regress(0);
            $this->assertFalse($this->tableExists($db));
        }

        parent::tearDown();
    }

    public function testEachConnectionMigratesItsOwnTableAndHistory(): void
    {
        $source = Database::connect('migrationSource');
        $other  = Database::connect('migrationOther');
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($other))->pending());
        // Inspecting a database does not create its migration history table.
        $this->assertFalse($other->tableExists(config(Migrations::class)->table));

        (new StorageMigrations($source))->migrate();
        $this->assertTrue($this->tableExists($source));
        $this->assertFalse($this->tableExists($other));
        $this->assertSame([], (new StorageMigrations($source))->pending());
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($other))->pending());

        (new StorageMigrations($other))->migrate();
        (new StorageMigrations($other))->migrate();
        $this->assertSame([], (new StorageMigrations($other))->pending());

        $this->assertFalse($this->hasConnectionColumn($other));
        $this->assertSame([
            'ix_translation_dataset'        => ['entity_type', 'locale', 'entity_id'],
            'ix_translation_dataset_string' => ['entity_type', 'locale', 'entity_id_string'],
            'uq_translation'                => ['entity_type', 'entity_id', 'locale', 'field_name'],
            'uq_translation_string'         => ['entity_type', 'entity_id_string', 'locale', 'field_name'],
        ], $this->identityKeys($other));
    }

    public function testRollbackRestoresTheConnectionIdentityAndUpgradeRemovesItAgain(): void
    {
        $db = Database::connect('migrationSource');
        (new StorageMigrations($db))->migrate();
        $this->assertTrue($db->table(self::TABLE)->insert($this->row('7')));
        $removal = $this->removal($db);

        $removal->down();
        $this->assertSame('migrationSource', $db->table(self::TABLE)->get()->getRow()->db_connection);
        $this->assertSame(['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'], $this->identityKeys($db)['uq_translation']);

        $removal->up();
        $this->assertFalse($this->hasConnectionColumn($db));
        $this->assertSame('7', $db->table(self::TABLE)->get()->getRow()->entity_id);
    }

    public function testATableWithSeveralSourceConnectionsStopsBeforeAnyChange(): void
    {
        $db = Database::connect('migrationSource');
        (new StorageMigrations($db))->migrate();
        $removal = $this->removal($db);
        $removal->down();
        $this->assertTrue($db->table(self::TABLE)->insertBatch([
            ['db_connection' => 'portal'] + $this->row('7'),
            ['db_connection' => 'erp'] + $this->row('7'),
        ]) === 2);

        try {
            $removal->up();
            $this->fail('Rows of two source connections would collide on the new identity key.');
        } catch (StorageFailure $e) {
            $this->assertSame(lang('Translatable.storageConnectionSplit', [$db->prefixTable(self::TABLE)]), $e->getMessage());
        }
        $this->assertTrue($this->hasConnectionColumn($db));
        $this->assertSame(2, $db->table(self::TABLE)->countAllResults());

        $this->assertTrue($db->table(self::TABLE)->where('db_connection', 'erp')->delete());
        $removal->up();
        $this->assertFalse($this->hasConnectionColumn($db));
    }

    public function testSparkCommandsMigrateAndCheckEveryModelConnection(): void
    {
        $models = [MigrationSourceArticle::class, MigrationOtherArticle::class];

        [$status, $output] = $this->spark('translatable:check-storage', $models);
        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString(lang('Translatable.storageOutdated', ['migrationOther', 'translatable_erp', implode(', ', self::MIGRATIONS)]), $output);

        [$status, $output] = $this->spark('translatable:migrate', $models);
        $this->assertSame(EXIT_SUCCESS, $status);
        $this->assertStringContainsString(lang('Translatable.storageMigrated', ['migrationSource', 'translatable_portal']), $output);
        $this->assertStringContainsString(lang('Translatable.storageMigrated', ['migrationOther', 'translatable_erp']), $output);

        [$status, $output] = $this->spark('translatable:check-storage', $models);
        $this->assertSame(EXIT_SUCCESS, $status);
        $this->assertStringContainsString(lang('Translatable.storageCurrent', ['migrationOther', 'translatable_erp']), $output);

        [$status, $output] = $this->spark('translatable:migrate', []);
        $this->assertSame(EXIT_ERROR, $status);
        $this->assertStringContainsString(lang('Translatable.storageUsage'), $output);
    }

    /**
     * @param list<string> $params
     *
     * @return array{int, string}
     */
    private function spark(string $command, array $params): array
    {
        CITestStreamFilter::registration();
        CITestStreamFilter::addOutputFilter();
        CITestStreamFilter::addErrorFilter();

        try {
            $status = service('commands')->run($command, $params);

            return [$status, CITestStreamFilter::$buffer];
        } finally {
            CITestStreamFilter::removeOutputFilter();
            CITestStreamFilter::removeErrorFilter();
        }
    }

    /**
     * The runner loads migrations by path, so include the file before constructing it.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    private function removal(BaseConnection $db): Migration
    {
        require_once dirname(__DIR__, 2) . '/src/Database/Migrations/2027-01-03-000001_RemoveTranslationConnection.php';

        return new RemoveTranslationConnection(Database::forge($db));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        return [
            'entity_type'      => 'articles',
            'entity_id'        => $id,
            'locale'           => 'de',
            'field_name'       => 'title',
            'translated_value' => 'Titel',
            'source_locale'    => 'bs',
            'source_hash'      => str_repeat('a', 64),
            'version'          => str_repeat('b', 32),
            'created_at'       => '2027-01-03 00:00:00.000000',
            'updated_at'       => '2027-01-03 00:00:00.000000',
        ];
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     *
     * @return array<string, list<string>>
     */
    private function identityKeys(BaseConnection $db): array
    {
        $keys = [];

        foreach ($db->getIndexData(self::TABLE) as $name => $index) {
            if ($name !== 'PRIMARY') {
                $keys[$name] = $index->fields;
            }
        }
        ksort($keys);

        return $keys;
    }

    /**
     * Read the live column list. CI4 caches getFieldNames() per connection.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    private function hasConnectionColumn(BaseConnection $db): bool
    {
        return $db->query('SHOW COLUMNS FROM ' . $db->escapeIdentifiers($db->prefixTable(self::TABLE)) . " LIKE 'db_connection'")->getNumRows() === 1;
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function tableExists(BaseConnection $db): bool
    {
        // An uncached lookup matches the literal name, so it needs the connection prefix.
        return $db->tableExists($db->DBPrefix . self::TABLE, false);
    }
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs')]
final class MigrationSourceArticle extends Model
{
    protected $DBGroup = 'migrationSource';
    protected $table   = 'articles';
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs')]
final class MigrationOtherArticle extends Model
{
    protected $DBGroup = 'migrationOther';
    protected $table   = 'articles';
}
