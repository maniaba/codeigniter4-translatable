#!/usr/bin/env bash
set -euo pipefail

checkout="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
app="$(mktemp -d)"
repository="$(php -r 'echo json_encode(["type" => "path", "url" => $argv[1], "options" => ["symlink" => false, "versions" => ["maniaba/codeigniter4-translatable" => "dev-smoke"]]], JSON_THROW_ON_ERROR);' "$checkout")"

composer create-project --no-dev --no-interaction codeigniter4/appstarter "$app"
cd "$app"
composer config repositories.translatable "$repository"
composer require --no-interaction --no-update maniaba/codeigniter4-translatable:dev-smoke
composer update maniaba/codeigniter4-translatable --no-dev --no-interaction
mkdir -p app/Commands
cp "$checkout"/tests/AppStarter/Commands/*.php app/Commands/
cp "$checkout"/tests/AppStarter/Models/*.php app/Models/

export app_baseURL=https://example.com/
export database_default_DBDriver=MySQLi
# Reuse the MySQL server of the CI4 tests group configured for PHPUnit.
export database_default_hostname="${database_tests_hostname:-127.0.0.1}"
export database_default_port="${database_tests_port:-3306}"
export database_default_username="${database_tests_username:-root}"
export database_default_password="${database_tests_password:-}"
export database_default_database=translatable_storage
export database_default_DBPrefix="smoke_$(php -r 'echo bin2hex(random_bytes(4));')_"
export CI_ENVIRONMENT=development

php spark smoke:translations defaults
cp "$checkout"/tests/AppStarter/Config/*.php app/Config/

php spark translatable:check-definitions 'App\Models\SmokeSourceAlias' 'App\Models\SmokeSource'
if definition_conflict="$(php spark translatable:check-definitions 'App\Models\SmokeSource' 'App\Models\ConflictingSmokeSource' 2>&1)"; then
    echo 'The definition check accepted conflicting model identities.' >&2
    exit 1
fi
if [[ "$definition_conflict" != *'default/smoke_source'* || "$definition_conflict" != *'App\Models\SmokeSource'* || "$definition_conflict" != *'App\Models\ConflictingSmokeSource'* ]]; then
    printf '%s\n' "$definition_conflict" >&2
    exit 1
fi

# Populate and read the config cache through the normal AppStarter boot path.
sed -i 's/\$configCacheEnabled = false/\$configCacheEnabled = true/' app/Config/Optimize.php
if php spark translatable:check-storage 'App\Models\SmokeSource'; then
    echo 'The storage check accepted a connection without the translation table.' >&2
    exit 1
fi
php spark translatable:migrate 'App\Models\SmokeSource'
php spark translatable:check-storage 'App\Models\SmokeSource'
php spark smoke:translations
php spark translatable:check-ids 'App\Models\SmokeSource'
if CI_ENVIRONMENT=production php spark translatable:check-ids 'App\Models\SmokeSource'; then
    echo 'The identifier schema check must be disabled in production.' >&2
    exit 1
fi
cat >> app/Config/Routes.php <<'PHP'

$routes->cli('translation-smoke', static fn (): string => command('smoke:translations'));
PHP
php public/index.php translation-smoke
test -f writable/cache/FactoriesCache_config
translatable_defaultLocale=en php public/index.php translation-smoke

cp "$checkout"/tests/AppStarter/Overrides/Services.php app/Config/Services.php
php spark smoke:translations override
