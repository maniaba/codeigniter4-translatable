<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Traits;

use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\TranslationBinding;
use Maniaba\Translatable\TranslationDataset;

trait UseTranslatableTrait
{
    private ?TranslationBinding $translationBinding = null;

    public function attachTranslationContext(EntityReference $reference, TranslationDataset $dataset): void
    {
        $this->translationBinding = new TranslationBinding($reference, $dataset);
    }

    public function detachTranslationContext(): void
    {
        $this->translationBinding = null;
    }

    public function __clone()
    {
        $this->detachTranslationContext();
    }

    public function translationReference(): EntityReference
    {
        return $this->boundTranslationContext()->reference;
    }

    public function getTranslation(string $field, ?string $locale = null): ?string
    {
        $binding = $this->boundTranslationContext();

        return $binding->dataset->getTranslation($binding->reference, $field, $locale);
    }

    public function translated(string $field, ?string $locale = null): ?string
    {
        $binding     = $this->boundTranslationContext();
        $translation = $binding->dataset->withFallback($binding->reference, $field, $locale);
        if ($translation !== null) {
            return $translation;
        }

        $original = $this->__get($field);
        if ($original !== null && ! is_string($original)) {
            throw InvalidTranslation::because('invalidSource', [$field]);
        }

        return $original;
    }

    /**
     * @return array<string, mixed>
     */
    public function toLocalizedArray(?string $locale = null): array
    {
        $binding = $this->boundTranslationContext();
        $result  = $this->toArray();

        foreach ($binding->dataset->fieldsFor($binding->reference) as $field) {
            $value = $binding->dataset->withFallback($binding->reference, $field, $locale);
            if ($value !== null) {
                $result[$field] = $value;
            }
        }

        return $result;
    }

    private function boundTranslationContext(): TranslationBinding
    {
        if (! isset($this->translationBinding->dataset)) {
            throw UnboundEntity::because('unboundEntity');
        }

        return $this->translationBinding;
    }
}
