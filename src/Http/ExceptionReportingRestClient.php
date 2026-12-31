<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Http;

use Syde\Vendor\Zettle\Inpsyde\Debug\ExceptionHandler;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;
use Throwable;

/**
 * Hands every exception of the wrapped client to the debug exception handler, then rethrows it.
 */
final class ExceptionReportingRestClient implements RestClientInterface
{
    public function __construct(
        private RestClientInterface $client,
        private ExceptionHandler $exceptionHandler
    ) {
    }

    public function get(string $url, array $payload, ?callable $modifyRequest = null): array
    {
        return $this->reportExceptions(
            fn (): array => $this->client->get($url, $payload, $modifyRequest)
        );
    }

    public function post(string $url, array $payload, ?callable $modifyRequest = null): array
    {
        return $this->reportExceptions(
            fn (): array => $this->client->post($url, $payload, $modifyRequest)
        );
    }

    public function put(string $url, array $payload, ?callable $modifyRequest = null): array
    {
        return $this->reportExceptions(
            fn (): array => $this->client->put($url, $payload, $modifyRequest)
        );
    }

    public function delete(string $url, array $payload, ?callable $modifyRequest = null): array
    {
        return $this->reportExceptions(
            fn (): array => $this->client->delete($url, $payload, $modifyRequest)
        );
    }

    /**
     * @param callable(): array $request
     */
    private function reportExceptions(callable $request): array
    {
        try {
            return $request();
        } catch (Throwable $exception) {
            $this->exceptionHandler->handle($exception);
            throw $exception;
        }
    }
}
