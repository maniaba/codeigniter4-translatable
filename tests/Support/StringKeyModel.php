<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(fields: ['title'], sourceLocale: 'bs')]
final class StringKeyModel extends Model
{
    protected $DBGroup          = 'portal';
    protected $table            = 'external_articles';
    protected $primaryKey       = 'external_id';
    protected $useAutoIncrement = false;
}
