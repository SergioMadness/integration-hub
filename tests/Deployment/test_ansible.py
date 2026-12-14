import http.client
import json
import os
import socket
import subprocess
import sys
import tarfile
import unittest
from unittest.mock import patch
from pathlib import Path
from tempfile import TemporaryDirectory
from uuid import uuid4

APP = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(APP / "scripts/ansible"))
from bundle import bundle
from compose_bundle import bundle as compose_bundle, export_module
from deployment import CATALOG, commands, parse, windows_proxy


class GitExportTest(unittest.TestCase):
    def test_export_uses_the_locked_commit_instead_of_the_branch_or_working_tree(self):
        with TemporaryDirectory() as tmp:
            root = Path(tmp)
            repo = root / "module"
            repo.mkdir()
            git = ["git", "-C", str(repo), "-c", "user.name=Test", "-c", "user.email=test@example.org",
                   "-c", "commit.gpgsign=false", "-c", "core.autocrlf=false"]
            subprocess.run([*git, "init", "-q"], check=True)
            (repo / "src").mkdir()
            file = repo / "src" / "module.php"
            file.write_text("locked")
            (repo / "composer.json").write_text('{"name":"test/module"}')
            subprocess.run([*git, "add", "composer.json", "src"], check=True)
            subprocess.run([*git, "commit", "-qm", "initial"], check=True)
            ref = subprocess.check_output([*git, "rev-parse", "HEAD"], text=True).strip()
            file.write_text("next")
            subprocess.run([*git, "commit", "-qam", "later"], check=True)
            file.write_text("uncommitted")
            (repo / ".env").write_text("local")
            result = export_module(repo, root / "export", {"test/module": {"source": {"reference": ref}}})
            self.assertEqual(result, ref)
            self.assertEqual((root / "export/src/module.php").read_text(), "locked")
            self.assertFalse((root / "export/.env").exists())


@unittest.skipUnless((APP.parent / "integration-hub/composer.lock").is_file(), "Needs the package workspace")
class AnsibleBundleTest(unittest.TestCase):
    @staticmethod
    def free_port():
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            return sock.getsockname()[1]

    def test_docker_release_is_self_contained_and_secrets_stay_outside_the_archive(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            archive = root / "server.tar"
            config = root / "deployment.yaml"
            config.write_text("modules: [mcp-server, jira, send-data]\n")
            with patch.dict(os.environ, {"COMPOSER_AUTH": "build-secret"}):
                metadata = compose_bundle(archive, domain="example.org", config=config,
                                          certificate="/certs/full.pem", key="/certs/private.pem")
            self.assertEqual(len(metadata["sha256"]), 64)
            with tarfile.open(archive) as source:
                paths = set(source.getnames())
                self.assertTrue({"ihub", "scripts/deployment.py", "app-0/Dockerfile", "app-0/app/artisan",
                                 "app-0/packages/workspace/integration-hub-mcp-server/src/routes.php"} <= paths)
                self.assertFalse(any(set(Path(p).parts) & {".git", ".env", ".ihub", "runtime.env", "secrets.env",
                                                          "auth.json", "vendor", "node_modules"} for p in paths))
                doc = json.load(source.extractfile("compose.json"))
                revisions = json.load(source.extractfile("modules.json"))
                locked = {p["name"]: p for p in json.loads((APP / "composer.lock").read_bytes())["packages"]}
                self.assertEqual(revisions["mcp-server"], locked["professionalweb/integration-hub-mcp-server"]["source"]["reference"])
                self.assertNotIn("build-secret", json.dumps(doc))
                services = doc["services"]
                self.assertEqual(services["web"]["ports"], ["127.0.0.1:8080:80", "80:8081", "443:443"])
                self.assertTrue(all(mount["read_only"] for mount in services["web"]["volumes"]))
                self.assertEqual(services["app-hub"]["env_file"], ["../../runtime.env"])
                self.assertEqual(services["app-hub"]["build"]["secrets"], ["composer_auth"])
                self.assertEqual(services["app-hub"]["environment"]["SESSION_SECURE_COOKIE"], "true")
                self.assertIn("listen 443 ssl", source.extractfile("app-0/nginx.conf").read().decode())
                self.assertIn("migrate --force", services["init"]["command"][-1])

    @unittest.skipUnless(os.environ.get("IHUB_TEST_SERVER") == "1", "Requires a running Docker engine")
    def test_extracted_release_starts_on_a_clean_compose_project(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            project = "ihub-check-" + uuid4().hex[:12]
            port = self.free_port()
            config = root / "deployment.yaml"
            config.write_text("modules: [mcp-server, jira, send-data, default-values]\n")
            archive = root / "server.tar"
            result = compose_bundle(archive, project=project, domain="hub.example.org", port=port, config=config)
            state = root / project
            release = state / "releases" / result["sha256"]
            release.mkdir(parents=True)
            with tarfile.open(archive) as source:
                source.extractall(release, filter="data")
            (state / "runtime.env").write_text("")
            try:
                subprocess.run([sys.executable, "ihub", "up", "--prepared", release.name,
                                "--project", project, "--state-dir", str(root)], cwd=release, check=True,
                               env={**os.environ, "COMPOSE_PROJECT_NAME": project})
                self.assertEqual(json.loads((state / "history.json").read_text()), [release.name])
                if os.name == "nt":
                    # Mirrored WSL networks can publish the port only on the Linux side.
                    container = subprocess.check_output(commands(state, release) + ["-p", project, "ps", "-q", "web"],
                                                        text=True).strip()
                    port = self.free_port()
                    windows_proxy.start(state, port, container)
                for host, path, status in [("hub.example.org", "/", 200), ("cp.hub.example.org", "/login", 200),
                                           ("hub.example.org", "/.well-known/oauth-protected-resource/api/mcp", 200),
                                           ("hub.example.org", "/api/mcp", 401)]:
                    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
                    try:
                        connection.request("POST" if path == "/api/mcp" else "GET", path,
                                           headers={"Host": host, "Connection": "close"})
                        response = connection.getresponse()
                        self.assertEqual(response.status, status, path)
                        if path.startswith("/.well-known"):
                            self.assertEqual(json.load(response)["resource"], "https://hub.example.org/api/mcp")
                    finally:
                        connection.close()
            finally:
                if os.name == "nt":
                    windows_proxy.stop(state)
                if (state / "secrets.env").exists():
                    subprocess.run(commands(state, release) + ["-p", project, "--profile", "setup", "down",
                                                               "--volumes"], check=True)

    def test_monolith_matches_the_all_modules_plan_and_omits_local_state(self):
        with TemporaryDirectory() as directory:
            plan = Path(directory) / "deployment.yaml"
            plan.write_text("modules: all\n", encoding="utf-8")
            expected = parse(plan)
            archive = Path(directory) / "release.tar"
            metadata = bundle(archive)
            self.assertEqual(metadata["operations"], expected["operations"])
            self.assertEqual(metadata, bundle(archive))

            with tarfile.open(archive) as source:
                paths = set(source.getnames())
                packages = {path.split("/")[1] for path in paths if path.startswith("workspace/")}
                self.assertEqual(packages, {CATALOG[key]["directory"] for key in expected["apps"]["hub"]})
                self.assertIn("workspace/integration-hub-code/config/code.php", paths)
                self.assertIn("public/index.php", paths)
                self.assertIn("package-lock.json", paths)
                self.assertFalse(any(path.startswith((".env", "auth.json", "storage/", "vendor/", "node_modules/",
                                                      ".ihub/", "public/build/", "scripts/ansible/")) for path in paths))
                manifest = json.load(source.extractfile("composer.json"))
                self.assertNotIn("vladimir-yuldashev/laravel-queue-rabbitmq", manifest["require"])
