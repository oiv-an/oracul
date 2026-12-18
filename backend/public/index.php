<?php

use App\Kernel;

// LLM turns with web search and long TTS clips routinely exceed PHP's default 30 s limit.
// curl has its own timeouts (up to 240 s), so give the request enough wall time to finish.
set_time_limit(300);

require_once dirname(__DIR__) . '/vendor/autoload_runtime.php';

return function (array $context) {
    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
