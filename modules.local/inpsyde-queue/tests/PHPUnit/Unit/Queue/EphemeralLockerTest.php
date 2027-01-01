<?php

declare(strict_types=1);

namespace Inpsyde\OneStock\UnitTests\Queue;

use Inpsyde\Queue\Queue\EphemeralLocker;
use PHPUnit\Framework\TestCase;

class EphemeralLockerTest extends TestCase
{
    /**
     * GIVEN the lock is taken
     * WHEN it is requested again
     * THEN it is refused
     */
    public function testLockWhenAlreadyHeldFails(): void
    {
        $locker = new EphemeralLocker();
        $locker->lock();

        $this->assertFalse($locker->lock());
    }

    /**
     * GIVEN the lock was taken and released
     * WHEN it is requested again
     * THEN it is granted
     */
    public function testLockWhenReleasedSucceeds(): void
    {
        $locker = new EphemeralLocker();
        $locker->lock();
        $locker->unlock();

        $this->assertTrue($locker->lock());
    }
}
