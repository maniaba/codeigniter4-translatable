<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Events\Events;

// Report the translations requested during a request or Spark command once at its end.
$flushRequestedTranslations = static function (): void {
    Services::translatableRequests()->flush();
};

Events::on('post_system', $flushRequestedTranslations);
Events::on('post_command', $flushRequestedTranslations);
