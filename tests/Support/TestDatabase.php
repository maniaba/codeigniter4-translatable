<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Config\Database;

final class TestDatabase extends Database
{
    public array $portal;
    public array $erp;
    public array $localization;
    public array $catalogStorage;

    public function __construct(string $prefix)
    {
        parent::__construct();

        foreach (['portal' => 'portal', 'erp' => 'erp', 'localization' => 'storage'] as $group => $database) {
            $this->{$group} = array_replace($this->default, [
                'hostname' => getenv('TRANSLATABLE_MYSQL_SOCKET') ?: (getenv('TRANSLATABLE_MYSQL_HOST') ?: '127.0.0.1'),
                'port'     => (int) (getenv('TRANSLATABLE_MYSQL_PORT') ?: 3306),
                'username' => getenv('TRANSLATABLE_MYSQL_USER') ?: 'root',
                'password' => getenv('TRANSLATABLE_MYSQL_PASSWORD') ?: '',
                'database' => 'translatable_' . $database,
                'DBDriver' => 'MySQLi',
                'DBPrefix' => $prefix,
                'DBDebug'  => true,
                'charset'  => 'utf8mb4',
                'DBCollat' => 'utf8mb4_unicode_ci',
                'strictOn' => true,
            ]);
        }

        $this->defaultGroup   = 'portal';
        $this->tests          = $this->portal;
        $this->catalogStorage = array_replace($this->localization, ['DBPrefix' => $prefix . 'catalog_']);
    }
}
