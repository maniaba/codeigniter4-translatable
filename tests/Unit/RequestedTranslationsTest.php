<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use Closure;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Services;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Reading\RequestedTranslation;
use Maniaba\Translatable\Reading\RequestedTranslationCollector;
use Maniaba\Translatable\Reading\TranslationDataset;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\TranslationService;

/**
 * @internal
 */
final class RequestedTranslationsTest extends CIUnitTestCase
{
    /**
     * @var list<TranslationsRequested>
     */
    private array $events = [];

    private ?Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        Events::simulate(false);
        Services::resetSingle('translatableRequests');
        $this->events   = [];
        $this->listener = function (TranslationsRequested $event): void {
            $this->events[] = $event;
        };
    }

    protected function tearDown(): void
    {
        if ($this->listener !== null) {
            Events::removeListener(TranslationsRequested::name(), $this->listener);
        }
        Services::resetSingle('translatableRequests');
        parent::tearDown();
    }

    public function testDisplayReadsReportMissingAndStaleTranslationsOncePerField(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);
        $service = $this->service(new RequestedTranslationCollector(1000));
        $dataset = $this->dataset($service);

        // Serves the current row on 1, a stale row on 2, nothing on 3 and no text on 4 and 5.
        $dataset->localized('de');
        $dataset->withFallback($this->reference($service, 2), 'title', 'de');
        $dataset->getTranslation($this->reference($service, 3), 'title', 'de');
        // Status inspection, the source locale and an unsupported read report nothing.
        $dataset->coverage($this->reference($service, 3), 'title', 'fr');
        $dataset->getTranslation($this->reference($service, 3), 'title', 'bs');
        $this->assertSame([], $this->events);

        $this->assertSame(2, $service->flushRequestedTranslations());
        $this->assertSame(0, $service->flushRequestedTranslations());
        $this->assertCount(1, $this->events);

        [$stale, $missing] = $this->events[0]->translations;
        $this->assertSame(['2', 'title', 'de', TranslationStatusEnum::Stale, 'bs', 'version-2'], $this->summary($stale));
        $this->assertSame(TranslationService::sourceHash('bs', 'Second'), $stale->sourceHash);
        $this->assertSame(RequestedModel::class, $stale->reference->modelClass);
        $this->assertSame(['3', 'title', 'de', TranslationStatusEnum::Missing, 'bs', null], $this->summary($missing));
        $this->assertSame(TranslationService::sourceHash('bs', 'Third'), $missing->sourceHash);
    }

    public function testReadsWithoutListenersCollectNothing(): void
    {
        $service = $this->service(new RequestedTranslationCollector(1000));
        $this->dataset($service)->localized('de');

        Events::on(TranslationsRequested::name(), $this->listener);
        $this->assertSame(0, $service->flushRequestedTranslations());
        $this->assertSame([], $this->events);
    }

    public function testLimitSendsCollectedTranslationsEarly(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);
        $service = $this->service(new RequestedTranslationCollector(1));
        $this->dataset($service)->localized('de');

        $this->assertCount(2, $this->events);
        $this->assertSame('2', $this->events[0]->translations[0]->reference->entityId);
        $this->assertSame('3', $this->events[1]->translations[0]->reference->entityId);
        $this->assertSame(0, $service->flushRequestedTranslations());
    }

    public function testRequestAndCommandEndFlushTheSharedCollector(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);
        $service = $this->service(null);

        foreach (['post_system', 'post_command'] as $event) {
            $this->dataset($service)->localized('de');
            Events::trigger($event);
        }

        $this->assertCount(2, $this->events);
        $this->assertCount(2, $this->events[1]->translations);
    }

    public function testLimitMustBePositive(): void
    {
        $this->expectException(InvalidTranslation::class);

        new RequestedTranslationCollector(0);
    }

    private function service(?RequestedTranslationCollector $collector): TranslationService
    {
        $config                   = new Translatable();
        $config->supportedLocales = ['bs', 'de', 'fr'];
        $repository               = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('fetchBatch')->willReturnCallback(
            static fn (string $type, array $ids, string $locale): array => $locale !== 'de' ? [] : [
                new Translation(['entity_type' => $type, 'entity_id' => '1', 'field_name' => 'title', 'translated_value' => 'Erste', 'source_hash' => TranslationService::sourceHash('bs', 'First'), 'version' => 'version-1']),
                new Translation(['entity_type' => $type, 'entity_id' => '2', 'field_name' => 'title', 'translated_value' => 'Alt', 'source_hash' => TranslationService::sourceHash('bs', 'Earlier'), 'version' => 'version-2']),
            ],
        );

        return new TranslationService(new FixedRepositoryResolver($repository), $config, $collector);
    }

    private function dataset(TranslationService $service): TranslationDataset
    {
        return $service->dataset(new RequestedModel(), [
            ['article_id' => 1, 'title' => 'First'],
            ['article_id' => 2, 'title' => 'Second'],
            ['article_id' => 3, 'title' => 'Third'],
            ['article_id' => 4, 'title' => ''],
            ['article_id' => 5, 'title' => null],
        ]);
    }

    private function reference(TranslationService $service, int $id): EntityReference
    {
        return $service->reference(new RequestedModel(), $id);
    }

    /**
     * @return list<mixed>
     */
    private function summary(RequestedTranslation $translation): array
    {
        return [$translation->reference->entityId, $translation->field, $translation->locale, $translation->status, $translation->sourceLocale, $translation->storedVersion];
    }
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs')]
final class RequestedModel extends PortalModel
{
    protected $DBGroup = 'default';
}
