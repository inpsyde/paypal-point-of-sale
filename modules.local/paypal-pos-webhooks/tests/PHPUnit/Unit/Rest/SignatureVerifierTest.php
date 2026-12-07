<?php
declare(strict_types=1);

use Syde\PayPal\PointOfSale\Webhooks\Rest\SignatureVerifier;
use MonkeryTestCase\BrainMonkeyWpTestCase;

class SignatureVerifierTest extends BrainMonkeyWpTestCase
{

    /**
     * @dataProvider validTestData
     */
    public function testMissingSignature(
        string $signingKey,
        string $timestamp,
        string $payload,
        string $signature
    ) {
        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->once()->andReturn(null);
        $request->shouldReceive('offsetGet')->with('eventName')->once()->andReturn('');
        $request->shouldNotReceive('offsetGet')->with('timestamp');
        $request->shouldNotReceive('offsetGet')->with('payload');
        $testee = new SignatureVerifier('foo');
        $result = $testee->verify($request);
        $this->assertFalse($result);
    }

    /**
     * @dataProvider validTestData
     */
    public function testValidSignature(
        string $signingKey,
        string $timestamp,
        string $payload,
        string $signature
    ) {
        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->once()->andReturn(
            $signature
        );
        $request->shouldReceive('offsetGet')->with('eventName')->once()->andReturn('');
        $request->shouldReceive('offsetGet')->with('timestamp')->once()->andReturn($timestamp);
        $request->shouldReceive('offsetGet')->with('payload')->once()->andReturn($payload);
        $testee = new SignatureVerifier($signingKey);
        $result = $testee->verify($request);
        $this->assertTrue($result);
    }

    /**
     * GIVEN no signing key is stored
     * WHEN a request signed with the empty key arrives
     * THEN the request is rejected
     */
    public function testRejectsRequestSignedWithEmptyKeyWhenNoSigningKeyIsStored(): void
    {
        $timestamp = (new DateTime())->format('c');
        $payload = json_encode(['foo' => 'bar']);

        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->andReturn(
            $this->sign('', $timestamp, $payload)
        );
        $request->shouldReceive('offsetGet')->with('eventName')->andReturn('');
        $request->shouldReceive('offsetGet')->with('timestamp')->andReturn($timestamp);
        $request->shouldReceive('offsetGet')->with('payload')->andReturn($payload);

        $this->assertFalse((new SignatureVerifier(''))->verify($request));
    }

    /**
     * GIVEN no signing key is stored yet, as while the subscription is being created
     * WHEN PayPal POS sends the test message
     * THEN the request is accepted
     */
    public function testAcceptsTestMessageWhenNoSigningKeyIsStored(): void
    {
        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->andReturn(null);
        $request->shouldReceive('offsetGet')->with('eventName')->andReturn('TestMessage');
        $request->shouldReceive('offsetGet')->with('payload')->andReturn(
            json_encode(['data' => 'payload'])
        );

        $this->assertTrue((new SignatureVerifier(''))->verify($request));
    }

    /**
     * GIVEN a signing key is stored
     * WHEN a request with a signature made with another key arrives
     * THEN the request is rejected
     */
    public function testRejectsWrongSignature(): void
    {
        $timestamp = (new DateTime())->format('c');
        $payload = json_encode(['foo' => 'bar']);

        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->andReturn(
            $this->sign('another-key', $timestamp, $payload)
        );
        $request->shouldReceive('offsetGet')->with('eventName')->andReturn('');
        $request->shouldReceive('offsetGet')->with('timestamp')->andReturn($timestamp);
        $request->shouldReceive('offsetGet')->with('payload')->andReturn($payload);

        $this->assertFalse((new SignatureVerifier('stored-key'))->verify($request));
    }

    public function validTestData()
    {
        yield 'first' => [
            //signingKey
            $key = uniqid(),
            //timestamp
            $timestamp = (new DateTime())->format('c'),
            //payload
            $payload = json_encode(['foo' => 'bar']),
            //signature
            $this->sign($key, $timestamp, $payload),
        ];
    }

    private function sign(string $key, string $timestamp, string $payload)
    {
        $payload = sprintf('%s.%s', $timestamp, $payload);

        return hash_hmac('sha256', $payload, $key);
    }
}
