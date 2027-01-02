<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use Closure;
use CodeIgniter\Config\BaseService;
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
use ReflectionProperty;
use RuntimeException;

/**
 * @internal
 */
final class RequestedTranslationsTest extends CIUnitTestCase
{
    private const string STALE_VERSION = '22222222222222222222222222222222';

    /**
     * @var list<TranslationsRequested>
     */
    private array $events = [];

    private ?Closure $listener = null;

    /**
     * Whether the repository also returns a current German translation for record 3.
     */
    private bool $thirdTranslated = false;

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
        $this->assertSame(['2', 'title', 'de', TranslationStatusEnum::Stale, 'bs', self::STALE_VERSION], $this->summary($stale));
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

    public function testAStaleRowWithoutAGuardVersionIsLeftToAnEditor(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);

        // A custom store can return a stale row without a version. put() would then overwrite an editor's later change.
        foreach ([null, '', 'version-2'] as $version) {
            $service = $this->service(new RequestedTranslationCollector(1000), staleVersion: $version);
            $this->dataset($service)->localized('de');
            $service->flushRequestedTranslations();
        }

        $this->assertSame([['3'], ['3'], ['3']], array_map(
            static fn (TranslationsRequested $event): array => array_map(static fn (RequestedTranslation $entry): string => $entry->reference->entityId, $event->translations),
            $this->events,
        ));
    }

    public function testALaterCurrentReadWithdrawsThePendingMiss(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);
        $service = $this->service(new RequestedTranslationCollector(1000));
        $dataset = $this->dataset($service);
        $third   = $this->reference($service, 3);
        $this->assertNull($dataset->getTranslation($third, 'title', 'de'));

        $this->thirdTranslated = true;
        $dataset->refresh('de');
        // Status inspection has no collection side effects, so only the display read withdraws the miss.
        $this->assertSame(TranslationStatusEnum::Current, $dataset->coverage($third, 'title', 'de')->status);
        $this->assertSame('Dritte', $dataset->getTranslation($third, 'title', 'de'));

        $this->assertSame(0, $service->flushRequestedTranslations());
        $this->assertSame([], $this->events);
    }

    public function testAListenerThatRechecksTheMissReceivesOneEvent(): void
    {
        $service  = $this->service(new RequestedTranslationCollector(1));
        $dataset  = $this->dataset($service);
        $third    = $this->reference($service, 3);
        $calls    = 0;
        $listener = function () use (&$calls, $dataset, $third): void {
            if (++$calls > 3) {
                $this->fail('The listener was dispatched recursively.');
            }
            $this->assertNull($dataset->getTranslation($third, 'title', 'de'));
        };
        Events::on(TranslationsRequested::name(), $listener);

        try {
            $dataset->getTranslation($third, 'title', 'de');
            $this->assertSame(1, $calls);
            $this->assertSame(0, $service->flushRequestedTranslations());
        } finally {
            Events::removeListener(TranslationsRequested::name(), $listener);
        }
    }

    public function testCollectionResumesAfterAListenerThrows(): void
    {
        $service = $this->service(new RequestedTranslationCollector(1));
        $dataset = $this->dataset($service);
        $third   = $this->reference($service, 3);
        $failing = static fn () => throw new RuntimeException('Queue unavailable.');
        Events::on(TranslationsRequested::name(), $failing);

        try {
            $dataset->getTranslation($third, 'title', 'de');
            $this->fail('The listener exception was hidden.');
        } catch (RuntimeException) {
            Events::removeListener(TranslationsRequested::name(), $failing);
        }

        Events::on(TranslationsRequested::name(), $this->listener);
        $dataset->getTranslation($third, 'title', 'de');
        $this->assertCount(1, $this->events);
    }

    public function testAServiceWithItsOwnConfigCollectsWithThatLimit(): void
    {
        Events::on(TranslationsRequested::name(), $this->listener);
        $service = $this->service(null, 1);

        $this->dataset($service)->getTranslation($this->reference($service, 3), 'title', 'de');
        $this->assertCount(1, $this->events);
    }

    public function testEndOfRequestAndServicesWorkWithoutServiceDiscovery(): void
    {
        $properties = [];

        // Simulate Config\Modules without 'services': CI4 then finds no package factory through Config\Services.
        foreach (['discovered' => true, 'serviceNames' => [], 'factories' => []] as $name => $value) {
            $property          = new ReflectionProperty(BaseService::class, $name);
            $properties[$name] = [$property, $property->getValue()];
            $property->setValue(null, $value);
        }

        try {
            Events::on(TranslationsRequested::name(), $this->listener);
            Events::trigger('post_system');
            $this->assertSame([], $this->events);

            // The package translatable() factory injects this shared collector.
            $shared = Services::translatableRequests();
            $this->assertSame($shared, Services::translatableRequests());

            $service = $this->service(null);
            $this->dataset($service)->localized('de');
            Events::trigger('post_system');
            $this->assertCount(1, $this->events);
        } finally {
            foreach ($properties as [$property, $value]) {
                $property->setValue(null, $value);
            }
        }
    }

    public function testRequestAndCommandEndFlushEveryCollector(): void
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

    private function service(?RequestedTranslationCollector $collector, int $limit = 1000, ?string $staleVersion = self::STALE_VERSION): TranslationService
    {
        $config                             = new Translatable();
        $config->supportedLocales           = ['bs', 'de', 'fr'];
        $config->requestedTranslationsLimit = $limit;
        $repository                         = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('fetchBatch')->willReturnCallback(
            function (string $type, array $ids, string $locale) use ($staleVersion): array {
                if ($locale !== 'de') {
                    return [];
                }

                $stale = ['entity_type' => $type, 'entity_id' => '2', 'field_name' => 'title', 'translated_value' => 'Alt', 'source_hash' => TranslationService::sourceHash('bs', 'Earlier')];
                $rows  = [
                    new Translation(['entity_type' => $type, 'entity_id' => '1', 'field_name' => 'title', 'translated_value' => 'Erste', 'source_hash' => TranslationService::sourceHash('bs', 'First'), 'version' => str_repeat('1', 32)]),
                    new Translation($staleVersion === null ? $stale : $stale + ['version' => $staleVersion]),
                ];
                if ($this->thirdTranslated) {
                    $rows[] = new Translation(['entity_type' => $type, 'entity_id' => '3', 'field_name' => 'title', 'translated_value' => 'Dritte', 'source_hash' => TranslationService::sourceHash('bs', 'Third'), 'version' => str_repeat('3', 32)]);
                }

                return $rows;
            },
        );

        return $collector === null ? new TranslationService(new FixedRepositoryResolver($repository), $config) : new TranslationService(new FixedRepositoryResolver($repository), $config, $collector);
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
