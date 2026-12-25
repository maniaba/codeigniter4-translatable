<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Events;

interface TranslationEventInterface
{
    public static function name(): string;
}
