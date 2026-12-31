# SnowGlobe terrain server

The Farah asset `farah://slothsoft@snow-globe.slothsoft.net/api/terrain` serves prepared terrain for SnowGlobe. A PHP CLI command downloads [GeoSN batch products](https://www.geodaten.sachsen.de/batch-download-4719.html) for a 2 km square in Saxony. GDAL processes the rasters once per block. Web requests only read local files. No database or Unity installation is needed for terrain.

## Local development

Run these commands from the server checkout. DDEV installs `gdal-bin` in the web image. Use `ddev restart` if an existing container predates that change.

```sh
ddev start
ddev composer install
ddev exec php bin/terrain.php 354 5586
ddev exec php bin/terrain.php --at 50.429 12.954
ddev exec php vendor/bin/phpunit
```

Open the [terrain explorer](https://snow-globe.ddev.site/) or the [JSON catalogue](https://snow-globe.ddev.site/Terrain). The first example prepares Oberwiesenthal. The second prepares the neighbouring Fichtelberg block and prints the tile containing the summit coordinate. Together they used about 415 MiB of ZIP downloads and 24 MiB for one set of prepared tiles in the first local run.

The numeric arguments are the southwest corner in even UTM 33N kilometres. With `--at`, pass WGS84 latitude followed by longitude. Coverage depends on all three source archives being available for the block. The command keeps downloads in `cache/geosn`. Add `--refresh` at the end to fetch fresh copies. Runs for the same block serialize on a file lock.

## HTTP contract for version 1

`GET /Terrain` returns the grid, layer formats, credit, licence and current blocks. Each block lists its source URLs, revision and available tiles. Tile IDs contain the southwest easting and northing in metres, separated by an underscore. Both coordinates are multiples of 250 in ETRS89 / UTM 33N (EPSG:25833). Heights use DHHN2016 (EPSG:7837).

Request each layer with `GET /Terrain?tile=355500_5587000&layer=image`. Append `&revision=<16 lower-case hex digits>` from the block to keep the three files consistent across imports. Omitting it selects the current revision. Malformed coordinates, layers or revisions return 400. Unavailable tiles and revisions return 404.

| Layer | Representation |
| --- | --- |
| [height](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=height) | DGM1, 250 × 250 signed little-endian 16-bit integers, 125,000 bytes. Multiply by 0.1 for metres. Skip −32768. Rows start in the north and run west to east. Sample centres are 0.5 m inside each edge. |
| [image](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=image) | DOP20 RGB, 20 cm source pixels averaged across the block before cutting north-up 512 × 512 JPEGs. Each output pixel covers about 49 cm. |
| [buildings](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=buildings) | LoD2 CityGML roof and wall polygons converted to JSON. Each building has an ID, an adjustedWalls flag and surfaces. Each surface has a roof flag and rings. Each ring contains a flat xyz array, closed implicitly. |

The first sample of a tile is at local (0.5, height, 249.5) in metres. X increases east, Y is absolute elevation and Z increases north. Connect neighbouring columns across the seam. Missing samples leave holes. A tile with no elevation or buildings is omitted.

Buildings belong to the tile containing the centre of their bounding box, clamped to the source block. Vertices can extend outside the owner tile. Keep neighbouring tiles loaded to see buildings that cross an edge. Some source walls descend to 0 m on high ground. For those vertices the importer uses the DGM1 cell underneath, omitting a wall polygon when that cell is unavailable. The building is marked `adjustedWalls`. Roofs are unchanged. The feed carries geometry only, without façade images or addresses.

## Storage and publication

Each block lives at `data/terrain/v1/<block>/<revision>/` with a `block.json` and one directory per tile. The revision is derived from the source ZIP hashes and compiler version. Bump the compiler version when changing output. The importer builds in a staging directory and replaces the block's `current` pointer after the revision is complete. Older revisions stay readable while retained on disk.

Both `cache/` and `data/` are ignored by Git. The web deployment needs the prepared revision directories and their matching `current` files in persistent storage. Transfer the revisions before the pointers. The web server can serve these files without the source ZIPs, GDAL or the CLI. A code-only deploy starts with an empty catalogue if there is no prepared data.

## Attribution

GeoSN, [dl-de/by-2-0](https://www.govdata.de/dl-de/by-2-0). SnowGlobe crops, resamples, converts and adjusts the data as described above. Keep the credit, licence and notice of modifications with published map data and in client credits. See [GeoSN usage terms](https://www.geodaten.sachsen.de/rechtsgrundlagen-und-nutzungsbedingungen-4509.html).
