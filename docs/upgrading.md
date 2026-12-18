# Upgrading

The initial schema is intended for the package's first release. Choose the translation connection group, table name and prefix before running the migration. Preserve registered source connection identifiers and entity keys across application refactors. If they must change, migrate the stored identities explicitly before serving translations through the new keys.

The minimum installable CI4 baseline is 4.7.7. Composer excluded the blueprint's proposed 4.6.0 baseline because of published advisories.

Move source declarations from `Config\Translatable::$entities` and entity attributes to `#[Translatable]` on the source model. Keep the original `key` and `sourceConnection` values. Recreate service references from the model with `reference($model, $id)` so they carry the model class. Existing translation rows keep their identities.
