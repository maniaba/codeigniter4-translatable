<?php

declare(strict_types=1);

use CodeIgniter\Config\Factories;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\Tests\Support\TestDatabase;

$_SERVER['app.baseURL'] = 'https://example.com/';
require __DIR__ . '/../../vendor/codeigniter4/framework/system/Test/bootstrap.php';

[, $prefix, $id, $value] = $argv;
Factories::injectMock('config', Database::class, new TestDatabase($prefix));
$config           = new Translatable();
$config->DBGroup  = 'localization';
$config->table    = 'stored_translations';
$config->entities = [PortalModel::class => ['fields' => ['title', 'body'], 'sourceLocaleField' => 'language']];
Factories::injectMock('config', Translatable::class, $config);
$service   = service('translatable');
$reference = $service->reference(new PortalModel(), $id);

fwrite(STDOUT, "ready\n");
fgets(STDIN);
$service->putMany($reference, 'de', ['title' => $value, 'body' => $value]);
