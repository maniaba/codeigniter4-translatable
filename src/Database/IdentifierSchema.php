<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Enums\FilterDriverEnum;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/**
 * @internal Read database metadata only from the development command.
 */
final readonly class IdentifierSchema
{
    private FilterDriverEnum $driver;

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    public function __construct(private BaseConnection $db)
    {
        $platform     = $db->getPlatform();
        $this->driver = FilterDriverEnum::tryFrom($platform)
            ?? throw InvalidTranslation::because('translationFilterDriver', [$platform]);
    }

    public function check(TranslationFilterSource $source, string $storage): void
    {
        $idColumn  = $source->primaryKeyType->column();
        $sourceId  = $this->column($source->table, $source->primaryKey);
        $storedId  = $this->column($storage, $idColumn);
        $otherName = ($source->primaryKeyType === PrimaryKeyTypeEnum::Integer ? PrimaryKeyTypeEnum::String : PrimaryKeyTypeEnum::Integer)->column();
        $otherId   = $this->column($storage, $otherName);

        if ($storedId['nullable'] !== 'YES' || $otherId['nullable'] !== 'YES') {
            throw InvalidDefinition::because('idSchemaColumn', [$storage, $idColumn . ' / ' . $otherName, $this->driver->value, 'nullable ID columns', 'a required ID column']);
        }

        if ($source->primaryKeyType === PrimaryKeyTypeEnum::Integer) {
            $this->checkInteger($source, $storage, $sourceId, $storedId);
        } else {
            $this->checkString($source, $storage, $sourceId, $storedId);
        }

        $required = ['db_connection', 'entity_type', $idColumn, 'locale', 'field_name'];

        foreach ($this->db->getIndexData($storage) as $index) {
            $fields = array_map(static fn (string $field): string => strtolower(trim($field, ' "[]`')), $index->fields);
            if (array_diff($required, array_slice($fields, 0, count($required))) === []) {
                return;
            }
        }

        throw InvalidDefinition::because('idSchemaIndex', [$storage, $idColumn]);
    }

    /**
     * @param array{type: string, collation: string, nullable: string} $sourceId
     * @param array{type: string, collation: string, nullable: string} $storedId
     */
    private function checkInteger(TranslationFilterSource $source, string $storage, array $sourceId, array $storedId): void
    {
        [$sourcePattern, $storageType] = match ($this->driver) {
            FilterDriverEnum::MySQLi  => ['\A(?:tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?(?: unsigned)?\z', 'decimal(20,0)'],
            FilterDriverEnum::SQLite3 => ['\Ainteger\z', 'integer'],
            FilterDriverEnum::Postgre => ['\A(?:smallint|integer|bigint)\z', 'bigint'],
            FilterDriverEnum::SQLSRV  => ['\A(?:tinyint|smallint|int|bigint)\z', 'bigint'],
            FilterDriverEnum::OCI8    => ['\Anumber\((?:[1-9]|1[0-9]|20),0\)\z', 'number(20,0)'],
        };

        if (preg_match('/' . $sourcePattern . '/', $sourceId['type']) !== 1) {
            $this->incompatible($source->table, $source->primaryKey, 'an integer primary key', $sourceId);
        }
        if ($storedId['type'] !== $storageType) {
            $this->incompatible($storage, PrimaryKeyTypeEnum::Integer->column(), $storageType, $storedId);
        }
    }

    /**
     * @param array{type: string, collation: string, nullable: string} $sourceId
     * @param array{type: string, collation: string, nullable: string} $storedId
     */
    private function checkString(TranslationFilterSource $source, string $storage, array $sourceId, array $storedId): void
    {
        [$type, $collation] = match ($this->driver) {
            FilterDriverEnum::MySQLi  => ['varchar', 'utf8mb4_0900_bin'],
            FilterDriverEnum::SQLite3 => ['text', 'binary'],
            FilterDriverEnum::Postgre => ['text|character varying', 'c'],
            FilterDriverEnum::SQLSRV  => ['nvarchar', 'latin1_general_100_bin2'],
            FilterDriverEnum::OCI8    => ['varchar2', 'binary'],
        };
        $expected = str_replace('|', ' or ', $type) . ' / ' . $collation;

        foreach ([[$source->table, $source->primaryKey, $sourceId], [$storage, PrimaryKeyTypeEnum::String->column(), $storedId]] as [$table, $name, $column]) {
            if (! in_array($column['type'], explode('|', $type), true) || $column['collation'] !== $collation) {
                $this->incompatible($table, $name, $expected, $column);
            }
        }

        if ($this->driver === FilterDriverEnum::SQLSRV) {
            // SQL Server pads strings in comparisons even under a BIN2 collation.
            $this->checkSqlServerPadding($source->table, $source->primaryKey);
        }
    }

    /**
     * @param array{type: string, collation: string, nullable: string} $column
     */
    private function incompatible(string $table, string $name, string $expected, array $column): never
    {
        throw InvalidDefinition::because('idSchemaColumn', [
            $table, $name, $this->driver->value, $expected, trim($column['type'] . ' ' . $column['collation']),
        ]);
    }

    /**
     * @return array{type: string, collation: string, nullable: string}
     */
    private function column(string $table, string $name): array
    {
        $physical = $this->db->prefixTable($table);
        $driver   = $this->driver;
        $sql      = match ($driver) {
            FilterDriverEnum::MySQLi => 'SELECT column_type AS id_type, collation_name AS id_collation, is_nullable AS id_nullable
                FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            FilterDriverEnum::SQLite3 => "SELECT pragma_table_info.type AS id_type, sqlite_master.sql AS definition, CASE WHEN \"notnull\" = 0 THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM pragma_table_info(?) CROSS JOIN sqlite_master WHERE sqlite_master.name = ? AND pragma_table_info.name = ?",
            FilterDriverEnum::Postgre => "SELECT t.typname AS id_type, CASE WHEN a.attcollation = 'pg_catalog.\"C\"'::regcollation THEN 'C' END AS id_collation,
                CASE WHEN a.attnotnull THEN 'NO' ELSE 'YES' END AS id_nullable
                FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid
                WHERE a.attrelid = to_regclass(quote_ident(?)) AND a.attname = ? AND NOT a.attisdropped",
            FilterDriverEnum::SQLSRV => "SELECT TYPE_NAME(c.system_type_id) AS id_type, c.collation_name AS id_collation,
                CASE WHEN c.is_nullable = 1 THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM sys.columns c WHERE c.object_id = OBJECT_ID(?, 'U') AND c.name = ?",
            FilterDriverEnum::OCI8 => "SELECT CASE WHEN data_type = 'NUMBER' THEN data_type || '(' || data_precision || ',' || data_scale || ')'
                ELSE data_type END AS id_type, collation AS id_collation, CASE WHEN nullable = 'Y' THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM all_tab_columns WHERE owner = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND table_name = ? AND column_name = ?",
        };
        $binds = $driver === FilterDriverEnum::SQLite3 ? [$physical, $physical, $name] : [$physical, $name];
        $query = $this->db->query($sql, $binds);
        $row   = $query !== false ? $query->getRowArray() : null;
        if ($row === null) {
            throw InvalidDefinition::because('idSchemaColumn', [$table, $name, $driver->value, 'an existing ID column', 'no column']);
        }

        $row       = array_change_key_case($row, CASE_LOWER);
        $type      = strtolower((string) $row['id_type']);
        $collation = strtolower((string) ($row['id_collation'] ?? ''));
        if ($driver === FilterDriverEnum::SQLite3) {
            // CI4's SQLite getFieldData() uses PRAGMA table_info, which omits column collation.
            // Read the column's COLLATE clause from sqlite_master.sql. Indexes use getIndexData().
            $namePattern = preg_quote($name, '/');
            preg_match('/(?:\(|,)\s*["`\[]?' . $namePattern . '["`\]]?\s+([^,)]*)/i', (string) $row['definition'], $definition);
            $collation = preg_match('/\bCOLLATE\s+["`\[]?(\w+)/i', $definition[1] ?? '', $match) === 1 ? strtolower($match[1]) : 'binary';
        }
        if ($driver === FilterDriverEnum::Postgre) {
            $type = strtr($type, ['int2' => 'smallint', 'int4' => 'integer', 'int8' => 'bigint', 'varchar' => 'character varying']);
        }
        if ($driver === FilterDriverEnum::MySQLi && str_starts_with($type, 'varchar(')) {
            $type = 'varchar';
        }
        if ($driver === FilterDriverEnum::OCI8 && $collation === 'using_nls_comp') {
            $settings = $this->db->query("SELECT parameter FROM nls_session_parameters
                WHERE parameter IN ('NLS_COMP', 'NLS_SORT') AND value = 'BINARY'");
            $collation = $settings !== false && count($settings->getResultArray()) === 2 ? 'binary' : $collation;
        }

        return ['type' => $type, 'collation' => $collation, 'nullable' => (string) $row['id_nullable']];
    }

    private function checkSqlServerPadding(string $table, string $name): void
    {
        $checks = $this->db->query("SELECT definition FROM sys.check_constraints
            WHERE parent_object_id = OBJECT_ID(?, 'U') AND is_disabled = 0 AND is_not_trusted = 0", [$this->db->prefixTable($table)]);
        $nameKey  = strtolower($name);
        $expected = 'datalength' . $nameKey . '=datalengthrtrim' . $nameKey;

        foreach ($checks !== false ? $checks->getResultArray() : [] as $check) {
            if (preg_replace('/[\s()\[\]"]/', '', strtolower((string) $check['definition'])) === $expected) {
                return;
            }
        }

        throw InvalidDefinition::because('idSchemaNoPadding', [$table, $name]);
    }
}
