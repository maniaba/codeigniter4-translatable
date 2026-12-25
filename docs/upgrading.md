# Upgrading

## Storage settings and supported versions

The initial schema is intended for the package's first release. Choose the translation connection group, table name and prefix before running the migration. Preserve registered source connection identifiers and entity keys across application refactors. If they must change, migrate the stored identities explicitly before serving translations through the new keys.

The minimum installable CI4 baseline is 4.7.7. Composer excluded the blueprint's proposed 4.6.0 baseline because of published advisories.

## Migrate older development declarations

Move source declarations from `Config\Translatable::$entities` and entity attributes to `#[Translatable]` on the source model. Keep the original `key` and `sourceConnection` values. Recreate service references from the model with `reference($model, $id)` so they carry the model class. Existing translation rows keep their identities.

## Convert stored primary keys

The unreleased initial migration now creates a numeric `entity_id` and a text `entity_id_string`. Use the current migration for a clean installation. For an existing development table, preserve the translations before changing the schema and use each source model's declared key type when transferring its rows. A text key like `00042` belongs in `entity_id_string` and retains its leading zeros. Keep the inactive column `NULL`. Review the [identifier schema](usage.md#identifier-schema) before using translation filters.

In model attributes and explicit `EntityReference` construction, replace `primaryKeyType: 'string'` with `primaryKeyType: PrimaryKeyTypeEnum::String` and `primaryKeyType: 'integer'` with `primaryKeyType: PrimaryKeyTypeEnum::Integer`. Applications reading `EntityReference::$primaryKeyType` now receive the enum and can use `->value` for its string representation.

Update imports and type hints for the public enums to `PrimaryKeyTypeEnum` and `StalePolicyEnum` in `Maniaba\Translatable\Enums`.

## Update translation filter calls

Move the locale from the first to the last argument in positional calls to `whereTranslation()` and `likeTranslation()`. For example, use `whereTranslation('title', 'Anleitung', locale: 'de')` or `likeTranslation('title', 'Anleitung', 'after', locale: 'de')`. Omit the locale to use the locale resolved by the package.

Run the development schema check after updating models that filter by translated text. The source and storage must share a CI4 connection for SQL filters. If the app uses dedicated translation storage, the service can still localize previously selected results.

## Add translation versions to an existing development table

The unreleased initial migration now adds a non-null `version` column to the translation table for guarded edits. For an existing development database, preserve your rows, add a 32-character ASCII column with exact comparison on the translation table and populate it with opaque version tokens before upgrading the application. New writes replace those tokens. Clean installations get the column from the package migration.

## Update a custom translation repository

Add `PrimaryKeyTypeEnum $primaryKeyType = PrimaryKeyTypeEnum::Integer` as the sixth parameter of your `fetchBatch()` method. Use the supplied type to interpret the IDs passed by a dataset. Implement the [optional repository interfaces](reference.md#storage-extension) for SQL filters and schema checks, shared transactions or guarded writes as needed.

## Convert timestamps from earlier development builds

Earlier development builds wrote translation timestamps in UTC. If you keep those rows in an application that uses another timezone, convert their `created_at` and `updated_at` values to the application's timezone before mixing them with new writes.
