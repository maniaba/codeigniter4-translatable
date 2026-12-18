<?php

declare(strict_types=1);

return [
    'storageDriver'          => 'Translation storage requires the MySQLi driver with InnoDB.',
    'storageFailure'         => 'The translation database operation failed.',
    'invalidIdentifier'      => 'Invalid translation identity component: {0}.',
    'invalidLocale'          => 'Invalid locale: {0}.',
    'unsupportedLocale'      => 'The translation locale {0} is not enabled.',
    'invalidFallbacks'       => 'Configure finite, ordered locale fallbacks without cycles or duplicate locale keys.',
    'invalidConfig'          => 'Invalid translation configuration option: {0}.',
    'invalidDefinition'      => 'Invalid translation definition for {0}.',
    'duplicateDefinition'    => 'Multiple translation definitions register the same source identity.',
    'unregisteredModel'      => 'Declare the Translatable attribute on the source model: {0}.',
    'unboundReference'       => 'Create a translation reference from an attributed source model.',
    'mismatchedReference'    => 'The translation reference does not match the source model identity.',
    'ambiguousConnection'    => 'The translation source for {0} requires a trusted connection binding.',
    'invalidField'           => 'This field is not registered for translation: {0}.',
    'sourceMissing'          => 'The source record does not exist or is outside the registered source scope.',
    'sourceReadFailure'      => 'The source database could not read the registered record.',
    'invalidSource'          => 'The source field {0} must contain UTF-8 text.',
    'incompleteProjection'   => 'The source projection is missing its persisted column {0}.',
    'inconsistentProjection' => 'The dataset contains conflicting source snapshots for the same identity.',
    'unboundEntity'          => 'This entity is missing a translation context. Fetch it with the primary key and the translation callback enabled.',
    'datasetMember'          => 'This reference is not part of the selected translation dataset.',
    'sourceLocale'           => 'Edit the original record to change content in its source locale.',
    'sourceConflict'         => 'The source field {0} changed after the translation was prepared.',
    'invalidHash'            => 'Supply a SHA-256 source hash for a field in the submitted translation.',
    'invalidValue'           => 'The translation for {0} must be UTF-8 text within the configured byte limit.',
];
