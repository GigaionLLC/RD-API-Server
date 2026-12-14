<?php

namespace App\Logging;

use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * A log manager that installs RedactSecretsProcessor on every channel it builds.
 *
 * Laravel only honours a channel's `processors` list for the `monolog` driver; `single`, `daily`,
 * `syslog`, `errorlog` and `slack` are built with a fixed handler and no processors at all. So
 * instead of editing every channel (and every future one) in config/logging.php, the manager is
 * subclassed: whatever driver a channel resolves to, its Monolog logger gets the processor
 * before the first record is written.
 *
 * The processor list is checked first, so a channel resolved twice is not processed twice. A
 * logger that is not Monolog-backed (a custom driver returning something else) is left alone —
 * there is nothing to push a processor onto, and redacting at the formatter would be a different,
 * larger change.
 */
class RedactingLogManager extends LogManager
{
    /**
     * @param  string|null  $name
     * @param  array<string, mixed>|null  $config
     */
    public function get($name, ?array $config = null): LoggerInterface
    {
        $logger = parent::get($name, $config);

        if (! method_exists($logger, 'getLogger')) {
            return $logger;
        }

        $monolog = $logger->getLogger();

        if (! method_exists($monolog, 'pushProcessor') || ! method_exists($monolog, 'getProcessors')) {
            return $logger;
        }

        foreach ($monolog->getProcessors() as $processor) {
            if ($processor instanceof RedactSecretsProcessor) {
                return $logger;
            }
        }

        $monolog->pushProcessor($this->app->make(RedactSecretsProcessor::class));

        return $logger;
    }
}
