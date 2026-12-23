<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale;

use Inpsyde\Modularity\Module\Module;
use Inpsyde\Modularity\Package;
use Inpsyde\Modularity\Properties\PluginProperties;
use Syde\PayPal\PointOfSale\Validation\ValidatorInterface;

if (!defined('ABSPATH')) {
    exit;
}

return static function (string $pluginFile, bool $validate = false): Package {
    // Must run before any service is resolved: some modules apply the filters from run().
    (new DeprecatedHooks())->register();

    $properties = PluginProperties::new($pluginFile);
    $package = Package::new($properties);

    $classNames = require dirname($pluginFile) . '/modules.php';
    foreach ($classNames as $className) {
        $module = new $className();
        assert($module instanceof Module);
        $package->addModule($module);
    }

    $package->build();

    if ($validate) {
        $requirementsValidator = $package->container()->get('paypal-pos.requirements.validator');
        assert($requirementsValidator instanceof ValidatorInterface);
        $requirementsValidator->validate(null);
    }

    $package->boot();

    return $package;
};
