<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Model;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;

final class TranslationService
{
    private readonly EntityRegistry $registry;
    private readonly Locales $locales;

    public function __construct(
        private readonly TranslationRepositoryInterface $repository,
        private readonly Translatable $config,
    ) {
        $this->registry = new EntityRegistry($config);
        $this->locales = new Locales($config);
        if ($config->maxValueBytes < 1) {
            throw InvalidTranslation::because('invalidConfig', ['maxValueBytes']);
        }
    }

    public function reference(Model $model, int|string $id): EntityReference
    {
        return $this->registry->forModel($model)->reference($id);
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

    /** @return list<Translation> */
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
        $definition = $this->registry->forReference($reference);
        $target = $this->locales->target($locale);

        foreach ($values as $field => $value) {
            $definition->assertField((string) $field);
            if (! is_string($value) || strlen($value) > $this->config->maxValueBytes || ! mb_check_encoding($value, 'UTF-8')) {
                throw InvalidTranslation::because('invalidValue', [(string) $field]);
            }
        }
        foreach ($expectedSourceHashes as $field => $hash) {
            if (! array_key_exists($field, $values) || ! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
                throw InvalidTranslation::because('invalidHash');
            }
        }
        if ($values === []) {
            return [];
        }

        $source = $definition->persisted($reference, array_keys($values));
        $sourceLocale = $definition->localeFor($source);
        if ($sourceLocale === $target) {
            throw InvalidTranslation::because('sourceLocale');
        }

        $translations = [];
        foreach ($values as $field => $value) {
            $original = $this->sourceText($source, $field);
            if ($original === null) {
                throw InvalidTranslation::because('invalidSource', [$field]);
            }

            $hash = self::sourceHash($sourceLocale, $original);
            if (isset($expectedSourceHashes[$field]) && $expectedSourceHashes[$field] !== $hash) {
                throw SourceRevisionConflict::because('sourceConflict', [$field]);
            }

            $translations[] = new Translation([
                'db_connection' => $reference->dbConnection,
                'entity_type' => $reference->entityType,
                'entity_id' => $reference->entityId,
                'locale' => $target,
                'field_name' => $field,
                'translated_value' => $value,
                'source_locale' => $sourceLocale,
                'source_hash' => $hash,
            ]);
        }

        return $this->repository->upsertMany($translations);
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

    /** @param array<string, mixed> $source */
    private function sourceText(array $source, string $field): ?string
    {
        $value = $source[$field];
        if ($value !== null && (! is_string($value) || ! mb_check_encoding($value, 'UTF-8'))) {
            throw InvalidTranslation::because('invalidSource', [$field]);
        }

        return $value;
    }
}
