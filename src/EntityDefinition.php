<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Model;
use Config\Database;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\SourceNotFound;

/**
 * @internal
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
    public ?string $sourceLocale;
    public ?string $sourceLocaleField;

    /**
     * @var list<string>
     */
    public array $fields;

    private bool $numericPrimaryKey;
    private ?string $deletedField;

    /**
     * @var BaseConnection<mixed, mixed>
     */
    private BaseConnection $db;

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

        $this->table      = $this->column($model->__get('table'));
        $this->primaryKey = $this->column($model->__get('primaryKey'));
        $type             = $attribute->primaryKeyType ?? ($model->__get('useAutoIncrement') ? 'integer' : 'string');
        if (! in_array($type, ['integer', 'string'], true)) {
            throw InvalidDefinition::because('invalidDefinition', [$model::class]);
        }
        $this->numericPrimaryKey = $type === 'integer';
        $this->deletedField      = $model->__get('useSoftDeletes') ? $this->column($model->__get('deletedField')) : null;
        $this->key               = $attribute->key ?? $this->table;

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
    }

    public function assertModel(Model $model): void
    {
        if ($model->db !== $this->db || $model->__get('table') !== $this->table || $model->__get('primaryKey') !== $this->primaryKey
                                     || ($model->__get('useSoftDeletes') ? $model->__get('deletedField') : null) !== $this->deletedField
        ) {
            throw InvalidDefinition::because('ambiguousConnection', [$model::class]);
        }
    }

    public function reference(int|string $id): EntityReference
    {
        if ($this->numericPrimaryKey) {
            if (preg_match('/\A-?[0-9]{1,128}\z/', (string) $id) !== 1) {
                throw InvalidTranslation::because('invalidIdentifier', ['entity_id']);
            }

            $digits = ltrim((string) $id, '-0');
            $id     = $digits === '' ? '0' : (str_starts_with((string) $id, '-') ? '-' : '') . $digits;
        }

        return new EntityReference($this->connection, $this->key, (string) $id, $this->modelClass);
    }

    public function assertField(string $field): void
    {
        if (! in_array($field, $this->fields, true)) {
            throw InvalidTranslation::because('invalidField', [$field]);
        }
    }

    /** @param list<string> $fields
     * @return array<string, mixed>
     */
    public function persisted(EntityReference $reference, array $fields): array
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

        $result = $query->select($columns)->where($this->primaryKey, $reference->entityId)->limit(1)->get();
        $row    = $result !== false ? $result->getRowArray() : throw SourceNotFound::because('sourceReadFailure');

        if ($row === null || $this->reference($row[$this->primaryKey])->entityId !== $reference->entityId) {
            throw SourceNotFound::because('sourceMissing');
        }

        return $row;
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

        return Locales::canonical($locale);
    }

    private function column(mixed $column): string
    {
        if (! is_string($column) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,127}\z/', $column) !== 1) {
            throw InvalidDefinition::because('invalidDefinition', [$this->model::class]);
        }

        return $column;
    }
}
