<?php

declare(strict_types=1);

namespace Maniaba\Translatable\Config;

use CodeIgniter\Events\Events;
use Maniaba\Translatable\Reading\RequestedTranslationCollector;

// Report the translations requested during a request or Spark command once at its end. Only collectors that hold
// entries are flushed, so a request that never read translations resolves no service.
Events::on('post_system', [RequestedTranslationCollector::class, 'flushAll']);
Events::on('post_command', [RequestedTranslationCollector::class, 'flushAll']);
