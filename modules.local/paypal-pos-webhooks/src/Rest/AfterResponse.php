<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks\Rest;

use Inpsyde\Queue\ExceptionLoggingTrait;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs tasks on shutdown, after the response was sent.
 * Only PHP-FPM and LiteSpeed can end a response early. Elsewhere, such as mod_php,
 * the client waits until the tasks finish.
 */
class AfterResponse
{
    use ExceptionLoggingTrait;

    private LoggerInterface $logger;

    /**
     * @var list<callable(): void>
     */
    private array $tasks = [];

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    /**
     * @param callable(): void $task
     */
    public function defer(callable $task): void
    {
        if ($this->tasks === []) {
            // Early, so the response ends before other shutdown callbacks run.
            add_action(
                'shutdown',
                function (): void {
                    $this->runTasks();
                },
                -100
            );
        }

        $this->tasks[] = $task;
    }

    private function runTasks(): void
    {
        $tasks = $this->tasks;
        $this->tasks = [];

        if (!$this->tryEndResponse()) {
            $this->logger->debug('The server cannot end the response early, so deferred tasks delay it.');
        }

        foreach ($tasks as $task) {
            try {
                $task();
            } catch (Throwable $throwable) {
                $this->logException($throwable, $this->logger);
            }
        }
    }

    private function tryEndResponse(): bool
    {
        if (function_exists('fastcgi_finish_request')) {
            return fastcgi_finish_request();
        }

        if (function_exists('litespeed_finish_request')) {
            return litespeed_finish_request();
        }

        return false;
    }
}
