# Verification

The CI matrix covers PHP 8.3 through 8.6 with a MySQL 8.4 service, two source databases, and separate translation storage. Local runs passed on PHP 8.3.35 and PHP 8.5.9 with CI4 4.7.7 and MySQL 8.4.10. PHP 8.3.35 also passed against MySQL 9.7.4 and with the lowest Composer dependency combination on MySQL 8.4.10. Use an isolated test instance with empty `translatable_portal`, `translatable_erp`, and `translatable_storage` databases. The tests create tables with randomized prefixes.

```sh
TRANSLATABLE_MYSQL_HOST=127.0.0.1 TRANSLATABLE_MYSQL_USER=root composer test -- --fail-on-skipped
```

Use `TRANSLATABLE_MYSQL_SOCKET` instead of host for a local socket. Set `TRANSLATABLE_MYSQL_PORT` and `TRANSLATABLE_MYSQL_PASSWORD` as needed. The same environment runs the package discovery, migration, Registrar and config-cache smoke test with `bash tests/AppStarter/smoke.sh`.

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
