<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map;

use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;

/**
 * Class InMemoryMap
 *
 * @package Syde\PayPal\PointOfSale\PhpSdk\Map
 */
class InMemoryMap implements
    OneToOneMapInterface,
    OneToManyMapInterface,
    MapRecordCreator,
    RecordMetaProvider
{
    private array $map;

    private array $meta = [];

    /**
     * InMemoryMap constructor.
     *
     * @param array $map
     */
    public function __construct(array $map = [])
    {
        $this->map = $map;
    }

    /**
     * @inheritDoc
     */
    public function remoteId(int $localId): string
    {
        if (!array_key_exists($localId, $this->map)) {
            throw new IdNotFoundException(sprintf("No remote ID found for local ID %d", (int) $localId));
        }

        if (is_array($this->map[$localId])) {
            return current($this->map[$localId]);
        }

        return $this->map[$localId];
    }

    /**
     * @inheritDoc
     */
    public function localId(string $remoteId): int
    {
        $localIds = $this->localIdsLinkedTo($remoteId);

        if ($localIds === []) {
            throw new IdNotFoundException("No local ID found for remote ID " . esc_html($remoteId));
        }

        if (count($localIds) > 1) {
            throw new AmbiguousIdException(
                "Remote ID " . esc_html($remoteId) . " is linked to more than one local ID"
            );
        }

        return $localIds[0];
    }

    public function isLinkedToAnotherLocalId(string $remoteId, int $localId): bool
    {
        return array_diff($this->localIdsLinkedTo($remoteId), [$localId]) !== [];
    }

    /**
     * @return int[]
     */
    private function localIdsLinkedTo(string $remoteId): array
    {
        $localIds = [];
        foreach ($this->map as $localId => $entry) {
            if ($remoteId === $entry || (is_array($entry) && in_array($remoteId, $entry, true))) {
                $localIds[] = $localId;
            }
        }

        return $localIds;
    }

    /**
     * @inheritDoc
     */
    public function createRecord(int $localId, string $remoteId, array $arguments = []): bool
    {
        if (!array_key_exists($localId, $this->map)) {
            $this->map[$localId] = [];
        }

        if (in_array($remoteId, $this->map[$localId], true)) {
            return false;
        }

        $this->map[$localId][] = $remoteId;
        $this->meta[$this->metaKey($localId, $remoteId)] = $arguments;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function deleteRecord(int $localId, string $remoteId): bool
    {
        if (!array_key_exists($localId, $this->map)) {
            return true;
        }

        unset($this->meta[$this->metaKey($localId, $remoteId)]);

        $entry = $this->map[$localId];

        if (!is_array($entry)) {
            unset($this->map[$localId]);

            return true;
        }

        $key = array_search($remoteId, $entry, true);

        if ($key !== false) {
            unset($entry[$key]);

            return true;
        }

        return false;
    }

    /**
     * @inheritDoc
     */
    public function remoteIds(int $localId): array
    {
        if (!array_key_exists($localId, $this->map)) {
            throw new IdNotFoundException(sprintf("No remote ID found for local ID %d", (int) $localId));
        }

        return (array) $this->map[$localId];
    }

    /**
     * @inheritDoc
     */
    public function metaData(int $localId, string $remoteId): array
    {
        $key = $this->metaKey($localId, $remoteId);

        if (!array_key_exists($key, $this->meta)) {
            return [];
        }

        return $this->meta[$key];
    }

    /**
     * @param int $localId
     * @param string $remoteId
     *
     * @return string
     */
    private function metaKey(int $localId, string $remoteId): string
    {
        return "{$localId}{$remoteId}";
    }
}
