"""Run in the GDAL service with python3 -B -m unittest discover -s tests."""

from contextlib import redirect_stderr, redirect_stdout
import io
import json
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
import worker


class TerrainTest(unittest.TestCase):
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
