<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest;

use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use WP_REST_Request;
use WP_REST_Response;

class RejectedWebhookLogger
{
    private const MAX_PARAMETER_LENGTH = 100;

    private LoggerInterface $logger;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    public function log(WP_REST_Request $request, WP_REST_Response $response): void
    {
        $status = $response->get_status();
        if ($status < 400) {
            return;
        }

        $responseData = $response->get_data();
        if (!is_array($responseData)) {
            $responseData = [];
        }

        $eventName = $this->sanitizedParameter($request, 'eventName');

        $this->logger->warning(
            "Rejected Webhook: {$eventName}",
            [
                'eventName' => $eventName,
                'messageId' => $this->sanitizedParameter($request, 'messageId'),
                'status' => $status,
                'code' => is_string($responseData['code'] ?? null) ? $responseData['code'] : '',
                'message' => is_string($responseData['message'] ?? null) ? $responseData['message'] : '',
            ]
        );
    }

    /**
     * The request is not authenticated yet, so its values are untrusted.
     */
    private function sanitizedParameter(WP_REST_Request $request, string $name): string
    {
        $value = $request->get_param($name);
        if (!is_string($value)) {
            return '';
        }

        return substr(sanitize_text_field($value), 0, self::MAX_PARAMETER_LENGTH);
    }
}
