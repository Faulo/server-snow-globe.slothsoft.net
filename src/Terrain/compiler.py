"""Compile GeoSN batch products into the SnowGlobe v1 tile format."""

import hashlib
import json
import math
import threading
import os
from pathlib import Path
import shutil
import urllib.request
import xml.etree.ElementTree as ET
import zipfile

import numpy as np
from osgeo import gdal, osr

gdal.UseExceptions()
osr.UseExceptions()
gdal.SetConfigOption("GDAL_PAM_ENABLED", "NO")
gdal.SetCacheMax(128 * 1024**2)

BLOCK = 2000
SIZE = 250
PIXELS = 512
MISSING = -32768
PRODUCTS = {
    "dgm1": "JCcXyifaNdLDnxZ",
    "dop20rgb": "QQFLq6nkoSnqB5g",
    "lod2": "AyJqXpJAZJXomCb",
}
GML = "{http://www.opengis.net/gml}"
BLDG = "{http://www.opengis.net/citygml/building/1.0}"


def project(latitude, longitude):
    if not (50 <= latitude <= 52 and 11 <= longitude <= 16):
        raise ValueError("Expected a point in Saxony.")
    source = osr.SpatialReference()
    source.ImportFromEPSG(4326)  # EPSG axis order is latitude, longitude.
    target = osr.SpatialReference()
    target.ImportFromEPSG(25833)
    x, y, _ = osr.CoordinateTransformation(source, target).TransformPoint(latitude, longitude)
    return math.floor(x), math.floor(y)


def fetch(directory, key, product, refresh):
    stem = f"{product}_33{key}_2_sn"
    member = stem + (".gml" if product == "lod2" else ".tif")
    kind = "citygml" if product == "lod2" else "tiff"
    url = f"https://geocloud.landesvermessung.sachsen.de/public.php/dav/files/{PRODUCTS[product]}/{stem}_{kind}.zip"
    path = directory / f"{product}.zip"
    part = path.with_suffix(f".{threading.get_ident()}.part")
    download = refresh or not path.exists()
    try:
        if download:
            with urllib.request.urlopen(url, timeout=90) as response, part.open("wb") as target:
                if response.status != 200:
                    raise ValueError(f"Unexpected response for {product}.")
                while chunk := response.read(1024**2):
                    if target.tell() + len(chunk) > 512 * 1024**2:
                        raise ValueError("GeoSN archive exceeds 512 MiB.")
                    target.write(chunk)
        candidate = part if download else path
        with zipfile.ZipFile(candidate) as archive:
            if not 0 < archive.getinfo(member).file_size <= 1024**3:
                raise ValueError(f"Invalid archive member {member}.")
        with candidate.open("rb") as stream:
            digest = hashlib.file_digest(stream, "sha256").hexdigest()
        if download:
            part.replace(path)
        return url, digest, (path, member)
    finally:
        part.unlink(missing_ok=True)


def raster(file, west, south, step, bands):
    path, member = file
    dataset = gdal.Open(f"/vsizip/{path}/{member}")
    width = round(BLOCK / step)
    if (dataset.RasterXSize, dataset.RasterYSize, dataset.RasterCount) != (width, width, bands) or (
        dataset.GetGeoTransform() != (west, step, 0, south + BLOCK, 0, -step)
    ):
        raise ValueError(f"Unexpected GeoSN grid in {member}.")
    return dataset


def coordinates(element):
    values = [float(v) for v in element.text.split()]
    if not values or len(values) % 3 or not all(map(math.isfinite, values)):
        raise ValueError("Expected CityGML coordinate triples.")
    return list(zip(values[::3], values[1::3], values[2::3]))


def buildings(stream, west, south, heights):
    # Keep whole buildings together, including parts and courtyard rings.
    def owner(centre, origin):
        return max(origin, min(math.floor(centre / SIZE) * SIZE, origin + BLOCK - SIZE))

    for _, building in ET.iterparse(stream):
        if building.tag != BLDG + "Building":
            continue
        low = coordinates(building.find(".//" + GML + "lowerCorner"))[0]
        high = coordinates(building.find(".//" + GML + "upperCorner"))[0]
        east = owner((low[0] + high[0]) / 2, west)
        north = owner((low[1] + high[1]) / 2, south)
        surfaces = []
        adjusted = False
        for kind in ("RoofSurface", "WallSurface"):
            roof = kind == "RoofSurface"
            for polygon in building.iterfind(f".//{BLDG}{kind}//{GML}Polygon"):
                rings = []
                for ring in polygon.iter(GML + "posList"):
                    points = coordinates(ring)
                    if len(points) < 4 or points[0] != points[-1]:
                        raise ValueError("Invalid CityGML ring.")
                    vertices = []
                    for x, y, z in points[:-1]:
                        # Some GeoSN walls start at sea level, even on summits.
                        if not roof and z == 0:
                            adjusted = True
                            col, row = math.floor(x - west), BLOCK - 1 - math.floor(y - south)
                            if not (0 <= col < BLOCK and 0 <= row < BLOCK) or heights[row, col] == MISSING:
                                break
                            z = int(heights[row, col]) / 10
                        vertices.extend((round(x - east, 3), z, round(y - north, 3)))
                    else:
                        rings.append({"xyz": vertices})
                        continue
                    rings = []  # Omit the entire polygon if a wall base cannot be anchored.
                    break
                if rings:
                    surfaces.append({"roof": roof, "rings": rings})
        if surfaces:
            yield f"{east}_{north}", {"id": building.attrib[GML + "id"], "adjustedWalls": adjusted, "surfaces": surfaces}
        building.clear()


def write_json(path, value):
    path.write_text(json.dumps(value, separators=(",", ":"), allow_nan=False), encoding="utf-8")


def tiles(directory, files, west, south):
    dem = raster(files["dgm1"], west, south, 1, 1)
    heights = gdal.Translate("", dem, format="MEM", outputType=gdal.GDT_Int16,
                             scaleParams=[[0, 1000, 0, 10000]], noData=MISSING).ReadAsArray().astype("<i2", copy=False)
    photo = raster(files["dop20rgb"], west, south, 0.2, 3)
    width = BLOCK // SIZE * PIXELS
    # Resample once across the block so the crops share one grid.
    image = gdal.Translate("", photo, format="MEM", width=width, height=width, resampleAlg="average")
    objects = {}
    path, member = files["lod2"]
    with zipfile.ZipFile(path) as archive, archive.open(member) as stream:
        for tile, building in buildings(stream, west, south, heights):
            objects.setdefault(tile, []).append(building)

    for row in range(BLOCK // SIZE):
        for col in range(BLOCK // SIZE):
            east = west + col * SIZE
            north = south + BLOCK - (row + 1) * SIZE
            tile = f"{east}_{north}"
            grid = heights[row * SIZE:(row + 1) * SIZE, col * SIZE:(col + 1) * SIZE]
            missing = int(np.count_nonzero(grid == MISSING))
            houses = objects.get(tile, [])
            if missing == SIZE**2 and not houses:
                continue
            folder = directory / tile
            folder.mkdir()
            (folder / "height.bin").write_bytes(grid.tobytes())
            with gdal.Translate(str(folder / "image.jpg"), image, format="JPEG", creationOptions=["QUALITY=87"],
                                srcWin=[col * PIXELS, row * PIXELS, PIXELS, PIXELS]) as jpeg:
                jpeg.FlushCache()
            write_json(folder / "buildings.json", {"buildings": houses})
            yield {"id": tile, "east": east, "north": north, "noDataCount": missing, "buildingCount": len(houses)}


def compile_block(root, east, north, refresh=False):
    if not (200 <= east <= 580 and 5500 <= north <= 5800 and east % 2 == north % 2 == 0):
        raise ValueError("Expected even UTM 33N kilometres near Saxony.")
    key = f"{east}_{north}"
    raw = Path(os.environ.get("TERRAIN_SOURCES", root / "sources")).resolve() / key
    raw.mkdir(parents=True, exist_ok=True)
    urls, files, hashes = {}, {}, []
    for product in PRODUCTS:
        urls[product], digest, files[product] = fetch(raw, key, product, refresh)
        hashes.append(digest)

    revision = hashlib.sha256(("v1.2:" + ":".join(hashes)).encode()).hexdigest()[:16]
    block = root / "v1" / key
    block.mkdir(parents=True, exist_ok=True)
    output = block / revision
    if not output.exists():
        staging = block / ".staging"
        if staging.exists():
            shutil.rmtree(staging)
        staging.mkdir()
        try:
            entries = list(tiles(staging, files, east * 1000, north * 1000))
            write_json(staging / "block.json", {"block": key, "revision": revision, "sources": urls, "tiles": entries})
            staging.rename(output)
        finally:
            if staging.exists():
                shutil.rmtree(staging)
    result = json.loads((output / "block.json").read_text())
    pointer = block / ".current"
    pointer.write_text(revision)
    pointer.replace(block / "current")
    return result
