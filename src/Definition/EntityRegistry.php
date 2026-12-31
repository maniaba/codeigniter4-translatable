<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Definition;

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
     * @var array<class-string<Model>, TranslationAttribute>
     */
    private array $attributes = [];

    /**
     * @var array<string, array<string, class-string<Model>>>
     */
    private array $owners = [];

    public function __construct(private readonly Translatable $config)
    {
    }

    public function forModel(Model $model): EntityDefinition
    {
        $definition = $this->definition($model::class);
        $definition->assertModel($model);
        $this->rememberIdentity($definition);

        return $definition;
    }

    public function forReference(EntityReference $reference): EntityDefinition
    {
        $class = $reference->modelClass;
        if ($class === null || ! is_subclass_of($class, Model::class)) {
            throw InvalidTranslation::because('unboundReference');
        }

        $definition = $this->definition($class);
        if ($reference->dbConnection !== $definition->connection || $reference->entityType !== $definition->key
                                                                 || $reference->primaryKeyType !== $definition->primaryKeyType
        ) {
            throw InvalidTranslation::because('mismatchedReference');
        }
        if ($definition->reference($reference->entityId)->entityId !== $reference->entityId) {
            throw InvalidTranslation::because('invalidIdentifier', ['entity_id']);
        }

        $this->rememberIdentity($definition);

        return $definition;
    }

    public function forModelClass(string $class): EntityDefinition
    {
        if (! is_subclass_of($class, Model::class)) {
            throw InvalidDefinition::because('invalidDefinition', [$class]);
        }

        $definition = $this->definition($class);
        $this->rememberIdentity($definition);

        return $definition;
    }

    /**
     * @param class-string<Model> $class
     */
    private function definition(string $class): EntityDefinition
    {
        $attribute = $this->attribute($class);
        if ($attribute->aliasOf !== null) {
            $class = $attribute->aliasOf;
            if (! is_subclass_of($class, Model::class)) {
                throw InvalidDefinition::because('invalidDefinition', [$class]);
            }
            $attribute = $this->attribute($class);
            if ($attribute->aliasOf !== null) {
                throw InvalidDefinition::because('invalidDefinition', [$class]);
            }
        }

        $factory = $attribute->sourceFactory;
        if (($factory !== null && ($attribute->sourceConnection === null || ! is_callable($factory)))
            || ($attribute->sourceScope !== null && ! is_callable($attribute->sourceScope))
        ) {
            throw InvalidDefinition::because('invalidDefinition', [$class]);
        }

        $model = $factory === null ? model($class, false) : $factory();
        if (! $model instanceof Model || $model::class !== $class) {
            throw InvalidDefinition::because('invalidDefinition', [$class]);
        }

        return new EntityDefinition($model, $attribute, $this->config);
    }

    /**
     * @param class-string<Model> $class
     */
    private function attribute(string $class): TranslationAttribute
    {
        if (isset($this->attributes[$class])) {
            return $this->attributes[$class];
        }

        $reflection = new ReflectionClass($class);
        $attributes = $reflection->getAttributes(TranslationAttribute::class);
        if (! $reflection->isInstantiable() || count($attributes) !== 1) {
            throw InvalidDefinition::because('unregisteredModel', [$class]);
        }

        $attribute = $attributes[0]->newInstance();
        if ($attribute->aliasOf !== null && ($attribute->fields !== [] || $attribute->key !== null
                                                                       || $attribute->sourceLocale !== null || $attribute->sourceLocaleField !== null || $attribute->primaryKeyType !== null
                                                                       || $attribute->sourceConnection !== null || $attribute->sourceFactory !== null || $attribute->sourceScope !== null)
        ) {
            throw InvalidDefinition::because('invalidDefinition', [$class]);
        }
        if ($attribute->aliasOf !== null && ($attribute->useModelValidationRules || $attribute->validationRules !== [] || $attribute->localeValidationRules !== [] || $attribute->nullableSourceFields !== [])) {
            throw InvalidDefinition::because('invalidDefinition', [$class]);
        }

        return $this->attributes[$class] = $attribute;
    }

    private function rememberIdentity(EntityDefinition $definition): void
    {
        $owner = $this->owners[$definition->connection][$definition->key] ?? null;
        if ($owner !== null && $owner !== $definition->modelClass) {
            throw InvalidDefinition::because('duplicateDefinition', [$definition->connection, $definition->key, $owner, $definition->modelClass]);
        }

        $this->owners[$definition->connection][$definition->key] = $definition->modelClass;
    }
}
