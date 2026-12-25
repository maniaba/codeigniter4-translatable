<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

enum PrimaryKeyType: string
{
    case Integer = 'integer';
    case String  = 'string';

    /**
     * @internal
     */
    public function column(): string
    {
        return match ($this) {
            self::Integer => 'entity_id',
            self::String  => 'entity_id_string',
        };
    }
}
