<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\EntityReference;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\TranslationService;

final class IdentityTest extends CIUnitTestCase
{
    public function testSourceFingerprintUsesCanonicalLocaleAndExactText(): void
    {
        self::assertSame(TranslationService::sourceHash('sr_Latn_RS', 'č'), TranslationService::sourceHash('sr-latn-rs', 'č'));
        self::assertNotSame(TranslationService::sourceHash('bs', ''), TranslationService::sourceHash('bs', null));
        self::assertNotSame(TranslationService::sourceHash('bs', 'text '), TranslationService::sourceHash('bs', 'text'));
    }

    public function testIdentityRejectsAmbiguousWhitespace(): void
    {
        $this->expectException(InvalidTranslation::class);
        new EntityReference('erp', 'articles', "42\u{00A0}");
    }
}
