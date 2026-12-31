<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use GuzzleHttp\Psr7\ServerRequest;
use Slothsoft\Farah\RequestStrategy\LookupPageStrategy;
use Slothsoft\Server\SnowGlobe\Terrain\Buildings;
use Slothsoft\Server\SnowGlobe\Terrain\GeoSn;
use Slothsoft\Server\SnowGlobe\Terrain\TileCompiler;
use Slothsoft\Server\SnowGlobe\Terrain\TileStore;
use Symfony\Component\Filesystem\Filesystem;

final class TerrainTest extends TestCase {

    public function testSourceGrid(): void {
        $source = new GeoSn(354, 5586);
        self::assertSame('lod2_33354_5586_2_sn.gml', $source->member('lod2'));
        self::assertStringEndsWith('/dop20rgb_33354_5586_2_sn_tiff.zip', $source->urls()['dop20rgb']);
        $this->expectException(InvalidArgumentException::class);
        new GeoSn(355, 5586);
    }

    public function testCropsPreserveAdjacentSamplesAndNorthFirstOrder(): void {
        $grid = str_repeat("\0", 2000 * 2000 * 2);
        $grid = substr_replace($grid, pack('v*', 9201, 9202), 249 * 2, 4);
        $grid = substr_replace($grid, pack('v*', 9203, -32768), 2 * (250 * 2000 - 1), 4);
        $left = TileCompiler::crop($grid, 0, 0);
        self::assertSame(125000, strlen($left));
        self::assertSame(pack('v', 9201), substr($left, 498, 2));
        self::assertSame(pack('v', 9202), substr(TileCompiler::crop($grid, 1, 0), 0, 2));
        self::assertSame(pack('v', 9203), substr(TileCompiler::crop($grid, 7, 0), -2));
        self::assertSame("\0\x80", substr(TileCompiler::crop($grid, 0, 1), 0, 2));
    }

    public function testBuildingCrossingBoundaryHasOneOwnerAndLocalUnityAxes(): void {
        $xml = <<<'XML'
            <b:Building xmlns:g="http://www.opengis.net/gml" xmlns:b="http://www.opengis.net/citygml/building/1.0" g:id="house">
                <g:lowerCorner>354249 5586000 950</g:lowerCorner>
                <g:upperCorner>354251 5586010 960</g:upperCorner>
                <b:RoofSurface>
                    <g:Polygon>
                        <g:posList>354249 5586000 960 354251 5586010 960 354251 5586000 960 354249 5586000 960</g:posList>
                    </g:Polygon>
                </b:RoofSurface>
                <b:WallSurface>
                    <g:Polygon>
                        <g:posList>354249 5586000 960 354251 5586000 960 354251 5586000 0 354249 5586000 960</g:posList>
                    </g:Polygon>
                </b:WallSurface>
            </b:Building>
            XML;
        $file = tempnam(sys_get_temp_dir(), 'geo');
        try {
            file_put_contents($file, $xml);
            $grid = str_repeat(pack('v', -32768), 2000 * 2000);
            $grid = substr_replace($grid, pack('v', 9501), (1999 * 2000 + 251) * 2, 2);
            $buildings = iterator_to_array(Buildings::read($file, 354000, 5586000, $grid));
            self::assertSame(['354250_5586000'], array_keys($buildings));
            $roof = $buildings['354250_5586000']['surfaces'][0];
            self::assertTrue($roof['roof']);
            self::assertTrue($buildings['354250_5586000']['adjustedWalls']);
            self::assertSame(950.1, $buildings['354250_5586000']['surfaces'][1]['rings'][0]['xyz'][7]);
            self::assertEquals([-1, 960, 0, 1, 960, 10, 1, 960, 0], $roof['rings'][0]['xyz']);
        } finally {
            unlink($file);
        }
    }

    public function testOnlyPublishedRevisionsAreVisibleAndOldLinksStayStable(): void {
        $fs = new Filesystem();
        $root = sys_get_temp_dir() . '/terrain-' . bin2hex(random_bytes(6));
        $store = new TileStore($root);
        $block = "$root/354_5586";
        $tile = '355500_5587000';
        try {
            $first = '0123456789abcdef';
            $second = '123456789abcdef0';
            $fs->dumpFile("$block/$first/$tile/height.bin", 'original');
            self::assertSame([], $store->catalog()['blocks']);
            self::assertNull($store->find($tile, 'height', ''));
            $fs->dumpFile("$block/$second/$tile/height.bin", 'update');
            $fs->dumpFile("$block/$second/block.json", json_encode(['revision' => $second]));
            $fs->dumpFile("$block/current", $second);
            self::assertSame($second, $store->catalog()['blocks'][0]['revision']);
            self::assertSame('original', file_get_contents((string) $store->find($tile, 'height', $first)));
            self::assertSame('update', file_get_contents((string) $store->find($tile, 'height', '')));
            self::assertNull($store->find($tile, 'buildings', ''));
        } finally {
            $fs->remove($root);
        }
    }

    /** @dataProvider invalidQueries */
    public function testFarahRejectsInvalidRequest(array $query): void {
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $response = (new LookupPageStrategy())->process($request->withQueryParams($query));
        self::assertSame(400, $response->getStatusCode());
    }

    public static function invalidQueries(): array {
        return [
            [['tile' => '355501_5587000', 'layer' => 'height']],
            [['tile' => '355500_5587000', 'layer' => '../current']],
            [['tile' => '../355500_5587000', 'layer' => 'height']],
            [['tile' => '355500_5587000', 'layer' => 'height', 'revision' => '..']],
            [['layer' => 'height']]
        ];
    }

    public function testFarahCatalog(): void {
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $response = (new LookupPageStrategy())->process($request);
        self::assertSame(200, $response->getStatusCode());
        $catalog = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('EPSG:25833', $catalog['crs']);
        self::assertSame(250, $catalog['tileSize']);
        self::assertSame(-32768, $catalog['height']['noData']);
        self::assertSame(['height', 'image', 'buildings'], $catalog['layers']);
        self::assertSame('GeoSN', $catalog['source']);
    }
}
