<?php

declare(strict_types=1);

use CodeIgniter\Config\Factories;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\TranslationVersionConflict;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\Tests\Support\TestDatabase;

$_SERVER['app.baseURL'] = 'https://example.com/';
require __DIR__ . '/../../vendor/codeigniter4/framework/system/Test/bootstrap.php';

[, $prefix, $id, $value] = $argv;
Factories::injectMock('config', Database::class, new TestDatabase($prefix));
$config          = new Translatable();
$config->DBGroup = 'localization';
$config->table   = 'stored_translations';
Factories::injectMock('config', Translatable::class, $config);
$service   = service('translatable');
$reference = $service->reference(new PortalModel(), $id);

fwrite(STDOUT, "ready\n");
fgets(STDIN);

$guard = $argv[4] ?? '';
if ($guard === '') {
    $service->putMany($reference, 'de', ['title' => $value, 'body' => $value]);
} elseif ($guard === 'missing') {
    $saved = $service->putIfMissing($reference, 'de', 'title', $value);
    fwrite(STDOUT, $saved === null ? "exists\n" : "saved\n");
} else {
    try {
        $service->put($reference, 'de', 'title', $value, expectedVersion: $guard);
        fwrite(STDOUT, "saved\n");
    } catch (TranslationVersionConflict) {
        fwrite(STDOUT, "conflict\n");
    }
}
