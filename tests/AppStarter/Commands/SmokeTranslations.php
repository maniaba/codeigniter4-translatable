<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\SmokeSource;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use Config\Translatable;
use Maniaba\Translatable\Config\Services;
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
        $config = config(Translatable::class);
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

        $source       = model(SmokeSource::class);
        $id           = $source->withTranslations('de', ['title' => 'Übersetzt'])->insert(['title' => 'Original']);
        $translations = Services::translatable();
        $reference    = $translations->reference($source, $id);
        $exact        = $source->whereTranslation('de', 'title', 'Übersetzt')->find($id);
        $partial      = $source->likeTranslation('de', 'title', 'Übers', 'after')->find($id);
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
