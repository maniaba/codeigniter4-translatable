<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(
    key: 'nullable_articles',
    fields: ['title', 'body'],
    sourceLocaleField: 'language',
    nullableSourceFields: ['body'],
)]
final class NullableArticleModel extends PortalModel
{
    use UseTranslatableModelTrait;

    protected $returnType = Article::class;
}
