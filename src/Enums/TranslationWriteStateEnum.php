<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

/**
 * @internal
 */
enum TranslationWriteStateEnum
{
    case Idle;
    case Pending;
    case Started;
}
