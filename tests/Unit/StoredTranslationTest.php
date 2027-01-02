<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Entities\Translation;
use Maniaba\Translatable\Enums\TranslationStatusEnum;
use Maniaba\Translatable\Events\TranslationsRequested;
use Maniaba\Translatable\Exceptions\IncompleteProjection;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\Reading\RequestedTranslationCollector;
use Maniaba\Translatable\Reading\TranslationDataset;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\TranslationService;

/**
 * @internal
 */
final class StoredTranslationTest extends CIUnitTestCase
{
    private const string CURRENT_VERSION = '11111111111111111111111111111111';
    private const string STALE_VERSION   = '22222222222222222222222222222222';

    /**
     * @var list<string>
     */
    private array $fetched = [];

    public function testStoredReturnsTheExactRowWhetherCurrentOrStale(): void
    {
        [$service, $dataset] = $this->dataset();
        $current             = $dataset->stored($service->reference(new StoredModel(), 1), 'title', 'de');
        $stale               = $dataset->stored($service->reference(new StoredModel(), 2), 'title', 'de');

        $this->assertSame(['Erste', self::CURRENT_VERSION], [$current?->translated_value, $current?->version]);
        $this->assertSame(TranslationService::sourceHash('bs', 'First'), $current->source_hash);
        // The display read hides the stale row, while the stored read exposes its value and version for a guarded write.
        $this->assertNull($dataset->getTranslation($service->reference(new StoredModel(), 2), 'title', 'de'));
        $this->assertSame(['Alt', self::STALE_VERSION], [$stale?->translated_value, $stale?->version]);
        $this->assertNotSame(TranslationService::sourceHash('bs', 'Second'), $stale->source_hash);
        $this->assertSame(TranslationStatusEnum::Stale, $dataset->coverage($service->reference(new StoredModel(), 2), 'title', 'de')->status);
    }

    public function testEditsToTheReturnedRowDoNotChangeTheDataset(): void
    {
        [$service, $dataset] = $this->dataset();
        $first               = $service->reference(new StoredModel(), 1);
        $draft               = $dataset->stored($first, 'title', 'de');
        $this->assertNotNull($draft);
        $draft->translated_value = 'Unpublished';
        $draft->version          = str_repeat('f', 32);

        $this->assertSame('Erste', $dataset->getTranslation($first, 'title', 'de'));
        $again = $dataset->stored($first, 'title', 'de');
        $this->assertSame(['Erste', self::CURRENT_VERSION], [$again?->translated_value, $again?->version]);
        $this->assertNotSame($draft, $again);
        $this->assertSame(['de'], $this->fetched);
    }

    public function testStoredAppliesNoFallbackAndIgnoresTheSourceLocale(): void
    {
        [$service, $dataset] = $this->dataset();
        $first               = $service->reference(new StoredModel(), 1);

        $this->assertNull($dataset->stored($service->reference(new StoredModel(), 3), 'title', 'de'));
        // de-CH falls back to de for display, but no de-CH row is stored.
        $this->assertSame('Erste', $dataset->withFallback($first, 'title', 'de-CH'));
        $this->assertNull($dataset->stored($first, 'title', 'de-CH'));
        $this->assertNull($dataset->stored($first, 'title', 'bs'));
    }

    public function testStoredReusesTheLoadedBatchAndRecordsNoRequestedTranslation(): void
    {
        $listener = static function (): void {
        };
        Events::on(TranslationsRequested::name(), $listener);

        try {
            $collector           = new RequestedTranslationCollector(1000);
            [$service, $dataset] = $this->dataset($collector);

            foreach ([1, 2, 3] as $id) {
                $dataset->stored($service->reference(new StoredModel(), $id), 'title', 'de');
            }
            $this->assertSame(0, $collector->flush());

            // Display reads then use the same batch and report the stale and missing fields.
            $dataset->localized('de');
            $this->assertSame(['de'], $this->fetched);
            $this->assertSame(2, $collector->flush());
        } finally {
            Events::removeListener(TranslationsRequested::name(), $listener);
        }
    }

    public function testStoredValidatesTheMemberFieldAndLocale(): void
    {
        [$service, $dataset] = $this->dataset();
        $partial             = $service->dataset(new StoredModel(), [['article_id' => 9, 'body' => 'Text']]);
        $cases               = [
            'member' => [static fn () => $dataset->stored($service->reference(new StoredModel(), 99), 'title', 'de'), InvalidTranslation::class, lang('Translatable.datasetMember')],
            'field'  => [static fn () => $dataset->stored($service->reference(new StoredModel(), 1), 'summary', 'de'), InvalidTranslation::class, lang('Translatable.invalidField', ['summary'])],
            'column' => [static fn () => $partial->stored($service->reference(new StoredModel(), 9), 'title', 'de'), IncompleteProjection::class, lang('Translatable.incompleteProjection', ['title'])],
            'locale' => [static fn () => $dataset->stored($service->reference(new StoredModel(), 1), 'title', 'fr'), InvalidTranslation::class, lang('Translatable.unsupportedLocale', ['fr'])],
        ];

        foreach ($cases as $case => [$read, $exception, $message]) {
            try {
                $read();
                $this->fail("The {$case} was not validated.");
            } catch (IncompleteProjection|InvalidTranslation $e) {
                $this->assertInstanceOf($exception, $e, $case);
                $this->assertSame($message, $e->getMessage(), $case);
            }
        }
        $this->assertSame([], $this->fetched);
    }

    /**
     * @return array{TranslationService, TranslationDataset}
     */
    private function dataset(?RequestedTranslationCollector $collector = null): array
    {
        $config                   = new Translatable();
        $config->supportedLocales = ['de', 'de-CH'];
        $config->fallbackLocales  = ['de-CH' => ['de']];
        $repository               = $this->createMock(TranslationRepositoryInterface::class);
        $repository->method('fetchBatch')->willReturnCallback(
            function (string $type, array $ids, string $locale): array {
                $this->fetched[] = $locale;

                return $locale !== 'de' ? [] : [
                    new Translation(['entity_type' => $type, 'entity_id' => '1', 'field_name' => 'title', 'translated_value' => 'Erste', 'source_hash' => TranslationService::sourceHash('bs', 'First'), 'version' => self::CURRENT_VERSION]),
                    new Translation(['entity_type' => $type, 'entity_id' => '2', 'field_name' => 'title', 'translated_value' => 'Alt', 'source_hash' => TranslationService::sourceHash('bs', 'Earlier'), 'version' => self::STALE_VERSION]),
                ];
            },
        );
        $service = $collector === null
            ? new TranslationService(new FixedRepositoryResolver($repository), $config)
            : new TranslationService(new FixedRepositoryResolver($repository), $config, $collector);

        return [$service, $service->dataset(new StoredModel(), [
            ['article_id' => 1, 'title' => 'First', 'body' => null],
            ['article_id' => 2, 'title' => 'Second', 'body' => null],
            ['article_id' => 3, 'title' => 'Third', 'body' => null],
        ])];
    }
}

#[TranslationAttribute(fields: ['title', 'body'], sourceLocale: 'bs')]
final class StoredModel extends PortalModel
{
    protected $DBGroup = 'default';
}
