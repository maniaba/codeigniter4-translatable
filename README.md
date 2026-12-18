# CodeIgniter 4 Translatable

Store translations of CodeIgniter model content in one InnoDB table. The source records stay in their own databases. The application supplies translated text through the `translatable` service.

## Set up

The minimum versions are PHP 8.3 and CodeIgniter 4.7.7. Choose the storage connection group and table name before running the migration. Use a MySQLi storage connection with `utf8mb4`.

In `app/Config/Translatable.php`:

```php
namespace Config;

use App\Models\ArticleModel;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public ?string $DBGroup = 'localization';
    public string $table = 'translations';

    public array $entities = [
        ArticleModel::class => [
            'key' => 'articles',
            'fields' => ['title', 'body'],
            'sourceLocale' => 'bs',
        ],
    ];
}
```

```sh
php spark migrate -g localization -n 'Maniaba\Translatable'
```

## Write and inspect translations

```php
$translations = service('translatable');
$article = $translations->reference(model(\App\Models\ArticleModel::class), 42);
$stored = $translations->put($article, 'de', 'title', 'Ein neuer Artikel');

echo $translations->find($article, 'de', 'title')?->translated_value;
```

Use `putMany()` for atomic multi-field edits and `listTranslations()` for administrative reads. Use `delete()`, `deleteLocale()` and `deleteAll()` for explicit cleanup. These operations address the registered source identity. Apply the host application's authorization before exposing them, including raw reads and cleanup of deleted originals.

Storage and source groups serve different purposes. The reference contains the named source group selected by CI4, the registered entity key and the canonical primary key. Set `primaryKeyType` to `string` for string identifiers or `integer` for non-autoincrement integer keys. Use the same stable registration when renaming a model class. To expose one registered source through a second model, register the second model with `aliasOf` pointing to the canonical model class. If a custom connection is necessary, register a trusted `sourceFactory` callable and a unique `sourceConnection` identifier. The factory and caller must use the same connection instance. Use declarations with a `model` key when multiple Registrars contribute bindings to the config.

For a guarded edit or import, capture `TranslationService::sourceHash($sourceLocale, $rawSourceText)` with the original text. Pass the captured hash to `put()` or the field-to-hash map to `putMany()`. `sourceHashes()` reads the current original values. If a source edit changes a submitted hash, the service throws `SourceRevisionConflict` before writing any fields. Writes against unchanged source text use last successful write wins. Changes after the source check are detectable from the stored hash, including when source and storage are on different connections.

Empty translations are valid. Missing translations return `null` from `find()`. Writes require a persisted source in an eligible scope with a non-null text value and a target locale that differs from the source locale. The source check uses an independent native Builder on the registered model's connection. It honors the configured soft-delete field. Register a trusted `sourceScope` callable accepting the Builder and model for application-specific row visibility. The callable must add filtering predicates. Model callback filters and temporary Builder predicates must be expressed explicitly there.

Storage writes join an existing CI4 transaction on the storage connection. Its owner must commit on success or roll back on failure. The package starts and finishes the transaction when it owns the connection's transaction scope.

## Localize a result set

Put the translatable fields on a registered entity with `#[Translatable(key: 'articles', fields: ['title', 'body'], sourceLocale: 'bs')]`, or declare them in config. An attributed model can use an empty config binding. A persisted language column can be declared as `sourceLocaleField` instead of a fixed source locale.

An entity implementing `TranslatableEntityInterface` can use `UseTranslatableTrait`. Add `UseTranslatableModelTrait` to its model and call `$this->initializeTranslatable()` once, after the application's initialization and any callbacks that shape the result. Existing callbacks still run and the ordinary CI4 properties, array export and dirty tracking retain their native behavior.

```php
$articles = model(\App\Models\ArticleModel::class)->findAll(100);

echo $articles[0]->title;
echo $articles[0]->translated('title', 'de');

$data = array_map(static fn ($article) => $article->toLocalizedArray('de'), $articles);
```

The find and original property access execute zero translation queries. The first German lookup fetches German translations for the selected identities in chunks of 500 by default. Later lookups share the stored results, including misses. Fallback locales load on demand. A new find creates a new snapshot.

For arrays and objects, Builder results, or finds with callbacks disabled, pass the selected rows and their registered model explicitly.

```php
$model = model(\App\Models\ArticleModel::class);
$rows = $model->asArray()->findAll(100);
$dataset = service('translatable')->dataset($model, $rows);
$data = $dataset->localized('de');
```

Use `datasetFrom()` for ordered groups from different registered models. A partial projection must select the real primary key, each field being localized, and any per-record language column. Use explicit array rows from the native Builder if an entity supplies default attributes or the model casts source columns on hydration. Those operations can obscure which raw columns the database returned. Automatic attachment skips entities whose primary key is absent. Localized projections preserve the SQL result's sorting, filtering and page membership.

`getTranslation()` uses only the exact locale and returns `null` on a miss. `translated()` tries the exact locale, then the explicitly configured fallback list, then the original value. A source-locale request returns the original directly. Locale tags are case-normalized, with underscores accepted as separators. Language, script, region and variant subtags are accepted. Extensions, private-use, extended-language and grandfathered forms outside this syntax are unsupported. The locale comes from the explicit argument, the package default, or CI4's request locale, in that order. CLI uses the application's default locale in place of a request locale. `supportedLocales` can restrict configured target locales.

Stale rows are retained and skipped by default. Set `stalePolicy` to `'use_stale'` to continue displaying them. Call `$dataset->invalidate()` or `$dataset->refresh()` after an independent write, or refetch the original rows to capture a newer source snapshot. You can detach an entity with `detachTranslationContext()` and rebind it with `$service->attach($model, [$entity])` for a smaller batch. Clones and deserialized entities require rebinding. If your entity defines its own clone hook, call `detachTranslationContext()` there.

Keep translated content subject to the host application's ordinary output escaping. For batch source writes and direct Builder mutations, use the service for translation changes and explicit cleanup.
