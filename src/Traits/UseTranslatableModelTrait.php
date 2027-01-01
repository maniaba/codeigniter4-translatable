<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Traits;

use Closure;
use CodeIgniter\Database\Query;
use CodeIgniter\Entity\Entity;
use Maniaba\Translatable\Enums\TranslationWriteStateEnum;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Exceptions\UnboundEntity;
use Maniaba\Translatable\Models\TranslatedModelWrite;

trait UseTranslatableModelTrait
{
    private TranslationWriteStateEnum $translationWriteState = TranslationWriteStateEnum::Idle;
    private int|string|null $translationWriteId              = null;
    private ?Query $queryBeforeTranslationWrite              = null;

    protected function initialize(): void
    {
        parent::initialize();
        $this->initializeTranslatable();
    }

    protected function initializeTranslatable(): void
    {
        $callbacks = [
            'afterFind'    => 'attachTranslationContext',
            'beforeInsert' => 'beginTranslatedInsert',
            'beforeUpdate' => 'beginTranslatedUpdate',
            'afterInsert'  => 'captureTranslationWriteId',
            'afterUpdate'  => 'captureTranslationWriteId',
        ];

        foreach ($callbacks as $event => $callback) {
            if (! in_array($callback, $this->{$event}, true)) {
                if ($callback === 'captureTranslationWriteId') {
                    // Read the native ID before another after callback modifies the payload.
                    array_unshift($this->{$event}, $callback);
                } else {
                    $this->{$event}[] = $callback;
                }
            }
        }
    }

    public function whereHasTranslation(string $field, ?string $locale = null): static
    {
        $this->where(service('translatable')->translationExists($this, $field, locale: $locale));

        return $this;
    }

    public function whereMissingTranslation(string $field, ?string $locale = null): static
    {
        $this->where(service('translatable')->translationExists($this, $field, locale: $locale, negated: true));

        return $this;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $expectedSourceHashes
     */
    public function withTranslations(string $locale, array $values, array $expectedSourceHashes = []): TranslatedModelWrite
    {
        return (new TranslatedModelWrite($this, $this->runTranslatedWrite(...)))
            ->withTranslations($locale, $values, $expectedSourceHashes);
    }

    public function saveLocalized(Entity $entity, ?string $locale = null): bool
    {
        $save = [$entity, 'saveLocalizedWith'];
        if (! is_callable($save)) {
            throw UnboundEntity::because('unboundEntity');
        }

        $this->assertPlainTranslationBuilder();
        if ($this->tempData !== [] || $this->builder()->getSetData() !== []) {
            throw InvalidTranslation::because('scopedModelWrite');
        }

        return $save($this, $locale) === true;
    }

    public function deleteTranslation(int|string $id, string $locale, string $field): bool
    {
        $service = service('translatable');

        return $service->delete($service->reference($this, $id), $locale, $field);
    }

    public function deleteTranslations(int|string $id, string $locale): int
    {
        $service = service('translatable');

        return $service->deleteLocale($service->reference($this, $id), $locale);
    }

    public function whereTranslation(string $field, string $value, ?string $locale = null): static
    {
        $this->where(service('translatable')->translationExists($this, $field, $value, locale: $locale));

        return $this;
    }

    public function likeTranslation(string $field, string $match, string $side = 'both', ?string $locale = null): static
    {
        $this->where(service('translatable')->translationExists($this, $field, $match, $side, $locale));

        return $this;
    }

    /**
     * @param array<string, array{values: array<string, string>, hashes: array<string, string>}> $translations
     * @param Closure(): (bool|int|string)                                                       $write
     */
    private function runTranslatedWrite(array $translations, Closure $write): bool|int|string
    {
        if (! $this->tempAllowCallbacks
            || ! in_array('captureTranslationWriteId', $this->afterInsert, true)
            || ! in_array('captureTranslationWriteId', $this->afterUpdate, true)
        ) {
            throw InvalidTranslation::because('modelWriteCallbacks');
        }
        if ($this->translationWriteState !== TranslationWriteStateEnum::Idle) {
            throw InvalidTranslation::because('nestedModelWrite');
        }
        $this->assertPlainTranslationBuilder();

        $this->translationWriteState = TranslationWriteStateEnum::Pending;

        try {
            return service('translatable')->writeModel($this, $translations, function () use ($write): array {
                $result = $write();

                return [$result, $this->translationWriteId];
            });
        } finally {
            $this->translationWriteState       = TranslationWriteStateEnum::Idle;
            $this->translationWriteId          = null;
            $this->queryBeforeTranslationWrite = null;
        }
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function beginTranslatedInsert(array $event): array
    {
        if ($this->translationWriteState !== TranslationWriteStateEnum::Idle) {
            $this->markTranslationWriteStarted();
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function beginTranslatedUpdate(array $event): array
    {
        if ($this->translationWriteState === TranslationWriteStateEnum::Idle) {
            return $event;
        }

        $this->markTranslationWriteStarted();
        $ids = $event['id'];
        $id  = $ids[0] ?? null;
        if (! is_array($ids) || count($ids) !== 1 || (! is_int($id) && ! is_string($id))) {
            throw InvalidTranslation::because('scopedModelWrite');
        }

        $newId = array_key_exists($this->primaryKey, $event['data']) ? $event['data'][$this->primaryKey] : $id;
        if ((! is_int($newId) && ! is_string($newId)) || (string) $newId !== (string) $id) {
            throw InvalidTranslation::because('changedModelWriteId');
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function captureTranslationWriteId(array $event): array
    {
        if ($this->translationWriteState === TranslationWriteStateEnum::Started && $event['result'] === true
            && $this->db->getLastQuery() !== $this->queryBeforeTranslationWrite
        ) {
            $id = is_array($event['id']) ? $event['id'][0] : $event['id'];
            if (is_int($id) || is_string($id)) {
                $this->translationWriteId = $id;
            }
        }

        return $event;
    }

    private function markTranslationWriteStarted(): void
    {
        if ($this->translationWriteState === TranslationWriteStateEnum::Started) {
            throw InvalidTranslation::because('nestedModelWrite');
        }

        $this->assertPlainTranslationBuilder();
        $this->queryBeforeTranslationWrite = $this->db->getLastQuery();
        $this->translationWriteState       = TranslationWriteStateEnum::Started;
    }

    private function assertPlainTranslationBuilder(): void
    {
        // Compare native Builder shapes without executing a query or mutating the model's Builder.
        $current    = clone $this->builder();
        $registered = $this->db->table($this->table);
        if ($current->getCompiledSelect(false) !== $registered->getCompiledSelect(false)) {
            throw InvalidTranslation::because('scopedModelWrite');
        }
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    protected function attachTranslationContext(array $event): array
    {
        $rows     = $event['singleton'] ? [$event['data']] : $event['data'];
        $entities = array_filter($rows, static fn ($row): bool => $row instanceof Entity && is_callable([$row, 'attachTranslationContext']));

        if ($entities !== []) {
            service('translatable')->attach($this, $entities);
        }

        return $event;
    }
}
