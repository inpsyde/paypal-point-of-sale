<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Notices;

use Brain\Monkey\Functions;
use Syde\PayPal\PointOfSale\Notices\Notice\Admin\SharedLinksRepairedNotice;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class SharedLinksRepairedNoticeTest extends MonkeryTestCase
{
    private const STATUS_REPORT_URL = 'https://example.test/wp-admin/admin.php?page=wc-status';
    private const DISMISS_URL = 'https://example.test/wp-admin/?dismiss=1';

    /**
     * GIVEN repairs, an acknowledged count, the user capability and the onboarding state
     * WHEN the notice is asked whether it applies
     * THEN it applies only when onboarding is completed, the user can manage, and unacknowledged repairs relinked products
     *
     * @dataProvider acceptsProvider
     */
    public function testAccepts(
        array $repairs,
        int $acknowledgedCount,
        bool $canManage,
        string $state,
        bool $expected
    ): void {
        $notice = new SharedLinksRepairedNotice(
            $repairs,
            $acknowledgedCount,
            $canManage,
            self::STATUS_REPORT_URL,
            self::DISMISS_URL
        );

        self::assertSame($expected, $notice->accepts($state));
    }

    public function acceptsProvider(): array
    {
        $completed = OnboardingState::ONBOARDING_COMPLETED;
        $first = ['kept' => 1, 'relinked' => [2, 3]];
        $second = ['kept' => 4, 'relinked' => [5]];

        return [
            'unacknowledged repair' => [[$first], 0, true, $completed, true],
            'repair already acknowledged' => [[$first], 1, true, $completed, false],
            'no repairs' => [[], 0, true, $completed, false],
            'user cannot manage' => [[$first], 0, false, $completed, false],
            'onboarding not completed' => [[$first], 0, true, 'onboarding-started', false],
            'later repair after acknowledged one' => [[$first, $second], 1, true, $completed, true],
        ];
    }

    /**
     * GIVEN repairs of which some were acknowledged
     * WHEN the notice is rendered
     * THEN it names the number of products relinked by the unacknowledged repairs
     * AND it links to the status report and the dismiss URL
     *
     * @dataProvider renderProvider
     */
    public function testRenderShowsUnacknowledgedCountAndLinks(int $acknowledgedCount, int $expectedCount): void
    {
        Functions\when('esc_html_e')->alias(static function (string $text): void {
            echo $text;
        });
        Functions\when('esc_url')->returnArg();
        Functions\when('__')->returnArg();

        $notice = new SharedLinksRepairedNotice(
            [['kept' => 1, 'relinked' => [2, 3]], ['kept' => 4, 'relinked' => [5]]],
            $acknowledgedCount,
            true,
            self::STATUS_REPORT_URL,
            self::DISMISS_URL
        );

        $html = $notice->render();

        self::assertStringContainsString("{$expectedCount} product(s)", $html);
        self::assertStringContainsString('href="' . self::STATUS_REPORT_URL . '"', $html);
        self::assertStringContainsString('href="' . self::DISMISS_URL . '"', $html);
    }

    public function renderProvider(): array
    {
        return [
            'nothing acknowledged' => [0, 3],
            'first repair acknowledged' => [1, 1],
        ];
    }
}
