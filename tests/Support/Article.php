<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Entity\Entity;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Contracts\TranslatableEntityInterface;
use Maniaba\Translatable\Traits\UseTranslatableTrait;

/**
 * @property bool $inspected
 */
#[Translatable(key: 'articles', fields: ['title', 'body'], sourceLocaleField: 'language')]
final class Article extends Entity implements TranslatableEntityInterface
{
    use UseTranslatableTrait;

    protected function getTitle(): string
    {
        return strtoupper($this->attributes['title']);
    }
}
