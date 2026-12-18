# Changelog

## Unreleased

- Add manual translation reads, writes and deletion with source identity and fingerprint validation.
- Add deferred dataset localization for CI4 models, entities and explicit result sets.
- Add MySQL integration tests, clean AppStarter installation checks and versioned documentation.
- Declare translation sources directly on CI4 models and resolve service references from their model classes.
- Register the translation callback automatically when the model trait is used.
- Add one-shot model writes with translations for multiple locales.
- Add model methods to delete one translated field or one locale for a source record.
- Add model equality and LIKE filters for stored translations using correlated EXISTS queries.
- Share storage configuration through abstract model and migration classes, and support translation filters across database groups on the same MySQL server.
