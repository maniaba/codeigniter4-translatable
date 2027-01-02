<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

/**
 * A translation store whose column holds fewer bytes than the service's maxValueBytes may allow.
 */
interface ValueLimitedTranslationRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * The largest translated value in bytes that this store holds, or null when only maxValueBytes applies.
     */
    public function valueByteLimit(): ?int;
}
