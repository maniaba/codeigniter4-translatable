<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

interface SourceHashUpgradeRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Read the stored fields of these source IDs in every locale.
     *
     * @param list<string> $entityIds
     * @param list<string> $fields
     *
     * @return list<Translation>
     */
    public function fetchAllLocales(string $dbConnection, string $entityType, array $entityIds, array $fields, PrimaryKeyTypeEnum $primaryKeyType): array;

    /**
     * Replace the source hash of each stored row whose version is unchanged. The version and value stay as they are.
     *
     * @param list<array{translation: Translation, sourceHash: string}> $replacements
     *
     * @return int The number of replaced rows.
     */
    public function replaceSourceHashes(array $replacements): int;
}
