<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest;

class RequestFinisher
{
    /**
     * Ends the request; later output is discarded. Returns false when the server can't.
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
