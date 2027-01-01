<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Entities\Translation;

interface BatchTranslationRepositoryInterface extends ConnectionAwareTranslationRepositoryInterface
{
    /**
     * Write a chunk for one source model and locale inside the service transaction.
     * A missing guard means upsert. A null guard means create only.
     * Keys are canonical source IDs and field names.
     *
     * @param non-empty-list<Translation>                  $translations
     * @param array<array-key, array<string, string|null>> $expectedVersions
     *
     * @return array<array-key, array<string, Translation>>
     */
    public function writeBatch(array $translations, array $expectedVersions): array;
}
