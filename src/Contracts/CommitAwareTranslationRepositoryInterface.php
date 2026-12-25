<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use Closure;

interface CommitAwareTranslationRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Run the notification only after the preceding write commits.
     * A repository may leave notifications for caller-owned transactions to the caller.
     *
     * @param Closure(): void $notify
     */
    public function afterCommit(Closure $notify): void;
}
