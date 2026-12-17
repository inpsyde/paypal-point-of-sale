<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\WcStatusReport;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): WcStatusReportModule {
    return new WcStatusReportModule();
};
