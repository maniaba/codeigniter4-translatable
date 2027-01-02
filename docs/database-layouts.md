# Database layouts

Translatable stores rows for many models in one table. It uses the original's **source connection**, **entity key** and **primary key** to identify a record. The storage connection decides where the translation table lives. Each row adds a target locale and field to that identity.

## Share one database connection

Use the app's default route to the database for both the source model and translation storage, or set both to the same named group. The source model still queries its own table. For example, `articles.id = 42` can have one German translation for `title` and another for `body`.

This layout supports the model's [SQL filters](usage.md#filter-records-by-stored-translations), subject to [compatible column types and indexes](usage.md#identifier-schema). It also lets the source model and translations join the same application transaction when the tables are transactional.

## Use dedicated translation storage

An application can have one `articles` table in the `portal` database group and another in `erp`. Suppose both source models declare `key: 'articles'`, and each table has a record with ID `42`. Their references remain independent.

| Source model group | Entity key | ID | Where the translation is stored |
| --- | --- | --- | --- |
| `portal` | `articles` | `42` | `localization` group's translation table |
| `erp` | `articles` | `42` | The same translation table, under the `erp` identity |

Set `protected $DBGroup = 'portal';` on the first model, `protected $DBGroup = 'erp';` on the second and `public ?string $DBGroup = 'localization';` in the package config override. Migrate the translation table via `php spark migrate -g localization -n 'Maniaba\Translatable'`. Each model still owns its original data. The service reads, writes and localizes results from either source. SQL translation filters require the same shared CI4 connection for the original and storage, even when the groups are on the same server.

The default entity key is the model's table name. Choose an explicit key when a table might be renamed. Keep the source identity stable across PHP class renames. If a logical source is moved or renamed, plan a data migration for its stored identity before deploying the changed declaration.

## Check registered definitions

Run the Spark command with every translatable model used by the application to check them together before deployment.

```sh
php spark translatable:check-definitions 'App\Models\ArticleModel' 'App\Models\ProductModel'
```

The command validates the supplied declarations and exits with an error when two canonical models claim the same source connection and entity key. An explicit alias of the same model is valid. Include all of your translatable model classes in the invocation to catch conflicts between models used by different requests. The command can run before migrating translation storage. Use `translatable:check-ids` separately to diagnose SQL filter compatibility after creating the tables.

## Bind a custom source

For an injected or dynamically selected connection, declare a stable `sourceConnection` and a trusted `sourceFactory` on the model. The factory must return the model with the same source connection instance used by the caller. Give different logical databases distinct source identifiers whenever their entity keys and IDs can overlap. If the application switches the target of a shared connection at runtime, declare the intended logical source explicitly.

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

## Application-managed storage

The bundled migration creates a MySQL/InnoDB table with a surrogate row key `id`. `db_connection` and `entity_type` identify the registered source. The model's key type determines which of the two indexed columns holds the primary key.

| Column | Stored value |
| --- | --- |
| `entity_id` | Integer key. This is the default for generated or manually assigned numeric IDs. |
| `entity_id_string` | Text key when the model declares `PrimaryKeyTypeEnum::String`. |
| `locale`, `field_name` | Canonical target locale and translatable source field. |
| `translated_value` | Stored text, including intentionally empty strings. |
| `source_locale`, `source_hash` | Original language and fingerprint used for freshness checks. |
| `version` | Opaque 32-character token that changes on each write. Used for conditional edits. |
| `created_at`, `updated_at` | Storage timestamps available through normal CI4 entity date handling. |

Exactly one ID column is populated per row. Each type has its own indexed translation key and dataset lookup key in MySQL. Use the model's actual key type and matching storage definitions when creating the table on a different driver. The [driver-specific requirements](usage.md#identifier-schema) cover column types, collations and uniqueness constraints. The [verification page](verification.md) describes the SQLite, PostgreSQL, SQL Server and Oracle fixture coverage.

Oracle treats an empty string literal as SQL NULL. Supply a nonempty translation when using the Oracle fixture layout.

Before enabling SQL filters, run `translatable:check-ids` in a development app against every model that uses them. It checks the declared key type against the source and storage schema and verifies suitable indexes on the shared connection. Regular application queries use the model's declaration and direct key comparison.
