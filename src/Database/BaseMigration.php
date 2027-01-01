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
     * Placeholder default replaced by the configured storage group in the constructor.
     *
     * A non-null default lets tools that inspect migrations without instantiating them,
     * such as phpstan-codeigniter schema discovery, see that the migration belongs to its own
     * group. CI4 opens the group connection in the Migration constructor.
     */
    public const string CONFIGURED_GROUP = 'translatable:storage';

    /**
     * @var string|null
     */
    protected $DBGroup = self::CONFIGURED_GROUP;

    protected readonly string $table;

    /**
     * @param Forge<BaseConnection<mixed, mixed>>|null $forge
     */
    public function __construct(?Forge $forge = null)
    {
        /** @var Translatable $config */
        $config        = config('Translatable');
        $this->table   = $config->table;
        $this->DBGroup = $config->DBGroup ?? config(Database::class)->defaultGroup;

        parent::__construct($forge);
    }
}
