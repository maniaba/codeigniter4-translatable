<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;
use Maniaba\Translatable\Exceptions\TranslationException;

final class UpgradeSourceHashes extends BaseCommand
{
    protected $group       = 'Translatable';
    protected $name        = 'translatable:upgrade-hashes';
    protected $description = 'Replace the 1.x source hashes of current translations with the v2 format.';
    protected $usage       = 'translatable:upgrade-hashes <model> [<model> ...]';

    /**
     * @param list<string> $params
     */
    public function run(array $params): int
    {
        if ($params === []) {
            CLI::error(lang('Translatable.sourceHashUpgradeUsage'));

            return EXIT_ERROR;
        }

        foreach ($params as $modelClass) {
            $model = class_exists($modelClass) && is_subclass_of($modelClass, Model::class) ? model($modelClass, false) : null;
            if (! $model instanceof Model) {
                CLI::error(lang('Translatable.sourceHashUpgradeModel', [$modelClass]));

                return EXIT_ERROR;
            }

            try {
                $upgraded = service('translatable')->upgradeSourceHashes($model);
            } catch (DatabaseException|TranslationException $e) {
                CLI::error($e->getMessage());

                return EXIT_ERROR;
            }

            CLI::write(lang('Translatable.sourceHashUpgradePass', [$modelClass, $upgraded]), 'green');
        }

        return EXIT_SUCCESS;
    }
}
