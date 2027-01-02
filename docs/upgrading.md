# Upgrading

## Version 3.1.0

Version 3.1.0 keeps the 3.0.0 translation table, so no migration is needed. Update the Composer package to `^3.1`.

- **Stored rows for writes:** [`TranslationDataset::stored()`](reading.md#read-the-stored-row-before-a-write) and the entity shortcut `storedTranslation()` return the stored row for the exact locale, current or stale. Use them instead of a `find()` per record to pick the rows to remove and the `version` guards for `putBatch()` and `deleteBatch()`. They record no requested translation.
- **Oracle value limit:** a value longer than the 4000 bytes of the Oracle column now raises `InvalidTranslation` (`storeValueLimit`) before the write, including the original of a model write, instead of a `StorageFailure` from the database. A custom store can declare its own limit through the optional `ValueLimitedTranslationRepositoryInterface`.
- **Storage checks:** `translatable:check-storage` and `translatable:migrate` now reject an existing table that lacks package columns, before any history or schema change. Run `translatable:check-storage` after updating; an application-managed table must provide every column of the [translation table layout](database-layouts.md#translation-table-layout).
- **Long table names:** key names beyond a driver's identifier limit are shortened with a stable hash. Names of existing tables within the limit are unchanged, so 3.0.0 tables need no change. New tables name the ID check `{table}_ck`.
- **SQLite:** converting a 2.x table needs SQLite 3.35 or newer and now fails with a clear message on older versions.

## Version 3.0.0

This major version stores translations on each source model's connection. Each database that holds translatable models gets its own translation table without the `db_connection` column, and `Translatable::$DBGroup` is removed. A new migration changes the table, so plan a short maintenance window: 2.x code cannot use the migrated table, and this version needs it.

Upgrade in this order:

1. Find the source connections stored in each existing translation table:

    ```sql
    SELECT db_connection, COUNT(*) FROM translations GROUP BY db_connection;
    ```

    A table that holds only the connection of its own database, such as the default layout without a separate storage group, is migrated in place. A separate storage group, or a table with rows of several connections, must first be [split by connection](#split-a-shared-translation-table).
2. Remove `$DBGroup` from `app/Config/Translatable.php` and any `translatable.DBGroup` value from `.env`. If the property remains, creating the service raises `InvalidTranslation` with the `removedStorageGroup` message.
3. Adapt [custom repositories](#custom-repositories) and service factories.
4. Stop queue workers and writes, deploy, and run the migration for every translatable model. Then check every connection:

    ```sh
    php spark translatable:migrate 'App\Models\ArticleModel' 'App\Models\ProductModel'
    php spark translatable:check-storage 'App\Models\ArticleModel' 'App\Models\ProductModel'
    ```

The migration `RemoveTranslationConnection` first reads at most two `db_connection` values. With more than one it raises `StorageFailure` (`storageConnectionSplit`) and changes nothing, because the new identity keys would merge records of different connections. Otherwise it drops every index that contains `db_connection`, drops the column and creates the package keys without it, named after the prefixed table (`{table}_uq`, `_uqs`, `_ix`, `_ixs`). Dropping the column rebuilds the table on MySQL, so the duration grows with its size; the indexes are then built online. A fresh installation creates the table without `db_connection`, and the removal migration leaves such a table unchanged. Use `translatable:migrate` rather than `php spark migrate -g`, which keeps CI4's runner on the default connection.

- **SQL features on every connection:** because the table lives next to its originals, `localizedValue()`, `whereTranslation()`, `likeTranslation()`, `putBatch()`, `deleteBatch()` and a shared `withTranslations()` transaction work for models in any database group. The `translationFilterConnection`, `batchTranslationStorage` and `batchDeletionStorage` errors now apply only to a custom resolver that returns a repository on another connection.
- **Identity:** `EntityReference::$dbConnection` and event payloads still carry the logical source connection. `Translation` entities no longer have a `db_connection` property. Two groups that point to the same database share its table.
- **Rollback:** the migration's `down()` restores `db_connection` with the name of the configured group whose shared connection runs the rollback, then restores the 2.x keys. Rows of a model with an explicit `sourceConnection` need that name set manually before 2.x can read them.

### Split a shared translation table

With a separate storage group, or rows of several connections in one table, move each connection's rows into the table in that connection's database before the drop migration runs there. In 2.x, `spark migrate -g localization` created the table in the `localization` database but recorded its history in the default database. `translatable:migrate` reconciles both: the existing storage table counts as created, and the default database receives its own table when it holds translatable models. With writes stopped:

1. Run `translatable:migrate` for the models of each source database. It creates the new table there without `db_connection`. Because the new table is empty, the drop migration succeeds immediately.
2. Copy the rows of that connection. When both databases are on the same MySQL server, one statement per connection is enough:

    ```sql
    INSERT INTO erp.translations (entity_type, entity_id, entity_id_string, locale, field_name, translated_value,
        source_locale, source_hash, version, created_at, updated_at)
    SELECT entity_type, entity_id, entity_id_string, locale, field_name, translated_value,
        source_locale, source_hash, version, created_at, updated_at
    FROM localization.translations
    WHERE db_connection = 'erp';
    ```

    Otherwise export and import the same columns. Keep `version` so open editor forms and queued jobs still detect changes.
3. Compare the row counts per connection, then remove the old storage table once nothing reads it. If the storage database also holds translatable models, keep only that connection's rows and run `translatable:migrate` for those models.

A model with an explicit `sourceConnection` stores that name in `db_connection`. Copy its rows into the database that its `sourceFactory` connects to.

### Custom repositories

- `TranslationService::__construct()` receives a `TranslationRepositoryResolverInterface` instead of a repository. Its `forConnection($db)` returns the repository for the translation table on that source connection. The default is `TranslationRepositoryResolver`. A custom `translatable()` service factory passes `new TranslationRepositoryResolver($config)`. See [Override the service](configuration.md#override-the-service).
- `fetchBatch()` and `SourceHashUpgradeRepositoryInterface::fetchAllLocales()` no longer receive `$dbConnection`. Each repository reads and writes the rows of one connection, identified by `entity_type`, the typed ID, `locale` and `field_name`.
- `TranslationModel` and `BaseModel` take the connection as their first constructor argument: `new TranslationModel($db, $config)`.
- **Other drivers:** the package migrations now also support PostgreSQL, SQL Server, SQLite and Oracle. An application-managed 2.x table on these drivers is adopted as created. The removal migration drops every index that contains `db_connection` and the column itself, then creates the package keys. Compare a custom table with the [translation table layout](database-layouts.md#translation-table-layout) first.
## Version 2.1.0

Version 2.1.0 keeps the translation table from 2.0.0, so no migration is needed. Update the Composer package. Without a `translation.requested` listener, reads behave as before and collect nothing.

- **Requested translations:** register a listener for [`translation.requested`](events.md#requested-translations) to receive the missing and stale fields that reads displayed, once per request or Spark command. A queue worker calls `service('translatable')->flushRequestedTranslations()` at the end of each job. The new `requestedTranslationsLimit` setting (1000) sends a full collection early.
- **Service factories:** `TranslationService` accepts an optional third `RequestedTranslationCollector` argument. An application `translatable()` factory that builds the service itself can pass `\Maniaba\Translatable\Config\Services::translatableRequests()` to share the package collector. Without it, the service collects with its own config's limit, and the end-of-request flush still sends its entries.
- **Event discovery:** the package registers its flush in `Config/Events.php`. If the application disables CI4 event discovery for the package, add the [listeners](events.md#requested-translations) for `post_system` and `post_command` to `app/Config/Events.php`.
- **Custom repositories:** stale rows are reported only with their 32-character hexadecimal `version`. A custom store that omits it leaves those fields to editors.

## Version 2.0.0

Version 2.0.0 keeps the translation table from 1.2.1, so no schema migration is needed. Every installation must upgrade its stored source hashes. Review the other points below if you use `localizedValue()`, a custom repository or `sourceLocaleField`.

Upgrade in this order:

1. If a model declares `sourceLocaleField`, [normalize the stored languages](#canonical-source-languages) to canonical tags.
2. Update the Composer package to `^2.0` and adapt custom repositories and `localizedValue()` calls as described below.
3. Deploy, then run `translatable:upgrade-hashes` for every translatable model. Until then, existing translations read as stale.

- **Source hash format:** `sourceHash()` now produces the [v2 fingerprint](reference.md#values-and-freshness). A stored 1.x hash never matches it, so until the upgrade every existing translation reads as stale: the `fallback` policy displays originals and `use_stale` still displays the translation. After [normalizing any `sourceLocaleField` values](#canonical-source-languages) and deploying, run the upgrade once for every translatable model:

    ```sh
    php spark translatable:upgrade-hashes 'App\Models\ArticleModel' 'App\Models\ProductModel'
    ```

    The command resolves each model through its registered [source factory](database-layouts.md#bind-a-custom-source) when one is configured. If the factory selects a database at runtime, set the same application context in Spark. In PHP, `upgradeSourceHashes()` accepts a model class name or an instance bound to the registered source connection.

    Each page of hash updates runs in a storage transaction. If an update fails, Spark reports an error and rolls back that page. Previously committed pages stay upgraded. Fix the database error and rerun the command. When the service joins an existing transaction, the caller owns its commit or rollback.

    The command reads the sources in primary key order in chunks of `batchSize` and loads translation metadata across all locales. The built-in repository skips the translation text. For each stored row it computes the 1.x hash of the current original. Only a row whose stored hash matches, and whose `version` is still the one it read, receives the v2 hash of the same original. The version and the translation stay unchanged. A stale translation keeps its 1.x hash and stays stale until a translator saves it again, so the upgrade never marks an outdated translation as current. Translations of sources outside `sourceScope` or soft deleted are skipped and read as stale. Rerunning the command is safe and upgrades 0 rows once everything is done. A hash captured in a form or queued job before the upgrade raises `SourceRevisionConflict` on submission. Recompute it from the reviewed text.
- **Custom repositories:** `upgradeSourceHashes()` needs the new optional `SourceHashUpgradeRepositoryInterface`. Without it, the method raises `InvalidTranslation` with the `sourceHashUpgradeRepository` message.
- **Original conversion:** `localizedValue()` uses the original column as is. A source column with the character set and collation of `translated_value` needs no change. For a column with another collation, a comparison such as `like()` now fails with a collation error, so pass `convertOriginal: true` for that column to keep the previous behavior. See [Query the displayed value](usage.md#query-the-displayed-value).
- **Custom repositories:** an implementation of `LocalizedValueRepositoryInterface` must add the `bool $convertOriginal = false` parameter to `localizedValue()`.
- <a id="canonical-source-languages"></a>**Canonical source languages:** a [per-record source language](database-layouts.md#store-the-source-language-per-record) must now be stored as its canonical tag, such as `en`, `de-CH` or `sr-Latn-RS`. The package no longer normalizes the column in SQL, and it raises `InvalidTranslation` with the `nonCanonicalSourceLocale` message for a row such as `DE_ch`. Normalize the values before upgrading and canonicalize them when your application writes the column.

List the stored spellings first. `BINARY` keeps a case-insensitive MySQL collation from hiding case differences:

```sql
SELECT DISTINCT BINARY language AS language FROM notes;
```

This MySQL 8 statement normalizes a language with an optional two-letter or three-digit region, such as `EN`, `en_gb` or `es_419`. It leaves script and variant tags such as `sr-Latn` and `sl-rozaj` unchanged:

```sql
UPDATE notes
SET language = IF(
    LOCATE('-', REPLACE(language, '_', '-')) = 0,
    LOWER(language),
    CONCAT(
        LOWER(SUBSTRING_INDEX(REPLACE(language, '_', '-'), '-', 1)),
        '-',
        UPPER(SUBSTRING_INDEX(REPLACE(language, '_', '-'), '-', -1))
    )
)
WHERE REGEXP_LIKE(language, '^[A-Za-z]{2,8}([-_]([A-Za-z]{2}|[0-9]{3}))?$', 'c');
```

Update tags with a script or variant, such as `SR_latn_rs`, explicitly from the listed values: `UPDATE notes SET language = 'sr-Latn-RS' WHERE BINARY language = 'SR_latn_rs';`. Run the statements in your own migration, in batches for a large table, and check the result with the first query.

## Version 1.2.1

Version 1.2.1 keeps the translation table from 1.2.0, so no migration is needed. Update the Composer package.

- **Static analysis:** phpstan-codeigniter schema discovery no longer opens the configured storage connection for the package migration. An analysis-only workaround that bound the translation group to an isolated SQLite connection can be removed. See [Run the migration](installation.md#run-the-migration).
- **Custom migrations:** an application migration that extends `Maniaba\Translatable\Database\BaseMigration` now declares `$DBGroup = 'default'`. Its constructor still replaces that value with the configured storage group, so migrations and rollbacks run as before.

## Version 1.2.0

Version 1.2.0 keeps the translation table from 1.1.0, so no migration is needed. Update the Composer package and review the points below.

- **Batch ID errors:** `putBatch()` now validates every source ID, including the driver's integer range, before the first chunk writes. An invalid ID raises `BatchTranslationFailed` with that ID, and the original `InvalidTranslation` is its previous exception. Code that catches `InvalidTranslation` around `putBatch()` should catch `BatchTranslationFailed` or the shared `TranslationException` base class instead.
- **Custom repositories:** `deleteBatch()` needs the new optional `BatchTranslationDeletionRepositoryInterface`. Without it, the method raises `InvalidTranslation` with the `batchDeletionStorage` message and every existing write path keeps working. See the [storage extension](reference.md#storage-extension) reference.

## Version 1.1.0

Version 1.1.0 keeps the translation table from 1.0.0, so no migration is needed. Update the Composer package and review the points below.

- **Null originals:** a write for a field whose original is `NULL` still raises `InvalidTranslation`, but its message is now `nullSource` instead of `invalidSource`. Update any code or tests that match the message text. To translate such a field and keep the original null, declare it in [`nullableSourceFields`](writing.md#translate-a-nullable-source-field).
- **Custom repositories:** `localizedValue()` and `putBatch()` need the new optional `LocalizedValueRepositoryInterface` and `BatchTranslationRepositoryInterface`. Without them, those two methods raise `InvalidTranslation` and every existing write path keeps working. See the [storage extension](reference.md#storage-extension) reference.
- **SQL Server and Oracle:** `putIfMissing()` no longer raises `insertIfMissingDriver` on SQLSRV and OCI8. If a concurrent transaction inserts the same translation between the read and the insert, the write raises `StorageFailure` and keeps the existing row. [Protect an existing translation](writing.md#protect-an-existing-translation) describes how to retry.

## Version 1.0.0

For a new installation, follow the [installation guide](installation.md) to configure storage and run the bundled migration.

If you already use a development build, review the changes below before upgrading. CI4 records applied migrations, so an application that already ran the initial translation migration needs its own migration to bring an older table up to date. Preserve registered source connection identifiers and entity keys across application refactors. If they must change, migrate the stored identities explicitly before serving translations through the new keys.

## Update imports from development builds

Update explicit imports and type declarations for classes that moved from the `Maniaba\Translatable` namespace before 1.0.0.

| Class | Namespace |
| --- | --- |
| `EntityReference`, `TranslationFilterSource` | `Maniaba\Translatable\Definition` |
| `TranslatedModelWrite` | `Maniaba\Translatable\Models` |
| `TranslationDataset`, `TranslationCoverage` | `Maniaba\Translatable\Reading` |

These import changes require no database migration.

## Migrate older development declarations

Move source declarations from `Config\Translatable::$entities` and entity attributes to `#[Translatable]` on the source model. Keep the original `key` and `sourceConnection` values. Recreate service references from the model with `reference($model, $id)` so they carry the model class. Existing translation rows keep their identities.

## Convert stored primary keys

The initial migration creates a numeric `entity_id` and a text `entity_id_string`. For an older table with a single ID column, preserve the translations before changing the schema and use each source model's declared key type when transferring its rows. A text key like `00042` belongs in `entity_id_string` and retains its leading zeros. Keep the inactive column `NULL`. Review the [identifier schema](usage.md#identifier-schema) before using translation filters.

In model attributes and explicit `EntityReference` construction, replace `primaryKeyType: 'string'` with `primaryKeyType: PrimaryKeyTypeEnum::String` and `primaryKeyType: 'integer'` with `primaryKeyType: PrimaryKeyTypeEnum::Integer`. Applications reading `EntityReference::$primaryKeyType` now receive the enum and can use `->value` for its string representation.

Update imports and type hints for the public enums to `PrimaryKeyTypeEnum` and `StalePolicyEnum` in `Maniaba\Translatable\Enums`.

## Update translation filter calls

Move the locale from the first to the last argument in positional calls to `whereTranslation()` and `likeTranslation()`. For example, use `whereTranslation('title', 'Anleitung', locale: 'de')` or `likeTranslation('title', 'Anleitung', 'after', locale: 'de')`. Omit the locale to use the locale resolved by the package.

Run the development schema check after updating models that filter by translated text. The source and storage must share a CI4 connection for SQL filters. If the app uses dedicated translation storage, the service can still localize previously selected results.

## Add translation versions to an existing development table

If your table predates guarded edits, add the `version` column from the initial migration. Preserve your rows, add a 32-character ASCII column with exact comparison and populate it with opaque version tokens before enforcing the non-null constraint and upgrading the application. New writes replace those tokens.

## Update a custom translation repository

Add `PrimaryKeyTypeEnum $primaryKeyType` as the required sixth parameter of your `fetchBatch()` method. Use the supplied type to interpret the IDs passed by a dataset. Implement the [optional repository interfaces](reference.md#storage-extension) for SQL filters and schema checks, shared transactions or guarded writes as needed.

## Convert timestamps from earlier development builds

Earlier development builds wrote translation timestamps in UTC. If you keep those rows in an application that uses another timezone, convert their `created_at` and `updated_at` values to the application's timezone before mixing them with new writes.
