<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use Closure;
use GdImage;
use InvalidArgumentException;
use Slothsoft\Farah\Exception\HttpStatusException;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

/** Aligned map photos. The 3D terrain queue is independent of this layer. */
final class PhotoStore {
    // WMS layer extents in EPSG:25833, rounded outwards. The Bavarian
    // service advertises its bounding box in 25832, transformed with GDAL.
    private const array SOURCES = [
        ['https://geodienste.sachsen.de/wms_geosn_dop-rgb/guest', 'sn_dop_020', 278000, 5560000, 506000, 5730000],
        ['https://geoservices.bayern.de/od/wms/dop/v1/dop20', 'by_dop20c', 43000, 5224000, 432000, 5622000]
    ];

    public function __construct(private readonly string $root, private readonly ?Closure $fetch = null) {}

    /** Align the orthophoto to the first and last sample centres in the native CRS. */
    public function ground(SplFileInfo $file): SplFileInfo {
        $header = file_get_contents((string) $file, false, null, 0, 20);
        $info = unpack('a4magic/Vepsg/Vwest/Vsouth', $header);
        $epsg = $info['epsg'];
        $horizon = $info['magic'] === 'SGL1';
        $size = $horizon ? unpack('V', $header, 16)[1] : 512;
        $pixels = $horizon ? 512 : 1024;
        if ((! $horizon && $info['magic'] !== 'SGH1') || ! in_array($epsg, [25832, 25833], true) || ! in_array($size, [512, 1536], true)) {
            throw new InvalidArgumentException('Invalid ground header.');
        }
        $west = $info['west'] + 0.5;
        $south = $info['south'] + 0.5;
        $folder = $horizon ? "horizon/$size" : 'ground';
        $path = "$this->root/$folder/$epsg/{$west}_$south.jpg";
        if (! is_file($path)) {
            [$endpoint, $layer] = self::SOURCES[$epsg === 25833 ? 0 : 1];
            $bounds = implode(',', [$west, $south, $west + $size, $south + $size]);
            $url = "$endpoint?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap&LAYERS=$layer&STYLES=&CRS=EPSG:$epsg"
                . "&FORMAT=image/png&TRANSPARENT=TRUE&WIDTH=$pixels&HEIGHT=$pixels&BBOX=$bounds";
            $photo = $this->load($url, $pixels);
            $this->save($photo, $path);
        }
        return new SplFileInfo($path);
    }

    public function get(string $tile, string $size): ?SplFileInfo {
        if (! in_array($size, ['100', '250', '500', '1000', '2000', '4000'], true)
            || ! preg_match('/^(0|-?[1-9]\d{0,9})_(0|-?[1-9]\d{0,9})$/D', $tile, $match)
            || (int) $match[1] % (int) $size || (int) $match[2] % (int) $size) {
            throw new InvalidArgumentException('Expected an aligned photo tile and supported size.');
        }
        $east = (int) $match[1];
        $north = (int) $match[2];
        $right = $east + (int) $size;
        $top = $north + (int) $size;
        $path = "$this->root/v2/$size/$east/$tile.jpg";
        if (is_file($path)) {
            return new SplFileInfo($path);
        }

        $photo = null;
        foreach (self::SOURCES as [$endpoint, $layer, $west, $south, $maxEast, $maxNorth]) {
            if ($right <= $west || $east >= $maxEast || $top <= $south || $north >= $maxNorth) {
                continue;
            }
            $url = "$endpoint?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap&LAYERS=$layer&STYLES=&CRS=EPSG:25833"
                . "&FORMAT=image/png&TRANSPARENT=TRUE&WIDTH=512&HEIGHT=512&BBOX=$east,$north,$right,$top";
            $image = $this->load($url);
            [$visible, $opaque] = self::coverage($image);
            if (! $visible) {
                continue;
            }
            if ($photo === null) {
                $photo = imagecreatetruecolor(512, 512);
                imagefill($photo, 0, 0, 0xffffff);
            }
            imagecopy($photo, $image, 0, 0, 0, 0, 512, 512);
            if ($opaque) {
                break;
            }
        }
        if ($photo === null) {
            return null;
        }
        $this->save($photo, $path);
        return new SplFileInfo($path);
    }

    private function save(GdImage $photo, string $path): void {
        ob_start();
        try {
            imagejpeg($photo, null, 88);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        (new Filesystem())->dumpFile($path, $bytes);
    }

    private function load(string $url, int $size = 512): GdImage {
        if ($this->fetch !== null) {
            $bytes = ($this->fetch)($url);
        } else {
            $context = stream_context_create(['http' => ['timeout' => 12, 'follow_location' => 0]]);
            $bytes = @file_get_contents($url, false, $context, 0, $size * $size * 8);
        }
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (! $info || $info[0] !== $size || $info[1] !== $size || $info[2] !== IMAGETYPE_PNG
            || ! ($image = @imagecreatefromstring($bytes))) {
            throw new HttpStatusException('Aerial photograph unavailable.', 502);
        }
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        return $image;
    }

    /** Use the WMS alpha mask, never the colour of the imagery, to detect gaps. */
    private static function coverage(GdImage $image): array {
        $visible = false;
        $opaque = true;
        for ($y = 0; $y < 512; $y ++) {
            for ($x = 0; $x < 512; $x ++) {
                $alpha = imagecolorat($image, $x, $y) >> 24;
                $visible = $visible || $alpha < 127;
                $opaque = $opaque && $alpha === 0;
                if ($visible && ! $opaque) {
                    return [true, false];
                }
            }
        }
        return [$visible, $opaque];
    }
}
