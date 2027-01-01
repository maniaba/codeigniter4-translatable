<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Config\Database;
use LogicException;

/**
 * Derives the MySQL source and storage groups from the CI4 tests group.
 *
 * Configure that group as CI4 documents for test databases, with `database.tests.*`
 * environment values (for example `database.tests.DBDriver = MySQLi`, or
 * `database_tests_DBDriver=MySQLi` in a shell). The suite does not read its own variables.
 */
final class TestDatabase extends Database
{
    public array $portal;
    public array $erp;
    public array $localization;

    public function __construct(string $prefix)
    {
        parent::__construct();

        $mysql = self::mysql() ?? throw new LogicException('The CI4 tests group is not configured for MySQLi.');

        foreach (['portal' => 'portal', 'erp' => 'erp', 'localization' => 'storage'] as $group => $database) {
            $this->{$group} = array_replace($mysql, [
                'database' => 'translatable_' . $database,
                'DBPrefix' => $prefix,
                'DBDebug'  => true,
                'charset'  => 'utf8mb4',
                'DBCollat' => 'utf8mb4_unicode_ci',
                'strictOn' => true,
            ]);
        }

        $this->defaultGroup = 'portal';
        $this->tests        = $this->portal;
    }

    /**
     * The tests group of the application config after CI4 applied its environment values,
     * or null when it does not point at MySQL.
     *
     * @return array<string, mixed>|null
     */
    public static function mysql(): ?array
    {
        $tests = (new Database())->tests;

        return $tests['DBDriver'] === 'MySQLi' ? $tests : null;
    }

    /**
     * The message for a MySQL test that runs without a configured tests group.
     */
    public static function skipReason(): string
    {
        return 'Configure the CI4 tests group for MySQLi with database.tests.* to run the MySQL integration suite.';
    }
}
