<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Query;
use CodeIgniter\Database\RawSql;
use CodeIgniter\I18n\Time;
use Error;
use InvalidArgumentException;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityDefinition;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Models\TranslationModel;

final readonly class TranslationRepository implements TranslationRepositoryInterface
{
    public function __construct(private TranslationModel $model)
    {
    }

    public function fetchBatch(string $dbConnection, string $entityType, array $entityIds, string $locale, array $fields): array
    {
        if ($entityIds === [] || $fields === []) {
            return [];
        }

        $previousQuery = $this->model->db->getLastQuery();

        try {
            return $this->model->where(['db_connection' => $dbConnection, 'entity_type' => $entityType, 'locale' => $locale])
                ->whereIn('entity_id', $entityIds)
                ->whereIn('field_name', $fields)
                ->findAll();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        }
    }

    public function find(EntityReference $reference, string $locale, string $field): ?Translation
    {
        $previousQuery = $this->model->db->getLastQuery();

        try {
            return $this->model->whereEntityReference($reference)
                ->where(['locale' => $locale, 'field_name' => $field])
                ->first();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        }
    }

    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        $previousQuery = $this->model->db->getLastQuery();

        try {
            $model = $this->model->whereEntityReference($reference);
            if ($locale !== null) {
                $model->where('locale', $locale);
            }

            return $model->orderBy('locale')->orderBy('field_name')->findAll();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        }
    }

    public function upsertMany(array $translations): array
    {
        if ($translations === []) {
            return [];
        }

        $db        = $this->model->db;
        $owner     = $db->transDepth === 0;
        $first     = $translations[0];
        $reference = new EntityReference($first->db_connection, $first->entity_type, $first->entity_id);
        $now       = Time::now('UTC')->format('Y-m-d H:i:s.u');
        $rows      = [];

        foreach ($translations as $translation) {
            $key        = $translation->locale . ':' . $translation->field_name;
            $rows[$key] = $translation->toRawArray() + ['created_at' => $now, 'updated_at' => $now];
        }

        // Acquire duplicate-key locks consistently when two editors submit overlapping translations.
        $sorted = $rows;
        ksort($sorted, SORT_STRING);

        $previousQuery = $db->getLastQuery();

        try {
            if (! $db->transStatus() || ($owner && ! $db->transBegin())) {
                throw StorageFailure::because('storageFailure');
            }

            $builder  = $this->model->builder();
            $affected = $builder->onConstraint(['db_connection', 'entity_type', 'entity_id', 'locale', 'field_name'])
                ->updateFields(['translated_value', 'source_locale', 'source_hash', 'updated_at'])
                ->upsertBatch(array_values($sorted));
            if ($affected === false || ! $db->transStatus()) {
                $builder->resetQuery();

                throw StorageFailure::because('storageFailure');
            }

            $previousQuery = $db->getLastQuery();

            /** @var list<Translation> $saved */
            $saved = $this->model->whereEntityReference($reference)
                ->whereIn('locale', array_unique(array_column($rows, 'locale')))
                ->whereIn('field_name', array_unique(array_column($rows, 'field_name')))
                ->findAll();
            $byKey = [];

            foreach ($saved as $translation) {
                $key = $translation->locale . ':' . $translation->field_name;
                if (isset($rows[$key])) {
                    $byKey[$key] = $translation;
                }
            }

            if (count($byKey) !== count($rows) || ($owner && ! $db->transCommit())) {
                throw StorageFailure::because('storageFailure');
            }

            return array_values(array_replace($rows, $byKey));
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        } finally {
            if ($owner && $db->transDepth > 0) {
                $db->transRollback();
            }

            if ($owner && ! $db->transStatus()) {
                $db->resetTransStatus();
            }
        }
    }

    /**
     * @internal
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    public function usesConnection(BaseConnection $db): bool
    {
        return $this->model->db === $db;
    }

    /**
     * @internal Compile the predicate for execution on the source connection.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    public function matchingTranslation(BaseConnection $db, EntityDefinition $source, string $locale, string $field, string $value, ?string $likeSide): RawSql
    {
        if (! $this->usesConnection($db)) {
            throw InvalidTranslation::because('translationFilterConnection');
        }
        $outerTable = $db->protectIdentifiers($source->table, true, false);
        $outerId    = $db->escapeIdentifier($outerTable) . '.' . $db->escapeIdentifier($source->primaryKey);
        $alias      = strcasecmp($outerTable, 'translation_match') === 0 ? 'translation_match_row' : 'translation_match';
        $innerId    = $db->escapeIdentifier($alias) . '.' . $db->escapeIdentifier('entity_id');

        // The storage key is text. Match its exact spelling without implicit numeric coercion or space padding.
        $driver  = $db->getPlatform();
        $idMatch = match ($driver) {
            'MySQLi'  => "{$innerId} = CAST({$outerId} AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_bin",
            'SQLite3' => "{$innerId} = CAST({$outerId} AS TEXT) COLLATE BINARY",
            'Postgre' => "{$innerId} = CAST({$outerId} AS TEXT) COLLATE \"C\"",
            'SQLSRV'  => "CAST(CAST({$innerId} AS NVARCHAR(MAX)) AS VARBINARY(MAX)) = CAST(CAST({$outerId} AS NVARCHAR(MAX)) AS VARBINARY(MAX))",
            'OCI8'    => "UTL_RAW.CAST_TO_RAW({$innerId}) = UTL_RAW.CAST_TO_RAW(CAST({$outerId} AS VARCHAR2(512)))",
            default   => throw InvalidTranslation::because('translationFilterDriver', [$driver]),
        };
        $aliases = $db->aliasedTables;

        try {
            $subquery = $this->model->builder($this->model->getTableName() . ' ' . $alias)
                ->select('1', false)
                ->where([
                    'db_connection' => $source->connection,
                    'entity_type'   => $source->key,
                    'locale'        => $locale,
                    'field_name'    => $field,
                ], null, true)
                ->where(new RawSql($idMatch));

            if ($likeSide === null) {
                $subquery->where('translated_value', $value, true);
            } else {
                // Builder adds the wildcards for the selected side and quotes the bind.
                $escape   = $db->likeEscapeChar;
                $literals = [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_'];
                if ($driver === 'SQLSRV') {
                    $literals['['] = $escape . '[';
                }

                $subquery->like('translated_value', strtr($value, $literals), $likeSide, true);
            }

            return new RawSql('EXISTS (' . $subquery->getCompiledSelect(false) . ')');
        } finally {
            $db->setAliasedTables($aliases);
        }
    }

    public function delete(EntityReference $reference, ?string $locale = null, ?string $field = null): int
    {
        if ($field !== null && $locale === null) {
            throw new InvalidArgumentException(lang('Translatable.invalidLocale', ['']));
        }

        try {
            $model = $this->model->whereEntityReference($reference);
            if ($locale !== null) {
                $model->where('locale', $locale);
            }
            if ($field !== null) {
                $model->where('field_name', $field);
            }

            if (! $model->delete()) {
                throw StorageFailure::because('storageFailure');
            }

            return $model->affectedRows();
        } catch (DatabaseException $e) {
            $this->model->builder()->resetQuery();

            throw StorageFailure::because('storageFailure', previous: $e);
        }
    }

    private function storageFailure(DatabaseException|Error $e, ?Query $previousQuery): StorageFailure
    {
        $db = $this->model->db;
        $this->model->builder()->resetQuery();

        // CI4 model reads can raise an Error when a database query returns false.
        if ($e instanceof Error && ($db->resultID !== false || $db->getLastQuery() === $previousQuery)) {
            throw $e;
        }

        return StorageFailure::because('storageFailure', previous: $e);
    }
}
