<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Webhooks\ProcessedWebhookMessages;

class ProcessedWebhookMessagesTest extends BrainMonkeyWpTestCase
{
    private $wpdb;

    private $logger;

    /** @var array<int, array{string, array}> */
    private array $prepared = [];

    private int|false $insertResult = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepared = [];
        $this->insertResult = 1;

        $this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $this->wpdb =Mockery::mock(wpdb::class);
        $this->wpdb->options = 'wp_options';
        $this->wpdb->last_error = '';
        $this->wpdb->allows('esc_like')->andReturnArg(0);
        $this->wpdb->allows('prepare')->andReturnUsing(
            function (string $sql, ...$args): string {
                $this->prepared[] = [$sql, $args];

                return $sql;
            }
        );
        $this->wpdb->allows('query')->andReturnUsing(
            fn(string $sql) => str_starts_with($sql, 'INSERT') ? $this->insertResult : 0
        );
    }

    private function createTestee(): ProcessedWebhookMessages
    {
        return new ProcessedWebhookMessages($this->wpdb, $this->logger);
    }

    /**
     * @return array<int, array>
     */
    private function preparedStatements(string $type): array
    {
        return array_values(
            array_filter(
                $this->prepared,
                static fn(array $statement): bool => str_starts_with($statement[0], $type)
            )
        );
    }

    /**
     * GIVEN the database reports a result for the message row insert
     * WHEN the message is claimed
     * THEN only an already existing row counts as a duplicate
     *
     * @dataProvider claimResultProvider
     */
    public function testClaimResult(int|false $queryResult, bool $expected): void
    {
        $this->insertResult = $queryResult;

        self::assertSame($expected, $this->createTestee()->claim('message-1'));
    }

    public function claimResultProvider(): array
    {
        return [
            'first claim'                    => [1, true],
            'duplicate claim'                => [0, false],
            'database error keeps message'   => [false, true],
        ];
    }

    /**
     * GIVEN the database fails to insert the message row
     * WHEN the message is claimed
     * THEN a warning with the message ID and the database error is logged
     * AND the message still counts as claimed
     */
    public function testFailedInsertIsLoggedAndClaimed(): void
    {
        $this->insertResult = false;
        $this->wpdb->last_error = 'Deadlock found';
        $this->logger->shouldReceive('warning')
            ->once()
            ->with(Mockery::on(
                static fn($message): bool => str_contains($message, 'message-1')
                    && str_contains($message, 'Deadlock found')
            ));

        self::assertTrue($this->createTestee()->claim('message-1'));
    }

    /**
     * GIVEN a message was already claimed
     * WHEN it is claimed again
     * THEN nothing is logged as a warning
     */
    public function testDuplicateClaimLogsNothing(): void
    {
        $this->insertResult = 0;
        $this->logger->shouldNotReceive('warning');

        self::assertFalse($this->createTestee()->claim('message-1'));
    }

    /**
     * GIVEN several message IDs are claimed
     * WHEN the stored option names are compared
     * THEN the same ID always maps to the same name and different IDs never collide
     */
    public function testOptionNamesUniquePerMessage(): void
    {
        $testee = $this->createTestee();

        $testee->claim('message-1');
        $testee->claim('message-2');
        $testee->claim('message-1');

        $names = array_map(
            static fn(array $statement): string => $statement[1][0],
            $this->preparedStatements('INSERT')
        );

        self::assertSame($names[0], $names[2]);
        self::assertNotSame($names[0], $names[1]);
    }

    /**
     * GIVEN a message was claimed
     * WHEN the claim is released
     * THEN the option row of that message is deleted
     */
    public function testReleaseDeletesRow(): void
    {
        $testee = $this->createTestee();
        $testee->claim('message-1');
        $optionName = $this->preparedStatements('INSERT')[0][1][0];

        $this->wpdb->shouldReceive('delete')
            ->once()
            ->with('wp_options', ['option_name' => $optionName]);

        $testee->release('message-1');
    }

    /**
     * GIVEN a message is claimed for the first time
     * WHEN the claim succeeds
     * THEN rows older than the retention period are cleaned up
     */
    public function testClaimDeletesExpiredRows(): void
    {
        $before = time();
        $this->createTestee()->claim('message-1');
        $after = time();

        $cleanups = $this->preparedStatements('DELETE');

        self::assertCount(1, $cleanups);
        $cutoff = $cleanups[0][1][1];
        self::assertGreaterThanOrEqual($before - ProcessedWebhookMessages::RETENTION_IN_SECONDS, $cutoff);
        self::assertLessThanOrEqual($after - ProcessedWebhookMessages::RETENTION_IN_SECONDS, $cutoff);
    }

    /**
     * GIVEN a message was already claimed
     * WHEN it is claimed again
     * THEN no cleanup runs
     */
    public function testDuplicateClaimSkipsCleanup(): void
    {
        $this->insertResult = 0;

        $this->createTestee()->claim('message-1');

        self::assertSame([], $this->preparedStatements('DELETE'));
    }
}
