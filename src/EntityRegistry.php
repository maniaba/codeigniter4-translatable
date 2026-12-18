<?php

declare(strict_types=1);

namespace Maniaba\Translatable;

use CodeIgniter\Model;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use ReflectionClass;

/**
 * @internal
 */
final class EntityRegistry
{
    /**
     * @var array<class-string, TranslationAttribute|null>
     */
    private array $attributes = [];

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

    /**
     * @return array<class-string<Model>, EntityDefinition>
     */
    private function definitions(): array
    {
        $definitions = [];
        $identities  = [];
        $aliases     = [];

        foreach ($this->config->entities as $key => $binding) {
            $class = is_int($key) ? ($binding['model'] ?? '') : $key;
            if (! is_array($binding) || ! is_string($class) || ! is_subclass_of($class, Model::class)
                                     || isset($definitions[$class]) || isset($aliases[$class])
                                     || array_diff(array_keys($binding), [
                                         'model', 'key', 'fields', 'sourceLocale', 'sourceLocaleField', 'sourceConnection',
                                         'primaryKeyType', 'sourceFactory', 'sourceScope', 'aliasOf',
                                     ]) !== []
                || (isset($binding['sourceFactory']) && (! isset($binding['sourceConnection']) || ! $this->isStaticMethod($binding['sourceFactory'])))
                || (isset($binding['sourceScope']) && ! $this->isStaticMethod($binding['sourceScope']))
            ) {
                throw InvalidDefinition::because('invalidDefinition', [is_string($class) ? $class : '']);
            }

            if (isset($binding['aliasOf'])) {
                if (! is_string($binding['aliasOf']) || array_diff(array_keys($binding), ['aliasOf', 'model']) !== []) {
                    throw InvalidDefinition::because('invalidDefinition', [$class]);
                }
                $aliases[$class] = $binding['aliasOf'];

                continue;
            }

            foreach (['key', 'sourceConnection', 'sourceLocale', 'sourceLocaleField', 'primaryKeyType'] as $option) {
                if (isset($binding[$option]) && ! is_string($binding[$option])) {
                    throw InvalidDefinition::because('invalidDefinition', [$class]);
                }
            }

            $factory = $binding['sourceFactory'] ?? null;
            $model   = $factory === null ? model($class, false) : $factory();
            if (! $model instanceof $class || $model::class !== $class) {
                throw InvalidDefinition::because('invalidDefinition', [$class]);
            }

            $definition = new EntityDefinition($model, $this->withAttribute($model, $binding), $this->config);
            if (isset($identities[$definition->connection][$definition->key])) {
                throw InvalidDefinition::because('duplicateDefinition');
            }
            $identities[$definition->connection][$definition->key] = true;
            $definitions[$class]                                   = $definition;
        }

        foreach ($aliases as $class => $canonical) {
            if (! isset($definitions[$canonical]) || isset($aliases[$canonical])) {
                throw InvalidDefinition::because('invalidDefinition', [$class]);
            }

            $definitions[$class] = $definitions[$canonical];
        }

        return $definitions;
    }

    /**
     * @param array<string, mixed> $binding
     *
     * @return array<string, mixed>
     */
    private function withAttribute(Model $model, array $binding): array
    {
        $returnType = $model->__get('returnType');
        if (! class_exists($returnType)) {
            return $binding;
        }

        if (! array_key_exists($returnType, $this->attributes)) {
            $attributes                    = (new ReflectionClass($returnType))->getAttributes(TranslationAttribute::class);
            $this->attributes[$returnType] = isset($attributes[0]) ? $attributes[0]->newInstance() : null;
        }

        $attribute = $this->attributes[$returnType];
        if ($attribute === null) {
            return $binding;
        }

        if (isset($binding['key']) && $binding['key'] !== $attribute->key) {
            throw InvalidDefinition::because('invalidDefinition', [$model::class]);
        }

        return $binding + [
            'key'               => $attribute->key,
            'fields'            => $attribute->fields,
            'sourceLocale'      => $attribute->sourceLocale,
            'sourceLocaleField' => $attribute->sourceLocaleField,
        ];
    }

    private function isStaticMethod(mixed $value): bool
    {
        return ((is_string($value) && str_contains($value, '::'))
            || (is_array($value) && array_is_list($value) && count($value) === 2 && is_string($value[0]) && is_string($value[1])))
            && is_callable($value);
    }
}
