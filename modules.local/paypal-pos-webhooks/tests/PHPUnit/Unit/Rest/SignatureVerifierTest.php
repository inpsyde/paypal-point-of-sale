<?php
declare(strict_types=1);

use Syde\PayPal\PointOfSale\Webhooks\Rest\SignatureVerifier;
use MonkeryTestCase\BrainMonkeyWpTestCase;

class SignatureVerifierTest extends BrainMonkeyWpTestCase
{
    /**
     * GIVEN a signing key is stored
     * WHEN a request without signature header arrives
     * THEN it is rejected with a 401 error for the missing signature
     */
    public function testRejectsRequestWithoutSignatureHeader(): void
    {
        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->andReturn(null);
        $request->shouldReceive('offsetGet')->with('eventName')->andReturn('');

        $result = (new SignatureVerifier('foo'))->verify($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(SignatureVerifier::ERROR_SIGNATURE_MISSING, $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());
    }

    /**
     * @dataProvider validTestData
     *
     * GIVEN a signing key is stored
     * WHEN a request with a signature made with that key arrives
     * THEN the request is accepted
     */
    public function testAcceptsValidSignature(
        string $signingKey,
        string $timestamp,
        string $payload,
        string $signature
    ): void {
        $request = $this->signedRequest($signature, $timestamp, $payload);

        $this->assertTrue((new SignatureVerifier($signingKey))->verify($request));
    }

    /**
     * GIVEN no signing key is stored
     * WHEN a request signed with the empty key arrives
     * THEN it is rejected with a 401 error for the missing signing key
     */
    public function testRejectsRequestSignedWithEmptyKeyWhenNoSigningKeyIsStored(): void
    {
        $timestamp = (new DateTime())->format('c');
        $payload = json_encode(['foo' => 'bar']);
        $request = $this->signedRequest($this->sign('', $timestamp, $payload), $timestamp, $payload);

        $result = (new SignatureVerifier(''))->verify($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(SignatureVerifier::ERROR_SIGNING_KEY_MISSING, $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());
    }

    /**
     * GIVEN no signing key is stored yet, as while the subscription is being created
     * WHEN PayPal POS sends the test message
     * THEN the request is accepted without a signature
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
     * THEN it is rejected with a 401 error for the signature mismatch
     */
    public function testRejectsWrongSignature(): void
    {
        $timestamp = (new DateTime())->format('c');
        $payload = json_encode(['foo' => 'bar']);
        $request = $this->signedRequest(
            $this->sign('another-key', $timestamp, $payload),
            $timestamp,
            $payload
        );

        $result = (new SignatureVerifier('stored-key'))->verify($request);

        $this->assertInstanceOf(WP_Error::class, $result);
        $this->assertSame(SignatureVerifier::ERROR_SIGNATURE_MISMATCH, $result->get_error_code());
        $this->assertSame(['status' => 401], $result->get_error_data());
    }

    public function validTestData(): iterable
    {
        yield 'first' => [
            $key = uniqid(),
            $timestamp = (new DateTime())->format('c'),
            $payload = json_encode(['foo' => 'bar']),
            $this->sign($key, $timestamp, $payload),
        ];
    }

    private function signedRequest(string $signature, string $timestamp, string $payload): WP_REST_Request
    {
        $request = Mockery::mock(WP_REST_Request::class, ArrayAccess::class);
        $request->shouldReceive('get_header')->with('X-Izettle-Signature')->andReturn($signature);
        $request->shouldReceive('offsetGet')->with('eventName')->andReturn('');
        $request->shouldReceive('offsetGet')->with('timestamp')->andReturn($timestamp);
        $request->shouldReceive('offsetGet')->with('payload')->andReturn($payload);

        return $request;
    }

    private function sign(string $key, string $timestamp, string $payload): string
    {
        return hash_hmac('sha256', sprintf('%s.%s', $timestamp, $payload), $key);
    }
}
