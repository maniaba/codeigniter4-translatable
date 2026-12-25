# Changelog

## 1.0.0

First stable release of CodeIgniter 4 Translatable.

- Register translatable fields on CI4 models and keep translations from multiple source databases in one shared storage table.
- Read localized entities and arrays with deferred batching, explicit fallback chains and detection of translations whose original text has changed.
- Save translations with the public service, with single-record model writes through `withTranslations()`, or with `saveLocalized()` on an edited entity.
- Validate translated fields with CI4 rules and optional per-locale overrides. Use source fingerprints, create-only writes and version checks to protect edits.
- Filter SQL queries by translated text or by the presence of stored translations on a shared connection. Inspect exact-locale coverage and the locale used for display.
- Support integer and string primary keys with separate storage indexes and a development command that checks schema compatibility. Check registered model definitions for identity conflicts through Spark.
- Subscribe to typed CI4 save and delete events after storage commits. Custom repositories can provide the optional filter, transaction, guarded write and commit capabilities.

Requires PHP 8.3 or later and CodeIgniter 4.7.7 or later in the 4.x series. The bundled migration targets MySQL with InnoDB. See the [installation guide](docs/installation.md) and the [verified database layouts](docs/verification.md).
