<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

final readonly class BugStore {

    private const MAX_BYTES = 4194304;

    public function __construct(private string $root) {}

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>
     */
    public function save(array $metadata, UploadedFileInterface $upload): array {
        if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() > self::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid upload or report too large.');
        }
        $bytes = $upload->getStream()->read(self::MAX_BYTES + 1);
        $size = @getimagesizefromstring($bytes);
        if (strlen($bytes) > self::MAX_BYTES || !$size || $size[2] !== IMAGETYPE_JPEG || $size[0] * $size[1] > 10000000) {
            throw new InvalidArgumentException('Expected a JPEG screenshot of at most 10 megapixels.');
        }
        $fs = new Filesystem();
        $fs->mkdir($this->root);
        // Publish only pixels decoded by GD. Discard client filenames, EXIF and trailing bytes.
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            throw new InvalidArgumentException('Invalid JPEG data.');
        }
        $id = bin2hex(random_bytes(16));
        $report = [
            'id' => $id,
            'createdAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
            'width' => $size[0],
            'height' => $size[1],
            'metadata' => $metadata
        ];
        $path = "$this->root/$id";
        try {
            if (!imagejpeg($image, "$path.jpg", 92) || !filesize("$path.jpg")) {
                throw new RuntimeException('Failed to store screenshot.');
            }
            // The atomic JSON write makes the pair visible together.
            $fs->dumpFile("$path.json", json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $exception) {
            $fs->remove("$path.jpg");
            throw $exception;
        }
        return $report;
    }

    /** @return list<array<string, mixed>> */
    public function reports(): array {
        $reports = [];
        foreach (glob("$this->root/*.json") ?: [] as $path) {
            if (!is_file(substr($path, 0, -5) . '.jpg')) {
                continue;
            }
            $json = file_get_contents($path);
            if ($json !== false) {
                $reports[] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        usort($reports, static fn(array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));
        return $reports;
    }

    public function screenshot(string $id): ?SplFileInfo {
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
            throw new InvalidArgumentException('Invalid screenshot ID.');
        }
        $path = "$this->root/$id";
        return is_file("$path.json") && is_file("$path.jpg") ? new SplFileInfo("$path.jpg") : null;
    }
}
