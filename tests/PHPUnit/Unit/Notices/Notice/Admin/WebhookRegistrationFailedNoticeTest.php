<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Tests\Unit\Notices\Notice\Admin;

use Brain\Monkey\Functions;
use Syde\PayPal\PointOfSale\Notices\Notice\Admin\WebhookRegistrationFailedNotice;
use Syde\PayPal\PointOfSale\Onboarding\OnboardingState;
use Syde\PayPal\PointOfSale\Test\MonkeryTestCase;

class WebhookRegistrationFailedNoticeTest extends MonkeryTestCase
{
    /**
     * GIVEN onboarding is completed but the webhooks are not registered
     * WHEN the notice is asked whether it applies
     * THEN it accepts the state
     */
    public function testAcceptsCompletedOnboardingWithoutRegisteredWebhooks(): void
    {
        $testee = new WebhookRegistrationFailedNotice(false);

        $this->assertTrue($testee->accepts(OnboardingState::ONBOARDING_COMPLETED));
    }

    /**
     * GIVEN onboarding is completed and the webhooks are registered
     * WHEN the notice is asked whether it applies
     * THEN it does not accept the state
     */
    public function testRejectsCompletedOnboardingWithRegisteredWebhooks(): void
    {
        $testee = new WebhookRegistrationFailedNotice(true);

        $this->assertFalse($testee->accepts(OnboardingState::ONBOARDING_COMPLETED));
    }

    /**
     * GIVEN the webhooks are not registered
     * WHEN the notice is asked about a state in which onboarding is not completed
     * THEN it does not accept the state
     *
     * @dataProvider unfinishedStates
     */
    public function testRejectsUnfinishedOnboardingWithoutRegisteredWebhooks(string $state): void
    {
        $testee = new WebhookRegistrationFailedNotice(false);

        $this->assertFalse($testee->accepts($state));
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
     * GIVEN the webhooks are not registered
     * WHEN the notice is rendered
     * THEN it outputs an error notice that mentions the failed webhook registration
     */
    public function testRendersErrorNoticeAboutFailedRegistration(): void
    {
        Functions\when('esc_html_e')->echoArg();

        $html = (new WebhookRegistrationFailedNotice(false))->render();

        $this->assertStringContainsString('notice notice-error', $html);
        $this->assertStringContainsString('Webhook registration failed', $html);
    }
}
