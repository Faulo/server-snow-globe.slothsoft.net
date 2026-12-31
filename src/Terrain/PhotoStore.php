<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use InvalidArgumentException;
use Slothsoft\Farah\Exception\HttpStatusException;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

/** Fixed GeoSN image grids for the map. Never queue a full terrain import here. */
final class PhotoStore {
    private const string WMS = 'https://geodienste.sachsen.de/wms_geosn_dop-rgb/guest?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap&LAYERS=sn_dop_020&STYLES=&CRS=EPSG:25833&FORMAT=image/jpeg&WIDTH=512&HEIGHT=512';

    public function __construct(private readonly string $root) {}

    public function get(string $tile, string $size): ?SplFileInfo {
        if (! in_array($size, ['100', '250', '500', '1000', '2000', '4000'], true)
            || ! preg_match('/^([1-9]\d{5})_([1-9]\d{6})$/D', $tile, $match)
            || $match[1] % $size || $match[2] % $size) {
            throw new InvalidArgumentException('Expected an aligned photo tile and supported size.');
        }
        $east = (int) $match[1];
        $north = (int) $match[2];
        $right = $east + (int) $size;
        $top = $north + (int) $size;
        // EPSG:25833 extent advertised by the sn_dop_020 layer.
        if ($right <= 278000 || $east >= 506000 || $top <= 5560000 || $north >= 5730000) {
            return null;
        }
        $path = "$this->root/$size/$east/$tile.jpg";
        if (! is_file($path)) {
            $context = stream_context_create(['http' => ['timeout' => 15, 'follow_location' => 0]]);
            $image = @file_get_contents(self::WMS . "&BBOX=$east,$north,$right,$top", false, $context, 0, 1048576);
            $info = $image === false ? false : @getimagesizefromstring($image);
            if (! $info || $info[0] !== 512 || $info[1] !== 512 || $info[2] !== IMAGETYPE_JPEG || ! str_ends_with($image, "\xff\xd9")) {
                throw new HttpStatusException('Aerial photograph unavailable.', 502);
            }
            (new Filesystem())->dumpFile($path, $image);
        }
        return new SplFileInfo($path);
    }
}
