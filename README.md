# CodeIgniter 4 Translatable

Store translated titles, descriptions and other model content in a translation table next to each model's own data. Use your existing CodeIgniter models to load originals and choose a locale when reading or editing translations.

## Set up

Requires PHP 8.3 or newer and CodeIgniter 4.7.7 or newer in the 4.x series. The included migrations support MySQL 8.0.17 or newer (MySQLi with InnoDB and `utf8mb4`), PostgreSQL, SQL Server, SQLite 3.35 or newer and Oracle (OCI8).

Run these commands from your CodeIgniter app and list your translatable models. The migration command creates the translation table in the database of each model.

```sh
composer require maniaba/codeigniter4-translatable
php spark translatable:migrate 'App\Models\ArticleModel'
```

To use a custom table name, configure it before migrating. [Installation guide](docs/installation.md)

## Read and write an article translation

This example uses an existing `articles` table with `id`, `title` and `body` columns. The [quick start](docs/quick-start.md) includes a source migration and a sample record.

**`app/Entities/Article.php`**

```php
<?php

namespace App\Entities;

use CodeIgniter\Entity\Entity;
use Maniaba\Translatable\Traits\UseTranslatableTrait;

class Article extends Entity
{
    use UseTranslatableTrait;
}
```

**`app/Models/ArticleModel.php`**

```php
<?php

namespace App\Models;

use App\Entities\Article;
use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title', 'body'], sourceLocale: 'bs')]
class ArticleModel extends Model
{
    use UseTranslatableModelTrait;

    protected $table = 'articles';
    protected $returnType = Article::class;
    protected $allowedFields = ['title', 'body'];
}
```

Use the ID of an existing article that the current user can edit.

```php
use App\Entities\Article;
use App\Models\ArticleModel;
use CodeIgniter\Exceptions\PageNotFoundException;

$articles = model(ArticleModel::class);

/** @var Article|null $article */
$article = $articles->find($id);
if ($article === null) {
    throw PageNotFoundException::forPageNotFound();
}

$article->body = 'Install the package with Composer.';
$articles->saveLocalized($article, 'en');

echo $article->translated('body', 'en'); // English translation
echo $article->body;                     // Bosnian original
```

Here `saveLocalized()` saves the assignment in English and restores the Bosnian value on the entity. Omit the locale argument to use the [configured locale resolution](docs/configuration.md#choose-requested-and-source-locales).

To create an original and its translations together, see [model writes with `withTranslations()`](docs/usage.md#write-translations-with-a-model).

## Documentation

| Topic | Guide |
| --- | --- |
| Installation and your first translation | [Installation](docs/installation.md) · [Quick start](docs/quick-start.md) |
| Locales and fallbacks | [Configuration](docs/configuration.md) |
| Model traits, callbacks and filters | [Models and translation filters](docs/usage.md) |
| Arrays, pagination and dataset refresh | [Localizing results](docs/reading.md) |
| Manual editing, imports and cleanup | [Editing and importing](docs/writing.md) |
| Multiple databases, keys and indexes | [Database layouts](docs/database-layouts.md) |
| Public methods, events and errors | [Package API](docs/reference.md) · [Events](docs/events.md) · [Troubleshooting](docs/troubleshooting.md) |
| Compatibility and changes | [Verification](docs/verification.md) · [Upgrading](docs/upgrading.md) · [Changelog](CHANGELOG.md) |
