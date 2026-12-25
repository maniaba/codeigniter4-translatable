<?php

declare(strict_types=1);

use CodeIgniter\CodingStandard\CodeIgniter4;
use Nexus\CsConfig\Factory;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->append([__FILE__, __DIR__ . '/rector.php']);

return Factory::create(new CodeIgniter4(), ['declare_strict_types' => true], [
    'finder'    => $finder,
    'cacheFile' => __DIR__ . '/build/.php-cs-fixer.cache',
])->forProjects();
