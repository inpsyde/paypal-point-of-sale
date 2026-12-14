<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Processor;

use Syde\Vendor\Zettle\Inpsyde\Queue\NetworkState;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\EphemeralJobRepository;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobIterator;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRecordFactoryInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Locker;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\QueueWalker;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\StoppableQueueWalker;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Stopper;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\UnstoppableQueueWalker;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Psr\Log\NullLogger;

/**
 * Streamlines the creation of QueueProcessor instances with a fluent API
 */
class ProcessorBuilder
{
    private JobRepository $repository;

    private ?Stopper $stopper = null;

    private array $types = [];

    private LoggerInterface $logger;

    private JobRecordFactoryInterface $jobRecordFactory;

    private ?Locker $locker = null;

    private bool $isMultisite = false;

    /**
     * @var callable|null
     */
    private $exceptionHandler = null;

    private int $maxRetriesCount = 0;

    /**
     * @var callable|null
     */
    private $retryDelay = null;

    public function __construct(
        JobRecordFactoryInterface $jobRecordFactory
    ) {

        $this->repository = new EphemeralJobRepository();
        $this->jobRecordFactory = $jobRecordFactory;
    }

    public function withStopper(Stopper $stopper): self
    {
        $this->stopper = $stopper;

        return $this;
    }

    /**
     * Adds a Locker to the Builder
     * This will cause usage of the LockingQueueProcessor decorator during build()
     * @param Locker $locker
     *
     * @return $this
     */
    public function withLocker(Locker $locker): self
    {
        $this->locker = $locker;

        return $this;
    }

    /**
     * Uses a specific JobRepository. By default, EphemeralJobRepository is used
     * @param JobRepository $repository
     *
     * @return $this
     */
    public function withRepository(JobRepository $repository): self
    {
        $this->repository = $repository;

        return $this;
    }

    public function withLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Makes the resulting processor work only on the specified types of jobs
     * @param array $types
     *
     * @return $this
     */
    public function withJobTypes(array $types): self
    {
        $this->types = $types;

        return $this;
    }

    /**
     * If this is configured, the Processor will be built wrapped in a NetworkQueueProcessor
     * @param bool $state
     *
     * @return $this
     */
    public function withNetworkSupport(bool $state = true): self
    {
        $this->isMultisite = $state;

        return $this;
    }

    public function withExceptionHandler(callable $handler): self
    {
        $this->exceptionHandler = $handler;

        return $this;
    }

    public function withMaxRetriesCount(int $maxRetriesCount): self
    {
        $this->maxRetriesCount = $maxRetriesCount;

        return $this;
    }

    /**
     * Delays retries of failed jobs. The callable receives the failed JobRecord and returns
     * the seconds to wait; 0 retries right away, which is also the default.
     */
    public function withRetryDelay(callable $retryDelay): self
    {
        $this->retryDelay = $retryDelay;

        return $this;
    }

    public function build(): QueueProcessor
    {
        $jobIterator = new JobIterator($this->repository, $this->types);
        $queueWalker = $this->createWalker($jobIterator);

        $queueProcessor = new BasicQueueProcessor(
            $this->repository,
            $this->jobRecordFactory,
            $queueWalker,
            $this->logger ?? new NullLogger(),
            $this->maxRetriesCount,
            $this->exceptionHandler ?? static function (): void {
            },
            $this->retryDelay
        );

        if ($this->locker) {
            $queueProcessor = new LockingQueueProcessor($queueProcessor, $this->locker);
        }

        if ($this->isMultisite) {
            $queueProcessor = new NetworkQueueProcessor(
                $queueProcessor,
                static function (): NetworkState {
                    return NetworkState::create();
                }
            );
        }

        return $queueProcessor;
    }

    private function createWalker(JobIterator $jobIterator): QueueWalker
    {
        if ($this->stopper) {
            return new StoppableQueueWalker(
                $jobIterator,
                $this->stopper
            );
        }

        return new UnstoppableQueueWalker($jobIterator);
    }
}
