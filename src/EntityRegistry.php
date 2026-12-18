<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Model;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;

/** @internal */
final class EntityRegistry
{
    public function __construct(private readonly Translatable $config)
    {
    }

    public function forModel(Model $model): EntityDefinition
    {
        $definition = $this->definitions()[$model::class] ?? null;
        if ($definition === null) {
            throw InvalidDefinition::because('unregisteredModel', [$model::class]);
        }

        $definition->assertModel($model);

        return $definition;
    }

    public function forReference(EntityReference $reference): EntityDefinition
    {
        foreach ($this->definitions() as $definition) {
            if ($reference->dbConnection === $definition->connection && $reference->entityType === $definition->key) {
                if ($definition->reference($reference->entityId)->entityId !== $reference->entityId) {
                    throw InvalidTranslation::because('invalidIdentifier', ['entity_id']);
                }

                return $definition;
            }
        }

        throw InvalidTranslation::because('unregisteredReference');
    }

    /** @return array<class-string<Model>, EntityDefinition> */
    private function definitions(): array
    {
        $definitions = [];
        $identities = [];

        foreach ($this->config->entities as $key => $binding) {
            $class = is_int($key) ? ($binding['model'] ?? '') : $key;
            if (! is_array($binding) || ! is_string($class) || ! is_subclass_of($class, Model::class)
                || isset($definitions[$class])
                || array_diff(array_keys($binding), [
                    'model', 'key', 'fields', 'sourceLocale', 'sourceLocaleField', 'sourceConnection',
                    'primaryKeyType', 'sourceFactory', 'sourceScope',
                ]) !== []
                || (isset($binding['sourceFactory']) && (! isset($binding['sourceConnection']) || ! is_callable($binding['sourceFactory'])))
                || (isset($binding['sourceScope']) && ! is_callable($binding['sourceScope']))
            ) {
                throw InvalidDefinition::because('invalidDefinition', [is_string($class) ? $class : '']);
            }

            foreach (['key', 'sourceConnection', 'sourceLocale', 'sourceLocaleField', 'primaryKeyType'] as $option) {
                if (isset($binding[$option]) && ! is_string($binding[$option])) {
                    throw InvalidDefinition::because('invalidDefinition', [$class]);
                }
            }

            $factory = $binding['sourceFactory'] ?? null;
            $model = $factory === null ? model($class, false) : $factory();
            if (! $model instanceof $class || $model::class !== $class) {
                throw InvalidDefinition::because('invalidDefinition', [$class]);
            }

            $definition = new EntityDefinition($model, $binding, $this->config);
            if (isset($identities[$definition->connection][$definition->key])) {
                throw InvalidDefinition::because('duplicateDefinition');
            }
            $identities[$definition->connection][$definition->key] = true;
            $definitions[$class] = $definition;
        }

        return $definitions;
    }
}
