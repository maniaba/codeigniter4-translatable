# API and configuration

| Setting | Default | Effect |
| --- | --- | --- |
| `DBGroup` | `null` | CI4 storage group, defaulting to the app's database `defaultGroup`. |
| `table` | `translations` | Storage table name before the connection prefix. |
| `entities` | `[]` | Trusted model bindings. Registrars can contribute a list of declarations, each with a `model` key. |
| `defaultLocale` | `null` | Package-specific requested locale, ahead of CI4's request locale or CLI app default. |
| `defaultSourceLocale` | `null` | Locale of original text when omitted from a model's declaration. |
| `supportedLocales` | `[]` | Optional allowlist of target locales. |
| `fallbackLocales` | `[]` | Ordered locale lists. Normalize and deduplicate entries, with a maximum of 16 entries per list and no cycles. |
| `batchSize` | `500` | Maximum number of source identities per translation query. |
| `stalePolicy` | `fallback` | Use `use_stale` to display stored translations from previous source versions. |
| `maxValueBytes` | `1048576` | Maximum translated UTF-8 bytes per field. |

## Trusted source identity

The registered tuple is source connection, entity key, and primary key. The entity key defaults to the model's table. Choose a permanent key if the table might be renamed. Use `primaryKeyType` to declare `integer` or `string`. By default, auto-increment models use integer canonicalization. A string key retains its case and leading zeros. Composite keys are unsupported. Use `aliasOf` for a second model that addresses the same registered table on the same connection and uses the same primary key and soft-delete metadata.

A source model normally uses its declared CI4 database group, or the group CI4 actually selected by default. For a custom connection, register a trusted `sourceFactory` that returns the registered model using the same connection as the caller. Pair it with an explicit `sourceConnection` logical identifier. A switched shared connection cannot be detected from object identity alone. Use a distinct trusted registration for each independent logical source. Source and translation storage groups may refer to different databases.

The service checks persisted source text through a fresh native Builder with the registered table and CI4 soft-delete column. Register a trusted static `sourceScope` callable to apply application predicates such as tenant scope. Supply a class and method as config scalars. Apply source authorization in the host application, including for administrative reads and cleanup. Stored translations are scoped to the registered identity.

## Values and freshness

Locale tags support language, script, region and variant subtags. Underscores are normalized to hyphens and casing is canonicalized. Extensions, private-use tags and extlang forms are outside the supported grammar. The configured lists do not invoke language negotiation or recursively traverse other fallback lists.

`getTranslation()` uses the exact locale. `translated()` and `toLocalizedArray()` try the exact locale, then the configured fallback list, then original values. A request for the source locale uses originals immediately. An empty string is a stored translation. A missing or excluded row returns `null` from exact lookup. The original field can also be `null`. Creating a translation requires present, non-null source text. Provide the source locale through `sourceLocale` or a persisted `sourceLocaleField`.

`sourceHash()` hashes a JSON tuple of the fingerprint version `v1`, the canonical source locale and the exact raw source text. A source change stales only the rows whose field text or source language changed. A write checks the persisted source before upserting. A concurrent source change after this check can leave a detectable stale row, especially when storage and source are on different connections. When two writes match the same source revision, the last successful translation write wins.

The package joins an existing storage transaction on the same CI4 connection. Its owner commits or rolls back. A package-owned transaction covers the entire `putMany()` operation. Source updates across different connections have their own transaction boundary.

## Exceptions

`InvalidDefinition` and `InvalidTranslation` cover configuration, references, fields, locales and values. `SourceNotFound` signals a missing or out-of-scope original. `SourceRevisionConflict` signals an expected hash mismatch. `StorageFailure` reports a translation database error. `IncompleteProjection` signals missing source columns and `UnboundEntity` signals missing process-local binding. Exceptions share the `TranslationException` base.
