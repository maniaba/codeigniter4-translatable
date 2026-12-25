<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title'], sourceLocale: 'bs')]
final class IndexedNumberSource extends Model
{
    use UseTranslatableModelTrait;

    protected $DBGroup          = 'indexedFilters';
    protected $table            = 'probe_num';
    protected $primaryKey       = 'source_id';
    protected $useAutoIncrement = false;
}
