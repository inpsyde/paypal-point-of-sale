<?php
declare(strict_types=1);

use Syde\PayPal\PointOfSale\PhpSdk\Exception\AmbiguousIdException;
use Syde\PayPal\PointOfSale\PhpSdk\Exception\IdNotFoundException;
use Syde\PayPal\PointOfSale\PhpSdk\Map\InMemoryMap;
use MonkeryTestCase\BrainMonkeyWpTestCase;
use function Brain\Monkey\Functions\when;

class InMemoryMapTest extends BrainMonkeyWpTestCase
{

    protected function setUp(): void
    {
        parent::setUp();
        when('esc_html')->returnArg();
    }

    public function testFailsForMissingRemoteId()
    {
        $testee = new InMemoryMap();
        $this->expectException(IdNotFoundException::class);
        $testee->remoteId(1);
    }

    public function testFailsForMissingLocalId()
    {
        $testee = new InMemoryMap();
        $this->expectException(IdNotFoundException::class);
        $testee->localId('foo');
    }

    /**
     * GIVEN a remote ID that is linked to two different local IDs
     * WHEN the local ID is looked up
     * THEN an AmbiguousIdException is thrown instead of picking one
     * AND it is still an IdNotFoundException for callers that only expect one local ID
     */
    public function testLocalIdFailsAsAmbiguousWhenRemoteIdIsLinkedToSeveralLocalIds()
    {
        $testee = new InMemoryMap([1 => 'foo', 2 => ['bar', 'foo']]);

        $this->expectException(AmbiguousIdException::class);
        $testee->localId('foo');
    }

    public function linkedToAnotherLocalIdProvider(): array
    {
        return [
            'remote id is not linked' => [[2 => 'bar'], false],
            'map is empty' => [[], false],
            'linked only to the given local id' => [[1 => 'foo'], false],
            'linked only to the given local id through an array' => [[1 => ['foo', 'bar']], false],
            'linked to another local id' => [[2 => 'foo'], true],
            'linked to the given and another local id' => [[1 => 'foo', 2 => 'foo'], true],
            'linked to another local id through an array' => [[1 => 'bar', 2 => ['baz', 'foo']], true],
        ];
    }

    /**
     * GIVEN a map with links to a remote ID
     * WHEN it is checked whether the remote ID is linked to a local ID other than 1
     * THEN it is true only when some other local ID is linked to it
     *
     * @dataProvider linkedToAnotherLocalIdProvider
     */
    public function testIsLinkedToAnotherLocalId(array $map, bool $expected)
    {
        $testee = new InMemoryMap($map);

        $this->assertSame($expected, $testee->isLinkedToAnotherLocalId('foo', 1));
    }

    /**
     * @dataProvider singleRemoteIdTestProvider
     */
    public function testLocalId(array $map, $testLocalId, $testRemoteId)
    {
        $testee = new InMemoryMap($map);
        $key = current($map);
        if (is_array($key)) {
            foreach ($key as $remoteId) {
                $actual = $testee->localId($remoteId);
                $this->assertSame($testLocalId, $actual);
            }

            return;
        }
        $this->assertSame($testLocalId, $testee->localId($key));
    }

    /**
     * @dataProvider singleRemoteIdTestProvider
     */
    public function testRemoteId(array $map, $localId, $expectedRemoteId)
    {
        $testee = new InMemoryMap($map);
        $actual = $testee->remoteId($localId);
        $this->assertSame($expectedRemoteId, $actual);
    }

    /**
     * @dataProvider multipleRemoteIdTestProvider
     */
    public function testRemoteIds(array $map, $localId, $expectedRemoteId)
    {
        $testee = new InMemoryMap($map);
        $actual = $testee->remoteIds($localId);
        $this->assertSame($expectedRemoteId, $actual);
    }

    public function testCreateSingleRecord()
    {
        $localId = 1;
        $remoteId = 'foo';
        $testee = new InMemoryMap();
        $created = $testee->createRecord($localId, $remoteId);
        $this->assertTrue($created);
        $result = $testee->remoteId($localId);
        $this->assertSame($remoteId, $result);
    }

    public function testGetMeta()
    {
        $localId = 1;
        $remoteId = 'foo';
        $meta = ['hurr' => 'durr'];
        $testee = new InMemoryMap();
        $testee->createRecord($localId, $remoteId, $meta);
        $mapMeta = $testee->metaData($localId, $remoteId);
        $this->assertSame(
            $meta,
            $mapMeta,
            'Metadata should be returned after creating a new record containing it'

        );
        $testee->deleteRecord($localId, $remoteId);
        $mapMeta = $testee->metaData($localId, $remoteId);
        $this->assertNotSame(
            $meta,
            $mapMeta,
            'Metadata should no longer be present after deleting a record'
        );
    }

    public function testCreateMultipleRecords()
    {
        $localId = 1;
        $remoteIds = ['foo', 'bar', 'baz'];
        $testee = new InMemoryMap();
        foreach ($remoteIds as $remoteId) {
            $created = $testee->createRecord($localId, $remoteId);
            $this->assertTrue($created);
        }
        $result = $testee->remoteId($localId);
        $this->assertSame($remoteIds[0], $result);
    }

    public function singleRemoteIdTestProvider()
    {
        yield 'one_to_one' => [
            [1 => 'foo'],
            1,
            'foo',
        ];
        yield 'one_to_many' => [
            [1 => ['foo', 'bar', 'baz']],
            1,
            'foo',
        ];
    }

    public function multipleRemoteIdTestProvider()
    {
        yield 'one_to_one' => [
            [1 => 'foo'],
            1,
            ['foo'],
        ];
        yield 'one_to_many' => [
            [1 => ['foo', 'bar', 'baz']],
            1,
            ['foo', 'bar', 'baz'],
        ];
    }
}
