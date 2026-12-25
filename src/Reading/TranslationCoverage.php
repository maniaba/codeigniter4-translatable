<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use Maniaba\Translatable\Enums\TranslationStatusEnum;

final readonly class TranslationCoverage
{
    public function __construct(
        public string $requestedLocale,
        public TranslationStatusEnum $status,
        public string $displayLocale,
    ) {
    }
}
