# Translation events

Subscribe to translation changes with CI4's native `Events` class. The service sends one typed event per affected source record after translation storage commits. A multi-field or multi-locale write for one record sends one event. A [multi-record batch](writing.md#save-multiple-records) sends its events after the entire batch commits, one per saved ID and guard type: `Upserted` for unguarded fields, `Created` for null version guards and `Updated` for version tokens.

| Name | Payload | When it is sent |
| --- | --- | --- |
| `translation.saved` | `TranslationSaved` | A translation write stores at least one field. Covers service writes, `saveLocalized()` in a target locale, and `withTranslations()`. |
| `translation.deleted` | `TranslationDeleted` | A service or model delete actually removes translation rows. |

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

With `withTranslations()` on one shared connection, listeners run after both the original and translations commit. With separate connections, the source commits first and listeners run after the translation commit. For an application-owned transaction, publish any application notification after the application commits. CI4 provides no event for the end of that transaction through the native transaction API.

Listeners run synchronously. A listener exception can propagate after the data has committed, so handle recoverable listener errors in the application listener.

The built-in SQL repository supports post-commit notifications from the service. A custom store implements [`CommitAwareTranslationRepositoryInterface`](reference.md#storage-extension) to publish after its actual commit.
