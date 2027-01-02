# API and configuration

## Settings

| Setting | Default | Effect |
| --- | --- | --- |
| `table` | `translations` | Translation table name on each source connection, before that connection's prefix. |
| `defaultLocale` | `null` | Package-specific requested locale, ahead of CI4's request locale or CLI app default. |
| `defaultSourceLocale` | `null` | Locale of original text when omitted from a model's declaration. |
| `supportedLocales` | `[]` | Optional allowlist of target locales. |
| `fallbackLocales` | `[]` | Ordered locale lists. Normalize and deduplicate entries, with a maximum of 16 entries per list and no cycles. |
| `batchSize` | `500` | Maximum number of source identities per translation query. |
| `stalePolicy` | `fallback` | Use `StalePolicyEnum::UseStale->value` in PHP or `use_stale` in `.env` to display stored translations from previous source versions. |
| `maxValueBytes` | `1048576` | Maximum translated UTF-8 bytes per field. On Oracle the package column also limits a value to 4000 bytes. |
| `requestedTranslationsLimit` | `1000` | Number of [requested translations](events.md#requested-translations) collected before `translation.requested` is sent early. Since 2.1.0. |

See [Configuration](configuration.md) for application overrides and CI4 discovery.

## Source model attribute

Import `Maniaba\Translatable\Attributes\Translatable` on the CI4 source model and declare the persisted fields. The attribute takes the following named arguments.

| Argument | Meaning |
| --- | --- |
| `fields` | List of original text column names eligible for translation. |
| `nullableSourceFields` | Distinct names from `fields` that accept translation writes when the stored original is SQL `NULL`. Defaults to `[]`. Declare on the canonical model. |
| `key` | Stable entity key. Defaults to the source table name. |
| `sourceLocale` | Fixed language of the originals. Mutually exclusive with `sourceLocaleField`. |
| `sourceLocaleField` | Persisted column holding the original language per row. |
| `primaryKeyType` | `PrimaryKeyTypeEnum::Integer` by default, or `PrimaryKeyTypeEnum::String` for textual primary keys. |
| `sourceConnection` | Stable logical identity for a [custom source connection](database-layouts.md#bind-a-custom-source). |
| `sourceFactory` | Trusted static callable that reconstructs the model on its declared source connection. Requires `sourceConnection`. |
| `sourceScope` | Trusted static callable adding predicates to source verification queries. |
| `aliasOf` | Canonical model class for a second model of the same source. Use as the sole argument on the alias. |
| `useModelValidationRules` | Reuse the canonical model's CI4 rules and messages for submitted translation fields. Defaults to `false`. |
| `validationRules` | CI4 rules keyed by translatable field. Overrides reused model rules. |
| `localeValidationRules` | CI4 rules keyed by canonicalizable target locale and field. Overrides general rules for that locale. |

## Trusted source identity

Each eligible model declares `#[Translatable(fields: [...])]`. The stored tuple is source connection, entity key and primary key. The entity key defaults to the model's table. Choose a permanent key if the table might be renamed. `primaryKeyType` defaults to `PrimaryKeyTypeEnum::Integer`, including for application-assigned keys. Use `primaryKeyType: PrimaryKeyTypeEnum::String` for text keys. Import the enum from `Maniaba\Translatable\Enums`. `EntityReference::entityId` and `Translation::$entity_id` expose the canonical ID as a string. A string key retains its case and leading zeros. Raw storage arrays expose the two nullable columns, `entity_id` and `entity_id_string`.

References created by `$service->reference($model, $id)` or emitted by `$entity->translationReference()` include the model class. The service opens a fresh CI4 model or calls its declared factory, then checks the source identity against the reference. For a stored tuple or job payload, choose the known model in application code and rebuild the reference using the ID. Keep the source connection and key stable across model renames.

Use `#[Translatable(aliasOf: ArticleModel::class)]` for a second model addressing the same table, connection, primary key and soft-delete metadata. Each other source must have a distinct connection and key pair. Run [`translatable:check-definitions`](database-layouts.md#check-registered-definitions) with all your model classes to catch conflicts across request paths.

A source model normally uses its declared CI4 database group, or the group CI4 actually selected by default. For a custom connection, set the model attribute's `sourceFactory` to a trusted static callable returning the source model with the same connection as the caller. Pair it with an explicit `sourceConnection` identifier. A switched shared connection cannot be detected from object identity alone. Source and translation storage groups may refer to different databases.

The service verifies persisted source text through a fresh native Builder with the model's table and CI4 soft-delete column. Set `sourceScope` in the attribute to a trusted static callable to add application predicates such as tenant scope. Apply source authorization in the host application, including for administrative reads and cleanup.

## Translation service

Obtain `Maniaba\Translatable\TranslationService` with `service('translatable')`. In the following table, `$reference` is a `Maniaba\Translatable\Definition\EntityReference` from the source model or a bound entity.

| Method | Return and behavior |
| --- | --- |
| `reference($model, $id)` | Canonical reference for a known model and ID. Source existence is checked by operations that read the original. |
| `sourceHashes($reference, $fields)` | Field-to-fingerprint map for the current persisted originals. |
| `sourceHash($sourceLocale, $sourceValue)` | Static method to compute the hash for a known raw source snapshot. |
| `upgradeSourceHashes($model)` | Replace the 1.x source hashes of current translations with v2 hashes. Pass a model instance or its class name to use the registered source factory. Returns the number of upgraded rows. See [Upgrading](upgrading.md#version-200). Since 2.0.0. |
| `find($reference, $locale, $field)` | Stored `Translation` or `null`. Includes stale rows. |
| `listTranslations($reference, $locale = null)` | List of rows for one locale or all locales. Includes stale rows. |
| `put($reference, $locale, $field, $value, $expectedSourceHash = null, $expectedVersion = null)` | Saved `Translation`. The optional source hash and translation version guard their respective revisions. |
| `putIfMissing($reference, $locale, $field, $value, $expectedSourceHash = null)` | Inserted translation or `null` if that exact row already exists. |
| `putBatch($model, $locale, $valuesById, $expectedSourceHashes = [], $expectedVersions = [])` | [Save multiple records](writing.md#save-multiple-records) for one model and locale. Returns saved translations keyed by canonical ID and field. Since 1.1.0. |
| `putMany($reference, $locale, $values, $expectedSourceHashes = [])` | List of saved rows for a field map in one locale. All rows are saved atomically. |
| `delete($reference, $locale, $field)` | Boolean indicating whether the stored field was removed. |
| `deleteBatch($model, $locale, $fieldsById, $expectedVersions = [])` | [Remove selected fields from many records](writing.md#remove-selected-fields-from-many-records) in one locale. Returns the removed fields keyed by canonical ID. Since 1.2.0. |
| `deleteLocale($reference, $locale)` | Number of rows removed for the specified locale. |
| `deleteAll($reference)` | Number of rows removed for the source identity across all locales. |
| `dataset($model, $rows)` | Deferred dataset for an explicit selection on one model. |
| `localizedValue($model, $field, $locale = null, $tableAlias = null, $convertOriginal = false)` | CI4 `RawSql` for the [displayed text](usage.md#query-the-displayed-value) on a supported driver. `convertOriginal` converts or collates the original like the translation column. `convertOriginal` since 2.0.0. |
| `datasetFrom($selections)` | Deferred dataset for a list of `['model' => $model, 'rows' => $rows]` selections in output order. |
| `attach($model, $entities)` | Deferred dataset bound to the supplied eligible CI4 entities. |
| `flushRequestedTranslations()` | Send the [requested translations](events.md#requested-translations) collected so far in one `translation.requested` event. Returns the number of entries sent. Since 2.1.0. |

## Model trait

`withTranslations()` returns a `Maniaba\Translatable\Models\TranslatedModelWrite` chain.

| Method | Return and behavior |
| --- | --- |
| `saveLocalized($entity, $locale = null)` | Stores dirty translatable fields for the requested locale, or delegates a source-locale edit to the native save. See [localized entity edits](writing.md#save-an-edited-entity-in-the-current-locale). |
| `withTranslations($locale, $values, $expectedSourceHashes = [])` | One-use chain for a single CI4 `insert()`, `update()` or `save()`. Can accept more locales before the write. |
| `deleteTranslation($id, $locale, $field)` | Boolean indicating whether a stored field was removed. |
| `deleteTranslations($id, $locale)` | Number of rows removed for that locale. |
| `whereTranslation($field, $value, $locale = null)` | Current model with an exact stored-text filter. |
| `likeTranslation($field, $match, $side = 'both', $locale = null)` | Current model with a stored-text LIKE filter. |
| `whereHasTranslation($field, $locale = null)` | Current model with a filter for the presence of an exact stored row. |
| `whereMissingTranslation($field, $locale = null)` | Current model with a filter for the absence of an exact stored row. |

## Entities and datasets

Use `UseTranslatableTrait` on a CI4 entity to expose `translationReference()`, `getTranslation($field, $locale = null)`, `translated($field, $locale = null)` and `toLocalizedArray($locale = null)`. See the [read-method comparison](reading.md#pick-the-right-read-method) for return values and fallback. `TranslatableEntityInterface` covers these methods and binding. Since 3.1.0, the trait also provides `storedTranslation($field, $locale = null)`. Custom implementations of the interface are free to omit this shortcut.

Import `TranslationDataset` and `TranslationCoverage` from `Maniaba\Translatable\Reading` when explicitly typing deferred results or coverage. `RequestedTranslation` in the same namespace describes an entry of the [`translation.requested` event](events.md#requested-translations). The shared `service('translatableRequests')` collects those entries for `service('translatable')`.

| Dataset method | Return and behavior |
| --- | --- |
| `getTranslation($reference, $field, $locale = null)` | Exact usable translation or `null` for a member of the dataset. |
| `stored($reference, $field, $locale = null)` | The stored `Translation` for the exact locale, current or stale, or `null`. No fallback and no requested-translation report. Reads the dataset's batch. See [Read the stored row before a write](reading.md#read-the-stored-row-before-a-write). Since 3.1.0. |
| `coverage($reference, $field, $locale = null)` | Exact translation status and display locale. Available on trait entities as `translationCoverage($field, $locale = null)`. |
| `localized($locale = null)` | Localized projection of the result supplied to `dataset()` or `datasetFrom()`. |
| `preload($locale = null)` | Loads the requested locale if necessary. |
| `invalidate($locale = null)` | Clears one cached locale, or all cached locales when omitted. |
| `refresh($locale = null)` | Rereads the specified locale, or rereads previously loaded locales when omitted. |


## Values and freshness

Locale tags support language, script, region and variant subtags. Underscores are normalized to hyphens and casing is canonicalized. Extensions, private-use tags and extlang forms are outside the supported grammar. The configured lists do not invoke language negotiation or recursively traverse other fallback lists.

`getTranslation()` uses the exact locale. `translated()` and `toLocalizedArray()` try the exact locale, then the configured fallback list, then original values. A request for the source locale uses originals immediately. An empty string is a stored translation. A missing or excluded row returns `null` from exact lookup. The original field can also be `null`. To translate an optional field before the original has text, [declare it in `nullableSourceFields`](writing.md#translate-a-nullable-source-field). Provide the source locale through `sourceLocale` or a persisted `sourceLocaleField`.

`sourceHash()` returns the hexadecimal SHA-256 of the v2 fingerprint bytes: `v2`, a NUL byte, the canonical source locale, a NUL byte, and then a NUL byte for SQL `NULL` or the byte `0x01` followed by the exact raw UTF-8 source text. Null and an empty string therefore differ, and quotes, line breaks and Unicode characters are hashed without an encoding step. Hashes written by 1.x use the JSON-based v1 format. [Upgrade them](upgrading.md#version-200) with `translatable:upgrade-hashes`. A source change stales only the rows whose field text or source language changed. A write checks the persisted source before upserting. A concurrent source change after this check can leave a detectable stale row, especially when storage and source are on different connections. When two writes match the same source revision, the last successful translation write wins.

The package joins an existing storage transaction on the same CI4 connection. Its owner commits or rolls back. A package-owned transaction covers the entire `putMany()` operation. Source updates across different connections have their own transaction boundary.

On a persisted `Translation` entity, `created_at` and `updated_at` use CI4's standard `$dates` handling. The repository writes timestamps in the application's timezone with microsecond precision. An upsert preserves `created_at` and refreshes `updated_at`. Use `toRawArray()` for the original database timestamp strings.

## Storage extension

Implement `Maniaba\Translatable\Contracts\TranslationRepositoryResolverInterface` to change persistence or inject a test store. The service calls `forConnection($db)` with the source model's CI4 connection and uses the returned `TranslationRepositoryInterface` for that model. The default `TranslationRepositoryResolver` creates one SQL repository per connection on its translation table. Since 3.0.0.

The service performs locale, identity, field and source validation. A repository implements `fetchBatch()`, `find()`, `listTranslations()`, `upsertMany()` and `delete()` for the rows of one connection. A batch fetch receives one entity key and locale, the IDs and fields, and the required `PrimaryKeyTypeEnum`. IDs arrive as canonical strings for both types. For example, a string ID of `'00042'` retains its leading zeros. `upsertMany()` must persist the prepared batch atomically, including batches with multiple locales. A field-specific delete must also specify the locale.

Custom repositories receive prepared `Translation` entities populated with the same ID columns as persisted entities. Use `$translation->entity_id` for the canonical ID or `toRawArray()` for the separate numeric and string storage columns.

The built-in repository implements these optional capabilities. Custom implementations can choose which to provide.

| Interface | Capability |
| --- | --- |
| `LocalizedValueRepositoryInterface` | SQL display values with the registered source, field, ordered locale list, source language, staleness policy, optional outer alias and the `convertOriginal` flag. The default repository supports every filter driver with `use_stale`, and MySQLi, Postgre and SQLSRV with `fallback`. |
| `TranslationFilterRepositoryInterface` | Model SQL filters and `translatable:check-ids`. The service supplies validated `Maniaba\Translatable\Definition\TranslationFilterSource` metadata with the native connection, logical identity, source table and key type. |
| `ConnectionAwareTranslationRepositoryInterface` | Join the source transaction in `withTranslations()`, batch writes and SQL filters. Report the connection only when translation writes participate in transactions on the exact supplied CI4 instance. A repository that stores translations on another connection commits the original first. |
| `BatchTranslationRepositoryInterface` | Extends `ConnectionAwareTranslationRepositoryInterface`. Within the service transaction, `writeBatch()` receives a chunk of prepared translations and version guards keyed by canonical ID and field. Enforce guards in the write and return every saved translation by the same keys, or throw on failure. |
| `BatchTranslationDeletionRepositoryInterface` | Extends `ConnectionAwareTranslationRepositoryInterface`. Within the service transaction, `deleteBatch()` receives a chunk of source references, one locale, the fields to remove and the version guards keyed by canonical ID. It returns the removed fields. It never removes a row that changed after its read, and it raises `BatchTranslationFailed` for a guard conflict. |
| `GuardedTranslationRepositoryInterface` | `putIfMissing()` and version-checked `put()`. Persist a fresh opaque `version` on every successful write so older edits can detect changes. |
| `ValueLimitedTranslationRepositoryInterface` | `valueByteLimit()` returns the largest value in bytes that the store holds, or `null` when only `maxValueBytes` applies. The service rejects a longer value before writing the original. The built-in repository returns 4000 on Oracle. Since 3.0.1. |
| `SourceHashUpgradeRepositoryInterface` | `upgradeSourceHashes()`, since 2.0.0. `fetchAllLocales()` reads the row ID, typed source ID, field name, source hash and version for each matching translation across all locales without loading its text, and `replaceSourceHashes()` replaces the hash of each row whose `version` is unchanged, without changing its version or value. |
| `CommitAwareTranslationRepositoryInterface` | Dispatch [translation events](events.md) once the store confirms its write committed. |

## Exceptions

Package exceptions extend `TranslationException` and use CI4 language files for their message text. Handle exceptions by type so the behavior remains the same in different application languages.

| Exception | Meaning |
| --- | --- |
| `InvalidDefinition` | Source model is unregistered, ambiguous or declared with incompatible metadata. |
| `InvalidTranslation` | Invalid configuration, reference, locale, field or value, or an unsupported filter connection. |
| `TranslationValidationFailed` | A configured CI4 rule rejected submitted translation values. Includes the target locale and field errors. |
| `SourceNotFound` | Source verification found no eligible original. |
| `SourceRevisionConflict` | A supplied source fingerprint differs from the current original. |
| `TranslationVersionConflict` | The version supplied on a guarded edit differs from the saved version, or the translation was removed. |
| `StorageFailure` | Failure reported by translation persistence. |
| `IncompleteProjection` | A source key, field or language column needed for localization is absent. |
| `UnboundEntity` | An entity was accessed without a bound translation dataset. |

See [Troubleshooting](troubleshooting.md) for common causes and fixes.
