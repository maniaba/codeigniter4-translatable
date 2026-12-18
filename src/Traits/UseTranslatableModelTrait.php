<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Traits;

use CodeIgniter\Entity\Entity;

trait UseTranslatableModelTrait
{
    protected function initialize(): void
    {
        parent::initialize();
        $this->initializeTranslatable();
    }

    protected function initializeTranslatable(): void
    {
        if (! in_array('attachTranslationContext', $this->afterFind, true)) {
            $this->afterFind[] = 'attachTranslationContext';
        }
    }

    /** @param array<string, mixed> $event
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
