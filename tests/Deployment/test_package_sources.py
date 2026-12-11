import json
import unittest
from pathlib import Path


class PackageSourcesTest(unittest.TestCase):
    def test_application_installs_workflow_packages_from_pinned_git_repositories(self):
        app = Path(__file__).resolve().parents[2]
        manifest = json.loads((app / "composer.json").read_text(encoding="utf-8"))
        lock = json.loads((app / "composer.lock").read_text(encoding="utf-8"))
        repositories = {repo["url"] for repo in manifest["repositories"] if repo.get("type") == "git"}
        locked = {package["name"]: package for package in lock["packages"]}

        for name in manifest["require"]:
            if name.startswith("professionalweb/integration-hub-"):
                with self.subTest(package=name):
                    package = locked[name]
                    self.assertNotIn("dist", package)
                    self.assertEqual(package["source"]["type"], "git")
                    self.assertIn(package["source"]["url"], repositories)
                    self.assertRegex(package["source"]["reference"], r"^[0-9a-f]{40}$")
