<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Inventory;

use Syde\Vendor\Zettle\Psr\Http\Message\UriInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\BuilderException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;

class Locations
{
    private const REFETCH_INTERVAL_SECONDS = 300;

    private UriInterface $uri;

    private RestClientInterface $restClient;

    private BuilderInterface $builder;

    private string $transientKey;

    private int $transientExpiration;

    private string $fetchedRecentlyKey;

    public function __construct(
        UriInterface $uri,
        RestClientInterface $restClient,
        BuilderInterface $builder,
        string $transientKey,
        int $transientExpiration
    ) {

        $this->uri = $uri;
        $this->restClient = $restClient;
        $this->builder = $builder;
        $this->transientKey = $transientKey;
        $this->transientExpiration = $transientExpiration;
        $this->fetchedRecentlyKey = "{$transientKey}_fetched";
    }

    /**
     * @return Location[]
     * @throws ZettleRestException
     */
    public function all(): array
    {
        // Stock webhooks resolve the STORE location here. Serve the last successful inventories response
        // from the transient so an API outage does not drop the stock change.
        $cachedLocations = $this->cachedLocations();
        if ($cachedLocations !== null) {
            return $cachedLocations;
        }

        return $this->fetchFromApi();
    }

    /**
     * Fetches the locations although they are cached, so a changed default location is picked up without
     * waiting for the cache to expire. At most once per REFETCH_INTERVAL_SECONDS: a webhook cannot tell
     * a changed default location from a stock change in another location, so it may ask on every event.
     * Keeps the cached locations if the request fails.
     *
     * @return Location[]
     */
    public function refetch(): array
    {
        if (get_transient($this->fetchedRecentlyKey) !== false) {
            return $this->all();
        }

        try {
            $locations = $this->fetchFromApi();
        } catch (ZettleRestException $exception) {
            $locations = [];
        }

        if ($locations !== []) {
            return $locations;
        }

        return $this->cachedLocations() ?? [];
    }

    /**
     * @return Location[]|null Null when no response is cached.
     */
    private function cachedLocations(): ?array
    {
        $cachedPayloads = get_transient($this->transientKey);
        if (!is_array($cachedPayloads)) {
            return null;
        }

        return $this->buildLocations($cachedPayloads);
    }

    /**
     * @return Location[]
     * @throws ZettleRestException
     */
    private function fetchFromApi(): array
    {
        set_transient($this->fetchedRecentlyKey, 1, self::REFETCH_INTERVAL_SECONDS);

        $url = (string) $this->uri->withPath('/v3/inventories');
        $payloads = $this->restClient->get($url, []);
        $locations = $this->buildLocations($payloads);

        if ($locations !== []) {
            set_transient($this->transientKey, $payloads, $this->transientExpiration);
        }

        return $locations;
    }

    /**
     * @return array<string, Location> Keyed by inventory type.
     */
    private function buildLocations(array $payloads): array
    {
        $locations = [];
        foreach ($payloads as $locationPayload) {
            try {
                $location = $this->builder->build(Location::class, $locationPayload);
            } catch (BuilderException $exception) {
                continue;
            }

            // An account can have several STORE locations. Keep the default one, which the POS app uses.
            $inventoryType = $locationPayload['inventoryType'];
            $existing = $locations[$inventoryType] ?? null;
            if ($existing === null || ($location->isDefault() && !$existing->isDefault())) {
                $locations[$inventoryType] = $location;
            }
        }

        return $locations;
    }
}
