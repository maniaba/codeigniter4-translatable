# Installation

## Requirements

- An existing CI4 AppStarter application with Spark available.
- PHP 8.3 or newer and CodeIgniter 4.7.7 or newer in the 4.x series. The [CI matrix](verification.md) covers PHP 8.3 through 8.5.
- A database connection accessible to the application and Spark. The bundled migration targets MySQL 8.0.17 or newer with MySQLi, InnoDB and `utf8mb4`.

The source models can use other database groups. For an application-managed translation table, see the [storage layout](database-layouts.md#application-managed-storage) and the [tested database drivers](verification.md).

## Install with Composer

Run this command from your CodeIgniter application.

```sh
composer require maniaba/codeigniter4-translatable
```

## Choose translation storage

The defaults use the application's default database group and a table named `translations`. Choose the group, table and connection prefix before migrating. CI4 applies the storage connection's prefix when creating and accessing the table.

For dedicated storage, define a `localization` group in your application's database configuration, then add this file.

```php title="app/Config/Translatable.php"
<?php

namespace Config;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public ?string $DBGroup = 'localization';
    public string $table = 'translations';
}
```

CI4 discovers the package service, config, language files and migration from its Composer namespace. Use `config('Translatable')` and `service('translatable')` so CI4 can resolve application overrides. See [Configuration](configuration.md) for Registrar and service examples.

## Run the migration

Run this command for the default database group.

```sh
php spark migrate -n 'Maniaba\Translatable'
```

Use the group name explicitly for dedicated storage.

```sh
php spark migrate -g localization -n 'Maniaba\Translatable'
```

The package migration creates one shared data table. CI4 tracks migration history in its own migration table. Source tables belong to the application and are created by its own migrations.

The migration always runs on the configured storage group, even when Spark or another tool passes it a different connection. Its `$DBGroup` default is the placeholder `BaseMigration::CONFIGURED_GROUP`, which the constructor replaces with `Translatable::$DBGroup` or the application's default group. Tools that read the default without constructing the migration see it as a migration for its own group. This lets [phpstan-codeigniter](https://github.com/CodeIgniter/phpstan-codeigniter) build its SQLite analysis schema without connecting to the storage database. The translation table is then absent from that schema. Application migrations are still analysed as usual.

Continue with the [article quick start](quick-start.md) or add `#[Translatable]` to an existing [source model](usage.md#model-and-entity-integration).
