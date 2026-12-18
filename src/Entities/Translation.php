<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities;

use CodeIgniter\Entity\Entity;

/**
 * @property string $created_at
 * @property string $db_connection
 * @property string $entity_id
 * @property string $entity_type
 * @property string $field_name
 * @property string $locale
 * @property string $source_hash
 * @property string $source_locale
 * @property string $translated_value
 * @property string $updated_at
 */
final class Translation extends Entity
{
    protected $dates = [];
}
