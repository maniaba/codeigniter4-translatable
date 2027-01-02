<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Config\BaseConfig;
use Maniaba\Translatable\Enums\StalePolicyEnum;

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
    public string $stalePolicy = StalePolicyEnum::Fallback->value;
    public int $maxValueBytes  = 1_048_576;

    /**
     * Number of requested missing or stale translations collected before TranslationsRequested is sent early.
     */
    public int $requestedTranslationsLimit = 1000;
}
