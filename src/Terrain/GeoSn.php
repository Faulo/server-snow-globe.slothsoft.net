<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use ZipArchive;

/** Public GeoSN batch download products, keyed by their archive name prefix. */
final class GeoSn {
    private const array PRODUCTS = [
        'dgm1' => 'JCcXyifaNdLDnxZ',
        'dop20rgb' => 'QQFLq6nkoSnqB5g',
        'lod2' => 'AyJqXpJAZJXomCb'
    ];

    public readonly string $key;

    public function __construct(public readonly int $eastKm, public readonly int $northKm) {
        if ($eastKm < 100 || $eastKm > 998 || $northKm < 1000 || $northKm > 9998 || $eastKm % 2 || $northKm % 2) {
            throw new InvalidArgumentException('Use even UTM33 kilometre coordinates for the southwest corner.');
        }
        $this->key = "{$eastKm}_$northKm";
    }

    /** Project a WGS84 point to the UTM zone used by all GeoSN downloads. */
    public static function project(float $latitude, float $longitude): array {
        if (! ($latitude >= 50 && $latitude <= 52 && $longitude >= 11 && $longitude <= 16)) {
            throw new InvalidArgumentException('Expected a point in Saxony.');
        }
        $process = new Process(['gdaltransform', '-s_srs', 'EPSG:4326', '-t_srs', 'EPSG:25833']);
        $process->setInput("$longitude $latitude\n")->mustRun();
        $point = sscanf($process->getOutput(), '%f %f');
        if (! isset($point[0], $point[1])) {
            throw new RuntimeException('Coordinate transformation failed.');
        }
        return [(int) floor($point[0]), (int) floor($point[1])];
    }

    public function member(string $product): string {
        $extension = $product === 'lod2' ? 'gml' : 'tif';
        return "{$product}_33{$this->key}_2_sn.$extension";
    }

    public function urls(): array {
        $urls = [];
        foreach (self::PRODUCTS as $product => $share) {
            $type = $product === 'lod2' ? 'citygml' : 'tiff';
            $urls[$product] = "https://geocloud.landesvermessung.sachsen.de/public.php/dav/files/$share/{$product}_33{$this->key}_2_sn_$type.zip";
        }
        return $urls;
    }

    public function fetch(string $directory, bool $refresh): array {
        $fs = new Filesystem();
        $fs->mkdir($directory);
        $files = [];
        foreach ($this->urls() as $product => $url) {
            $path = "$directory/$product.zip";
            if ($refresh || ! is_file($path)) {
                $part = $fs->tempnam($directory, 'download-');
                try {
                    $this->download($url, $part);
                    $this->validate($part, $product);
                    $fs->rename($part, $path, true);
                } finally {
                    $fs->remove($part);
                }
            } else {
                $this->validate($path, $product);
            }
            $files[$product] = $path;
        }
        return $files;
    }

    private function download(string $url, string $part): void {
        $out = fopen($part, 'wb');
        try {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_FILE => $out,
                CURLOPT_FAILONERROR => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_MAXFILESIZE => 512 * 1024 * 1024
            ]);
            if (! curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new RuntimeException("Cannot download $url. " . curl_error($curl));
            }
        } finally {
            fclose($out);
        }
    }

    private function validate(string $path, string $product): void {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Invalid ZIP $path. Retry with --refresh.");
        }
        $entry = $zip->statName($this->member($product));
        $zip->close();
        if (! $entry || $entry['size'] < 1 || $entry['size'] > 1073741824) {
            throw new RuntimeException("Unexpected GeoSN archive for $product.");
        }
    }
}
