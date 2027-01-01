<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Definition\EntityReference;
use Maniaba\Translatable\Exceptions\InvalidTranslation;
use Maniaba\Translatable\TranslationService;

/**
 * @internal
 */
final class IdentityTest extends CIUnitTestCase
{
    public function testSourceFingerprintUsesCanonicalLocaleAndExactText(): void
    {
        $this->assertSame(TranslationService::sourceHash('sr_Latn_RS', 'č'), TranslationService::sourceHash('sr-latn-rs', 'č'));
        $this->assertNotSame(TranslationService::sourceHash('bs', ''), TranslationService::sourceHash('bs', null));
        $this->assertNotSame(TranslationService::sourceHash('bs', 'text '), TranslationService::sourceHash('bs', 'text'));
    }

    public function testSourceFingerprintHashesTheV2ByteFormat(): void
    {
        $text = "\"a/b\"\n\u{2028}\0č";
        $this->assertSame(hash('sha256', "v2\x00sr-Latn-RS\x00\x01" . $text), TranslationService::sourceHash('sr_latn_rs', $text));
        $this->assertSame(hash('sha256', "v2\x00bs\x00\x00"), TranslationService::sourceHash('bs', null));
        $this->assertSame(hash('sha256', "v2\x00bs\x00\x01"), TranslationService::sourceHash('bs', ''));
    }

    public function testIdentityRejectsAmbiguousWhitespace(): void
    {
        $this->expectException(InvalidTranslation::class);
        new EntityReference('erp', 'articles', "42\u{00A0}");
    }
}
