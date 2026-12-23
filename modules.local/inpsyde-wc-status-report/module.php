<?php

declare(strict_types=1);

namespace Inpsyde\WcStatusReport;

if (!defined('ABSPATH')) {
    exit;
}

return static function (): WcStatusReportModule {
    return new WcStatusReportModule();
};
