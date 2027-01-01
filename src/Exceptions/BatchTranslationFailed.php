<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Exceptions;

use Throwable;

final class BatchTranslationFailed extends TranslationException
{
    /**
     * @param list<string> $fields
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly string $entityId = '',
        public readonly array $fields = [],
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @param list<string> $fields
     */
    public static function forRecord(string $id, array $fields, TranslationException $cause): self
    {
        if ($cause instanceof TranslationValidationFailed) {
            $fields = array_keys($cause->errors);
        }

        return new self(
            lang('Translatable.batchRecordFailure', [$id, implode(', ', $fields), $cause->getMessage()]),
            previous: $cause,
            entityId: $id,
            fields: $fields,
        );
    }
}
