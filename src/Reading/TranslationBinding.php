<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Reading;

use Maniaba\Translatable\Definition\EntityReference;

/**
 * @internal
 */
final readonly class TranslationBinding
{
    public function __construct(public EntityReference $reference, public TranslationDataset $dataset)
    {
    }

    /**
     * @return array{}
     */
    public function __serialize(): array
    {
        return [];
    }

    /**
     * @param array{} $data
     */
    public function __unserialize(array $data): void
    {
        // A deserialized entity has no live source snapshot or storage dependency.
    }
}
