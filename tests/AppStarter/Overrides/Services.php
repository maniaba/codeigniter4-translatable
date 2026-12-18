<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseService;
use Maniaba\Translatable\Config\Services as PackageServices;
use Maniaba\Translatable\TranslationService;

final class Services extends BaseService
{
    public static int $translationCreations = 0;

    public static function translatable(bool $getShared = true): TranslationService
    {
        if ($getShared) {
            return self::getSharedInstance('translatable');
        }

        self::$translationCreations++;

        return PackageServices::translatable(false);
    }
}
