<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityReference;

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
        'entity_id_string',
        'locale',
        'field_name',
        'translated_value',
        'source_locale',
        'source_hash',
    ];

    public function whereEntityReference(EntityReference $reference): static
    {
        return $this->where([
            'db_connection'                                       => $reference->dbConnection,
            'entity_type'                                         => $reference->entityType,
            EntityReference::idColumn($reference->primaryKeyType) => $reference->idForQuery($this->db->getPlatform()),
        ]);
    }
}
