<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Events;

use Maniaba\Translatable\Reading\RequestedTranslation;
use Override;

final readonly class TranslationsRequested implements TranslationEventInterface
{
    /**
     * @param list<RequestedTranslation> $translations
     */
    public function __construct(
        public array $translations,
    ) {
    }

    #[Override]
    public static function name(): string
    {
        return 'translation.requested';
    }
}
