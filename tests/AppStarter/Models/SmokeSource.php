<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class SmokeSource extends Model
{
    protected $table         = 'smoke_source';
    protected $allowedFields = ['title'];
}
