<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Database\BaseMigration;
use Maniaba\Translatable\Database\Migrations\CreateTranslationsTable;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use ReflectionClass;

/**
 * @internal
 */
#[RequiresPhpExtension('sqlite3')]
final class MigrationGroupTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // CI4 loads migrations by path because their timestamped file names are not PSR-4.
        require_once dirname(__DIR__, 2) . '/src/Database/Migrations/2026-12-18-000001_CreateTranslationsTable.php';

        $database = new class () extends Database {
            public array $analysisSqlite;
            public array $storageSqlite;

            public function __construct()
            {
                parent::__construct();

                $this->analysisSqlite = array_replace($this->tests, ['DBDriver' => 'SQLite3', 'database' => ':memory:']);
                $this->storageSqlite  = $this->analysisSqlite;
                $this->defaultGroup   = 'analysisSqlite';
            }
        };
        Factories::injectMock('config', Database::class, $database);
    }

    /**
     * phpstan-codeigniter skips a migration with a non-null DBGroup default instead of constructing it.
     */
    public function testTheMigrationGroupIsVisibleBeforeConstruction(): void
    {
        $defaults = (new ReflectionClass(CreateTranslationsTable::class))->getDefaultProperties();

        $this->assertSame(BaseMigration::CONFIGURED_GROUP, $defaults['DBGroup']);
    }

    public function testConstructionResolvesTheConfiguredGroupOverAnInjectedForge(): void
    {
        $config          = new Translatable();
        $config->DBGroup = 'storageSqlite';
        Factories::injectMock('config', Translatable::class, $config);

        $migration = new CreateTranslationsTable(Database::forge('analysisSqlite'));

        $this->assertSame('storageSqlite', $migration->getDBGroup());
        $this->assertSame(Database::connect('storageSqlite'), $this->getPrivateProperty($migration, 'db'));
    }

    public function testConstructionFallsBackToTheDefaultGroup(): void
    {
        Factories::injectMock('config', Translatable::class, new Translatable());

        $migration = new CreateTranslationsTable();

        $this->assertSame('analysisSqlite', $migration->getDBGroup());
        $this->assertSame(Database::connect('analysisSqlite'), $this->getPrivateProperty($migration, 'db'));
    }
}
