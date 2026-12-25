# CodeIgniter 4 Translatable

Store translated titles, descriptions and other model content in one shared table. The application supplies the translated text through `service('translatable')`. Original records stay in their source databases, and reading original fields issues no translation queries.

## Set up

The minimum versions are PHP 8.3 and CodeIgniter 4.7.7. The bundled migration requires MySQL 8.0.17 or newer, InnoDB and `utf8mb4`. Use the [installation guide](docs/installation.md) for Composer installation from a development checkout and migration with a dedicated storage group.

With the package installed and storage in the default database group:

```sh
php spark migrate -n 'Maniaba\Translatable'
```

Before migrating, set the storage group, table and prefix if the application uses anything other than the defaults. See [database layouts](docs/database-layouts.md) for multiple source databases and application-managed storage.

## Translate a record

Declare the source fields and language on your CI4 model. Add the model and entity traits for localized results.

```php
use App\Entities\Article;
use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(key: 'articles', fields: ['title', 'body'], sourceLocale: 'bs')]
class ArticleModel extends Model
{
    use UseTranslatableModelTrait;

    protected $table = 'articles';
    protected $returnType = Article::class;
}
```

Store the supplied translation for a persisted, authorized record.

```php
$model = model(ArticleModel::class);
$translations = service('translatable');
$reference = $translations->reference($model, 42);

$translations->putMany($reference, 'de', [
    'title' => 'Installationsanleitung',
    'body' => 'Installieren Sie das Paket mit Composer.',
]);

$article = $model->find(42);
echo $article->translated('title', 'de');
```

The [complete quick start](docs/quick-start.md) includes the entity, source table, original insert and localized response. Entities returned by a find share a deferred translation dataset. A first lookup loads the selected IDs in batches for that locale, and later reads reuse the results. Use the [explicit dataset API](docs/reading.md#localize-arrays-or-builder-results) for array or Builder results.

### Write translations with the model

Assign a new value to an entity and call `$model->saveLocalized($entity)` to edit the translation for the same default locale that localized reads use. Pass a locale as the second argument to choose a different target. [Localized entity edits](docs/writing.md#save-an-edited-entity-in-the-current-locale)

Use `withTranslations()` with a single source `insert()`, `update()` or `save()` to submit original text and translations through the model. Use the service directly for translation-only edits or batch operations. See [model writes](docs/usage.md#write-translations-with-a-model) for the available methods and transaction behavior.

### Localize and filter a result set

`getTranslation()` reads the exact locale. `translated()` and `toLocalizedArray()` apply configured fallbacks and then use the original. Stale rows are retained for editing and skipped in display by default. Use a source fingerprint when [submitting a guarded edit](docs/writing.md#guard-a-write-with-the-captured-source-revision).

When the source and translation table share a CI4 connection, `whereTranslation()` and `likeTranslation()` filter SQL results by stored text. They compare the source primary key directly with the matching translation index column. [Filtering by stored translations](docs/usage.md#filter-records-by-stored-translations)

## Documentation

| Topic | Guide |
| --- | --- |
| Installation and your first translation | [Installation](docs/installation.md) · [Quick start](docs/quick-start.md) |
| Configuration, locales and fallbacks | [Configuration](docs/configuration.md) |
| Model traits, callbacks and filters | [Models and translation filters](docs/usage.md) |
| Arrays, pagination and dataset refresh | [Localizing results](docs/reading.md) |
| Manual editing, imports and cleanup | [Editing and importing](docs/writing.md) |
| Multiple databases, keys and indexes | [Database layouts](docs/database-layouts.md) |
| Public methods, return types and errors | [Package API](docs/reference.md) · [Troubleshooting](docs/troubleshooting.md) |
| Compatibility, tests and doc builds | [Verification](docs/verification.md) · [Upgrading](docs/upgrading.md) |
