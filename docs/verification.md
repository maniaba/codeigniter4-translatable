# Verification

The CI matrix covers PHP 8.3 through 8.5 with a MySQL 8.4 service, two source databases, and separate translation storage. CI4 4.7.7 requires Laminas Escaper 2.18.0, which currently permits PHP through 8.5. Local runs passed on PHP 8.3.35 and PHP 8.5.9 with CI4 4.7.7 and MySQL 8.4.10. PHP 8.3.35 also passed against MySQL 9.7.4 and with the lowest Composer dependency combination on MySQL 8.4.10. Use an isolated test instance with empty `translatable_portal`, `translatable_erp`, and `translatable_storage` databases. The tests create tables with randomized prefixes.

The indexed filter matrix runs through CI4 on MySQL, SQLite, PostgreSQL 16, SQL Server 2025 and Oracle Database 23 Free. It checks the key schema, reads and writes both identifier types and verifies the chosen translation index in the query plans for equality and LIKE filters. PostgreSQL, SQL Server, Oracle and SQLite use application-managed fixture schemas.

```sh
TRANSLATABLE_MYSQL_HOST=127.0.0.1 TRANSLATABLE_MYSQL_USER=root composer test -- --fail-on-skipped
```

Use `TRANSLATABLE_MYSQL_SOCKET` instead of host for a local socket. Set `TRANSLATABLE_MYSQL_PORT` and `TRANSLATABLE_MYSQL_PASSWORD` as needed. The same environment runs the package discovery, migration, Registrar and config-cache smoke test with `bash tests/AppStarter/smoke.sh`.

Run the index-plan integration test with the matching PHP extension and a disposable database. Omit the driver setting to use SQLite in memory.

```sh
TRANSLATABLE_FILTER_DRIVER=Postgre TRANSLATABLE_FILTER_USER=postgres \
  TRANSLATABLE_FILTER_PASSWORD=fixture TRANSLATABLE_FILTER_PORT=5432 \
  vendor/bin/phpunit tests/Integration/IndexedTranslationFiltersTest.php
```

The database name defaults to `translations`. Set `TRANSLATABLE_FILTER_DATABASE` to override it or `TRANSLATABLE_FILTER_DSN` for an Oracle connect string. The SQL Server fixture account needs permission to create tables and inspect execution plans.

With 500 identities per chunk, the tests assert zero translation SELECTs for original-only access, one for 100 records in one locale, and three for 1,200 records. Negative results share the same cache. Additional source groups and required fallback locales load separately. The concurrent write test submits overlapping field maps using independent PHP processes and confirms that the final rows match a complete submission.

## Local MySQL 8.4 profile

Measured on MySQL 8.4.10 and PHP 8.3.35 using a private Unix socket. The fixture contains 14,400 translations for two source groups, three locales, and two fields per record, including a body of about 1 KiB. The measurements cover 25 cold dataset projections per size with the database already warm. PHP peak is additional memory above the baseline holding the source fixture.

| Identities | Translation SELECTs | Rows fetched | Median ms | p95 ms | Additional PHP peak MiB |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 1 | 2 | 0.61 | 0.76 | 0.28 |
| 100 | 1 | 200 | 13.14 | 14.99 | 0.92 |
| 500 | 1 | 1,000 | 62.54 | 70.83 | 4.55 |
| 1,200 | 3 | 2,400 | 151.80 | 161.14 | 9.38 |

MySQL `EXPLAIN` selected `ix_translation_dataset` for each query in this fixture. These timings describe this environment and fixture.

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
