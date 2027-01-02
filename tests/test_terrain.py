"""Run in the GDAL service with python3 -B -m unittest discover -s tests."""

from contextlib import redirect_stderr, redirect_stdout
import io
import json
import struct
from pathlib import Path
import sys
import tempfile
import unittest
import zipfile
from unittest.mock import patch
from urllib.error import HTTPError

import numpy as np
from osgeo import gdal

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'src/Terrain'))
import compiler
import ground
import worker
import structures
import meshes


class TerrainTest(unittest.TestCase):
    def test_bavarian_sections_are_ordered_complete_and_from_one_revision(self):
        content = b"0123456789abcdefg"

        def serve(request, timeout):
            if request.get_method() == "HEAD":
                response = io.BytesIO()
                response.headers = {"ETag": '"v1"', "Accept-Ranges": "bytes", "Content-Length": str(len(content))}
                return response
            self.assertEqual(request.get_header("If-match"), '"v1"')
            bounds = request.get_header("Range").split("=")[1]
            start, end = map(int, bounds.split("-"))
            response = io.BytesIO(content[start:end + 1])
            response.status = 206
            response.headers = {"ETag": '"v1"', "Content-Range": f"bytes {bounds}/{len(content)}"}
            if start == 4:
                if fault == "short":
                    response.truncate(3)
                elif fault == "changed":
                    response.headers["ETag"] = '"v2"'
                elif fault == "ignored":
                    response.status = 200
                elif fault == "offset":
                    response.headers["Content-Range"] = "bytes 0-3/17"
            return response

        with patch.object(structures, "CHUNK", 4), patch.object(structures, "urlopen", serve):
            fault = None
            with structures.citygml(None, 25832, 686000, 5534000) as stream:
                self.assertEqual(stream.read(), content)
            for fault in ("short", "changed", "ignored", "offset"):
                with self.subTest(fault=fault), self.assertRaises(ValueError):
                    with structures.citygml(None, 25832, 686000, 5534000):
                        self.fail("Invalid sections reached the parser")

    def test_bavarian_source_without_strong_etag_streams_normally(self):
        head = io.BytesIO()
        head.headers = {"Content-Length": "99999999", "Accept-Ranges": "bytes", "ETag": 'W/"weak"'}
        data = io.BytesIO(b"single response")
        data.status = 200
        with patch.object(structures, "urlopen", side_effect=[head, data]):
            with structures.citygml(None, 25832, 686000, 5534000) as stream:
                self.assertEqual(stream.read(), b"single response")

    def test_mesh_welds_collapsed_edge_and_keeps_saxon_closure_surface(self):
        points = [(0, 0, 3), (0.01, 0, 3), (5, 0, 3), (0, 4, 3), (0, 0, 6)]
        polygons = []
        for name, ids in [('Ground', [0, 3, 2, 1]), ('Wall', [0, 1, 2, 4]),
                          ('Closure', [0, 4, 3]), ('Roof', [2, 3, 4])]:
            text = ' '.join(str(v) for i in ids + ids[:1] for v in points[i])
            polygons.append(f'<b:{name}Surface><g:Polygon><g:exterior><g:posList>{text}</g:posList>'
                            f'</g:exterior></g:Polygon></b:{name}Surface>')
        xml = f'<b:Building xmlns:b="{compiler.BLDG[1:-1]}" xmlns:g="{compiler.GML[1:-1]}" g:id="home">' \
              f'<b:function>31001_1000</b:function>{"".join(polygons)}</b:Building>'
        with tempfile.TemporaryDirectory() as folder, patch.object(structures, "citygml", return_value=io.StringIO(xml)):
            root = Path(folder)
            structures.prepare(root, 25833, 0, 0, True)
            data = (root / "structures-mesh/25833_0_0.bin").read_bytes()
            self.assertEqual((b"SGB2", 25833, 0, 0), struct.unpack_from("<4siii", data))
            self.assertEqual((1000, 4, 4), struct.unpack_from("<HHH", data, 20))
            self.assertEqual([0, 1, 1, 2], [data[74 + 9 * i] for i in range(4)])

    def test_courtyard_has_no_triangles_in_the_hole(self):
        rings = [[(0, 0, 5), (10, 0, 5), (10, 10, 5), (0, 10, 5)],
                 [(4, 4, 5), (4, 6, 5), (6, 6, 5), (6, 4, 5)]]
        points = {}
        triangles = list(meshes.triangles(rings, points))
        xyz = np.array(list(points))
        area = sum(np.cross(xyz[c] - xyz[a], xyz[b] - xyz[a])[2] / 2 for a, b, c in triangles)
        self.assertEqual(96, area)

    def test_buildings_preserve_rotation_parts_and_function_and_repair_zero_ground(self):
        part = """<b:BuildingPart>
            <b:GroundSurface><g:exterior><g:posList>100 200 0 106 208 0 102 211 0 96 203 0 100 200 0</g:posList></g:exterior></b:GroundSurface>
            <b:RoofSurface><g:exterior><g:posList>100 200 937 106 208 942 102 211 937 100 200 937</g:posList></g:exterior></b:RoofSurface>
        </b:BuildingPart>"""
        document = f"""<CityModel xmlns:b="http://www.opengis.net/citygml/building/1.0" xmlns:g="http://www.opengis.net/gml">
            <b:Building><b:function>31001_1000</b:function>{part}{part}</b:Building>
            <b:Building><b:function>53001_1800</b:function>{part}</b:Building>
        </CityModel>"""
        with tempfile.TemporaryDirectory() as folder, patch.object(structures, "citygml", return_value=io.StringIO(document)), \
                patch.object(ground, "read_block") as raster:
            raster.return_value.ReadAsArray.return_value = np.array([[930]])
            root = Path(folder)
            structures.prepare(root, 25833, 0, 0)
            data = (root / "structures/25833_0_0.bin").read_bytes()
            self.assertEqual((b"SGB1", 25833, 0, 0), struct.unpack_from("<4siii", data))
            self.assertEqual(16 + 32 * 2, len(data))
            np.testing.assert_allclose(struct.unpack_from("<7fi", data, 16),
                                       (101, 205.5, 930, 942, 10, 5, np.arctan2(8, 6), 1000))

    def test_horizon_preserves_selected_samples_and_inner_seam(self):
        for size, stride, edge in ((512, 4, 1), (1536, 12, 4)):
            grid = np.arange((size + 1)**2, dtype="<f4").reshape(size + 1, size + 1) / 1234
            with tempfile.TemporaryDirectory() as folder, patch.object(ground, "samples", return_value=grid):
                root = Path(folder)
                result = ground.horizon(root, 25832, 691968, 5334272, size)
                data = (root / "horizon" / (result["block"] + ".bin")).read_bytes()
                self.assertEqual((b"SGL1", 25832, 691968, 5334272, size), struct.unpack_from("<4s4i", data))
                self.assertEqual(grid[::stride, ::stride].tobytes(), data[20:20 + 129**2 * 4])
                profiles = np.frombuffer(data, "<f4", offset=20 + 129**2 * 4).reshape(4, -1)
                np.testing.assert_array_equal(profiles, [grid[::edge, 0], grid[::edge, -1],
                                                         grid[0, ::edge], grid[-1, ::edge]])
                with patch.object(ground, "samples", return_value=np.full_like(grid, ground.NODATA)):
                    with self.assertRaises(HTTPError) as error:
                        ground.horizon(root, 25832, 0, 0, size)
                    self.assertEqual(404, error.exception.code)
                    error.exception.close()

    def test_native_windows_keep_sample_bits_and_shared_edges(self):
        def block(source, epsg, e, n):
            ds = gdal.GetDriverByName("MEM").Create("", 1000, 1000, 1, gdal.GDT_Float32)
            samples = (np.arange(1000) + e + (n + 999 - np.arange(1000)[:, None]) * 2) / 123.456
            ds.GetRasterBand(1).WriteArray(samples)
            return ds

        with patch.object(ground, "read_block", side_effect=block):
            first = ground.window(None, 25832, 1024, 1024)
            second = ground.window(None, 25832, 1536, 1024)
        payload = ground.encode(first, 25832, 1024, 1024)
        self.assertEqual((b"SGH1", 25832, 768, 768), struct.unpack_from("<4siii", payload))
        grid = np.frombuffer(payload, "<f4", offset=144).reshape(513, 513)
        self.assertEqual(np.float32(2304 / 123.456), grid[0, 0])
        self.assertEqual(np.float32(3840 / 123.456), grid[-1, -1])
        np.testing.assert_array_equal(grid[:, -1], second[256:-256, 256])
        bounds = np.frombuffer(payload, "<f4", count=32, offset=16).reshape(4, 4, 2)
        np.testing.assert_array_equal(bounds[1, 1], [grid[0, 0], grid[256, 256]])

    def test_coverage_holes_do_not_become_ground(self):
        grid = np.full((1025, 1025), -9999, dtype="<f4")
        grid[500, 500] = 123.456
        data = ground.encode(grid, 25833, 0, 0)
        bounds = np.frombuffer(data, "<f4", count=32, offset=16).reshape(4, 4, 2)
        np.testing.assert_array_equal(bounds[1, 1], [grid[500, 500]] * 2)
        np.testing.assert_array_equal(bounds[0, 0], [-9999] * 2)
        self.assertEqual(-9999, struct.unpack_from("<f", data, 144)[0])

    def test_bavarian_lookup_only_transforms_the_anchor(self):
        [(epsg, x, y)] = ground.candidates(245248, 5336960)
        self.assertEqual(25832, epsg)
        self.assertEqual((691712, 5334528), (round(x / 256) * 256, round(y / 256) * 256))

    def test_project_summit(self):
        self.assertEqual((354683, 5588331), compiler.project(50.429, 12.954))

    def test_clipped_walls_and_ownership(self):
        xml = b"""
        <b:Building xmlns:g="http://www.opengis.net/gml" xmlns:b="http://www.opengis.net/citygml/building/1.0" g:id="house">
            <g:lowerCorner>354249 5586000 950</g:lowerCorner>
            <g:upperCorner>354251 5586010 960</g:upperCorner>
            <b:RoofSurface>
                <g:Polygon>
                    <g:posList>354249 5586000 960 354251 5586010 960 354251 5586000 960 354249 5586000 960</g:posList>
                </g:Polygon>
            </b:RoofSurface>
            <b:WallSurface>
                <g:Polygon>
                    <g:posList>354249 5586000 960 354251 5586000 960 354251 5586000 0 354249 5586000 960</g:posList>
                </g:Polygon>
            </b:WallSurface>
        </b:Building>"""
        heights = np.full((2000, 2000), compiler.MISSING, dtype="<i2")
        heights[1999, 251] = 9501
        [(tile, building)] = compiler.buildings(io.BytesIO(xml), 354000, 5586000, heights)
        self.assertEqual("354250_5586000", tile)
        self.assertTrue(building["adjustedWalls"])
        roof, wall = building["surfaces"]
        self.assertTrue(roof["roof"])
        self.assertEqual([-1, 960, 0, 1, 960, 10, 1, 960, 0], roof["rings"][0]["xyz"])
        self.assertEqual(950.1, wall["rings"][0]["xyz"][7])
        heights[1999, 251] = compiler.MISSING
        [(_, building)] = compiler.buildings(io.BytesIO(xml), 354000, 5586000, heights)
        self.assertEqual([roof], building["surfaces"])

    def test_crops_join_across_seam(self):
        driver = gdal.GetDriverByName("MEM")
        dem = driver.Create("", 2000, 2000, 1, gdal.GDT_Float32)
        band = dem.GetRasterBand(1)
        band.SetNoDataValue(-9999)
        band.Fill(-9999)
        band.WriteArray(np.array([[920.1, 920.2]]), 249, 0)
        photo = driver.Create("", 512, 512, 3)
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            with zipfile.ZipFile(path / "empty.zip", "w") as archive:
                archive.writestr("buildings.xml", "<root/>")
            files = {"lod2": (path / "empty.zip", "buildings.xml"), "dgm1": None, "dop20rgb": None}
            with patch.object(compiler, "raster", side_effect=[dem, photo]):
                tiles = list(compiler.tiles(path, files, 354000, 5586000))
            self.assertEqual(["354000_5587750", "354250_5587750"], [t["id"] for t in tiles])
            left, right = [np.fromfile(path / t["id"] / "height.bin", dtype="<i2") for t in tiles]
            self.assertEqual((62500, 9201, 9202, -32768), (len(left), left[249], right[0], right[1]))

    def test_failed_import_leaves_current_revision_readable(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            pointer = root / "v1/354_5586/current"
            pointer.parent.mkdir(parents=True)
            pointer.write_text("original")
            job = root / "354_5586.job"
            compiler.write_json(job, {"block": [354, 5586]})
            with patch.object(compiler, "fetch", return_value=("url", "hash", None)), \
                    patch.object(compiler, "tiles", side_effect=ValueError("Invalid grid")), \
                    redirect_stderr(io.StringIO()), redirect_stdout(io.StringIO()):
                worker.run_job(root, job)
            self.assertFalse(job.exists())
            self.assertEqual({"error": 503}, json.loads(job.with_suffix(".result").read_text()))
            self.assertEqual("original", pointer.read_text())
            self.assertFalse((pointer.parent / ".staging").exists())

    def test_missing_source_has_distinct_status(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            job = root / "354_5586.job"
            compiler.write_json(job, {"block": [354, 5586]})
            with patch.object(compiler, "fetch", side_effect=HTTPError("", 404, "", {}, None)), \
                    redirect_stderr(io.StringIO()), redirect_stdout(io.StringIO()):
                worker.run_job(root, job)
            self.assertEqual({"error": 404}, json.loads(job.with_suffix(".result").read_text()))
