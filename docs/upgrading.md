# Upgrading

The initial schema is intended for the package's first release. Choose the translation connection group, table name and prefix before running the migration. Preserve registered source connection identifiers and entity keys across application refactors. If they must change, migrate the stored identities explicitly before serving translations through the new keys.

The minimum installable CI4 baseline is 4.7.7. Composer excluded the blueprint's proposed 4.6.0 baseline because of published advisories.

Move source declarations from `Config\Translatable::$entities` and entity attributes to `#[Translatable]` on the source model. Keep the original `key` and `sourceConnection` values. Recreate service references from the model with `reference($model, $id)` so they carry the model class. Existing translation rows keep their identities.

The unreleased initial migration now creates a numeric `entity_id` and a text `entity_id_string`. Use the current migration for a clean installation. For an existing development table, preserve the translations before changing the schema and use each source model's declared key type when transferring its rows. A text key like `00042` belongs in `entity_id_string` and retains its leading zeros. Keep the inactive column `NULL`. Review the [identifier schema](usage.md#identifier-schema) before using translation filters.

In model attributes and explicit `EntityReference` construction, replace `primaryKeyType: 'string'` with `primaryKeyType: PrimaryKeyTypeEnum::String` and `primaryKeyType: 'integer'` with `primaryKeyType: PrimaryKeyTypeEnum::Integer`. Applications reading `EntityReference::$primaryKeyType` now receive the enum and can use `->value` for its string representation.

Update imports and type hints for the public enums to `PrimaryKeyTypeEnum` and `StalePolicyEnum` in `Maniaba\Translatable\Enums`.

Move the locale from the first to the last argument in positional calls to `whereTranslation()` and `likeTranslation()`. For example, use `whereTranslation('title', 'Anleitung', locale: 'de')` or `likeTranslation('title', 'Anleitung', 'after', locale: 'de')`. Omit the locale to use the locale resolved by the package.

Earlier development builds wrote translation timestamps in UTC. If you keep those rows in an application that uses another timezone, convert their `created_at` and `updated_at` values to the application's timezone before mixing them with new writes.
