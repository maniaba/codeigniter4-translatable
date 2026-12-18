<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(fields: ['title', 'body'], sourceLocaleField: 'language')]
class PortalModel extends Model
{
    protected $table          = 'articles';
    protected $primaryKey     = 'article_id';
    protected $useSoftDeletes = true;
    protected $allowedFields  = ['title', 'body', 'language', 'deleted_at'];
}
