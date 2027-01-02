<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Contracts\ConnectionAwareTranslationRepositoryInterface;
use Maniaba\Translatable\Contracts\ValueLimitedTranslationRepositoryInterface;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\PrimaryKeyTypeEnum;
use Maniaba\Translatable\Repositories\TranslationRepository;
use Override;

/**
 * A custom store over the SQL repository that declares its own value limit, as a store on another driver would.
 */
final readonly class LimitedStore implements ConnectionAwareTranslationRepositoryInterface, ValueLimitedTranslationRepositoryInterface
{
    public function __construct(private TranslationRepository $store, private ?int $limit)
    {
    }

    #[Override]
    public function valueByteLimit(): ?int
    {
        return $this->limit;
    }

    #[Override]
    public function usesConnection(BaseConnection $db): bool
    {
        return $this->store->usesConnection($db);
    }

    #[Override]
    public function fetchBatch(string $entityType, array $entityIds, string $locale, array $fields, PrimaryKeyTypeEnum $primaryKeyType): array
    {
        return $this->store->fetchBatch($entityType, $entityIds, $locale, $fields, $primaryKeyType);
    }

    #[Override]
    public function find(EntityReference $reference, string $locale, string $field): ?Translation
    {
        return $this->store->find($reference, $locale, $field);
    }

    #[Override]
    public function listTranslations(EntityReference $reference, ?string $locale = null): array
    {
        return $this->store->listTranslations($reference, $locale);
    }

    #[Override]
    public function upsertMany(array $translations): array
    {
        return $this->store->upsertMany($translations);
    }

    #[Override]
    public function delete(EntityReference $reference, ?string $locale = null, ?string $field = null): int
    {
        return $this->store->delete($reference, $locale, $field);
    }
}
