<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception;

use Exception;
use Syde\Vendor\Zettle\Psr\Http\Client\NetworkExceptionInterface;
use Throwable;

class ZettleRestException extends Exception
{
    public const TYPE_ENTITY_NOT_FOUND = 'ENTITY_NOT_FOUND';
    public const TYPE_PRODUCT_NOT_TRACKED = 'PRODUCT_NOT_TRACKED';
    public const TYPE_UNAUTHENTICATED = 'UNAUTHENTICATED';
    public const TYPE_UNKNOWN = 'UNKNOWN';

    private array $json;

    private array $payload;

    public function __construct(
        string $message = "",
        int $code = 0,
        array $json = [],
        array $payload = [],
        ?Throwable $previous = null
    ) {

        parent::__construct($message, $code, $previous);
        $this->json = $json;
        $this->payload = $payload;
    }

    /**
     * Returns error context data received from Zettle
     *
     * @return array
     */
    public function json(): array
    {
        return $this->json;
    }

    /**
     * Inspects the error context data to check if the error type matches the specified one
     *
     * @param string $errorType
     *
     * @return bool
     */
    public function isType(string $errorType): bool
    {
        return $this->type() === $errorType;
    }

    public function type(): string
    {
        return $this->json['errorType'] ?? self::TYPE_UNKNOWN;
    }

    public function isTemporary(): bool
    {
        return $this->getCode() === 429
            || $this->getCode() >= 500
            || $this->getPrevious() instanceof NetworkExceptionInterface;
    }

    public function developerMessage(): string
    {
        return $this->json['developerMessage'] ?? '';
    }

    public function violations(): array
    {
        return $this->json['violations'] ?? [];
    }

    public function payload(): array
    {
        return $this->payload;
    }
}
