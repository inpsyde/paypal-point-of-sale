<?php

declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\OrderSync\Backfill\PastSalesNotice;
use Syde\PayPal\PointOfSale\OrderSync\Test\SetupInfoFake;
use function Brain\Monkey\Functions\stubTranslationFunctions;
use function Brain\Monkey\Functions\when;

class PastSalesNoticeTest extends BrainMonkeyWpTestCase
{
    private SetupInfoFake $setupInfo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupInfo = new SetupInfoFake();
        stubTranslationFunctions();
        when('esc_url')->returnArg();
        when('admin_url')->alias(static fn (string $path = ''): string => 'https://example.test/wp-admin/' . $path);
        when('remove_query_arg')->alias(
            static fn ($keys): string => $keys === ['action', '_wpnonce']
                ? 'https://example.test/wp-admin/index.php'
                : 'https://example.test/wp-admin/index.php?action=run_tool&_wpnonce=abc'
        );
        when('add_query_arg')->alias(
            static fn (string $key, string $value, string $base): string => $base . '?' . $key . '=' . $value
        );
        when('wp_nonce_url')->alias(
            static fn (string $url, string $action, string $name): string => $url . '&' . $name . '=nonce-for-' . $action
        );
        when('wc_get_screen_ids')->justReturn(['woocommerce_page_wc-status', 'product']);
    }

    private function notice(bool $pending = true, bool $orderCreationEnabled = true): PastSalesNotice
    {
        if ($pending) {
            $this->setupInfo->values[PastSalesNotice::PENDING_KEY] = 1700000000;
        }

        return new PastSalesNotice($this->setupInfo->container(), $orderCreationEnabled);
    }

    private function currentScreenIs(?string $screenId): void
    {
        when('get_current_screen')->justReturn($screenId === null ? null : (object) ['id' => $screenId]);
    }

    /**
     * GIVEN the setup info with or without the pending key
     * WHEN the notice is asked whether it is pending
     * THEN it is pending only while the key is stored
     *
     * @dataProvider pendingStates
     */
    public function testIsPendingReflectsThePendingKey(bool $stored, bool $expected): void
    {
        self::assertSame($expected, $this->notice($stored)->isPending());
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public function pendingStates(): array
    {
        return [
            'key stored' => [true, true],
            'key missing' => [false, false],
        ];
    }

    /**
     * GIVEN a pending notice
     * WHEN it is dismissed
     * THEN it is no longer pending
     */
    public function testDismissRemovesThePendingKey(): void
    {
        $notice = $this->notice();

        $notice->dismiss();

        self::assertFalse($notice->isPending());
    }

    /**
     * GIVEN a notice that is not pending
     * WHEN it is dismissed
     * THEN the setup info isn't written
     */
    public function testDismissWritesNothingWhenNotPending(): void
    {
        $this->notice(false)->dismiss();

        self::assertSame(0, $this->setupInfo->unsetCalls);
    }

    /**
     * GIVEN a pending notice
     * WHEN the notice is rendered
     * THEN it links to the WooCommerce Tools page
     * AND Dismiss links to WooCommerce's hide-notice handler with its nonce
     * AND the Dismiss link drops the current URL's action and nonce, so dismissing can't rerun a tool
     */
    public function testRenderShowsLinksToToolsAndWooCommerceDismiss(): void
    {
        $markup = $this->notice()->render();

        self::assertStringContainsString(
            'href="https://example.test/wp-admin/admin.php?page=wc-status&tab=tools"',
            $markup
        );
        self::assertStringContainsString(
            'href="https://example.test/wp-admin/index.php?wc-hide-notice=' . PastSalesNotice::WOOCOMMERCE_NOTICE_NAME
            . '&_wc_notice_nonce=nonce-for-woocommerce_hide_notices_nonce"',
            $markup
        );
        self::assertStringNotContainsString('_wpnonce=abc', $markup);
    }

    /**
     * GIVEN a pending notice, order creation on and a user who manages WooCommerce
     * WHEN the notice is asked whether it applies on a screen that shows WooCommerce notices
     * THEN it accepts
     *
     * @dataProvider noticeScreens
     */
    public function testAcceptsOnWooCommerceNoticeScreens(string $screenId): void
    {
        when('current_user_can')->justReturn(true);
        $this->currentScreenIs($screenId);

        self::assertTrue($this->notice()->accepts('any-state'));
    }

    /**
     * @return array<string, array{string}>
     */
    public function noticeScreens(): array
    {
        return [
            'WooCommerce screen' => ['woocommerce_page_wc-status'],
            'dashboard' => ['dashboard'],
            'plugins' => ['plugins'],
        ];
    }

    /**
     * GIVEN one of the display conditions is not met
     * WHEN the notice is asked whether it applies
     * THEN it does not accept
     * AND a pending notice stays pending
     *
     * @dataProvider rejectedStates
     */
    public function testRejectsWhenADisplayConditionIsNotMet(
        bool $pending,
        bool $orderCreationEnabled,
        bool $userCanManage,
        ?string $screenId
    ): void {
        when('current_user_can')->alias(
            static fn (string $capability): bool => $capability === 'manage_woocommerce' && $userCanManage
        );
        $this->currentScreenIs($screenId);
        $notice = $this->notice($pending, $orderCreationEnabled);

        self::assertFalse($notice->accepts('any-state'));
        self::assertSame($pending, $notice->isPending());
    }

    /**
     * @return array<string, array{bool, bool, bool, ?string}>
     */
    public function rejectedStates(): array
    {
        return [
            'not pending' => [false, true, true, 'dashboard'],
            'order creation disabled' => [true, false, true, 'dashboard'],
            'user cannot manage WooCommerce' => [true, true, false, 'dashboard'],
            'unrelated screen' => [true, true, true, 'edit-post'],
            'no current screen' => [true, true, true, null],
        ];
    }
}
