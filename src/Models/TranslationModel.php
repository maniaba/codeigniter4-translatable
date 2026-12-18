<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Models;

use CodeIgniter\Model;
use Config\Database;
use Maniaba\Translatable\Config\Translatable;
use Maniaba\Translatable\Entities\Translation;

final class TranslationModel extends Model
{
    protected $returnType    = Translation::class;
    protected $allowedFields = [
        'db_connection',
        'entity_type',
        'entity_id',
        'locale',
        'field_name',
        'translated_value',
        'source_locale',
        'source_hash',
    ];

    public function __construct(?Translatable $config = null)
    {
        $config ??= config('Translatable');
        $this->table   = $config->tableName();
        $this->DBGroup = $config->DBGroup ?? config(Database::class)->defaultGroup;

        parent::__construct();
    }
}
