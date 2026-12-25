<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database;

use Closure;
use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Exceptions\StorageFailure;

/**
 * @internal
 */
final class TranslationTransaction
{
    /**
     * A false callback result rolls back a transaction opened here.
     *
     * @template T
     *
     * @param BaseConnection<mixed, mixed> $db
     * @param Closure(): T                 $write
     *
     * @return T
     */
    public static function run(BaseConnection $db, Closure $write): mixed
    {
        $ownsTransaction = $db->transDepth === 0;
        if (! $db->transStatus() || ($ownsTransaction && ! $db->transBegin())) {
            throw StorageFailure::because('storageFailure');
        }

        try {
            $result = $write();
            if ($result === false) {
                return false;
            }
            if (! $db->transStatus() || ($ownsTransaction && ! $db->transCommit())) {
                throw StorageFailure::because('storageFailure');
            }

            return $result;
        } finally {
            if ($ownsTransaction && $db->transDepth > 0) {
                $db->transRollback();
            }
            if ($ownsTransaction && ! $db->transStatus()) {
                $db->resetTransStatus();
            }
        }
    }
}
