<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Config\Database;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(
    fields: ['title', 'body'],
    sourceLocaleField: 'language',
    sourceConnection: 'erp-catalog',
    sourceFactory: [self::class, 'forErpStorage'],
)]
final class InjectedPortalModel extends PortalModel
{
    public static function forErpStorage(): self
    {
        return new self(Database::connect('erp'));
    }
}
