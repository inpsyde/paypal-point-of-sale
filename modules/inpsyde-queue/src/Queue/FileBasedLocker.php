<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Queue;

/**
 * No timeout: the operating system releases an flock() when the process ends.
 * The file must not be deleted: a new file at the same path has a separate lock.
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
            // No usable lock file: run unlocked.
            return true;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock) {
            return false;
        }

        // Also reached if the file system does not support flock() ($wouldBlock is not set): run unlocked.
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
        // Read access is enough to lock a file owned by another user.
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
