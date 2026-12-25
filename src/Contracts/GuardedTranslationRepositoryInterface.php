<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Entities\Translation;

interface GuardedTranslationRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Returns null if the exact translation already exists.
     */
    public function insertIfMissing(Translation $translation): ?Translation;

    /**
     * Throws TranslationVersionConflict if the stored version is absent or different.
     */
    public function updateIfVersion(Translation $translation, string $expectedVersion): Translation;
}
