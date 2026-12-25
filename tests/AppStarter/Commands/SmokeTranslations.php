<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\SmokeSource;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Config\Services;
use Config\Translatable;
use Maniaba\Translatable\Config\Translatable as PackageTranslatable;
use Maniaba\Translatable\Enums\LikeSideEnum;
use Maniaba\Translatable\TranslationService;
use RuntimeException;

final class SmokeTranslations extends BaseCommand
{
    protected $group       = 'Testing';
    protected $name        = 'smoke:translations';
    protected $description = 'Test the discovered translation service with this application’s config.';

    /**
     * @param list<string> $params
     */
    public function run(array $params): void
    {
        $config = config('Translatable');
        if ($params === ['defaults']) {
            if ($config === null || $config::class !== PackageTranslatable::class || ! service('translatable') instanceof TranslationService) {
                throw new RuntimeException('The default package config or service was not discovered.');
            }

            CLI::write('Default package config and service discovered.');

            return;
        }

        if (! $config instanceof Translatable || $config->table !== 'smoke_translations' || $config->defaultLocale !== 'de') {
            throw new RuntimeException('The application config override or its cached value was not resolved.');
        }

        $forge = Database::forge();
        $forge->addField([
            'id'    => ['type' => 'INT', 'auto_increment' => true],
            'title' => ['type' => 'TEXT'],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('smoke_source', true);

        $source = model(SmokeSource::class);
        $id     = $source->withTranslations('de', ['title' => 'Übersetzt'])->insert(['title' => 'Original']);
        if ($params === ['override'] && Services::$translationCreations !== 1) {
            throw new RuntimeException('The model trait did not use the application service factory.');
        }

        $translations = service('translatable');
        $reference    = $translations->reference($source, $id);
        $exact        = $source->whereTranslation('title', 'Übersetzt')->find($id);
        $partial      = $source->likeTranslation('title', 'Übers', LikeSideEnum::After, locale: 'de')->find($id);
        if ($exact === null || $partial === null) {
            throw new RuntimeException('Filtering through the model translation trait failed.');
        }

        $data     = $translations->dataset($source, [$exact])->localized();
        $fallback = $translations->dataset($source, [$source->find($id)])->localized('en');
        if ($data[0]['title'] !== 'Übersetzt' || $fallback[0]['title'] !== 'Übersetzt'
                                              || $reference->dbConnection !== config(Database::class)->defaultGroup
                                              || $reference->modelClass !== SmokeSource::class
        ) {
            throw new RuntimeException('Localization through the discovered service failed.');
        }

        CLI::write('Translation service, Registrar, migration and application override verified.');
    }
}
