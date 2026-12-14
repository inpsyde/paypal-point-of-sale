<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Job;

use DateTime;
use stdClass;

interface ContextInterface
{
    public function id(): int;

    /**
     * The blog ID of the site the job is supposed to run on
     * @return int
     */
    public function forSite(): int;

    /**
     * Scalar (or at least serializable) arguments for the job instance
     */
    public function args(): stdClass;

    /**
     * Time of creation of the Job
     * @return DateTime
     */
    public function created(): DateTime;

    /**
     * Jobs may be re-run after failure for a set amount of times.
     * This methods returns the amount of times a Job has been retried.
     * @return int
     */
    public function retryCount(): int;

    /**
     * The earliest time (UTC) the job may run, e.g. to back off before a retry.
     * Null means right away.
     */
    public function notBefore(): ?DateTime;

    /**
     * Returns a new instance of ContextInterface with the retry count incremented by 1
     * @return static
     */
    public function withIncrementedRetryCount(): self;
}
