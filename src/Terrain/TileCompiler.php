<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class TileCompiler {

    public function __construct(private readonly string $cache, private readonly string $data) {}

    public function compile(GeoSn $source, bool $refresh = false): array {
        $fs = new Filesystem();
        $raw = "$this->cache/geosn/$source->key";
        $block = "$this->data/terrain/v1/$source->key";
        $fs->mkdir([$raw, $block]);
        $lock = fopen("$block/import.lock", 'c');
        if (! flock($lock, LOCK_EX)) {
            throw new RuntimeException("Cannot lock $block.");
        }
        $tmp = "$block/.staging";
        try {
            $files = $source->fetch($raw, $refresh);
            $hashes = array_map(static fn(string $path): string => hash_file('sha256', $path), $files);
            $revision = substr(hash('sha256', 'v1.1:' . implode(':', $hashes)), 0, 16);
            $directory = "$block/$revision";
            if (! is_file("$directory/block.json")) {
                $fs->remove($tmp);
                $fs->mkdir($tmp);
                $details = [
                    'block' => $source->key,
                    'revision' => $revision,
                    'sources' => $source->urls(),
                    'tiles' => $this->build($source, $files, $tmp)
                ];
                $fs->dumpFile("$tmp/block.json", json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                $fs->rename($tmp, $directory);
            }
            $fs->dumpFile("$block/current", $revision);
            return json_decode(file_get_contents("$directory/block.json"), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $fs->remove($tmp);
            fclose($lock);
        }
    }

    private function build(GeoSn $source, array $files, string $tmp): array {
        $west = $source->eastKm * 1000;
        $south = $source->northKm * 1000;
        $count = intdiv(TileStore::BLOCK, TileStore::SIZE);
        $width = (string) ($count * TileStore::PIXELS);
        $dem = "/vsizip/{$files['dgm1']}/" . $source->member('dgm1');
        $dop = "/vsizip/{$files['dop20rgb']}/" . $source->member('dop20rgb');

        $this->checkGrid($dem, $west, $south, 1.0, 1);
        $this->checkGrid($dop, $west, $south, 0.2, 3);

        // Resample the entire source once so adjacent crops share a single pixel grid.
        $this->translate($dem, "$tmp/grid.raw", ['-of', 'ENVI', '-ot', 'Int16', '-scale', '0', '1000', '0', '10000', '-a_nodata', '-32768']);
        $grid = file_get_contents("$tmp/grid.raw");
        if (strlen($grid) !== TileStore::BLOCK ** 2 * 2 || ! str_contains(file_get_contents("$tmp/grid.hdr"), 'byte order = 0')) {
            throw new RuntimeException('Expected a 2000 x 2000 little-endian height field.');
        }
        $this->translate($dop, "$tmp/photo.png", ['-of', 'PNG', '-co', 'ZLEVEL=1', '-outsize', $width, $width, '-r', 'average']);
        $photo = imagecreatefrompng("$tmp/photo.png");
        $image = imagecreatetruecolor(TileStore::PIXELS, TileStore::PIXELS);

        $buildings = [];
        $path = "zip://{$files['lod2']}#" . $source->member('lod2');
        foreach (Buildings::read($path, $west, $south, $grid) as $tile => $building) {
            $buildings[$tile][] = $building;
        }

        $fs = new Filesystem();
        $tiles = [];
        for ($row = 0; $row < $count; $row ++) {
            for ($col = 0; $col < $count; $col ++) {
                $east = $west + $col * TileStore::SIZE;
                $north = $south + ($count - $row - 1) * TileStore::SIZE;
                $id = "{$east}_$north";
                $bytes = self::crop($grid, $col, $row);
                $missing = 0;
                foreach (unpack('v*', $bytes) as $value) {
                    if ($value === 32768) {
                        $missing ++;
                    }
                }
                $objects = $buildings[$id] ?? [];
                if ($missing === TileStore::SIZE ** 2 && ! $objects) {
                    continue;
                }

                $dir = "$tmp/$id";
                $fs->mkdir($dir);
                $fs->dumpFile("$dir/height.bin", $bytes);
                imagecopy($image, $photo, 0, 0, $col * TileStore::PIXELS, $row * TileStore::PIXELS, TileStore::PIXELS, TileStore::PIXELS);
                if (! imagejpeg($image, "$dir/image.jpg", 87)) {
                    throw new RuntimeException("Cannot encode $id.");
                }
                $fs->dumpFile("$dir/buildings.json", json_encode(['buildings' => $objects], JSON_THROW_ON_ERROR));
                $tiles[] = [
                    'id' => $id,
                    'east' => $east,
                    'north' => $north,
                    'noDataCount' => $missing,
                    'buildingCount' => count($objects)
                ];
            }
        }
        $fs->remove(glob("$tmp/grid.*"));
        $fs->remove(glob("$tmp/photo.*"));
        return $tiles;
    }

    private function checkGrid(string $path, int $west, int $south, float $step, int $bands): void {
        $info = (new Process(['gdalinfo', '-json', $path]))->mustRun()->getOutput();
        $metadata = json_decode($info, true, flags: JSON_THROW_ON_ERROR);
        $width = (int) (TileStore::BLOCK / $step);
        if ($metadata['size'] !== [$width, $width] || count($metadata['bands']) !== $bands
            || $metadata['geoTransform'] != [$west, $step, 0, $south + TileStore::BLOCK, 0, -$step]) {
            throw new RuntimeException("Unexpected source grid for $path.");
        }
    }

    private function translate(string $input, string $output, array $options): void {
        $process = new Process(['gdal_translate', '-q', ...$options, $input, $output]);
        $process->setTimeout(180)->mustRun();
    }

    public static function crop(string $grid, int $column, int $row): string {
        $bytes = '';
        for ($i = 0; $i < TileStore::SIZE; $i ++) {
            $offset = ($row * TileStore::SIZE + $i) * TileStore::BLOCK + $column * TileStore::SIZE;
            $bytes .= substr($grid, 2 * $offset, 2 * TileStore::SIZE);
        }
        return $bytes;
    }
}
