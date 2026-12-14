"""Package the monolith on the controller without exporting the working tree."""

import hashlib
import json
import sys
import tarfile
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from deployment import APP, CATALOG, copy_application
from deployment_packages import stage_packages


def write_archive(root, output):
    # Stable archive metadata makes identical deployments share the same release.
    with tarfile.open(output, "w") as archive:
        for file in sorted(root.rglob("*")):
            if file.is_file():
                info = tarfile.TarInfo(file.relative_to(root).as_posix())
                info.size = file.stat().st_size
                with file.open("rb") as stream:
                    archive.addfile(info, stream)
    with output.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def bundle(output):
    modules = [module for module in CATALOG.values() if module["role"] != "legacy"]
    operations = {op: "hub" for module in modules for op in module["operations"]}
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory) / "app"
        copy_application(root)
        stage_packages(APP.parent, root, [module["directory"] for module in modules])
        return {"sha256": write_archive(root, output), "operations": operations}


if __name__ == "__main__":
    print(json.dumps(bundle(Path(sys.argv[1]))))
