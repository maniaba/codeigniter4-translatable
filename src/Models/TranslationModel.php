<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\StorageFailure;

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

    public function whereEntityReference(EntityReference $reference): static
    {
        return $this->where([
            'db_connection' => $reference->dbConnection,
            'entity_type'   => $reference->entityType,
            'entity_id'     => $reference->entityId,
        ]);
    }

    /**
     * @internal CI4 model reads assume the Builder returned a result, even when a failed query returns false.
     *
     * @return list<Translation>
     */
    public function selectTranslations(?int $limit = null): array
    {
        $builder = $this->builder();

        try {
            $result = $builder->get($limit);
        } catch (DatabaseException $e) {
            $builder->resetQuery();

            throw StorageFailure::because('storageFailure', previous: $e);
        }

        if ($result === false) {
            throw StorageFailure::because('storageFailure');
        }

        return $result->getResult(Translation::class);
    }
}
