<?php

declare(strict_types=1);

namespace Syde\PayPal\PointOfSale\Webhooks;

use wpdb;

/**
 * Remembers which webhook messages were applied, so a redelivery of the same message is skipped.
 *
 * Each message is a non-autoloaded option. The rows are written through wpdb rather than the
 * Options API because only INSERT IGNORE claims a message atomically.
 *
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
class ProcessedWebhookMessages
{
    // Longer than PayPal POS keeps retrying a message (about 72 hours).
    public const RETENTION_IN_SECONDS = 4 * 86400;

    private const OPTION_PREFIX = 'paypal-pos.webhook.processed.';

    private const CLEANUP_BATCH_SIZE = 50;

    private wpdb $wpdb;

    public function __construct(wpdb $wpdb)
    {
        $this->wpdb = $wpdb;
    }

    /**
     * @return bool True only for the first claim of a message.
     */
    public function claim(string $messageId): bool
    {
        $affectedRows = $this->wpdb->query(
            $this->wpdb->prepare(
                "INSERT IGNORE INTO {$this->wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $this->optionName($messageId),
                (string) time()
            )
        );

        // Only an existing row means a duplicate: a failed query must not drop the message.
        if ($affectedRows === 0) {
            return false;
        }

        $this->deleteExpired();

        return true;
    }

    public function release(string $messageId): void
    {
        $this->wpdb->delete($this->wpdb->options, ['option_name' => $this->optionName($messageId)]);
    }

    private function deleteExpired(): void
    {
        $this->wpdb->query(
            $this->wpdb->prepare(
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
