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

Translations live in the database of their source model. Each CI4 connection that holds a translatable model gets its own table, named `translations` by default, and CI4 applies that connection's prefix when creating and accessing it. A model's reads, writes, SQL filters and transactions therefore always use one connection. A database in which the application cannot create tables cannot hold translations.

To choose another table name, add this file before migrating.

```php title="app/Config/Translatable.php"
<?php

namespace Config;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public string $table = 'content_translations';
}
```

CI4 discovers the package service, config, language files and migration from its Composer namespace. Use `config('Translatable')` and `service('translatable')` so CI4 can resolve application overrides. See [Configuration](configuration.md) for Registrar and service examples.

## Run the migration

List every translatable model of the application. The command resolves each model's connection, including a registered [source factory](database-layouts.md#bind-a-custom-source), and applies the missing package migrations once per connection.

```sh
php spark translatable:migrate 'App\Models\ArticleModel' 'App\Models\ProductModel'
```

Each database keeps its own CI4 migration history, so the command is safe to repeat. Source tables belong to the application and are created by its own migrations. In a deployment, check that no connection lags behind:

```sh
php spark translatable:check-storage 'App\Models\ArticleModel' 'App\Models\ProductModel'
```

It exits with an error and names each connection, database and missing migration. It reads the migration history without creating it. A read or write on a MySQL connection without the table raises `StorageFailure` with the table, the database and this command.

`php spark migrate -n 'Maniaba\Translatable'` and `migrate --all` migrate only the default connection. Do not pass `-g` for the package namespace: CI4 keeps its migration runner on the default connection, so the table would be created in the default database and recorded under the other group.

### Add a database connection

When the application adds a connection, define its group, set `protected $DBGroup` on the models stored there, and run `translatable:migrate` with those models. The new database receives the table and its migration history, including every later package migration. Add the models to the `translatable:check-storage` call of the deployment.

The migration runs on the connection its runner supplies. The class declares `$DBGroup = 'default'`, and the constructor clears it when a runner passes its connection. Tools that read the declared value without constructing the migration see a migration with its own group. This lets [phpstan-codeigniter](https://github.com/CodeIgniter/phpstan-codeigniter) build its SQLite analysis schema without connecting to a database. The translation table is then absent from that schema. Application migrations are still analysed as usual.

Continue with the [article quick start](quick-start.md) or add `#[Translatable]` to an existing [source model](usage.md#model-and-entity-integration).
