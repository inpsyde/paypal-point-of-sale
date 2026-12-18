<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks\Rest;

class RequestFinisher
{
    /**
     * Ends the request so later work doesn't delay the client; any later output is discarded.
     * Returns false when the server can't end a request early.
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
