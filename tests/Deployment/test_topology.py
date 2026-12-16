import sys
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
from deployment import build_sets, compose, nginx, parse


class TopologyTest(unittest.TestCase):
    def config(self, text):
        with TemporaryDirectory() as tmp:
            path = Path(tmp) / "deployment.yaml"
            path.write_text(text, encoding="utf-8")
            return parse(path)

    def spec(self, plan):
        selected, groups = build_sets(plan)
        sets = {tuple(sorted(group)) for group in [selected, *groups.values()]}
        variants = {group: f"app-{index}" for index, group in enumerate(sorted(sets))}
        return compose(plan, "test", variants, variants | {"web": "nginx"}, False)

    def test_monitoring_uses_a_private_scrape_port_and_loopback_dashboard(self):
        basic = self.config("modules: [mapper]")
        self.assertNotIn("grafana", self.spec(basic)["services"])
        self.assertNotIn("IHUB_INTERNAL_METRICS", nginx(basic))
        enabled = self.config("modules: [mapper]\nservices: {worker: {modules: [mapper]}}\nmonitoring: true\ngrafana_port: 3333")
        spec = self.spec(enabled)
        services = spec["services"]
        self.assertEqual(services["grafana"]["ports"], ["127.0.0.1:3333:3000"])
        self.assertNotIn("ports", services["prometheus"])
        self.assertNotIn("ports", services["node-exporter"])
        self.assertIn("rabbitmq:15692", spec["configs"]["prom-config"]["content"])
        self.assertIn("web:8082", spec["configs"]["prom-config"]["content"])
        self.assertEqual(nginx(enabled).count("IHUB_INTERNAL_METRICS"), 1)
        for invalid in ["monitoring: 1", "monitoring: true\ngrafana_port: 8080"]:
            with self.assertRaises(ValueError):
                self.config("modules: [mapper]\n" + invalid)

    def test_shared_infrastructure_is_conditional(self):
        plan = self.config("modules: [default-values]")
        services = self.spec(plan)["services"]
        self.assertTrue({"app-hub", "worker-hub", "postgres", "web", "init", "scheduler"} <= services.keys())
        self.assertFalse({"rabbitmq", "redis", "sandbox"} & services.keys())
        self.assertEqual(services["worker-hub"]["environment"]["QUEUE_CONNECTION"], "database")

    def test_split_callback_and_queues_use_the_same_owner(self):
        plan = self.config("modules: [default-values, messenger]\nservices: {delivery: {modules: [messenger]}}")
        self.assertEqual(plan["operations"]["telegram-send"], "delivery")
        services = self.spec(plan)["services"]
        self.assertTrue({"app-delivery", "worker-delivery", "rabbitmq"} <= services.keys())
        self.assertIn("--queue=ihub.delivery", services["worker-delivery"]["command"])
        self.assertIn("location ^~ /api/v1/tg/ {\n        set $backend app-delivery:9000;", nginx(plan))
        self.assertNotIn("messenger", build_sets(plan)[1]["hub"])
        self.assertNotIn("ports", services["rabbitmq"])

    def test_legacy_module_names_resolve_to_messenger(self):
        current = self.config("modules: [messenger]\nservices: {delivery: {modules: [messenger]}}")
        for alias in ("telegram", "messager"):
            with self.subTest(alias=alias):
                legacy = self.config(f"modules: [{alias}]\nservices: {{delivery: {{modules: [{alias}]}}}}")
                self.assertEqual(legacy, current)
                with self.assertRaisesRegex(ValueError, "Duplicate module"):
                    self.config(f"modules: [{alias}, messenger]")

    def test_invalid_assignments_fail_before_docker(self):
        for services in [
            "{system: {modules: [messenger]}}",
            "{a: {modules: [messenger]}, b: {modules: [messenger]}}",
            "{a: {modules: [messenger]}, a: {modules: [messenger]}}",
            "{a: {modules: [unknown]}}",
            "{a: {modules: [supervisor]}}",
        ]:
            with self.subTest(services=services), self.assertRaises(ValueError):
                self.config("modules: [messenger]\nservices: " + services)

    def test_only_the_owner_receives_the_code_sandbox_client(self):
        plan = self.config("modules: [code]\nservices: {runner: {modules: [code]}}")
        services = self.spec(plan)["services"]
        self.assertNotIn("DOCKER_CERT_PATH", services["app-hub"]["environment"])
        self.assertIn("sandbox-client:/certs/client:ro", services["worker-runner"]["volumes"])
        self.assertNotIn("ports", services["sandbox"])

    def test_https_origin_is_preserved_by_the_gateway(self):
        plan = self.config("modules: [messenger]\nurl: https://example.test")
        self.assertIn("fastcgi_param HTTPS on;", nginx(plan))

    def test_mcp_discovery_reaches_the_hub_before_hidden_files_are_denied(self):
        plan = self.config("modules: [mcp-server]")
        self.assertIn("mcp-server", build_sets(plan)[1]["hub"])
        config = nginx(plan)
        self.assertLess(config.index(r"^/\.well-known/(oauth-authorization-server|oauth-protected-resource(/api/mcp)?)$"),
                        config.index(r"location ~ /\."))
