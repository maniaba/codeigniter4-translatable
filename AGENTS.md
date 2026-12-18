# AGENTS.md

## Package scope

- Build a standalone CodeIgniter 4 library for translating application content. It must work in a clean CI4 app with translations supplied by people, imports, or application code.
- Keep locale selection, fallback, translation storage, and the public read/write API in this package. Use CI4 `lang()` and language files for framework and package messages. [CI4 localization](https://codeigniter4.github.io/userguide/outgoing/localization.html)
- Keep AI Core, Neuron, providers, prompts, and agents outside this package. A future AI extension depends on both this library and AI Core. It generates translations and saves them through this library’s public API. It must use the same write rules as a manual editor or importer.

## Follow the framework and existing packages

Before designing a component, read this repository’s instructions, inspect `composer.json`, and check the relevant upstream documentation and installed source. Verify signatures and behavior against the supported versions. Copy a proven pattern only after checking that it solves the same problem here.

| Reference | Pattern to follow |
|---|---|
| [CodeIgniter 4](https://codeigniter4.github.io/userguide/extending/composer_packages.html) | Composer package structure, module discovery, configuration, services, database access, Spark commands, and test helpers. |
| [CodeIgniter Shield](https://github.com/codeigniter4/shield) | Package setup, application config overrides, localized exceptions, documentation, and CI. Reuse Shield authorization when the host app uses it. |
| [Asset Connect](https://github.com/maniaba/asset-connect) | Configurable database group and table names, thin model and migration base classes, and typed event payloads. Use its public asset API if a requested feature translates files or documents. |
| [CodeIgniter Queue](https://github.com/codeigniter4/queue#basic-usage) | Use native jobs, `service('queue')->push()`, and `queue:work` when a feature needs asynchronous execution. Delegate queue validation and delivery behavior to Queue. |
| [CodeIgniter Tasks](https://github.com/codeigniter4/tasks#defining-tasks) | Use the host app’s scheduler for recurring maintenance or periodic synchronization. Keep schedules under application control. |

Add dependencies only when a requested capability uses them. An optional integration should leave the standalone read/write workflow usable without that integration.

## Implement through native CI4 entry points

- Use `BaseConfig`, `config()`, and `BaseService` for configuration and services. Keep application config exportable with scalars, arrays, and class names. Resolve runtime dependencies through CI4 services or explicit constructor injection. Use native Registrars for contributions, preserve application settings, and keep activation opt-in. When duplicate IDs must be detected, merge a list of declarations and validate it after discovery. [CI4 configuration and Registrars](https://codeigniter4.github.io/userguide/general/configuration.html#registrars)
- Use native Model callbacks for supported lifecycle integration. Register them once through the model’s initialization. Preserve application callbacks, validation, casts, and return values. Avoid overriding `insert()`, `update()`, `delete()`, `do*`, or `__call()` to intercept CRUD. If callbacks cannot cover an operation, expose an explicit service method that the app can call. Document batch, Builder, and disabled-callback paths. [CI4 Model Events](https://codeigniter4.github.io/userguide/models/model.html#model-events)
- Use native CI4 Events for public notifications. Give package events recognizable names and pass a typed event object. Preserve the native array payloads required by CI4 Model callbacks. Emit notifications that claim a successful write after commit.
- Use native Spark commands and CI4 language files for user-facing messages. A setup command may publish a missing config file. Preserve existing files and leave migrations and feature activation to the application.

## Database and translation correctness

- Use Forge for schema, keys, and migrations. Use CI4 Models and Query Builder for data access. Resolve table names and `DBGroup` from package configuration and document that they should be chosen before migrating. Add a `BaseModel` or `BaseMigration` only for actual package-specific reuse. [CI4 Database Forge](https://codeigniter4.github.io/userguide/dbmgmt/forge.html)
- Keep ordinary model queries on the native model or `$model->builder()`. When an independent query needs the registered source table, use a fresh native Builder from the same connection. A cloned or reset model Builder can retain an application-modified `FROM`. Avoid raw SQL, vendor-specific SQL locks, and custom database wrappers. If a supported CI4 API cannot express an operation safely, define an explicit supported path and verify it before widening support.
- Use CI4 transactions. Join the application’s existing transaction on the same connection when writes must commit together. The transaction owner handles commit and rollback. Keep remote calls outside the transaction. When database-backed Queue is used alongside application transactions, configure a separate Queue connection group and verify isolation for regular and failed jobs. [CI4 transactions](https://codeigniter4.github.io/userguide/database/transactions.html)
- Keep original content and manual translations authoritative. Document the locale and fallback rules. Distinguish missing translations, `null`, and an intentionally empty stored value. Keep reads deterministic and leave loaded model entities and dirty tracking intact.
- When a translation is tied to a source version, use a guarded write against the current revision or source hash and preserve manual edits. For background imports, make retries idempotent and pass stable IDs and source versions through the queue. Scope reads and writes to the application’s trusted tenant when multi-tenancy is supported.
- During initial development, keep an unshipped schema coherent in its initial migration. Once a schema has shipped, add forward migrations and test upgrades against the supported starting schema.

## Tests, CI, and documentation

- Test through the public service, model, or Spark entry point consumers use. Use PHPUnit and CI4 test helpers where relevant. Cover fallback, preservation of originals and manual values, duplicate submissions, rollback, and stale writes where those behaviors are supported. Test concurrency on the actual database driver involved.
- Verify Composer installation in a clean CI4 AppStarter app. Exercise discovery, application config overrides, and CI4 config caching. Test the declared PHP range and lowest and current dependency combinations. Claim support for a database driver only after its integration tests pass.
- Follow Shield and Asset Connect for workflow structure. Use Composer validation and audit, PHPUnit, PHPStan, Rector dry-run, and the CI4 coding standard. Add Psalm, mutation testing, or architecture checks when they serve a defined purpose. Verify the minimum dependency versions and run the checks from a clean checkout. [Shield workflows](https://github.com/codeigniter4/shield/tree/develop/.github/workflows) · [Asset Connect workflows](https://github.com/maniaba/asset-connect/tree/develop/.github/workflows)
- Document public behavior, setup, supported write paths, and compatibility changes. Keep one `docs/requirements.txt` if using MkDocs. Run a strict build in read-only PR checks and keep trusted versioned publication in a separate workflow.

## Work and commits

- Make routine, reversible changes independently. Keep each change focused on the requested behavior. Add a wrapper, interface, or override only when it solves a concrete limitation that the installed framework or an existing package cannot handle. Record the reason and test the difference.
- Preserve existing user work. Ask for explicit approval before deleting files or data, running destructive Git operations, or force-pushing. Reuse approval already given for the same action and scope. Explain the concrete action, purpose, and consequences before asking. A general request to finish is insufficient, and equivalent commands or tools require the same approval.
- After verification, make a local commit for each completed phase or independent fix. Stage only its files. Report what passed and any relevant check you could not run. Keep this file as the source of agent instructions and link to it from other agent entry files if needed.
