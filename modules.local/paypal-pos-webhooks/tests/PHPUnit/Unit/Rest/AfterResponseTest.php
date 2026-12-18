<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Webhooks\Rest\AfterResponse;

/**
 * Each test runs in its own process: once defined, a function stays defined and would
 * change which server function is found in the next test.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AfterResponseTest extends BrainMonkeyWpTestCase
{
    private $logger;

    /** @var array<int, array{callable, int}> */
    private array $shutdownHooks = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->shutdownHooks = [];
        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

        Functions\when('add_action')->alias(
            function (string $hook, callable $callback, int $priority = 10): void {
                if ($hook === 'shutdown') {
                    $this->shutdownHooks[] = [$callback, $priority];
                }
            }
        );
    }

    private function runShutdown(): void
    {
        foreach ($this->shutdownHooks as [$callback]) {
            $callback();
        }
    }

    /**
     * GIVEN a task is deferred
     * WHEN defer() returns
     * THEN the task has not run yet
     * AND it runs once the shutdown callback runs
     */
    public function testRunsTasksOnShutdown(): void
    {
        Functions\when('fastcgi_finish_request')->justReturn(true);
        $runs = 0;
        $testee = new AfterResponse($this->logger);

        $testee->defer(static function () use (&$runs): void {
            $runs++;
        });
        self::assertSame(0, $runs);

        $this->runShutdown();
        self::assertSame(1, $runs);
    }

    /**
     * GIVEN several tasks are deferred
     * WHEN the shutdown callback runs
     * THEN the shutdown hook was registered once at priority -100
     * AND the tasks run in the order they were deferred
     */
    public function testRegistersHookOnceAndKeepsOrder(): void
    {
        Functions\when('fastcgi_finish_request')->justReturn(true);
        $order = [];
        $testee = new AfterResponse($this->logger);

        foreach (['first', 'second', 'third'] as $name) {
            $testee->defer(static function () use (&$order, $name): void {
                $order[] = $name;
            });
        }
        $this->runShutdown();

        self::assertCount(1, $this->shutdownHooks);
        self::assertSame(-100, $this->shutdownHooks[0][1]);
        self::assertSame(['first', 'second', 'third'], $order);
    }

    /**
     * GIVEN the first of two deferred tasks throws
     * WHEN the shutdown callback runs
     * THEN the failure is logged as a warning
     * AND the second task still runs
     */
    public function testFailingTaskDoesNotStopOthers(): void
    {
        Functions\when('fastcgi_finish_request')->justReturn(true);
        $this->logger->shouldReceive('log')
            ->once()
            ->with('warning', Mockery::type('string'));
        $secondRan = false;
        $testee = new AfterResponse($this->logger);

        $testee->defer(static function (): void {
            throw new RuntimeException('boom');
        });
        $testee->defer(static function () use (&$secondRan): void {
            $secondRan = true;
        });
        $this->runShutdown();

        self::assertTrue($secondRan);
    }

    /**
     * GIVEN the server is PHP-FPM
     * WHEN the shutdown callback runs
     * THEN the response is ended before the first task runs
     */
    public function testEndsResponseBeforeTasks(): void
    {
        $calls = [];
        Functions\expect('fastcgi_finish_request')->once()->andReturnUsing(
            static function () use (&$calls): bool {
                $calls[] = 'end response';

                return true;
            }
        );
        $testee = new AfterResponse($this->logger);

        $testee->defer(static function () use (&$calls): void {
            $calls[] = 'task';
        });
        $this->runShutdown();

        self::assertSame(['end response', 'task'], $calls);
    }

    /**
     * GIVEN the server is LiteSpeed and has no FastCGI function
     * WHEN the shutdown callback runs
     * THEN the response is ended through LiteSpeed before the task runs
     */
    public function testUsesLitespeedWithoutFastcgi(): void
    {
        $calls = [];
        Functions\expect('litespeed_finish_request')->once()->andReturnUsing(
            static function () use (&$calls): bool {
                $calls[] = 'end response';

                return true;
            }
        );
        $testee = new AfterResponse($this->logger);

        $testee->defer(static function () use (&$calls): void {
            $calls[] = 'task';
        });
        $this->runShutdown();

        self::assertSame(['end response', 'task'], $calls);
    }

    /**
     * GIVEN the server can not end a response early
     * WHEN the shutdown callback runs
     * THEN a debug line is logged
     * AND the task still runs
     */
    public function testLogsDebugWithoutSupport(): void
    {
        $this->logger->shouldReceive('debug')->once()->with(Mockery::type('string'));
        $ran = false;
        $testee = new AfterResponse($this->logger);

        $testee->defer(static function () use (&$ran): void {
            $ran = true;
        });
        $this->runShutdown();

        self::assertTrue($ran);
    }
}
