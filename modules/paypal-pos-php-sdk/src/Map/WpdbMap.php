<?php

declare(strict_types=1);

namespace Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Map;

use Countable;
use Exception;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\DB\Table;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\Vendor\Zettle\Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use wpdb;

/**
 * phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
class WpdbMap implements
    OneToOneMapInterface,
    OneToManyMapInterface,
    MapRecordCreator,
    Countable,
    RecordMetaProvider
{
    private wpdb $wpdb;

    private Table $table;

    private string $type;

    private int $siteId;

    /**
     * WpdbMap constructor.
     *
     * @param wpdb $wpdb
     * @param Table $table
     * @param string $type
     * @param int $siteId
     */
    public function __construct(wpdb $wpdb, Table $table, string $type, int $siteId)
    {
        $this->wpdb = $wpdb;
        $this->table = $table;
        $this->type = $type;
        $this->siteId = $siteId;
    }

    /**
     * @param int $localId
     *
     * @return string
     *
     * @throws IdNotFoundException
     */
    public function remoteId(int $localId): string
    {

        $result = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "
            SELECT
                `remote_id`
            FROM
                {$this->tableName()}
            WHERE
                `local_id` = %d
            AND
                `type` = %s
            AND
                `site_id` = %d
        ",
                $localId,
                $this->type,
                $this->siteId
            )
        );

        if ($result === null) {
            throw new IdNotFoundException(sprintf("No remote ID found for local ID %d", (int) $localId));
        }

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function remoteIds(int $localId): array
    {
        $result = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "
            SELECT
                `remote_id`
            FROM
                {$this->tableName()}
            WHERE
                `local_id` = %d
            AND
                `type` = %s
            AND
                `site_id` = %d
        ",
                $localId,
                $this->type,
                $this->siteId
            )
        );

        if (!is_array($result) || $result === []) {
            throw new IdNotFoundException(sprintf("No remote IDs found for local ID %d", (int) $localId));
        }

        return array_column($result, 'remote_id');
    }

    /**
     * @throws IdNotFoundException
     * @throws AmbiguousIdException When more than one local ID is linked to the remote ID.
     */
    public function localId(string $remoteId): int
    {
        // Two rows are enough to tell a unique link from a shared one.
        $localIds = $this->wpdb->get_col(
            $this->wpdb->prepare(
                "
            SELECT DISTINCT
                `local_id`
            FROM
                {$this->tableName()}
            WHERE
                `remote_id` = %s
            AND
                `type` = %s
            AND
                `site_id` = %d
            LIMIT 2
        ",
                $remoteId,
                $this->type,
                $this->siteId
            )
        );

        if ($localIds === []) {
            throw new IdNotFoundException("No local ID found for remote ID " . esc_html($remoteId));
        }

        if (count($localIds) > 1) {
            throw new AmbiguousIdException(
                "Remote ID " . esc_html($remoteId) . " is linked to more than one local ID"
            );
        }

        return (int) $localIds[0];
    }

    public function isLinkedToAnotherLocalId(string $remoteId, int $localId): bool
    {
        $otherLocalId = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "
            SELECT
                `local_id`
            FROM
                {$this->tableName()}
            WHERE
                `remote_id` = %s
            AND
                `local_id` <> %d
            AND
                `type` = %s
            AND
                `site_id` = %d
            LIMIT 1
        ",
                $remoteId,
                $localId,
                $this->type,
                $this->siteId
            )
        );

        return $otherLocalId !== null;
    }

    /**
     * The local IDs of each remote ID that is linked to more than one local ID,
     * in the order their links were created.
     *
     * @return array<string, int[]> Keyed by remote ID.
     */
    public function localIdsSharingRemoteId(): array
    {
        $rows = $this->wpdb->get_results(
            $this->wpdb->prepare(
                "
            SELECT
                `map`.`remote_id`,
                `map`.`local_id`
            FROM
                {$this->tableName()} AS `map`
            INNER JOIN (
                SELECT
                    `remote_id`
                FROM
                    {$this->tableName()}
                WHERE
                    `type` = %s
                AND
                    `site_id` = %d
                GROUP BY
                    `remote_id`
                HAVING
                    COUNT(DISTINCT `local_id`) > 1
            ) AS `shared` ON `shared`.`remote_id` = `map`.`remote_id`
            WHERE
                `map`.`type` = %s
            AND
                `map`.`site_id` = %d
            ORDER BY
                `map`.`ID`
        ",
                $this->type,
                $this->siteId,
                $this->type,
                $this->siteId
            )
        );

        $localIdsByRemoteId = [];
        foreach ((array) $rows as $row) {
            $localIdsByRemoteId[(string) $row->remote_id][] = (int) $row->local_id;
        }

        return array_map(
            static fn (array $localIds): array => array_values(array_unique($localIds)),
            $localIdsByRemoteId
        );
    }

    /**
     * @return string
     */
    public function tableName(): string
    {
        return "{$this->wpdb->prefix}{$this->table->name()}";
    }

    /**
     * @inheritDoc
     */
    public function createRecord(int $localId, string $remoteId, array $arguments = []): bool
    {
        $meta = json_encode($arguments);

        $result = $this->wpdb->query(
            (string) $this->wpdb->prepare(
                "
            INSERT INTO {$this->tableName()}
            (remote_id,local_id,type,site_id,meta)
            VALUES (%s,%d,%s,%d,%s)
        ",
                $remoteId,
                $localId,
                $this->type,
                $this->siteId,
                $meta
            )
        );

        return (bool) $result;
    }

    /**
     * @inheritDoc
     */
    public function deleteRecord(int $localId, string $remoteId): bool
    {
        $result = $this->wpdb->query(
            (string) $this->wpdb->prepare(
                "
            DELETE FROM
                {$this->tableName()}
            WHERE
                `remote_id` = %s
            AND
                `local_id` = %d
            AND
                `type` = %s
            AND
                `site_id` = %d
        ",
                $remoteId,
                $localId,
                $this->type,
                $this->siteId
            )
        );

        if ($result === null) {
            throw new IdNotFoundException(
                sprintf(
                    'Cannot delete record of type: %s with remote ID %s and local ID %s',
                    esc_html($this->type),
                    esc_html($remoteId),
                    (int) $localId
                )
            );
        }

        return (bool) $result;
    }

    /**
     * @param int $localId
     * @param string $remoteId
     *
     * @return array
     */
    public function metaData(int $localId, string $remoteId): array
    {
        $result = (string) $this->wpdb->get_var(
            $this->wpdb->prepare(
                "
            SELECT
                `meta`
            FROM
                {$this->tableName()}
            WHERE
                `local_id` = %d
            AND
                `remote_id` = %s
            AND
                `type` = %s
            AND
                `site_id` = %d
        ",
                $localId,
                $remoteId,
                $this->type,
                $this->siteId
            )
        );

        return json_decode($result, true);
    }

    public function count(): int
    {
        $result = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "
            SELECT
                COUNT(*)
            FROM
                {$this->tableName()}
            WHERE
                `type` = %s
            AND
                `site_id` = %d
        ",
                $this->type,
                $this->siteId
            )
        );

        if ($result === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new Exception(sprintf('Count query failed: %s.', $this->wpdb->last_error));
        }

        return json_decode($result, true);
    }
}
