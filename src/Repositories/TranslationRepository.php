<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Repositories;

use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\Query;
use CodeIgniter\Database\RawSql;
use CodeIgniter\I18n\Time;
use Error;
use Maniaba\Translatable\Contracts\BatchTranslationDeletionRepositoryInterface;
use Maniaba\Translatable\Contracts\BatchTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\CommitAwareTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\GuardedTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\LocalizedValueRepositoryInterface;
use Maniaba\Translatable\Contracts\SourceHashUpgradeRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationFilterRepositoryInterface;
use Maniaba\Translatable\Contracts\ValueLimitedTranslationRepositoryInterface;
use Maniaba\Translatable\Database\IdentifierSchema;
use Maniaba\Translatable\Database\LocalizedValueExpression;
use Maniaba\Translatable\Database\TranslationSchema;
use Maniaba\Translatable\Database\TranslationTransaction;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Definition\TranslationFilterSource;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\FilterDriverEnum;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Enums\StalePolicyEnum;
use Maniaba\Translatable\Exceptions\BatchTranslationFailed;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Exceptions\TranslationVersionConflict;
use Maniaba\Translatable\Models\TranslationModel;
use Throwable;

final readonly class TranslationRepository implements BatchTranslationDeletionRepositoryInterface, BatchTranslationRepositoryInterface, CommitAwareTranslationRepositoryInterface, GuardedTranslationRepositoryInterface, LocalizedValueRepositoryInterface, SourceHashUpgradeRepositoryInterface, TranslationFilterRepositoryInterface, ValueLimitedTranslationRepositoryInterface
{
    /**
     * Bound OR predicates and IN lists in batch deletions. Oracle accepts at most 1000 IN values.
     */
    private const int DELETE_PAIRS_PER_STATEMENT = 200;

    private const array UPDATED_FIELDS = ['translated_value', 'source_locale', 'source_hash', 'version', 'updated_at'];

    /**
     * Every row of the table belongs to this repository's connection, so row identities share one scope.
     */
    private const string TABLE_SCOPE = 'table';

    /**
     * MySQL error for a missing table.
     */
    private const int MYSQL_NO_SUCH_TABLE = 1146;

    public function __construct(private TranslationModel $model)
    {
    }

    /**
     * The limit of the package column on this repository's own connection.
     */
    public function valueByteLimit(): ?int
    {
        return TranslationSchema::valueLimit($this->model->db->getPlatform());
    }

    public function fetchBatch(string $entityType, array $entityIds, string $locale, array $fields, PrimaryKeyTypeEnum $primaryKeyType): array
    {
        return $this->fetch($entityType, $entityIds, $locale, $fields, $primaryKeyType);
    }

    public function fetchAllLocales(string $entityType, array $entityIds, array $fields, PrimaryKeyTypeEnum $primaryKeyType): array
    {
        return $this->fetch($entityType, $entityIds, null, $fields, $primaryKeyType);
    }

    public function replaceSourceHashes(array $replacements): int
    {
        if ($replacements === []) {
            return 0;
        }

        $rows = [];

        foreach ($replacements as $replacement) {
            $translation = $replacement['translation'];
            $rows[]      = ['id' => $translation->id, 'version' => $translation->version, 'source_hash' => $replacement['sourceHash']];
        }
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $db            = $this->model->db;
        $builder       = $this->model->builder();
        $previousQuery = $db->getLastQuery();

        try {
            // The version guard skips a row that a write changed after it was read.
            $affected = TranslationTransaction::run(
                $db,
                static fn () => $builder->updateFields(['source_hash'])->updateBatch($rows, ['id', 'version']),
            );
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        } finally {
            $builder->resetQuery();
        }
        if ($affected === false) {
            throw $this->failure();
        }

        return $affected;
    }

    /**
     * @param list<string> $entityIds
     * @param list<string> $fields
     *
     * @return list<Translation>
     */
    private function fetch(string $entityType, array $entityIds, ?string $locale, array $fields, PrimaryKeyTypeEnum $primaryKeyType): array
    {
        if ($entityIds === [] || $fields === []) {
            return [];
        }

        $idColumn = $primaryKeyType->column();
        if ($primaryKeyType === PrimaryKeyTypeEnum::Integer) {
            $driver    = $this->model->db->getPlatform();
            $entityIds = array_map(static fn (string $id): RawSql => EntityReference::integerForQuery($id, $driver), $entityIds);
        }

        $previousQuery = $this->model->db->getLastQuery();

        try {
            $identity = ['entity_type' => $entityType];
            if ($locale !== null) {
                $identity['locale'] = $locale;
            } else {
                // The hash upgrade spans every locale and only needs metadata.
                $this->model->select(['id', $idColumn, 'field_name', 'source_hash', 'version']);
            }

            return $this->model->where($identity)
                ->whereIn($idColumn, $entityIds)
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
        $reference = $translations[0]->reference(self::TABLE_SCOPE);
        $idColumn  = $reference->primaryKeyType->column();
        $identity  = [$idColumn => $reference->idForQuery($db->getPlatform())] + ['entity_id' => null, 'entity_id_string' => null];
        $now       = Time::now()->format('Y-m-d H:i:s.u');
        $rows      = [];

        foreach ($translations as $translation) {
            if ((array) $translation->reference(self::TABLE_SCOPE) !== (array) $reference) {
                throw InvalidTranslation::because('mismatchedReference');
            }

            $key        = $translation->locale . ':' . $translation->field_name;
            $rows[$key] = $identity + $this->storageRow($translation, $now);
        }

        // Acquire duplicate-key locks consistently when two editors submit overlapping translations.
        $sorted = $rows;
        ksort($sorted, SORT_STRING);

        $previousQuery = $db->getLastQuery();

        try {
            return TranslationTransaction::run($db, function () use ($db, $idColumn, $sorted, $rows, $reference, &$previousQuery): array {
                $builder  = $this->model->builder();
                $affected = $builder->onConstraint(['entity_type', $idColumn, 'locale', 'field_name'])
                    ->updateFields(self::UPDATED_FIELDS)
                    ->upsertBatch(array_values($sorted));
                if ($affected === false || ! $db->transStatus()) {
                    $builder->resetQuery();

                    throw $this->failure();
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

                if (count($byKey) !== count($rows)) {
                    throw $this->failure();
                }

                return array_values(array_replace($rows, $byKey));
            });
        } catch (DatabaseException|Error $e) {
            throw $this->storageFailure($e, $previousQuery);
        }
    }

    public function writeBatch(array $translations, array $expectedVersions): array
    {
        $db       = $this->model->db;
        $platform = $db->getPlatform();
        if (FilterDriverEnum::tryFrom($platform) === null || $db->transDepth === 0) {
            throw InvalidTranslation::because('batchTranslationStorage');
        }

        $reference = $translations[0]->reference(self::TABLE_SCOPE);
        $idColumn  = $reference->primaryKeyType->column();
        $locale    = $translations[0]->locale;
        $now       = Time::now()->format('Y-m-d H:i:s.u');
        $versions  = [];
        $upserts   = [];
        $creates   = [];
        $missing   = [];
        $updates   = [];

        foreach ($translations as $translation) {
            $ref   = $translation->reference(self::TABLE_SCOPE);
            $id    = $ref->entityId;
            $field = $translation->field_name;
            if ($ref->entityType !== $reference->entityType || $ref->primaryKeyType !== $reference->primaryKeyType
                                                            || $translation->locale !== $locale || isset($versions[$id][$field])
            ) {
                throw InvalidTranslation::because('mismatchedReference');
            }

            $row                   = [$idColumn => $ref->idForQuery($platform)] + $this->storageRow($translation, $now);
            $versions[$id][$field] = $row['version'];
            $key                   = $id . "\0" . $field;
            if (! array_key_exists($field, $expectedVersions[$id] ?? [])) {
                $upserts[$key] = $row;
            } elseif ($expectedVersions[$id][$field] === null) {
                $creates[$key] = $row;
                $missing[$key] = [(string) $id, $field];
            } else {
                $row['next_version'] = $row['version'];
                $row['version']      = $expectedVersions[$id][$field];
                $updates[$key]       = $row;
            }
        }
        if ($updates !== [] && ! FilterDriverEnum::supportsVersionedBatchUpdate($platform)) {
            throw InvalidTranslation::because('batchVersionDriver', [$platform]);
        }

        if ($creates !== [] && ! FilterDriverEnum::supportsInsertIgnore($platform)) {
            $creates = array_diff_key($creates, $this->storedIdentities($missing, $reference, $locale));
        }

        // Acquire duplicate-key and row locks in one order when concurrent batches overlap.
        $ordered = static function (array $rows): array {
            ksort($rows, SORT_STRING);

            return array_values($rows);
        };
        $upserts = $ordered($upserts);
        $creates = $ordered($creates);
        $updates = $ordered($updates);

        $builder   = $this->model->builder();
        $identity  = ['entity_type', $idColumn, 'locale', 'field_name'];
        $newValues = ['translated_value', 'source_locale', 'source_hash', 'version' => 'next_version', 'updated_at'];

        try {
            if (($upserts !== [] && $builder->onConstraint($identity)->updateFields(self::UPDATED_FIELDS)->upsertBatch($upserts) === false)
                || ($creates !== [] && $builder->ignore()->insertBatch($creates) === false)
                || ($updates !== [] && $builder->updateFields($newValues)->updateBatch($updates, [...$identity, 'version']) === false)
                || ! $db->transStatus()
            ) {
                throw $this->failure();
            }
        } catch (DatabaseException $e) {
            throw $this->failure($e);
        } finally {
            $builder->resetQuery();
        }

        $saved = $this->fetchBatch(
            $reference->entityType,
            array_map(strval(...), array_keys($versions)),
            $locale,
            array_values(array_unique(array_column($translations, 'field_name'))),
            $reference->primaryKeyType,
        );
        $byId = [];

        foreach ($saved as $translation) {
            $byId[$translation->entity_id][$translation->field_name] = $translation;
        }

        // An ignored insertion or failed version predicate leaves a missing or different version.
        $result = [];

        foreach ($versions as $id => $fields) {
            foreach ($fields as $field => $version) {
                $stored = $byId[$id][$field] ?? null;
                if ($stored === null || $stored->version !== $version) {
                    $cause = array_key_exists($field, $expectedVersions[$id] ?? [])
                        ? TranslationVersionConflict::because('translationVersionConflict', [$field, $locale])
                        : StorageFailure::because('storageFailure');

                    throw BatchTranslationFailed::forRecord((string) $id, [$field], $cause);
                }

                $result[$id][$field] = $stored;
            }
        }

        return $result;
    }

    /**
     * Find the create-only identities that already exist when the driver has no duplicate-key no-op.
     * The lookup uses the typed identity index, and the later version check reports each one as a conflict.
     * A concurrent insert of the same identity after this read fails the batch with a storage error.
     *
     * @param array<string, array{string, string}> $identities Entity ID and field keyed by batch identity.
     *
     * @return array<string, true> The stored batch identities.
     */
    private function storedIdentities(array $identities, EntityReference $reference, string $locale): array
    {
        $stored = [];
        $rows   = $this->fetchBatch(
            $reference->entityType,
            array_values(array_unique(array_column($identities, 0))),
            $locale,
            array_values(array_unique(array_column($identities, 1))),
            $reference->primaryKeyType,
        );

        foreach ($rows as $translation) {
            $stored[$translation->entity_id . "\0" . $translation->field_name] = true;
        }

        return $stored;
    }

    public function insertIfMissing(Translation $translation): ?Translation
    {
        if (FilterDriverEnum::tryFrom($this->model->db->getPlatform()) === null) {
            throw InvalidTranslation::because('insertIfMissingDriver', [$this->model->db->getPlatform()]);
        }

        return $this->writeGuarded($translation, null);
    }

    public function updateIfVersion(Translation $translation, string $expectedVersion): Translation
    {
        return $this->writeGuarded($translation, $expectedVersion)
            ?? throw TranslationVersionConflict::because('translationVersionConflict', [$translation->field_name, $translation->locale]);
    }

    private function writeGuarded(Translation $translation, ?string $expectedVersion): ?Translation
    {
        $db        = $this->model->db;
        $reference = $translation->reference(self::TABLE_SCOPE);
        $idColumn  = $reference->primaryKeyType->column();
        $row       = [$idColumn => $reference->idForQuery($db->getPlatform())] + $this->storageRow($translation, Time::now()->format('Y-m-d H:i:s.u'));
        $builder   = $this->model->builder();

        try {
            $saved = TranslationTransaction::run($db, function () use ($db, $builder, $reference, $translation, $expectedVersion, $row): false|Translation {
                if ($expectedVersion === null && FilterDriverEnum::supportsInsertIgnore($db->getPlatform())) {
                    $success = $builder->ignore(true)->insert($row);
                } elseif ($expectedVersion === null) {
                    // Without a duplicate-key no-op, read the identity key first. A concurrent insert fails on the unique key.
                    if ($this->find($reference, $translation->locale, $translation->field_name) !== null) {
                        return false;
                    }
                    $success = $builder->insert($row);
                } else {
                    $this->model->whereEntityReference($reference)->where([
                        'locale'     => $translation->locale,
                        'field_name' => $translation->field_name,
                        'version'    => $expectedVersion,
                    ]);
                    $success = $builder->update(array_intersect_key($row, array_fill_keys(self::UPDATED_FIELDS, true)));
                }
                if ($success !== true || ! $db->transStatus()) {
                    throw $this->failure();
                }

                if ($db->affectedRows() === 0) {
                    return false;
                }

                $saved = $this->find($reference, $translation->locale, $translation->field_name);
                if ($saved === null || $saved->version !== $row['version']) {
                    throw $this->failure();
                }

                return $saved;
            });

            return $saved === false ? null : $saved;
        } catch (DatabaseException $e) {
            throw $this->failure($e);
        } finally {
            $builder->resetQuery();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function storageRow(Translation $translation, string $now): array
    {
        return [
            'version'    => bin2hex(random_bytes(16)),
            'created_at' => $now,
            'updated_at' => $now,
        ] + $translation->toRawArray();
    }

    /**
     * @param BaseConnection<mixed, mixed> $db
     */
    public function usesConnection(BaseConnection $db): bool
    {
        return $this->model->db === $db;
    }

    public function afterCommit(Closure $notify): void
    {
        if ($this->model->db->transDepth === 0) {
            $notify();
        }
    }

    public function checkIdSchema(TranslationFilterSource $source): void
    {
        if (! $this->usesConnection($source->database)) {
            throw InvalidTranslation::because('translationFilterConnection');
        }

        (new IdentifierSchema($this->model->db))->check($source, $this->model->getTableName());
    }

    public function localizedValue(
        TranslationFilterSource $source,
        string $field,
        array $locales,
        ?string $sourceLocale,
        ?string $sourceLocaleField,
        StalePolicyEnum $stalePolicy,
        ?string $tableAlias,
        bool $convertOriginal = false,
    ): RawSql {
        if (! $this->usesConnection($source->database)) {
            throw InvalidTranslation::because('translationFilterConnection');
        }

        return (new LocalizedValueExpression($this->model))->expression($source, $field, $locales, $sourceLocale, $sourceLocaleField, $stalePolicy, $tableAlias, $convertOriginal);
    }

    public function matchingTranslation(TranslationFilterSource $source, string $locale, string $field, ?string $value, ?string $likeSide, bool $negated = false): RawSql
    {
        $db = $source->database;
        if (! $this->usesConnection($db)) {
            throw InvalidTranslation::because('translationFilterConnection');
        }
        $outerTable = $db->protectIdentifiers($source->table, true, false);
        $outerId    = $db->escapeIdentifier($outerTable) . '.' . $db->escapeIdentifier($source->primaryKey);
        $alias      = strcasecmp($outerTable, 'translation_match') === 0 ? 'translation_match_row' : 'translation_match';
        $innerId    = $db->escapeIdentifier($alias) . '.' . $db->escapeIdentifier($source->primaryKeyType->column());
        $platform   = $db->getPlatform();
        $driver     = FilterDriverEnum::tryFrom($platform)
            ?? throw InvalidTranslation::because('translationFilterDriver', [$platform]);
        $aliases = $db->aliasedTables;

        try {
            $subquery = $this->model->builder($this->model->getTableName() . ' ' . $alias)
                ->select('1', false)
                ->where([
                    'entity_type' => $source->entityType,
                    'locale'      => $locale,
                    'field_name'  => $field,
                ], null, true)
                ->where(new RawSql("{$innerId} = {$outerId}"));

            if ($value !== null && $likeSide === null) {
                $subquery->where('translated_value', $value, true);
            } elseif ($value !== null) {
                // Builder adds the wildcards for the selected side and quotes the bind.
                $escape   = $db->likeEscapeChar;
                $literals = [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_'];
                if ($driver === FilterDriverEnum::SQLSRV) {
                    $literals['['] = $escape . '[';
                }

                $subquery->like('translated_value', strtr($value, $literals), $likeSide, true);
            }

            return new RawSql(($negated ? 'NOT EXISTS (' : 'EXISTS (') . $subquery->getCompiledSelect(false) . ')');
        } finally {
            $db->setAliasedTables($aliases);
        }
    }

    public function delete(EntityReference $reference, ?string $locale = null, ?string $field = null): int
    {
        if ($field !== null && $locale === null) {
            throw InvalidTranslation::because('deleteFieldRequiresLocale', [$field]);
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
                throw $this->failure();
            }

            return $model->affectedRows();
        } catch (DatabaseException $e) {
            $this->model->builder()->resetQuery();

            throw $this->failure($e);
        }
    }

    public function deleteBatch(array $references, string $locale, array $fieldsById, array $expectedVersions): array
    {
        $db = $this->model->db;
        if (FilterDriverEnum::tryFrom($db->getPlatform()) === null || $db->transDepth === 0) {
            throw InvalidTranslation::because('batchDeletionStorage');
        }

        $reference = reset($references);
        $fields    = array_values(array_unique(array_merge(...array_values($fieldsById))));
        $stored    = [];

        foreach ($this->fetchBatch($reference->entityType, array_map(strval(...), array_keys($references)), $locale, $fields, $reference->primaryKeyType) as $translation) {
            $stored[$translation->entity_id][$translation->field_name] = $translation;
        }

        // Each stored row is removed only at the version read here, so a concurrent edit is never lost.
        $pairs   = [];
        $deleted = [];

        foreach ($fieldsById as $id => $requested) {
            foreach ($requested as $field) {
                $row     = $stored[$id][$field] ?? null;
                $guarded = array_key_exists($field, $expectedVersions[$id] ?? []);
                if ($guarded && $row?->version !== $expectedVersions[$id][$field]) {
                    throw $this->deletionConflict((string) $id, $field, $locale);
                }
                if ($row !== null) {
                    $pairs[(string) $row->id] = [$row->version, (string) $id, $field, $guarded];
                    $deleted[$id][]           = $field;
                }
            }
        }
        if ($pairs === []) {
            return [];
        }

        ksort($pairs, SORT_NUMERIC);
        $claim   = bin2hex(random_bytes(16));
        $builder = $this->model->builder();

        try {
            // Claim the rows with a batch token first. The token identifies every row this batch removes,
            // and bounded statements keep each predicate small enough for SQLite's expression depth.
            $claimed = 0;

            foreach (array_chunk($pairs, self::DELETE_PAIRS_PER_STATEMENT, true) as $chunk) {
                $builder->set('version', $claim)->groupStart();

                foreach ($chunk as $id => [$version]) {
                    $builder->orGroupStart()->where(['id' => (string) $id, 'version' => $version])->groupEnd();
                }
                if (! $builder->groupEnd()->update() || ! $db->transStatus()) {
                    throw $this->failure();
                }
                $claimed += $db->affectedRows();
            }

            $ids = array_map(strval(...), array_keys($pairs));
            if ($claimed !== count($pairs)) {
                $this->throwUnclaimed($pairs, $this->claimedIds($ids, $claim), $locale);
            }

            $builder->where('version', $claim)->groupStart();

            foreach (array_chunk($ids, self::DELETE_PAIRS_PER_STATEMENT) as $chunk) {
                $builder->orWhereIn('id', $chunk);
            }
            if (! $builder->groupEnd()->delete() || ! $db->transStatus() || $db->affectedRows() !== count($pairs)) {
                throw $this->failure();
            }
        } catch (DatabaseException $e) {
            throw $this->failure($e);
        } finally {
            $builder->resetQuery();
        }

        return $deleted;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, true>
     */
    private function claimedIds(array $ids, string $claim): array
    {
        $claimed = [];

        foreach (array_chunk($ids, self::DELETE_PAIRS_PER_STATEMENT) as $chunk) {
            foreach ($this->model->builder()->select('id')->where('version', $claim)->whereIn('id', $chunk)->get()->getResultArray() as $row) {
                $claimed[(string) $row['id']] = true;
            }
        }

        return $claimed;
    }

    /**
     * A row changed or disappeared after the read. Name the first guarded field; an unguarded change needs a retry.
     *
     * @param array<string, array{string, string, string, bool}> $pairs
     * @param array<string, true>                                $claimed
     */
    private function throwUnclaimed(array $pairs, array $claimed, string $locale): never
    {
        foreach (array_diff_key($pairs, $claimed) as [, $id, $field, $guarded]) {
            if ($guarded) {
                throw $this->deletionConflict($id, $field, $locale);
            }
        }

        throw $this->failure();
    }

    private function deletionConflict(string $id, string $field, string $locale): BatchTranslationFailed
    {
        return BatchTranslationFailed::forRecord($id, [$field], TranslationVersionConflict::because('translationVersionConflict', [$field, $locale]));
    }

    /**
     * A storage failure that names the table, the database and the migration command when the table is missing.
     * Inside a transaction CI4 can return false instead of throwing, so the connection's last error is checked too.
     */
    private function failure(?Throwable $previous = null): StorageFailure
    {
        $db = $this->model->db;
        if ($db->getPlatform() === 'MySQLi'
            && (($previous instanceof DatabaseException && $previous->getCode() === self::MYSQL_NO_SUCH_TABLE) || $db->error()['code'] === self::MYSQL_NO_SUCH_TABLE)
        ) {
            return StorageFailure::because('storageTableMissing', [$db->prefixTable($this->model->getTableName()), $db->getDatabase()], $previous);
        }

        return StorageFailure::because('storageFailure', previous: $previous);
    }

    private function storageFailure(DatabaseException|Error $e, ?Query $previousQuery): StorageFailure
    {
        $db = $this->model->db;
        $this->model->builder()->resetQuery();

        // CI4 model reads can raise an Error when a database query returns false.
        if ($e instanceof Error && ($db->resultID !== false || $db->getLastQuery() === $previousQuery)) {
            throw $e;
        }

        return $this->failure($e);
    }
}
