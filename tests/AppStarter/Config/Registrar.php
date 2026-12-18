<?php

declare(strict_types=1);

namespace Config;

final class Registrar
{
    /**
     * @return array{fallbackLocales: array{en: list<string>}}
     */
    public static function Translatable(): array
    {
        return ['fallbackLocales' => ['en' => ['de']]];
    }
}
