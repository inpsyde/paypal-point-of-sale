<?php

declare(strict_types=1);

namespace Inpsyde\OneStock\UnitTests\Queue;

use Inpsyde\Queue\Queue\FileBasedLocker;
use PHPUnit\Framework\TestCase;

class FileBasedLockerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . '/' . uniqid('queue-locker-test-', true) . '.flock';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->file)) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    /**
     * GIVEN one queue run holds the lock
     * WHEN a second run tries to take it
     * THEN the second run does not get it
     */
    public function testLockWhenHeldByOtherFails(): void
    {
        $holder = new FileBasedLocker($this->file);
        $other = new FileBasedLocker($this->file);
        $holder->lock();

        $this->assertFalse($other->lock());
    }

    /**
     * GIVEN one queue run held the lock and released it
     * WHEN a second run tries to take it
     * THEN the second run gets it
     */
    public function testLockWhenReleasedSucceeds(): void
    {
        $holder = new FileBasedLocker($this->file);
        $other = new FileBasedLocker($this->file);
        $holder->lock();
        $holder->unlock();

        $this->assertTrue($other->lock());
    }

    /**
     * GIVEN a queue run already holds the lock
     * WHEN the same run tries to take it again
     * THEN it is refused
     */
    public function testLockWhenAlreadyHeldFails(): void
    {
        $holder = new FileBasedLocker($this->file);
        $holder->lock();

        $this->assertFalse($holder->lock());
    }

    /**
     * GIVEN one queue run holds the lock
     * WHEN a run that never got it releases the lock
     * THEN the lock stays with its holder
     */
    public function testUnlockWhenNotHolderKeepsLock(): void
    {
        $holder = new FileBasedLocker($this->file);
        $bystander = new FileBasedLocker($this->file);
        $holder->lock();
        $bystander->lock();

        $bystander->unlock();

        $this->assertFalse((new FileBasedLocker($this->file))->lock());
    }

    /**
     * GIVEN a finished run released the lock and another run holds it now
     * WHEN the finished run releases the lock again, as at shutdown
     * THEN the lock stays with the current holder
     */
    public function testUnlockWhenRepeatedKeepsNextLock(): void
    {
        $finished = new FileBasedLocker($this->file);
        $holder = new FileBasedLocker($this->file);
        $finished->lock();
        $finished->unlock();
        $holder->lock();

        $finished->unlock();

        $this->assertFalse((new FileBasedLocker($this->file))->lock());
    }

    /**
     * GIVEN a queue run holds the lock
     * WHEN it releases the lock
     * THEN the lock file stays in place for later runs
     */
    public function testUnlockKeepsFile(): void
    {
        $holder = new FileBasedLocker($this->file);
        $holder->lock();

        $holder->unlock();

        $this->assertFileExists($this->file);
    }

    /**
     * GIVEN the lock file is read-only, as when another system user created it
     * WHEN two runs try to take the lock
     * THEN only the first one gets it
     */
    public function testLockWhenReadOnlyExcludesOthers(): void
    {
        touch($this->file);
        chmod($this->file, 0444);
        $holder = new FileBasedLocker($this->file);
        $other = new FileBasedLocker($this->file);

        $this->assertTrue($holder->lock());
        $this->assertFalse($other->lock());
    }

    /**
     * GIVEN the directory for the lock file does not exist
     * WHEN a queue run takes and releases the lock
     * THEN both succeed, so that the queue runs unlocked instead of never
     */
    public function testLockWhenDirectoryMissingSucceeds(): void
    {
        $locker = new FileBasedLocker($this->file . '/missing/queue.flock');

        $this->assertTrue($locker->lock());
        $this->assertTrue($locker->unlock());
    }
}
