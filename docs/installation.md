# Installation

Use PHP 8.3 or newer and CodeIgniter 4.7.7 or newer in the 4.x series. The bundled migration requires MySQL 8.0.17 or newer through the MySQLi driver, using InnoDB and `utf8mb4`. For an application-managed translation table, follow the [identifier schema requirements](usage.md#identifier-schema). See the [verification notes](verification.md) for tested database versions and scope.

After the package is published:

```sh
composer require maniaba/codeigniter4-translatable
```

Add `app/Config/Translatable.php` to choose the table and storage connection.

```php
<?php

namespace Config;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public ?string $DBGroup = 'localization';
    public string $table = 'translations';
}
```

Set up the `localization` group in your application's database configuration, then use Spark to migrate. A package with `DBGroup = null` uses the application's configured default storage group.

```sh
php spark migrate -g localization -n 'Maniaba\Translatable'
```

CI4 discovers the service, config, language files and migration through the package namespace. Keep migrations and feature activation under the application's control. Localize framework and interface messages with CI4's `lang()` files.

Use `config('Translatable')` and `service('translatable')` to resolve the application overrides. To supply your own service factory, define `translatable()` in `app/Config/Services.php`.

Declare `#[Translatable]` on each source model you want to translate. See the [model and entity example](usage.md#model-and-entity-integration).
