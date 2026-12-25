<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

interface TranslationRepositoryInterface
{
    /**
     * @param list<string> $entityIds
     * @param list<string> $fields
     *
     * @return list<Translation>
     */
    public function fetchBatch(string $dbConnection, string $entityType, array $entityIds, string $locale, array $fields, PrimaryKeyTypeEnum $primaryKeyType = PrimaryKeyTypeEnum::Integer): array;

    public function find(EntityReference $reference, string $locale, string $field): ?Translation;

    /**
     * @return list<Translation>
     */
    public function listTranslations(EntityReference $reference, ?string $locale = null): array;

    /**
     * Atomically persist fields for one source identity across one or more locales.
     *
     * @param list<Translation> $translations
     *
     * @return list<Translation>
     */
    public function upsertMany(array $translations): array;

    /**
     * Deleting a specific field requires a locale.
     */
    public function delete(EntityReference $reference, ?string $locale = null, ?string $field = null): int;
}
