# Changelog

## 3.1.0

This minor release adds a read of the stored translation row for write flows and fixes migration and storage checks found after 3.0.0. The translation table schema is unchanged, and existing installations need no migration. See [Upgrading](docs/upgrading.md#version-310).

- `TranslationDataset::stored()` returns the stored row for the exact locale from the dataset's batch, whether current or stale, without locale fallback and without recording a requested translation. Write flows can read the rows and `version` guards for `putBatch()` and `deleteBatch()` without a `find()` per record, and preparing a write no longer dispatches `translation.requested`. Bound entities offer the same read as `storedTranslation()`. Closes #58.
- `translatable:check-storage` and `translatable:migrate` report an existing translation table that lacks package columns, instead of treating an adopted application-managed table as current until a write fails. The migration checks the columns before it records history or changes the table. On PostgreSQL the check inspects the table that the search path resolves and compares exact column names. Converting a 2.x table on SQLite older than 3.35 raises a clear `StorageFailure` before any change.
- Package migrations work with long prefixed table names. A key name beyond the driver's identifier limit, counted in characters on MySQL and SQL Server and in bytes on PostgreSQL and Oracle, is shortened at a character boundary with a stable hash, so PostgreSQL no longer truncates two key names to the same one and MySQL accepts them. The ID check is now named `{table}_ck`, because MySQL's generated `{table}_chk_1` exceeded its limit for a table name longer than 58 bytes.
- On Oracle, a translated value longer than the 4000 bytes of the package column now raises `InvalidTranslation` (`storeValueLimit`) before the write, instead of a generic `StorageFailure` from the database. The limit comes from the translation store through the new optional `ValueLimitedTranslationRepositoryInterface`, so a custom resolver that stores translations on another driver gets that driver's limit. `maxValueBytes` still applies on every driver.
- Development: the new `CrossDriverTranslationTest` runs model writes, transactions, events, datasets, guarded batch deletions, a concurrent edit and the storage commands on MySQL, SQLite, PostgreSQL, SQL Server and Oracle. The CI driver matrix runs the PHPUnit group `drivers`. See [Verification](docs/verification.md).

## 3.0.0

This major release stores translations on each source model's connection. Each database that holds translatable models has its own translation table, without the `db_connection` column, and the package migrations now support MySQL, PostgreSQL, SQL Server, SQLite and Oracle. Existing tables need a migration during a short maintenance window. See [Upgrading](docs/upgrading.md#version-300).

- **Breaking:** translations live in the database of their source model. `Translatable::$DBGroup` is removed, and a config that still declares it raises `InvalidTranslation` (`removedStorageGroup`). `CreateTranslationsTable` creates the table without `db_connection`, and the new `RemoveTranslationConnection` migration drops the column from a 2.x table and recreates the identity and dataset keys without it. It refuses a table that holds rows of more than one source connection. Package keys are named after the prefixed table. SQL filters, `localizedValue()`, `putBatch()`, `deleteBatch()` and shared `withTranslations()` transactions now work for models on every connection.
- **Breaking:** `TranslationService` receives a `TranslationRepositoryResolverInterface`, whose default `TranslationRepositoryResolver` creates one repository per source connection. `fetchBatch()` and `fetchAllLocales()` no longer receive the connection name, `TranslationModel` takes the connection as its first constructor argument, and `Translation` has no `db_connection` property.
- New `translatable:migrate` command applies the package migrations on the connection of each supplied model, with the migration history kept in that database. New `translatable:check-storage` reports each connection that misses a package migration. A MySQL read or write without the table raises `StorageFailure` naming the table, the database and the command. The package migration now runs on the connection of its migration runner. The command reconciles the migration history with the physical table, including a 2.x history that `spark migrate -g` recorded in the default database, migrates distinct CI4 connections that share a logical name separately, and fails when CI4's migration lock leaves migrations pending.
- The package migrations support PostgreSQL, SQL Server, SQLite and Oracle in addition to MySQL, for fresh installations, upgrades of 2.x application-managed tables and rollbacks. Every schema change checks its result, so a rejected statement with `DBDebug` disabled fails the migration.
- The repository resolver rebuilds a connection's repository when its table prefix changes, and a MySQL write to a missing table raises the same `storageTableMissing` diagnostic as a read.

## 2.1.0

This minor release reports which missing and stale translations the application actually reads, so translations can be queued only for requested content. The translation table schema is unchanged. See [Upgrading](docs/upgrading.md#version-210).

- New `translation.requested` event with a `TranslationsRequested` payload. It lists the fields and locales whose translation a read needed but found missing or stale, once per request or Spark command, so an application can queue translations only for content that is actually requested. Each `RequestedTranslation` carries the source reference, status, source locale, source hash and stale row version for a guarded write. Entries are collected only while a listener is registered. `coverage()`, source-locale reads, empty originals, stale rows without a version token, reads inside a listener and `localizedValue()` SQL are not recorded, and a later current read withdraws a pending entry. The end-of-request flush sends every collector's entries without resolving a service, so it works without CI4 service discovery. Long-running workers call `TranslationService::flushRequestedTranslations()`, and the new `requestedTranslationsLimit` setting (1000) sends a full collection early. See [Requested translations](docs/events.md#requested-translations).

## 2.0.0

This major release simplifies the SQL behind `localizedValue()` and replaces the JSON-based source fingerprint with a plain byte format. Stored translations keep their schema, but every installation must upgrade its stored source hashes after deploying, and models with `sourceLocaleField` must store canonical locale tags. See [Upgrading](docs/upgrading.md#version-200).

- **Breaking:** source fingerprints use the v2 format, a SHA-256 over `v2`, NUL, the canonical source locale, NUL and a null marker followed by the raw UTF-8 text, instead of a JSON tuple. The `fallback` SQL in `localizedValue()` no longer needs `JSON_QUOTE`, `TO_JSON`, `STRING_ESCAPE` or the U+2028 and U+2029 replacements. Stored 1.x hashes no longer match, so run the new `translatable:upgrade-hashes` command, or `TranslationService::upgradeSourceHashes()`, after deploying. It upgrades only rows whose v1 hash matches the current original, so stale translations stay stale. The command accepts model class names and resolves them through a registered source factory. Each page of updates runs in a storage transaction and reads only translation metadata. Custom repositories implement the new optional `SourceHashUpgradeRepositoryInterface` to support it.
- **Breaking:** `localizedValue()` no longer converts or collates the original by default. It was wrapped in `CONVERT(... USING utf8mb4) COLLATE utf8mb4_unicode_ci` on MySQL, `COLLATE "default"` on Postgre and `COLLATE DATABASE_DEFAULT` on SQL Server. Pass `convertOriginal: true` for a source column whose character set or collation differs from the translation column. The option also applies when the requested locale is a fixed source language. `LocalizedValueRepositoryInterface::localizedValue()` receives the new `bool $convertOriginal` parameter.
- **Breaking:** a `sourceLocaleField` column must store canonical locale tags such as `de-CH`. `localizedValue()` compares the column directly instead of wrapping it in `LOWER(REPLACE(...))` with a MySQL `ASCII` conversion or a Postgre or SQL Server collation. The `fallback` policy hashes the row's own language instead of comparing it with the stored `source_locale`. A read or write of a row with another spelling raises `InvalidTranslation` with the new `nonCanonicalSourceLocale` message. See [Upgrading](docs/upgrading.md#version-200) for normalizing existing rows.
- `localizedValue()` with a per-record source language no longer repeats the requested-locale check inside its `COALESCE`. The outer `CASE` already returns the original for a row in the requested locale, so only fallback locales keep their own skip. Results are unchanged.

## 1.2.1

This patch release lets static analysis read the package migration without connecting to the translation database. The translation table schema is unchanged. See [Upgrading](docs/upgrading.md#version-121).

- The package migration now declares a non-null `$DBGroup` default, which its constructor still replaces with the configured group. phpstan-codeigniter schema discovery now skips it instead of opening the configured database, so a cold analysis works without a reachable database. Migrations and rollbacks still run on `Translatable::$DBGroup` or the default group. Closes #34.
- Development: the test suite reads its database settings from the CI4 `tests` group (`database.tests.*`) instead of its own `TRANSLATABLE_*` variables. See [Verification](docs/verification.md).

## 1.2.0

This release adds batched removal of selected translation fields and validates every batch ID before the first write. The translation table schema is unchanged. See [Upgrading](docs/upgrading.md#version-120).

- `TranslationService::deleteBatch()` removes selected fields of many records in one locale and one transaction, through the new `BatchTranslationDeletionRepositoryInterface`. Other fields and locales are preserved, and absent fields are skipped. A row changed after its read is never removed, and optional version guards report the conflicting record and field. Statements are bounded to 200 fields. `translation.deleted` fires once per removed field after commit. Closes #30.
- `putBatch()` validates every source ID, including the driver's integer range, before the first chunk runs. An invalid ID now raises `BatchTranslationFailed` with that ID instead of a plain `InvalidTranslation`.

## 1.1.0

This release adds nullable source fields, localized SQL values and batch writes, and extends create-only writes to every supported database driver. The translation table schema is unchanged. See [Upgrading](docs/upgrading.md#version-110).

- Models can opt into translating optional columns with `nullableSourceFields`. The original stays null and later edits to the source text trigger the existing freshness checks. The default write policy is unchanged.
- A write for a `NULL` original outside `nullableSourceFields` now raises `InvalidTranslation` with the `nullSource` message before any source fingerprint comparison.
- `TranslationService::localizedValue()` returns a `RawSql` display value for projections, predicates and ordering through the new `LocalizedValueRepositoryInterface`. The default repository builds a portable expression for every filter driver with `use_stale`, and for MySQLi, Postgre and SQLSRV with `fallback`. Each candidate locale is a single-row lookup on the typed identity index.
- `TranslationService::putBatch()` writes one locale for many records of a model in one transaction with per-field source and version guards, through the new `BatchTranslationRepositoryInterface`. A failed record raises `BatchTranslationFailed` with its ID and fields. The default repository supports unguarded fields on every filter driver, version guards on every driver except OCI8, and create-only guards on every filter driver. Events report `Upserted`, `Created` and `Updated` per guard type.
- `putIfMissing()` now works on SQLSRV and OCI8, like create-only `putBatch()` guards. Without a CI4 duplicate-key no-op, the default repository looks up the identity key first and inserts only a missing row. A concurrent insert of the same identity raises `StorageFailure`.

## 1.0.0

The first stable release of CodeIgniter 4 Translatable stores application-supplied translations for many models in one shared table. Original content stays in the source records.

### Models and source identity

- **Opt-in model declarations** use `#[Translatable]` to choose fields, an optional stable entity key, and a fixed or per-record source language. Applications can also configure a default source language.
- **Model and entity traits** bind ordinary finds and paginated results automatically through CI4 callbacks. Original attribute access, casts and dirty tracking retain their native behavior.
- **Stable source references** combine the logical connection, entity key and primary key. Models in different databases can use the same table name and record ID. The model attribute supports aliases, custom connection factories and explicit verification scopes such as tenant predicates.

### Localized reads and coverage

- **Exact and fallback reads** use `getTranslation()`, `translated()` and `toLocalizedArray()`. Localized reads try the requested locale, the configured fallbacks and then the original. An intentionally empty stored value stops fallback.
- **Locale selection** accepts an explicit locale, a package default or CI4's request locale, with the application default used in CLI. Locale tags are normalized and can be restricted to an application allowlist.
- **Deferred batch loading** groups translations by the selected records and the locales actually needed. Original-only reads issue zero translation queries. Subsequent reads of the same dataset reuse translated values and cached misses.
- **Explicit datasets** localize arrays, Builder results and selections from multiple models with `dataset()` or `datasetFrom()`. Use `attach()` for explicit entity binding and `preload()`, `invalidate()` or `refresh()` to control dataset reads.
- **Freshness and coverage** track source changes per field. Older translations remain available for inspection and can be skipped or shown by policy. `translationCoverage()` reports `current`, `stale`, `missing` or `source` for the exact locale and identifies the language used for display.

### Editing, validation and cleanup

- **Service writes and exports** use `put()` or atomic `putMany()` for manual edits and imports. `find()` and `listTranslations()` expose stored values and metadata, including stale rows.
- **Entity editing** uses `saveLocalized()` to save changed translatable fields to the selected locale. `withTranslations()` submits fields for multiple locales alongside one native source `insert()`, `update()` or `save()`.
- **Validation** checks declared fields, allowed locales, UTF-8 and the configured value size. Reuse CI4 model rules or supply translation-specific rules and per-locale overrides. Partial submissions validate the fields supplied.
- **Guarded writes** use source fingerprints to detect edits to the original, `putIfMissing()` to preserve an existing translation and version-checked `put()` to detect concurrent edits to the translation itself.
- **Transaction support** keeps multi-field updates atomic. Source and translation writes can commit together or join an application-owned transaction on a shared connection. With separate connections, a model write commits the source before the translation batch.
- **Targeted cleanup** deletes a field, a locale or all translations for one source record. Soft deletes retain translations for restoration. After permanently deleting a source, applications can explicitly purge its translations with `deleteAll()`.

### Storage and query filters

- **Configurable storage** uses the app's default database group or a dedicated connection, with a configurable table name and CI4 prefix support. Separate indexed columns support integer and text primary keys, including UUIDs and text IDs with leading zeros.
- **Exact and LIKE filters** use `whereTranslation()` and `likeTranslation()`. Use `whereHasTranslation()` and `whereMissingTranslation()` to filter by the presence of a stored field in an exact locale. Existing query conditions, sorting and pagination still apply to the selected originals.
- **Indexed comparisons** match source IDs directly against the corresponding translation column on a shared CI4 connection. Presence and text filters cover stored rows, including stale rows. Localized reads apply the display policy separately.
- **Spark diagnostics** use `translatable:check-definitions` to catch conflicting source identities and `translatable:check-ids` in development to verify compatible column types, collations and lookup indexes.

### CI4 integration and extension

- **Configuration and discovery** use CI4 services, application config overrides, Registrars and the native config cache. Package errors use CI4 language files and typed exceptions.
- **Post-commit notifications** expose the typed `translation.saved` and `translation.deleted` events to CI4 listeners. A multi-field or multi-locale save sends one event after commit when the package manages the transaction.
- **Replaceable repositories** provide one storage contract with optional capabilities for SQL filters, shared transactions, guarded writes and commit notifications.

### Installation and compatibility

```sh
composer require maniaba/codeigniter4-translatable
```

Requires PHP 8.3+ and CodeIgniter 4.7.7+ within the 4.x series. CI covers PHP 8.3 through 8.5. The bundled migration targets MySQL 8.0.17+ with InnoDB and `utf8mb4`. The indexed filter suite also covers application-managed schemas on SQLite, PostgreSQL, SQL Server and Oracle. The Oracle fixture requires nonempty translations.

[Installation and migration](docs/installation.md) · [Quick start](docs/quick-start.md) · [API reference](docs/reference.md) · [Verification](docs/verification.md) · [Upgrading from development builds](docs/upgrading.md)
