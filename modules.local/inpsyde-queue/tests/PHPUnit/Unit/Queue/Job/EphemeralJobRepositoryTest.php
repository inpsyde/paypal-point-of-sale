<?php
declare(strict_types=1);

namespace Inpsyde\Queue\Tests\Unit\Queue\Job;

use Inpsyde\Queue\Queue\Job\BasicJobRecord;
use Inpsyde\Queue\Queue\Job\ContextInterface;
use Inpsyde\Queue\Queue\Job\EphemeralJobRepository;
use Inpsyde\Queue\Queue\Job\Job;
use Inpsyde\Queue\Queue\Job\JobRecord;
use Mockery;
use MonkeryTestCase\BrainMonkeyWpTestCase;

class EphemeralJobRepositoryTest extends BrainMonkeyWpTestCase
{
    private function record(string $type): JobRecord
    {
        $job = Mockery::mock(Job::class);
        $job->allows('type')->andReturn($type);

        return new BasicJobRecord($job, Mockery::mock(ContextInterface::class));
    }

    /**
     * @param string[] $types
     */
    private function repositoryWith(array $types): EphemeralJobRepository
    {
        $repository = new EphemeralJobRepository();
        foreach ($types as $type) {
            $repository->add($this->record($type));
        }

        return $repository;
    }

    /**
     * GIVEN an empty repository
     * WHEN counting without types
     * THEN the count is zero
     */
    public function testCountOfEmptyRepositoryIsZero(): void
    {
        self::assertSame(0, (new EphemeralJobRepository())->count());
    }

    /**
     * GIVEN a repository holding several jobs of different types
     * WHEN counting without types
     * THEN every job is counted
     */
    public function testCountWithoutTypesCountsAllJobs(): void
    {
        $repository = $this->repositoryWith(['a', 'a', 'b', 'c']);

        self::assertSame(4, $repository->count());
    }

    /**
     * GIVEN a repository holding jobs of different types
     * WHEN counting for specific types
     * THEN only jobs of those types are counted
     *
     * @dataProvider countByTypesProvider
     *
     * @param string[] $types
     */
    public function testCountWithTypesCountsOnlyMatchingJobs(array $types, int $expected): void
    {
        $repository = $this->repositoryWith(['a', 'a', 'b', 'c']);

        self::assertSame($expected, $repository->count($types));
    }

    public function countByTypesProvider(): array
    {
        return [
            'single type with several jobs' => [['a'], 2],
            'single type with one job' => [['b'], 1],
            'several types' => [['a', 'c'], 3],
            'type without jobs' => [['missing'], 0],
        ];
    }

    /**
     * GIVEN a repository holding three jobs
     * WHEN one job is deleted
     * THEN the count drops by one
     */
    public function testCountReflectsDeletedJob(): void
    {
        $repository = new EphemeralJobRepository();
        $records = [$this->record('a'), $this->record('a'), $this->record('b')];
        $repository->add(...$records);

        $repository->delete($records[0]);

        self::assertSame(2, $repository->count());
    }

    /**
     * GIVEN a repository holding jobs
     * WHEN the repository is flushed
     * THEN the count is zero
     */
    public function testCountIsZeroAfterFlush(): void
    {
        $repository = $this->repositoryWith(['a', 'b']);

        $repository->flush();

        self::assertSame(0, $repository->count());
    }
}
