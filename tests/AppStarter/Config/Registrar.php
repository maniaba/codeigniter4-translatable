<?php

declare(strict_types=1);

namespace Config;

use App\Models\SmokeSource;

final class Registrar
{
    /**
     * @return array{entities: list<array{model: class-string<SmokeSource>, fields: list<string>}>}
     */
    public static function Translatable(): array
    {
        return ['entities' => [['model' => SmokeSource::class, 'fields' => ['title']]]];
    }
}
