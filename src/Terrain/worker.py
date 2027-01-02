"""One persistent consumer per Farah data volume. Pending jobs survive restarts."""

from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
from pathlib import Path
import sys
import time
import traceback
from urllib.error import HTTPError

from compiler import BLOCK, SIZE, compile_block, project, write_json
import ground
import structures

ROOT = Path("data/terrain").resolve()


def process(root, job):
    request = json.loads(job.read_text())
    if "structures" in request:
        return structures.prepare(root, *request["structures"])
    if "ground" in request:
        return ground.prepare(root, *request["ground"])
    if "horizon" in request:
        return ground.horizon(root, *request["horizon"])
    tile = None
    if "at" in request:
        x, y = project(*request["at"])
        tile = f"{x - x % SIZE}_{y - y % SIZE}"
        east, north = x // BLOCK * 2, y // BLOCK * 2
    else:
        east, north = request["block"]
    result = compile_block(root, east, north, request.get("refresh", False))
    entries = result["tiles"]
    return {"block": result["block"], "tile": tile, "revision": result["revision"],
            "tiles": len(entries), "buildings": sum(t["buildingCount"] for t in entries)}


def run_job(root, job):
    cli = job.stem.startswith("cli-")
    print(f"Processing {job.stem}")
    try:
        result = process(root, job)
        print(f"Published {result['block']} @ {result.get('revision', 'SGH1')} ({result['tiles']} tiles)")
    except Exception as error:
        missing = isinstance(error, HTTPError) and error.code == 404
        result = {"error": 404 if missing else 503}
        traceback.print_exc()

    if cli or "error" in result:
        temp = job.with_suffix(".tmp")
        write_json(temp, result)
        temp.replace(job.with_suffix(".result"))
    job.unlink()


def code_version():
    return tuple(Path(__file__).with_name(name).stat().st_mtime_ns for name in ("worker.py", "compiler.py", "ground.py", "structures.py", "meshes.py"))


def main():
    queue = ROOT / "queue"
    queue.mkdir(parents=True, exist_ok=True)
    version = code_version()
    with (queue / "worker.lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        print(f"Watching {queue}")
        # Large CityGML transfers must not block ground requests.
        pool = ThreadPoolExecutor(max_workers=1)
        building = None
        while True:
            if building is not None and building.done():
                building.result()
                building = None
            # Jenkins replaces src on the shared app volume during publication.
            if code_version() != version:
                pool.shutdown()
                os.execv(sys.executable, [sys.executable, "-Bu", __file__])
            if building is None:
                job = min(queue.glob("structures-*.job"), key=lambda file: file.stat().st_mtime_ns, default=None)
                if job:
                    building = pool.submit(run_job, ROOT, job)
            terrain = (file for file in queue.glob("*.job") if not file.name.startswith("structures-"))
            job = min(terrain, key=lambda file: file.stat().st_mtime_ns, default=None)
            if job:
                run_job(ROOT, job)
            else:
                time.sleep(1)


if __name__ == "__main__":
    main()
