<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\TranslationRepositoryResolverInterface;
use Override;

/**
 * Supplies one repository, such as a test double, for every source connection.
 */
final readonly class FixedRepositoryResolver implements TranslationRepositoryResolverInterface
{
    public function __construct(private TranslationRepositoryInterface $repository)
    {
    }

    #[Override]
    public function forConnection(BaseConnection $db): TranslationRepositoryInterface
    {
        return $this->repository;
    }
}
