<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use Maniaba\Translatable\Entities\Translation;

/**
 * @method int affectedRows()
 */
final class TranslationModel extends BaseModel
{
    protected $returnType    = Translation::class;
    protected $allowedFields = [
        'db_connection',
        'entity_type',
        'entity_id',
        'locale',
        'field_name',
        'translated_value',
        'source_locale',
        'source_hash',
    ];
}
