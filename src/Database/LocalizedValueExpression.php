<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Enums\FilterDriverEnum;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Models\TranslationModel;

/**
 * @internal Build the displayed field value as one portable scalar expression.
 *
 * Each candidate locale is a separate scalar subquery on the full typed identity
 * key, so every lookup is a single-row unique index probe without ORDER BY or LIMIT.
 * Only the collation of the original and the v1 source fingerprint are dialect specific.
 */
final readonly class LocalizedValueExpression
{
    public function __construct(private TranslationModel $model)
    {
    }

    /**
     * @param non-empty-list<string> $locales Canonical requested locale followed by its ordered fallbacks.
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
        $db       = $source->database;
        $platform = $db->getPlatform();
        $driver   = FilterDriverEnum::tryFrom($platform)
            ?? throw InvalidTranslation::because('localizedValueDriver', [$platform, $stalePolicy->value]);
        if ($stalePolicy === StalePolicyEnum::Fallback && ! self::supportsFingerprint($db, $driver)) {
            throw InvalidTranslation::because('localizedValueDriver', [$platform, $stalePolicy->value]);
        }

        $table = $tableAlias ?? $db->protectIdentifiers($source->table, true, false);
        $outer = $db->escapeIdentifier($table) . '.';
        $value = $outer . $db->escapeIdentifier($field);
        if ($sourceLocale === $locales[0]) {
            return new RawSql($value);
        }

        $alias      = strcasecmp($table, 'localized_row') === 0 ? 'localized_translation' : 'localized_row';
        $primaryKey = $outer . $db->escapeIdentifier($source->primaryKey);
        $language   = $sourceLocaleField === null ? null : self::normalizedLocale($outer . $db->escapeIdentifier($sourceLocaleField), $driver);
        // A fixed source language is known in PHP, so its candidate is skipped without SQL.
        $candidates = $sourceLocale === null ? $locales : array_values(array_diff($locales, [$sourceLocale]));
        $original   = self::original($value, $driver);
        $lookups    = [];
        $aliases    = $db->aliasedTables;

        try {
            foreach ($candidates as $candidate) {
                $lookup = '(' . $this->lookup($source, $alias, $primaryKey, $field, $candidate, $value, $sourceLocale, $language, $stalePolicy, $driver) . ')';
                // A per-row source language skips the candidate in that language, as the dataset does.
                // The outer CASE already returns the original for a row in the requested locale.
                $lookups[] = $language === null || $candidate === $locales[0]
                    ? $lookup
                    : 'CASE WHEN ' . $language . ' = ' . $db->escape(strtolower($candidate)) . ' THEN NULL ELSE ' . $lookup . ' END';
            }
        } finally {
            $db->setAliasedTables($aliases);
        }

        $resolved = $lookups === [] ? $original : 'COALESCE(' . implode(', ', [...$lookups, $original]) . ')';
        if ($language === null) {
            return new RawSql($resolved);
        }

        return new RawSql('CASE WHEN ' . $language . ' = ' . $db->escape(strtolower($locales[0])) . " THEN {$original} ELSE {$resolved} END");
    }

    /**
     * Select one stored translation by the complete identity key. Indexed columns stay bare.
     */
    private function lookup(
        TranslationFilterSource $source,
        string $alias,
        string $primaryKey,
        string $field,
        string $locale,
        string $value,
        ?string $sourceLocale,
        ?string $language,
        StalePolicyEnum $stalePolicy,
        FilterDriverEnum $driver,
    ): string {
        $db     = $source->database;
        $column = static fn (string $name): string => $db->escapeIdentifier($alias) . '.' . $db->escapeIdentifier($name);
        $query  = $this->model->builder($this->model->getTableName() . ' ' . $alias)
            ->select('translated_value')
            ->where([
                'db_connection' => $source->dbConnection,
                'entity_type'   => $source->entityType,
                'locale'        => $locale,
                'field_name'    => $field,
            ], null, true)
            ->where(new RawSql($column($source->primaryKeyType->column()) . " = {$primaryKey}"));

        if ($stalePolicy === StalePolicyEnum::Fallback) {
            if ($sourceLocale !== null) {
                $storedLocale = $db->escape($sourceLocale);
            } else {
                // The stored canonical locale supplies the exact casing hashed by sourceHash().
                $storedLocale = $column('source_locale');
                $query->where(new RawSql("LOWER({$storedLocale}) = {$language}"));
            }
            $query->where(new RawSql($column('source_hash') . ' = ' . self::fingerprint($storedLocale, $value, $driver)));
        }

        return $query->getCompiledSelect(false);
    }

    /**
     * MySQL 8.0.17+ supplies JSON_QUOTE and SHA2; MariaDB escapes JSON differently.
     * PostgreSQL 11+ supplies sha256(). SQL Server 2019+ supplies UTF-8 collations for hashing.
     * SQLite has no built-in SHA-256, and Oracle needs its own tested JSON escaping.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    private static function supportsFingerprint(BaseConnection $db, FilterDriverEnum $driver): bool
    {
        $version = $db->getVersion();

        return match ($driver) {
            FilterDriverEnum::MySQLi                          => ! str_contains(strtolower($version), 'mariadb') && version_compare(explode('-', $version)[0], '8.0.17', '>='),
            FilterDriverEnum::Postgre                         => version_compare($version, '11', '>='),
            FilterDriverEnum::SQLSRV                          => version_compare($version, '15', '>='),
            FilterDriverEnum::SQLite3, FilterDriverEnum::OCI8 => false,
        };
    }

    /**
     * Make the original combinable with the stored translation text.
     */
    private static function original(string $value, FilterDriverEnum $driver): string
    {
        return match ($driver) {
            FilterDriverEnum::MySQLi                          => "CONVERT({$value} USING utf8mb4) COLLATE " . BaseMigration::MYSQL_TEXT_COLLATION,
            FilterDriverEnum::Postgre                         => "{$value} COLLATE \"default\"",
            FilterDriverEnum::SQLSRV                          => "{$value} COLLATE DATABASE_DEFAULT",
            FilterDriverEnum::SQLite3, FilterDriverEnum::OCI8 => $value,
        };
    }

    /**
     * Normalize a per-row source language column. The function applies to the source row value only.
     */
    private static function normalizedLocale(string $column, FilterDriverEnum $driver): string
    {
        return match ($driver) {
            FilterDriverEnum::MySQLi                          => "LOWER(REPLACE(CONVERT({$column} USING ascii), '_', '-'))",
            FilterDriverEnum::Postgre                         => "LOWER(REPLACE({$column}, '_', '-')) COLLATE \"C\"",
            FilterDriverEnum::SQLSRV                          => "LOWER(REPLACE({$column}, '_', '-')) COLLATE DATABASE_DEFAULT",
            FilterDriverEnum::SQLite3, FilterDriverEnum::OCI8 => "LOWER(REPLACE({$column}, '_', '-'))",
        };
    }

    /**
     * Reproduce TranslationService::sourceHash() for the current original.
     * PHP JSON_UNESCAPED_UNICODE still escapes U+2028 and U+2029, while the database JSON quoting does not.
     */
    private static function fingerprint(string $locale, string $value, FilterDriverEnum $driver): string
    {
        return match ($driver) {
            FilterDriverEnum::MySQLi                          => self::mysqlFingerprint($locale, $value),
            FilterDriverEnum::Postgre                         => self::postgreFingerprint($locale, $value),
            FilterDriverEnum::SQLSRV                          => self::sqlServerFingerprint($locale, $value),
            FilterDriverEnum::SQLite3, FilterDriverEnum::OCI8 => throw InvalidTranslation::because('localizedValueDriver', [$driver->value, StalePolicyEnum::Fallback->value]),
        };
    }

    /**
     * Hex literals avoid SQL backslash handling and leave literal six-character \u2028 sequences unchanged.
     */
    private static function mysqlFingerprint(string $locale, string $value): string
    {
        $json = "CAST(JSON_QUOTE(CONVERT({$value} USING utf8mb4)) AS BINARY)";
        $json = "REPLACE(REPLACE({$json}, 0xE280A8, 0x5C7532303238), 0xE280A9, 0x5C7532303239)";

        return "SHA2(CONCAT('[\"v1\",\"', CAST({$locale} AS BINARY), '\",', COALESCE({$json}, 'null'), ']'), 256)";
    }

    private static function postgreFingerprint(string $locale, string $value): string
    {
        $json = "TO_JSON(CAST({$value} AS TEXT))::TEXT";
        $json = "REPLACE(REPLACE({$json}, U&'\\2028', '\\u2028'), U&'\\2029', '\\u2029')";

        return "ENCODE(SHA256(CONVERT_TO('[\"v1\",\"' || {$locale} || '\",' || COALESCE({$json}, 'null') || ']', 'UTF8')), 'hex')";
    }

    /**
     * STRING_ESCAPE also escapes a solidus. Every escaped "\/" pair comes from a literal solidus.
     * A UTF-8 collation converts the JSON text to the bytes hashed by PHP.
     */
    private static function sqlServerFingerprint(string $locale, string $value): string
    {
        $json = "REPLACE(STRING_ESCAPE({$value}, 'json'), N'\\/', N'/')";
        $json = "REPLACE(REPLACE({$json}, NCHAR(8232), N'\\u2028'), NCHAR(8233), N'\\u2029')";
        $text = "N'[\"v1\",\"' + {$locale} + N'\",' + COALESCE(N'\"' + {$json} + N'\"', N'null') + N']'";

        return "LOWER(CONVERT(CHAR(64), HASHBYTES('SHA2_256', CAST(({$text}) COLLATE Latin1_General_100_BIN2_UTF8 AS VARCHAR(MAX))), 2))";
    }
}
