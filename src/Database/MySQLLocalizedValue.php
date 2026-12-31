<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\RawSql;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Models\TranslationModel;

/**
 * @internal MySQL supplies JSON_QUOTE and SHA2 for comparing the current source with a stored v1 fingerprint.
 */
final readonly class MySQLLocalizedValue
{
    public function __construct(private TranslationModel $model)
    {
    }

    /**
     * @param non-empty-list<string> $locales
     */
    public function expression(
        TranslationFilterSource $source,
        string $field,
        array $locales,
        ?string $sourceLocale,
        ?string $sourceLocaleField,
        StalePolicyEnum $stalePolicy,
        ?string $tableAlias,
    ): RawSql {
        $db      = $source->database;
        $version = $db->getPlatform() === 'MySQLi' ? $db->getVersion() : '';
        if (str_contains(strtolower($version), 'mariadb') || version_compare(explode('-', $version)[0], '8.0.17', '<')) {
            throw InvalidTranslation::because('localizedValueDriver');
        }

        $table = $tableAlias ?? $db->protectIdentifiers($source->table, true, false);
        $outer = $db->escapeIdentifier($table) . '.';
        $value = $outer . $db->escapeIdentifier($field);
        if ($sourceLocale === $locales[0]) {
            return new RawSql($value);
        }

        $alias      = strcasecmp($table, 'localized_row') === 0 ? 'localized_translation' : 'localized_row';
        $primaryKey = $outer . $db->escapeIdentifier($source->primaryKey);
        $id         = $alias . '.' . $source->primaryKeyType->column();
        $language   = $sourceLocaleField === null
            ? $db->escape(strtolower((string) $sourceLocale))
            : 'LOWER(REPLACE(CONVERT(' . $outer . $db->escapeIdentifier($sourceLocaleField) . " USING ascii), '_', '-'))";
        $target  = $db->escape(strtolower($locales[0]));
        $aliases = $db->aliasedTables;

        try {
            // A scalar subquery preserves source cardinality for counts, page boundaries and joins.
            $query = $this->model->builder($this->model->getTableName() . ' ' . $alias)
                ->select('translated_value')
                ->where([
                    'db_connection' => $source->dbConnection,
                    'entity_type'   => $source->entityType,
                    'field_name'    => $field,
                ], null, true)
                ->where(new RawSql("{$id} = {$primaryKey}"))
                ->whereIn('locale', $locales)
                ->where(new RawSql("LOWER({$alias}.locale) <> {$language}"));

            if ($stalePolicy === StalePolicyEnum::Fallback) {
                // A matching canonical stored locale supplies the exact casing used by sourceHash().
                $query->where(new RawSql("LOWER({$alias}.source_locale) = {$language}"))
                    ->where(new RawSql("{$alias}.source_hash = " . self::fingerprint($alias, $value)));
            }
            if (count($locales) > 1) {
                $order = implode(', ', $db->escape($locales));
                $query->orderBy("FIELD({$alias}.locale, {$order})", 'ASC', false);
            }

            $sql = $query->limit(1)->getCompiledSelect(false);

            // Source columns may have a different collation from the package's utf8mb4_unicode_ci text.
            $original = "CONVERT({$value} USING utf8mb4) COLLATE utf8mb4_unicode_ci";

            return new RawSql("IF({$language} = {$target}, {$original}, COALESCE(({$sql}), {$original}))");
        } finally {
            $db->setAliasedTables($aliases);
        }
    }

    private static function fingerprint(string $alias, string $value): string
    {
        // PHP JSON_UNESCAPED_UNICODE still escapes U+2028 and U+2029. Hex literals avoid
        // SQL backslash handling and leave literal six-character \u2028 sequences alone.
        $json = "CAST(JSON_QUOTE(CONVERT({$value} USING utf8mb4)) AS BINARY)";
        $json = "REPLACE(REPLACE({$json}, 0xE280A8, 0x5C7532303238), 0xE280A9, 0x5C7532303239)";

        return "SHA2(CONCAT('[\"v1\",\"', CAST({$alias}.source_locale AS BINARY), '\",', COALESCE({$json}, 'null'), ']'), 256)";
    }
}
