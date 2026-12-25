<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use Closure;
use CodeIgniter\Database\RawSql;
use CodeIgniter\Entity\Entity;
use CodeIgniter\Model;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\LikeSideEnum;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Repositories\TranslationRepository;
use stdClass;

final readonly class TranslationService
{
    private EntityRegistry $registry;
    private Locales $locales;
    private StalePolicyEnum $stalePolicy;

    public function __construct(
        private TranslationRepositoryInterface $repository,
        private Translatable $config,
    ) {
        $this->registry = new EntityRegistry($config);
        $this->locales  = new Locales($config);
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

    public function reference(Model $model, int|string $id): EntityReference
    {
        return $this->registry->forModel($model)->reference($id);
    }

    /**
     * @internal Build a predicate for the model trait using the SQL repository.
     */
    public function translationExists(Model $model, string $field, string $value, LikeSideEnum|string|null $likeSide = null, ?string $locale = null): RawSql
    {
        $definition = $this->registry->forModel($model);
        $definition->assertField($field);
        $locale = $this->locales->target($locale ?? $this->locales->resolve(null));

        if (is_string($likeSide)) {
            $side     = strtolower($likeSide);
            $likeSide = LikeSideEnum::tryFrom($side) ?? throw InvalidTranslation::because('invalidLikeSide', [$side]);
        }

        if (! $this->repository instanceof TranslationRepository) {
            throw InvalidTranslation::because('translationFilterRepository');
        }

        return $this->repository->matchingTranslation($model->db, $definition, $locale, $field, $value, $likeSide);
    }

    /**
     * @internal Diagnose one model from the development Spark command.
     */
    public function checkIdSchema(string $modelClass): void
    {
        if (ENVIRONMENT !== 'development') {
            throw InvalidTranslation::because('idSchemaDevelopment');
        }
        if (! $this->repository instanceof TranslationRepository) {
            throw InvalidTranslation::because('translationFilterRepository');
        }

        $this->repository->checkIdSchema($this->registry->forModelClass($modelClass));
    }

    public static function sourceHash(string $sourceLocale, ?string $sourceValue): string
    {
        return hash('sha256', json_encode(
            ['v1', Locales::canonical($sourceLocale), $sourceValue],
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
        $this->registry->forReference($reference)->assertField($field);

        return $this->repository->find($reference, $this->locales->target($locale), $field);
    }

    /**
     * @return list<Translation>
     */
    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        $this->registry->forReference($reference);

        return $this->repository->listTranslations($reference, $locale === null ? null : $this->locales->target($locale));
    }

    public function put(EntityReference $reference, string $locale, string $field, string $value, ?string $expectedSourceHash = null): Translation
    {
        return $this->putMany(
            $reference,
            $locale,
            [$field => $value],
            $expectedSourceHash === null ? [] : [$field => $expectedSourceHash],
        )[0];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $expectedSourceHashes
     *
     * @return list<Translation>
     */
    public function putMany(EntityReference $reference, string $locale, array $values, array $expectedSourceHashes = []): array
    {
        $definition  = $this->registry->forReference($reference);
        $submissions = $this->validateSubmissions($definition, [
            $locale => ['values' => $values, 'hashes' => $expectedSourceHashes],
        ]);

        return $submissions === []
            ? []
            : $this->repository->upsertMany($this->prepareTranslations($definition, $reference, $submissions));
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
        $owner         = $db->transDepth === 0;
        $sharedStorage = $this->repository instanceof TranslationRepository && $this->repository->usesConnection($db);
        if (! $owner && ! $sharedStorage) {
            throw InvalidTranslation::because('separateSourceTransaction');
        }
        if (! $db->transStatus() || ($owner && ! $db->transBegin())) {
            throw StorageFailure::because('storageFailure');
        }

        try {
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

            // With separate connections, only publish translations for a committed source.
            if (! $sharedStorage && ! $db->transCommit()) {
                throw StorageFailure::because('storageFailure');
            }

            $this->repository->upsertMany($prepared);

            if ($sharedStorage && (! $db->transStatus() || ($owner && ! $db->transCommit()))) {
                throw StorageFailure::because('storageFailure');
            }

            return $result;
        } finally {
            if ($owner && $db->transDepth > 0) {
                $db->transRollback();
            }
            if ($owner && ! $db->transStatus()) {
                $db->resetTransStatus();
            }
        }
    }

    /**
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $translations
     *
     * @return array<string, array{values: array<string, string>, hashes: array<string, string>}>
     */
    private function validateSubmissions(EntityDefinition $definition, array $translations): array
    {
        $submissions = [];

        foreach ($translations as $locale => $submission) {
            $target = $this->locales->target((string) $locale);
            $values = $submission['values'];

            foreach ($values as $field => $value) {
                $definition->assertField((string) $field);
                if (! is_string($value) || strlen($value) > $this->config->maxValueBytes || ! mb_check_encoding($value, 'UTF-8')) {
                    throw InvalidTranslation::because('invalidValue', [(string) $field]);
                }
            }

            foreach ($submission['hashes'] as $field => $hash) {
                if (! array_key_exists($field, $values) || ! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                    throw InvalidTranslation::because('invalidHash');
                }
            }
            if ($values !== []) {
                $submissions[$target] = $submission;
            }
        }

        return $submissions;
    }

    /**
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $submissions
     *
     * @return list<Translation>
     */
    private function prepareTranslations(EntityDefinition $definition, EntityReference $reference, array $submissions): array
    {
        $fields = [];

        foreach ($submissions as $submission) {
            $fields += $submission['values'];
        }
        $source       = $definition->persisted($reference, array_keys($fields));
        $sourceLocale = $definition->localeFor($source);
        if (isset($submissions[$sourceLocale])) {
            throw InvalidTranslation::because('sourceLocale');
        }

        $hashes = [];

        foreach (array_keys($fields) as $field) {
            $original = $this->sourceText($source, $field);
            if ($original === null) {
                throw InvalidTranslation::because('invalidSource', [$field]);
            }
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

                $prepared[] = new Translation([
                    'db_connection' => $reference->dbConnection,
                    'entity_type'   => $reference->entityType,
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
        $this->registry->forReference($reference)->assertField($field);

        return $this->repository->delete($reference, $this->locales->target($locale), $field) > 0;
    }

    public function deleteLocale(EntityReference $reference, string $locale): int
    {
        $this->registry->forReference($reference);

        return $this->repository->delete($reference, $this->locales->target($locale));
    }

    public function deleteAll(EntityReference $reference): int
    {
        $this->registry->forReference($reference);

        return $this->repository->delete($reference);
    }

    /**
     * @param array<string, mixed> $source
     */
    private function sourceText(array $source, string $field): ?string
    {
        $value = $source[$field];
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8'))) {
            throw InvalidTranslation::because('invalidSource', [$field]);
        }

        return $value;
    }

    private function emptyDataset(): TranslationDataset
    {
        return new TranslationDataset($this->repository, $this->locales, $this->config->batchSize, $this->stalePolicy);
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
