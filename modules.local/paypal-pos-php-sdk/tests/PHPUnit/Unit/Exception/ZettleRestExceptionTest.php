<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\BuilderNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;

class ZettleRestExceptionTest extends TestCase
{
    /**
     * GIVEN a failed API call
     * WHEN checking whether it is temporary
     * THEN client errors and failed builds are not
     *
     * @dataProvider failureProvider
     */
    public function testIsTemporary(ZettleRestException $exception, bool $expected): void
    {
        self::assertSame($expected, $exception->isTemporary());
    }

    public function failureProvider(): array
    {
        return [
            'rate limit' => [new ZettleRestException('', 429), true],
            'server error' => [new ZettleRestException('', 500), true],
            'client error' => [new ZettleRestException('', 499), false],
            'failed build' => [new ZettleRestException('', 0, [], [], new BuilderNotFoundException()), false],
        ];
    }
}
