<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\EntityDefinition;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/**
 * @internal Read database metadata only from the development command.
 */
final readonly class IdentifierSchema
{
    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    public function __construct(private BaseConnection $db)
    {
    }

    public function check(EntityDefinition $source, string $storage): void
    {
        $driver    = $this->db->getPlatform();
        $idColumn  = EntityReference::idColumn($source->primaryKeyType);
        $sourceId  = $this->column($source->table, $source->primaryKey);
        $storedId  = $this->column($storage, $idColumn);
        $otherName = $idColumn === 'entity_id' ? 'entity_id_string' : 'entity_id';
        $otherId   = $this->column($storage, $otherName);

        if ($storedId['nullable'] !== 'YES' || $otherId['nullable'] !== 'YES') {
            throw InvalidDefinition::because('idSchemaColumn', [$storage, $idColumn . ' / ' . $otherName, $driver, 'nullable ID columns', 'a required ID column']);
        }

        if ($source->primaryKeyType === 'integer') {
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
    private function checkInteger(EntityDefinition $source, string $storage, array $sourceId, array $storedId): void
    {
        [$sourcePattern, $storageType] = match ($this->db->getPlatform()) {
            'MySQLi'  => ['\A(?:tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?(?: unsigned)?\z', 'decimal(20,0)'],
            'SQLite3' => ['\Ainteger\z', 'integer'],
            'Postgre' => ['\A(?:smallint|integer|bigint)\z', 'bigint'],
            'SQLSRV'  => ['\A(?:tinyint|smallint|int|bigint)\z', 'bigint'],
            'OCI8'    => ['\Anumber\((?:[1-9]|1[0-9]|20),0\)\z', 'number(20,0)'],
            default   => throw InvalidTranslation::because('translationFilterDriver', [$this->db->getPlatform()]),
        };

        if (preg_match('/' . $sourcePattern . '/', $sourceId['type']) !== 1) {
            $this->incompatible($source->table, $source->primaryKey, 'an integer primary key', $sourceId);
        }
        if ($storedId['type'] !== $storageType) {
            $this->incompatible($storage, 'entity_id', $storageType, $storedId);
        }
    }

    /**
     * @param array{type: string, collation: string, nullable: string} $sourceId
     * @param array{type: string, collation: string, nullable: string} $storedId
     */
    private function checkString(EntityDefinition $source, string $storage, array $sourceId, array $storedId): void
    {
        $driver             = $this->db->getPlatform();
        [$type, $collation] = match ($driver) {
            'MySQLi'  => ['varchar', 'utf8mb4_0900_bin'],
            'SQLite3' => ['text', 'binary'],
            'Postgre' => ['text|character varying', 'c'],
            'SQLSRV'  => ['nvarchar', 'latin1_general_100_bin2'],
            'OCI8'    => ['varchar2', 'binary'],
            default   => throw InvalidTranslation::because('translationFilterDriver', [$driver]),
        };
        $expected = str_replace('|', ' or ', $type) . ' / ' . $collation;

        foreach ([[$source->table, $source->primaryKey, $sourceId], [$storage, 'entity_id_string', $storedId]] as [$table, $name, $column]) {
            if (! in_array($column['type'], explode('|', $type), true) || $column['collation'] !== $collation) {
                $this->incompatible($table, $name, $expected, $column);
            }
        }

        if ($driver === 'SQLSRV') {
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
            $table, $name, $this->db->getPlatform(), $expected, trim($column['type'] . ' ' . $column['collation']),
        ]);
    }

    /**
     * @return array{type: string, collation: string, nullable: string}
     */
    private function column(string $table, string $name): array
    {
        $physical = $this->db->prefixTable($table);
        $driver   = $this->db->getPlatform();
        $sql      = match ($driver) {
            'MySQLi' => 'SELECT column_type AS id_type, collation_name AS id_collation, is_nullable AS id_nullable
                FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            'SQLite3' => "SELECT pragma_table_info.type AS id_type, sqlite_master.sql AS definition, CASE WHEN \"notnull\" = 0 THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM pragma_table_info(?) CROSS JOIN sqlite_master WHERE sqlite_master.name = ? AND pragma_table_info.name = ?",
            'Postgre' => "SELECT t.typname AS id_type, CASE WHEN a.attcollation = 'pg_catalog.\"C\"'::regcollation THEN 'C' END AS id_collation,
                CASE WHEN a.attnotnull THEN 'NO' ELSE 'YES' END AS id_nullable
                FROM pg_attribute a JOIN pg_type t ON t.oid = a.atttypid
                WHERE a.attrelid = to_regclass(quote_ident(?)) AND a.attname = ? AND NOT a.attisdropped",
            'SQLSRV' => "SELECT TYPE_NAME(c.system_type_id) AS id_type, c.collation_name AS id_collation,
                CASE WHEN c.is_nullable = 1 THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM sys.columns c WHERE c.object_id = OBJECT_ID(?, 'U') AND c.name = ?",
            'OCI8' => "SELECT CASE WHEN data_type = 'NUMBER' THEN data_type || '(' || data_precision || ',' || data_scale || ')'
                ELSE data_type END AS id_type, collation AS id_collation, CASE WHEN nullable = 'Y' THEN 'YES' ELSE 'NO' END AS id_nullable
                FROM all_tab_columns WHERE owner = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND table_name = ? AND column_name = ?",
            default => throw InvalidTranslation::because('translationFilterDriver', [$driver]),
        };
        $binds = $driver === 'SQLite3' ? [$physical, $physical, $name] : [$physical, $name];
        $query = $this->db->query($sql, $binds);
        $row   = $query !== false ? $query->getRowArray() : null;
        if ($row === null) {
            throw InvalidDefinition::because('idSchemaColumn', [$table, $name, $driver, 'an existing ID column', 'no column']);
        }

        $row       = array_change_key_case($row, CASE_LOWER);
        $type      = strtolower((string) $row['id_type']);
        $collation = strtolower((string) ($row['id_collation'] ?? ''));
        if ($driver === 'SQLite3') {
            $namePattern = preg_quote($name, '/');
            preg_match('/(?:\(|,)\s*["`\[]?' . $namePattern . '["`\]]?\s+([^,)]*)/i', (string) $row['definition'], $definition);
            $collation = preg_match('/\bCOLLATE\s+["`\[]?(\w+)/i', $definition[1] ?? '', $match) === 1 ? strtolower($match[1]) : 'binary';
        }
        if ($driver === 'Postgre') {
            $type = strtr($type, ['int2' => 'smallint', 'int4' => 'integer', 'int8' => 'bigint', 'varchar' => 'character varying']);
        }
        if ($driver === 'MySQLi' && str_starts_with($type, 'varchar(')) {
            $type = 'varchar';
        }
        if ($driver === 'OCI8' && $collation === 'using_nls_comp') {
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
