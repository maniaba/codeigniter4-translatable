<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use CodeIgniter\Database\RawSql;
use Maniaba\Translatable\Definition\TranslationFilterSource;

interface TranslationFilterRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Build a predicate for the given source connection. A null value matches any stored value.
     */
    public function matchingTranslation(TranslationFilterSource $source, string $locale, string $field, ?string $value, ?string $likeSide, bool $negated = false): RawSql;

    /**
     * Check the source and storage schema for translation filters.
     */
    public function checkIdSchema(TranslationFilterSource $source): void;
}
