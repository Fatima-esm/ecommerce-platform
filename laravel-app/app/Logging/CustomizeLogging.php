<?php

namespace App\Logging;

use Monolog\Logger;

class CustomizeLogging
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(
            new SensitiveDataRedactor()
        );
    }
}