<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks\Rest;

use WP_Error;
use WP_REST_Request;

interface Verifier
{
    /**
     * @return true|WP_Error A WP_Error says why the request was rejected, with its HTTP status.
     */
    public function verify(WP_REST_Request $request): bool|WP_Error;
}
