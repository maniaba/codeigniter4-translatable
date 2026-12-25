<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Locale;

use Config\App;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/**
 * @internal
 */
final class Locales
{
    /**
     * @var list<string>
     */
    private readonly array $allowed;

    /**
     * @var array<string, list<string>>
     */
    private array $fallbacks = [];

    public function __construct(private readonly Translatable $config)
    {
        $this->allowed = array_map(self::canonical(...), $config->supportedLocales);

        foreach ($config->fallbackLocales as $locale => $fallbacks) {
            $tag = $this->target((string) $locale);
            if (isset($this->fallbacks[$tag]) || ! is_array($fallbacks) || ! array_is_list($fallbacks) || count($fallbacks) > 16) {
                throw InvalidTranslation::because('invalidFallbacks');
            }

            $this->fallbacks[$tag] = array_values(array_unique(array_map($this->target(...), $fallbacks)));
        }

        $active  = [];
        $checked = [];

        foreach (array_keys($this->fallbacks) as $locale) {
            $this->checkCycles($locale, $active, $checked);
        }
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

    public function resolve(?string $locale): string
    {
        return self::canonical($locale ?? $this->config->defaultLocale
            ?? (is_cli() ? config(App::class)->defaultLocale : service('request')->getLocale()));
    }

    /**
     * @return list<string>
     */
    public function fallbacks(string $locale): array
    {
        return $this->fallbacks[$locale] ?? [];
    }

    /**
     * @param array<string, true> $active
     * @param array<string, true> $checked
     */
    private function checkCycles(string $locale, array &$active, array &$checked): void
    {
        if (isset($checked[$locale])) {
            return;
        }
        if (isset($active[$locale])) {
            throw InvalidTranslation::because('invalidFallbacks');
        }

        $active[$locale] = true;

        foreach ($this->fallbacks($locale) as $fallback) {
            $this->checkCycles($fallback, $active, $checked);
        }
        unset($active[$locale]);
        $checked[$locale] = true;
    }
}
