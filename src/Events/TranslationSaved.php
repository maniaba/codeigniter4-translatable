<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Events;

use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Enums\TranslationWriteKindEnum;
use Override;

final readonly class TranslationSaved implements TranslationEventInterface
{
    /**
     * @param array<string, list<string>> $fieldsByLocale
     */
    public function __construct(
        public EntityReference $reference,
        public array $fieldsByLocale,
        public TranslationWriteKindEnum $kind,
    ) {
    }

    #[Override]
    public static function name(): string
    {
        return 'translation.saved';
    }
}
