<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Attributes;

use Attribute;
use CodeIgniter\Model;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Translatable
{
    /**
     * @param list<string>                            $fields
     * @param class-string<Model>|null                $aliasOf
     * @param array{class-string, string}|string|null $sourceFactory
     * @param array{class-string, string}|string|null $sourceScope
     */
    public function __construct(
        public ?string $key = null,
        public array $fields = [],
        public ?string $sourceLocale = null,
        public ?string $sourceLocaleField = null,
        public ?PrimaryKeyTypeEnum $primaryKeyType = null,
        public ?string $sourceConnection = null,
        public array|string|null $sourceFactory = null,
        public array|string|null $sourceScope = null,
        public ?string $aliasOf = null,
    ) {
    }
}
