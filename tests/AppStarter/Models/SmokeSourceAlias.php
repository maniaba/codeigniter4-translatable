<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable;

#[Translatable(aliasOf: SmokeSource::class)]
final class SmokeSourceAlias extends Model
{
    protected $table = 'smoke_source';
}
