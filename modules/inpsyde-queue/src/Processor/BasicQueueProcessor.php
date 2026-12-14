<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Processor;

use DateTime;
use Syde\Vendor\Zettle\Inpsyde\Queue\Exception\InvalidJobException;
use Syde\Vendor\Zettle\Inpsyde\Queue\Exception\QueueLockedException;
use Syde\Vendor\Zettle\Inpsyde\Queue\Exception\QueueRuntimeException;
use Syde\Vendor\Zettle\Inpsyde\Queue\Logger\LoggerProviderInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\Context;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRecord;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRecordFactoryInterface;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job\JobRepository;
use Syde\Vendor\Zettle\Inpsyde\Queue\Queue\QueueWalker;
use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use Syde\Vendor\Zettle\Psr\Log\LogLevel;
use Throwable;

/**
 * Class NetworkQueueProcessor
 *
 * Basically performs the current queue tasks in the process() method. Each site of the
 * network will execute this process in a cron job, bound to the action NetworkQueueProcessor::HOOK.
 *
 * @package Inpsyde\Queue\Queue
 */
class BasicQueueProcessor implements QueueProcessor, LoggerProviderInterface
{
    private JobRepository $jobRepository;

    private QueueWalker $walker;

    private LoggerInterface $logger;

    private JobRecordFactoryInterface $recordFactory;

    /**
     * @var callable
     */
    private $exceptionHandler;

    private int $maxRetriesCount;

    /**
     * @var callable(JobRecord): int
     */
    private $retryDelay;

    /**
     * @param callable(JobRecord): int|null $retryDelay Seconds to wait before retrying the failed
     *                                                  job record it receives. 0 retries right away.
     */
    public function __construct(
        JobRepository $jobRepository,
        JobRecordFactoryInterface $recordFactory,
        QueueWalker $walker,
        LoggerInterface $logger,
        int $maxRetriesCount,
        ?callable $exceptionHandler = null,
        ?callable $retryDelay = null
    ) {

        $this->jobRepository = $jobRepository;
        $this->recordFactory = $recordFactory;
        $this->walker = $walker;
        $this->logger = $logger;
        $this->maxRetriesCount = $maxRetriesCount;
        $this->exceptionHandler = $exceptionHandler ?? static function (): void {
        };
        $this->retryDelay = $retryDelay ?? static fn (): int => 0;
    }

    /**
     * @inheritDoc
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @inheritDoc
     */
    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * @inheritDoc
     */
    public function repository(): JobRepository
    {
        return $this->jobRepository;
    }

    /**
     * Lock the queue, walk over all available jobs, unlock again
     *
     * @return int
     * @throws QueueLockedException
     */
    public function process(): int
    {
        return $this->walker->walk([$this, 'processSingleJob']);
    }

    /**
     * @param JobRecord $jobRecord
     *
     * @return bool
     * @throws Throwable
     */
    public function processSingleJob(JobRecord $jobRecord): bool
    {
        $executed = false;

        $job = $jobRecord->job();
        $context = $jobRecord->context();

        try {
            $executed = $job->execute($context, $this->jobRepository, $this->logger);
            $this->logger->debug(
                sprintf(
                    "Executed Job '%s' with ID %d.",
                    $job->type(),
                    $context->id()
                ),
                (array) $context->args()
            );
        } catch (QueueRuntimeException $exception) {
            ($this->exceptionHandler)(
                new QueueRuntimeException(
                    sprintf(
                        "Failed to execute Job '%s' with ID %d",
                        $job->type(),
                        $context->id()
                    ),
                    $exception->getCode(),
                    $exception
                )
            );
        } catch (Throwable $exception) {
            /**
             * @psalm-suppress PossiblyInvalidArgument
             * getCode type
             */
            ($this->exceptionHandler)(
                new QueueRuntimeException(
                    sprintf(
                        "Unexpected error in %s. The job will now be deleted without retrying",
                        $job->type()
                    ),
                    $exception->getCode(),
                    $exception
                ),
                $this->logger,
                LogLevel::ERROR
            );
            $executed = true;
        }

        $this->jobRepository->delete($jobRecord);

        if (!$executed) {
            $this->maybeRetry($jobRecord);
        }

        return $executed;
    }

    /**
     * @param JobRecord $record
     *
     * @return JobRecord
     * @throws InvalidJobException
     */
    private function createRetry(JobRecord $record): JobRecord
    {
        $delay = max(0, (int) ($this->retryDelay)($record));

        return $this->recordFactory->fromData(
            $record->job()->type(),
            Context::fromArray(
                (array) $record->context()->args(),
                $record->context()->forSite(),
                $record->context()->retryCount() + 1,
                null,
                0,
                $delay > 0 ? new DateTime('@' . (time() + $delay)) : null
            )
        );
    }

    private function maybeRetry(JobRecord $record): bool
    {
        $maxRetries = $this->maxRetriesCount;

        if ($record->context()->retryCount() < $maxRetries) {
            try {
                $newRecord = $this->createRetry($record);
                $this->jobRepository->add($newRecord);
            } catch (InvalidJobException $exception) {
                ($this->exceptionHandler)($exception);

                return false;
            }

            $fails = $record->context()->retryCount() + 1;

            $this->logger->notice(
                "Job '{$record->job()->type()}' with ID {$record->context()->id()}
                failed {$fails}/{$maxRetries} times and will run again"
            );

            return true;
        }

        $this->logger->notice(
            "Job '{$record->job()->type()}' with ID {$record->context()->id()}
             has failed {$maxRetries} times and will NOT run again"
        );

        return false;
    }
}
