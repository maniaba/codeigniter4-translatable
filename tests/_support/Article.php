<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Entity\Entity;
use Maniaba\Translatable\Traits\UseTranslatableTrait;

/**
 * @property bool $inspected
 */
final class Article extends Entity
{
    use UseTranslatableTrait;

    protected function getTitle(): string
    {
        return strtoupper($this->attributes['title']);
    }
}
