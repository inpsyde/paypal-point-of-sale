<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest;

use WP_Error;
use WP_REST_Request;

/**
 * Class SignatureVerifier
 * Verifies the signature of an Zettle Webhook
 *
 * @link  https://github.com/iZettle/api-documentation/blob/master/pusher.adoc#webhook-verification
 * @package Syde\PayPal\PointOfSale\Webhooks\Rest
 */
class SignatureVerifier implements Verifier
{
    private string $signingKey;

    public function __construct(string $signingKey)
    {
        $this->signingKey = $signingKey;
    }

    public const ERROR_SIGNING_KEY_MISSING = 'paypal_pos_webhook_signing_key_missing';

    public const ERROR_SIGNATURE_MISSING = 'paypal_pos_webhook_signature_missing';

    public const ERROR_SIGNATURE_MISMATCH = 'paypal_pos_webhook_signature_mismatch';

    public function verify(WP_REST_Request $request): bool|WP_Error
    {
        if ($this->isTestMessage($request)) {
            return true;
        }

        if ($this->signingKey === '') {
            return $this->reject(self::ERROR_SIGNING_KEY_MISSING, 'No webhook signing key is stored.');
        }

        $receivedSignature = $request->get_header('X-Izettle-Signature');

        if (!$receivedSignature) {
            return $this->reject(self::ERROR_SIGNATURE_MISSING, 'The signature header is missing.');
        }

        $expectedSignature = $this->sign(
            (string) $request['timestamp'],
            (string) $request['payload']
        );

        if (!hash_equals($expectedSignature, $receivedSignature)) {
            return $this->reject(self::ERROR_SIGNATURE_MISMATCH, 'The signature does not match.');
        }

        return true;
    }

    private function reject(string $code, string $message): WP_Error
    {
        return new WP_Error($code, $message, ['status' => 401]);
    }

    /**
     * @param WP_REST_Request $request
     *
     * @return bool
     */
    private function isTestMessage(WP_REST_Request $request): bool
    {
        if ($request['eventName'] !== 'TestMessage') {
            return false;
        }

        $payload = json_decode((string) $request['payload'], true);

        if (empty($payload)) {
            return false;
        }

        if (!isset($payload['data']) || $payload['data'] !== 'payload') {
            return false;
        }

        return true;
    }

    /**
     * @param string $timestamp
     * @param string $payload
     *
     * @return string
     */
    private function sign(string $timestamp, string $payload): string
    {
        return hash_hmac(
            'sha256',
            "{$timestamp}.{$payload}",
            $this->signingKey
        );
    }
}
