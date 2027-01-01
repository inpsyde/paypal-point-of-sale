<?php # -*- coding: utf-8 -*-
declare(strict_types=1);

namespace Inpsyde\OneStock\UnitTests\Queue;

use Inpsyde\Queue\Exception\QueueLockedException;
use Inpsyde\Queue\Processor\BasicQueueProcessor;
use Inpsyde\Queue\Processor\LockingQueueProcessor;
use Inpsyde\Queue\Queue\Locker;
use Mockery;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use RuntimeException;

class LockingQueueProcessorTest extends BrainMonkeyWpTestCase
{
    /**
     * GIVEN the queue lock is taken by another run
     * WHEN the queue is processed
     * THEN the run is rejected as locked
     * AND no job is processed and the other run's lock is not released
     */
    public function testProcessWhenLockedThrows(): void
    {
        $locker = Mockery::mock(Locker::class);
        $locker->allows('lock')->andReturn(false);
        $locker->shouldNotReceive('unlock');

        $inner = Mockery::mock(BasicQueueProcessor::class);
        $inner->shouldNotReceive('process');

        $testee = new LockingQueueProcessor($inner, $locker);

        $this->expectException(QueueLockedException::class);

        $testee->process();
    }

    /**
     * GIVEN the queue lock is free
     * WHEN the queue is processed
     * THEN the number of processed jobs is returned
     * AND the lock is released once
     */
    public function testProcessWhenFreeRunsAndUnlocks(): void
    {
        $locker = Mockery::mock(Locker::class);
        $locker->allows('lock')->andReturn(true);
        $locker->shouldReceive('unlock')->once()->andReturn(true);

        $inner = Mockery::mock(BasicQueueProcessor::class);
        $inner->shouldReceive('process')->once()->andReturn(3);

        $testee = new LockingQueueProcessor($inner, $locker);

        $this->assertSame(3, $testee->process());
    }

    /**
     * GIVEN the queue lock is free
     * WHEN processing the jobs fails with an exception
     * THEN the exception reaches the caller
     * AND the lock is released once
     */
    public function testProcessWhenFailingUnlocks(): void
    {
        $locker = Mockery::mock(Locker::class);
        $locker->allows('lock')->andReturn(true);
        $locker->shouldReceive('unlock')->once()->andReturn(true);

        $failure = new RuntimeException('Job failed');
        $inner = Mockery::mock(BasicQueueProcessor::class);
        $inner->allows('process')->andThrow($failure);

        $testee = new LockingQueueProcessor($inner, $locker);

        $this->expectExceptionObject($failure);

        $testee->process();
    }
}
