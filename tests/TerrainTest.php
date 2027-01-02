<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use GuzzleHttp\Psr7\ServerRequest;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\RequestStrategy\LookupPageStrategy;
use Slothsoft\Server\SnowGlobe\Terrain\PhotoStore;
use Slothsoft\Server\SnowGlobe\Terrain\TerrainQueue;
use Slothsoft\Server\SnowGlobe\Terrain\TileStore;
use Symfony\Component\Filesystem\Filesystem;

final class TerrainTest extends TestCase {

    public function testStructuresResolveOneSharedNativeBlock(): void {
        $fs = new Filesystem();
        $original = ServerEnvironment::getDataDirectory();
        $root = sys_get_temp_dir() . '/structures-' . bin2hex(random_bytes(6));
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $get = static fn(string $offset, string $layer = 'structures') => (new LookupPageStrategy())->process($request->withQueryParams([
            'tile' => '245248_5336960',
            'layer' => $layer,
            'offset' => $offset
        ]));
        try {
            $fs->mkdir($root);
            ServerEnvironment::setDataDirectory($root);
            self::assertSame(404, $get('0_0')->getStatusCode());
            $fs->dumpFile("$root/terrain/ground/245248_5336960.bin", pack('a4VVV', 'SGH1', 25832, 691456, 5334272));
            self::assertSame(400, $get('../1_1')->getStatusCode());
            self::assertSame(400, $get('-2_0')->getStatusCode());
            self::assertSame(202, $get('0_0')->getStatusCode());
            $job = "$root/terrain/queue/structures-25832_690000_5334000.job";
            self::assertSame(['structures' => [25832, 690000, 5334000]], json_decode(file_get_contents($job), true));
            $bytes = pack('a4VVV', 'SGB1', 25832, 690000, 5334000);
            $fs->dumpFile("$root/terrain/structures/25832_690000_5334000.bin", $bytes);
            $response = $get('0_0');
            self::assertSame(200, $response->getStatusCode());
            self::assertStringStartsWith('application/octet-stream', $response->getHeaderLine('Content-Type'));
            self::assertSame($bytes, (string) $response->getBody());

            self::assertSame(202, $get('0_0', 'structures-mesh')->getStatusCode());
            $job = "$root/terrain/queue/structures-mesh-25832_690000_5334000.job";
            self::assertSame(['structures' => [25832, 690000, 5334000, true]], json_decode(file_get_contents($job), true));
            $mesh = pack('a4VVV', 'SGB2', 25832, 690000, 5334000);
            $fs->dumpFile("$root/terrain/structures-mesh/25832_690000_5334000.bin", $mesh);
            $response = $get('0_0', 'structures-mesh');
            self::assertSame(200, $response->getStatusCode());
            self::assertStringStartsWith('application/octet-stream', $response->getHeaderLine('Content-Type'));
            self::assertSame($mesh, (string) $response->getBody());
            self::assertSame($bytes, (string) $get('0_0')->getBody());
        } finally {
            ServerEnvironment::setDataDirectory($original);
            $fs->remove($root);
        }
    }

    public function testHorizonNeedsAnAnchorAndServesNativeNeighbour(): void {
        $fs = new Filesystem();
        $original = ServerEnvironment::getDataDirectory();
        $root = sys_get_temp_dir() . '/horizon-' . bin2hex(random_bytes(6));
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $get = static fn(string $offset, string $size) => (new LookupPageStrategy())->process($request->withQueryParams([
            'tile' => '245248_5336960',
            'layer' => 'horizon',
            'size' => $size,
            'offset' => $offset
        ]));
        try {
            $fs->mkdir($root);
            ServerEnvironment::setDataDirectory($root);
            self::assertSame(404, $get('1_0', '512')->getStatusCode());
            $fs->dumpFile("$root/terrain/ground/245248_5336960.bin", pack('a4VVV', 'SGH1', 25832, 691456, 5334272));
            self::assertSame(400, $get('0_0', '512')->getStatusCode());
            self::assertSame(400, $get('1_0', '9999')->getStatusCode());
            self::assertSame(400, $get('../1_1', '512')->getStatusCode());
            self::assertSame(202, $get('-1_1', '1536')->getStatusCode());
            $job = "$root/terrain/queue/horizon-25832_689408_5335296_1536.job";
            self::assertSame(['horizon' => [25832, 689408, 5335296, 1536]], json_decode(file_get_contents($job), true));
            $file = "$root/terrain/horizon/25832_689408_5335296_1536.bin";
            $bytes = pack('a4VVVV', 'SGL1', 25832, 689408, 5335296, 1536);
            $fs->dumpFile($file, $bytes);
            self::assertSame($bytes, (string) $get('-1_1', '1536')->getBody());
            $photos = new PhotoStore($root, static function (string $url): string {
                self::assertStringContainsString('BBOX=689408.5,5335296.5,690944.5,5336832.5', $url);
                ob_start();
                imagepng(imagecreatetruecolor(512, 512));
                return ob_get_clean();
            });
            self::assertSame(512, getimagesize((string) $photos->ground(new \SplFileInfo($file)))[0]);
        } finally {
            ServerEnvironment::setDataDirectory($original);
            $fs->remove($root);
        }
    }

    public function testGroundLookupQueuesOnceAndServesNativeSamples(): void {
        $fs = new Filesystem();
        $original = ServerEnvironment::getDataDirectory();
        $root = sys_get_temp_dir() . '/ground-' . bin2hex(random_bytes(6));
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $get = static fn(string $tile) => (new LookupPageStrategy())->process($request->withQueryParams([
            'tile' => $tile,
            'layer' => 'ground'
        ]));
        try {
            $fs->mkdir($root);
            ServerEnvironment::setDataDirectory($root);
            self::assertSame(400, $get('245249_5336960')->getStatusCode());
            self::assertSame(404, $get('0_0')->getStatusCode());
            $tile = '245248_5336960';
            $response = $get($tile);
            self::assertSame(202, $response->getStatusCode());
            self::assertSame('3', $response->getHeaderLine('Retry-After'));
            self::assertSame(202, $get($tile)->getStatusCode());
            $jobs = glob("$root/terrain/queue/*.job");
            self::assertCount(1, $jobs);
            self::assertSame(['ground' => [245248, 5336960]], json_decode(file_get_contents($jobs[0]), true));
            $bytes = pack('a4VVV', 'SGH1', 25832, 691456, 5334272);
            $file = "$root/terrain/ground/$tile.bin";
            $fs->dumpFile($file, $bytes);
            $ready = $get($tile);
            self::assertSame(200, $ready->getStatusCode());
            self::assertSame($bytes, (string) $ready->getBody());
            $photos = new PhotoStore($root, static function (string $url): string {
                self::assertStringContainsString('CRS=EPSG:25832', $url);
                self::assertStringContainsString('BBOX=691456.5,5334272.5,691968.5,5334784.5', $url);
                ob_start();
                imagepng(imagecreatetruecolor(1024, 1024));
                return ob_get_clean();
            });
            self::assertSame(1024, getimagesize((string) $photos->ground(new \SplFileInfo($file)))[0]);
        } finally {
            ServerEnvironment::setDataDirectory($original);
            $fs->remove($root);
        }
    }

    public function testOnlyOneJobIsQueuedForNeighbouringTiles(): void {
        $fs = new Filesystem();
        $root = sys_get_temp_dir() . '/terrain-' . bin2hex(random_bytes(6));
        $queue = new TerrainQueue($root);
        try {
            self::assertSame(404, $queue->request('100000_1000000'));
            self::assertSame(202, $queue->request('355500_5587000'));
            self::assertSame(202, $queue->request('354000_5586000'));
            $job = "$root/queue/354_5586.job";
            self::assertSame([$job], glob("$root/queue/*.job"));
            self::assertSame(['block' => [354, 5586]], json_decode(file_get_contents($job), true));

            $fs->remove($job);
            $failure = "$root/queue/354_5586.result";
            $fs->dumpFile($failure, '{"error":404}');
            self::assertSame(404, $queue->request('355500_5587000'));
            $fs->dumpFile($failure, '{"error":503}');
            self::assertSame(503, $queue->request('355500_5587000'));
            self::assertFileDoesNotExist($job);
            $fs->touch($failure, time() - 70);
            clearstatcache();
            self::assertSame(202, $queue->request('355500_5587000'));
            self::assertFileExists($job);
        } finally {
            $fs->remove($root);
        }
    }

    public function testQueueLimitsPendingImportsAndSkipsMissingTilesInPublishedBlocks(): void {
        $fs = new Filesystem();
        $root = sys_get_temp_dir() . '/terrain-' . bin2hex(random_bytes(6));
        $queue = new TerrainQueue($root);
        try {
            $fs->dumpFile("$root/v1/354_5586/current", '0123456789abcdef');
            self::assertSame(404, $queue->request('355500_5587000'));
            for ($i = 0; $i < 8; $i ++) {
                $fs->dumpFile("$root/queue/$i.job", '{}');
            }
            self::assertSame(503, $queue->request('352000_5588000'));
        } finally {
            $fs->remove($root);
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
            $unpublished = $store->catalog();
            self::assertSame([], $unpublished['blocks']);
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

    public function testFarahWaitsForPublicationAndNeverQueuesPinnedRequests(): void {
        $fs = new Filesystem();
        $original = ServerEnvironment::getDataDirectory();
        $root = sys_get_temp_dir() . '/terrain-' . bin2hex(random_bytes(6));
        $fs->mkdir($root);
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $get = static fn(array $query) => (new LookupPageStrategy())->process($request->withQueryParams($query));
        $tile = '355500_5587000';
        $revision = '0123456789abcdef';
        $block = "$root/terrain/v1/354_5586";
        $job = "$root/terrain/queue/354_5586.job";
        try {
            ServerEnvironment::setDataDirectory($root);
            $pinned = ['tile' => $tile, 'layer' => 'height', 'revision' => $revision];
            self::assertSame(404, $get($pinned)->getStatusCode());
            self::assertFileDoesNotExist($job);
            $response = $get(['tile' => $tile]);
            self::assertSame(202, $response->getStatusCode());
            self::assertSame('3', $response->getHeaderLine('Retry-After'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertFileExists($job);

            $fs->dumpFile("$block/$revision/$tile/height.bin", 'height');
            $fs->dumpFile("$block/$revision/block.json", json_encode(['revision' => $revision, 'tiles' => [['id' => $tile]]]));
            $fs->dumpFile("$block/current", $revision);
            $fs->remove($job);
            self::assertSame(200, $get(['tile' => $tile])->getStatusCode());
            self::assertSame(200, $get($pinned)->getStatusCode());
            self::assertSame(404, $get(['tile' => '355750_5587000'])->getStatusCode());
            self::assertFileDoesNotExist($job);
        } finally {
            ServerEnvironment::setDataDirectory($original);
            $fs->remove($root);
        }
    }

    #[DataProvider('invalidQueries')]
    public function testFarahRejectsInvalidRequest(array $query): void {
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $response = (new LookupPageStrategy())->process($request->withQueryParams($query));
        self::assertSame(400, $response->getStatusCode());
    }

    public static function invalidQueries(): array {
        return [
            [['tile' => '354000_5586000', 'layer' => 'photo', 'size' => '4000']],
            [['tile' => '354000_5586000', 'layer' => 'photo', 'size' => '1']],
            [['tile' => '../354000_5586000', 'layer' => 'photo', 'size' => '500']],
            [['tile' => '354000_5586000', 'layer' => 'photo', 'size' => '500', 'revision' => '0123456789abcdef']],
            [['tile' => '355501_5587000', 'layer' => 'height']],
            [['tile' => '355500_5587000', 'layer' => '../current']],
            [['tile' => '../355500_5587000', 'layer' => 'height']],
            [['tile' => '355500_5587000', 'layer' => 'height', 'revision' => '..']],
            [['layer' => 'height']]
        ];
    }

    public function testMapPhotosUseSeparateGridsAndRejectOutOfRangeTiles(): void {
        $fs = new Filesystem();
        $original = ServerEnvironment::getCacheDirectory();
        $root = sys_get_temp_dir() . '/photos-' . bin2hex(random_bytes(6));
        $request = new ServerRequest('GET', 'https://snow-globe.ddev.site/Terrain');
        $get = static fn(string $tile, string $size) => (new LookupPageStrategy())->process($request->withQueryParams([
            'tile' => $tile,
            'size' => $size,
            'layer' => 'photo'
        ]));
        try {
            $fs->mkdir($root);
            ServerEnvironment::setCacheDirectory($root);
            foreach (['100', '250', '500', '1000', '2000', '4000'] as $size) {
                $fs->dumpFile("$root/photos/v2/$size/352000/352000_5584000.jpg", "cached-$size");
                $response = $get('352000_5584000', $size);
                self::assertSame(200, $response->getStatusCode());
                self::assertSame("cached-$size", (string) $response->getBody());
            }
            self::assertSame(404, $get('100000_1000000', '4000')->getStatusCode());
        } finally {
            ServerEnvironment::setCacheDirectory($original);
            $fs->remove($root);
        }
    }

    public function testBorderPhotoCombinesBothProvidersAndCachesTheResult(): void {
        $root = sys_get_temp_dir() . '/photos-' . bin2hex(random_bytes(6));
        $urls = [];
        $store = new PhotoStore($root, static function (string $url) use (&$urls): string {
            $urls[] = $url;
            $image = imagecreatetruecolor(512, 512);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, 0x7f000000);
            if (str_contains($url, 'LAYERS=sn_dop_020')) {
                imagefilledrectangle($image, 0, 0, 255, 511, 0xff0000);
            } else {
                imagefilledrectangle($image, 256, 0, 511, 511, 0x0000ff);
            }
            ob_start();
            imagepng($image);
            return ob_get_clean();
        });
        try {
            $file = $store->get('288000_5576000', '4000');
            $photo = imagecreatefromjpeg((string) $file);
            self::assertGreaterThan(240, imagecolorat($photo, 100, 256) >> 16);
            self::assertGreaterThan(240, imagecolorat($photo, 400, 256) & 255);
            self::assertSame((string) $file, (string) $store->get('288000_5576000', '4000'));
            self::assertCount(2, $urls);
            self::assertStringContainsString('LAYERS=sn_dop_020', $urls[0]);
            self::assertStringContainsString('LAYERS=by_dop20c', $urls[1]);
            foreach ($urls as $url) {
                self::assertStringContainsString('CRS=EPSG:25833', $url);
                self::assertStringContainsString('BBOX=288000,5576000,292000,5580000', $url);
            }
        } finally {
            (new Filesystem())->remove($root);
        }
    }

    public function testTransparentPhotosAndOutsideTilesHaveNoCoverage(): void {
        $urls = [];
        $store = new PhotoStore(sys_get_temp_dir() . '/photos-' . bin2hex(random_bytes(6)), static function (string $url) use (&$urls): string {
            $urls[] = $url;
            $image = imagecreatetruecolor(512, 512);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, 0x7fffffff);
            ob_start();
            imagepng($image);
            return ob_get_clean();
        });
        self::assertNull($store->get('-100_5587000', '100'));
        self::assertNull($store->get('0_0', '250'));
        self::assertNull($store->get('80500_5552250', '250'));
        self::assertNull($store->get('411500_5656000', '250'));
        self::assertCount(2, $urls);
        self::assertStringContainsString('LAYERS=by_dop20c', $urls[0]);
        self::assertStringContainsString('LAYERS=sn_dop_020', $urls[1]);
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
