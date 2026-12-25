<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Exceptions;

use Throwable;

final class TranslationValidationFailed extends TranslationException
{
    /**
     * @param array<string, string> $errors
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly string $locale = '',
        public readonly array $errors = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @param array<string, string> $errors
     */
    public static function forLocale(string $locale, array $errors): self
    {
        return new self(lang('Translatable.translationValidationFailed', [$locale]), locale: $locale, errors: $errors);
    }
}
