<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use CodeIgniter\Model;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;

abstract class BaseModel extends Model
{
    public function __construct(?Translatable $config = null)
    {
        $config ??= Translatable::resolve();
        $this->table   = $config->table;
        $this->DBGroup = $config->DBGroup ?? config(Database::class)->defaultGroup;

        parent::__construct();
    }

    public function getTableName(): string
    {
        return $this->table;
    }
}
