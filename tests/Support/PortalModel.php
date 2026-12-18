<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;

class PortalModel extends Model
{
    protected $table = 'articles';
    protected $primaryKey = 'article_id';
    protected $useSoftDeletes = true;
    protected $allowedFields = ['title', 'body', 'language', 'deleted_at'];
}
