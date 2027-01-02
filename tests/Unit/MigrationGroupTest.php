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
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Repositories\TranslationRepositoryResolver;
use Maniaba\Translatable\TranslationService;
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

    public function testARunnerForgeSelectsTheRunnersConnection(): void
    {
        $migration = $this->migration(Database::forge('storageSqlite'));

        // Without a group of its own, CI4's runner applies its group filter and history to this connection.
        $this->assertNull($migration->getDBGroup());
        $this->assertSame(Database::connect('storageSqlite'), $this->getPrivateProperty($migration, 'db'));
    }

    public function testConstructionWithoutARunnerUsesTheDefaultGroup(): void
    {
        $migration = $this->migration();

        $this->assertSame('analysisSqlite', $migration->getDBGroup());
        $this->assertSame(Database::connect('analysisSqlite'), $this->getPrivateProperty($migration, 'db'));
    }

    public function testOnlySqliteOlderThan335CannotDropTheConnectionColumn(): void
    {
        $this->assertFalse(TranslationSchema::dropsColumns('SQLite3', '3.34.1'));
        $this->assertTrue(TranslationSchema::dropsColumns('SQLite3', TranslationSchema::SQLITE_DROP_COLUMN));
        $this->assertTrue(TranslationSchema::dropsColumns('SQLite3', '3.53.4'));
        $this->assertTrue(TranslationSchema::dropsColumns('MySQLi', '5.7.0'));
    }

    public function testTheRemovedStorageGroupIsRejected(): void
    {
        $config = new class () extends Translatable {
            public ?string $DBGroup = 'localization';
        };

        $this->expectException(InvalidTranslation::class);
        $this->expectExceptionMessage(lang('Translatable.removedStorageGroup'));

        new TranslationService(new TranslationRepositoryResolver($config), $config);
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
