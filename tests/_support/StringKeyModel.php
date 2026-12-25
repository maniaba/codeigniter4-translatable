<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title'], sourceLocale: 'bs', primaryKeyType: PrimaryKeyTypeEnum::String)]
final class StringKeyModel extends Model
{
    use UseTranslatableModelTrait;

    protected $DBGroup          = 'portal';
    protected $table            = 'external_articles';
    protected $primaryKey       = 'external_id';
    protected $useAutoIncrement = false;
    protected $allowedFields    = ['title'];
}
