<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\Queue\Queue\Runner;

use Syde\Vendor\Zettle\Inpsyde\Queue\Processor\QueueProcessor;
use WP_Http_Cookie;

/**
 * Class AsyncRequestRunner
 *
 * Triggers the internal REST endpoint with a non-blocking HTTP request
 * so that the queue is processed without blocking the current request
 *
 * @package Inpsyde\Queue\Queue\Runner
 */
class AsyncRequestRunner implements Runner
{
    public const DEFAULT_TIMEOUT = 0.01;
    public const DEFAULT_IS_BLOCKING = false;

    /**
     * @var string Path (not the full URL!) to our REST endpoint
     */
    private string $restPath;

    /**
     * AsyncRequestRunner constructor.
     *
     * @param string $restPath
     */
    public function __construct(string $restPath)
    {
        $this->restPath = $restPath;
    }

    /**
     * Craft and dispatch a non-blocking HTTP request with the current authentication headers
     *
     * @param QueueProcessor $queueProcessor
     *
     * phpcs:disable Syde.Functions.FunctionLength.TooLong
     */
    public function initialize(QueueProcessor $queueProcessor): void
    {
        if (!$this->shouldTrigger()) {
            return;
        }

        $cookies = [];

        foreach (
            [
            AUTH_COOKIE,
            SECURE_AUTH_COOKIE,
            LOGGED_IN_COOKIE,
            TEST_COOKIE,
            ] as $cookieName
        ) {
            // Cookie value forwarded verbatim to the internal REST call.
            // phpcs:ignore WordPressVIPMinimum.Security.PHPFilterFunctions.RestrictedFilter
            $value = filter_input(INPUT_COOKIE, $cookieName, FILTER_UNSAFE_RAW);

            if (!$value) {
                continue;
            }

            $cookies[] = new WP_Http_Cookie(
                [
                    'name' => $cookieName,
                    'value' => $value,
                ]
            );
        }

        $headers = [
            'X-WP-Nonce' => wp_create_nonce('wp_rest'),
        ];

        // Authorization header forwarded verbatim to the internal REST call.
        // phpcs:ignore WordPressVIPMinimum.Security.PHPFilterFunctions.RestrictedFilter
        $authorization = filter_input(INPUT_SERVER, 'HTTP_AUTHORIZATION', FILTER_UNSAFE_RAW);

        if ($authorization) {
            $headers['Authorization'] = $authorization;
        }

        $url = add_query_arg(
            [
                'executionTime' => 20,
            ],
            rest_url($this->restPath)
        );

        $queueRequest = [
            'url' => $url,
            'args' => [
                'headers' => $headers,
                'cookies' => $cookies,
                'timeout' => self::DEFAULT_TIMEOUT,
                'blocking' => self::DEFAULT_IS_BLOCKING,
                /** This filter is documented in wp-includes/class-wp-http-streams.php */
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
                'sslverify' => apply_filters('https_local_ssl_verify', false),
            ],
        ];
        // Suppress errors since we've seen some weird notices only if wp-cli is installed
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        @wp_remote_get($queueRequest['url'], $queueRequest['args']);
    }

    /**
     * Let's not act if we are already doing REST or an ajax call
     * just to sidestep potential infinite loops
     *
     * @return bool
     */
    private function shouldTrigger(): bool
    {
        return !defined('REST_REQUEST') && !wp_doing_ajax();
    }
}
