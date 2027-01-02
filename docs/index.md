# CodeIgniter 4 Translatable

Translatable stores translations of fields such as an article title, product description or editorial note. An editor, importer or application supplies the translated text through `service('translatable')`. The original values stay in their CodeIgniter models. CI4 language files and `lang()` handle interface messages such as menu labels and validation errors.

## From an original record to localized output

1. Declare which fields to translate and where the source locale comes from using `#[Translatable]` on the source model.
2. Build a reference from the model and its primary key, then store the text with `put()` or `putMany()`.
3. Load the original records with ordinary CI4 queries. Access a localized field or projection when rendering the response.

Each translation row belongs to one source connection, record type, record ID, locale and field. A single storage table can therefore hold translations for records in several databases, even when their tables and IDs overlap.

The first localized lookup for a locale loads the relevant stored translations in batches. Repeated reads share the same dataset snapshot. A source fingerprint lets the package detect when an original field has changed and apply the configured stale policy.

## Find the right guide

| Task | Guide |
| --- | --- |
| Configure storage and run the migration | [Installation](installation.md) |
| Translate and display a complete article | [Quick start](quick-start.md) |
| Set default locales, fallback order and batch size | [Configuration](configuration.md) |
| Add the entity and model traits or filter a query | [Models and filters](usage.md) |
| Localize arrays, partial projections and paginated results | [Localizing results](reading.md) |
| Edit, import, export or clean up stored translations | [Editing and importing](writing.md) |
| Work with multiple database groups, UUIDs or tenant-scoped models | [Database layouts](database-layouts.md) |
| Look up service methods, return types and exceptions | [Package API](reference.md) |
| Diagnose migration, locale, binding or filter problems | [Troubleshooting](troubleshooting.md) |

Translatable is a standalone CI4 library. Manual translation workflows require the application, its source models and a translation table in each database that holds them.
