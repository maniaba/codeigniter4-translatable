<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title'], sourceLocale: 'en', primaryKeyType: PrimaryKeyTypeEnum::String)]
final class SQLiteSearchKeyModel extends Model
{
    use UseTranslatableModelTrait;

    protected $DBGroup          = 'translationSqlite';
    protected $table            = 'articles';
    protected $primaryKey       = 'external_id';
    protected $useAutoIncrement = false;
}
