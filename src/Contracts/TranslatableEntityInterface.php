<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Reading\TranslationDataset;

interface TranslatableEntityInterface
{
    public function attachTranslationContext(EntityReference $reference, TranslationDataset $dataset): void;

    public function translationReference(): EntityReference;

    public function getTranslation(string $field, ?string $locale = null): ?string;

    public function translated(string $field, ?string $locale = null): ?string;

    /**
     * @return array<string, mixed>
     */
    public function toLocalizedArray(?string $locale = null): array;
}
