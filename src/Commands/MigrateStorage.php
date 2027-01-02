<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Maniaba\Translatable\Database\StorageMigrations;
use Throwable;

final class MigrateStorage extends BaseCommand
{
    protected $group       = 'Translatable';
    protected $name        = 'translatable:migrate';
    protected $description = 'Create or update the translation table on the connection of each supplied model.';
    protected $usage       = 'translatable:migrate <model> [<model> ...]';

    /**
     * @param list<string> $params
     */
    public function run(array $params): int
    {
        if ($params === []) {
            CLI::error(lang('Translatable.storageUsage'));

            return EXIT_ERROR;
        }

        try {
            foreach (service('translatable')->storageConnections($params) as [$name, $db]) {
                (new StorageMigrations($db, $name))->migrate();
                CLI::write(lang('Translatable.storageMigrated', [$name, $db->getDatabase()]), 'green');
            }
        } catch (Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        return EXIT_SUCCESS;
    }
}
