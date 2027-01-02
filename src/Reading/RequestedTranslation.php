<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Enums\TranslationStatusEnum;

/**
 * A translation that a read requested but could not serve as current.
 */
final readonly class RequestedTranslation
{
    /**
     * @param TranslationStatusEnum $status        Missing or Stale for the requested locale.
     * @param string                $sourceHash    Fingerprint of the original seen by the read.
     * @param string|null           $storedVersion Version of the stale row, always set for Stale, or null when the translation is missing.
     */
    public function __construct(
        public EntityReference $reference,
        public string $field,
        public string $locale,
        public TranslationStatusEnum $status,
        public string $sourceLocale,
        public string $sourceHash,
        public ?string $storedVersion,
    ) {
    }
}
