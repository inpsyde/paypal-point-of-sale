<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Uuid;

use WC_Product;
use WC_Product_Simple;

use function chr;
use function count;

use const PHP_INT_SIZE;

/**
 * Produces deterministic UUIDv1 strings for WooCommerce products, so that concurrent
 * requests syncing the same product produce the same UUID.
 *
 * fromWcProduct() is the default. Its UUID can collide between products, but onboarding's
 * merge strategy relies on recomputing it after the ID map is cleared.
 * fromPostId() is the fallback when that UUID is already linked to another product;
 * clock sequence 1 keeps it apart from fromWcProduct() UUIDs, which use clock sequence 0.
 */
class Uuid
{
    private string $uuid;

    public function __construct(string $uuid)
    {
        $this->uuid = $uuid;
    }

    public static function fromWcProduct(WC_Product $product): self
    {
        $dateCreated = $product->get_date_created();
        $identifier = (int) ($dateCreated !== null ? $dateCreated->format('U') : 0)
            + (int) $product->get_id();

        //Salt simple products so that variants and products use different UUIDs even if they're the same in WC
        if ($product instanceof WC_Product_Simple) {
            $identifier += 1;
        }

        return new self(
            self::generate($identifier, 0)
        );
    }

    public static function fromPostId(int $postId): self
    {
        return new self(
            self::generate($postId, 1)
        );
    }

    public function __toString(): string
    {
        return $this->uuid;
    }

    /**
     * @see http://tools.ietf.org/html/rfc4122#section-4.2.2
     */
    private static function generate(int $time, int $clockSeq): string
    {
        $hexTime = self::hexTimestamp($time);

        $node = substr(md5(home_url()), -10);

        /**
         * @psalm-suppress PossiblyFalseArgument
         */
        return (string) sprintf(
            '%08s-%04s-1%03s-%04x-%012s',
            // 32 bits for "time_low"
            substr($hexTime, -8),
            // 16 bits for "time_mid"
            substr($hexTime, -12, 4),
            // 16 bits for "time_hi_and_version",
            // four most significant bits holds version number 1
            substr($hexTime, -15, 3),
            // 16 bits:
            // * 8 bits for "clk_seq_hi_res",
            // * 8 bits for "clk_seq_low",
            // two most significant bits holds zero and one for variant DCE1.1
            $clockSeq | 0x8000,
            // 48 bits for "node"
            $node
        );
    }

    private static function hexTimestamp(int $timestamp): string
    {
        if (PHP_INT_SIZE >= 8) {
            return str_pad(
                dechex($timestamp),
                16,
                '0',
                STR_PAD_LEFT
            );
        }

        return bin2hex(
            str_pad(self::toBinary((string) $timestamp), 8, "\0", STR_PAD_LEFT)
        );
    }

    /**
     * @param string $digits
     *
     * @return string
     */
    private static function toBinary(string $digits): string
    {
        $bytes = '';
        /** @var int[] $values */
        $values = array_map('intval', str_split($digits));
        $count = count($values);

        while ($count) {
            $quotient = [];
            $remainder = 0;

            for ($i = 0; $i !== $count; ++$i) {
                $carry = $values[$i] + $remainder * 10;
                $digit = $carry >> 8;
                $remainder = $carry & 0xFF;

                if ($digit || $quotient) {
                    $quotient[] = $digit;
                }
            }

            $bytes = chr($remainder) . $bytes;
            $values = $quotient;
            $count = count($values);
        }

        return $bytes;
    }
}
