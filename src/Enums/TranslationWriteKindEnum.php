<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

enum TranslationWriteKindEnum: string
{
    case Upserted = 'upserted';
    case Created  = 'created';
    case Updated  = 'updated';
}
