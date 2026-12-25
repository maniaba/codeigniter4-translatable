<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Maniaba\Translatable\Exceptions\TranslationException;

final class CheckTranslationDefinitions extends BaseCommand
{
    protected $group       = 'Translatable';
    protected $name        = 'translatable:check-definitions';
    protected $description = 'Check the translation definitions of the supplied models together.';
    protected $usage       = 'translatable:check-definitions <model> [<model> ...]';

    /**
     * @param list<string> $params
     */
    public function run(array $params): int
    {
        if ($params === []) {
            CLI::error(lang('Translatable.definitionCheckUsage'));

            return EXIT_ERROR;
        }

        try {
            service('translatable')->checkDefinitions($params);
        } catch (DatabaseException|TranslationException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::write(lang('Translatable.definitionCheckPass', [count($params)]), 'green');

        return EXIT_SUCCESS;
    }
}
