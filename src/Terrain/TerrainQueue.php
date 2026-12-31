<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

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
        $this->fs->mkdir($this->queue);
        $lock = fopen("$this->queue/submit.lock", 'c');
        try {
            if (! flock($lock, LOCK_EX)) {
                return 503;
            }
            $job = "$this->queue/$key.job";
            if (is_file($job) || is_file("$this->root/v1/$key/current")) {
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
            $configured = getenv('TERRAIN_MAX_BLOCKS');
            $limit = $configured === false ? 32 : (int) $configured;
            if ($pending >= 8 || $pending + count(glob("$this->root/v1/*/current")) >= $limit) {
                return 503;
            }
            $this->fs->dumpFile($job, json_encode(['block' => [$east, $north]], JSON_THROW_ON_ERROR));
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
