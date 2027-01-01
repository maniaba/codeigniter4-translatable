<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Tests\Unit;

use CodeIgniter\Model;
use CodeIgniter\Test\CIUnitTestCase;
use Maniaba\Translatable\Traits\UseTranslatableModelTrait;

/**
 * @internal
 */
final class ModelInitializationTest extends CIUnitTestCase
{
    public function testAliasedInitializerKeepsExistingCallbacksWithoutDuplicates(): void
    {
        $model = new class () extends Model {
            use UseTranslatableModelTrait {
                initialize as private initializeTranslations;
            }

            protected $DBGroup   = 'default';
            protected $table     = 'articles';
            protected $afterFind = ['attachTranslationContext'];

            protected function initialize(): void
            {
                $this->afterFind[] = 'markInspected';
                $this->initializeTranslations();
            }

            /**
             * @param array<string, mixed> $event
             *
             * @return array<string, mixed>
             */
            protected function markInspected(array $event): array
            {
                return $event;
            }
        };

        $this->assertSame(['attachTranslationContext', 'markInspected'], $model->__get('afterFind'));
    }
}
