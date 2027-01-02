<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use CodeIgniter\Events\Events;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use WeakReference;

/**
 * Collects the missing and stale translations requested during one HTTP request or command.
 */
final class RequestedTranslationCollector
{
    /**
     * Collectors holding entries, so the end of a request flushes them without resolving any service.
     *
     * @var array<int, WeakReference<self>>
     */
    private static array $active = [];

    /**
     * @var array<string, RequestedTranslation>
     */
    private array $pending = [];

    private bool $dispatching = false;

    public function __construct(
        private readonly int $limit,
    ) {
        if ($limit < 1) {
            throw InvalidTranslation::because('invalidConfig', ['requestedTranslationsLimit']);
        }
    }

    /**
     * Send the entries of every collector that holds any and return their total number.
     * The package calls this after each HTTP request and Spark command.
     */
    public static function flushAll(): int
    {
        $sent = 0;

        foreach (self::$active as $id => $reference) {
            $collector = $reference->get();
            if ($collector === null) {
                unset(self::$active[$id]);

                continue;
            }

            $sent += $collector->flush();
        }

        return $sent;
    }

    /**
     * @internal Whether any listener would receive the collected translations.
     *
     * CI4 loads the discovered Config/Events files on its first trigger, pre_system or pre_command.
     */
    public function listening(): bool
    {
        return Events::listeners(TranslationsRequested::name()) !== [];
    }

    /**
     * @internal Called by TranslationDataset when a read misses the current translation.
     */
    public function record(RequestedTranslation $translation): void
    {
        // A listener that reads translations while handling the event must not queue or dispatch them again.
        if ($this->dispatching) {
            return;
        }

        $key = $this->key($translation->reference, $translation->field, $translation->locale);

        // A later read of the same field and locale describes the newest state.
        unset($this->pending[$key]);
        $this->pending[$key]                = $translation;
        self::$active[spl_object_id($this)] = WeakReference::create($this);

        if (count($this->pending) >= $this->limit) {
            $this->flush();
        }
    }

    /**
     * @internal Called by TranslationDataset when a later read needs no translation work.
     */
    public function forget(EntityReference $reference, string $field, string $locale): void
    {
        if (! $this->dispatching) {
            unset($this->pending[$this->key($reference, $field, $locale)]);
        }
    }

    /**
     * Send the collected translations in one TranslationsRequested event and return their number.
     */
    public function flush(): int
    {
        unset(self::$active[spl_object_id($this)]);
        if ($this->pending === []) {
            return 0;
        }

        $translations  = array_values($this->pending);
        $this->pending = [];

        // Entries are cleared first so a listener exception never resends them, and collection resumes afterwards.
        $this->dispatching = true;

        try {
            Events::trigger(TranslationsRequested::name(), new TranslationsRequested($translations));
        } finally {
            $this->dispatching = false;
        }

        return count($translations);
    }

    private function key(EntityReference $reference, string $field, string $locale): string
    {
        return json_encode([$reference->dbConnection, $reference->entityType, $reference->entityId, $field, $locale], JSON_THROW_ON_ERROR);
    }
}
