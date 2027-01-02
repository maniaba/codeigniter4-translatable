<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities;

use CodeIgniter\Entity\Entity;
use CodeIgniter\I18n\Time;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

/**
 * @property Time|null   $created_at
 * @property string      $entity_id
 * @property string|null $entity_id_string
 * @property string      $entity_type
 * @property string      $field_name
 * @property int|string  $id
 * @property string      $locale
 * @property string      $source_hash
 * @property string      $source_locale
 * @property string      $translated_value
 * @property Time|null   $updated_at
 * @property string      $version
 */
final class Translation extends Entity
{
    protected $dates = ['created_at', 'updated_at'];

    /**
     * @internal The stored row identifies its source within the connection that holds the table.
     */
    public function reference(string $dbConnection): EntityReference
    {
        $type = isset($this->attributes['entity_id_string']) ? PrimaryKeyTypeEnum::String : PrimaryKeyTypeEnum::Integer;

        return new EntityReference($dbConnection, $this->entity_type, $this->getEntityId(), primaryKeyType: $type);
    }

    protected function getEntityId(): string
    {
        return (string) ($this->attributes['entity_id_string'] ?? $this->attributes['entity_id'] ?? '');
    }
}
