<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/** @internal */
final class Locales
{
    /** @var list<string> */
    private readonly array $allowed;

    public function __construct(Translatable $config)
    {
        $this->allowed = array_map(self::canonical(...), $config->supportedLocales);
    }

    public static function canonical(string $locale): string
    {
        $tag = str_replace('_', '-', $locale);
        if (strlen($tag) > 64 || preg_match(
            '/\A([a-z]{2,8})(?:-([a-z]{4}))?(?:-([a-z]{2}|[0-9]{3}))?((?:-(?:[a-z0-9]{5,8}|[0-9][a-z0-9]{3}))*)\z/i',
            $tag,
            $parts,
        ) !== 1) {
            throw InvalidTranslation::because('invalidLocale', [$locale]);
        }

        $variants = $parts[4] === '' ? [] : explode('-', strtolower(substr($parts[4], 1)));
        if (count(array_unique($variants)) !== count($variants)) {
            throw InvalidTranslation::because('invalidLocale', [$locale]);
        }

        return implode('-', array_filter([
            strtolower($parts[1]),
            ucfirst(strtolower($parts[2])),
            strtoupper($parts[3]),
            ...$variants,
        ], static fn (string $part): bool => $part !== ''));
    }

    public function target(string $locale): string
    {
        $tag = self::canonical($locale);
        if ($this->allowed !== [] && ! in_array($tag, $this->allowed, true)) {
            throw InvalidTranslation::because('unsupportedLocale', [$tag]);
        }

        return $tag;
    }
}
