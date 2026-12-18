<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Config\BaseConfig;
use CodeIgniter\Model;
use Maniaba\Translatable\Enums\StalePolicy;
use Maniaba\Translatable\Exceptions\TranslationException;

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
     * @var array<class-string<Model>, array<string, mixed>>
     */
    public array $entities = [];

    /**
     * @internal
     */
    public function tableName(): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $this->table) !== 1) {
            throw TranslationException::because('invalidTable');
        }

        return $this->table;
    }
}
