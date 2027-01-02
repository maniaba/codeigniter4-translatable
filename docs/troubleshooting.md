# Troubleshooting

## The migration or service is missing

Run Spark from the CI4 application where the library is installed. Use `composer show maniaba/codeigniter4-translatable` to check that Composer loaded the package. Run `php spark translatable:check-storage` with the application's translatable models to see which connection lacks a package migration. Check the application's CI4 module discovery settings if the command, migration or service cannot be resolved.

Use `config('Translatable')` and `service('translatable')` to let CI4 select application overrides. Check the file and namespace of `app/Config/Translatable.php` and refresh any deployed config cache. See [Configuration](configuration.md).

## The translation table cannot be found

Check the resolved `table` and the `DBPrefix` of the model's database group. The table lives on the model's own connection, so run [`translatable:migrate`](installation.md#run-the-migration) with that model, for example after [adding a connection](installation.md#add-a-database-connection). `php spark migrate -g` does not switch the connection of the package migration. If the storage connection uses a driver other than MySQLi, prepare a compatible [application-managed table](database-layouts.md#application-managed-storage).

## Static analysis connects to the translation database

Versions up to 1.2.0 opened the configured storage connection when phpstan-codeigniter ran migrations for its schema, so a cold PHPStan or Rector run without a reachable database could stop with `Unable to connect to the database`. Upgrade to 1.2.1 or later. Schema discovery then skips the package migration without connecting, as described under [Run the migration](installation.md#run-the-migration).

## The entity reports that it has no translation context

`UnboundEntity` means the entity has no bound dataset. Check that the model has `#[Translatable]`, uses `UseTranslatableModelTrait` and returns an entity that uses `UseTranslatableTrait`. Confirm that the find selected the primary-key column under its actual name. If the model has its own `initialize()`, follow the [trait registration example](usage.md#models-with-a-custom-initialize).

If the entity came from a Builder query, a find with callbacks disabled, a clone or a serialized payload, [bind or refetch it](reading.md#refresh-a-dataset-or-rebind-an-entity).

## A partial selection throws IncompleteProjection

Include the real primary key, all original fields being localized and the row's source language column if the attribute declares one. For example, a model with `sourceLocaleField: 'language'` needs `select('id, title, body, language')` for a full projection of `title` and `body`. Use a raw array result for partial selections when the model casts values or the entity supplies defaults.

## A manual save fails before storing translations

Check the reference's original through its registered model and confirmed source scope. A missing or soft-deleted record, or one outside `sourceScope`, causes `SourceNotFound` during source verification. A write requires a declared field and an allowed target locale different from the original language. If the source column contains SQL `NULL`, check the canonical model's [`nullableSourceFields` declaration](writing.md#translate-a-nullable-source-field).

For `SourceRevisionConflict`, reload the original and review the revised text before resubmitting. Preserve the old fingerprint when reporting why an import item failed. A new fingerprint belongs with the newly reviewed source text.

## The displayed translation is missing, stale or blank

Use the service's `find()` to confirm the exact locale has a stored row. Check the requested locale and [configured fallback list](configuration.md#choose-requested-and-source-locales). For example, `de-CH` tries `de` only if that fallback is configured. Compare the stored `source_hash` with `sourceHashes()` for the current source when investigating a stale row. Saving an empty string produces a blank result, and deleting that row makes the value eligible for fallback.

If the translation changed after the page's dataset had already loaded it, invalidate or refresh the target locale. Refetch the original if its text or source language changed in the database. See [refreshing a dataset](reading.md#refresh-a-dataset-or-rebind-an-entity).

## An SQL filter returns unexpected records or fails

Check that the query uses the registered source table as its outer table and that a custom repository resolver returns a repository on the model's connection. Confirm which exact locale the filter uses and that the requested field is declared. Filters match stored rows, including stale rows, while display methods apply fallback and stale policies. A record can therefore match the filter and show original text in the response.

Run the [development schema check](usage.md#identifier-schema) to inspect ID column types, collations and indexes. When keys look numeric but differ by leading zeros, choose the string declaration and the matching schema. For example, `'00042'` and `'42'` are distinct string keys and have the same canonical numeric ID. Text keys preserve their case, so use the database's required binary collation for direct comparison.

## An existing development database has a different schema

See [Upgrading](upgrading.md) for the two identifier columns, updated model declarations and timestamp handling. Preserve stored values and migrate each ID using its declared type before running filters against the new schema.
