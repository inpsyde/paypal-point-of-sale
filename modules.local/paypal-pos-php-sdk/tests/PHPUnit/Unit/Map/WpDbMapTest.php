<?php
declare(strict_types=1);

use MonkeryTestCase\BrainMonkeyWpTestCase;
use Syde\PayPal\PointOfSale\PhpSdk\DB\Table;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\WpdbMap;

use function Brain\Monkey\Functions\when;

class WpDbMapTest extends BrainMonkeyWpTestCase
{
    private $wpdb;

    protected function setUp(): void
    {
        parent::setUp();
        when('esc_html')->returnArg();

        $this->wpdb = Mockery::mock(wpdb::class);
        $this->wpdb->prefix = 'wp_';
    }

    private function createMap(): WpdbMap
    {
        $table = Mockery::mock(Table::class);
        $table->allows('name')->andReturn('herp');

        return new WpdbMap($this->wpdb, $table, 'foo', 1);
    }

    /**
     * GIVEN exactly one local ID is linked to a remote ID
     * WHEN the local ID is looked up
     * THEN it is returned as an int
     */
    public function testLocalIdReturnsTheSingleLinkedLocalId()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_col')->andReturn(['42']);

        $this->assertSame(42, $this->createMap()->localId('bar'));
    }

    /**
     * GIVEN no local ID is linked to a remote ID
     * WHEN the local ID is looked up
     * THEN an IdNotFoundException is thrown
     */
    public function testLocalIdFailsWhenRemoteIdIsUnknown()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_col')->andReturn([]);

        try {
            $this->createMap()->localId('bar');
            $this->fail('Expected an IdNotFoundException');
        } catch (IdNotFoundException $exception) {
            $this->assertNotInstanceOf(AmbiguousIdException::class, $exception);
        }
    }

    /**
     * GIVEN two local IDs are linked to the same remote ID
     * WHEN the local ID is looked up
     * THEN an AmbiguousIdException is thrown
     */
    public function testLocalIdFailsAsAmbiguousWhenRemoteIdIsLinkedToTwoLocalIds()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_col')->andReturn(['4375', '4376']);

        $this->expectException(AmbiguousIdException::class);
        $this->createMap()->localId('bar');
    }

    public function otherLocalIdLookupProvider(): array
    {
        return [
            'another local id is linked' => ['4376', true],
            'no other local id is linked' => [null, false],
        ];
    }

    /**
     * GIVEN the database may hold another local ID linked to a remote ID
     * WHEN it is checked whether the remote ID is linked to another local ID
     * THEN the answer reflects whether such a local ID was found
     *
     * @dataProvider otherLocalIdLookupProvider
     */
    public function testIsLinkedToAnotherLocalIdReflectsFoundLocalId(?string $found, bool $expected)
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_var')->andReturn($found);

        $this->assertSame($expected, $this->createMap()->isLinkedToAnotherLocalId('bar', 4375));
    }

    /**
     * GIVEN a remote ID and a local ID
     * WHEN it is checked whether the remote ID is linked to another local ID
     * THEN the query is prepared with remote ID, local ID, type and site ID
     * AND it excludes the given local ID
     */
    public function testIsLinkedToAnotherLocalIdExcludesGivenLocalIdInQuery()
    {
        $this->wpdb->shouldReceive('prepare')
            ->once()
            ->with(Mockery::pattern('/`local_id`\s*<>\s*%d/'), 'remote-uuid', 4375, 'foo', 1)
            ->andReturn('SELECT SQL');
        $this->wpdb->shouldReceive('get_var')->once()->with('SELECT SQL')->andReturn(null);

        $this->assertFalse($this->createMap()->isLinkedToAnotherLocalId('remote-uuid', 4375));
    }

    /**
     * GIVEN a record for a remote ID and a local ID
     * WHEN the record is deleted
     * THEN the local ID is part of the prepared delete query, so rows of other local IDs stay
     */
    public function testDeleteRecordRestrictsQueryToTheLocalId()
    {
        $this->wpdb->shouldReceive('prepare')
            ->once()
            ->with(Mockery::type('string'), 'remote-uuid', 4375, 'foo', 1)
            ->andReturn('DELETE SQL');
        $this->wpdb->shouldReceive('query')->once()->with('DELETE SQL')->andReturn(1);

        $this->assertTrue($this->createMap()->deleteRecord(4375, 'remote-uuid'));
    }

    /**
     * GIVEN the database fails to run the delete query
     * WHEN a record is deleted
     * THEN an IdNotFoundException is thrown
     */
    public function testDeleteRecordFailsWhenQueryFails()
    {
        $this->wpdb->allows('prepare')->andReturn('DELETE SQL');
        $this->wpdb->allows('query')->andReturn(null);

        $this->expectException(IdNotFoundException::class);
        $this->createMap()->deleteRecord(4375, 'remote-uuid');
    }

    private function linkRow(string $remoteId, string $localId): object
    {
        return (object) ['remote_id' => $remoteId, 'local_id' => $localId];
    }

    /**
     * GIVEN link rows of two shared remote IDs that are interleaved
     * WHEN the groups sharing a remote ID are requested
     * THEN the local IDs are grouped per remote ID, in row order
     * AND the local IDs are returned as ints
     */
    public function testLocalIdsSharingRemoteIdGroupsInterleavedRowsAsIntegersInRowOrder()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_results')->andReturn([
            $this->linkRow('uuid-a', '4376'),
            $this->linkRow('uuid-b', '7'),
            $this->linkRow('uuid-a', '4375'),
            $this->linkRow('uuid-b', '8'),
            $this->linkRow('uuid-b', '9'),
        ]);

        $this->assertSame(
            ['uuid-a' => [4376, 4375], 'uuid-b' => [7, 8, 9]],
            $this->createMap()->localIdsSharingRemoteId()
        );
    }

    /**
     * GIVEN the same local ID is linked twice to a shared remote ID
     * WHEN the groups sharing a remote ID are requested
     * THEN each local ID appears once, at its first position
     * AND the list is re-indexed
     */
    public function testLocalIdsSharingRemoteIdRemovesDuplicateLocalIds()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_results')->andReturn([
            $this->linkRow('uuid-a', '4376'),
            $this->linkRow('uuid-a', '4376'),
            $this->linkRow('uuid-a', '4375'),
        ]);

        $this->assertSame(
            ['uuid-a' => [4376, 4375]],
            $this->createMap()->localIdsSharingRemoteId()
        );
    }

    /**
     * GIVEN a remote ID shared by 200 local IDs
     * WHEN the groups sharing a remote ID are requested
     * THEN all 200 local IDs are returned, none cut off
     */
    public function testLocalIdsSharingRemoteIdReturnsCompleteGroupOfManyLocalIds()
    {
        $localIds = range(10000, 10199);
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_results')->andReturn(
            array_map(fn (int $id): object => $this->linkRow('uuid-a', (string) $id), $localIds)
        );

        $this->assertSame(
            ['uuid-a' => $localIds],
            $this->createMap()->localIdsSharingRemoteId()
        );
    }

    /**
     * GIVEN a map for a type and a site
     * WHEN the groups sharing a remote ID are requested
     * THEN the query is prepared with type and site ID for both the subquery and the outer query
     * AND the links are ordered by their link ID
     */
    public function testLocalIdsSharingRemoteIdFiltersByTypeAndSiteAndOrdersByLinkId()
    {
        $this->wpdb->shouldReceive('prepare')
            ->once()
            ->with(Mockery::pattern('/ORDER BY\s+`map`\.`ID`/'), 'foo', 1, 'foo', 1)
            ->andReturn('SELECT SQL');
        $this->wpdb->shouldReceive('get_results')->once()->with('SELECT SQL')->andReturn([]);

        $this->assertSame([], $this->createMap()->localIdsSharingRemoteId());
    }

    /**
     * GIVEN no remote ID is shared between local IDs
     * WHEN the groups sharing a remote ID are requested
     * THEN the result is empty
     */
    public function testLocalIdsSharingRemoteIdReturnsEmptyListWithoutConflicts()
    {
        $this->wpdb->allows('prepare')->andReturn('SQL');
        $this->wpdb->allows('get_results')->andReturn([]);

        $this->assertSame([], $this->createMap()->localIdsSharingRemoteId());
    }
}
