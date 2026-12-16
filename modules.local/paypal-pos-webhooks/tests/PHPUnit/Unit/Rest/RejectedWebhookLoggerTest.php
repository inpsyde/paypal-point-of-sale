<?php
declare(strict_types=1);

use Brain\Monkey\Functions;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use Psr\Log\LoggerInterface;
use Syde\PayPal\PointOfSale\Webhooks\Rest\RejectedWebhookLogger;

class RejectedWebhookLoggerTest extends BrainMonkeyWpTestCase
{
    private const ROUTE = '/zettle/v1/webhook/listen';

    /** @var list<array{string, array<string, mixed>}> */
    private array $warnings = [];

    private RejectedWebhookLogger $testee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warnings = [];
        Functions\when('sanitize_text_field')->returnArg();

        $logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
        $logger->allows('warning')->andReturnUsing(
            function ($message, array $context = []): void {
                $this->warnings[] = [(string) $message, $context];
            }
        );

        $this->testee = new RejectedWebhookLogger($logger);
    }

    /**
     * GIVEN a webhook request to the listener route
     * WHEN it is answered with a 401 error
     * THEN one warning holds event name, message ID, status, error code and message
     */
    public function testLogsRejectedWebhookWithDetails(): void
    {
        $this->testee->log(
            $this->request(self::ROUTE, 'inventory.changed', 'msg-1'),
            $this->response(401, ['code' => 'bad_signature', 'message' => 'Nope.'])
        );

        $this->assertCount(1, $this->warnings);
        $this->assertSame(
            [
                'eventName' => 'inventory.changed',
                'messageId' => 'msg-1',
                'status' => 401,
                'code' => 'bad_signature',
                'message' => 'Nope.',
            ],
            $this->warnings[0][1]
        );
    }

    /**
     * GIVEN a webhook request to the listener route
     * WHEN it is answered with a successful response
     * THEN nothing is logged
     */
    public function testLogsNothingForSuccessfulResponse(): void
    {
        $this->testee->log(
            $this->request(self::ROUTE, 'inventory.changed', 'msg-1'),
            $this->response(204, null)
        );

        $this->assertSame([], $this->warnings);
    }

    /**
     * GIVEN a rejected webhook whose event name or message ID is not a string
     * WHEN it is logged
     * THEN both values are logged as empty strings
     */
    public function testLogsEmptyStringsForNonStringParameters(): void
    {
        $this->testee->log(
            $this->request(self::ROUTE, ['array'], 123),
            $this->response(401, ['code' => 'x', 'message' => 'y'])
        );

        $this->assertSame('', $this->warnings[0][1]['eventName']);
        $this->assertSame('', $this->warnings[0][1]['messageId']);
    }

    /**
     * GIVEN a rejected webhook with an event name and message ID longer than 100 characters
     * WHEN it is logged
     * THEN both values are cut to 100 characters
     */
    public function testCutsLongParametersToHundredCharacters(): void
    {
        $this->testee->log(
            $this->request(self::ROUTE, str_repeat('a', 150), str_repeat('b', 101)),
            $this->response(401, ['code' => 'x', 'message' => 'y'])
        );

        $this->assertSame(str_repeat('a', 100), $this->warnings[0][1]['eventName']);
        $this->assertSame(str_repeat('b', 100), $this->warnings[0][1]['messageId']);
    }

    /**
     * GIVEN a rejected webhook whose response data is not an array
     * WHEN it is logged
     * THEN code and message are empty strings
     *
     * @dataProvider invalidResponseDataProvider
     */
    public function testLogsEmptyCodeAndMessageForInvalidResponseData(mixed $data): void
    {
        $this->testee->log(
            $this->request(self::ROUTE, 'inventory.changed', 'msg-1'),
            $this->response(500, $data)
        );

        $this->assertSame('', $this->warnings[0][1]['code']);
        $this->assertSame('', $this->warnings[0][1]['message']);
        $this->assertSame(500, $this->warnings[0][1]['status']);
    }

    public function invalidResponseDataProvider(): array
    {
        return [
            'string data' => ['Internal error'],
            'null data' => [null],
            'non-string code and message' => [['code' => 42, 'message' => ['x']]],
        ];
    }

    private function request(string $route, mixed $eventName, mixed $messageId): WP_REST_Request
    {
        $request = Mockery::mock(WP_REST_Request::class);
        $request->allows('get_route')->andReturn($route);
        $request->allows('get_param')->with('eventName')->andReturn($eventName);
        $request->allows('get_param')->with('messageId')->andReturn($messageId);

        return $request;
    }

    private function response(int $status, mixed $data): WP_REST_Response
    {
        $response = Mockery::mock(WP_REST_Response::class);
        $response->allows('get_status')->andReturn($status);
        $response->allows('get_data')->andReturn($data);

        return $response;
    }
}
