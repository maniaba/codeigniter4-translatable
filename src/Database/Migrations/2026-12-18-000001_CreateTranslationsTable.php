<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Database\Migrations;

use Maniaba\Translatable\Database\BaseMigration;
use Maniaba\Translatable\Database\TranslationSchema;

/**
 * Creates the translation table on the runner's connection, for every supported CI4 driver.
 */
final class CreateTranslationsTable extends BaseMigration
{
    public function up(): void
    {
        (new TranslationSchema($this->forge->getConnection(), $this->table))->create();
    }

    public function down(): void
    {
        $this->forge->dropTable($this->table, true);
    }
}
