<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

enum LikeSide: string
{
    case Both   = 'both';
    case Before = 'before';
    case After  = 'after';
    case None   = 'none';
}
