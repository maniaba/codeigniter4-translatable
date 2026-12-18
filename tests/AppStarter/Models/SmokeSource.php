<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(fields: ['title'])]
final class SmokeSource extends Model
{
    use UseTranslatableModelTrait;

    protected $table         = 'smoke_source';
    protected $allowedFields = ['title'];
}
