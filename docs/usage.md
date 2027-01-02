# Models and translation filters

## Manual edits and imports

```php
$service = service('translatable');
$model = model(\App\Models\ArticleModel::class);
$reference = $service->reference($model, 42);

$service->putMany($reference, 'de', [
    'title' => 'Ein neuer Artikel',
    'body' => 'Beschreibung des Artikels.',
]);
```

See [Editing and importing](writing.md) for guarded writes, import retries, transactions and cleanup.

## Model and entity integration

Declare the metadata on the model and add the entity trait to enable localized reads. The model trait appends its `afterFind` callback during CI4 model initialization and preserves the existing callbacks.

```php
use CodeIgniter\Entity\Entity;
use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Contracts\TranslatableEntityInterface;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;
use Maniaba\Translatable\Traits\UseTranslatableTrait;

class Article extends Entity implements TranslatableEntityInterface
{
    use UseTranslatableTrait;
}

#[Translatable(key: 'articles', fields: ['title', 'body'], sourceLocale: 'bs')]
class ArticleModel extends Model
{
    use UseTranslatableModelTrait;

    protected $table = 'articles';
    protected $returnType = Article::class;
}
```

Models that return arrays and callers that use the service directly only need the model attribute.

```php
$articles = $model->where('published', 1)->findAll(100);
echo $articles[0]->title;
echo $articles[0]->translated('title', 'de');

$data = array_map(static fn ($article) => $article->toLocalizedArray('de'), $articles);
```

For array rows, raw Builder results or finds with callbacks disabled, use the [explicit result APIs](reading.md#localize-arrays-or-builder-results).

### Filter records by stored translations

Use the model trait's `whereTranslation($field, $value, $locale = null)` for equality and `likeTranslation($field, $match, $side = 'both', $locale = null)` for a text match. Both add a correlated `EXISTS` condition to the native Query Builder, so other conditions, ordering and pagination apply to the filtered originals.

```php
$articles = model(ArticleModel::class)
    ->where('published', 1)
    ->whereTranslation('title', 'Anleitung')
    ->likeTranslation('body', 'Installation')
    ->orderBy('id', 'DESC')
    ->paginate(20);
```

Pass `locale: 'de'` to choose an explicit locale. When the argument is omitted or `null`, both filters use the package's configured default if set, CI4's current request locale on the web, or the application's default locale in CLI. Each filter matches only that locale, a field declared on the model, and the full source identity.

Matching follows the translation column's SQL collation. The default LIKE side is `'both'`. Use `'after'` for a prefix, `'before'` for a suffix, or `'none'` to search the entire value. The search text treats `%` and `_` as literal characters.

Use `whereHasTranslation('title', 'de')` to select records with a stored German title and `whereMissingTranslation('title', 'de')` to select records without one. Both filter the specified field and exact locale. Empty and stale rows count as present. A source locale ordinarily has no translation row, so include a source-locale predicate if your list should exclude originals already written in the target language. Inspect [coverage](reading.md#inspect-translation-coverage) on selected records to distinguish stale and current rows.

Filters include stored translations from previous source revisions. Fallback and stale display policies apply when you localize the returned records. Use the model's registered source table as the outer `FROM`.

Both filters require the source model and translation storage to use the same shared `DBGroup`. A filter throws `InvalidTranslation` when the connections differ, even on the same server. The service can still store, retrieve and localize translations across independent database groups. The filter compares the source primary key directly with the indexed ID column selected by the model declaration.

### Query the displayed value

`localizedValue()` requires a shared source and translation connection and UTF-8 text columns. The method returns a CI4 `RawSql` expression for the raw stored field with the same language and freshness decisions as a [localized dataset](reading.md#fallback-and-stale-source-text). Entity getters, HTML rendering and other presentation formatting run separately.

```php
$model = model(\App\Models\ArticleModel::class, false);
$text = service('translatable')->localizedValue($model, 'title', 'de-CH');

// Treat LIKE metacharacters as literal input. CI4 binds and quotes the search value.
$escape = $model->db->likeEscapeChar;
$match = strtr($needle, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);
$rows = $model->select('id')
    ->select($text->with("{$text} AS display_title"))
    ->like($text, $match)
    ->orderBy('display_title', 'ASC')
    ->orderBy('id', 'ASC')
    ->paginate(20);
```

Driver support depends on the [stale policy](reading.md#fallback-and-stale-source-text), because the default `fallback` policy recomputes the source fingerprint in SQL:

| Driver | `use_stale` | `fallback` |
| --- | --- | --- |
| `MySQLi` | Yes | MySQL 8.0.17 or newer. MariaDB is unsupported. |
| `Postgre` | Yes | PostgreSQL 11 or newer. |
| `SQLSRV` | Yes | SQL Server 2019 or newer. |
| `SQLite3` | Yes | No. SQLite has no built-in SHA-256. |
| `OCI8` | Yes | No. |

An unsupported combination raises `InvalidTranslation` when the expression is built.

The SQL predicate applies before the count and page limit. The original is returned immediately for the source language. For other languages the query tries the requested locale and its configured fallbacks in order, skipping the source language. The default policy excludes stale translations. `use_stale` allows them. A stored empty string stops fallback. If all candidates miss, the expression returns the raw original, including `NULL`. The `convertOriginal: true` option applies even when the requested locale matches a fixed source language.

Pass a simple table alias such as `tableAlias: 'a'` when the source is joined as `articles a`. Without an alias, the package uses the source table with the connection's prefix. Include the original key, source language and translatable field in derived tables. Keep result aliases distinct from persisted fields so an edited model retains its original attributes. Choose field names, aliases and sort directions in trusted application code. Keep the `RawSql` object for `select()` and `like()`. For a null check, pass `$text->with("{$text} IS NULL")` to `where()`. To sort without projecting a value, use `orderBy((string) $text, 'ASC', false)`.

By default the expression combines the original column with the stored translations as is, without a conversion or `COLLATE`. Sorting and comparison then use the collation the database derives from both columns. This is exact when the source column uses the character set and collation of `translated_value` (`utf8mb4_unicode_ci` with the package migration on MySQL).

If the collations differ, a projection still works, but MySQL rejects a comparison such as `like()` with `Illegal mix of collations`, and Postgre and SQL Server report a collation conflict. For such a column, pass `convertOriginal: true`. On MySQL the original is then converted to `utf8mb4` with the `utf8mb4_unicode_ci` collation, Postgre uses the database default collation and SQL Server `DATABASE_DEFAULT`. The conversion also changes how the original compares and sorts, for example its case and accent sensitivity, so enable it deliberately for that column. Keep source locale values valid and restrict requested target locales to the configured allowlist. Unsupported drivers, separate connections and repositories without the localized-value capability raise `InvalidTranslation`.

```php
$text = service('translatable')->localizedValue($model, 'note', 'de', convertOriginal: true);
```

#### Inspect a large query

The expression contains one dependent scalar subquery per candidate locale. Each one compares every column of the typed identity key (`db_connection`, `entity_type`, `entity_id` or `entity_id_string`, `locale`, `field_name`) without a function, so it is a single-row probe of `uq_translation` or `uq_translation_string`, without `ORDER BY` or `LIMIT`. `COALESCE` stops at the first stored candidate. A per-row source language column is compared directly, without functions, so it must store [canonical tags](database-layouts.md#store-the-source-language-per-record).

Run `EXPLAIN` on the compiled list and count queries with representative data. For an indexed category filter and an integer source ID, an expected plan has a range or reference lookup on the category index, followed by single-row lookups on `uq_translation` that use all five key parts. The predicate on the localized value itself cannot use an index. Ordering by it requires evaluating every candidate row and usually a filesort, and a leading wildcard search evaluates each candidate. The `fallback` policy also hashes the original per evaluated row and candidate. To search translated text, prefer the indexed [`whereTranslation()` and `likeTranslation()` filters](#filter-records-by-stored-translations) and use `localizedValue()` to project or sort an already narrowed set. Apply selective indexed source predicates first and check examined rows on production-sized data.

### Identifier schema

Models use integer keys by default, including when `$useAutoIncrement` is false. Pass a PHP integer or a decimal integer string. The service canonicalizes leading zeros and accepts signed 64-bit integers. MySQLi and OCI8 storage also accept nonnegative integers through `18446744073709551615`. The source column must be able to store the ID.

```php
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

#[Translatable(fields: ['title'], sourceLocale: 'bs', primaryKeyType: PrimaryKeyTypeEnum::String)]
class ArticleModel extends Model
{
    use UseTranslatableModelTrait;
}
```

Use the string declaration for UUIDs, ULIDs and any IDs whose case or leading zeros are significant. Pass valid UTF-8 text of up to 128 characters, without control characters or surrounding whitespace. Use the same key type on the canonical model and its table. Alias models inherit the declaration.

For direct comparisons, configure source and storage as follows. Text types in each row use the listed collation on both columns.

| CI4 driver | Source integer primary key | Storage `entity_id` | Source text primary key and `entity_id_string` |
| --- | --- | --- | --- |
| MySQLi | Integer types through `BIGINT`, signed or unsigned | `DECIMAL(20,0)` | `VARCHAR` with `utf8mb4_0900_bin` |
| SQLite3 | `INTEGER` | `INTEGER` | `TEXT COLLATE BINARY` |
| Postgre | `SMALLINT`, `INTEGER` or `BIGINT` | `BIGINT` | `TEXT` or `VARCHAR` with `COLLATE "C"` in the `public` schema |
| SQLSRV | Integer types through `BIGINT` | `BIGINT` | `NVARCHAR` with `Latin1_General_100_BIN2` and the source check below |
| OCI8 | `NUMBER(p,0)` with precision from 1 to 20 | `NUMBER(20,0)` | `VARCHAR2` with `BINARY`, or inherited collation with `NLS_COMP` and `NLS_SORT` both set to `BINARY` |

SQL Server pads text during equality comparisons, including with a binary collation. On each text source key, add an enabled, trusted `CHECK (DATALENGTH(source_id) = DATALENGTH(RTRIM(source_id)))`, substituting your primary-key column for `source_id`. Use `NVARCHAR(256)` for the storage column if keys may contain 128 supplementary Unicode characters.

Both storage ID columns are nullable, with a check that exactly one is populated. Index `(db_connection, entity_type, entity_id, locale, field_name)` and the corresponding tuple with `entity_id_string`. On MySQL and SQLite these can be ordinary unique indexes. On PostgreSQL use ordinary unique indexes with the default null-distinct behavior. On SQL Server use a unique filtered index for each tuple with its ID column `IS NOT NULL`. On Oracle use both lookup indexes and one unique constraint over `(db_connection, entity_type, entity_id, entity_id_string, locale, field_name)`. Keep dataset indexes on `(db_connection, entity_type, locale, entity_id)` and its text counterpart where needed.

From a development app, run the schema check for the models that use translation filters.

```sh
CI_ENVIRONMENT=development php spark translatable:check-ids 'App\Models\ArticleModel' 'App\Models\ProductModel'
```

The command checks column metadata and lookup indexes on the shared connection. It returns a nonzero exit status for an incompatible schema or an environment other than development. Regular filter queries use the declared type without running schema checks.

### Models with a custom initialize

When a model already defines `initialize()`, alias the trait's initializer and call it after setting up the model's callbacks. The aliased method calls `parent::initialize()` and registers the translation callback once.

```php
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

// Inside the model class
use UseTranslatableModelTrait {
    initialize as private initializeTranslations;
}

protected function initialize(): void
{
    // Set up application callbacks here.
    $this->initializeTranslations();
}
```

An existing initializer that calls `parent::initialize()` itself can keep using `$this->initializeTranslatable()`.

### Using Asset Connect in the same model

Both model traits define `initialize()`. Select Asset Connect's method with `insteadof` and give it an alias. Let that initializer call the parent, then register the translation callback through `initializeTranslatable()` so the parent runs once. The entity used as the model's `$returnType` must use both entity traits. [Asset Connect model setup](https://github.com/maniaba/asset-connect/blob/develop/docs/installation.md)

```php
use Maniaba\AssetConnect\Traits\UseAssetConnectModelTrait;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

// Inside the model class
use UseAssetConnectModelTrait, UseTranslatableModelTrait {
    UseAssetConnectModelTrait::initialize insteadof UseTranslatableModelTrait;
    UseAssetConnectModelTrait::initialize as private initializeAssets;
}

protected function initialize(): void
{
    $this->initializeAssets();
    $this->initializeTranslatable();
}
```

## Write translations with a model

A model that uses `UseTranslatableModelTrait` can submit translated fields along with a single original record. Start a write with `withTranslations()` and call the familiar CI4 write method at the end of the chain.

```php
$id = model(ArticleModel::class)
    ->withTranslations('de', ['title' => 'Ein neuer Artikel'])
    ->withTranslations('en', ['title' => 'A new article'])
    ->insert(['title' => 'Novi članak', 'body' => 'Sadržaj']);
```

```php
$model = model(ArticleModel::class);
$model->withTranslations('de', ['title' => 'Aktualisierter Titel'])
    ->update($id, ['title' => 'Ažuriran naslov']);

$article = $model->find($id);
$article->body = 'Novi sadržaj';
$model->withTranslations('en', ['body' => 'New content'])->save($article);
```

The chain applies to one `insert()`, `update()` or `save()`. CI4 supplies the generated or assigned key on insert and the primary key on update. The methods keep their ordinary CI4 results. Translations use the same field, locale, value and source-fingerprint checks as `putMany()`. All supplied languages are written in one translation-storage transaction. Repeating a locale on the chain adds fields or replaces the fields supplied again. You can pass expected hashes as the third argument to `withTranslations()`. They must match the raw source values **after** the model write. Previously loaded entities keep their read snapshots until refetched.

Use an explicit, unchanged primary key for `update()` and the model's default Builder for the chain. With custom Builder queries, batch writes, disabled model callbacks, or a translation-only edit, call the service explicitly with the known model and record IDs. An entity passed to `save()` must have data CI4 can save, such as a changed original field.

With transactional source tables and a shared storage connection, the chain commits both writes together or joins an existing application transaction. The application transaction owner handles commit and rollback, including when the chain throws. With separate connections, the service verifies the source and commits it before writing translations. A storage failure can leave the original committed while the submitted translations roll back. If the application already owns a source transaction on a separate connection, use the explicit service after source commit.

## Delete translations through the model

A model that uses `UseTranslatableModelTrait` can delete one translated field or all translations in a given locale for one record.

```php
$model = model(ArticleModel::class);

$deleted = $model->deleteTranslation($id, 'de', 'title');
$count = $model->deleteTranslations($id, 'en');
```

`deleteTranslation()` returns whether it removed the field. `deleteTranslations()` returns the number of rows removed for that locale. Both use the model's source identity and leave the original record available for fallback. Authorize the deletion in the application. Refetch the model results or invalidate the dataset to see the deletion if its translations were already loaded.
