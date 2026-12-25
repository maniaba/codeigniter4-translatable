<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title'], sourceLocale: 'bs', primaryKeyType: PrimaryKeyTypeEnum::String)]
final class IndexedTextSource extends Model
{
    use UseTranslatableModelTrait;

    protected $DBGroup          = 'indexedFilters';
    protected $table            = 'probe_text';
    protected $primaryKey       = 'source_id';
    protected $useAutoIncrement = false;
}
