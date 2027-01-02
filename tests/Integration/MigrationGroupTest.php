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
use Maniaba\Translatable\Database\TranslationSchema;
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

    /**
     * Whether setUp() registered the MySQL groups, so tearDown() can clean them.
     */
    private bool $initialized = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (TestDatabase::mysql() === null) {
            $this->markTestSkipped(TestDatabase::skipReason());
        }

        self::$database ??= new class (new TestDatabase('mg_' . bin2hex(random_bytes(5)) . '_')) extends Database {
            public array $migrationSource;
            public array $migrationOther;
            public array $migrationQuiet;

            public function __construct(TestDatabase $base)
            {
                parent::__construct();

                $this->migrationSource = $base->portal;
                $this->migrationOther  = $base->erp;
                $this->migrationQuiet  = array_replace($base->portal, ['DBDebug' => false]);
                $this->defaultGroup    = 'migrationSource';
            }
        };
        Factories::injectMock('config', Database::class, self::$database);

        $config        = new Translatable();
        $config->table = self::TABLE;
        Factories::injectMock('config', Translatable::class, $config);
        AppServices::resetSingle('translatable');
        $this->initialized = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->initialized) {
                foreach (['migrationSource', 'migrationOther'] as $group) {
                    $db = Database::connect($group);
                    (new MigrationRunner(config(Migrations::class), $db))->setNamespace(StorageMigrations::NAMESPACE)->regress(0);
                    $this->assertFalse($this->tableExists($db));
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testEachConnectionMigratesItsOwnTableAndHistory(): void
    {
        $source = Database::connect('migrationSource');
        $other  = Database::connect('migrationOther');
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($other, 'migrationOther'))->pending());
        // Inspecting a database does not create its migration history table.
        $this->assertFalse($other->tableExists(config(Migrations::class)->table));

        (new StorageMigrations($source, 'migrationSource'))->migrate();
        $this->assertTrue($this->tableExists($source));
        $this->assertFalse($this->tableExists($other));
        $this->assertSame([], (new StorageMigrations($source, 'migrationSource'))->pending());
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($other, 'migrationOther'))->pending());

        (new StorageMigrations($other, 'migrationOther'))->migrate();
        (new StorageMigrations($other, 'migrationOther'))->migrate();
        $this->assertSame([], (new StorageMigrations($other, 'migrationOther'))->pending());

        $this->assertFalse($this->hasConnectionColumn($other));
        $table = $other->prefixTable(self::TABLE);
        $this->assertSame([
            $table . '_ix'  => ['entity_type', 'locale', 'entity_id'],
            $table . '_ixs' => ['entity_type', 'locale', 'entity_id_string'],
            $table . '_uq'  => ['entity_type', 'entity_id', 'locale', 'field_name'],
            $table . '_uqs' => ['entity_type', 'entity_id_string', 'locale', 'field_name'],
        ], $this->identityKeys($other));
    }

    public function testRollbackRestoresTheConnectionIdentityAndUpgradeRemovesItAgain(): void
    {
        $db = Database::connect('migrationSource');
        (new StorageMigrations($db, 'migrationSource'))->migrate();
        $this->assertTrue($db->table(self::TABLE)->insert($this->row('7')));
        $removal = $this->removal($db);

        $removal->down();
        $this->assertSame('migrationSource', $db->table(self::TABLE)->get()->getRow()->db_connection);
        $this->assertSame(['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'], $this->identityKeys($db)[$db->prefixTable(self::TABLE) . '_uq']);

        $removal->up();
        $this->assertFalse($this->hasConnectionColumn($db));
        $this->assertSame('7', $db->table(self::TABLE)->get()->getRow()->entity_id);
    }

    public function testATableWithSeveralSourceConnectionsStopsBeforeAnyChange(): void
    {
        $db = Database::connect('migrationSource');
        (new StorageMigrations($db, 'migrationSource'))->migrate();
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

    /**
     * 2.x ran `spark migrate -g localization`: the table is in that group's database, the history in the default one.
     */
    public function testA2xSeparateStorageLayoutIsReconciledAndSplit(): void
    {
        $source  = Database::connect('migrationSource');
        $storage = Database::connect('migrationOther');
        $this->creation($storage)->up();
        $this->removal($storage)->down();
        $runner = (new MigrationRunner(config(Migrations::class), $source))->setNamespace(StorageMigrations::NAMESPACE);
        $runner->ensureTable();
        $this->assertTrue($source->table(config(Migrations::class)->table)->insert([
            'version'   => '2026-12-18-000001', 'class' => self::MIGRATIONS[0], 'group' => 'migrationOther',
            'namespace' => StorageMigrations::NAMESPACE, 'time' => 1, 'batch' => 1,
        ]));
        $this->assertTrue($storage->table(self::TABLE)->insert(['db_connection' => 'migrationSource'] + $this->row('7')));

        // The stray history row belongs to the other group, so the source database still needs its own table.
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($source, 'migrationSource'))->pending());
        // The existing storage table counts as created, so only the column removal is pending there.
        $this->assertSame([self::MIGRATIONS[1]], (new StorageMigrations($storage, 'migrationOther'))->pending());

        // The documented split: create the source table, copy its rows, empty the old table, then migrate it.
        (new StorageMigrations($source, 'migrationSource'))->migrate();
        $row = $storage->table(self::TABLE)->where('db_connection', 'migrationSource')->get()->getRowArray();
        unset($row['id'], $row['db_connection']);
        $this->assertTrue($source->table(self::TABLE)->insert($row));
        $this->assertTrue($storage->table(self::TABLE)->where('db_connection', 'migrationSource')->delete());
        (new StorageMigrations($storage, 'migrationOther'))->migrate();

        $this->assertSame([], (new StorageMigrations($source, 'migrationSource'))->pending());
        $this->assertSame([], (new StorageMigrations($storage, 'migrationOther'))->pending());
        $this->assertFalse($this->hasConnectionColumn($storage));
        $this->assertSame('7', $source->table(self::TABLE)->get()->getRow()->entity_id);
    }

    public function testHistoryOfAnAbsentTableIsReplacedByANewTable(): void
    {
        $db = Database::connect('migrationSource');
        (new StorageMigrations($db, 'migrationSource'))->migrate();
        Database::forge($db)->dropTable(self::TABLE);
        $this->assertSame(self::MIGRATIONS, (new StorageMigrations($db, 'migrationSource'))->pending());

        (new StorageMigrations($db, 'migrationSource'))->migrate();
        $this->assertTrue($this->tableExists($db));
        $this->assertSame([], (new StorageMigrations($db, 'migrationSource'))->pending());
    }

    public function testARejectedSchemaChangeFailsWithoutDebugExceptions(): void
    {
        $db = Database::connect('migrationQuiet');
        $this->creation($db)->up();
        $this->restore($db, 'migrationQuiet');

        try {
            // A check over the column and another one makes MySQL reject DROP COLUMN. With DBDebug disabled CI4 only returns false.
            $this->assertNotFalse($db->query('ALTER TABLE ' . $db->escapeIdentifiers($db->prefixTable(self::TABLE)) . ' ADD CONSTRAINT `chk_connection` CHECK (`db_connection` <> `locale`)'));

            try {
                $this->removal($db)->up();
                $this->fail('The failed ALTER was reported as a completed migration.');
            } catch (StorageFailure $e) {
                $this->assertSame(lang('Translatable.storageFailure'), $e->getMessage());
            }
            $this->assertTrue($this->hasConnectionColumn($db));
        } finally {
            Database::forge($db)->dropTable(self::TABLE, true);
        }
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
     * Restore the 2.x column on a connection that no configured group shares, such as one with other options.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    private function restore(BaseConnection $db, string $name): void
    {
        (new TranslationSchema($db, self::TABLE))->restoreConnection($name);
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    private function creation(BaseConnection $db): Migration
    {
        require_once dirname(__DIR__, 2) . '/src/Database/Migrations/2026-12-18-000001_CreateTranslationsTable.php';

        return new CreateTranslationsTable(Database::forge($db));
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
