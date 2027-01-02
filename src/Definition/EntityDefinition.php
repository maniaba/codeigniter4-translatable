<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Definition;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;
use Config\Database;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;
use Maniaba\Translatable\Exceptions\TranslationValidationFailed;
use Maniaba\Translatable\Locale\Locales;

/**
 * @internal
 *
 * @phpstan-import-type FieldValidationRule from TranslationAttribute
 */
final readonly class EntityDefinition
{
    /**
     * @var class-string<Model>
     */
    public string $modelClass;

    public string $connection;
    public string $key;
    public string $table;
    public string $primaryKey;
    public PrimaryKeyTypeEnum $primaryKeyType;
    public ?string $sourceLocale;
    public ?string $sourceLocaleField;

    /**
     * @var list<string>
     */
    public array $fields;

    private ?string $deletedField;

    /**
     * @var array<string, true>
     */
    private array $nullableSourceFields;

    /**
     * @var BaseConnection<mixed, mixed>
     */
    private BaseConnection $db;

    /**
     * @var array<string, array<string, FieldValidationRule>>
     */
    private array $localeValidationRules;

    public function __construct(private Model $model, private TranslationAttribute $attribute, Translatable $config)
    {
        $this->modelClass   = $model::class;
        $this->db           = $model->db;
        $group              = $model->DBGroup ?? (ENVIRONMENT === 'testing' ? 'tests' : config(Database::class)->defaultGroup);
        $explicitConnection = $attribute->sourceConnection;
        $this->connection   = $explicitConnection ?? $group;

        if ($explicitConnection === null && $this->db !== Database::connect($group)) {
            throw InvalidDefinition::because('ambiguousConnection', [$model::class]);
        }

        $this->table          = $this->column($model->__get('table'));
        $this->primaryKey     = $this->column($model->__get('primaryKey'));
        $this->primaryKeyType = $attribute->primaryKeyType ?? PrimaryKeyTypeEnum::Integer;
        $this->deletedField   = $model->__get('useSoftDeletes') ? $this->column($model->__get('deletedField')) : null;
        $this->key            = $attribute->key ?? $this->table;

        EntityReference::assertIdentifier($this->connection, 'db_connection', 64);
        EntityReference::assertIdentifier($this->key, 'entity_type');

        $fields      = $attribute->fields;
        $fixedLocale = $attribute->sourceLocale;
        $localeField = $attribute->sourceLocaleField;
        if (! array_is_list($fields) || $fields === []
                                     || ($fixedLocale !== null && $localeField !== null)
                                     || ($fixedLocale === null && $localeField === null && $config->defaultSourceLocale === null)
        ) {
            throw InvalidDefinition::because('invalidDefinition', [$model::class]);
        }

        $this->fields            = array_map($this->column(...), $fields);
        $this->sourceLocaleField = $localeField === null ? null : $this->column($localeField);
        $this->sourceLocale      = $this->sourceLocaleField === null
            ? Locales::canonical($fixedLocale ?? $config->defaultSourceLocale)
            : null;

        if (count(array_unique($this->fields)) !== count($this->fields)
            || in_array($this->primaryKey, $this->fields, true)
            || in_array($this->sourceLocaleField, $this->fields, true)
            || in_array($this->deletedField, $this->fields, true)
        ) {
            throw InvalidDefinition::because('invalidDefinition', [$model::class]);
        }

        if (! array_is_list($attribute->nullableSourceFields)) {
            throw InvalidDefinition::because('invalidDefinition', [$model::class]);
        }
        $nullable = [];

        foreach ($attribute->nullableSourceFields as $field) {
            if (! in_array($field, $this->fields, true) || isset($nullable[$field])) {
                throw InvalidDefinition::because('invalidDefinition', [$model::class]);
            }
            $nullable[$field] = true;
        }
        $this->nullableSourceFields = $nullable;

        $this->assertValidationFields($attribute->validationRules);
        $localeRules = [];

        foreach ($attribute->localeValidationRules as $locale => $rules) {
            $tag = Locales::canonical((string) $locale);
            if (isset($localeRules[$tag])) {
                throw InvalidDefinition::because('duplicateValidationLocale', [$tag]);
            }
            $this->assertValidationFields($rules);
            $localeRules[$tag] = $rules;
        }
        $this->localeValidationRules = $localeRules;
    }

    public function assertModel(Model $model): void
    {
        if ($model->db !== $this->db || $model->__get('table') !== $this->table || $model->__get('primaryKey') !== $this->primaryKey
                                     || ($model->__get('useSoftDeletes') ? $model->__get('deletedField') : null) !== $this->deletedField
        ) {
            throw InvalidDefinition::because('ambiguousConnection', [$model::class]);
        }
    }

    /**
     * The source connection, which also holds the model's translation table.
     *
     * @return BaseConnection<mixed, mixed>
     */
    public function database(): BaseConnection
    {
        return $this->db;
    }

    public function filterSource(): TranslationFilterSource
    {
        return new TranslationFilterSource($this->db, $this->key, $this->table, $this->primaryKey, $this->primaryKeyType);
    }

    public function reference(int|string $id): EntityReference
    {
        $id = $this->primaryKeyType === PrimaryKeyTypeEnum::Integer ? EntityReference::canonicalInteger($id) : (string) $id;

        return new EntityReference($this->connection, $this->key, $id, $this->modelClass, $this->primaryKeyType);
    }

    public function assertField(string $field): void
    {
        if (! in_array($field, $this->fields, true)) {
            throw InvalidTranslation::because('invalidField', [$field]);
        }
    }

    public function assertSourceValue(string $field, ?string $value): void
    {
        if ($value === null && ! isset($this->nullableSourceFields[$field])) {
            throw InvalidTranslation::because('nullSource', [$field]);
        }
    }

    /**
     * @param array<string, string> $values
     */
    public function validateTranslations(string $locale, array $values): void
    {
        $rules     = $this->attribute->useModelValidationRules ? $this->model->getValidationRules() : [];
        $overrides = array_replace($this->attribute->validationRules, $this->localeValidationRules[$locale] ?? []);
        $rules     = array_intersect_key(array_replace($rules, $overrides), $values);
        if ($rules === []) {
            return;
        }

        $messages = $this->attribute->useModelValidationRules
            ? array_diff_key($this->model->getValidationMessages(), $overrides)
            : [];
        $validation = service('validation', null, false);
        if (! $validation->setRules($rules, $messages)->run($values, null, $this->model->__get('DBGroup'))) {
            throw TranslationValidationFailed::forLocale($locale, $validation->getErrors());
        }
    }

    /**
     * @param array<string, FieldValidationRule> $rules
     */
    private function assertValidationFields(array $rules): void
    {
        foreach (array_keys($rules) as $field) {
            if (! in_array($field, $this->fields, true)) {
                throw InvalidDefinition::because('invalidValidationField', [$field]);
            }
        }
    }

    /**
     * @param list<string> $fields
     *
     * @return array<string, mixed>
     */
    public function persisted(EntityReference $reference, array $fields): array
    {
        return $this->persistedBatch([$reference], $fields)[$reference->entityId] ?? throw SourceNotFound::because('sourceMissing');
    }

    /**
     * @param non-empty-list<EntityReference> $references
     * @param list<string>                    $fields
     *
     * @return array<array-key, array<string, mixed>>
     */
    public function persistedBatch(array $references, array $fields): array
    {
        $driver = $this->db->getPlatform();
        $ids    = array_map(static fn (EntityReference $ref) => $ref->idForQuery($driver), $references);

        return $this->persistedRows($this->sourceQuery($fields)->whereIn($this->primaryKey, $ids));
    }

    /**
     * Read the next page of persisted sources in primary key order.
     *
     * @param list<string> $fields
     * @param int<1, max>  $limit
     *
     * @return array<array-key, array<string, mixed>> Rows keyed by canonical ID, in primary key order.
     */
    public function persistedPage(array $fields, ?EntityReference $after, int $limit): array
    {
        $query = $this->sourceQuery($fields);
        if ($after !== null) {
            $query->where($this->primaryKey . ' >', $after->idForQuery($this->db->getPlatform()));
        }

        return $this->persistedRows($query->orderBy($this->primaryKey, 'ASC')->limit($limit));
    }

    /**
     * @param list<string> $fields
     *
     * @return BaseBuilder<BaseConnection<mixed, mixed>>
     */
    private function sourceQuery(array $fields): BaseBuilder
    {
        $columns = [$this->primaryKey, ...$fields];
        if ($this->sourceLocaleField !== null) {
            $columns[] = $this->sourceLocaleField;
        }

        $query = $this->db->table($this->table);
        $scope = $this->attribute->sourceScope;
        if (is_callable($scope)) {
            $query->groupStart();
            $scope($query, $this->model);
            $query->groupEnd();
        }
        if ($this->deletedField !== null) {
            $query->where($this->deletedField, null);
        }

        return $query->select($columns);
    }

    /**
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $query
     *
     * @return array<array-key, array<string, mixed>>
     */
    private function persistedRows(BaseBuilder $query): array
    {
        $result = $query->get();
        if ($result === false) {
            throw SourceNotFound::because('sourceReadFailure');
        }

        $rows = [];

        foreach ($result->getResultArray() as $row) {
            $rows[$this->reference($row[$this->primaryKey])->entityId] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function localeFor(array $row): string
    {
        if ($this->sourceLocale !== null) {
            return $this->sourceLocale;
        }

        $locale = $row[$this->sourceLocaleField] ?? null;
        if (! is_string($locale)) {
            throw InvalidTranslation::because('invalidSource', [$this->sourceLocaleField]);
        }

        // SQL display values compare the column directly, so the stored tag must already be canonical.
        $canonical = Locales::canonical($locale);
        if ($canonical !== $locale) {
            throw InvalidTranslation::because('nonCanonicalSourceLocale', [$this->sourceLocaleField, $locale, $canonical]);
        }

        return $canonical;
    }

    private function column(mixed $column): string
    {
        if (! is_string($column) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,127}\z/', $column) !== 1) {
            throw InvalidDefinition::because('invalidDefinition', [$this->model::class]);
        }

        return $column;
    }
}
