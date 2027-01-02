"""Native DGM1 windows for Unity. Transform the lookup point only, never the rasters."""
import math
import threading
import os
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
import struct
from urllib.error import HTTPError
from urllib.request import urlopen

import numpy as np
from osgeo import gdal, osr

import compiler

SIZE = 256
NODATA = -9999
SAXONY = 25833
BAVARIA = 25832


def bavarian_file(source, west, south):
    name = f"{west // 1000}_{south // 1000}.tif"
    path = source / "bayern" / name
    if not path.exists():
        path.parent.mkdir(parents=True, exist_ok=True)
        part = path.with_suffix(f".{threading.get_ident()}.part")
        try:
            with urlopen(f"https://download1.bayernwolke.de/a/dgm/dgm1/{name}", timeout=45) as response:
                if response.status != 200:
                    raise ValueError("Incomplete DGM1 response.")
                with part.open("wb") as stream:
                    while chunk := response.read(1024**2):
                        if stream.tell() + len(chunk) > 16 * 1024**2:
                            raise ValueError("Oversize DGM1 response.")
                        stream.write(chunk)
            raster(part, BAVARIA, west, south, 1000)
            part.replace(path)
        finally:
            part.unlink(missing_ok=True)
    return path


def raster(path, epsg, west, south, size):
    ds = gdal.Open(str(path))
    band = ds.GetRasterBand(1)
    if (ds.RasterXSize != size or ds.RasterYSize != size or ds.RasterCount != 1
            or ds.GetGeoTransform() != (west, 1, 0, south + size, 0, -1)
            or ds.GetSpatialRef().GetAuthorityCode(None) != str(epsg)
            or band.DataType != gdal.GDT_Float32 or band.GetNoDataValue() != NODATA):
        raise ValueError("Unexpected DGM1 grid.")
    return ds


def read_block(source, epsg, west, south):
    if epsg == BAVARIA:
        path = bavarian_file(source, west, south)
        return raster(path, epsg, west, south, 1000)
    key = f"{west // 1000}_{south // 1000}"
    folder = source / key
    folder.mkdir(parents=True, exist_ok=True)
    _, _, (path, member) = compiler.fetch(folder, key, "dgm1", False)
    return raster(f"/vsizip/{path}/{member}", epsg, west, south, 2000)


def samples(source, epsg, west, south, side):
    # Rows run south to north.
    size = 2000 if epsg == SAXONY else 1000
    grid = np.full((side, side), NODATA, dtype="<f4")

    def copy_block(origin):
        e, n = origin
        try:
            ds = read_block(source, epsg, e, n)
        except HTTPError as error:
            if error.code == 404:
                return
            raise
        left, bottom = max(west, e), max(south, n)
        right, top = min(west + side, e + size), min(south + side, n + size)
        data = ds.ReadAsArray(left - e, n + size - top, right - left, top - bottom)
        grid[bottom - south:top - south, left - west:right - west] = data[::-1]

    # Independent datasets and disjoint output slices. Bound cold-cache latency.
    origins = [(e, n) for e in range(west // size * size, west + side, size)
               for n in range(south // size * size, south + side, size)]
    with ThreadPoolExecutor(max_workers=3) as pool:
        list(pool.map(copy_block, origins))
    return grid


def window(source, epsg, x, y):
    # One extra tile on every side supplies the bounds for matching neighbours.
    return samples(source, epsg, x - 2 * SIZE, y - 2 * SIZE, SIZE * 4 + 1)


def horizon(root, epsg, west, south, size):
    if epsg not in (SAXONY, BAVARIA) or size not in (512, 1536):
        raise ValueError("Invalid horizon tile.")
    source = Path(os.environ.get("TERRAIN_SOURCES", root / "sources")).resolve()
    grid = samples(source, epsg, west, south, size + 1)
    if not np.isfinite(grid).all():
        raise ValueError("Invalid DGM1 elevation.")
    if not np.any(grid != NODATA):
        raise HTTPError("", 404, "No horizon coverage", {}, None)
    # Display LOD only. Select original cell centres without filtering or rounding.
    # Edge profiles let the finer inner ring dictate every shared vertex.
    step = size // 128
    edge = 1 if size == 512 else 4
    path = root / "horizon" / f"{epsg}_{west}_{south}_{size}.bin"
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix(".part")
    with temp.open("wb") as stream:
        stream.write(struct.pack("<4s4i", b"SGL1", epsg, west, south, size))
        stream.write(grid[::step, ::step].tobytes())
        for line in (grid[:, 0], grid[:, -1], grid[0], grid[-1]):
            stream.write(line[::edge].tobytes())
    temp.replace(path)
    return {"block": path.stem, "revision": "SGL1", "tiles": 1}


def encode(grid, epsg, x, y):
    if not np.isfinite(grid).all():
        raise ValueError("Invalid DGM1 elevation.")
    bounds = []
    for row in range(4):
        for col in range(4):
            chunk = grid[row * SIZE:(row + 1) * SIZE + 1, col * SIZE:(col + 1) * SIZE + 1]
            valid = chunk[chunk != NODATA]
            bounds.extend((valid.min(), valid.max()) if valid.size else (NODATA, NODATA))
    header = struct.pack("<4siii32f", b"SGH1", epsg, x - SIZE, y - SIZE, *bounds)
    return header + grid[SIZE:-SIZE, SIZE:-SIZE].tobytes()


def candidates(east, north):
    if 278000 <= east <= 506000 and 5560000 <= north <= 5730000:
        yield SAXONY, east, north
    if 43000 <= east <= 432000 and 5224000 <= north <= 5622000:
        origin, target = osr.SpatialReference(), osr.SpatialReference()
        origin.ImportFromEPSG(SAXONY)
        target.ImportFromEPSG(BAVARIA)
        x, y, _ = osr.CoordinateTransformation(origin, target).TransformPoint(east, north)
        yield BAVARIA, x, y


def prepare(root, east, north):
    source = Path(os.environ.get("TERRAIN_SOURCES", root / "sources")).resolve()
    for epsg, u, v in candidates(east, north):
        x, y = round(u / SIZE) * SIZE, round(v / SIZE) * SIZE
        grid = window(source, epsg, x, y)
        if grid[2 * SIZE + math.floor(v - y), 2 * SIZE + math.floor(u - x)] == NODATA:
            continue
        path = root / "ground" / f"{east}_{north}.bin"
        path.parent.mkdir(parents=True, exist_ok=True)
        temp = path.with_suffix(".part")
        temp.write_bytes(encode(grid, epsg, x, y))
        temp.replace(path)
        return {"block": path.stem, "tiles": 4}
    raise HTTPError("", 404, "No native ground coverage", {}, None)
