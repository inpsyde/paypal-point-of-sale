<?php

declare (strict_types=1);
namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\API\Inventory;

use Syde\Vendor\Zettle\Psr\Http\Message\UriInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Builder\BuilderInterface;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DAL\Entity\Location\Location;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\BuilderException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\ZettleRestException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\RestClientInterface;
class Locations
{
    private UriInterface $uri;
    private RestClientInterface $restClient;
    private BuilderInterface $builder;
    private string $transientKey;
    private int $transientExpiration;
    public function __construct(UriInterface $uri, RestClientInterface $restClient, BuilderInterface $builder, string $transientKey, int $transientExpiration)
    {
        $this->uri = $uri;
        $this->restClient = $restClient;
        $this->builder = $builder;
        $this->transientKey = $transientKey;
        $this->transientExpiration = $transientExpiration;
    }
    /**
     * @return Location[]
     * @throws ZettleRestException
     */
    public function all(): array
    {
        // Stock webhooks resolve the STORE location here. Serve the last successful inventories response
        // from the transient so an API outage does not drop the stock change.
        $cachedPayloads = get_transient($this->transientKey);
        if (is_array($cachedPayloads)) {
            return $this->buildLocations($cachedPayloads);
        }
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
            if ($existing === null || $location->isDefault() && !$existing->isDefault()) {
                $locations[$inventoryType] = $location;
            }
        }
        return $locations;
    }
}
