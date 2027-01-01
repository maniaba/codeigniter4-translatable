<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Integration;

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Migrations;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Tests\Support\TestDatabase;

/**
 * @internal
 */
final class MigrationGroupTest extends CIUnitTestCase
{
    private const string TABLE = 'migrated_translations';

    private static ?Database $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('TRANSLATABLE_MYSQL_SOCKET') && ! getenv('TRANSLATABLE_MYSQL_HOST')) {
            $this->markTestSkipped('Set TRANSLATABLE_MYSQL_HOST or TRANSLATABLE_MYSQL_SOCKET for the MySQL integration suite.');
        }

        self::$database ??= new class (new TestDatabase('mg_' . bin2hex(random_bytes(5)) . '_')) extends Database {
            public array $migrationSource;
            public array $migrationStorage;

            public function __construct(TestDatabase $base)
            {
                parent::__construct();

                $this->migrationSource  = $base->portal;
                $this->migrationStorage = $base->localization;
                $this->defaultGroup     = 'migrationSource';
            }
        };
        Factories::injectMock('config', Database::class, self::$database);
    }

    public function testMigrationAndRollbackFollowTheConfiguredGroup(): void
    {
        $runner = $this->runner('migrationStorage');

        $this->assertTrue($runner->latest());
        $this->assertTrue($this->tableExists('migrationStorage'));
        $this->assertFalse($this->tableExists('migrationSource'));

        $this->assertTrue($runner->regress(0));
        $this->assertFalse($this->tableExists('migrationStorage'));
    }

    public function testExplicitGroupFilterRunsOnlyTheMatchingGroup(): void
    {
        $runner = $this->runner('migrationStorage');

        $this->assertTrue($runner->latest('migrationSource'));
        $this->assertFalse($this->tableExists('migrationStorage'));

        $this->assertTrue($runner->latest('migrationStorage'));
        $this->assertTrue($this->tableExists('migrationStorage'));

        $this->assertTrue($runner->regress(0));
        $this->assertFalse($this->tableExists('migrationStorage'));
    }

    public function testMigrationAndRollbackUseTheDefaultGroupWithoutConfiguration(): void
    {
        $runner = $this->runner(null);

        $this->assertTrue($runner->latest());
        $this->assertTrue($this->tableExists('migrationSource'));
        $this->assertFalse($this->tableExists('migrationStorage'));

        $this->assertTrue($runner->regress(0));
        $this->assertFalse($this->tableExists('migrationSource'));
    }

    private function runner(?string $group): MigrationRunner
    {
        $config          = new Translatable();
        $config->DBGroup = $group;
        $config->table   = self::TABLE;
        Factories::injectMock('config', Translatable::class, $config);

        // Keep the migration history on the source group, as Spark does outside the testing environment.
        return (new MigrationRunner(config(Migrations::class), 'migrationSource'))->setNamespace('Maniaba\\Translatable');
    }

    private function tableExists(string $group): bool
    {
        $db = Database::connect($group);

        // An uncached lookup matches the literal name, so it needs the connection prefix.
        return $db->tableExists($db->DBPrefix . self::TABLE, false);
    }
}
