<?php

/**
 * Checks that the minimum requirements in the plugin header and readme.txt match composer.json.
 *
 * PHPStan analyzes against the WordPress and WooCommerce stubs, so the stubs must be the
 * minimum supported versions: only then does it flag a call to an API the minimum lacks.
 * The stub constraints must be patch ranges (~X.Y.Z), so no update moves them past the minimum.
 *
 * Usage: composer check-requirements
 */

declare(strict_types=1);

$root = __DIR__;

/**
 * Reads the "Key: value" lines of a plugin header or readme.txt header.
 *
 * @return array<string, string>
 */
function readHeaders(string $file): array
{
    $handle = fopen($file, 'rb');
    if ($handle === false) {
        throw new RuntimeException("Cannot read {$file}.");
    }
    $head = (string) fread($handle, 4096);
    fclose($handle);

    preg_match_all('/^[\s*]*([A-Za-z][A-Za-z ]+):[ \t]*(\S.*?)\s*$/m', $head, $matches, PREG_SET_ORDER);
    $headers = [];
    foreach ($matches as [, $key, $value]) {
        $headers[$key] ??= $value;
    }

    return $headers;
}

// "8.2" for "^8.2", "8.2.0", or "~8.2.1".
function minorVersion(string $value): ?string
{
    return preg_match('/^[~^]?v?(\d+)\.(\d+)/', $value, $match) === 1
        ? "{$match[1]}.{$match[2]}"
        : null;
}

$header = readHeaders("{$root}/zettle-pos-integration.php");
$readme = readHeaders("{$root}/readme.txt");
$composer = json_decode(
    (string) file_get_contents("{$root}/composer.json"),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$requireDev = $composer['require-dev'] ?? [];

$errors = [];

$requirements = [
    'WordPress' => [
        ['plugin header "Requires at least"', $header['Requires at least'] ?? null],
        ['readme.txt "Requires at least"', $readme['Requires at least'] ?? null],
        ['composer.json inpsyde/wp-stubs-versions', minorVersion($requireDev['inpsyde/wp-stubs-versions'] ?? '')],
    ],
    'WooCommerce' => [
        ['plugin header "WC requires at least"', $header['WC requires at least'] ?? null],
        ['composer.json php-stubs/woocommerce-stubs', minorVersion($requireDev['php-stubs/woocommerce-stubs'] ?? '')],
    ],
    'PHP' => [
        ['plugin header "Requires PHP"', $header['Requires PHP'] ?? null],
        ['readme.txt "Requires PHP"', $readme['Requires PHP'] ?? null],
        ['composer.json require.php', minorVersion($composer['require']['php'] ?? '')],
        ['composer.json config.platform.php', minorVersion($composer['config']['platform']['php'] ?? '')],
    ],
];

foreach ($requirements as $name => $sources) {
    $found = [];
    foreach ($sources as [$label, $version]) {
        if ($version === null) {
            $errors[] = "{$name}: no version found in {$label}.";
            continue;
        }
        $found[$label] = $version;
    }
    if (count(array_unique($found)) < 2) {
        continue;
    }
    $listed = [];
    foreach ($found as $label => $version) {
        $listed[] = "{$label}: {$version}";
    }
    $errors[] = "{$name}: minimum versions differ. " . implode(', ', $listed) . '.';
}

foreach (['inpsyde/wp-stubs-versions', 'php-stubs/woocommerce-stubs'] as $package) {
    $constraint = $requireDev[$package] ?? '';
    if (preg_match('/^~\d+\.\d+\.\d+$/', $constraint) !== 1) {
        $errors[] = "composer.json {$package} must be a patch range (~X.Y.Z), not \"{$constraint}\".";
    }
}

if ($errors === []) {
    echo "Minimum requirements match composer.json.\n";
    exit(0);
}

$prefix = getenv('GITHUB_ACTIONS') === 'true' ? '::error title=Minimum requirements::' : '';
foreach ($errors as $error) {
    fwrite(STDERR, $prefix . $error . "\n");
}
exit(1);
