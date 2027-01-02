<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;

abstract class BaseMigration extends Migration
{
    /**
     * @internal Collation of the MySQL translation text, shared with localized SQL values.
     */
    public const string MYSQL_TEXT_COLLATION = 'utf8mb4_unicode_ci';

    /**
     * The constructor clears this default when a migration runner supplies its connection.
     *
     * CI4 opens the group connection in the Migration constructor. A non-null default lets tools
     * that inspect migrations without constructing them, such as phpstan-codeigniter schema
     * discovery, skip this migration instead of connecting.
     *
     * @var string|null
     */
    protected $DBGroup = 'default';

    protected readonly string $table;

    /**
     * @param Forge<BaseConnection<mixed, mixed>>|null $forge
     */
    public function __construct(?Forge $forge = null)
    {
        /** @var Translatable $config */
        $config      = config('Translatable');
        $this->table = $config->table;
        // Each source connection holds its own translation table, so run on the runner's connection.
        $this->DBGroup = $forge === null ? config(Database::class)->defaultGroup : null;

        parent::__construct($forge);
    }
}
