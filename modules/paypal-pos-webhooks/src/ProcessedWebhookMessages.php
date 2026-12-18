<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\Webhooks;

use Syde\Vendor\Zettle\Psr\Log\LoggerInterface;
use wpdb;

/**
 * Claims each webhook message once. Raw wpdb: only INSERT IGNORE claims atomically.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
class ProcessedWebhookMessages
{
    // Longer than the PayPal POS retry period (about 72 hours).
    public const RETENTION_IN_SECONDS = 4 * 86400;

    private const OPTION_PREFIX = 'paypal-pos.webhook.processed.';

    private const CLEANUP_BATCH_SIZE = 50;

    private wpdb $wpdb;

    private LoggerInterface $logger;

    public function __construct(wpdb $wpdb, LoggerInterface $logger)
    {
        $this->wpdb = $wpdb;
        $this->logger = $logger;
    }

    /**
     * @return bool True only for the first claim of a message.
     */
    public function claim(string $messageId): bool
    {
        $affectedRows = $this->wpdb->query(
            (string) $this->wpdb->prepare(
                "INSERT IGNORE INTO {$this->wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $this->optionName($messageId),
                (string) time()
            )
        );

        if ($affectedRows === 0) {
            return false;
        }

        // A failed query counts as a claim.
        if ($affectedRows === false) {
            $this->logger->warning(
                sprintf('Could not record webhook message %s: %s', $messageId, $this->wpdb->last_error)
            );
        }

        $this->deleteExpired();

        return true;
    }

    public function deleteAll(): void
    {
        $this->wpdb->query(
            (string) $this->wpdb->prepare(
                "DELETE FROM {$this->wpdb->options} WHERE option_name LIKE %s",
                $this->wpdb->esc_like(self::OPTION_PREFIX) . '%'
            )
        );
    }

    private function deleteExpired(): void
    {
        $this->wpdb->query(
            (string) $this->wpdb->prepare(
                "DELETE FROM {$this->wpdb->options}
                WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d
                LIMIT %d",
                $this->wpdb->esc_like(self::OPTION_PREFIX) . '%',
                time() - self::RETENTION_IN_SECONDS,
                self::CLEANUP_BATCH_SIZE
            )
        );
    }

    private function optionName(string $messageId): string
    {
        return self::OPTION_PREFIX . md5($messageId);
    }
}
