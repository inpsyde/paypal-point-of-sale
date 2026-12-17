<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks\Rest;

class RequestFinisher
{
    /**
     * Ends the request early so work after this call doesn't delay the client.
     * Output after a successful call is discarded.
     * Returns false when the server cannot finish the request early.
     */
    public function finishRequest(): bool
    {
        if (function_exists('fastcgi_finish_request')) {
            return fastcgi_finish_request();
        }

        if (function_exists('litespeed_finish_request')) {
            return litespeed_finish_request();
        }

        return false;
    }
}
