# Configuration

The package uses CI4's config and service discovery. The defaults work when the application already has a MySQL default group and the models declare the locale of their original text. Add an application override when choosing another storage location or a project-wide locale policy.

## Override the package config

Create `app/Config/Translatable.php`. This example leaves storage in the default database, accepts German and French translations, and uses German for Swiss German when a field has no usable Swiss German translation.

```php title="app/Config/Translatable.php"
<?php

namespace Config;

class Translatable extends \Maniaba\Translatable\Config\Translatable
{
    public ?string $defaultSourceLocale = 'bs';
    public array $supportedLocales = ['de-CH', 'de', 'fr'];
    public array $fallbackLocales = ['de-CH' => ['de']];
    public int $batchSize = 250;
}
```

Use `config('Translatable')` to inspect the resolved config and `service('translatable')` to obtain the shared service. Set the [table name and connection prefixes](installation.md#choose-translation-storage) before migrating. The [configuration reference](reference.md#settings) lists every default.

CI4 also supports environment overrides for scalar properties. For example, set these values in the application's `.env` during development.

```ini
translatable.batchSize = 250
translatable.stalePolicy = fallback
```

Keep array options such as `supportedLocales` and `fallbackLocales` in PHP. If your deployment enables CI4 configuration caching, refresh the application's config cache when deploying config or Registrar changes so web requests and Spark resolve the same settings.

## Choose requested and source locales

The requested locale controls which translation is selected. Reads, model filters and `saveLocalized()` use the explicit locale first. If it is omitted, they use `defaultLocale` when configured. With that setting left at `null`, web requests use CI4's current request locale and CLI commands use the app's `Config\App::$defaultLocale`. For imports or API responses in a known language, pass the locale explicitly.

The source locale describes the language already stored in the original table. Set a fixed `sourceLocale` on the model for a uniform source language, or set `sourceLocaleField` to read it from each row. If a model declares neither, the package uses `defaultSourceLocale`. The visitor's locale has no role in identifying the language of an original. See [per-record source languages](database-layouts.md#store-the-source-language-per-record) for a declaration.

Locale tags accept language, script, region and variant subtags. For example, `de_ch` becomes `de-CH` and `sr_latn` becomes `sr-Latn`. Tags are validated by syntax and limited to 64 characters. Extended language subtags, extensions and private-use tags such as `x-team` are outside the supported syntax.

An empty `supportedLocales` accepts any supported tag syntax. With an allowlist, include every target locale used by your application, including targets used in fallback rules. A localized read in a record's own source locale can display the original even when that locale is outside the target allowlist.

Fallback lists contain the complete search order for one target. If `de-CH` should try both `de` and `en`, declare `'de-CH' => ['de', 'en']`. A separate `'de' => ['en']` rule applies only when the caller requests German directly. Lists take at most 16 entries and the package removes repeated tags after normalization. Cycles are rejected.

## Contribute configuration with a Registrar

Use a [CI4 Registrar](https://codeigniter4.github.io/userguide/general/configuration.html#registrars) when locale rules belong with another application module. The method name matches the config class name.

```php title="app/Config/Registrar.php"
<?php

namespace Config;

final class Registrar
{
    public static function Translatable(): array
    {
        return ['fallbackLocales' => ['de-CH' => ['de']]];
    }
}
```

Include `de-CH` and `de` in `supportedLocales` if the app restricts targets. Define each setting in one place where practical so its final value can be understood from the declarations. A clean AppStarter test exercises the package config, Registrar and CI4 config cache together.

## Override the service

Most applications can use the discovered service directly. To supply a different store, add a `translatable()` factory to the application's `Config\Services`. Use CI4's shared-instance branch and inject a repository resolver and the resolved config in the other branch. This example shows the default factory, which can also serve as a starting point in a test application.

```php
use Maniaba\Translatable\Config\Services as PackageServices;
use Maniaba\Translatable\Repositories\TranslationRepositoryResolver;
use Maniaba\Translatable\TranslationService;

// Inside the application's Config\Services class.
public static function translatable(bool $getShared = true): TranslationService
{
    if ($getShared) {
        return static::getSharedInstance('translatable');
    }

    $config = config('Translatable');

    return new TranslationService(
        new TranslationRepositoryResolver($config),
        $config,
        PackageServices::translatableRequests(),
    );
}
```

Passing the package's `translatableRequests()` collector keeps the shared [requested-translation](events.md#requested-translations) collection. A custom store implements [`TranslationRepositoryResolverInterface`](reference.md#storage-extension), whose `forConnection($db)` returns the [`TranslationRepositoryInterface`](reference.md#storage-extension) for the translation table on that source connection. Implement the optional filter capability to support model SQL filters and the development schema check.
