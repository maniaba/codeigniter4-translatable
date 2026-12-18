<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Model;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

final readonly class EntityReference
{
    /**
     * @param class-string<Model>|null $modelClass
     */
    public function __construct(
        public string $dbConnection,
        public string $entityType,
        public string $entityId,
        public ?string $modelClass = null,
    ) {
        self::assertIdentifier($dbConnection, 'db_connection', 64);
        self::assertIdentifier($entityType, 'entity_type');
        self::assertIdentifier($entityId, 'entity_id');
    }

    /**
     * @internal
     */
    public static function assertIdentifier(string $value, string $component, int $limit = 128): void
    {
        if (! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit
                                                 || $value === '' || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}/u', $value) === 1
        ) {
            throw InvalidTranslation::because('invalidIdentifier', [$component]);
        }
    }
}
