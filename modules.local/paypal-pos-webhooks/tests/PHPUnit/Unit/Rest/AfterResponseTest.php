<?php

declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Webhooks\Rest\AfterResponse;

/**
 * Separate processes: a stubbed server function would stay defined for the next test.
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
     * GIVEN several deferred tasks
     * WHEN shutdown runs
     * THEN one hook at -100 runs them in order
     */
    public function testRegistersHookOnce(): void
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
     * GIVEN a throwing task
     * WHEN shutdown runs
     * THEN it is logged and the next task runs
     */
    public function testFailingTaskIsIsolated(): void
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
     * GIVEN PHP-FPM
     * WHEN shutdown runs
     * THEN the response ends before the tasks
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
     * GIVEN LiteSpeed
     * WHEN shutdown runs
     * THEN LiteSpeed ends the response
     */
    public function testUsesLitespeed(): void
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
     * GIVEN no early response support
     * WHEN shutdown runs
     * THEN a debug line is logged and the task runs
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
