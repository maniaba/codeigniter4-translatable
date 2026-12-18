<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Repositories;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\RawSql;
use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\EntityDefinition;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Models\TranslationModel;

final class TranslationRepository implements TranslationRepositoryInterface
{
    private ?TranslationModel $model = null;

    public function __construct(private readonly Translatable $config)
    {
    }

    public function fetchBatch(string $dbConnection, string $entityType, array $entityIds, string $locale, array $fields): array
    {
        if ($entityIds === [] || $fields === []) {
            return [];
        }

        return $this->read($this->builder()
            ->where(['db_connection' => $dbConnection, 'entity_type' => $entityType, 'locale' => $locale])
            ->whereIn('entity_id', $entityIds)
            ->whereIn('field_name', $fields));
    }

    public function find(EntityReference $reference, string $locale, string $field): ?Translation
    {
        return $this->read($this->forReference($reference)
            ->where(['locale' => $locale, 'field_name' => $field])->limit(1))[0] ?? null;
    }

    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        $builder = $this->forReference($reference);
        if ($locale !== null) {
            $builder->where('locale', $locale);
        }

        return $this->read($builder->orderBy('locale')->orderBy('field_name'));
    }

    public function upsertMany(array $translations): array
    {
        if ($translations === []) {
            return [];
        }

        $db        = $this->connection();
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

            $affected = $this->builder()->updateFields(['translated_value', 'source_locale', 'source_hash', 'updated_at'])
                ->upsertBatch(array_values($sorted));
            if ($affected === false || ! $db->transStatus()) {
                throw StorageFailure::because('storageFailure');
            }

            $saved = $this->read($this->forReference($reference)
                ->whereIn('locale', array_unique(array_column($rows, 'locale')))
                ->whereIn('field_name', array_unique(array_column($rows, 'field_name'))));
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
        } catch (DatabaseException $e) {
            throw StorageFailure::because('storageFailure', previous: $e);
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
        return $this->connection() === $db;
    }

    /**
     * @internal The service checks that the source and storage share this connection.
     */
    public function matchingTranslation(EntityDefinition $source, string $locale, string $field, string $value, ?string $likeSide): RawSql
    {
        $db         = $this->connection();
        $outerTable = $db->protectIdentifiers($source->table, true, false);
        $outerId    = $db->escapeIdentifier($outerTable) . '.' . $db->escapeIdentifier($source->primaryKey);
        $alias      = strcasecmp($outerTable, 'translation_match') === 0 ? 'translation_match_row' : 'translation_match';
        $innerId    = $db->escapeIdentifier($alias) . '.' . $db->escapeIdentifier('entity_id');

        // Use the same character comparison as the stored identifier. The length check
        // keeps padding in a textual primary key from matching a different identity.
        $sourceId = "CAST({$outerId} AS CHAR CHARACTER SET utf8mb4)";
        $aliases  = $db->aliasedTables;

        try {
            $subquery = $this->translationModel()->builder($this->config->table . ' ' . $alias)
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

        $builder = $this->forReference($reference);
        if ($locale !== null) {
            $builder->where('locale', $locale);
        }
        if ($field !== null) {
            $builder->where('field_name', $field);
        }

        try {
            if (! $builder->delete()) {
                throw StorageFailure::because('storageFailure');
            }

            return $this->connection()->affectedRows();
        } catch (DatabaseException $e) {
            throw StorageFailure::because('storageFailure', previous: $e);
        }
    }

    /**
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder
     *
     * @return list<Translation>
     */
    private function read(BaseBuilder $builder): array
    {
        try {
            $result = $builder->get();
            if ($result === false) {
                throw StorageFailure::because('storageFailure');
            }

            return $result->getResult(Translation::class);
        } catch (DatabaseException $e) {
            throw StorageFailure::because('storageFailure', previous: $e);
        }
    }

    /**
     * @return BaseBuilder<BaseConnection<mixed, mixed>>
     */
    private function forReference(EntityReference $reference): BaseBuilder
    {
        return $this->builder()->where([
            'db_connection' => $reference->dbConnection,
            'entity_type'   => $reference->entityType,
            'entity_id'     => $reference->entityId,
        ]);
    }

    /**
     * @return BaseBuilder<BaseConnection<mixed, mixed>>
     */
    private function builder(): BaseBuilder
    {
        return $this->connection()->table($this->config->table);
    }

    /**
     * @return BaseConnection<mixed, mixed>
     */
    private function connection(): BaseConnection
    {
        $db = $this->translationModel()->db;

        if ($db->DBDriver !== 'MySQLi') {
            throw StorageFailure::because('storageDriver');
        }

        return $db;
    }

    private function translationModel(): TranslationModel
    {
        return $this->model ??= new TranslationModel($this->config);
    }
}
