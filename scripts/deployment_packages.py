"""Stage a closed Composer repository for a deployment image.

The host locks pin third-party packages. Workspace libraries are built from
the checked-out source, including local fixes. Composer validates the full
dependency graph on the target PHP platform when it generates the image lock.
"""

import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path
from urllib.parse import urlsplit


SHARED = ("common", "db", "connections", "supervisor")
RUNTIME_DIRS = ("src", "config", "resources", "database")
RABBITMQ = "vladimir-yuldashev/laravel-queue-rabbitmq"


def read_json(path):
    return json.loads(path.read_text(encoding="utf-8-sig"))


def write_json(path, data):
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8", newline="\n")


def package_selection(workspace, modules, *, rabbitmq=False):
    """Resolve local modules and find the locked external dependency closure."""
    workspace = Path(workspace)
    host = read_json(workspace / "ihub.local/composer.json")
    locks = [workspace / "ihub.local/composer.lock", workspace / "integration-hub/composer.lock",
             Path(__file__).with_name("deployment_dependencies.json")]
    if extra_lock := os.environ.get("IHUB_DEPENDENCY_LOCK"):
        locks.insert(0, Path(extra_lock).expanduser().resolve())

    available = {}
    lock_dirs = {}
    for lock in locks:
        for package in read_json(lock)["packages"]:
            name = package["name"]
            if name not in available:
                available[name] = package
                lock_dirs[name] = lock.parent

    local = {}
    by_directory = {}
    for manifest in sorted(workspace.glob("integration-hub-*/composer.json")):
        package = read_json(manifest)
        name = package["name"]
        available[name] = dict(package, version="dev-develop")
        local[name] = manifest.parent
        by_directory[manifest.parent.name] = name

    requirements = {k: v for k, v in host["require"].items()
                    if not k.startswith(("professionalweb/integration-hub-", "cbs/integration-hub-"))}
    requirements["predis/predis"] = available["predis/predis"]["version"]
    for module in [*modules, *("integration-hub-" + suffix for suffix in SHARED)]:
        name = by_directory.get(module, module)
        if name not in local:
            raise ValueError(f"Unknown workspace package: {module}")
        requirements[name] = "dev-develop"
    if rabbitmq:
        requirements[RABBITMQ] = available[RABBITMQ]["version"]

    # Laravel supplies the separate illuminate/* packages. Honour other
    # declared virtual packages in the same way and let the solver check versions.
    providers = {}
    for name, package in available.items():
        for virtual in (*package.get("provide", {}), *package.get("replace", {})):
            providers.setdefault(virtual, name)

    selected = {}
    missing = set()
    extensions = set()
    pending = [(name, host["name"]) for name in requirements]
    while pending:
        name, parent = pending.pop()
        if name.startswith("ext-"):
            extensions.add(name)
            continue
        if "/" not in name and (name.startswith(("php-", "lib-", "composer-")) or name == "php"):
            continue
        if name not in available:
            name = providers.get(name, name)
        if name in selected:
            continue
        if name.startswith(("professionalweb/integration-hub-", "cbs/integration-hub-")) and name not in local:
            missing.add(f"{parent} requires the missing workspace package {name}")
            continue
        if name not in available:
            missing.add(f"{parent} requires {name}")
            continue
        package = available[name]
        selected[name] = package
        pending.extend((dependency, name) for dependency in package.get("require", {}))
    if missing:
        raise ValueError("Missing compatible locked dependencies:\n  " + "\n  ".join(sorted(missing))
                         + "\nSet IHUB_DEPENDENCY_LOCK to a Laravel 13 compatible Composer lock.")
    return host, requirements, selected, local, lock_dirs, sorted(extensions)


def archive_package(source, destination):
    paths = [source / "composer.json", *source.glob("LICENSE*")]
    for directory in RUNTIME_DIRS:
        paths.extend((source / directory).rglob("*"))
    with zipfile.ZipFile(destination, "w") as archive:
        for path in sorted(paths):
            relative = path.relative_to(source)
            if path.is_symlink() or any(part.startswith(".") or part in {"node_modules", "vendor", "__pycache__"}
                                        for part in relative.parts):
                continue
            if path.is_file():
                entry = zipfile.ZipInfo(relative.as_posix())
                entry.create_system = 3
                entry.external_attr = 0o100644 << 16
                archive.writestr(entry, path.read_bytes(), compress_type=zipfile.ZIP_DEFLATED)
    data = destination.read_bytes()
    return {
        "type": "zip", "url": f"deployment-packages/{destination.name}",
        "reference": hashlib.sha256(data).hexdigest(), "shasum": hashlib.sha1(data).hexdigest(),
    }


def composer_cache_dir():
    if configured := os.environ.get("COMPOSER_CACHE_DIR"):
        return Path(configured).expanduser()
    if os.name == "nt" and os.environ.get("LOCALAPPDATA"):
        return Path(os.environ["LOCALAPPDATA"]) / "Composer"
    if sys.platform == "darwin":
        return Path.home() / "Library/Caches/composer"
    return Path(os.environ.get("XDG_CACHE_HOME", Path.home() / ".cache")) / "composer"


def stage_cached_dist(package, destination):
    """Use verified local archives when an SDK's GitHub distribution is private."""
    name = package["name"]
    checksums = package.pop("x-ihub-cache-sha256", [])
    mirror_root = os.environ.get("IHUB_DEPENDENCY_MIRRORS")
    if not checksums and not mirror_root:
        return False
    cache = composer_cache_dir()
    if checksums:
        for archive in sorted((cache / "files" / name).glob("*.zip")):
            data = archive.read_bytes()
            if hashlib.sha256(data).hexdigest() in checksums:
                destination.write_bytes(data)
                return True

    # git archive exports only the pinned tree, never a working directory, git
    # configuration, remotes or credentials. Verify the full commit beforehand.
    source = package.get("source", {})
    reference = source.get("reference", "")
    if (not re.fullmatch(r"[0-9a-f]{40}", reference)
            or reference != package.get("dist", {}).get("reference") or not shutil.which("git")):
        return False
    mirrors = []
    if mirror_root:
        mirrors.append(Path(mirror_root).expanduser() / (name + ".git"))
    if checksums:
        basename = source["url"].rsplit("/", 1)[-1]
        mirrors.extend(sorted((cache / "vcs").glob("*-" + basename)))
    for mirror in mirrors:
        if not mirror.is_dir():
            continue
        git = ["git", "-c", "core.autocrlf=false", "-C", str(mirror)]
        commit = subprocess.run([*git, "rev-parse", "--verify", reference + "^{commit}"],
                                capture_output=True, text=True)
        if commit.returncode or commit.stdout.strip() != reference:
            continue
        subprocess.run([*git, "archive", "--format=zip", "--prefix=package/",
                        "--output=" + str(destination.resolve()), reference], check=True)
        return True
    return False


def stage_packages(workspace, destination, modules, *, rabbitmq=False):
    host, requirements, selected, local, lock_dirs, extensions = package_selection(
        workspace, modules, rabbitmq=rabbitmq
    )
    destination = Path(destination)
    repository = destination / "deployment-packages"
    repository.mkdir(parents=True, exist_ok=True)
    packages = {}
    for name, metadata in sorted(selected.items()):
        package = metadata.copy()
        archive_name = name.replace("/", "--") + ".zip"
        if name in local:
            package["dist"] = archive_package(local[name], repository / archive_name)
        else:
            dist = package.get("dist", {}).copy()
            url = urlsplit(dist.get("url", ""))
            if not url.scheme and url.path and dist.get("shasum"):
                src = lock_dirs[name] / url.path
                if hashlib.sha1(src.read_bytes()).hexdigest() != dist["shasum"]:
                    raise ValueError(f"Incorrect archive checksum for {name}")
                shutil.copyfile(src, repository / archive_name)
                dist["url"] = f"deployment-packages/{archive_name}"
            elif url.scheme != "https" or url.username or url.password or not (dist.get("reference") or dist.get("shasum")):
                raise ValueError(f"{name} requires a pinned HTTPS dist or a checksummed local archive")
            elif stage_cached_dist(package, repository / archive_name):
                dist["url"] = f"deployment-packages/{archive_name}"
                dist["shasum"] = hashlib.sha1((repository / archive_name).read_bytes()).hexdigest()
            package["dist"] = dist
        for key in ("source", "repositories", "scripts", "require-dev", "autoload-dev"):
            package.pop(key, None)
        packages[name] = {package["version"]: package}
    write_json(repository / "packages.json", {"packages": packages})
    manifest = {
        "name": host["name"], "type": "project",
        "repositories": [{"type": "composer", "url": "deployment-packages"}, {"packagist.org": False}],
        "require": dict(sorted(requirements.items())), "autoload": host["autoload"],
        "minimum-stability": "dev", "prefer-stable": True,
        "config": {"preferred-install": "dist", "allow-plugins": host["config"]["allow-plugins"]},
    }
    write_json(destination / "composer.json", manifest)
    return extensions
