<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Maniaba\Translatable\Database\StorageMigrations;
use Maniaba\Translatable\Exceptions\TranslationException;

final class CheckStorage extends BaseCommand
{
    protected $group       = 'Translatable';
    protected $name        = 'translatable:check-storage';
    protected $description = 'Check that the translation table on each supplied model\'s connection has every package migration.';
    protected $usage       = 'translatable:check-storage <model> [<model> ...]';

    /**
     * @param list<string> $params
     */
    public function run(array $params): int
    {
        if ($params === []) {
            CLI::error(lang('Translatable.storageUsage'));

            return EXIT_ERROR;
        }

        $status = EXIT_SUCCESS;

        try {
            foreach (service('translatable')->storageConnections($params) as [$name, $db]) {
                $migrations = new StorageMigrations($db, $name);
                // translatable:migrate refuses a table without the package columns, so that is reported first.
                $missing = $migrations->missingColumns();
                $pending = $missing === [] ? $migrations->pending() : [];
                if ($pending === [] && $missing === []) {
                    CLI::write(lang('Translatable.storageCurrent', [$name, $db->getDatabase()]), 'green');

                    continue;
                }

                CLI::error($missing !== []
                    ? lang('Translatable.storageColumns', [$name, $db->getDatabase(), implode(', ', $missing)])
                    : lang('Translatable.storageOutdated', [$name, $db->getDatabase(), implode(', ', $pending)]));
                $status = EXIT_ERROR;
            }
        } catch (DatabaseException|TranslationException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        return $status;
    }
}
