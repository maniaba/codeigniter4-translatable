<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities;

use CodeIgniter\Entity\Entity;
use CodeIgniter\I18n\Time;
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
    protected $dates = ['created_at', 'updated_at'];

    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(?array $data = null, private readonly ?PrimaryKeyTypeEnum $primaryKeyType = null)
    {
        parent::__construct($data);
    }

    /**
     * @internal
     */
    public function reference(): EntityReference
    {
        $type = $this->primaryKeyType ?? (isset($this->attributes[PrimaryKeyTypeEnum::String->column()]) ? PrimaryKeyTypeEnum::String : PrimaryKeyTypeEnum::Integer);

        return new EntityReference($this->db_connection, $this->entity_type, $this->entity_id, primaryKeyType: $type);
    }

    protected function getEntityId(): string
    {
        return (string) ($this->attributes['entity_id_string'] ?? $this->attributes['entity_id'] ?? '');
    }

    protected function mutateDate($value): ?Time
    {
        if ($value === null) {
            return null;
        }

        // Persisted DATETIME strings are in UTC, independent of the app timezone.
        $date = is_string($value) && ! is_numeric($value)
            ? Time::parse($value, 'UTC')
            : parent::mutateDate($value);

        return $date->setTimezone('UTC');
    }
}
