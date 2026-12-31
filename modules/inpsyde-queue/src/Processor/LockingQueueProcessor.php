<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Processor;

use Syde\Vendor\Zettle\Inpsyde\Queue\Exception\QueueLockedException;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Locker;

class LockingQueueProcessor implements QueueProcessor
{
    use DecoratingLoggingProviderTrait;

    private QueueProcessor $inner;

    private Locker $locker;

    public function __construct(QueueProcessor $inner, Locker $locker)
    {
        $this->inner = $inner;
        $this->locker = $locker;
    }

    public function repository(): JobRepository
    {
        return $this->inner()->repository();
    }

    public function process(): int
    {
        if (!$this->locker->lock()) {
            throw new QueueLockedException(
                sprintf(
                    'The queue is currently locked by %s',
                    get_class($this->locker) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                )
            );
        }

        try {
            return $this->inner()->process();
        } finally {
            $this->locker->unlock();
        }
    }

    protected function inner(): QueueProcessor
    {
        return $this->inner;
    }
}
