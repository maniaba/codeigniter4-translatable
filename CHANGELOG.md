# Changelog

## Unreleased

- Add manual translation reads, writes and deletion with source identity and fingerprint validation.
- Add deferred dataset localization for CI4 models, entities and explicit result sets.
- Add MySQL integration tests, clean AppStarter installation checks and versioned documentation.
- Declare translation sources directly on CI4 models and resolve service references from their model classes.
- Register the translation callback automatically when the model trait is used.
- Add one-shot model writes with translations for multiple locales.
- Save an edited entity through the model's `saveLocalized()` method, using the same locale resolution as localized reads.
- Add model methods to delete one translated field or one locale for a source record.
- Add model equality and LIKE filters for stored translations using correlated EXISTS queries.
- Inspect exact-locale coverage and filter records by the presence or absence of stored translations.
- Validate translation submissions with CI4 field rules, optional model-rule reuse and locale overrides.
- Add create-only writes and version-checked edits to protect existing translations.
- Pass the declared primary-key type to custom repositories and expose optional SQL filter and shared-connection capabilities.
- Add typed CI4 events for successful saves and deletes after storage commits.
- Share storage configuration through abstract model and migration classes.
- Compare integer or text primary keys directly against the matching indexed translation column on a shared connection. Add a development Spark command to verify column and index compatibility.
- Expand the installation, editing, localization, and database guides and add a searchable API reference.
