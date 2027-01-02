# SnowGlobe terrain server

Farah serves terrain through `farah://slothsoft@snow-globe.slothsoft.net/api/terrain`. On a cache miss it queues the surrounding 2 km square for a Python worker in the OSGeo GDAL container. The worker downloads [GeoSN batch products](https://www.geodaten.sachsen.de/batch-download-4719.html) for Saxony and publishes the prepared tiles on the shared filesystem. The PHP image needs no GDAL installation. No database or network port is needed for the worker.

## Public screenshot reports

Reports are public, including map coordinates, everything visible in the screenshot and the attached Unity diagnostics. Messages and stack traces can contain paths and URLs. Keep secrets and personal information out of logs. Treat client fields as unverified.

| Route | Contract |
| --- | --- |
| `POST /ReportBug` | Multipart form with a JPEG file named `screenshot` and a JSON string named `metadata`. Success returns HTTP 204 with an empty body. |
| [GET /ReportBug](https://snow-globe.ddev.site/ReportBug) | An empty request returns HTTP 204 and creates no report. |
| [GET /Bugs](https://snow-globe.ddev.site/Bugs) | JSON array, newest first. Each record has `id`, UTC `createdAt`, absolute `screenshotUrl`, pixel `width` and `height`, and `metadata`. |
| `GET /BugScreenshot?id=<id>` | The report's JPEG. IDs are 32 lowercase hexadecimal characters. Unknown IDs return 404. |

Farah assets are `api/report-bug`, `api/bugs` and `api/bug-screenshot`. The index generates links with `Kernel::createPublicAssetUrl` using the sitemap's public origin. The checked-in sitemap names the production domain. When testing local records, open the asset path and query on the DDEV host or use the local `/BugScreenshot?id=<id>` route.

```sh
curl -F 'metadata={"version":"0.1.0","branch":"develop","build":30,"mode":"Following"}' \
  -F 'screenshot=@screen.jpg;type=image/jpeg' https://snow-globe.ddev.site/ReportBug
```

The [Farah schema asset](https://snow-globe.ddev.site/slothsoft@snow-globe.slothsoft.net/bug-metadata-schema) defines the accepted fields. Opis JSON Schema validates the entire metadata object. Unknown properties or invalid values reject the whole report with HTTP 400 before anything is stored. Required fields are `version`, `branch` (main or develop) and `build` (nonnegative integer, zero for local runs).

Multipart sends the JPEG as binary. A single JSON field preserves the types of numbers and booleans. When adding metadata, deploy the updated schema before shipping the client that sends the new fields.

Map east and north are EPSG:25833 metres. Speed and velocity components use m/s, spin uses rad/s, and the camera span and elevation use metres. While waiting for ground, the displayed speed and spin are zero. The velocity components and saved spin describe the motion to resume. The anchor, next tile, terrain state and counts distinguish streaming delays from missing coverage.

The optional `metadata.logs` array appears directly in the public index, oldest retained entry first. Each entry contains an ISO 8601 `timestamp`, a `type` of `warning`, `error` or `exception`, a `message` and an optional `stackTrace`. The Unity client keeps the latest 512 KiB. Reports from clients without logs remain valid.

The server accepts up to 1 MiB for the logs array, measured as compact UTF-8 JSON with unescaped Unicode and slashes. The complete metadata field has another 4 KiB of headroom. Invalid or oversized reports return HTTP 400. The JPEG limit is 4 MiB and 10 megapixels. GD decodes and re-encodes each image. The server chooses file names and publishes the JSON record last. Storage failures return HTTP 503. Retention and disk quotas belong to operations. To retire a report, remove its `data/bugs/<id>.json` first and its matching `.jpg` second.

Set `slothsoft.snow-globe.bugs.directory` in [assets/config.yaml](assets/config.yaml) to a subdirectory of the Farah data directory. It defaults to `bugs`. Farah injects this setting into all three report builders. A change points the endpoints at the new directory. Existing files stay in the old directory until moved.

Before enabling reports on the existing production volume, provision the configured directory once as root in the frontend container. The example uses the default. DDEV creates it on first upload.

```sh
install -d -o www-data -g www-data -m 0755 /var/www/data/bugs
```

## Local development

Run these commands from the server checkout. Use `ddev restart` if DDEV was already running when the Compose file changed.

```sh
ddev start
ddev composer install
ddev exec php vendor/bin/phpunit
ddev exec -s gdal python3 -B -m unittest discover -s tests
```

Open the [terrain explorer](https://snow-globe.ddev.site/), enter `354500_5588250` for Fichtelberg or `355250_5587000` for Oberwiesenthal and select **Load tile**. The Unity Editor preview uses the same service. The first request can take several minutes. Inspect progress with `ddev logs -s gdal`.

The explorer's `index` fragment in [the manifest](assets/manifest.xml) renders [the page template](assets/xsl/index.xsl) and links [the stylesheet](assets/css/style.css) and [the deferred viewer script](assets/js/viewer.js). Farah serves them as module assets at `/css/style` and `/js/viewer` within `farah://slothsoft@snow-globe.slothsoft.net`. The [sitemap](assets/sitemap.xml) only routes `/` and `/Terrain`.

The CLI can also prepare an area and wait for the worker.

```sh
ddev exec php bin/terrain.php 354 5586
ddev exec php bin/terrain.php --at 50.429 12.954
```

The numeric arguments are the southwest corner in even UTM 33N kilometres. With `--at`, pass WGS84 latitude followed by longitude. Coverage depends on all three source archives being available for the block. DDEV reuses downloads from `cache/geosn`. Add `--refresh` at the end to fetch fresh copies. The two example blocks used about 415 MiB of ZIP downloads and 24 MiB for one set of prepared tiles.

## Native terrain for the game

### Building meshes

On a cache miss the GDAL worker fetches Bavarian CityGML in ordered 8 MiB sections, with up to three concurrent requests. This uses Python 3.14's bounded executor buffer. Require a consistent strong ETag and exact byte ranges before parsing the temporary file. Smaller files and servers without a strong ETag or range support use a single download. Saxony keeps its ZIP path. Only the compact binary remains in the Bavarian cache.

Request [structures-mesh](https://snow-globe.ddev.site/Terrain?layer=structures-mesh&tile=355456_5587072&offset=0_0) with the same ground anchor and block offsets as structures. This layer has its own queue keys and cache under `data/terrain/structures-mesh`. GDAL's OGR constrained Delaunay triangulation runs in the existing worker. Each solid uses one 6.25 cm grid aligned with a footprint edge. Collapsed edges are removed across all faces. A failed solid retries with native points. Skip parts that still fail the closed-shell check. Include closure surfaces between Saxon building parts. No imagery, addresses or authored UVs are transferred.

SGB2 starts with the SGB1 header layout and magic `SGB2`. Read little-endian records to EOF. Each part starts with a UInt32 CRC32 of the building ID for visual variation, then UInt16 function code, point count and face count. Points are Float32 triples of block-local east, block-local north and absolute elevation in metres. Each face has a byte kind (0 ground, 1 wall, 2 roof), a UInt16 triangle count and three UInt16 zero-based point indices per triangle. Winding is outward after swapping north and elevation for Unity. An empty block contains just the header.

### Building boxes

[Structures at Oberwiesenthal](https://snow-globe.ddev.site/Terrain?layer=structures&tile=355456_5587072&offset=0_0) use a published ground lookup. The signed offset counts 2 km CityGML blocks east and north from the block containing the patch centre. Only blocks intersecting the 4,608 m window are accepted. HTTP 202 queues preparation. Each provider uses its native grid. A header alone denotes an empty block.

The SGB1 binary starts with ASCII SGB1 and three little-endian Int32 values (EPSG, west and south in metres). Each 32-byte box contains seven Float32 values (local east, local north, absolute bottom and top elevations, width, depth in metres and the width axis angle in radians from east towards north), then the Int32 ALKIS building function without the 31001 prefix. Unknown use is 9998. Each building part follows its longest footprint edge. Bridges and other non-building structures are excluded. Ground heights of zero fall back to DGM1. The legacy buildings layer is unchanged.

Cache files live under `data/terrain/structures`. TERRAIN_MAX_STRUCTURES defaults to 1024 blocks. Source data comes from [GeoSN](https://www.geodaten.sachsen.de/downloadbereich-digitale-3d-stadtmodelle-4875.html) and the [Bavarian LoD2 catalogue](https://geodaten.bayern.de/opengeodata/OpenDataDetail.html?pn=lod2) under the same attribution terms as the maps.

### Ground lookup

Try [Oberwiesenthal](https://snow-globe.ddev.site/Terrain?layer=ground&tile=355456_5587072) or [Munich](https://snow-globe.ddev.site/Terrain?layer=ground&tile=245248_5336960). Round the map selection in EPSG:25833 to a multiple of 128 m on each axis. This lookup uses the 202 and Retry-After protocol below. The worker chooses GeoSN or [Bavarian DGM1](https://geodaten.bayern.de/opengeodata/OpenDataDetail.html?pn=dgm1) at the lookup point. It transforms only that point and centres a 512 m patch on the nearest native 256 m grid intersection. There is no reprojection, interpolation or rounding of elevations.

Original Bavaria GeoTIFFs live under `bayern` in the source cache. The worker reuses GeoSN DGM1 ZIPs. Prepared patches live in `data/terrain/ground`. `TERRAIN_MAX_PATCHES` limits new public windows (default 512). Remove cached windows to rebuild after a source refresh.

The `ground` response is 1,052,820 bytes. Numbers are little endian.

| Offset | Data |
| --- | --- |
| 0 | Four ASCII bytes `SGH1` |
| 4 | Three Int32 values for native EPSG (25833 Saxony or 25832 Bavaria), west and south in metres |
| 16 | 16 Float32 min/max pairs for a 4 × 4 grid of 256 m tiles. The inner 2 × 2 are the patch. The outer ring provides neighbour ranges for seam alignment. Bounds exclude missing samples, with two −9999 values for an empty tile |
| 144 | 513 × 513 original Float32 cell centres, DHHN2016 metres, −9999 for no data. First sample at (west + 0.5, south + 0.5). Both arrays run west to east, then south to north |

Use `layer=ground-image` with the same key for the optional 1024² DOP20 JPEG in the patch's native CRS. The bounds span the outer sample centres. Keep the provider credits below with derived views.

## Horizon tiles

After fetching a ground patch, request [a neighbouring display tile](https://snow-globe.ddev.site/Terrain?layer=horizon&tile=245248_5336960&size=512&offset=1_0) with the same lookup key. Each ring contains eight tiles. Use `size=512` or `size=1536` metres and `offset=x_z` with each axis −1, 0 or 1, excluding the centre. The server derives native coordinates from the published anchor and shares results by native footprint. The 202 polling protocol still applies. The default `TERRAIN_MAX_HORIZON` limit is 4096 tiles.

The little-endian SGL1 display stream begins with four ASCII bytes `SGL1` and four Int32 values for native EPSG, west, south and size. The following 129 × 129 Float32 values are original samples at strides of 4 or 12 metres, ordered like SGH1. Four profiles follow in west, east, south, north order at the inner ring's spacing of 1 or 4 metres, including both endpoints. These profiles let the viewer join unequal grids. Use `layer=horizon-image` with the same parameters for a 512 × 512 JPEG. Keep SGH1 for the central physics surface.

## HTTP contract for version 1

The phone can request [a map photo](https://snow-globe.ddev.site/Terrain?tile=352000_5584000&layer=photo&size=4000) without importing a 3D block. Use `layer=photo` and `size` in metres (100, 250, 500, 1000, 2000 or 4000). Both southwest coordinates must align to that grid. Farah returns a 512 × 512 JPEG and caches it under `cache/photos/v2`. The aerial layer supports Saxony and Bavaria. The GDAL terrain importer and 3D catalogue still cover Saxony only.

The server checks provider extents, requests transparent DOP20 PNGs in EPSG:25833 and uses PHP GD to combine them. An opaque GeoSN tile needs no second request. Near the border, the [Bavarian WMS](https://geodatenonline.bayern.de/geodatenonline/seiten/wms_dop20cm) fills in imagery over the [GeoSN layer](https://geodienste.sachsen.de/wms_geosn_dop-rgb/guest?SERVICE=WMS&REQUEST=GetCapabilities) wherever it supplies pixels. Missing coverage returns 404, including fully transparent tiles. A failed upstream request returns 502 so it cannot poison the cache. Use signed, aligned metre coordinates without leading zeroes. This layer has no revision parameter.

Try [Munich](https://snow-globe.ddev.site/Terrain?layer=photo&tile=245250_5337000&size=250), [Aschaffenburg](https://snow-globe.ddev.site/Terrain?layer=photo&tile=80500_5552250&size=250) and [the state border near Hof](https://snow-globe.ddev.site/Terrain?layer=photo&tile=288000_5576000&size=4000).

`GET /Terrain` returns the grid, layer formats, credit, licence and current blocks. Each block lists its source URLs, revision and available tiles. Tile IDs contain the southwest easting and northing in metres, separated by an underscore. Both coordinates are multiples of 250 in ETRS89 / UTM 33N (EPSG:25833). Heights use DHHN2016 (EPSG:7837).

Use [`GET /Terrain?tile=354500_5588250`](https://snow-globe.ddev.site/Terrain?tile=354500_5588250) to request a specific tile. A successful response has the same structure as the [catalogue](https://snow-globe.ddev.site/Terrain), with just the containing block. Unversioned layer requests also trigger preparation. Requests for the full catalogue or a pinned revision never start imports.

| HTTP status | Meaning |
| --- | --- |
| 200 | The requested metadata or file is ready. |
| 202 | The block is queued or processing. Wait for `Retry-After` seconds, then repeat the same request. The body is plain text. |
| 400 | Invalid tile alignment, layer or revision. |
| 404 | No coverage, a hole in a prepared block or an unknown pinned revision. Missing source archives are remembered for 24 hours. |
| 503 | The queue or public import limit is full, or processing failed. Retry after 60 seconds. Check worker logs if it persists. |

Request each layer with `GET /Terrain?tile=355500_5587000&layer=image`. Append `&revision=<16 lower-case hex digits>` from the block to keep the three files consistent across imports. Omitting it selects the current revision.

| Layer | Representation |
| --- | --- |
| [height](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=height) | DGM1, 250 × 250 signed little-endian 16-bit integers, 125,000 bytes. Multiply by 0.1 for metres. Skip −32768. Rows start in the north and run west to east. Sample centres are 0.5 m inside each edge. |
| [image](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=image) | DOP20 RGB, 20 cm source pixels averaged across the block before cutting north-up 512 × 512 JPEGs. Each output pixel covers about 49 cm. |
| [buildings](https://snow-globe.ddev.site/Terrain?tile=355500_5587000&layer=buildings) | LoD2 CityGML roof and wall polygons converted to JSON. Each building has an ID, an adjustedWalls flag and surfaces. Each surface has a roof flag and rings. Each ring contains a flat xyz array, closed implicitly. |

The first sample of a tile is at local (0.5, height, 249.5) in metres. X increases east, Y is absolute elevation and Z increases north. Connect neighbouring columns across the seam. Missing samples leave holes. A tile with no elevation or buildings is omitted.

Buildings belong to the tile containing the centre of their bounding box, clamped to the source block. Vertices can extend outside the owner tile. Keep neighbouring tiles loaded to see buildings that cross an edge. Some source walls descend to 0 m on high ground. For those vertices the importer uses the DGM1 cell underneath, omitting a wall polygon when that cell is unavailable. The building is marked `adjustedWalls`. Roofs are unchanged. The feed carries geometry only, without façade images or addresses.

## Storage and publication

Each block lives at `data/terrain/v1/<block>/<revision>/` with a `block.json` and one directory per tile. The revision is derived from the source ZIP hashes and compiler version. Bump the compiler version when changing output. The importer builds in a staging directory and replaces the block's `current` pointer after the revision is complete. Older revisions stay readable while retained on disk.

The worker reads `data/terrain/queue/*.job` in arrival order within two independent queues. One building import can run alongside one terrain import. Public requests share one file per block. A single worker holds an exclusive filesystem lock and removes each job after publishing the revision or recording a failure. Interrupted jobs resume on restart. The worker reloads its code between jobs when Jenkins replaces `src`.

To bound downloads from public requests, Farah admits at most eight queued jobs and defaults to 32 prepared or pending blocks. Set `TERRAIN_MAX_BLOCKS` in the frontend environment to adjust that ceiling. Zero disables new public imports. Existing tiles and explicit CLI imports remain available. These are block counts, not a byte quota. Retained revisions and ZIPs use additional space.

## Swarm deployment

Combine `.devops/docker-compose.yml` with `.devops/docker-compose.gdal.yml`. The latter runs one worker on groke as `www-data`, the same account used by Farah. Jenkins publishes `src/Terrain` to the worker's read-only `farah-app` mount. The worker needs that first publication before it can start. Production keeps source archives in `data/terrain/sources`.

When provisioning a **new** `snow-globe_farah-data` volume, create its `terrain` directory once with ownership for `www-data`. With the frontend running, execute the following command as root inside its container.

```sh
install -d -o www-data -g www-data -m 0755 /var/www/data/terrain
```

The existing volume on groke is already prepared. Redeployments reuse it.

DDEV and Swarm use [OSGeo's Ubuntu Small image](https://github.com/OSGeo/gdal/tree/master/docker). The rolling tag `ubuntu-small-latest` can include prereleases. The versioned tag `ubuntu-small-3.13.4` also passed a local import. Use matching tags in both Compose files.

## Attribution

Bayerische Vermessungsverwaltung – [www.geodaten.bayern.de](https://www.geodaten.bayern.de), [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). SnowGlobe crops, resamples, composites and JPEG-encodes aerial imagery. See the [Bavarian attribution requirements](https://www.geodaten.bayern.de/odd/m/3/html/nutzungsbedingungen.html).

GeoSN, [dl-de/by-2-0](https://www.govdata.de/dl-de/by-2-0). SnowGlobe crops, resamples, converts and adjusts the data as described above. Keep the credit, licence and notice of modifications with published map data and in client credits. See [GeoSN usage terms](https://www.geodaten.sachsen.de/rechtsgrundlagen-und-nutzungsbedingungen-4509.html).
