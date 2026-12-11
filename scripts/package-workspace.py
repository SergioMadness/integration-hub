"""Build the local Composer repository from sibling Integration Hub packages."""

import hashlib
import io
import json
import zipfile
from pathlib import Path


APP = Path(__file__).resolve().parents[1]
PACKAGES = ("amocrm", "db", "google-docs", "send-data", "messenger", "yandex-metrika")
RUNTIME_DIRS = ("config", "database", "resources", "src")


def runtime_files(root):
    yield root / "composer.json"
    yield from sorted(root.glob("LICENSE*"))
    for directory in RUNTIME_DIRS:
        for path in sorted((root / directory).rglob("*")):
            relative = path.relative_to(root)
            if path.is_symlink() or any(part.startswith(".") or part in {"vendor", "node_modules", "__pycache__"} for part in relative.parts):
                continue
            if path.is_file():
                if path.suffix not in {".php", ".js", ".py"}:
                    raise ValueError(f"Review the new runtime resource before packaging: {path}")
                yield path


def archive(root):
    data = io.BytesIO()
    with zipfile.ZipFile(data, "w") as output:
        for path in runtime_files(root):
            entry = zipfile.ZipInfo(path.relative_to(root).as_posix())
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            output.writestr(entry, path.read_bytes().replace(b"\r\n", b"\n"))
    return data.getvalue()


def main():
    destination = APP / "packages"
    destination.mkdir(exist_ok=True)
    packages = {}
    for suffix in PACKAGES:
        root = APP.parent / f"integration-hub-{suffix}"
        metadata = json.loads((root / "composer.json").read_text(encoding="utf-8"))
        content = archive(root)
        filename = root.name + ".zip"
        (destination / filename).write_bytes(content)
        metadata.update(version="dev-develop", dist={
            "type": "zip",
            "url": f"packages/{filename}",
            "reference": hashlib.sha256(content).hexdigest(),
            "shasum": hashlib.sha1(content).hexdigest(),
        })
        packages[metadata["name"]] = {metadata["version"]: metadata}
    index = json.dumps({"packages": packages}, ensure_ascii=False, indent=2) + "\n"
    (destination / "packages.json").write_text(index, encoding="utf-8", newline="\n")


if __name__ == "__main__":
    main()
