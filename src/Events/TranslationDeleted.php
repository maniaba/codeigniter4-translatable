<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Events;

use Maniaba\Translatable\Definition\EntityReference;
use Override;

final readonly class TranslationDeleted implements TranslationEventInterface
{
    public function __construct(
        public EntityReference $reference,
        public ?string $locale,
        public ?string $field,
        public int $affectedRows,
    ) {
    }

    #[Override]
    public static function name(): string
    {
        return 'translation.deleted';
    }
}
