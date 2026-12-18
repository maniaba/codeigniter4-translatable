<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Translatable
{
    /**
     * @param list<string> $fields
     */
    public function __construct(
        public string $key,
        public array $fields,
        public ?string $sourceLocale = null,
        public ?string $sourceLocaleField = null,
    ) {
    }
}
