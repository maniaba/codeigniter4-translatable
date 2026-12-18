<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Exceptions;

use RuntimeException;
use Throwable;

/**
 * @phpstan-consistent-constructor
 */
class TranslationException extends RuntimeException
{
    /**
     * @param list<string> $arguments
     */
    final public static function because(string $message, array $arguments = [], ?Throwable $previous = null): static
    {
        return new static(lang('Translatable.' . $message, $arguments), 0, $previous);
    }
}
