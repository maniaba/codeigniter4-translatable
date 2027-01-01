<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Attributes;

use Attribute;
use CodeIgniter\Model;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

/**
 * @phpstan-type FieldValidationRule string|list<string>|array{rules: string|list<string>, label?: string, errors?: array<string, string>}
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Translatable
{
    /**
     * @param list<string>                                      $fields
     * @param class-string<Model>|null                          $aliasOf
     * @param array{class-string, string}|string|null           $sourceFactory
     * @param array{class-string, string}|string|null           $sourceScope
     * @param array<string, FieldValidationRule>                $validationRules
     * @param array<string, array<string, FieldValidationRule>> $localeValidationRules
     * @param list<string>                                      $nullableSourceFields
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
        public bool $useModelValidationRules = false,
        public array $validationRules = [],
        public array $localeValidationRules = [],
        public array $nullableSourceFields = [],
    ) {
    }
}
