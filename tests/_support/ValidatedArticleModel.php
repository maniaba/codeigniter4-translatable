<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Support;

use Maniaba\Translatable\Attributes\Translatable;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

#[Translatable(
    key: 'validated_articles',
    fields: ['title', 'body'],
    sourceLocaleField: 'language',
    useModelValidationRules: true,
    validationRules: ['body' => 'max_length[35]'],
    localeValidationRules: ['de_ch' => ['body' => 'max_length[8]']],
)]
final class ValidatedArticleModel extends PortalModel
{
    use UseTranslatableModelTrait;

    protected $returnType      = Article::class;
    protected $validationRules = [
        'title' => 'required|min_length[3]',
        'body'  => 'required',
    ];
    protected $validationMessages = ['title' => ['min_length' => 'Supply a longer title.']];
}
