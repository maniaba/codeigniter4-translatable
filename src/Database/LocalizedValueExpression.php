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
 * Only the v2 source fingerprint and an optional conversion of the original are dialect specific.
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
        bool $convertOriginal = false,
    ): RawSql {
        $db       = $source->database;
        $platform = $db->getPlatform();
        $driver   = FilterDriverEnum::tryFrom($platform)
            ?? throw InvalidTranslation::because('localizedValueDriver', [$platform, $stalePolicy->value]);
        if ($stalePolicy === StalePolicyEnum::Fallback && ! self::supportsFingerprint($db, $driver)) {
            throw InvalidTranslation::because('localizedValueDriver', [$platform, $stalePolicy->value]);
        }

        $table    = $tableAlias ?? $db->protectIdentifiers($source->table, true, false);
        $outer    = $db->escapeIdentifier($table) . '.';
        $value    = $outer . $db->escapeIdentifier($field);
        $original = $convertOriginal ? self::converted($value, $driver) : $value;
        if ($sourceLocale === $locales[0]) {
            return new RawSql($original);
        }

        $alias      = strcasecmp($table, 'localized_row') === 0 ? 'localized_translation' : 'localized_row';
        $primaryKey = $outer . $db->escapeIdentifier($source->primaryKey);
        // A per-row source language column stores canonical tags, so it is compared without functions.
        $language = $sourceLocaleField === null ? null : $outer . $db->escapeIdentifier($sourceLocaleField);
        // A fixed source language is known in PHP, so its candidate is skipped without SQL.
        $candidates = $sourceLocale === null ? $locales : array_values(array_diff($locales, [$sourceLocale]));
        $lookups    = [];
        $aliases    = $db->aliasedTables;

        try {
            foreach ($candidates as $candidate) {
                $lookup = '(' . $this->lookup($source, $alias, $primaryKey, $field, $candidate, $value, $sourceLocale, $language, $stalePolicy, $driver) . ')';
                // A per-row source language skips the candidate in that language, as the dataset does.
                // The outer CASE already returns the original for a row in the requested locale.
                $lookups[] = $language === null || $candidate === $locales[0]
                    ? $lookup
                    : 'CASE WHEN ' . $language . ' = ' . $db->escape($candidate) . ' THEN NULL ELSE ' . $lookup . ' END';
            }
        } finally {
            $db->setAliasedTables($aliases);
        }

        $resolved = $lookups === [] ? $original : 'COALESCE(' . implode(', ', [...$lookups, $original]) . ')';
        if ($language === null) {
            return new RawSql($resolved);
        }

        return new RawSql('CASE WHEN ' . $language . ' = ' . $db->escape($locales[0]) . " THEN {$original} ELSE {$resolved} END");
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
            // The fingerprint covers the source language, so a translation of another original language never matches.
            $currentLocale = $language ?? $db->escape((string) $sourceLocale);
            $query->where(new RawSql($column('source_hash') . ' = ' . self::fingerprint($currentLocale, $value, $driver)));
        }

        return $query->getCompiledSelect(false);
    }

    /**
     * MySQL 8.0.17+ supplies SHA2. MariaDB is not verified. PostgreSQL 11+ supplies sha256().
     * SQL Server 2019+ supplies UTF-8 collations for hashing. SQLite has no built-in SHA-256, and Oracle is not verified.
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
     * Make an original with another character set or collation combinable with the stored translation text.
     */
    private static function converted(string $value, FilterDriverEnum $driver): string
    {
        return match ($driver) {
            FilterDriverEnum::MySQLi                          => "CONVERT({$value} USING utf8mb4) COLLATE " . BaseMigration::MYSQL_TEXT_COLLATION,
            FilterDriverEnum::Postgre                         => "{$value} COLLATE \"default\"",
            FilterDriverEnum::SQLSRV                          => "{$value} COLLATE DATABASE_DEFAULT",
            FilterDriverEnum::SQLite3, FilterDriverEnum::OCI8 => $value,
        };
    }

    /**
     * Reproduce TranslationService::sourceHash() for the current original: SHA-256 over
     * "v2", NUL, the canonical locale, NUL, then NUL for SQL NULL or 0x01 followed by the UTF-8 text.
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
     * Binary arguments make CONCAT return bytes. The conversion supplies UTF-8 bytes for any source character set.
     */
    private static function mysqlFingerprint(string $locale, string $value): string
    {
        $text = "IF({$value} IS NULL, 0x00, CONCAT(0x01, CAST(CONVERT({$value} USING utf8mb4) AS BINARY)))";

        return "SHA2(CONCAT(0x763200, CAST({$locale} AS BINARY), 0x00, {$text}), 256)";
    }

    private static function postgreFingerprint(string $locale, string $value): string
    {
        $text = "CASE WHEN {$value} IS NULL THEN DECODE('00', 'hex') ELSE DECODE('01', 'hex') || CONVERT_TO(CAST({$value} AS TEXT), 'UTF8') END";

        return "ENCODE(SHA256(DECODE('763200', 'hex') || CONVERT_TO(CAST({$locale} AS TEXT), 'UTF8') || DECODE('00', 'hex') || {$text}), 'hex')";
    }

    /**
     * A UTF-8 collation converts the Unicode text to the bytes hashed by PHP.
     */
    private static function sqlServerFingerprint(string $locale, string $value): string
    {
        $utf8 = static fn (string $text): string => "CAST(CAST(CAST({$text} AS NVARCHAR(MAX)) COLLATE Latin1_General_100_BIN2_UTF8 AS VARCHAR(MAX)) AS VARBINARY(MAX))";
        $text = "CASE WHEN {$value} IS NULL THEN 0x00 ELSE 0x01 + {$utf8($value)} END";

        return "LOWER(CONVERT(CHAR(64), HASHBYTES('SHA2_256', 0x763200 + {$utf8($locale)} + 0x00 + {$text}), 2))";
    }
}
