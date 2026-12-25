<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

enum TranslationStatusEnum: string
{
    case Current = 'current';
    case Stale   = 'stale';
    case Missing = 'missing';
    case Source  = 'source';
}
