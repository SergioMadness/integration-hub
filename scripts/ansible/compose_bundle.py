"""Prepare Docker build contexts on the controller without copying credentials."""

import argparse
import json
import re
import shutil
import subprocess
import tarfile
import tempfile
from pathlib import Path, PurePosixPath

from bundle import write_archive
from deployment import APP, CATALOG, build_sets, name, parse, stage
from deployment_packages import RUNTIME_DIRS, read_json, write_json


def export_module(repo, destination, locked):
    package = read_json(repo / "composer.json")["name"]
    revision = locked[package]["source"]["reference"] if package in locked else "HEAD"
    if revision != "HEAD" and not re.fullmatch("[0-9a-f]{40}", revision):
        raise ValueError(f"Invalid Git reference for {package}")
    git = ["git", "-c", "core.autocrlf=false", "-C", str(repo)]
    commit = subprocess.check_output([*git, "rev-parse", "--verify", revision + "^{commit}"], text=True).strip()
    with tempfile.TemporaryFile() as stream:
        subprocess.run([*git, "archive", "--format=tar", commit], stdout=stream, check=True)
        stream.seek(0)
        with tarfile.open(fileobj=stream) as archive:
            for entry in archive:
                path = PurePosixPath(entry.name)
                if not entry.isfile() or path.is_absolute() or ".." in path.parts or "\\" in entry.name:
                    continue
                if path.parts[0] not in RUNTIME_DIRS and path.name != "composer.json" and not path.name.startswith("LICENSE"):
                    continue
                target = destination / path
                target.parent.mkdir(exist_ok=True, parents=True)
                with archive.extractfile(entry) as source, target.open("wb") as output:
                    shutil.copyfileobj(source, output)
    if read_json(destination / "composer.json")["name"] != package:
        raise ValueError(f"Package name changed at {commit} in {repo.name}")
    return commit


def bundle(output, *, domain, project="ihub", config=APP / "deployment.yaml", port=8080,
           certificate=None, key=None):
    name(project, "project")
    if not re.fullmatch(r"(?:[a-z0-9][a-z0-9-]*\.)+[a-z0-9-]+", domain) or not 1024 <= port <= 65535:
        raise ValueError("Expected a public domain and a loopback port between 1024 and 65535")
    plan = parse(config.resolve())
    if plan["environment_file"] or plan["service_files"]:
        raise ValueError("Use ihub_environment in the server inventory instead of controller env files")
    plan.update(url=f"https://{domain}", bind="127.0.0.1", port=port, environment_file="../../runtime.env")
    if certificate or key:
        if not all(p and re.fullmatch(r"/[a-zA-Z0-9_./-]+", p) for p in (certificate, key)):
            raise ValueError("Both TLS paths must be absolute server paths")
        plan["tls"] = {"fullchain.pem": certificate, "privkey.pem": key}
    selected, _ = build_sets(plan)
    locked = {p["name"]: p for p in read_json(APP / "composer.lock")["packages"]}
    with tempfile.TemporaryDirectory() as temporary:
        root = Path(temporary)
        modules = root / "modules"
        revisions = {}
        for module in sorted(selected):
            directory = CATALOG[module]["directory"]
            revisions[module] = export_module(APP.parent / directory, modules / directory, locked)
        release = stage(plan, root, project, module_root=modules)
        write_json(release / "modules.json", revisions)
        # Reuse the local CLI's activation, migration, health and rollback logic.
        (release / "scripts").mkdir()
        for file in ("ihub", "scripts/deployment.py", "scripts/monitoring.py", "scripts/deployment_catalog.json", "scripts/windows_proxy.py"):
            shutil.copyfile(APP / file, release / file)
        return {"sha256": write_archive(release, output), "modules": sorted(selected)}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--domain", required=True)
    parser.add_argument("--project", default="ihub")
    parser.add_argument("--config", type=Path, default=APP / "deployment.yaml")
    parser.add_argument("--port", type=int, default=8080)
    parser.add_argument("--certificate")
    parser.add_argument("--key")
    print(json.dumps(bundle(**vars(parser.parse_args()))))
