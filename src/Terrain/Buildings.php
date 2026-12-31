<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use DOMElement;
use RuntimeException;
use XMLReader;

/** Keep complete buildings together, including parts and courtyard rings. */
final class Buildings {
    private const string GML = 'http://www.opengis.net/gml';
    private const string BUILDING = 'http://www.opengis.net/citygml/building/1.0';

    public static function read(string $path, int $west, int $south, string $grid): iterable {
        $reader = new XMLReader();
        if (! $reader->open($path, null, LIBXML_NONET)) {
            throw new RuntimeException("Cannot read $path.");
        }
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Building' || $reader->namespaceURI !== self::BUILDING) {
                    continue;
                }
                $building = $reader->expand();
                $id = $building->getAttributeNS(self::GML, 'id');
                $min = self::coordinates($building->getElementsByTagNameNS(self::GML, 'lowerCorner')->item(0));
                $max = self::coordinates($building->getElementsByTagNameNS(self::GML, 'upperCorner')->item(0));
                $east = self::owner(($min[0] + $max[0]) / 2, $west);
                $north = self::owner(($min[1] + $max[1]) / 2, $south);
                $surfaces = [];
                $adjusted = false;
                foreach (['RoofSurface', 'WallSurface'] as $type) {
                    foreach ($building->getElementsByTagNameNS(self::BUILDING, $type) as $surface) {
                        foreach ($surface->getElementsByTagNameNS(self::GML, 'Polygon') as $polygon) {
                            $rings = [];
                            foreach ($polygon->getElementsByTagNameNS(self::GML, 'posList') as $list) {
                                $points = self::coordinates($list);
                                if (count($points) < 12 || array_slice($points, 0, 3) !== array_slice($points, -3)) {
                                    throw new RuntimeException("Invalid polygon on $id.");
                                }
                                $vertices = [];
                                for ($i = 0; $i < count($points) - 3; $i += 3) {
                                    // Local Unity axes in metres. Only the horizontal origin is shifted.
                                    $vertices[] = round($points[$i] - $east, 3);
                                    $height = $points[$i + 2];
                                    // GeoSN sometimes supplies wall bases at sea level, even on summits.
                                    if ($type === 'WallSurface' && $height === 0.0) {
                                        $col = (int) floor($points[$i] - $west);
                                        $row = TileStore::BLOCK - 1 - (int) floor($points[$i + 1] - $south);
                                        $height = self::groundHeight($grid, $col, $row);
                                        $adjusted = true;
                                        if ($height === null) {
                                            // Leave out a wall we cannot anchor within the source block.
                                            continue 3;
                                        }
                                    }
                                    $vertices[] = $height;
                                    $vertices[] = round($points[$i + 1] - $north, 3);
                                }
                                $rings[] = ['xyz' => $vertices];
                            }
                            if ($rings) {
                                $surfaces[] = ['roof' => $type === 'RoofSurface', 'rings' => $rings];
                            }
                        }
                    }
                }
                if ($surfaces) {
                    yield "{$east}_$north" => ['id' => $id, 'adjustedWalls' => $adjusted, 'surfaces' => $surfaces];
                }
            }
        } finally {
            $reader->close();
        }
    }

    private static function groundHeight(string $grid, int $col, int $row): ?float {
        if ($col < 0 || $row < 0 || $col >= TileStore::BLOCK || $row >= TileStore::BLOCK) {
            return null;
        }
        $value = unpack('v', $grid, 2 * ($row * TileStore::BLOCK + $col))[1];
        if ($value === 32768) {
            return null;
        }
        return ($value > 32768 ? $value - 65536 : $value) / 10;
    }

    private static function owner(float $centre, int $start): int {
        $tile = (int) floor($centre / TileStore::SIZE) * TileStore::SIZE;
        return max($start, min($tile, $start + TileStore::BLOCK - TileStore::SIZE));
    }

    private static function coordinates(?DOMElement $node): array {
        $values = preg_split('/\s+/', trim($node?->textContent ?? ''));
        if (count($values) % 3 !== 0 || count(array_filter($values, 'is_numeric')) !== count($values)) {
            throw new RuntimeException('Expected CityGML coordinate triples.');
        }
        return array_map('floatval', $values);
    }
}
