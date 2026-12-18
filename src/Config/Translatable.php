<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Config\BaseConfig;
use Config\Translatable as AppTranslatable;
use Maniaba\Translatable\Enums\StalePolicy;

class Translatable extends BaseConfig
{
    public ?string $DBGroup             = null;
    public string $table                = 'translations';
    public ?string $defaultLocale       = null;
    public ?string $defaultSourceLocale = null;

    /**
     * @var list<string>
     */
    public array $supportedLocales = [];

    /**
     * @var array<string, list<string>>
     */
    public array $fallbackLocales = [];

    public int $batchSize      = 500;
    public string $stalePolicy = StalePolicy::Fallback->value;
    public int $maxValueBytes  = 1_048_576;

    /**
     * @internal Resolve the application override before the package defaults.
     */
    public static function resolve(): self
    {
        return class_exists(AppTranslatable::class)
            ? config(AppTranslatable::class)
            : config(self::class);
    }
}
