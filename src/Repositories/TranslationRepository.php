<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\RawSql;
use CodeIgniter\I18n\Time;
use CodeIgniter\Model;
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

        try {
            return $this->model->where(['db_connection' => $dbConnection, 'entity_type' => $entityType, 'locale' => $locale])
                ->whereIn('entity_id', $entityIds)
                ->whereIn('field_name', $fields)
                ->findAll();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e);
        }
    }

    public function find(EntityReference $reference, string $locale, string $field): ?Translation
    {
        try {
            return $this->model->where($this->referenceConditions($reference) + ['locale' => $locale, 'field_name' => $field])
                ->first();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e);
        }
    }

    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        $conditions = $this->referenceConditions($reference);
        if ($locale !== null) {
            $conditions['locale'] = $locale;
        }

        try {
            return $this->model->where($conditions)->orderBy('locale')->orderBy('field_name')->findAll();
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e);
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

            /** @var list<Translation> $saved */
            $saved = $this->model->where($this->referenceConditions($reference))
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
            throw $this->storageFailure($e);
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
        if ($db->getPlatform() !== 'MySQLi') {
            throw InvalidTranslation::because('translationFilterDriver');
        }

        $outerTable = $db->protectIdentifiers($source->table, true, false);
        $outerId    = $db->escapeIdentifier($outerTable) . '.' . $db->escapeIdentifier($source->primaryKey);
        $alias      = strcasecmp($outerTable, 'translation_match') === 0 ? 'translation_match_row' : 'translation_match';
        $innerId    = $db->escapeIdentifier($alias) . '.' . $db->escapeIdentifier('entity_id');

        // Use the same character comparison as the stored identifier. The length check
        // keeps padding in a textual primary key from matching a different identity.
        $sourceId = "CAST({$outerId} AS CHAR CHARACTER SET utf8mb4)";
        $aliases  = $db->aliasedTables;

        try {
            $subquery = $this->model->builder($this->model->getTableName() . ' AS ' . $alias)
                ->select('1', false)
                ->where([
                    'db_connection' => $source->connection,
                    'entity_type'   => $source->key,
                    'locale'        => $locale,
                    'field_name'    => $field,
                ], null, true)
                ->where(new RawSql("{$innerId} = {$sourceId} COLLATE utf8mb4_bin"))
                ->where(new RawSql("OCTET_LENGTH({$innerId}) = OCTET_LENGTH({$sourceId})"));

            if ($likeSide === null) {
                $subquery->where('translated_value', $value, true);
            } else {
                // Builder adds the wildcards for the selected side and quotes the bind.
                $escape = $db->likeEscapeChar;
                $match  = strtr($value, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);
                $subquery->like('translated_value', $match, $likeSide, true);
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

        $conditions = $this->referenceConditions($reference);
        if ($locale !== null) {
            $conditions['locale'] = $locale;
        }
        if ($field !== null) {
            $conditions['field_name'] = $field;
        }

        try {
            if (! $this->model->where($conditions)->delete()) {
                throw StorageFailure::because('storageFailure');
            }

            return $this->model->affectedRows();
        } catch (DatabaseException $e) {
            throw $this->storageFailure($e);
        }
    }

    /**
     * @return array{db_connection: string, entity_type: string, entity_id: string}
     */
    private function referenceConditions(EntityReference $reference): array
    {
        return [
            'db_connection' => $reference->dbConnection,
            'entity_type'   => $reference->entityType,
            'entity_id'     => $reference->entityId,
        ];
    }

    private function storageFailure(DatabaseException|Error $e): StorageFailure
    {
        // A thrown query can leave predicates on the model's shared Builder.
        $this->model->builder()->resetQuery();

        // When CI4 suppresses database exceptions, its model reads try to hydrate a false result.
        if ($e instanceof Error && (($e->getTrace()[0]['class'] ?? null) !== Model::class || ! in_array($e->getMessage(), [
            'Call to a member function getFirstRow() on false',
            'Call to a member function getResult() on false',
        ], true))) {
            throw $e;
        }

        return StorageFailure::because('storageFailure', previous: $e);
    }
}
