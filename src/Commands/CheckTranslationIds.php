<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Maniaba\Translatable\Exceptions\TranslationException;

final class CheckTranslationIds extends BaseCommand
{
    protected $group       = 'Translatable';
    protected $name        = 'translatable:check-ids';
    protected $description = 'Check the indexed translation ID schema for the supplied models in development.';
    protected $usage       = 'translatable:check-ids <model> [<model> ...]';

    /**
     * @param list<string> $params
     */
    public function run(array $params): int
    {
        if (ENVIRONMENT !== 'development') {
            CLI::error(lang('Translatable.idSchemaDevelopment'));

            return EXIT_ERROR;
        }
        if ($params === []) {
            CLI::error(lang('Translatable.idSchemaUsage'));

            return EXIT_ERROR;
        }

        $service = service('translatable');
        $status  = EXIT_SUCCESS;

        foreach ($params as $model) {
            try {
                $service->checkIdSchema($model);
                CLI::write(lang('Translatable.idSchemaPass', [$model]), 'green');
            } catch (DatabaseException|TranslationException $e) {
                CLI::error($e->getMessage());
                $status = EXIT_ERROR;
            }
        }

        return $status;
    }
}
