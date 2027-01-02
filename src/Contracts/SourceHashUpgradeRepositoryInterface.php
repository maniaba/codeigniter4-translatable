<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

interface SourceHashUpgradeRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Read upgrade metadata for the requested fields in every locale. Each row supplies
     * its id, typed source ID, field_name, source_hash and version. Translation text is optional.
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
