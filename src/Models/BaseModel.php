<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;
use Maniaba\Translatable\Config\Translatable;

abstract class BaseModel extends Model
{
    /**
     * @param BaseConnection<mixed, mixed> $db The source connection that holds the translation table.
     */
    public function __construct(BaseConnection $db, ?Translatable $config = null)
    {
        $config ??= config('Translatable');
        $this->table = $config->table;

        parent::__construct($db);
    }

    public function getTableName(): string
    {
        return $this->table;
    }
}
