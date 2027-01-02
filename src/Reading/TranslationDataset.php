<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Contracts\TranslationRepositoryResolverInterface;
use Maniaba\Translatable\Definition\EntityDefinition;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Locale\Locales;
use Maniaba\Translatable\TranslationService;

/**
 * A deferred view of the translations for one selected source dataset.
 */
final class TranslationDataset
{
    /**
     * @var array<string, array{reference: EntityReference, original: array<string, mixed>, fields: list<string>, sourceLocale: ?string, localeColumn: ?string, database: int}>
     */
    private array $entries = [];

    /**
     * @var array<int|string, array{reference: EntityReference, row: array<string, mixed>}>
     */
    private array $projections = [];

    /**
     * @var array<string, array<string, array<string, Translation>>>
     */
    private array $loaded = [];

    /**
     * @var array<int, BaseConnection<mixed, mixed>> Source connections by object identity. Sources can share a logical name.
     */
    private array $connections = [];

    /**
     * @internal Construct datasets with TranslationService.
     */
    public function __construct(
        private readonly TranslationRepositoryResolverInterface $repositories,
        private readonly Locales $locales,
        private readonly int $batchSize,
        private readonly StalePolicyEnum $stalePolicy,
        private readonly ?RequestedTranslationCollector $requested = null,
    ) {
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $row
     */
    public function add(EntityDefinition $definition, EntityReference $reference, array $row, int|string|null $projectionKey): void
    {
        $key      = $this->key($reference);
        $original = array_intersect_key($row, array_fill_keys($definition->fields, true));

        // Keep only source text and the fact that a projected value was invalid.
        foreach ($original as &$value) {
            if ($value !== null && ! is_string($value)) {
                $value = false;
            }
        }
        unset($value);

        $sourceLocale = null;

        try {
            $sourceLocale = $definition->localeFor($row);
        } catch (InvalidTranslation $exception) {
            // A partial projection remains usable until that record is localized. A projected tag must be canonical.
            if ($definition->sourceLocaleField !== null && is_string($row[$definition->sourceLocaleField] ?? null)) {
                throw $exception;
            }
        }

        $previous = $this->entries[$key] ?? null;
        if ($previous !== null && ($previous['original'] !== $original || $previous['sourceLocale'] !== $sourceLocale)) {
            throw InvalidTranslation::because('inconsistentProjection');
        }

        $database                                    = $definition->database();
        $this->connections[spl_object_id($database)] = $database;
        $this->entries[$key]                         = [
            'reference'    => $reference,
            'original'     => $original,
            'fields'       => $definition->fields,
            'sourceLocale' => $sourceLocale,
            'localeColumn' => $definition->sourceLocaleField,
            'database'     => spl_object_id($database),
        ];

        if ($projectionKey !== null) {
            $this->projections[$projectionKey] = ['reference' => $reference, 'row' => $row];
        }
    }

    public function getTranslation(EntityReference $reference, string $field, ?string $locale = null): ?string
    {
        return $this->resolve($reference, $field, $locale, false, true)['translation'];
    }

    /**
     * Return the stored row for the exact target locale, regardless of its source hash.
     *
     * Write flows use it to find stale rows to remove and the `version` to pass to the guards of `putBatch()` and
     * `deleteBatch()`. It reads the batch that the other dataset reads load, applies no locale fallback and records
     * no requested translation. It returns a copy, or null for the source locale or when no row is stored. Compare
     * `source_hash` with `TranslationService::sourceHash()`, or use `coverage()`, to tell whether the row is stale.
     */
    public function stored(EntityReference $reference, string $field, ?string $locale = null): ?Translation
    {
        $key    = $this->key($reference);
        $entry  = $this->member($key, $field);
        $target = $this->locales->resolve($locale);
        if ($target === $entry['sourceLocale']) {
            return null;
        }

        $this->locales->target($target);
        $this->load($target);
        $row = $this->loaded[$target][$key][$field] ?? null;

        // A copy keeps a caller's edits, such as a draft value, out of the batch that later reads reuse.
        return $row === null ? null : clone $row;
    }

    public function coverage(EntityReference $reference, string $field, ?string $locale = null): TranslationCoverage
    {
        $resolved = $this->resolve($reference, $field, $locale, true, false);

        return new TranslationCoverage($resolved['requestedLocale'], $resolved['status'], $resolved['displayLocale']);
    }

    /**
     * @internal Return a stored value, including any applicable locale fallback.
     */
    public function withFallback(EntityReference $reference, string $field, ?string $locale = null): ?string
    {
        return $this->resolve($reference, $field, $locale, true, true)['translation'];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function localized(?string $locale = null): array
    {
        $locale    = $this->locales->resolve($locale);
        $localized = [];

        foreach ($this->projections as $key => $projection) {
            $reference = $projection['reference'];
            $row       = $projection['row'];

            foreach ($this->fieldsFor($reference) as $field) {
                $value = $this->withFallback($reference, $field, $locale);
                if ($value !== null) {
                    $row[$field] = $value;
                }
            }
            $localized[$key] = $row;
        }

        return $localized;
    }

    public function preload(?string $locale = null): void
    {
        $this->load($this->locales->resolve($locale));
    }

    public function invalidate(?string $locale = null): void
    {
        if ($locale === null) {
            $this->loaded = [];

            return;
        }

        unset($this->loaded[$this->locales->target($locale)]);
    }

    public function refresh(?string $locale = null): void
    {
        if ($locale !== null) {
            $locale = $this->locales->target($locale);
            $this->invalidate($locale);
            $this->load($locale);

            return;
        }

        $locales = array_keys($this->loaded);
        $this->invalidate();

        foreach ($locales as $loadedLocale) {
            $this->load($loadedLocale);
        }
    }

    /**
     * @return list<string>
     */
    public function fieldsFor(EntityReference $reference): array
    {
        $entry = $this->entries[$this->key($reference)] ?? throw InvalidTranslation::because('datasetMember');

        return $entry['fields'];
    }

    /**
     * @internal Read the original values for an edit without fetching translations.
     *
     * @return array{locale: string, values: array<string, mixed>}
     */
    public function sourceSnapshot(EntityReference $reference): array
    {
        $entry = $this->entries[$this->key($reference)] ?? throw InvalidTranslation::because('datasetMember');
        if ($entry['sourceLocale'] === null) {
            throw IncompleteProjection::because('incompleteProjection', [$entry['localeColumn'] ?? '']);
        }

        return ['locale' => $entry['sourceLocale'], 'values' => $entry['original']];
    }

    /**
     * @return array{requestedLocale: string, status: TranslationStatusEnum, displayLocale: string, translation: ?string}
     */
    private function resolve(EntityReference $reference, string $field, ?string $locale, bool $fallback, bool $request): array
    {
        $key   = $this->key($reference);
        $entry = $this->member($key, $field);

        $original = $entry['original'][$field];
        if ($original !== null && (! is_string($original) || ! mb_check_encoding($original, 'UTF-8'))) {
            throw InvalidTranslation::because('invalidSource', [$field]);
        }

        $target = $this->locales->resolve($locale);
        $result = ['requestedLocale' => $target, 'status' => TranslationStatusEnum::Source, 'displayLocale' => $entry['sourceLocale'], 'translation' => null];
        if ($target === $entry['sourceLocale']) {
            return $result;
        }
        $this->locales->target($target);
        $hash       = TranslationService::sourceHash($entry['sourceLocale'], $original);
        $candidates = $fallback ? [$target, ...$this->locales->fallbacks($target)] : [$target];

        $result['status'] = TranslationStatusEnum::Missing;
        $stored           = null;

        foreach ($candidates as $candidate) {
            if ($candidate === $entry['sourceLocale']) {
                continue;
            }

            $this->load($candidate);
            $translation = $this->loaded[$candidate][$key][$field] ?? null;
            if ($translation === null) {
                continue;
            }

            $current = $translation->source_hash === $hash;
            if ($candidate === $target) {
                $result['status'] = $current ? TranslationStatusEnum::Current : TranslationStatusEnum::Stale;
                $stored           = $translation;
            }
            if ($current || $this->stalePolicy === StalePolicyEnum::UseStale) {
                $result['displayLocale'] = $candidate;
                $result['translation']   = $translation->translated_value;

                break;
            }
        }

        if ($request && $this->requested !== null) {
            $this->report($this->requested, $entry['reference'], $field, $target, $result['status'], $entry['sourceLocale'], $original, $hash, $stored);
        }

        return $result;
    }

    /**
     * Report a display read that lacks a current translation, or withdraw an earlier report that no longer applies.
     */
    private function report(
        RequestedTranslationCollector $requested,
        EntityReference $reference,
        string $field,
        string $locale,
        TranslationStatusEnum $status,
        string $sourceLocale,
        ?string $original,
        string $hash,
        ?Translation $stored,
    ): void {
        $version = $status === TranslationStatusEnum::Stale ? $stored?->version : null;
        // An empty original needs no translation. A stale row without the version format put() accepts cannot be
        // replaced with a guarded write, so it is left to an editor instead of an unguarded automatic update.
        $eligible = $original !== null && $original !== ''
            && ($status === TranslationStatusEnum::Missing
                || ($status === TranslationStatusEnum::Stale && is_string($version) && preg_match('/\A[0-9a-f]{32}\z/', $version) === 1));

        if (! $eligible) {
            $requested->forget($reference, $field, $locale);
        } elseif ($requested->listening()) {
            $requested->record(new RequestedTranslation($reference, $field, $locale, $status, $sourceLocale, $hash, $version));
        }
    }

    /**
     * The dataset entry of a member with a registered field, its projected original and its source language.
     *
     * @return array{reference: EntityReference, original: array<string, mixed>, fields: list<string>, sourceLocale: string, localeColumn: ?string, database: int}
     */
    private function member(string $key, string $field): array
    {
        $entry = $this->entries[$key] ?? throw InvalidTranslation::because('datasetMember');
        if (! in_array($field, $entry['fields'], true)) {
            throw InvalidTranslation::because('invalidField', [$field]);
        }
        if (! array_key_exists($field, $entry['original'])) {
            throw IncompleteProjection::because('incompleteProjection', [$field]);
        }
        if ($entry['sourceLocale'] === null) {
            throw IncompleteProjection::because('incompleteProjection', [$entry['localeColumn'] ?? '']);
        }

        return $entry;
    }

    private function load(string $locale): void
    {
        if (isset($this->loaded[$locale])) {
            return;
        }

        $groups = [];

        foreach ($this->entries as $entry) {
            if ($entry['sourceLocale'] === null || $entry['sourceLocale'] === $locale || $entry['original'] === []) {
                continue;
            }

            $reference = $entry['reference'];
            $database  = $entry['database'];
            $name      = $reference->dbConnection;
            $type      = $reference->entityType;
            $fields    = array_fill_keys(array_keys($entry['original']), true);

            $groups[$database][$name][$type]['ids'][]          = $reference->entityId;
            $groups[$database][$name][$type]['primaryKeyType'] = $reference->primaryKeyType;
            $groups[$database][$name][$type]['fields']         = ($groups[$database][$name][$type]['fields'] ?? []) + $fields;
        }

        $values = [];
        if ($groups !== []) {
            $this->locales->target($locale);
        }

        foreach ($groups as $database => $connections) {
            // Resolve the store at read time, so it follows the connection's current table prefix.
            $store = $this->repositories->forConnection($this->connections[$database]);

            foreach ($connections as $connection => $types) {
                foreach ($types as $type => $group) {
                    foreach (array_chunk($group['ids'], $this->batchSize) as $ids) {
                        $rows = $store->fetchBatch((string) $type, $ids, $locale, array_keys($group['fields']), $group['primaryKeyType']);

                        foreach ($rows as $row) {
                            $reference                                        = $row->reference((string) $connection);
                            $values[$this->key($reference)][$row->field_name] = $row;
                        }
                    }
                }
            }
        }

        $this->loaded[$locale] = $values;
    }

    private function key(EntityReference $reference): string
    {
        return json_encode([$reference->dbConnection, $reference->entityType, $reference->entityId], JSON_THROW_ON_ERROR);
    }
}
