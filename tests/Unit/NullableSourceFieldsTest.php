<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Attributes\Translatable as TranslationAttribute;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Contracts\TranslationRepositoryInterface;
use Maniaba\Translatable\Exceptions\InvalidDefinition;
use Maniaba\Translatable\Tests\Support\FixedRepositoryResolver;
use Maniaba\Translatable\Tests\Support\PortalModel;
use Maniaba\Translatable\TranslationService;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class NullableSourceFieldsTest extends CIUnitTestCase
{
    #[DataProvider('provideRejectsInvalidDeclarations')]
    public function testRejectsInvalidDeclarations(string $model): void
    {
        $service = new TranslationService(new FixedRepositoryResolver($this->createStub(TranslationRepositoryInterface::class)), new Translatable());
        $this->expectException(InvalidDefinition::class);
        $service->reference(model($model, false), 1);
    }

    /**
     * @return iterable<string, array{class-string<PortalModel>}>
     */
    public static function provideRejectsInvalidDeclarations(): iterable
    {
        yield 'undeclared column' => [UndeclaredNullableField::class];

        yield 'duplicate column' => [DuplicateNullableField::class];

        yield 'alias override' => [NullableAliasOverride::class];
    }
}

#[TranslationAttribute(fields: ['title'], sourceLocale: 'bs', nullableSourceFields: ['body'])]
final class UndeclaredNullableField extends PortalModel
{
    protected $DBGroup = 'default';
}

#[TranslationAttribute(fields: ['body'], sourceLocale: 'bs', nullableSourceFields: ['body', 'body'])]
final class DuplicateNullableField extends PortalModel
{
    protected $DBGroup = 'default';
}

#[TranslationAttribute(aliasOf: PortalModel::class, nullableSourceFields: ['body'])]
final class NullableAliasOverride extends PortalModel
{
    protected $DBGroup = 'default';
}
