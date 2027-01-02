<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class TerrainQueue {
    private readonly string $queue;
    private readonly Filesystem $fs;

    public function __construct(private readonly string $root) {
        $this->queue = "$root/queue";
        $this->fs = new Filesystem();
    }

    /** One job per missing block, shared by every tile and layer in it. */
    public function request(string $tile): int {
        $key = TileStore::blockFor($tile);
        [$east, $north] = array_map('intval', explode('_', $key));
        if ($east < 200 || $east > 580 || $north < 5500 || $north > 5800 || is_file("$this->root/v1/$key/current")) {
            return 404;
        }
        return $this->submit($key, ['block' => [$east, $north]], "$this->root/v1/$key/current", 'v1/*/current', 'TERRAIN_MAX_BLOCKS', 32);
    }

    public function ground(string $tile): int {
        if (! preg_match('/^(0|-?[1-9]\d{0,8})_(0|-?[1-9]\d{0,8})$/D', $tile, $match)
            || (int) $match[1] % 128 || (int) $match[2] % 128) {
            throw new InvalidArgumentException('Expected a ground lookup on the 128 m grid.');
        }
        $east = (int) $match[1];
        $north = (int) $match[2];
        if ($east < 43000 || $east > 506000 || $north < 5224000 || $north > 5730000) {
            return 404;
        }
        $file = "$this->root/ground/$tile.bin";
        if (is_file($file)) {
            return 200;
        }
        return $this->submit("ground-$tile", ['ground' => [$east, $north]], $file, 'ground/*.bin', 'TERRAIN_MAX_PATCHES', 512);
    }

    /**
     * Native 2 km source blocks intersecting the 4,608 m terrain window.
     *
     * @return array{int, ?string}
     */
    public function structures(string $tile, string $offset, bool $detailed = false): array {
        if (! preg_match('/^\d{1,9}_\d{1,9}$/D', $tile) || ! preg_match('/^(0|-?[12])_(0|-?[12])$/D', $offset, $match)) {
            throw new InvalidArgumentException('Invalid building block.');
        }
        $patch = $this->anchor($tile);
        if ($patch === null) {
            return [404, null];
        }
        $x = $patch['west'] + 256;
        $y = $patch['south'] + 256;
        $west = 2000 * (intdiv($x, 2000) + (int) $match[1]);
        $south = 2000 * (intdiv($y, 2000) + (int) $match[2]);
        if (abs($west + 1000 - $x) >= 3304 || abs($south + 1000 - $y) >= 3304) {
            throw new InvalidArgumentException('Outside terrain window.');
        }
        $block = [$patch['epsg'], $west, $south];
        $key = implode('_', $block);
        $directory = $detailed ? 'structures-mesh' : 'structures';
        if ($detailed) {
            $block[] = true;
        }
        $file = "$this->root/$directory/$key.bin";
        $status = is_file($file) ? 200 : $this->submit("$directory-$key", ['structures' => $block], $file, "$directory/*.bin", 'TERRAIN_MAX_STRUCTURES', 1024);
        return [$status, $file];
    }

    /**
     * Only allow the eight neighbours of each ring around a published patch.
     *
     * @return array{int, ?string}
     */
    public function horizon(string $tile, string $size, string $offset): array {
        if (! preg_match('/^\d{1,9}_\d{1,9}$/D', $tile) || ! in_array($size, ['512', '1536'], true)
            || ! preg_match('/^(-1|0|1)_(-1|0|1)$/D', $offset, $match) || $offset === '0_0') {
            throw new InvalidArgumentException('Invalid horizon tile.');
        }
        $patch = $this->anchor($tile);
        if ($patch === null) {
            return [404, null];
        }
        $span = (int) $size;
        $west = $patch['west'] + 256 - intdiv($span, 2) + $span * (int) $match[1];
        $south = $patch['south'] + 256 - intdiv($span, 2) + $span * (int) $match[2];
        $window = [$patch['epsg'], $west, $south, $span];
        $key = implode('_', $window);
        $file = "$this->root/horizon/$key.bin";
        $status = is_file($file) ? 200 : $this->submit("horizon-$key", ['horizon' => $window], $file, 'horizon/*.bin', 'TERRAIN_MAX_HORIZON', 4096);
        return [$status, $file];
    }

    /** @return array{epsg:int, west:int, south:int}|null */
    private function anchor(string $tile): ?array {
        $anchor = "$this->root/ground/$tile.bin";
        if (! is_file($anchor)) {
            return null;
        }
        $header = file_get_contents($anchor, false, null, 0, 16);
        $patch = $header !== false && strlen($header) === 16 ? unpack('a4magic/Vepsg/Vwest/Vsouth', $header) : false;
        if ($patch === false || $patch['magic'] !== 'SGH1') {
            throw new InvalidArgumentException('Invalid ground header.');
        }
        return ['epsg' => $patch['epsg'], 'west' => $patch['west'], 'south' => $patch['south']];
    }

    private function submit(string $key, array $request, string $output, string $pattern, string $setting, int $defaultLimit): int {
        $this->fs->mkdir($this->queue);
        $lock = fopen("$this->queue/submit.lock", 'c');
        try {
            if (! flock($lock, LOCK_EX)) {
                return 503;
            }
            $job = "$this->queue/$key.job";
            if (is_file($job) || is_file($output)) {
                return 202;
            }
            $failure = "$this->queue/$key.result";
            if (is_file($failure)) {
                $result = json_decode(file_get_contents($failure), true, flags: JSON_THROW_ON_ERROR);
                $missing = $result['error'] === 404;
                if (time() - filemtime($failure) < ($missing ? 86400 : 60)) {
                    return $missing ? 404 : 503;
                }
                $this->fs->remove($failure);
            }
            // Each block can use hundreds of MiB. Bound the work a public client can initiate.
            $pending = count(glob("$this->queue/*.job"));
            $configured = getenv($setting);
            $limit = $configured === false ? $defaultLimit : (int) $configured;
            if ($pending >= 8 || $pending + count(glob("$this->root/$pattern")) >= $limit) {
                return 503;
            }
            $this->fs->dumpFile($job, json_encode($request, JSON_THROW_ON_ERROR));
            return 202;
        } finally {
            fclose($lock);
        }
    }

    /** Explicit CLI imports may refresh a block or project a WGS84 point. */
    public function import(array $request): array {
        $key = "$this->queue/cli-" . bin2hex(random_bytes(12));
        $this->fs->dumpFile("$key.job", json_encode($request, JSON_THROW_ON_ERROR));
        $deadline = time() + 900;
        while (! is_file("$key.result")) {
            if (time() >= $deadline) {
                throw new RuntimeException('Timed out waiting for the GDAL worker. Check its logs.');
            }
            usleep(250000);
        }
        $result = json_decode(file_get_contents("$key.result"), true, flags: JSON_THROW_ON_ERROR);
        $this->fs->remove("$key.result");
        if (isset($result['error'])) {
            throw new RuntimeException("Terrain import failed ({$result['error']}). Check the GDAL worker logs.");
        }
        return $result;
    }
}
