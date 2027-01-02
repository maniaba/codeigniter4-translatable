<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use CodeIgniter\Events\Events;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/**
 * Collects the missing and stale translations requested during one HTTP request or command.
 */
final class RequestedTranslationCollector
{
    /**
     * @var array<string, RequestedTranslation>
     */
    private array $pending = [];

    public function __construct(
        private readonly int $limit,
    ) {
        if ($limit < 1) {
            throw InvalidTranslation::because('invalidConfig', ['requestedTranslationsLimit']);
        }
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
        $reference = $translation->reference;
        $key       = json_encode([$reference->dbConnection, $reference->entityType, $reference->entityId, $translation->field, $translation->locale], JSON_THROW_ON_ERROR);

        // A later read of the same field and locale describes the newest state.
        unset($this->pending[$key]);
        $this->pending[$key] = $translation;

        if (count($this->pending) >= $this->limit) {
            $this->flush();
        }
    }

    /**
     * Send the collected translations in one TranslationsRequested event and return their number.
     */
    public function flush(): int
    {
        if ($this->pending === []) {
            return 0;
        }

        $translations  = array_values($this->pending);
        $this->pending = [];

        Events::trigger(TranslationsRequested::name(), new TranslationsRequested($translations));

        return count($translations);
    }
}
