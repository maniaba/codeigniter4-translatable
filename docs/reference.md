# API and configuration

| Setting | Default | Effect |
| --- | --- | --- |
| `DBGroup` | `null` | CI4 storage group, defaulting to the app's database `defaultGroup`. |
| `table` | `translations` | Storage table name before the connection prefix. |
| `defaultLocale` | `null` | Package-specific requested locale, ahead of CI4's request locale or CLI app default. |
| `defaultSourceLocale` | `null` | Locale of original text when omitted from a model's declaration. |
| `supportedLocales` | `[]` | Optional allowlist of target locales. |
| `fallbackLocales` | `[]` | Ordered locale lists. Normalize and deduplicate entries, with a maximum of 16 entries per list and no cycles. |
| `batchSize` | `500` | Maximum number of source identities per translation query. |
| `stalePolicy` | `fallback` | Use `StalePolicyEnum::UseStale->value` in PHP or `use_stale` in `.env` to display stored translations from previous source versions. |
| `maxValueBytes` | `1048576` | Maximum translated UTF-8 bytes per field. |

## Trusted source identity

Each eligible model declares `#[Translatable(fields: [...])]`. The stored tuple is source connection, entity key and primary key. The entity key defaults to the model's table. Choose a permanent key if the table might be renamed. `primaryKeyType` defaults to `PrimaryKeyTypeEnum::Integer`, including for application-assigned keys. Use `primaryKeyType: PrimaryKeyTypeEnum::String` for text keys. Import the enum from `Maniaba\Translatable\Enums`. `EntityReference::entityId` and `Translation::$entity_id` expose the canonical ID as a string. A string key retains its case and leading zeros. Raw storage arrays expose the two nullable columns, `entity_id` and `entity_id_string`.

References created by `$service->reference($model, $id)` or emitted by `$entity->translationReference()` include the model class. The service opens a fresh CI4 model or calls its declared factory, then checks the source identity against the reference. For a stored tuple or job payload, choose the known model in application code and rebuild the reference using the ID. Keep the source connection and key stable across model renames.

Use `#[Translatable(aliasOf: ArticleModel::class)]` for a second model addressing the same table, connection, primary key and soft-delete metadata. Each other source must have a distinct connection and key pair. Conflicts between attributed models are detected when both are used by the same service instance.

A source model normally uses its declared CI4 database group, or the group CI4 actually selected by default. For a custom connection, set the model attribute's `sourceFactory` to a trusted static callable returning the source model with the same connection as the caller. Pair it with an explicit `sourceConnection` identifier. A switched shared connection cannot be detected from object identity alone. Source and translation storage groups may refer to different databases.

The service verifies persisted source text through a fresh native Builder with the model's table and CI4 soft-delete column. Set `sourceScope` in the attribute to a trusted static callable to add application predicates such as tenant scope. Apply source authorization in the host application, including for administrative reads and cleanup.


## Values and freshness

Locale tags support language, script, region and variant subtags. Underscores are normalized to hyphens and casing is canonicalized. Extensions, private-use tags and extlang forms are outside the supported grammar. The configured lists do not invoke language negotiation or recursively traverse other fallback lists.

`getTranslation()` uses the exact locale. `translated()` and `toLocalizedArray()` try the exact locale, then the configured fallback list, then original values. A request for the source locale uses originals immediately. An empty string is a stored translation. A missing or excluded row returns `null` from exact lookup. The original field can also be `null`. Creating a translation requires present, non-null source text. Provide the source locale through `sourceLocale` or a persisted `sourceLocaleField`.

`sourceHash()` hashes a JSON tuple of the fingerprint version `v1`, the canonical source locale and the exact raw source text. A source change stales only the rows whose field text or source language changed. A write checks the persisted source before upserting. A concurrent source change after this check can leave a detectable stale row, especially when storage and source are on different connections. When two writes match the same source revision, the last successful translation write wins.

The package joins an existing storage transaction on the same CI4 connection. Its owner commits or rolls back. A package-owned transaction covers the entire `putMany()` operation. Source updates across different connections have their own transaction boundary.

On a persisted `Translation` entity, `created_at` and `updated_at` use CI4's standard `$dates` handling. The repository writes timestamps in the application's timezone with microsecond precision. An upsert preserves `created_at` and refreshes `updated_at`. Use `toRawArray()` for the original database timestamp strings.

Custom repositories receive prepared `Translation` entities populated with the same ID columns as persisted entities. Use `$translation->entity_id` for the canonical ID or `toRawArray()` for the separate numeric and string storage columns.

## Exceptions

`InvalidDefinition` and `InvalidTranslation` cover configuration, references, fields, locales and values. `SourceNotFound` signals a missing or out-of-scope original. `SourceRevisionConflict` signals an expected hash mismatch. `StorageFailure` reports a translation database error. `IncompleteProjection` signals missing source columns and `UnboundEntity` signals missing process-local binding. Exceptions share the `TranslationException` base.
