<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Repositories;

use CodeIgniter\Database\BaseConnection;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryResolverInterface;
use Maniaba\Translatable\Models\TranslationModel;
use Override;
use WeakMap;

/**
 * Creates one SQL repository per source connection, on the translation table of that connection.
 */
final readonly class TranslationRepositoryResolver implements TranslationRepositoryResolverInterface
{
    /**
     * @var WeakMap<BaseConnection<mixed, mixed>, array{string, TranslationRepository}> Repositories with the prefix they were built for.
     */
    private WeakMap $repositories;

    public function __construct(private Translatable $config)
    {
        $this->repositories = new WeakMap();
    }

    #[Override]
    public function forConnection(BaseConnection $db): TranslationRepository
    {
        // A CI4 model keeps the prefixed table of its first query, so a prefix switch, such as a tenant change, needs a new model.
        $cached = $this->repositories[$db] ?? null;
        if ($cached !== null && $cached[0] === $db->DBPrefix) {
            return $cached[1];
        }

        $repository              = new TranslationRepository(new TranslationModel($db, $this->config));
        $this->repositories[$db] = [$db->DBPrefix, $repository];

        return $repository;
    }
}
