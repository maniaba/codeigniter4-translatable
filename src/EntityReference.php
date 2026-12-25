<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Database\RawSql;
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
        public string $primaryKeyType = 'integer',
    ) {
        self::assertIdentifier($dbConnection, 'db_connection', 64);
        self::assertIdentifier($entityType, 'entity_type');
        self::assertIdentifier($entityId, 'entity_id');
        self::idColumn($primaryKeyType);
    }

    /**
     * @internal
     */
    public static function idColumn(string $primaryKeyType): string
    {
        return match ($primaryKeyType) {
            'integer' => 'entity_id',
            'string'  => 'entity_id_string',
            default   => throw InvalidTranslation::because('invalidIdentifier', ['primaryKeyType']),
        };
    }

    /**
     * @internal
     */
    public static function canonicalInteger(int|string $id): string
    {
        $value = (string) $id;
        if (preg_match('/\A-?[0-9]{1,128}\z/', $value) !== 1) {
            throw InvalidTranslation::because('invalidIdentifier', ['entity_id']);
        }

        $digits = ltrim($value, '-0');

        return $digits === '' ? '0' : (str_starts_with($value, '-') ? '-' : '') . $digits;
    }

    /**
     * @internal
     */
    public static function integerForQuery(string $id, string $driver): RawSql
    {
        if ($id !== self::canonicalInteger($id)) {
            throw InvalidTranslation::because('invalidIdentifier', ['entity_id']);
        }

        $negative = str_starts_with($id, '-');
        $digits   = $negative ? substr($id, 1) : $id;
        $limit    = $negative
            ? '9223372036854775808'
            : (in_array($driver, ['MySQLi', 'OCI8'], true) ? '18446744073709551615' : '9223372036854775807');

        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw InvalidTranslation::because('integerIdRange', [$id, $driver]);
        }

        // CI4 binds PHP strings as quoted text. A validated numeric literal preserves
        // the exact integer even when it cannot be represented as a PHP int.
        return new RawSql($id);
    }

    /**
     * @internal
     */
    public function idForQuery(string $driver): RawSql|string
    {
        return $this->primaryKeyType === 'integer' ? self::integerForQuery($this->entityId, $driver) : $this->entityId;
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
