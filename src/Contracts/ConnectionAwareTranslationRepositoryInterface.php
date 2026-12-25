<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Contracts;

use CodeIgniter\Database\BaseConnection;

interface ConnectionAwareTranslationRepositoryInterface extends TranslationRepositoryInterface
{
    /**
     * Return true when writes participate in transactions on this exact CI4 connection.
     *
     * @param BaseConnection<mixed, mixed> $db
     */
    public function usesConnection(BaseConnection $db): bool;
}
