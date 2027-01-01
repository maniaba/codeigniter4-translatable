<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Definition\EntityReference;

interface BatchTranslationDeletionRepositoryInterface extends ConnectionAwareTranslationRepositoryInterface
{
    /**
     * Delete exact fields for one source model and locale inside the service transaction.
     * Keys are canonical source IDs. A guarded field is deleted only at its expected version.
     * A missing or changed guarded row raises BatchTranslationFailed with TranslationVersionConflict.
     *
     * @param non-empty-array<array-key, EntityReference> $references
     * @param array<array-key, non-empty-list<string>>    $fieldsById
     * @param array<array-key, array<string, string>>     $expectedVersions
     *
     * @return array<array-key, list<string>> Deleted fields by ID. Unguarded fields without a stored row are omitted.
     */
    public function deleteBatch(array $references, string $locale, array $fieldsById, array $expectedVersions): array;
}
