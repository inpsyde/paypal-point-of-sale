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
     * GIVEN an insert result
     * WHEN a message is claimed
     * THEN only an existing row is a duplicate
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
     * THEN a warning with the ID and database error is logged
     * AND the message is claimed
     */
    public function testFailedInsertIsLogged(): void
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
     * GIVEN several message IDs
     * WHEN they are claimed
     * THEN each ID maps to its own option name
     */
    public function testOptionNamePerMessage(): void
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
     * GIVEN stored claims
     * WHEN all are deleted
     * THEN one DELETE matches the claim prefix
     */
    public function testDeleteAll(): void
    {
        $this->createTestee()->deleteAll();

        $deletes = $this->preparedStatements('DELETE');

        self::assertCount(1, $deletes);
        self::assertStringContainsString('wp_options', $deletes[0][0]);
        self::assertSame(['paypal-pos.webhook.processed.%'], $deletes[0][1]);
    }

    /**
     * GIVEN a new message
     * WHEN it is claimed
     * THEN expired claims are deleted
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
}
