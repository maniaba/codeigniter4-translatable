# Editing and importing translations

The application supplies the translated text. A manual editor, a file importer and a background job use the same service and validation rules. Select the source model from application code, authorize the record and action, then build the reference with its primary key.

## Add or update a translation

Use `put()` for one field. Use `putMany()` to save a field map in one locale as a unit.

```php
$translations = service('translatable');
$reference = $translations->reference(model(ArticleModel::class), $id);

$translations->put($reference, 'de', 'title', 'Ein neuer Artikel');

$stored = $translations->putMany($reference, 'fr', [
    'title' => 'Un nouvel article',
    'body' => 'Le contenu de l’article.',
]);
```

Each field must be declared on the model and backed by a persisted text column. By default, writes require a non-null original. The locale must be accepted by the package and differ from the source locale. The translated value must be UTF-8 and fit within `maxValueBytes`. Use an empty string when a translation should intentionally display as blank. To make the field fall back, delete its stored translation.

Submitting the same identity, locale and field updates the existing row. Unmentioned fields and locales keep their values. The returned `Translation` or list of translations includes the source language and fingerprint recorded for each submitted field.

## Translate a nullable source field

An article can have a title in its original language while its optional body is still SQL `NULL`. To let an editor supply an English body first, declare the optional column on the canonical model.

```php
#[Translatable(
    fields: ['title', 'body'],
    sourceLocale: 'bs',
    nullableSourceFields: ['body'],
)]
class ArticleModel extends Model
{
    // Existing model configuration.
}
```

`put()`, `putIfMissing()`, `putMany()`, `withTranslations()` and `saveLocalized()` can now store translated text for `body` while the original stays null. The original record must exist and pass the source scope checks. For `saveLocalized()`, select the column even when its value is null. After a successful edit the entity retains its null original.

The fingerprint distinguishes null from an empty string. When the author supplies original text, the earlier translation becomes stale. The default read policy then displays the new original until a translator reviews the change. Deleting a translation while the original is still null restores the usual fallback behavior, which can return null.

## Validate translated fields

Configure translation rules on the source model's attribute. You can reuse its CI4 model rules, supply general rules for translated fields and override individual fields per target locale.

```php
#[Translatable(
    fields: ['title', 'body'],
    sourceLocale: 'bs',
    useModelValidationRules: true,
    validationRules: ['title' => 'required|max_length[120]'],
    localeValidationRules: ['de-CH' => ['title' => 'required|max_length[100]']],
)]
class ArticleModel extends \CodeIgniter\Model
{
    // Existing model configuration and rules.
}
```

The locale rule replaces the general rule for that field, and a general rule replaces the reused model rule. Reusing model rules is opt-in. CI4 validates only submitted fields against the values submitted for their locale. For example, an update to `body` can omit a required `title`. Rules comparing multiple values see that locale's submitted values. A uniqueness rule for an original-table column still queries its declared table.

`put()`, `putMany()`, `withTranslations()` and `saveLocalized()` apply these rules to translation writes. If a submission fails, catch `TranslationValidationFailed` and read its `locale` and field-keyed `errors`. A chained original write starts after all submitted translations pass validation. A save in the source locale still uses the source model's native validation.

## Save an edited entity in the current locale

Use `saveLocalized()` on a model with `UseTranslatableModelTrait` when an editor assigns text directly to an entity that uses `UseTranslatableTrait`.

```php
$model = model(ArticleModel::class);
$article = $model->find($id);
$article->body = 'Changed body text';

$model->saveLocalized($article);
```

If the source is Bosnian and CI4 resolved the web request to English, the new body is saved as the `en` translation when `defaultLocale` is unset. With `defaultLocale = 'de'`, the same save writes German and an implicit read returns German. Pass a locale as the second argument to override both defaults. See [locale resolution](configuration.md#choose-requested-and-source-locales) for CLI behavior.

Use a persisted entity loaded with its primary key, the fields being edited and its source language column if one is declared. Supply the changes through the entity and use the model's default Query Builder. On a translation edit, keep changes to other persistable source fields in a separate write. The method uses the original field values from the loaded dataset to guard the translation. If the source changes before saving, the service throws `SourceRevisionConflict`. After success, the entity's original values are restored and its dataset rereads that translation on the next lookup. A failed translation write leaves the draft in the entity.

When the requested locale matches the original language, `saveLocalized()` runs the model's native save with its ordinary validation and callbacks. Call `save()` directly to edit the original regardless of the request locale. Assignments that equal the loaded original do not count as modified fields. To store that exact text as a translation, use `put()`.

## Guard a write with the captured source revision

When opening an edit form or preparing an import item, save the fingerprint alongside the raw original text. Use the locale persisted for that row, or the fixed source locale declared on its model. For example, an editor of a Bosnian article can prepare the following data from a source row already fetched and authorized by the application.

```php
use Maniaba\Translatable\TranslationService;

$edit = [
    'id' => $sourceRow['id'],
    'originalTitle' => $sourceRow['title'],
    'titleHash' => TranslationService::sourceHash('bs', $sourceRow['title']),
];
```

On submission, resolve and authorize the same record. Pass the fingerprint captured when preparing the text.

```php
use Maniaba\Translatable\Exceptions\SourceRevisionConflict;

$translations = service('translatable');
$reference = $translations->reference(model(ArticleModel::class), $edit['id']);

try {
    $translations->put(
        $reference,
        'de',
        'title',
        $translatedTitle,
        expectedSourceHash: $edit['titleHash'],
    );
} catch (SourceRevisionConflict $exception) {
    // Reload the original and invite the editor to review the new text.
    throw $exception;
}
```

For `putMany()`, pass `expectedSourceHashes: ['title' => $titleHash, 'body' => $bodyHash]` to guard multiple fields. If any supplied hash mismatches, the whole submission is rejected. A field without an expected hash is written against the source found at submission. `sourceHashes($reference, ['title', 'body'])` reads the current stored originals. Use it when capturing the current revision, or use `sourceHash()` on the exact raw text already captured. Computing a fresh hash for an earlier snapshot loses the stale-write check.

The fingerprint identifies the source text and language. Two translators can still submit against the same source revision. Without a translation version check, the last successful write wins. When the source changes after the service verifies it, the recorded fingerprint makes the translation stale for readers of the newer source.

## Protect an existing translation

For an import that should fill gaps, call `putIfMissing()`. It returns the newly saved row or `null` if the exact field and locale are already stored. Retrying the import preserves the existing value, including intentionally empty translations.

```php
$translations->putIfMissing($reference, 'de', 'title', $importedTitle);
```

For an editor, capture the row's `version` when loading the form, then send it back on submission. Include the captured source hash when the edit also depends on a particular revision of the original.

```php
$updated = $translations->put(
    $reference,
    'de',
    'title',
    $translatedTitle,
    expectedSourceHash: $capturedSourceHash,
    expectedVersion: $capturedVersion,
);
```

A mismatched or removed translation raises `TranslationVersionConflict`. Reload the stored row and keep the editor's draft available for review. Every successful write replaces the version token, including unguarded writes and writes through the model. Source fingerprint conflicts still raise `SourceRevisionConflict`.

Both guards join an existing transaction on the source model's connection. The default repository supports create-only writes on every driver in the [filter driver list](usage.md#filter-records-by-stored-translations). MySQLi, SQLite3 and Postgre skip an existing row in the insert statement. SQLSRV and OCI8 have no duplicate-key no-op in CI4, so the repository first looks up the exact identity key and inserts only when the row is missing. On these two drivers a concurrent insert of the same identity between that read and the insert raises `StorageFailure` instead of returning `null`; the unique key still preserves the existing row, so retry the write. The version guard always runs in the update statement. With a custom repository, implement `GuardedTranslationRepositoryInterface` to expose these write paths.

## Save multiple records

To build the field map and the guards from rows you already selected, read each stored row with [`stored()`](reading.md#read-the-stored-row-before-a-write) on one dataset. It costs one translation query per chunk of `batchSize` records instead of a `find()` per record, includes stale rows that an editor cleared, and reports no requested translation.

`putBatch()` is available since 1.1.0. The built-in repository requires transactional tables, and it writes on the source model's connection. Unguarded fields work with every driver in the [filter driver list](usage.md#filter-records-by-stored-translations). A version token guard requires MySQLi, SQLite3, Postgre or SQLSRV, because Oracle cannot update the matched version in the `MERGE` that CI4 compiles for `updateBatch()`. A null version guard (create only) works with every filter driver. MySQLi, SQLite3 and Postgre skip an existing row in the insert statement. SQLSRV and OCI8 have no duplicate-key no-op in CI4, so the repository first reads the requested identities through the typed identity index and inserts only the missing rows. On these two drivers a concurrent insert of the same identity between that read and the insert fails the batch with `StorageFailure` instead of `TranslationVersionConflict`; retry the transaction. Authorize the IDs and fields before calling the service. The service checks the registered source scope, soft deletion, field rules and each row's source language.

```php
$model = model(ArticleModel::class, false);
$saved = $translations->putBatch($model, 'en', [
    42 => ['title' => 'Updated title', 'body' => 'New body'],
    73 => ['title' => 'First translation'],
], expectedSourceHashes: [
    42 => ['title' => $titleHash],
], expectedVersions: [
    42 => ['title' => $titleVersion],
    73 => ['title' => null],
]);

$nextVersion = $saved[42]['title']->version;
```

Use the same input ID keys for all three maps. Repeating an integer ID with different padding fails the batch. The returned map uses canonical IDs. A version token requires that exact existing version. An explicit null guard requires a missing translation. Omitting a guard upserts the field. Omitted fields are preserved.

The service reads source snapshots and reloads saved translations once per chunk of up to `batchSize` IDs. The database groups writes by guard type in batches of up to 100 fields. Within each group the rows are ordered by canonical ID and field, so overlapping batches acquire key locks in the same order. Batches that mix guard types can still deadlock on MySQL InnoDB. The deadlock (error 1213) is available from `StorageFailure::getPrevious()`; roll back and retry the whole batch.

On MySQL a create-only insert uses `INSERT IGNORE`. A row that the database rejects for another reason, such as a violated check constraint, is skipped like a duplicate and reported as `TranslationVersionConflict`. Validate identities and values before the call so a conflict means an existing translation. Application validation rules that query a database can add their own queries.

A record failure raises `BatchTranslationFailed` with the canonical `entityId`, the affected `fields` and the original exception in `getPrevious()`. A conflict in the last chunk rolls back earlier chunks in a package-owned transaction. If your application opened the transaction, roll it back on any exception. The package suppresses [events](events.md#transaction-timing) for application-owned transactions.

## Choose a write path

| Scenario | Write path |
| --- | --- |
| Only translations change | Call `put()` or `putMany()` on the existing source. |
| A form assigns text to an entity for the active locale | Call [`saveLocalized()`](#save-an-edited-entity-in-the-current-locale) on the source model. |
| One original also changes through CI4 | Use [`withTranslations()`](usage.md#write-translations-with-a-model) on the model with `insert()`, `update()` or `save()`. |
| Direct Builder write, batch write or callbacks disabled | Persist originals through the application and call the service with the resulting IDs. |
| An importer processes one captured record in multiple locales | Group the values by target locale and call `putMany()` for each locale. |
| The same CI4 connection has an app-owned transaction | Make translation and source calls on that connection and commit or roll back in the app. |

The service writes each `putMany()` atomically in storage. An existing transaction on that same connection is owned by the caller. A `withTranslations()` chain writes all its submitted locales together and commits the original with them when the tables are transactional. See [database layouts](database-layouts.md) for applications with several connections.

## Inspect, export and retry

Use `find($reference, 'de', 'title')` to inspect one stored row and `listTranslations($reference, 'de')` for every German field on that source. Omit the locale to examine all rows. Administrative reads include metadata and stale translations. They resolve the registered identity without rereading the source, so gate them through the application's permissions.

Export identity, locale, field, translated value and source metadata from those rows. When reimporting, resolve the source from the application's known model bindings and current permissions. A queued job can carry the stable ID, target locale, field map and captured source hashes. Retrying the same field map for an unchanged source updates the same stored keys. Retrying against a revised source must handle `SourceRevisionConflict` by reviewing the changed text.

## Remove stored values

```php
$removed = $translations->delete($reference, 'de', 'title');
$removedInFrench = $translations->deleteLocale($reference, 'fr');
```

`delete()` returns whether a row was removed. `deleteLocale()` returns the number of rows removed in the locale. Both leave the original record in place. The model trait offers [equivalent shortcuts](usage.md#delete-translations-through-the-model).

### Remove selected fields from many records

When an editor clears fields on many records in one locale, pass the source IDs and the fields to remove. Each cleared field shows the original again. Other fields of the record and other locales are preserved.

```php
$model   = model(ArticleModel::class, false);
$removed = $translations->deleteBatch($model, 'de', [
    12 => ['title'],
    13 => ['summary'],
], expectedVersions: [
    13 => ['summary' => $capturedVersion],
]);
// [12 => ['title'], 13 => ['summary']]; summary on 12 and title on 13 remain.
```

`deleteBatch()` is available since 1.2.0. Like `putBatch()`, the built-in repository removes rows on the source model's connection, and it works with every driver in the [filter driver list](usage.md#filter-records-by-stored-translations). The service validates every field and the locale, then removes the exact pairs in one transaction. It joins the caller's transaction and leaves commit and rollback to it. Every ID, including the driver's integer range, is validated before the first chunk runs. Each chunk of `batchSize` records reads the stored rows through the typed identity index. It then claims them with a batch token at the version it read, in statements of at most 200 fields, and deletes the claimed rows by primary key. The source records are not read, so a translation of a deleted source can also be removed.

- A field without a stored translation is skipped and missing from the result. Repeating a batch returns `[]`.
- A duplicate field, a duplicate source ID such as `7` and `07`, or an untranslatable field raises `BatchTranslationFailed` before any query.
- A version guard removes the field only at the captured version. A different or missing row raises `BatchTranslationFailed` with `TranslationVersionConflict`, and the whole batch is rolled back.
- A translation that another transaction changes or removes after the read is never deleted. For a guarded field, the batch raises `BatchTranslationFailed` with `TranslationVersionConflict` and that record ID and field. Otherwise it raises `StorageFailure`. Either way the concurrent edit is preserved. Retry the transaction.
- `translation.deleted` fires once for each removed field after commit, like `delete()`.

Soft deletion retains translations so they can be used again on restore. For a permanent source deletion, keep the reference and call `deleteAll($reference)` after the source transaction commits. Authorize this cleanup before deleting the source. `deleteAll()` returns the number of rows affected and can run after the source no longer exists. Purge an old identity before reusing it for a different record.

If a view already loaded a translation you changed or deleted, [refresh its dataset](reading.md#refresh-a-dataset-or-rebind-an-entity) or refetch the originals.

## Copy current translations to new records

This recipe uses the `putBatch()` API, available since 1.1.0, with a shared storage
connection. Its null version guards are create-only writes, which work with every
filter driver, as described in [batch writes](#save-multiple-records). The application owns authorization, the list of languages,
and the mapping from existing records to **new, independent** records.
Moving a record without changing its identity requires no copy.

Work on one bounded page of IDs at a time and give each page its own
transaction: start it before creating the destinations of the page and commit
it after `putBatch()` succeeds. In this example, `$copies` maps each authorized
source ID to one new destination ID. The application has already created the
destinations of the page with identical raw text and source language. Select
the actual key, the language column and the fields to copy. Here the article
model uses an integer key named `id`, a language column named `language` and
an entity return type. With an array return type, use `$article` directly
instead of `$article->toRawArray()`.

```php
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\TranslationService;

$translations = service('translatable');
$rows = $articles->select('id, language, title, body')->find(array_keys($copies));
if (count($rows) !== count($copies)) {
    throw new RuntimeException('A source article is unavailable.');
}
$dataset = $translations->dataset($articles, $rows);

foreach (['en', 'de'] as $locale) {
    $values = $hashes = $versions = [];
    foreach ($rows as $article) {
        $row = $article->toRawArray();
        $ref = $translations->reference($articles, $row['id']);
        $destination = $copies[$row['id']];
        foreach (['title', 'body'] as $field) {
            if ($dataset->coverage($ref, $field, $locale)->status !== TranslationStatusEnum::Current) {
                continue;
            }
            $values[$destination][$field] = $dataset->getTranslation($ref, $field, $locale);
            $hashes[$destination][$field] = TranslationService::sourceHash($row['language'], $row[$field]);
            $versions[$destination][$field] = null;
        }
    }
    if ($values !== []) {
        $translations->putBatch($articles, $locale, $values, $hashes, $versions);
    }
}
```

Coverage checks the exact locale even if the display policy permits stale
text. Keep an intentionally empty translation. Skip missing translations,
originals and stale rows. The dataset shares reads across the page for each
language and any configured fallback candidates.

The destination hash guard checks its persisted language and text against
the original snapshot, so the originals need no database lock. A source edit
after the snapshot leaves each copy consistent with its own destination, and a
destination edit raises `SourceRevisionConflict`. The null version guard
requires a new translation, so a retry cannot overwrite an independent edit.
Each copy receives its own version. On a conflict or other error, roll back the
page's transaction. Before retrying, reload the mapping and omit the pages that
were already committed.
