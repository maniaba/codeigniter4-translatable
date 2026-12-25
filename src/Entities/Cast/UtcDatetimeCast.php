<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Entities\Cast;

use CodeIgniter\Entity\Cast\DatetimeCast;
use CodeIgniter\I18n\Time;

/**
 * @internal Translation timestamps are stored as UTC strings without a timezone.
 */
final class UtcDatetimeCast extends DatetimeCast
{
    public static function get($value, array $params = []): Time
    {
        $date = is_string($value) && ! is_numeric($value)
            ? Time::parse($value, 'UTC')
            : parent::get($value, $params);

        return $date->setTimezone('UTC');
    }

    public static function set($value, array $params = []): Time
    {
        return self::get($value, $params);
    }
}
