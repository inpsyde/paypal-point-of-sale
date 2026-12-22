#!/usr/bin/env bash
# Checks that the minimum requirements in the plugin header and readme.txt match composer.json.
# PHPStan analyzes against the WooCommerce stubs, so they must be the minimum supported version,
# as a patch range (~X.Y.Z) that no update moves past it. WordPress needs no stubs pin: wp-compat
# reads "Requires at least" from the plugin header.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

plugin=zettle-pos-integration.php
errors=0

fail() {
    echo "${GITHUB_ACTIONS:+::error title=Minimum requirements::}$1" >&2
    errors=1
}

# The version of a "Key: value" line in a plugin header or readme.txt.
header() {
    sed -nE "s/^[[:space:]*]*$1:[[:space:]]*([0-9.]+).*/\1/p" "$2" | head -n1
}

# "X.Y" of a version or constraint: "8.2" for "^8.2", "8.2.0", or "~8.2.1".
minor() {
    sed -nE 's/^[~^]?v?([0-9]+\.[0-9]+).*/\1/p' <<<"$1"
}

# Usage: same <requirement> "<source>=<version>"...
same() {
    local name=$1 pair listed=() versions=()
    shift
    for pair in "$@"; do
        if [[ -z ${pair##*=} ]]; then
            fail "$name: no version found in ${pair%=*}."
            continue
        fi
        listed+=("${pair%=*}: ${pair##*=}")
        versions+=("${pair##*=}")
    done
    if (( $(printf '%s\n' "${versions[@]}" | sort -u | wc -l) > 1 )); then
        fail "$name: minimum versions differ. $(IFS=,; echo "${listed[*]}" | sed 's/,/, /g')."
    fi
}

wooStubs=$(jq -r '."require-dev"."php-stubs/woocommerce-stubs" // ""' composer.json)

same WordPress \
    "plugin header \"Requires at least\"=$(header 'Requires at least' "$plugin")" \
    "readme.txt \"Requires at least\"=$(header 'Requires at least' readme.txt)"
same WooCommerce \
    "plugin header \"WC requires at least\"=$(header 'WC requires at least' "$plugin")" \
    "composer.json php-stubs/woocommerce-stubs=$(minor "$wooStubs")"
same PHP \
    "plugin header \"Requires PHP\"=$(header 'Requires PHP' "$plugin")" \
    "readme.txt \"Requires PHP\"=$(header 'Requires PHP' readme.txt)" \
    "composer.json require.php=$(minor "$(jq -r '.require.php // ""' composer.json)")" \
    "composer.json config.platform.php=$(minor "$(jq -r '.config.platform.php // ""' composer.json)")"

patchRange='^~[0-9]+\.[0-9]+\.[0-9]+$'
if [[ ! $wooStubs =~ $patchRange ]]; then
    fail "composer.json php-stubs/woocommerce-stubs must be a patch range (~X.Y.Z), not \"$wooStubs\"."
fi

if (( errors )); then
    exit 1
fi
echo "Minimum requirements match composer.json."
