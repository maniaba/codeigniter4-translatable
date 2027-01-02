<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Entity\Entity;
use CodeIgniter\Events\Events;
use CodeIgniter\Model;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\BatchTranslationDeletionRepositoryInterface;
use Maniaba\Translatable\Contracts\BatchTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\CommitAwareTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\ConnectionAwareTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\GuardedTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\LocalizedValueRepositoryInterface;
use Maniaba\Translatable\Contracts\SourceHashUpgradeRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationFilterRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationRepositoryResolverInterface;
use Maniaba\Translatable\Contracts\ValueLimitedTranslationRepositoryInterface;
use Maniaba\Translatable\Database\TranslationTransaction;
use Maniaba\Translatable\Definition\EntityDefinition;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Definition\EntityRegistry;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Enums\TranslationWriteKindEnum;
use Maniaba\Translatable\Events\TranslationDeleted;
use Maniaba\Translatable\Events\TranslationEventInterface;
use Maniaba\Translatable\Events\TranslationSaved;
use Maniaba\Translatable\Exceptions\BatchTranslationFailed;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\TranslationException;
use Maniaba\Translatable\Locale\Locales;
use Maniaba\Translatable\Reading\RequestedTranslationCollector;
use Maniaba\Translatable\Reading\TranslationBinding;
use Maniaba\Translatable\Reading\TranslationDataset;
use stdClass;

final readonly class TranslationService
{
    private EntityRegistry $registry;
    private Locales $locales;
    private StalePolicyEnum $stalePolicy;
    private RequestedTranslationCollector $requested;

    public function __construct(
        private TranslationRepositoryResolverInterface $repositories,
        private Translatable $config,
        ?RequestedTranslationCollector $requested = null,
    ) {
        // 3.0 stores translations on each source model's connection. A leftover storage group would be ignored silently.
        if (property_exists($config, 'DBGroup')) {
            throw InvalidTranslation::because('removedStorageGroup');
        }
        // A service built with its own config collects with that config's limit. The CI4 factory shares one collector.
        $this->requested = $requested ?? new RequestedTranslationCollector($config->requestedTranslationsLimit);
        $this->registry  = new EntityRegistry($config);
        $this->locales   = new Locales($config);
        if ($config->maxValueBytes < 1) {
            throw InvalidTranslation::because('invalidConfig', ['maxValueBytes']);
        }
        if ($config->batchSize < 1) {
            throw InvalidTranslation::because('invalidConfig', ['batchSize']);
        }
        $this->stalePolicy = StalePolicyEnum::tryFrom($config->stalePolicy)
            ?? throw InvalidTranslation::because('invalidConfig', ['stalePolicy']);
    }

    /**
     * @param array<int|string, array<string, mixed>|Entity|stdClass>|Entity $rows
     */
    public function dataset(Model $model, array|Entity $rows): TranslationDataset
    {
        $dataset    = $this->emptyDataset();
        $definition = $this->registry->forModel($model);

        foreach ($rows instanceof Entity ? [$rows] : $rows as $key => $row) {
            $raw = $this->rawRow($row);
            $dataset->add($definition, $this->rowReference($definition, $raw), $raw, $key);
        }

        return $dataset;
    }

    /**
     * Compose a batch from multiple registered source models. Output order follows the selections and their rows.
     *
     * @param list<array{model: Model, rows: array<int|string, array<string, mixed>|Entity|stdClass>}> $selections
     */
    public function datasetFrom(array $selections): TranslationDataset
    {
        $dataset = $this->emptyDataset();
        $index   = 0;

        foreach ($selections as $selection) {
            $definition = $this->registry->forModel($selection['model']);

            foreach ($selection['rows'] as $row) {
                $raw = $this->rawRow($row);
                $dataset->add($definition, $this->rowReference($definition, $raw), $raw, $index++);
            }
        }

        return $dataset;
    }

    /**
     * Attach or rebind entities to a shared snapshot without retaining the entities themselves.
     *
     * @param array<array-key, Entity> $entities
     */
    public function attach(Model $model, array $entities): TranslationDataset
    {
        $dataset     = $this->emptyDataset();
        $definition  = $this->registry->forModel($model);
        $attachments = [];

        foreach ($entities as $entity) {
            $attach = [$entity, 'attachTranslationContext'];
            if (! is_callable($attach)) {
                continue;
            }

            $row = $entity->toRawArray();
            if (! isset($row[$definition->primaryKey])) {
                continue;
            }

            $reference = $this->rowReference($definition, $row);
            $dataset->add($definition, $reference, $row, null);
            $attachments[] = [$attach, $reference];
        }

        foreach ($attachments as [$attach, $reference]) {
            $attach($reference, $dataset);
        }

        return $dataset;
    }

    /**
     * Send the missing and stale translations requested so far in one TranslationsRequested event.
     *
     * The package flushes automatically after each HTTP request and Spark command. Call this at the end
     * of a long-running job, such as a queue worker's job, to report that job's reads.
     */
    public function flushRequestedTranslations(): int
    {
        return $this->requested->flush();
    }

    public function reference(Model $model, int|string $id): EntityReference
    {
        return $this->registry->forModel($model)->reference($id);
    }

    /** Build the raw localized field value for a projection, LIKE predicate or sort. */
    /**
     * @param bool $convertOriginal Convert or collate the original like the translation column. Enable it only when the
     *                              source column's character set or collation differs from the translation column.
     */
    public function localizedValue(Model $model, string $field, ?string $locale = null, ?string $tableAlias = null, bool $convertOriginal = false): RawSql
    {
        $definition = $this->registry->forModel($model);
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof LocalizedValueRepositoryInterface) {
            throw InvalidTranslation::because('localizedValueRepository');
        }
        if ($tableAlias !== null && preg_match('/\A[a-zA-Z_][a-zA-Z_0-9]{0,63}\z/', $tableAlias) !== 1) {
            throw InvalidTranslation::because('invalidIdentifier', ['tableAlias']);
        }

        $definition->assertField($field);
        $target = $this->locales->resolve($locale);
        if ($target !== $definition->sourceLocale) {
            $this->locales->target($target);
        }

        return $repository->localizedValue(
            $definition->filterSource(),
            $field,
            [$target, ...$this->locales->fallbacks($target)],
            $definition->sourceLocale,
            $definition->sourceLocaleField,
            $this->stalePolicy,
            $tableAlias,
            $convertOriginal,
        );
    }

    /**
     * @internal Build a predicate for the model trait using the SQL repository.
     */
    public function translationExists(Model $model, string $field, ?string $value = null, ?string $likeSide = null, ?string $locale = null, bool $negated = false): RawSql
    {
        $definition = $this->registry->forModel($model);
        $definition->assertField($field);
        $locale = $this->locales->target($locale ?? $this->locales->resolve(null));

        if ($likeSide !== null) {
            $likeSide = strtolower($likeSide);
            if (! in_array($likeSide, ['both', 'before', 'after', 'none'], true)) {
                throw InvalidTranslation::because('invalidLikeSide', [$likeSide]);
            }
        }

        return $this->filterRepository($definition)->matchingTranslation($definition->filterSource(), $locale, $field, $value, $likeSide, $negated);
    }

    /**
     * @internal Diagnose one model from the development Spark command.
     */
    public function checkIdSchema(string $modelClass): void
    {
        if (ENVIRONMENT !== 'development') {
            throw InvalidTranslation::because('idSchemaDevelopment');
        }
        $definition = $this->registry->forModelClass($modelClass);
        $this->filterRepository($definition)->checkIdSchema($definition->filterSource());
    }

    /**
     * @internal Validate the complete model list supplied to the Spark command.
     *
     * @param list<string> $modelClasses
     */
    public function checkDefinitions(array $modelClasses): void
    {
        $registry = new EntityRegistry($this->config);

        foreach ($modelClasses as $modelClass) {
            $registry->forModelClass($modelClass);
        }
    }

    /**
     * @internal The distinct source connections of the supplied models with their logical names.
     * Two sources can share a logical name on different connections, so connections are compared by identity.
     *
     * @param list<string> $modelClasses
     *
     * @return list<array{string, BaseConnection<mixed, mixed>}>
     */
    public function storageConnections(array $modelClasses): array
    {
        $registry    = new EntityRegistry($this->config);
        $connections = [];

        foreach ($modelClasses as $modelClass) {
            $definition = $registry->forModelClass($modelClass);
            $database   = $definition->database();

            $connections[spl_object_id($database)] ??= [$definition->connection, $database];
        }

        return array_values($connections);
    }

    private function filterRepository(EntityDefinition $definition): TranslationFilterRepositoryInterface
    {
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof TranslationFilterRepositoryInterface) {
            throw InvalidTranslation::because('translationFilterRepository');
        }

        return $repository;
    }

    /**
     * The translation store on the connection of the definition's source model.
     */
    private function repositoryFor(EntityDefinition $definition): TranslationRepositoryInterface
    {
        return $this->repositories->forConnection($definition->database());
    }

    /**
     * SHA-256 of the v2 fingerprint bytes: "v2", NUL, the canonical source locale, NUL, then NUL for SQL NULL
     * or 0x01 followed by the raw UTF-8 source text.
     */
    public static function sourceHash(string $sourceLocale, ?string $sourceValue): string
    {
        return hash('sha256', "v2\0" . Locales::canonical($sourceLocale) . "\0" . ($sourceValue === null ? "\0" : "\1" . $sourceValue));
    }

    /**
     * Replace the 1.x (v1) source hashes of a model's current translations with v2 hashes.
     *
     * A stored row is upgraded only when its v1 hash matches the current original, so a stale translation
     * keeps its v1 hash and stays stale. Sources outside the source scope or soft deleted are skipped.
     * Repeated runs are idempotent.
     *
     * @param class-string<Model>|Model $model
     *
     * @return int The number of upgraded translation rows.
     */
    public function upgradeSourceHashes(Model|string $model): int
    {
        $definition = is_string($model) ? $this->registry->forModelClass($model) : $this->registry->forModel($model);
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof SourceHashUpgradeRepositoryInterface) {
            throw InvalidTranslation::because('sourceHashUpgradeRepository');
        }

        $upgraded = 0;
        $after    = null;

        do {
            $rows = $definition->persistedPage($definition->fields, $after, $this->config->batchSize);
            if ($rows === []) {
                break;
            }

            $ids          = array_map(strval(...), array_keys($rows));
            $after        = $definition->reference($ids[array_key_last($ids)]);
            $replacements = [];

            $stored = $repository->fetchAllLocales($definition->key, $ids, $definition->fields, $definition->primaryKeyType);

            foreach ($stored as $translation) {
                $row      = $rows[$translation->entity_id];
                $locale   = $definition->localeFor($row);
                $original = $this->sourceText($row, $translation->field_name);
                if (hash_equals(self::legacySourceHash($locale, $original), $translation->source_hash)) {
                    $replacements[] = ['translation' => $translation, 'sourceHash' => self::sourceHash($locale, $original)];
                }
            }

            $upgraded += $repository->replaceSourceHashes($replacements);
        } while (count($rows) === $this->config->batchSize);

        return $upgraded;
    }

    /**
     * The 1.x fingerprint, kept only to verify stored rows during upgradeSourceHashes().
     */
    private static function legacySourceHash(string $sourceLocale, ?string $sourceValue): string
    {
        return hash('sha256', json_encode(
            ['v1', $sourceLocale, $sourceValue],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, string>
     */
    public function sourceHashes(EntityReference $reference, array $fields): array
    {
        $definition = $this->registry->forReference($reference);

        foreach ($fields as $field) {
            $definition->assertField($field);
        }

        $source = $definition->persisted($reference, $fields);
        $locale = $definition->localeFor($source);
        $hashes = [];

        foreach ($fields as $field) {
            $hashes[$field] = self::sourceHash($locale, $this->sourceText($source, $field));
        }

        return $hashes;
    }

    public function find(EntityReference $reference, string $locale, string $field): ?Translation
    {
        $definition = $this->registry->forReference($reference);
        $definition->assertField($field);

        return $this->repositoryFor($definition)->find($reference, $this->locales->target($locale), $field);
    }

    /**
     * @return list<Translation>
     */
    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        return $this->repositoryFor($this->registry->forReference($reference))->listTranslations($reference, $locale === null ? null : $this->locales->target($locale));
    }

    public function put(EntityReference $reference, string $locale, string $field, string $value, ?string $expectedSourceHash = null, ?string $expectedVersion = null): Translation
    {
        $values = [$field => $value];
        $hashes = $expectedSourceHash === null ? [] : [$field => $expectedSourceHash];
        if ($expectedVersion === null) {
            return $this->putMany($reference, $locale, $values, $hashes)[0];
        }
        if (preg_match('/\A[0-9a-f]{32}\z/', $expectedVersion) !== 1) {
            throw InvalidTranslation::because('invalidTranslationVersion');
        }

        $definition = $this->registry->forReference($reference);
        $repository = $this->guardedRepository($definition);
        $saved      = $repository->updateIfVersion(
            $this->prepareWrite($definition, $reference, $locale, $values, $hashes)[0],
            $expectedVersion,
        );
        $this->notifySaved($repository, $reference, [$saved], TranslationWriteKindEnum::Updated);

        return $saved;
    }

    public function putIfMissing(EntityReference $reference, string $locale, string $field, string $value, ?string $expectedSourceHash = null): ?Translation
    {
        $definition = $this->registry->forReference($reference);
        $repository = $this->guardedRepository($definition);
        $saved      = $repository->insertIfMissing($this->prepareWrite(
            $definition,
            $reference,
            $locale,
            [$field => $value],
            $expectedSourceHash === null ? [] : [$field => $expectedSourceHash],
        )[0]);
        if ($saved !== null) {
            $this->notifySaved($repository, $reference, [$saved], TranslationWriteKindEnum::Created);
        }

        return $saved;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $expectedSourceHashes
     *
     * @return list<Translation>
     */
    public function putMany(EntityReference $reference, string $locale, array $values, array $expectedSourceHashes = []): array
    {
        $definition = $this->registry->forReference($reference);
        $prepared   = $this->prepareWrite($definition, $reference, $locale, $values, $expectedSourceHashes);

        return $prepared === [] ? [] : $this->upsertAndNotify($this->repositoryFor($definition), $reference, $prepared);
    }

    /**
     * Write multiple source records for one locale in one shared transaction.
     *
     * @param array<array-key, array<string, string>>      $valuesById
     * @param array<array-key, array<string, string>>      $expectedSourceHashes
     * @param array<array-key, array<string, string|null>> $expectedVersions
     *
     * @return array<array-key, array<string, Translation>>
     */
    public function putBatch(Model $model, string $locale, array $valuesById, array $expectedSourceHashes = [], array $expectedVersions = []): array
    {
        $definition = $this->registry->forModel($model);
        $target     = $this->locales->target($locale);
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof BatchTranslationRepositoryInterface || ! $repository->usesConnection($model->db)) {
            throw InvalidTranslation::because('batchTranslationStorage');
        }
        if (array_diff_key($expectedSourceHashes + $expectedVersions, $valuesById) !== []) {
            throw InvalidTranslation::because('invalidTranslationBatch');
        }

        if ($valuesById === []) {
            return [];
        }

        $references  = [];
        $submissions = [];
        $guards      = [];

        foreach ($valuesById as $id => $values) {
            $reference = $this->batchReference($definition, $model, $id, array_map(strval(...), array_keys((array) $values)));
            $key       = $reference->entityId;

            try {
                if (isset($references[$key]) || ! is_array($values) || $values === []
                                             || (array_key_exists($id, $expectedSourceHashes) && ! is_array($expectedSourceHashes[$id]))
                                             || (array_key_exists($id, $expectedVersions) && ! is_array($expectedVersions[$id]))
                ) {
                    throw InvalidTranslation::because('invalidTranslationBatch');
                }

                $references[$key]  = $reference;
                $submissions[$key] = $this->validateSubmissions($definition, [
                    $target => ['values' => $values, 'hashes' => $expectedSourceHashes[$id] ?? []],
                ]);
                $guards[$key] = $expectedVersions[$id] ?? [];

                foreach ($guards[$key] as $field => $version) {
                    if (! isset($values[$field]) || ($version !== null && (! is_string($version) || preg_match('/\A[0-9a-f]{32}\z/', $version) !== 1))) {
                        throw InvalidTranslation::because('invalidTranslationVersion');
                    }
                }
            } catch (TranslationException $e) {
                throw BatchTranslationFailed::forRecord($key, array_map(strval(...), array_keys((array) $values)), $e);
            }
        }

        $rows = TranslationTransaction::run($model->db, function () use ($definition, $references, $submissions, $guards, $target, $repository): array {
            $rows = [];

            foreach (array_chunk($references, $this->config->batchSize, true) as $chunk) {
                $fields      = [];
                $chunkGuards = [];

                foreach (array_keys($chunk) as $key) {
                    $fields += $submissions[$key][$target]['values'];
                    $chunkGuards[$key] = $guards[$key];
                }

                $sources  = $definition->persistedBatch(array_values($chunk), array_keys($fields));
                $prepared = [];

                foreach ($chunk as $key => $reference) {
                    $submission = $submissions[$key][$target];
                    if (! isset($sources[$key])) {
                        throw BatchTranslationFailed::forRecord($reference->entityId, array_keys($submission['values']), SourceNotFound::because('sourceMissing'));
                    }

                    // Validate related fields together above. Track the exact field for source conflicts.
                    foreach ($submission['values'] as $field => $value) {
                        $change = ['values' => [$field => $value], 'hashes' => $submission['hashes']];

                        try {
                            $prepared[] = $this->prepareTranslations($definition, $reference, [$target => $change], $sources[$key])[0];
                        } catch (TranslationException $e) {
                            throw BatchTranslationFailed::forRecord($reference->entityId, [$field], $e);
                        }
                    }
                }

                $rows += $repository->writeBatch($prepared, $chunkGuards);
            }

            return $rows;
        });

        foreach ($rows as $key => $saved) {
            // Report each guard type with the same kind as put(), putIfMissing() and putMany().
            $byKind = ['upserted' => [], 'created' => [], 'updated' => []];

            foreach ($saved as $field => $translation) {
                $kind            = ! array_key_exists($field, $guards[$key]) ? 'upserted' : ($guards[$key][$field] === null ? 'created' : 'updated');
                $byKind[$kind][] = $translation;
            }

            foreach ($byKind as $kind => $translations) {
                $this->notifySaved($repository, $references[$key], $translations, TranslationWriteKindEnum::from($kind));
            }
        }

        return $rows;
    }

    /**
     * @param list<Translation> $prepared
     *
     * @return list<Translation>
     */
    private function upsertAndNotify(TranslationRepositoryInterface $repository, EntityReference $reference, array $prepared): array
    {
        $saved = $repository->upsertMany($prepared);
        $this->notifySaved($repository, $reference, $saved);

        return $saved;
    }

    /**
     * @param list<Translation> $saved
     */
    private function notifySaved(TranslationRepositoryInterface $repository, EntityReference $reference, array $saved, TranslationWriteKindEnum $kind = TranslationWriteKindEnum::Upserted): void
    {
        if ($saved === []) {
            return;
        }

        $fieldsByLocale = [];

        foreach ($saved as $translation) {
            $fieldsByLocale[$translation->locale][] = $translation->field_name;
        }

        $this->notify($repository, new TranslationSaved($reference, $fieldsByLocale, $kind));
    }

    private function notify(TranslationRepositoryInterface $repository, TranslationEventInterface $event): void
    {
        if ($repository instanceof CommitAwareTranslationRepositoryInterface) {
            $repository->afterCommit(static function () use ($event): void {
                Events::trigger($event::name(), $event);
            });
        }
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $expectedSourceHashes
     *
     * @return list<Translation>
     */
    private function prepareWrite(EntityDefinition $definition, EntityReference $reference, string $locale, array $values, array $expectedSourceHashes): array
    {
        $submissions = $this->validateSubmissions($definition, [
            $locale => ['values' => $values, 'hashes' => $expectedSourceHashes],
        ]);

        return $submissions === []
            ? []
            : $this->prepareTranslations($definition, $reference, $submissions);
    }

    private function guardedRepository(EntityDefinition $definition): GuardedTranslationRepositoryInterface
    {
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof GuardedTranslationRepositoryInterface) {
            throw InvalidTranslation::because('guardedTranslationRepository');
        }

        return $repository;
    }

    /**
     * @internal Write translated changes from a bound entity and return the original values to restore.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $changes
     *
     * @return array<string, string|null>|null Null delegates a source-locale edit to the native model.
     */
    public function writeLocalizedEntity(Model $model, TranslationBinding $binding, array $row, array $changes, ?string $locale): ?array
    {
        $definition = $this->registry->forModel($model);
        $reference  = $binding->reference;
        if (array_key_exists($definition->primaryKey, $changes)) {
            throw InvalidTranslation::because('changedModelWriteId');
        }
        $current = $this->rowReference($definition, $row);
        if ($current->entityId !== $reference->entityId || $current->modelClass !== $reference->modelClass
                                                        || $current->dbConnection !== $reference->dbConnection || $current->entityType !== $reference->entityType
                                                        || $current->primaryKeyType !== $reference->primaryKeyType
        ) {
            throw InvalidTranslation::because('mismatchedReference');
        }

        $snapshot = $binding->dataset->sourceSnapshot($reference);
        $target   = $this->locales->resolve($locale);
        if ($target === $snapshot['locale']) {
            $localeColumn = $definition->sourceLocaleField;
            if ($localeColumn !== null && $definition->localeFor($definition->persisted($reference, [])) !== $target) {
                throw SourceRevisionConflict::because('sourceConflict', [$localeColumn]);
            }

            return null;
        }
        $this->locales->target($target);

        $fields       = array_fill_keys($definition->fields, true);
        $otherChanges = array_diff_key($changes, $fields);
        if ($model->__get('protectFields')) {
            // Ignore transient attributes that the CI4 model would strip from a write.
            $otherChanges = array_intersect_key($otherChanges, array_fill_keys($model->__get('allowedFields'), true));
        }
        if ($otherChanges !== []) {
            throw InvalidTranslation::because('mixedLocalizedWrite', [implode(', ', array_keys($otherChanges))]);
        }

        $values    = [];
        $originals = [];
        $hashes    = [];

        foreach (array_intersect_key($changes, $fields) as $field => $value) {
            $original = $this->sourceText($snapshot['values'], $field);
            $definition->assertSourceValue($field, $original);
            if (! is_string($value)) {
                throw InvalidTranslation::because('invalidValue', [$field]);
            }

            $values[$field]    = $value;
            $originals[$field] = $original;
            $hashes[$field]    = self::sourceHash($snapshot['locale'], $original);
        }

        if ($values !== []) {
            $this->putMany($reference, $target, $values, $hashes);
            $binding->dataset->invalidate($target);
        }

        return $originals;
    }

    /**
     * @internal Called by the model trait around one native write.
     *
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $translations
     * @param Closure(): array{bool|int|string, int|string|null}                                 $write
     */
    public function writeModel(Model $model, array $translations, Closure $write): bool|int|string
    {
        $definition  = $this->registry->forModel($model);
        $submissions = $this->validateSubmissions($definition, $translations);
        if ($submissions === []) {
            throw InvalidTranslation::because('noPendingTranslations');
        }

        $db            = $model->db;
        $repository    = $this->repositoryFor($definition);
        $sharedStorage = $repository instanceof ConnectionAwareTranslationRepositoryInterface && $repository->usesConnection($db);
        if ($db->transDepth > 0 && ! $sharedStorage) {
            throw InvalidTranslation::because('separateSourceTransaction');
        }

        $outcome = TranslationTransaction::run($db, function () use ($write, $definition, $model, $submissions, $db, $sharedStorage, $repository): array|false {
            [$result, $id] = $write();
            if ($result === false) {
                return false;
            }
            if ($id === null) {
                throw InvalidTranslation::because('unresolvedModelWrite');
            }
            if (! $db->transStatus()) {
                throw StorageFailure::because('storageFailure');
            }

            $definition->assertModel($model);
            $reference = $definition->reference($id);
            $prepared  = $this->prepareTranslations($definition, $reference, $submissions);

            return [$result, $reference, $sharedStorage ? $repository->upsertMany($prepared) : $prepared];
        });
        if ($outcome === false) {
            return false;
        }

        [$result, $reference, $translations] = $outcome;
        // A separate storage connection can publish only after the source commits.
        if ($sharedStorage) {
            $this->notifySaved($repository, $reference, $translations);
        } else {
            $this->upsertAndNotify($repository, $reference, $translations);
        }

        return $result;
    }

    /**
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $translations
     *
     * @return array<string, array{values: array<string, string>, hashes: array<string, string>}>
     */
    private function validateSubmissions(EntityDefinition $definition, array $translations): array
    {
        $submissions = [];
        // The store that receives the translations defines the column limit, which can differ from the source connection.
        $repository  = $this->repositoryFor($definition);
        $columnLimit = $repository instanceof ValueLimitedTranslationRepositoryInterface ? $repository->valueByteLimit() : null;

        foreach ($translations as $locale => $submission) {
            $target = $this->locales->target((string) $locale);
            $values = $submission['values'];

            foreach ($values as $field => $value) {
                $definition->assertField((string) $field);
                if (! is_string($value) || strlen($value) > $this->config->maxValueBytes || ! mb_check_encoding($value, 'UTF-8')) {
                    throw InvalidTranslation::because('invalidValue', [(string) $field]);
                }
                // Reject a value the package column cannot hold before the write, instead of a generic storage failure.
                if ($columnLimit !== null && strlen($value) > $columnLimit) {
                    throw InvalidTranslation::because('storeValueLimit', [(string) $field, (string) $columnLimit]);
                }
            }

            foreach ($submission['hashes'] as $field => $hash) {
                if (! array_key_exists($field, $values) || ! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                    throw InvalidTranslation::because('invalidHash');
                }
            }
            if ($values !== []) {
                $definition->validateTranslations($target, $values);
                $submissions[$target] = $submission;
            }
        }

        return $submissions;
    }

    /**
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $submissions
     * @param array<string, mixed>|null                                                          $source
     *
     * @return list<Translation>
     */
    private function prepareTranslations(EntityDefinition $definition, EntityReference $reference, array $submissions, ?array $source = null): array
    {
        $fields = [];

        foreach ($submissions as $submission) {
            $fields += $submission['values'];
        }
        $source ??= $definition->persisted($reference, array_keys($fields));
        $sourceLocale = $definition->localeFor($source);
        $hashes       = [];

        foreach (array_keys($fields) as $field) {
            $original = $this->sourceText($source, $field);
            // Report a missing opt-in before comparing a caller's source fingerprint.
            $definition->assertSourceValue($field, $original);
            $hashes[$field] = self::sourceHash($sourceLocale, $original);
        }

        $idColumns                                       = ['entity_id' => null, 'entity_id_string' => null];
        $idColumns[$reference->primaryKeyType->column()] = $reference->entityId;
        $prepared                                        = [];

        foreach ($submissions as $target => $submission) {
            foreach ($submission['values'] as $field => $value) {
                $hash = $hashes[$field];
                if (isset($submission['hashes'][$field]) && $submission['hashes'][$field] !== $hash) {
                    throw SourceRevisionConflict::because('sourceConflict', [$field]);
                }
                if ($target === $sourceLocale) {
                    throw InvalidTranslation::because('sourceLocale');
                }

                $prepared[] = new Translation([
                    'entity_type' => $reference->entityType,
                    ...$idColumns,
                    'locale'           => $target,
                    'field_name'       => $field,
                    'translated_value' => $value,
                    'source_locale'    => $sourceLocale,
                    'source_hash'      => $hash,
                ]);
            }
        }

        return $prepared;
    }

    public function delete(EntityReference $reference, string $locale, string $field): bool
    {
        $definition = $this->registry->forReference($reference);
        $definition->assertField($field);

        return $this->deleteAndNotify($definition, $reference, $this->locales->target($locale), $field) > 0;
    }

    public function deleteLocale(EntityReference $reference, string $locale): int
    {
        return $this->deleteAndNotify($this->registry->forReference($reference), $reference, $this->locales->target($locale));
    }

    public function deleteAll(EntityReference $reference): int
    {
        return $this->deleteAndNotify($this->registry->forReference($reference), $reference);
    }

    /**
     * Delete selected fields of many source records for one locale in one shared transaction.
     * Other fields and locales are preserved. A field without a stored translation is skipped.
     *
     * @param array<array-key, list<string>>          $fieldsById
     * @param array<array-key, array<string, string>> $expectedVersions
     *
     * @return array<array-key, list<string>> Deleted fields keyed by canonical ID.
     */
    public function deleteBatch(Model $model, string $locale, array $fieldsById, array $expectedVersions = []): array
    {
        $definition = $this->registry->forModel($model);
        $target     = $this->locales->target($locale);
        $repository = $this->repositoryFor($definition);
        if (! $repository instanceof BatchTranslationDeletionRepositoryInterface || ! $repository->usesConnection($model->db)) {
            throw InvalidTranslation::because('batchDeletionStorage');
        }
        if (array_diff_key($expectedVersions, $fieldsById) !== []) {
            throw InvalidTranslation::because('invalidTranslationBatch');
        }

        if ($fieldsById === []) {
            return [];
        }

        $references = [];
        $fields     = [];
        $guards     = [];

        foreach ($fieldsById as $id => $requested) {
            $named     = is_array($requested) ? array_values(array_filter($requested, is_string(...))) : [];
            $reference = $this->batchReference($definition, $model, $id, $named);
            $key       = $reference->entityId;

            try {
                if (isset($references[$key]) || ! is_array($requested) || $requested === [] || ! array_is_list($requested)
                                             || count($named) !== count($requested) || count(array_unique($named)) !== count($named)
                                             || (array_key_exists($id, $expectedVersions) && ! is_array($expectedVersions[$id]))
                ) {
                    throw InvalidTranslation::because('invalidTranslationBatch');
                }

                foreach ($named as $field) {
                    $definition->assertField($field);
                }

                foreach ($expectedVersions[$id] ?? [] as $field => $version) {
                    if (! in_array($field, $named, true) || ! is_string($version) || preg_match('/\A[0-9a-f]{32}\z/', $version) !== 1) {
                        throw InvalidTranslation::because('invalidTranslationVersion');
                    }
                }
            } catch (TranslationException $e) {
                throw BatchTranslationFailed::forRecord($key, $named, $e);
            }

            $references[$key] = $reference;
            $fields[$key]     = $named;
            $guards[$key]     = $expectedVersions[$id] ?? [];
        }

        $deleted = TranslationTransaction::run($model->db, function () use ($references, $fields, $guards, $target, $repository): array {
            $deleted = [];

            foreach (array_chunk($references, $this->config->batchSize, true) as $chunk) {
                $deleted += $repository->deleteBatch($chunk, $target, array_intersect_key($fields, $chunk), array_intersect_key($guards, $chunk));
            }

            return $deleted;
        });

        // Report each deleted field like delete() so listeners never see a locale-wide removal.
        foreach ($deleted as $key => $removed) {
            foreach ($removed as $field) {
                $this->notify($repository, new TranslationDeleted($references[$key], $target, $field, 1));
            }
        }

        return $deleted;
    }

    /**
     * Validate a batch ID, including the driver's integer range, before the first chunk runs.
     *
     * @param list<string> $fields
     */
    private function batchReference(EntityDefinition $definition, Model $model, int|string $id, array $fields): EntityReference
    {
        try {
            $reference = $definition->reference($id);
            $reference->idForQuery($model->db->getPlatform());

            return $reference;
        } catch (TranslationException $e) {
            throw BatchTranslationFailed::forRecord((string) $id, $fields, $e);
        }
    }

    private function deleteAndNotify(EntityDefinition $definition, EntityReference $reference, ?string $locale = null, ?string $field = null): int
    {
        $repository = $this->repositoryFor($definition);
        $affected   = $repository->delete($reference, $locale, $field);
        if ($affected > 0) {
            $this->notify($repository, new TranslationDeleted($reference, $locale, $field, $affected));
        }

        return $affected;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function sourceText(array $source, string $field): ?string
    {
        if (! array_key_exists($field, $source)) {
            throw IncompleteProjection::because('incompleteProjection', [$field]);
        }
        $value = $source[$field];
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8'))) {
            throw InvalidTranslation::because('invalidSource', [$field]);
        }

        return $value;
    }

    private function emptyDataset(): TranslationDataset
    {
        return new TranslationDataset($this->repositories, $this->locales, $this->config->batchSize, $this->stalePolicy, $this->requested);
    }

    /**
     * @param array<string, mixed>|Entity|stdClass $row
     *
     * @return array<string, mixed>
     */
    private function rawRow(array|Entity|stdClass $row): array
    {
        return $row instanceof Entity ? $row->toRawArray() : (array) $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowReference(EntityDefinition $definition, array $row): EntityReference
    {
        $id = $row[$definition->primaryKey] ?? null;
        if (! is_int($id) && ! is_string($id)) {
            throw IncompleteProjection::because('incompleteProjection', [$definition->primaryKey]);
        }

        return $definition->reference($id);
    }
}
