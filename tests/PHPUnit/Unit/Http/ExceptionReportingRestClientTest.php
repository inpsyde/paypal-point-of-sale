<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Http;

use Inpsyde\Debug\ExceptionHandler;
use Mockery;
use RuntimeException;
use Syde\PayPal\PointOfSale\Http\ExceptionReportingRestClient;
use Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class ExceptionReportingRestClientTest extends MonkeryTestCase
{
    /**
     * GIVEN a wrapped client that answers requests
     * WHEN a request is sent with the given HTTP method
     * THEN the wrapped client receives the same arguments
     * AND its response is returned unchanged
     * AND the exception handler is not called
     *
     * @dataProvider methodProvider
     */
    public function testRequestIsDelegatedAndResponseReturned(string $method): void
    {
        $modifier = static fn ($request) => $request;
        $response = ['id' => 'abc'];

        $client = Mockery::mock(RestClientInterface::class);
        $client->expects($method)->once()->with('https://example.com/x', ['a' => 1], $modifier)->andReturn($response);
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->expects('handle')->never();

        $sut = new ExceptionReportingRestClient($client, $handler);

        self::assertSame($response, $sut->{$method}('https://example.com/x', ['a' => 1], $modifier));
    }

    /**
     * GIVEN a wrapped client that throws
     * WHEN a request is sent with the given HTTP method
     * THEN the exception is passed to the handler once
     * AND the same exception is rethrown
     *
     * @dataProvider methodProvider
     */
    public function testExceptionIsReportedOnceAndRethrown(string $method): void
    {
        $exception = new RuntimeException('API down');

        $client = Mockery::mock(RestClientInterface::class);
        $client->allows($method)->andThrow($exception);
        $handled = [];
        $handler = Mockery::mock(ExceptionHandler::class);
        $handler->allows('handle')->andReturnUsing(static function ($e) use (&$handled): void {
            $handled[] = $e;
        });

        $sut = new ExceptionReportingRestClient($client, $handler);

        try {
            $sut->{$method}('https://example.com/x', []);
            self::fail('Expected exception was not thrown');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame([$exception], $handled);
    }

    public function methodProvider(): array
    {
        return [
            'get' => ['get'],
            'post' => ['post'],
            'put' => ['put'],
            'delete' => ['delete'],
        ];
    }
}
