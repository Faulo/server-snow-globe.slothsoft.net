<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use InvalidArgumentException;
use SplFileInfo;

final class TileStore {
    public const int SIZE = 250;
    public const int BLOCK = 2000;
    public const int PIXELS = 512;
    private const array FILES = [
        'height' => 'height.bin',
        'image' => 'image.jpg',
        'buildings' => 'buildings.json'
    ];

    public function __construct(private readonly string $root) {}

    public function catalog(string $tile = ''): array {
        $blocks = [];
        $pattern = $tile === '' ? '*' : self::blockFor($tile);
        foreach (glob("$this->root/$pattern/current") as $pointer) {
            $revision = trim(file_get_contents($pointer));
            $blocks[] = json_decode(file_get_contents(dirname($pointer) . "/$revision/block.json"), true, flags: JSON_THROW_ON_ERROR);
        }
        return [
            'version' => 1,
            'crs' => 'EPSG:25833',
            'verticalCrs' => 'EPSG:7837',
            'tileSize' => self::SIZE,
            'layers' => array_keys(self::FILES),
            'height' => ['format' => 'int16-le', 'scale' => 0.1, 'noData' => -32768, 'width' => self::SIZE, 'rows' => 'north-to-south', 'samples' => 'cell-centres'],
            'image' => ['format' => 'jpeg', 'width' => self::PIXELS],
            'source' => 'GeoSN',
            'license' => 'https://www.govdata.de/dl-de/by-2-0',
            'changes' => 'Cropped, resampled and converted for SnowGlobe.',
            'blocks' => $blocks
        ];
    }

    public static function blockKm(int $metres): int {
        return intdiv($metres, self::BLOCK) * intdiv(self::BLOCK, 1000);
    }

    public static function blockFor(string $tile): string {
        if (! preg_match('/^([0-9]{6})_([0-9]{7})$/D', $tile, $match)
            || $match[1] % self::SIZE || $match[2] % self::SIZE) {
            throw new InvalidArgumentException('Expected an aligned east_north tile.');
        }
        $east = self::blockKm((int) $match[1]);
        $north = self::blockKm((int) $match[2]);
        return "{$east}_$north";
    }

    public function find(string $tile, string $layer, string $revision): ?SplFileInfo {
        if (! isset(self::FILES[$layer]) || ($revision !== '' && ! preg_match('/^[a-f0-9]{16}$/D', $revision))) {
            throw new InvalidArgumentException('Expected a valid layer and optional revision.');
        }
        $block = $this->root . '/' . self::blockFor($tile);
        if (! is_file("$block/current")) {
            return null;
        }
        if ($revision === '') {
            $revision = trim(file_get_contents("$block/current"));
        }
        $file = new SplFileInfo("$block/$revision/$tile/" . self::FILES[$layer]);
        return $file->isFile() ? $file : null;
    }
}
