<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Config\BaseService;
use Maniaba\Translatable\Models\TranslationModel;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Maniaba\Translatable\TranslationService;

class Services extends BaseService
{
    public static function translatable(bool $getShared = true): TranslationService
    {
        if ($getShared) {
            return static::getSharedInstance('translatable');
        }

        /** @var Translatable $config */
        $config = config('Translatable');

        return new TranslationService(new TranslationRepository(new TranslationModel($config)), $config);
    }
}
