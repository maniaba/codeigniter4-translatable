<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Definition;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;

final readonly class TranslationFilterSource
{
    /**
     * @param BaseConnection<mixed, mixed> $database
     */
    public function __construct(
        public BaseConnection $database,
        public string $dbConnection,
        public string $entityType,
        public string $table,
        public string $primaryKey,
        public PrimaryKeyTypeEnum $primaryKeyType,
    ) {
    }
}
