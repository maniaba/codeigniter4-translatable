<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Traits;

use CodeIgniter\Model;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\Reading\TranslationBinding;
use Maniaba\Translatable\Reading\TranslationCoverage;
use Maniaba\Translatable\Reading\TranslationDataset;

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

    /**
     * @internal Use saveLocalized() on the source model.
     */
    public function saveLocalizedWith(Model $model, ?string $locale): bool
    {
        $binding = $this->boundTranslationContext();
        $row     = $this->toRawArray();
        $changes = $this->toRawArray(true);
        // CI4 only includes attributes that still exist in its dirty raw array.
        $changes += array_fill_keys(array_keys(array_diff_key($this->original, $row)), null);

        $originals = service('translatable')->writeLocalizedEntity($model, $binding, $row, $changes, $locale);
        if ($originals === null) {
            return $model->save($this);
        }

        foreach ($originals as $field => $value) {
            $this->attributes[$field] = $value;
        }

        return true;
    }

    public function getTranslation(string $field, ?string $locale = null): ?string
    {
        $binding = $this->boundTranslationContext();

        return $binding->dataset->getTranslation($binding->reference, $field, $locale);
    }

    /**
     * The stored row for the exact locale, current or stale, for a write that needs its value or version.
     * Records no requested translation. See TranslationDataset::stored().
     */
    public function storedTranslation(string $field, ?string $locale = null): ?Translation
    {
        $binding = $this->boundTranslationContext();

        return $binding->dataset->stored($binding->reference, $field, $locale);
    }

    public function translationCoverage(string $field, ?string $locale = null): TranslationCoverage
    {
        $binding = $this->boundTranslationContext();

        return $binding->dataset->coverage($binding->reference, $field, $locale);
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
