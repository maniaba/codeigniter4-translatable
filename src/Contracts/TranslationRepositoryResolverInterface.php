<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use CodeIgniter\Database\BaseConnection;

/**
 * Supplies the translation store that lives on a source model's connection.
 */
interface TranslationRepositoryResolverInterface
{
    /**
     * Return the repository for the translation table on this exact CI4 connection.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    public function forConnection(BaseConnection $db): TranslationRepositoryInterface;
}
