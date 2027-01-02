"""SGB1: flat-topped oriented boxes, one native CityGML block at a time."""
from contextlib import contextmanager
import math
import os
from pathlib import Path
import struct
from urllib.error import HTTPError
from urllib.request import urlopen
import xml.etree.ElementTree as ET
import zipfile

from compiler import BLDG, GML, BLOCK, coordinates, fetch
import ground
from meshes import meshes


@contextmanager
def citygml(source, epsg, west, south):
    key = f"{west // 1000}_{south // 1000}"
    if epsg == ground.SAXONY:
        folder = source / key
        folder.mkdir(parents=True, exist_ok=True)
        _, _, (path, member) = fetch(folder, key, "lod2", False)
        with zipfile.ZipFile(path) as archive, archive.open(member) as stream:
            yield stream
    else:
        # Keep only the compact output. A single uncompressed city tile can exceed 150 MB.
        url = f"https://download1.bayernwolke.de/a/lod2/citygml/{key}.gml"
        with urlopen(url, timeout=60) as response:
            if response.status != 200:
                raise ValueError("Incomplete CityGML response.")
            yield response


def surface(part, kind):
    for ring in part.iterfind(f".//{BLDG}{kind}//{GML}exterior//{GML}posList"):
        yield coordinates(ring)


def boxes(stream, west, south, ground_height):
    for _, building in ET.iterparse(stream):
        if building.tag != BLDG + "Building":
            continue
        function = building.findtext(BLDG + "function") or "31001_9998"
        # Bridges, retaining walls and canopies should not become solid buildings.
        if function.startswith("31001_"):
            code = int(function.split("_")[1])
            parts = building.findall(".//" + BLDG + "BuildingPart")
            for part in parts or [building]:
                rings = list(surface(part, "GroundSurface"))
                if not rings:
                    rings = list(surface(part, "WallSurface"))
                points = [p for ring in rings for p in ring]
                if not points:
                    continue
                # Match the longest footprint edge so diagonal streets remain open.
                edges = ((b[0] - a[0], b[1] - a[1]) for ring in rings for a, b in zip(ring, ring[1:]))
                dx, dy = max(edges, key=lambda e: e[0]**2 + e[1]**2, default=(0, 0))
                angle = math.atan2(dy, dx)
                c, s = math.cos(angle), math.sin(angle)
                u, v = zip(*[(x*c + y*s, y*c - x*s) for x, y, _ in points])
                width, depth = max(u) - min(u), max(v) - min(v)
                a, b = (min(u) + max(u)) / 2, (min(v) + max(v)) / 2
                x, y = a*c - b*s, a*s + b*c
                bottom = min(z for _, _, z in points)
                if bottom == 0:
                    bottom = ground_height(x, y)
                top = max((z for ring in surface(part, "RoofSurface") for _, _, z in ring), default=bottom)
                if bottom == ground.NODATA or min(width, depth, top - bottom) < 0.1:
                    continue
                yield struct.pack("<7fi", x - west, y - south, bottom, top, width, depth, angle, code)
        building.clear()


def prepare(root, epsg, west, south, detailed=False):
    if epsg not in (ground.SAXONY, ground.BAVARIA) or west % BLOCK or south % BLOCK:
        raise ValueError("Invalid building block.")
    source = Path(os.environ.get("TERRAIN_SOURCES", root / "sources")).resolve()
    revision = "SGB2" if detailed else "SGB1"
    directory = "structures-mesh" if detailed else "structures"
    path = root / directory / f"{epsg}_{west}_{south}.bin"
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix(".part")
    rasters = {}

    def ground_height(x, y):
        # Some GeoSN walls start at sea level. Sample the native DGM only in that case.
        size = BLOCK if epsg == ground.SAXONY else 1000
        e, n = math.floor(x / size) * size, math.floor(y / size) * size
        if (e, n) not in rasters:
            try:
                rasters[e, n] = ground.read_block(source, epsg, e, n)
            except HTTPError as error:
                if error.code != 404:
                    raise
                rasters[e, n] = None
        ds = rasters[e, n]
        return float(ds.ReadAsArray(int(x - e), size - 1 - int(y - n), 1, 1)[0, 0]) if ds else ground.NODATA

    try:
        with citygml(source, epsg, west, south) as stream, temp.open("wb") as target:
            target.write(struct.pack("<4siii", revision.encode(), epsg, west, south))
            generate = meshes if detailed else boxes
            target.writelines(generate(stream, west, south, ground_height))
        temp.replace(path)
    finally:
        temp.unlink(missing_ok=True)
    return {"block": path.stem, "revision": revision, "tiles": 1}
