<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Database\BaseMigration;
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
    public function testTheMigrationGroupIsDeclaredBeforeConstruction(): void
    {
        $this->assertSame('default', (new ReflectionClass(BaseMigration::class))->getDefaultProperties()['DBGroup']);
    }

    public function testConstructionResolvesTheConfiguredGroupOverAnInjectedForge(): void
    {
        $config          = new Translatable();
        $config->DBGroup = 'storageSqlite';
        Factories::injectMock('config', Translatable::class, $config);

        $migration = $this->migration(Database::forge('analysisSqlite'));

        $this->assertSame('storageSqlite', $migration->getDBGroup());
        $this->assertSame(Database::connect('storageSqlite'), $this->getPrivateProperty($migration, 'db'));
    }

    public function testConstructionFallsBackToTheConfiguredDefaultGroup(): void
    {
        Factories::injectMock('config', Translatable::class, new Translatable());

        $migration = $this->migration();

        $this->assertSame('analysisSqlite', $migration->getDBGroup());
        $this->assertSame(Database::connect('analysisSqlite'), $this->getPrivateProperty($migration, 'db'));
    }

    /**
     * @param Forge<BaseConnection<mixed, mixed>>|null $forge
     */
    private function migration(?Forge $forge = null): BaseMigration
    {
        return new class ($forge) extends BaseMigration {
            public function up(): void
            {
            }

            public function down(): void
            {
            }
        };
    }
}
