<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(aliasOf: PortalModel::class)]
final class ArticleModel extends PortalModel
{
    use UseTranslatableModelTrait;

    protected $returnType = Article::class;
    protected $afterFind  = ['markInspected'];

    protected function initialize(): void
    {
        $this->initializeTranslatable();
        $this->initializeTranslatable();
    }

    /** @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    protected function markInspected(array $event): array
    {
        $entities = $event['singleton'] ? [$event['data']] : $event['data'];

        foreach ($entities as $entity) {
            if ($entity instanceof Article) {
                $entity->inspected = true;
            }
        }

        return $event;
    }
}
