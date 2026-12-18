<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(fields: ['title', 'body'], sourceLocaleField: 'language')]
class ErpModel extends PortalModel
{
    protected $DBGroup = 'erp';
}
