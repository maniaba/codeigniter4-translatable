# Translate an article

This example creates a Bosnian source record, stores its German translation and reads a localized view. It uses the default MySQL database group for both tables. Complete [installation](installation.md) first.

## 1. Create the source table

Generate a migration with `php spark make:migration CreateArticles` and add the following code to the generated file.

```php title="app/Database/Migrations/..._CreateArticles.php"
<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateArticles extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'title' => ['type' => 'VARCHAR', 'constraint' => 200],
            'body' => ['type' => 'TEXT'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('articles');
    }

    public function down(): void
    {
        $this->forge->dropTable('articles');
    }
}
```

```sh
php spark migrate
```

If your application already has an article table, use its model's real primary-key name and existing text columns.

## 2. Declare the model and entity

The attribute supplies the source metadata. The model trait binds results from CI4 finds to a dataset and the entity trait exposes the localized read methods.

```php title="app/Entities/Article.php"
<?php

namespace App\Entities;

use CodeIgniter\Entity\Entity;
use Maniaba\Translatable\Contracts\TranslatableEntityInterface;
use Maniaba\Translatable\Traits\UseTranslatableTrait;

class Article extends Entity implements TranslatableEntityInterface
{
    use UseTranslatableTrait;
}
```

```php title="app/Models/ArticleModel.php"
<?php

namespace App\Models;

use App\Entities\Article;
use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(key: 'articles', fields: ['title', 'body'], sourceLocale: 'bs')]
class ArticleModel extends Model
{
    use UseTranslatableModelTrait;

    protected $table = 'articles';
    protected $primaryKey = 'id';
    protected $returnType = Article::class;
    protected $allowedFields = ['title', 'body'];
}
```

Create the translation table in the model's database.

```sh
php spark translatable:migrate 'App\Models\ArticleModel'
```

## 3. Insert and translate a record

Run this in an application command or action where the caller is authorized to edit articles.

```php
use App\Models\ArticleModel;

$model = model(ArticleModel::class);
$id = $model->insert([
    'title' => 'Upute za instalaciju',
    'body' => 'Instalirajte paket putem Composera.',
]);

if ($id === false) {
    throw new \RuntimeException('The article could not be saved.');
}

$translations = service('translatable');
$reference = $translations->reference($model, $id);

$translations->putMany($reference, 'de', [
    'title' => 'Installationsanleitung',
    'body' => 'Installieren Sie das Paket mit Composer.',
]);
```

The reference identifies the persisted article selected by the model. `putMany()` verifies both source fields and writes the two German translations together.

## 4. Read a localized view

```php
$article = $model->find($id);

if ($article === null) {
    throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
}

echo $article->title;                            // Upute za instalaciju
echo $article->translated('title', 'de');        // Installationsanleitung
echo $article->translated('title', 'bs');        // Upute za instalaciju

$data = $article->toLocalizedArray('de');
```

The find loads the original article and attaches the dataset. Accessing `$article->title` reads the original. The first German lookup fetches the stored translations, and the localized array reuses them. Use your application's normal output escaping when rendering HTML.

To use the same translation lookup for a list, call `findAll()` or `paginate()` and localize each returned entity. The entities from a single find share a dataset. See [Localizing results](reading.md) for query counts, fallback and array results.
