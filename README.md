# CodeIgniter 4 Translatable

Store translations of CodeIgniter model content in one InnoDB table. The source records stay in their own databases. The application supplies translated text through the `translatable` service.

## Set up

The development baseline is PHP 8.3 and CodeIgniter 4.6. Choose the storage connection group and table name before running the migration. Use a MySQLi storage connection with `utf8mb4`.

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

Storage and source groups serve different purposes. The reference contains the named source group selected by CI4, the registered entity key and the canonical primary key. Set `primaryKeyType` to `string` for string identifiers or `integer` for non-autoincrement integer keys. Use the same stable registration when renaming a model class. If a custom connection is necessary, register a trusted `sourceFactory` callable and a unique `sourceConnection` identifier. The factory and caller must use the same connection instance. Use declarations with a `model` key when multiple Registrars contribute bindings to the config.

For a guarded edit or import, capture `TranslationService::sourceHash($sourceLocale, $rawSourceText)` with the original text. Pass the captured hash to `put()` or the field-to-hash map to `putMany()`. `sourceHashes()` reads the current original values. If a source edit changes a submitted hash, the service throws `SourceRevisionConflict` before writing any fields. Writes against unchanged source text use last successful write wins. Changes after the source check are detectable from the stored hash, including when source and storage are on different connections.

Empty translations are valid. Missing translations return `null` from `find()`. Writes require a persisted source in an eligible scope with a non-null text value and a target locale that differs from the source locale. The source check uses an independent native Builder on the registered model's connection. It honors the configured soft-delete field. Register a trusted `sourceScope` callable accepting the Builder and model for application-specific row visibility. The callable must add filtering predicates. Model callback filters and temporary Builder predicates must be expressed explicitly there.

Storage writes join an existing CI4 transaction on the storage connection. Its owner must commit on success or roll back on failure. The package starts and finishes the transaction when it owns the connection's transaction scope.
