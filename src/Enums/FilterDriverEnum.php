<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Enums;

/**
 * @internal CI4 drivers with tested translation filters.
 */
enum FilterDriverEnum: string
{
    case MySQLi  = 'MySQLi';
    case SQLite3 = 'SQLite3';
    case Postgre = 'Postgre';
    case SQLSRV  = 'SQLSRV';
    case OCI8    = 'OCI8';

    /**
     * CI4 compiles Builder ignore() as a duplicate-key no-op only for these drivers.
     */
    public static function supportsInsertIgnore(string $platform): bool
    {
        return in_array(self::tryFrom($platform), [self::MySQLi, self::SQLite3, self::Postgre], true);
    }

    /**
     * Oracle compiles updateBatch() as MERGE, which cannot update the version column matched in its ON clause.
     */
    public static function supportsVersionedBatchUpdate(string $platform): bool
    {
        $driver = self::tryFrom($platform);

        return $driver !== null && $driver !== self::OCI8;
    }
}
