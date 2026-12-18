# Installation

Use PHP 8.3 or newer and CodeIgniter 4.7.7 or newer in the 4.x series. Use a MySQLi connection configured for InnoDB and `utf8mb4` for translation storage. See the [verification notes](verification.md) for the tested versions.

After the package is published:

```sh
composer require maniaba/codeigniter4-translatable
```

Add `app/Config/Translatable.php` to choose the table and storage connection and register the source models.

```php
<?php

namespace Config;

use App\Models\ArticleModel;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public ?string $DBGroup = 'localization';
    public string $table = 'translations';

    public array $entities = [
        ['model' => ArticleModel::class, 'fields' => ['title', 'body'], 'sourceLocale' => 'bs'],
    ];
}
```

Set up the `localization` group in your application's database configuration, then use Spark to migrate. A package with `DBGroup = null` uses the application's configured default storage group.

```sh
php spark migrate -g localization -n 'Maniaba\Translatable'
```

CI4 discovers the service, config, language files and migration through the package namespace. Keep migrations and feature activation under the application's control. Localize framework and interface messages with CI4's `lang()` files.
