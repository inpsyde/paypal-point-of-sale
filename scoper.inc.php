<?php

declare(strict_types=1);

// scoper.inc.php

use Isolated\Symfony\Component\Finder\Finder;

$wp_classes = json_decode(
    file_get_contents(
        __DIR__.'/vendor/sniccowp/php-scoper-wordpress-excludes/generated/exclude-wordpress-classes.json'
    ),
    true
);
$wp_constants = json_decode(
    file_get_contents(
        __DIR__.'/vendor/sniccowp/php-scoper-wordpress-excludes/generated/exclude-wordpress-constants.json'
    ),
    true
);
$wp_functions = json_decode(
    file_get_contents(
        __DIR__.'/vendor/sniccowp/php-scoper-wordpress-excludes/generated/exclude-wordpress-functions.json'
    ),
    true
);

$finders = [
    Finder::create()
        ->files()
        ->ignoreVCS(true)
        ->ignoreDotFiles(false) # We need to keep .distignore around
        ->exclude([
            '.github',
            '.ddev',
            '.idea',
            'modules.local',
            'tests',
        ])
        ->in('.'),
];

$patchers = static function (string $filePath, string $prefix, string $contents): string {
    if (strpos($filePath, 'vendor/inpsyde/assets/src/AssetManager.php') !== false) {
        $contents = str_replace(
            'inpsyde.assets.setup',
            'paypal-point-of-sale.inpsyde.assets.setup',
            $contents
        );
    }

    return $contents;
};

return [
    'prefix' => 'Syde\\Vendor\\Zettle', // string|null
    'finders' => $finders,      // list<Finder>
    'patchers' => [$patchers], // list<callable(string $filePath, string $prefix, string $contents): string>
    'exclude-files' => [
        'vendor/symfony/polyfill-php80/Resources/stubs/Stringable.php',
        'vendor/symfony/polyfill-uuid/bootstrap80.php',
        'vendor/symfony/polyfill-uuid/bootstrap.php'
    ], // list<string>
    'exclude-namespaces' => [
        'Composer',
        // vendor/composer/installed.json names the composer-installers-extender plugin class
        // as OomphInc\ComposerInstallersExtender\Plugin. If php-scoper prefixes that namespace,
        // Composer cannot load the plugin, and dump-autoload then drops every inpsyde-module
        // package from the autoloader.
        'OomphInc',
        'Automattic',
        '^WooCommerce',
        'Symfony\Polyfill\Uuid'
    ], // list<string|regex>
    'exclude-constants' => array_merge($wp_constants, [
        'WC_VERSION',
        'WP_CLI',
    ]), // list<string|regex>
    'exclude-classes' => array_merge($wp_classes, [
        'WooCommerce',
        '/^WC_/',
        '/^WP_CLI/',
    ]),     // list<string|regex>
    'exclude-functions' => array_merge($wp_functions, [
        '/^wc/',
        '/^WP_CLI/',
    ]), // list<string|regex>

    'expose-global-constants' => false,   // bool
    'expose-global-classes' => false,     // bool
    'expose-global-functions' => false,   // bool

    'expose-namespaces' => [], // list<string|regex>
    'expose-constants' => [],  // list<string|regex>
    'expose-classes' => [],    // list<string|regex>
    'expose-functions' => [],  // list<string|regex>
];
