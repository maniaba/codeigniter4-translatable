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
     * @var WeakMap<BaseConnection<mixed, mixed>, TranslationRepository>
     */
    private WeakMap $repositories;

    public function __construct(private Translatable $config)
    {
        $this->repositories = new WeakMap();
    }

    #[Override]
    public function forConnection(BaseConnection $db): TranslationRepository
    {
        return $this->repositories[$db] ??= new TranslationRepository(new TranslationModel($db, $this->config));
    }
}
