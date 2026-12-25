<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(
    fields: ['title', 'body'],
    sourceLocaleField: 'language',
    sourceScope: [self::class, 'englishSourceScope'],
)]
final class ScopedPortalModel extends PortalModel
{
    /**
     * @param BaseBuilder<BaseConnection<mixed, mixed>> $builder
     */
    public static function englishSourceScope(BaseBuilder $builder): void
    {
        $builder->where('language', 'en');
    }
}
