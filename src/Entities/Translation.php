<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities;

use CodeIgniter\Entity\Entity;
use CodeIgniter\I18n\Time;
use DateTimeInterface;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

/**
 * @property Time|null   $created_at
 * @property string      $db_connection
 * @property string      $entity_id
 * @property string|null $entity_id_string
 * @property string      $entity_type
 * @property string      $field_name
 * @property string      $locale
 * @property string      $source_hash
 * @property string      $source_locale
 * @property string      $translated_value
 * @property Time|null   $updated_at
 */
final class Translation extends Entity
{
    protected $dates = [];

    /**
     * @internal
     */
    public function reference(): EntityReference
    {
        $type = isset($this->attributes['entity_id_string']) ? PrimaryKeyTypeEnum::String : PrimaryKeyTypeEnum::Integer;

        return new EntityReference($this->db_connection, $this->entity_type, $this->getEntityId(), primaryKeyType: $type);
    }

    protected function getEntityId(): string
    {
        return (string) ($this->attributes['entity_id_string'] ?? $this->attributes['entity_id'] ?? '');
    }

    protected function _getCreatedAt(): ?Time
    {
        return $this->utcDate($this->attributes['created_at'] ?? null);
    }

    protected function setCreatedAt(DateTimeInterface|float|int|string|null $value): void
    {
        $this->attributes['created_at'] = $this->utcDate($value);
    }

    protected function _getUpdatedAt(): ?Time
    {
        return $this->utcDate($this->attributes['updated_at'] ?? null);
    }

    protected function setUpdatedAt(DateTimeInterface|float|int|string|null $value): void
    {
        $this->attributes['updated_at'] = $this->utcDate($value);
    }

    private function utcDate(DateTimeInterface|float|int|string|null $value): ?Time
    {
        if ($value === null) {
            return null;
        }

        // Database datetime strings already represent UTC.
        $date = is_string($value) && ! is_numeric($value)
            ? Time::parse($value, 'UTC')
            : $this->mutateDate($value);

        return $date->setTimezone('UTC');
    }
}
