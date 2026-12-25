<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

enum StalePolicyEnum: string
{
    case Fallback = 'fallback';
    case UseStale = 'use_stale';
}
