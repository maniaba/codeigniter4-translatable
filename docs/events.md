# Translation events

Subscribe to translation changes with CI4's native `Events` class. The service sends one typed event per affected source record after translation storage commits. A multi-field or multi-locale write for one record sends one event. A [multi-record batch](writing.md#save-multiple-records) sends its events after the entire batch commits, one per saved ID and guard type: `Upserted` for unguarded fields, `Created` for null version guards and `Updated` for version tokens.

| Name | Payload | When it is sent |
| --- | --- | --- |
| `translation.saved` | `TranslationSaved` | A translation write stores at least one field. Covers service writes, `saveLocalized()` in a target locale, and `withTranslations()`. |
| `translation.deleted` | `TranslationDeleted` | A service or model delete actually removes translation rows. |
| `translation.requested` | `TranslationsRequested` | A read during the request or command missed the current translation. Sent once at its end. See [Requested translations](#requested-translations). Since 2.1.0. |

## Register listeners

Add listeners to the application's `app/Config/Events.php`.

```php
use CodeIgniter\Events\Events;
use Maniaba\Translatable\Events\TranslationDeleted;
use Maniaba\Translatable\Events\TranslationSaved;

Events::on(TranslationSaved::name(), static function (TranslationSaved $event): void {
    log_message('info', 'Translations saved for {type} {id}', [
        'type' => $event->reference->entityType,
        'id'   => $event->reference->entityId,
    ]);
});

Events::on(TranslationDeleted::name(), static function (TranslationDeleted $event): void {
    log_message('info', 'Removed {count} translations for {type} {id}', [
        'count' => $event->affectedRows,
        'type'  => $event->reference->entityType,
        'id'    => $event->reference->entityId,
    ]);
});
```

`TranslationSaved` provides the registered source reference and a locale-to-fields map in `fieldsByLocale`. Its `kind` is `TranslationWriteKindEnum::Upserted` for ordinary saves, `Created` for a successful `putIfMissing()`, or `Updated` for a successful version-checked `put()`. An upsert batch can contain both newly inserted and updated fields.

`TranslationDeleted` provides the source reference, the requested `locale` and `field`, and `affectedRows`. `deleteBatch()` triggers one event for each removed field, with `affectedRows` set to 1. A null field means the delete covered all fields in the selected locale. A null locale means it covered all locales for that reference. Use the payload to invalidate application caches or audit the affected identity without including translation text in the notification.

## Transaction timing

With `withTranslations()`, listeners run after both the original and translations commit. With a custom repository resolver that stores translations on another connection, the source commits first and listeners run after the translation commit. For an application-owned transaction, publish any application notification after the application commits. CI4 provides no event for the end of that transaction through the native transaction API.

Listeners run synchronously. A listener exception can propagate after the data has committed, so handle recoverable listener errors in the application listener.

The built-in SQL repository supports post-commit notifications from the service. A custom store implements [`CommitAwareTranslationRepositoryInterface`](reference.md#storage-extension) to publish after its actual commit.

## Requested translations

`translation.requested` reports which translations the application actually needed, so a queued job can translate those instead of every record. It is collected only while a listener is registered; without one, reads record nothing.

A read records a field when it displays a value for a target locale whose own translation is missing or stale. This covers the entity methods `getTranslation()`, `translated()` and `toLocalizedArray()`, and the dataset methods `getTranslation()` and `localized()`. It records the requested locale even when a fallback locale supplied the displayed text. The following reads record nothing:

- `coverage()` and `translationCoverage()`, so an editor overview of many locales does not count as a request;
- a read in the record's source locale;
- an original that is `null` or an empty string;
- a stale row whose `version` is not the 32-character hexadecimal token the guarded write expects. A custom store that returns stale rows without that token leaves those fields to editors, because a write without the version guard could overwrite a later manual edit;
- a read inside a `translation.requested` listener, so a listener that checks a field again is not dispatched recursively;
- SQL from `localizedValue()` and `translationExists()`, because the database resolves those values.

Each field and locale is reported once per collection. A repeated read keeps the newest state, and a later display read that finds the current translation, for example after `refresh()`, withdraws the pending entry. The package registers listeners for CI4's `post_system` and `post_command` events that send the collected entries in one `TranslationsRequested` event. `post_system` runs before CI4 sends the response, so keep the listener short: store the entries or push a queue job, and translate in the job.

```php
use CodeIgniter\Events\Events;
use Maniaba\Translatable\Events\TranslationsRequested;

Events::on(TranslationsRequested::name(), static function (TranslationsRequested $event): void {
    foreach ($event->translations as $requested) {
        // $requested->reference, field, locale, status, sourceLocale, sourceHash, storedVersion
    }
});
```

Each entry is a `Maniaba\Translatable\Reading\RequestedTranslation`:

| Property | Content |
| --- | --- |
| `reference` | Source `EntityReference`. Its `modelClass` names the registered model. |
| `field`, `locale` | Translatable field and canonical requested locale. |
| `status` | `TranslationStatusEnum::Missing` or `TranslationStatusEnum::Stale`. |
| `sourceLocale` | Language of the original that was read. |
| `sourceHash` | [Fingerprint](reference.md#values-and-freshness) of that original. |
| `storedVersion` | `version` of the stale row, always set for `Stale`, or `null` for a missing translation. |

The payload carries no original or translated text. A job reloads the current original, translates it, and writes with the reported guards: `put($reference, $locale, $field, $value, $sourceHash, $storedVersion)` for a stale row, or `putIfMissing($reference, $locale, $field, $value, $sourceHash)` for a missing one. A `putBatch()` call takes the same values in `expectedSourceHashes` and `expectedVersions`. If an editor or another job wrote the field first, or the original changed after the read, the write raises `TranslationVersionConflict` or `SourceRevisionConflict`, or `putIfMissing()` returns `null`. The manual value is preserved. Deduplicate entries across requests in the application, for example with a cache key or a unique key in its own demand table.

A long-running process has no `post_system` event and reaches `post_command` only when the command exits. A queue worker should call `service('translatable')->flushRequestedTranslations()` at the end of each job. When the collection reaches `requestedTranslationsLimit` entries (1000 by default), it is sent immediately and collection starts again. The entries are cleared before listeners run, so a listener exception does not resend them, and collection resumes after it.

`service('translatable')` shares one collector, the `translatableRequests` service, with the package's service factory. A `TranslationService` constructed directly without a collector uses its own, limited by the `requestedTranslationsLimit` of the config passed to it. The end-of-request flush sends the entries of every collector that holds any, without resolving a service, so it also works when CI4 service discovery is disabled.

The package's `Config/Events.php` registers that flush through CI4 event discovery. If the application disables discovery for events or for this package, add the same listeners to `app/Config/Events.php`:

```php
use Maniaba\Translatable\Reading\RequestedTranslationCollector;

Events::on('post_system', [RequestedTranslationCollector::class, 'flushAll']);
Events::on('post_command', [RequestedTranslationCollector::class, 'flushAll']);
```
