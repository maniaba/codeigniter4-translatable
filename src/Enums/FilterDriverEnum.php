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
}
