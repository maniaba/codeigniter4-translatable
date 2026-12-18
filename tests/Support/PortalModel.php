<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;
use Config\Database;

class PortalModel extends Model
{
    protected $table          = 'articles';
    protected $primaryKey     = 'article_id';
    protected $useSoftDeletes = true;
    protected $allowedFields  = ['title', 'body', 'language', 'deleted_at'];

    public static function forErpStorage(): self
    {
        return new self(Database::connect('erp'));
    }

    /**
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder
     */
    public static function englishSourceScope(BaseBuilder $builder): void
    {
        $builder->where('language', 'en');
    }
}
