<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Queue;

/**
 * Needs no timeout: the operating system releases an flock() when the process ends, even after a crash.
 * Never delete the file: another process could lock a new one at the same path while this lock is still held.
 */
class FileBasedLocker implements Locker
{
    private string $file;

    /**
     * @var resource|null
     */
    private $handle = null;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    public function lock(): bool
    {
        if ($this->handle !== null) {
            return false;
        }

        $handle = $this->openFile();
        if ($handle === null) {
            // Run unlocked, otherwise the queue would never run.
            return true;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock) {
            return false;
        }

        // Without $wouldBlock, a failed flock() means the file system does not support it: run unlocked too.
        $this->handle = $handle;

        return true;
    }

    public function unlock(): bool
    {
        if ($this->handle === null) {
            return true;
        }

        $isReleased = flock($this->handle, LOCK_UN);
        $this->handle = null;

        return $isReleased;
    }

    /**
     * @return resource|null
     */
    private function openFile(): mixed
    {
        // Read access is enough to lock a file that another user created, such as root through WP-CLI.
        foreach (['c', 'r'] as $mode) {
            // WP_Filesystem cannot lock files.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
            $handle = @fopen($this->file, $mode);
            if ($handle !== false) {
                return $handle;
            }
        }

        return null;
    }
}
