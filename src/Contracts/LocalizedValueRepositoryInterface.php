<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use CodeIgniter\Database\RawSql;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Enums\StalePolicyEnum;

interface LocalizedValueRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Build a scalar expression on the source connection. Exactly one source locale argument is set.
     *
     * @param non-empty-list<string> $locales         Requested locale followed by its ordered fallbacks.
     * @param bool                   $convertOriginal Align the original with the translation column's character set and collation.
     */
    public function localizedValue(
        TranslationFilterSource $source,
        string $field,
        array $locales,
        ?string $sourceLocale,
        ?string $sourceLocaleField,
        StalePolicyEnum $stalePolicy,
        ?string $tableAlias,
        bool $convertOriginal = false,
    ): RawSql;
}
