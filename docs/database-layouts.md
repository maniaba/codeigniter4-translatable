# Database layouts

Each database that holds translatable models has its own translation table. Within that table, the **entity key** and **primary key** identify a record, and each row adds a target locale and field. The **source connection** name identifies the record in PHP references and events; the table itself does not store it.

## One translation table per connection

An application can have one `articles` table in the `portal` database group and another in `erp`. Suppose both source models declare `key: 'articles'`, and each table has a record with ID `42`. Their translations stay independent because each lives next to its own original.

| Source model group | Entity key | ID | Where the translation is stored |
| --- | --- | --- | --- |
| `portal` | `articles` | `42` | The translation table in the `portal` database |
| `erp` | `articles` | `42` | The translation table in the `erp` database |

Set `protected $DBGroup = 'portal';` on the first model and `protected $DBGroup = 'erp';` on the second, then run `php spark translatable:migrate` with both models. Every model supports [SQL filters](usage.md#filter-records-by-stored-translations), subject to [compatible column types and indexes](usage.md#identifier-schema), batch writes and deletions, and a shared application transaction with its original when the tables are transactional.

Two groups that point to the same database share its table. Models in that database must still declare distinct entity keys for distinct tables.

The default entity key is the model's table name. Choose an explicit key when a table might be renamed. Keep the source identity stable across PHP class renames. If a logical source is moved or renamed, plan a data migration for its stored identity before deploying the changed declaration.

## Check registered definitions

Run the Spark command with every translatable model used by the application to check them together before deployment.

```sh
php spark translatable:check-definitions 'App\Models\ArticleModel' 'App\Models\ProductModel'
```

The command validates the supplied declarations and exits with an error when two canonical models claim the same source connection and entity key. An explicit alias of the same model is valid. Include all of your translatable model classes in the invocation to catch conflicts between models used by different requests. The command can run before migrating translation storage. Use `translatable:check-ids` separately to diagnose SQL filter compatibility after creating the tables.

## Bind a custom source

For an injected or dynamically selected connection, declare a stable `sourceConnection` and a trusted `sourceFactory` on the model. The factory must return the model with the same source connection instance used by the caller. Give different logical databases distinct source identifiers whenever their entity keys and IDs can overlap. If the application switches the target of a shared connection at runtime, declare the intended logical source explicitly. When the application switches a connection's table prefix, for example per tenant, the service uses the translation table of the current prefix. CI4 models also keep the prefixed table of their first query, so read the source through a model created after the switch. Sources with the same `sourceConnection` name on different CI4 connections keep separate translation tables.

Here is a binding for a model that uses a non-shared connection. All callers obtain the model from the same factory so that it can reuse the resolved connection. Replace `portal` with the source group defined in your app.

```php
use CodeIgniter\Database\Config as Database;
use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(
    key: 'articles',
    fields: ['title', 'body'],
    sourceLocale: 'bs',
    sourceConnection: 'portal-articles',
    sourceFactory: [PortalArticleModel::class, 'forTranslations'],
)]
final class PortalArticleModel extends Model
{
    protected $table = 'articles';

    public static function forTranslations(): self
    {
        static $connection = null;
        $connection ??= Database::connect('portal', false);

        return new self($connection);
    }
}

$portalArticles = PortalArticleModel::forTranslations();
```

For a second CI4 model that represents the same logical table, use `#[Translatable(aliasOf: ArticleModel::class)]` as its sole attribute argument. The alias inherits the canonical source declaration. Its table, connection, primary key and soft-delete metadata must match.

### Scope source verification

The service uses a fresh Builder to verify original text when preparing a write or reading the current source hashes. The Builder uses the registered model's table, primary key and soft-delete metadata. It has no temporary conditions from the caller's model. To apply a shared condition, add `sourceScope: [ArticleModel::class, 'scopeOriginal']` to the attribute and declare a method like this in the model.

```php
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

// Inside ArticleModel. This example permits published source rows.
public static function scopeOriginal(BaseBuilder $builder, Model $model): void
{
    $builder->where('published', 1);
}
```

Add the corresponding predicate to application reads when they should select the same subset. In a tenant-aware application, resolve the trusted tenant within the application and scope source queries and authorization consistently. Source verification predicates apply when the service reads the original. Authorize administrative translation reads and deletes independently.

### Store the source language per record

When a table contains originals in several languages, declare its persisted language column on the model.

```php
#[Translatable(key: 'notes', fields: ['subject', 'body'], sourceLocaleField: 'language')]
class NoteModel extends \CodeIgniter\Model
{
    protected $table = 'notes';
}
```

Include `language` in projections that need to localize these rows. Changing the stored language changes the fingerprint of each declared field.

Store each language as its canonical tag: a lowercase language, a title-case script, an uppercase region and lowercase variants joined by hyphens, such as `en`, `de-CH` or `sr-Latn-RS`. SQL display values compare the column without `LOWER()`, `REPLACE()` or a conversion, and a read or write of a row with another spelling, such as `DE_ch`, raises `InvalidTranslation` with the `nonCanonicalSourceLocale` message. Use `VARCHAR` rather than a padded `CHAR` column. To normalize existing rows, see [Upgrading](upgrading.md#version-200).

## Translation table layout

The bundled migrations create the table on MySQL, PostgreSQL, SQL Server, SQLite and Oracle, with a surrogate row key `id`. `entity_type` identifies the registered source within the table's database. The model's key type determines which of the two indexed columns holds the primary key.

| Column | Stored value |
| --- | --- |
| `entity_id` | Integer key. This is the default for generated or manually assigned numeric IDs. |
| `entity_id_string` | Text key when the model declares `PrimaryKeyTypeEnum::String`. |
| `locale`, `field_name` | Canonical target locale and translatable source field. |
| `translated_value` | Stored text, including intentionally empty strings. |
| `source_locale`, `source_hash` | Original language and fingerprint used for freshness checks. |
| `version` | Opaque 32-character token that changes on each write. Used for conditional edits. |
| `created_at`, `updated_at` | Storage timestamps available through normal CI4 entity date handling. |

Exactly one ID column is populated per row. Each key type has its own identity key and dataset lookup key. The migrations use the column types and collations of the [identifier schema](usage.md#identifier-schema): a unique index per identity on MySQL, PostgreSQL and SQLite, a filtered unique index on SQL Server, and lookup indexes with one unique constraint over both ID columns on Oracle. The key names start with the prefixed table name (`{table}_uq`, `_uqs`, `_ix`, `_ixs`, and `_ck` for the ID check), because index names are unique per schema on PostgreSQL, SQLite and Oracle. A name beyond the driver's identifier limit (64 characters on MySQL, 128 characters on SQL Server, 63 bytes on PostgreSQL and 128 bytes on Oracle) keeps the start of the table name, cut at a character boundary, and adds a 10-character hash of the whole name. Long prefixes and table names therefore get distinct, stable, valid UTF-8 key names, and a name within the limit stays the one 3.0.0 created. An application can still create the table itself with the same definitions.

Oracle stores `translated_value` as `VARCHAR2(4000 CHAR)`, so a value is limited to 4000 bytes there. Since 3.1.0 the service rejects a longer value for an Oracle translation store with `InvalidTranslation` (`storeValueLimit`) before any write, including the original of a model write, whatever `maxValueBytes` allows. The limit comes from the store, not from the source model's connection. Oracle also treats an empty string literal as SQL NULL, so supply a nonempty translation. The SQLite migration needs SQLite 3.35 or newer, which added `ALTER TABLE ... DROP COLUMN`.

Before enabling SQL filters, run `translatable:check-ids` in a development app against every model that uses them. It checks the declared key type against the source and translation schema and verifies suitable indexes on the model's connection. Regular application queries use the model's declaration and direct key comparison.
