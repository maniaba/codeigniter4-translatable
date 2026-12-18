<?php

declare(strict_types=1);

return [
    'invalidTable' => 'Configure an unqualified translation table name.',
    'storageDriver' => 'Translation storage requires the MySQLi driver with InnoDB.',
    'storageFailure' => 'The translation database operation failed.',
    'invalidIdentifier' => 'Invalid translation identity component: {0}.',
    'invalidLocale' => 'Invalid locale: {0}.',
    'unsupportedLocale' => 'The translation locale {0} is not enabled.',
    'invalidFallbacks' => 'Configure finite, ordered locale fallbacks without cycles or duplicate locale keys.',
    'invalidConfig' => 'Invalid translation configuration option: {0}.',
    'invalidDefinition' => 'Invalid translation definition for {0}.',
    'duplicateDefinition' => 'Multiple translation definitions register the same source identity.',
    'unregisteredModel' => 'This source model is not registered for translation: {0}.',
    'unregisteredReference' => 'The translation reference does not match a registered source.',
    'ambiguousConnection' => 'The translation source for {0} requires a trusted connection binding.',
    'invalidField' => 'This field is not registered for translation: {0}.',
    'sourceMissing' => 'The source record does not exist or is outside the registered source scope.',
    'sourceReadFailure' => 'The source database could not read the registered record.',
    'invalidSource' => 'The source field {0} must contain UTF-8 text.',
    'sourceLocale' => 'Edit the original record to change content in its source locale.',
    'sourceConflict' => 'The source field {0} changed after the translation was prepared.',
    'invalidHash' => 'Supply a SHA-256 source hash for a field in the submitted translation.',
    'invalidValue' => 'The translation for {0} must be UTF-8 text within the configured byte limit.',
];
