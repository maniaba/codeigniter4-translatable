<?php

declare(strict_types=1);

namespace Config;

final class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public string $table                = 'smoke_translations';
    public ?string $defaultLocale       = 'de';
    public ?string $defaultSourceLocale = 'bs';
    public array $supportedLocales      = ['de', 'en'];
}
