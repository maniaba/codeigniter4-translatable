<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Exceptions\StorageFailure;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\TranslationService;

/**
 * @internal
 */
final class DeferredDatasetTest extends CIUnitTestCase
{
    public function testFailedChunkCanBeRetriedAndSuccessfulAbsenceIsCached(): void
    {
        $config            = new Translatable();
        $config->batchSize = 1;
        $repository        = $this->createMock(TranslationRepositoryInterface::class);
        $calls             = [];
        $repository->expects($this->exactly(4))->method('fetchBatch')->willReturnCallback(
            static function (string $type, array $ids) use (&$calls): array {
                $calls[] = $ids;
                if (count($calls) === 2) {
                    throw StorageFailure::because('storageFailure');
                }

                return [];
            },
        );
        $service = new TranslationService(new FixedRepositoryResolver($repository), $config);
        $dataset = $service->dataset(new DeferredSourceModel(), [
            ['article_id' => 1, 'title' => 'First'],
            ['article_id' => 2, 'title' => 'Second'],
        ]);

        $this->assertSame([], $calls);

        try {
            $dataset->preload('de');
            $this->fail('The batch failure was hidden.');
        } catch (StorageFailure) {
            $this->assertSame([['1'], ['2']], $calls);
        }

        $dataset->preload('de');
        $dataset->preload('de');
        $this->assertSame([['1'], ['2'], ['1'], ['2']], $calls);
        $this->assertSame('Second', $dataset->localized('de')[1]['title']);
    }
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs')]
final class DeferredSourceModel extends PortalModel
{
    protected $DBGroup = 'default';
}
