<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Inpsyde\FeatureFlags\Adapter\Unleash\Metrics;

use Syde\Vendor\Zettle\Inpsyde\FeatureFlags\Adapter\Unleash\Cache\OptionsCache;
use Syde\Vendor\Zettle\Unleash\Client\DTO\DefaultFeature;
use Syde\Vendor\Zettle\Unleash\Client\DTO\DefaultVariant;
use Syde\Vendor\Zettle\Unleash\Client\DTO\Feature;
use Syde\Vendor\Zettle\Unleash\Client\DTO\Variant;
use Syde\Vendor\Zettle\Unleash\Client\Helper\Builder\MetricsSenderAware;
use Syde\Vendor\Zettle\Unleash\Client\Metrics\MetricsBucket;
use Syde\Vendor\Zettle\Unleash\Client\Metrics\MetricsBucketToggle;
use Syde\Vendor\Zettle\Unleash\Client\Metrics\MetricsHandler;
use Syde\Vendor\Zettle\Unleash\Client\Metrics\MetricsSender;

/**
 * Reports each distinct flag outcome once per site and metrics interval, instead of every
 * evaluation. For a daily interval, the "yes" count of a flag in Unleash is the number of sites
 * that evaluated it as on that day.
 *
 * An outcome is the flag name, whether it was enabled, and the variant name, if any. During a
 * request, outcomes are collected in memory. On flush(), i.e. on shutdown, they are merged into
 * the stored set of the current interval, which is written only if the request added an outcome.
 * The first request after the interval sends the stored set, with a count of 1 per outcome, and
 * starts a new interval with its own outcomes.
 *
 * Concurrent requests can overwrite each other's new outcomes. A lost outcome is added again
 * by the next request that sees it. A request whose set has been sent since it was loaded
 * drops its outcomes instead of writing the sent set back.
 *
 * @internal Built by UnleashProjectBuilder, which flushes it on shutdown.
 */
final class ExposureMetricsHandler implements MetricsHandler, MetricsSenderAware
{
    /**
     * Outcomes seen in this request, by outcome key.
     *
     * @var array<string, array{string, bool, string|null}>
     */
    private array $seen = [];

    private ?MetricsSender $sender = null;

    /**
     * @param \Closure(): int $clock Returns the current Unix timestamp.
     * @param int $interval The metrics interval in seconds.
     */
    public function __construct(
        private readonly OptionsCache $cache,
        private readonly \Closure $clock,
        private readonly int $interval
    ) {
    }

    public function setMetricsSender(MetricsSender $metricsSender): void
    {
        $this->sender = $metricsSender;
    }

    public function handleMetrics(Feature $feature, bool $successful, ?Variant $variant = null): void
    {
        $outcome = [$feature->getName(), $successful, $variant?->getName()];
        $this->seen[self::outcomeKey($outcome)] = $outcome;
    }

    /**
     * Stores the outcomes of this request, and sends the stored ones once the interval has passed.
     */
    public function flush(): void
    {
        if (!$this->seen) {
            return;
        }

        $seen = $this->seen;
        $this->seen = [];
        $now = ($this->clock)();
        $stored = $this->load();

        if ($stored === null) {
            // Left behind by the SDK's metrics handler, used before.
            $this->cache->delete(OptionsCache::KEY_LEGACY_METRICS_BUCKET);
            $this->store($now, $seen);

            return;
        }

        [$start, $outcomes] = $stored;
        if ($now - $start >= $this->interval) {
            // Concurrent requests that found the same due set drop their outcomes. Half the
            // interval, so a request that died after claiming delays the next send only so long.
            if ($this->cache->claimMetricsSend(intdiv($this->interval, 2), $now)) {
                // Stored first, so a send that hangs or dies can't leave the sent set behind
                // to be sent again.
                $this->store($now, $seen);
                $this->send($start, $now, $outcomes);
            }

            return;
        }

        $merged = $outcomes + $seen;
        if (count($merged) === count($outcomes)) {
            return;
        }

        // The set was loaded at the start of the request (autoloaded). If another request has
        // claimed the send since the set's interval started, the set has been sent, and writing
        // it back would bring back the sent interval. The sending request starts the next
        // interval at the time of its claim, so a claim at the start doesn't count.
        $claimedAt = $this->cache->lastMetricsSendClaim();
        if ($claimedAt !== null && $claimedAt > $start) {
            return;
        }

        $this->store($start, $merged);
    }

    /**
     * @param array<string, array{string, bool, string|null}> $outcomes
     */
    private function send(int $start, int $now, array $outcomes): void
    {
        if (!$this->sender || !$outcomes) {
            return;
        }

        // The SDK's getVariant() reports the flag as enabled, and then again with the variant.
        // Every toggle counts as a yes, so the plain yes is left out where a variant was
        // reported, or a site would count twice.
        $flagsWithVariants = [];
        foreach ($outcomes as [$flag, $enabled, $variant]) {
            if ($enabled && $variant !== null) {
                $flagsWithVariants[$flag] = true;
            }
        }

        $bucket = new MetricsBucket(
            new \DateTimeImmutable("@{$start}"),
            new \DateTimeImmutable("@{$now}")
        );
        foreach ($outcomes as [$flag, $enabled, $variant]) {
            if ($enabled && $variant === null && isset($flagsWithVariants[$flag])) {
                continue;
            }
            $bucket->addToggle(new MetricsBucketToggle(
                new DefaultFeature($flag, $enabled, []),
                $enabled,
                $variant === null ? null : new DefaultVariant($variant, true)
            ));
        }

        try {
            $this->sender->sendMetrics($bucket);
        } catch (\Throwable) {
            // Metrics are optional. A failed send loses one interval.
        }
    }

    /**
     * @param array<string, array{string, bool, string|null}> $outcomes
     */
    private function store(int $start, array $outcomes): void
    {
        $this->cache->set(OptionsCache::KEY_METRICS, [
            'start' => $start,
            'outcomes' => array_values($outcomes),
        ]);
    }

    /**
     * @return array{int, array<string, array{string, bool, string|null}>}|null The start of the
     *     current interval and its outcomes by key, or null if there is none.
     */
    private function load(): ?array
    {
        $stored = $this->cache->get(OptionsCache::KEY_METRICS);
        if (!is_array($stored) || !is_int($stored['start'] ?? null)) {
            return null;
        }

        $outcomes = [];
        foreach ((array) ($stored['outcomes'] ?? []) as $outcome) {
            if (
                is_array($outcome)
                && is_string($outcome[0] ?? null)
                && is_bool($outcome[1] ?? null)
                && (($outcome[2] ?? null) === null || is_string($outcome[2]))
            ) {
                $outcome = [$outcome[0], $outcome[1], $outcome[2] ?? null];
                $outcomes[self::outcomeKey($outcome)] = $outcome;
            }
        }

        return [$stored['start'], $outcomes];
    }

    /**
     * @param array{string, bool, string|null} $outcome
     */
    private static function outcomeKey(array $outcome): string
    {
        // Unlike json_encode(), serialize() can't fail, e.g. on invalid UTF-8.
        return serialize($outcome);
    }
}
