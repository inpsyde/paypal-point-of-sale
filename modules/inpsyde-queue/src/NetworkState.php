<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue;

class NetworkState
{
    private int $siteId;

    /**
     * @var int[]
     */
    private array $stack;

    private function __construct()
    {
    }

    /**
     * Returns a new instance for the global site ID and switched stack.
     */
    public static function create(): NetworkState
    {
        $state = new NetworkState();
        $state->siteId = get_current_blog_id();
        $state->stack = (array) ($GLOBALS['_wp_switched_stack'] ?? []);

        return $state;
    }

    /**
     * Restores the stored site state.
     *
     * @return int
     */
    public function restore(): int
    {
        switch_to_blog($this->siteId);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
        $GLOBALS['_wp_switched_stack'] = $this->stack;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WordPress core global.
        $GLOBALS['switched'] = (bool) $this->stack;

        return get_current_blog_id();
    }
}
