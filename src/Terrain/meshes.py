"""SGB2. Whole LoD2 shells with shared points and per-surface triangle lists."""
from collections import Counter
import math
import struct
import xml.etree.ElementTree as ET
from zlib import crc32

from osgeo import gdal, ogr

from compiler import BLDG, GML, coordinates
import ground

GROUND, WALL, ROOF = range(3)


def surfaces(part, west, south, ground_height):
    for kind, name in ((GROUND, "GroundSurface"), (WALL, "WallSurface"),
                       (WALL, "ClosureSurface"), (ROOF, "RoofSurface")):
        for polygon in part.iterfind(f".//{BLDG}{name}//{GML}Polygon"):
            rings = []
            for pos in polygon.iter(GML + "posList"):
                points = coordinates(pos)
                if len(points) < 4 or points[0] != points[-1]:
                    raise ValueError("Unclosed source ring.")
                ring = []
                for x, y, z in points[:-1]:
                    if not z and kind != ROOF:
                        z = ground_height(x, y)
                        if z == ground.NODATA:
                            raise ValueError("Missing foundation height.")
                    ring.append((x - west, y - south, z))
                rings.append(ring)
            if rings:
                yield kind, rings


def snap(faces):
    # Use one grid for the entire solid, including holes and vertices shared by several faces.
    edges = ((b[0] - a[0], b[1] - a[1]) for kind, rings in faces if kind == GROUND
             for ring in rings for a, b in zip(ring, ring[1:] + ring[:1]))
    dx, dy = max(edges, key=lambda e: math.hypot(*e))
    length = math.hypot(dx, dy)
    if not length:
        raise ValueError("Empty footprint.")
    c, s = dx / length, dy / length
    base = min(p[2] for _, rings in faces for ring in rings for p in ring)

    def rounded(ring):
        result = []
        for x, y, z in ring:
            u, v = round((x*c + y*s) * 16) / 16, round((y*c - x*s) * 16) / 16
            point = (u*c - v*s, u*s + v*c, base + round((z - base) * 16) / 16)
            if not result or point != result[-1]:
                result.append(point)
        if result[0] == result[-1]:
            result.pop()
        return result

    for kind, rings in faces:
        outer, *holes = map(rounded, rings)
        if len(outer) >= 3:
            yield kind, [outer] + [hole for hole in holes if len(hole) >= 3]


def triangles(rings, points):
    # Drop the dominant normal axis. This keeps vertical walls and steep roofs well conditioned.
    outer = rings[0]
    normal = [0., 0., 0.]
    for (x, y, z), (u, v, w) in zip(outer, outer[1:] + outer[:1]):
        normal[0] += (y - v) * (z + w)
        normal[1] += (z - w) * (x + u)
        normal[2] += (x - u) * (y + v)
    axis = max(range(3), key=lambda i: abs(normal[i]))
    if abs(normal[axis]) < 1e-8:
        raise ValueError("Collapsed surface.")
    i, j = (axis + 1) % 3, (axis + 2) % 3
    projected = {}
    polygon = ogr.Geometry(ogr.wkbPolygon)
    for ring in rings:
        outline = ogr.Geometry(ogr.wkbLinearRing)
        for point in ring:
            xy = point[i], point[j]
            if xy in projected:
                raise ValueError("Repeated vertex.")
            projected[xy] = points.setdefault(point, len(points))
            outline.AddPoint_2D(*xy)
        outline.CloseRings()
        polygon.AddGeometry(outline)
    # Invalid snapped rings are expected. Suppress GEOS diagnostics for this check alone.
    with gdal.quiet_errors():
        if not polygon.IsValid():
            raise ValueError("Invalid projected polygon.")
    mesh = polygon.ConstrainedDelaunayTriangulation()
    for triangle in mesh:
        a, b, c, _ = triangle.GetGeometryRef(0).GetPoints()
        area = (b[0]-a[0])*(c[1]-a[1]) - (c[0]-a[0])*(b[1]-a[1])
        # Swapping north and elevation for Unity reverses winding.
        if area * normal[axis] > 0:
            b, c = c, b
        yield projected[a], projected[b], projected[c]


def encode(faces, seed, function):
    points = {}
    edges = Counter()
    groups = []
    for kind, rings in faces:
        indices = []
        for a, b, c in triangles(rings, points):
            edges.update(((a, b), (b, c), (c, a)))
            indices.extend((a, b, c))
        if not indices or len(indices) // 3 > 65535:
            raise ValueError("Invalid triangle count.")
        groups.append(struct.pack("<BH", kind, len(indices) // 3) + struct.pack(f"<{len(indices)}H", *indices))
    if not groups or len(groups) > 65535 or any(n != 1 or edges[b, a] != 1 for (a, b), n in edges.items()):
        raise ValueError("Open shell.")
    header = struct.pack("<IHHH", seed, function, len(points), len(groups))
    return header + b"".join(struct.pack("<3f", *p) for p in points) + b"".join(groups)


def meshes(stream, west, south, ground_height):
    skipped = 0
    for _, building in ET.iterparse(stream):
        if building.tag != BLDG + "Building":
            continue
        function = building.findtext(BLDG + "function") or "31001_9998"
        if function.startswith("31001_"):
            code = int(function.split("_")[1])
            seed = crc32(building.get(GML + "id", "").encode())
            for part in building.findall(".//" + BLDG + "BuildingPart") or [building]:
                try:
                    faces = list(surfaces(part, west, south, ground_height))
                    try:
                        yield encode(snap(faces), seed, code)
                    except (ValueError, struct.error):
                        yield encode(faces, seed, code)
                except (ValueError, struct.error):
                    skipped += 1
        building.clear()
    if skipped:
        print(f"{west}_{south}: skipped {skipped} invalid building shells")
