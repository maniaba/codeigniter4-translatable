<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities;

use CodeIgniter\Entity\Entity;
use CodeIgniter\I18n\Time;
use Maniaba\Translatable\Entities\Cast\UtcDatetimeCast;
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
    protected $casts = [
        'created_at' => '?utc-datetime',
        'updated_at' => '?utc-datetime',
    ];
    protected $castHandlers = [
        'utc-datetime' => UtcDatetimeCast::class,
    ];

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
}
