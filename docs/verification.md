# Verification

The CI matrix covers PHP 8.3 through 8.5 with a MySQL 8.4 service and two source databases, each with its own translation table. A third database serves a custom repository resolver on another connection. CI4 4.7.7 requires Laminas Escaper 2.18.0, which currently permits PHP through 8.5. Local runs passed on PHP 8.3.35 and PHP 8.5.9 with CI4 4.7.7 and MySQL 8.4.10. PHP 8.3.35 also passed against MySQL 9.7.4 and with the lowest Composer dependency combination on MySQL 8.4.10. Use an isolated test instance with empty `translatable_portal`, `translatable_erp`, and `translatable_storage` databases. The tests create tables with randomized prefixes.

The indexed filter matrix runs through CI4 on MySQL, SQLite, PostgreSQL 16, SQL Server 2025 and Oracle Database 23 Free. It checks the key schema, reads and writes both identifier types and verifies the chosen translation index in the query plans for equality and LIKE filters against an application-managed fixture schema. On every driver it also upgrades a 2.x table with `db_connection` through the package migrations, rolls the column back and forward, rolls the migrations back, and installs them again. `CrossDriverTranslationTest` runs on the same drivers. It covers model writes that commit or roll back with the original, caller-owned transactions, `saveLocalized()`, the saved and deleted events, dataset fallback, staleness, coverage and refresh, guarded `deleteBatch()`, an edit from a second session between a batch read and its write, and the `translatable:migrate` and `translatable:check-storage` commands. SQLite runs in memory without a second session, so it makes that edit before the batch instead. Both classes belong to the PHPUnit group `drivers`: run `vendor/bin/phpunit --group drivers` with the `database.tests.*` settings of the driver.

The integration tests use the CI4 `tests` database group. As CI4 documents for [testing databases](https://codeigniter4.github.io/userguide/testing/database.html), configure it with `database.tests.*` values in a local `phpunit.xml` or in the environment, where shells use underscores instead of dots. The suite has no variables of its own.

```sh
database_tests_DBDriver=MySQLi database_tests_hostname=127.0.0.1 database_tests_username=root \
  database_tests_database=translations composer test -- --fail-on-skipped
```

The MySQL tests derive their source groups from this connection and use the `translatable_portal`, `translatable_erp`, `translatable_storage` and `translations` databases. Use a socket path as `hostname` for a local socket, and set `port` and `password` as needed. Without a MySQLi `tests` group, the MySQL tests are skipped. The same environment runs the package discovery, migration, Registrar and config-cache smoke test with `bash tests/AppStarter/smoke.sh`.

The index-plan integration test runs on the driver of the `tests` group, with SQLite in memory by default. Use the matching PHP extension and a disposable database.

```sh
database_tests_DBDriver=Postgre database_tests_username=postgres database_tests_password=fixture \
  database_tests_port=5432 database_tests_database=translations \
  vendor/bin/phpunit tests/Integration/IndexedTranslationFiltersTest.php
```

Set `database_tests_DSN` for an Oracle connect string. The SQL Server fixture account needs permission to create tables and inspect execution plans.

With 500 identities per chunk, the tests assert zero translation SELECTs for original-only access, one for 100 records in one locale, and three for 1,200 records. Negative results share the same cache. Additional source groups and required fallback locales load separately. The concurrent write test submits overlapping field maps using independent PHP processes and confirms that the final rows match a complete submission.

## Local MySQL 8.4 profile

Measured on MySQL 8.4.10 and PHP 8.3.35 using a private Unix socket. The fixture contains 14,400 translations for two source groups, three locales, and two fields per record, including a body of about 1 KiB. The measurements cover 25 cold dataset projections per size with the database already warm. PHP peak is additional memory above the baseline holding the source fixture.

| Identities | Translation SELECTs | Rows fetched | Median ms | p95 ms | Additional PHP peak MiB |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 1 | 2 | 0.61 | 0.76 | 0.28 |
| 100 | 1 | 200 | 13.14 | 14.99 | 0.92 |
| 500 | 1 | 1,000 | 62.54 | 70.83 | 4.55 |
| 1,200 | 3 | 2,400 | 151.80 | 161.14 | 9.38 |

MySQL `EXPLAIN` selected the dataset key, then named `ix_translation_dataset`, for each query in this 2.x fixture. These timings describe this environment and fixture.

## Build the documentation

Install the pinned Markdown and theme dependencies in an isolated Python environment, then build the site from the repository root.

```sh
python -m venv .venv-docs
. .venv-docs/bin/activate
python -m pip install -r docs/requirements.txt
python -m pip check
python -m mkdocs build --strict
```

Use `python -m mkdocs serve` to preview the navigation and code samples. Pull requests run a read-only strict build. The trusted documentation workflow publishes `develop` as `dev` and release tags as their major/minor version with the `latest` alias using mike.
