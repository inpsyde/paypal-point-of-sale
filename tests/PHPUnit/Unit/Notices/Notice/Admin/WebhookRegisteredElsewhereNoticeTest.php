<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Notices\Notice\Admin;

use Brain\Monkey\Functions;
use Syde\PayPal\PointOfSale\Notices\Notice\Admin\WebhookRegisteredElsewhereNotice;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class WebhookRegisteredElsewhereNoticeTest extends MonkeryTestCase
{
    private const OWN_URL = 'https://shop.example/webhook';

    private int $pendingCheckCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pendingCheckCalls = 0;
    }

    /**
     * GIVEN onboarding is completed, PayPal sends stock changes to another address and no registration is queued
     * WHEN the notice is asked whether it applies
     * THEN it accepts the state
     */
    public function testAcceptsCompletedOnboardingWhenRegisteredElsewhere(): void
    {
        $testee = new WebhookRegisteredElsewhereNotice(true, $this->pendingCheck(false), self::OWN_URL);

        $this->assertTrue($testee->accepts(OnboardingState::ONBOARDING_COMPLETED));
    }

    /**
     * GIVEN PayPal sends stock changes to another address, but a registration is still queued
     * WHEN the notice is asked whether it applies
     * THEN it does not accept the state, because the registration may still set this site's address
     */
    public function testRejectsWhileRegistrationIsPending(): void
    {
        $testee = new WebhookRegisteredElsewhereNotice(true, $this->pendingCheck(true), self::OWN_URL);

        $this->assertFalse($testee->accepts(OnboardingState::ONBOARDING_COMPLETED));
    }

    /**
     * GIVEN onboarding is completed and PayPal does not send stock changes to another address
     * WHEN the notice is asked whether it applies
     * THEN it does not accept the state
     * AND the queue is not asked about a pending registration
     */
    public function testRejectsWhenNotRegisteredElsewhere(): void
    {
        $testee = new WebhookRegisteredElsewhereNotice(false, $this->pendingCheck(false), self::OWN_URL);

        $this->assertFalse($testee->accepts(OnboardingState::ONBOARDING_COMPLETED));
        $this->assertSame(0, $this->pendingCheckCalls);
    }

    /**
     * GIVEN PayPal sends stock changes to another address
     * WHEN the notice is asked about a state in which onboarding is not completed
     * THEN it does not accept the state
     * AND the queue is not asked about a pending registration
     *
     * @dataProvider unfinishedStates
     */
    public function testRejectsUnfinishedOnboarding(string $state): void
    {
        $testee = new WebhookRegisteredElsewhereNotice(true, $this->pendingCheck(false), self::OWN_URL);

        $this->assertFalse($testee->accepts($state));
        $this->assertSame(0, $this->pendingCheckCalls);
    }

    public function unfinishedStates(): array
    {
        return [
            'welcome' => [OnboardingState::WELCOME],
            'api credentials' => [OnboardingState::API_CREDENTIALS],
            'invalid credentials' => [OnboardingState::INVALID_CREDENTIALS],
            'sync progress' => [OnboardingState::SYNC_PROGRESS],
            'sync finished' => [OnboardingState::SYNC_FINISHED],
            'unhandled error' => [OnboardingState::UNHANDLED_ERROR],
        ];
    }

    /**
     * GIVEN PayPal sends stock changes to another address than this site's
     * WHEN the notice is rendered
     * THEN it outputs an error notice with the "Webhook address changed" heading
     * AND it names this site's webhook URL
     */
    public function testRendersErrorNoticeNamingSiteUrl(): void
    {
        Functions\when('esc_html_e')->echoArg();
        Functions\when('__')->returnArg();
        Functions\when('esc_html')->returnArg();

        $html = (new WebhookRegisteredElsewhereNotice(true, $this->pendingCheck(false), self::OWN_URL))->render();

        $this->assertStringContainsString('notice notice-error', $html);
        $this->assertStringContainsString('PayPal Point of Sale - Webhook address changed', $html);
        $this->assertStringContainsString(self::OWN_URL, $html);
    }

    /**
     * GIVEN this site's webhook URL contains markup characters
     * WHEN the notice is rendered
     * THEN the URL is output escaped
     */
    public function testRenderEscapesSiteUrl(): void
    {
        Functions\when('esc_html_e')->echoArg();
        Functions\when('__')->returnArg();
        Functions\when('esc_html')->alias(static fn(string $text): string => htmlspecialchars($text));

        $html = (new WebhookRegisteredElsewhereNotice(
            true,
            $this->pendingCheck(false),
            'https://x.example/<b>'
        ))->render();

        $this->assertStringContainsString('https://x.example/&lt;b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    private function pendingCheck(bool $isPending): callable
    {
        return function () use ($isPending): bool {
            $this->pendingCheckCalls++;

            return $isPending;
        };
    }
}
