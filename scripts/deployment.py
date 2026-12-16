"""Build and run Integration Hub topologies from a workspace of Composer packages."""

import argparse
import base64
from contextlib import contextmanager
import hashlib
import http.client
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
from urllib.parse import urlsplit

import windows_proxy

try:
    import yaml
except ImportError:
    sys.exit("Install the YAML reader: python -m pip install -r scripts/requirements-deployment.txt")


APP = Path(__file__).resolve().parents[1]
CATALOG = json.loads((APP / "scripts/deployment_catalog.json").read_text())
NAME = re.compile(r"[a-z][a-z0-9-]{0,38}[a-z0-9]|[a-z]")
CATALOG_PATH = "/var/www/html/storage/deployment/catalog.json"
OPERATIONS_VOLUME = "catalog:/var/www/html/storage/deployment"
READY = {"condition": "service_healthy"}
PG = "postgres:16-alpine@sha256:3c5c8892d184f738f4fe282d14ddaa613a38f00f4189d2d94725ebe6f2909ddb"
MQ = "rabbitmq:3.13-alpine@sha256:d7af1c87c5f1eda13fcfca06db452bf3aeab6619fc3358b68535c0c02c4e52bc"
REDIS = "redis:7-alpine@sha256:520775a41a63e77e06c73e35d2fd9cc15921a609516818796b4ecbb813078bc7"
DOCKER = "docker:28-dind@sha256:2a232a42256f70d78e3cc5d2b5d6b3276710a0de0596c145f627ecfae90282ac"
CLI = "docker:28-cli@sha256:625d9431a9f54c5a2bc90f24f0e1c3d55b1349fd857dd85035f98c2c9acbdd4d"


class UniqueKeys(yaml.SafeLoader):
    def construct_mapping(self, node, deep=False):
        result = super().construct_mapping(node, deep)
        if len(result) != len(node.value):
            raise ValueError(f"Duplicate configuration key near line {node.start_mark.line + 1}")
        return result


def fields(value, allowed, label):
    if not isinstance(value, dict) or set(value) - set(allowed):
        raise ValueError(f"{label} expects a mapping with these keys: {', '.join(allowed)}")
    return value


def name(value, label):
    if not isinstance(value, str) or not NAME.fullmatch(value):
        raise ValueError(f"Invalid {label}: use a lowercase DNS name (1–40 characters)")
    return value


def module_list(value):
    if not isinstance(value, list) or not all(isinstance(item, str) for item in value):
        raise ValueError("modules must be a list of module names or top-level 'all'")
    value = ["messenger" if module in ("telegram", "messager") else module for module in value]
    if len(value) != len(set(value)):
        raise ValueError("Duplicate module in list")
    for module in value:
        if module not in CATALOG or CATALOG[module]["role"] == "legacy":
            raise ValueError(f"Unsupported module {module!r} for the workflow editor host")
    return set(value)


def environment_path(value, config):
    if value is None:
        return None
    if not isinstance(value, str) or not (config.parent / value).is_file():
        raise ValueError("environment_file must point to an existing Laravel environment file")
    return str((config.parent / value).resolve())


def parse(config):
    doc = yaml.load(config.read_text(encoding="utf-8"), Loader=UniqueKeys)
    fields(doc, ["modules", "default_application", "services", "url", "bind", "port", "cache", "environment_file", "monitoring", "grafana_port"], "deployment")
    hub = name(doc.get("default_application", "hub"), "default application")
    selected = {m for m, data in CATALOG.items() if data["role"] != "legacy"} if doc.get("modules") == "all" else module_list(doc.get("modules"))
    selected.update(m for m, data in CATALOG.items() if data["role"] in {"core", "shared"})
    selected.add("api")
    pending = list(selected)
    while pending:
        for dependency in CATALOG[pending.pop()].get("requires", []):
            if dependency not in selected:
                selected.add(dependency)
                pending.append(dependency)
    apps = {hub: set(selected)}
    service_files = {}
    services = doc.get("services", {})
    if not isinstance(services, dict):
        raise ValueError("services must be a mapping of service names to modules")
    for service, spec in services.items():
        name(service, "service")
        if service == hub:
            raise ValueError(f"{hub} is already the main application")
        if service == "system":
            raise ValueError("Service name 'system' is reserved for the supervisor queue ihub.system")
        fields(spec, ["modules", "environment_file"], service)
        if "environment_file" in spec:
            service_files[service] = environment_path(spec["environment_file"], config)
        modules = module_list(spec.get("modules"))
        if not modules:
            raise ValueError(f"No modules assigned to {service}")
        for module in sorted(modules):
            if module not in apps[hub] or CATALOG[module]["role"] != "module":
                raise ValueError(f"{module} must be selected, detachable, and assigned to just one application")
        apps[service] = modules
        apps[hub] -= modules
    port = doc.get("port", 8080)
    if type(port) is not int or not 1 <= port <= 65535:
        raise ValueError("port must be an integer between 1 and 65535")
    bind = str(ipaddress.IPv4Address(doc.get("bind", "127.0.0.1")))
    url = doc.get("url", f"http://localhost:{port}")
    parts = urlsplit(url)
    if parts.scheme not in ("http", "https") or not parts.hostname or parts.username or parts.password or parts.path not in ("", "/") or parts.query or parts.fragment:
        raise ValueError("url must be the public HTTP(S) origin of the installation")
    cache = doc.get("cache", "database")
    if cache not in ("database", "redis"):
        raise ValueError("cache must be database or redis")
    monitoring = doc.get("monitoring", False)
    grafana_port = doc.get("grafana_port", 3000)
    if type(monitoring) is not bool or type(grafana_port) is not int or not 1 <= grafana_port <= 65535 or (monitoring and grafana_port == port):
        raise ValueError("Use a boolean monitoring flag and a separate valid grafana_port")
    return {"monitoring": monitoring, "grafana_port": grafana_port, "hub": hub, "apps": {k: sorted(v) for k, v in apps.items()},
            "operations": {op: app for app, modules in apps.items() for m in sorted(modules) for op in CATALOG[m]["operations"]},
            "cache": cache, "bind": bind, "port": port, "url": url.rstrip("/"),
            "environment_file": environment_path(doc.get("environment_file"), config), "service_files": service_files}


def build_sets(plan):
    apps = plan["apps"]
    selected = set().union(*apps.values())
    groups = {app: set(modules) for app, modules in apps.items()}
    groups[plan["hub"]].update(m for m in selected if CATALOG[m].get("editor_dependency"))
    return selected, groups


def nginx(plan):
    https = "        fastcgi_param HTTPS on;\n" if urlsplit(plan["url"]).scheme == "https" else ""
    redirect = ""
    tls = ""
    if plan.get("tls"):
        # Port 80 inside the container stays available for loopback health probes.
        redirect = "server {\n    listen 8081;\n    return 308 https://$host$request_uri;\n}\n"
        tls = ("    listen 443 ssl;\n    ssl_certificate /etc/nginx/tls/fullchain.pem;\n"
               "    ssl_certificate_key /etc/nginx/tls/privkey.pem;\n")
    def handler(service):
        return (f"set $backend app-{service}:9000;\n        include fastcgi_params;\n"
                "        fastcgi_param SCRIPT_FILENAME /var/www/html/public/index.php;\n"
                "        fastcgi_param SCRIPT_NAME /index.php;\n        fastcgi_param HTTP_PROXY \"\";\n"
                + https + "        fastcgi_read_timeout 200s;\n        fastcgi_pass $backend;")
    locations = []
    for service, modules in plan["apps"].items():
        if service != plan["hub"]:
            for module in modules:
                for route in CATALOG[module].get("http", []):
                    match = "^~" if route.endswith("/") else "="
                    locations.append(f"    location {match} {route} {{\n        {handler(service)}\n    }}")
    if plan.get("monitoring"):
        redirect += ("server {\n    listen 8082;\n    resolver 127.0.0.11 ipv6=off valid=10s;\n"
                     "    location = /metrics {\n        fastcgi_param IHUB_INTERNAL_METRICS 1;\n        "
                     + handler(plan["hub"]) + "\n    }\n    location / { return 404; }\n}\n")
    return redirect + """server {
    listen 80 default_server;
""" + tls + """    server_name _;
    client_max_body_size 16m;
    root /var/www/html/public;
    resolver 127.0.0.11 ipv6=off valid=10s;
    location ~ ^/\\.well-known/(oauth-authorization-server|oauth-protected-resource(/api/mcp)?)$ { try_files $uri @hub; }
    location ~ /\\. { return 404; }
    location ~ \\.php(?:/|$) { return 404; }
    location /build/ { try_files $uri =404; }
    location / { try_files $uri @hub; }
""" + "\n".join(locations) + "\n    location = / {\n        " + handler(plan["hub"]) + "\n    }\n    location @hub {\n        " + handler(plan["hub"]) + "\n    }\n}\n"


def health(*test, interval="5s", retries=30):
    return {"test": list(test), "interval": interval, "timeout": "5s", "retries": retries, "start_period": "5s"}


def infrastructure(plan):
    db_auth = {"POSTGRES_USER": "ihub", "POSTGRES_DB": "ihub", "POSTGRES_PASSWORD": "${IHUB_DB_PASSWORD:?}"}
    services = {"postgres": {"image": PG, "restart": "unless-stopped", "environment": db_auth,
                            "volumes": ["postgres:/var/lib/postgresql/data"],
                            "healthcheck": health("CMD", "pg_isready", "-U", "ihub", "-d", "ihub")}}
    if len(plan["apps"]) > 1:
        services["rabbitmq"] = {"image": MQ, "restart": "unless-stopped", "hostname": "rabbitmq",
                                "environment": {"RABBITMQ_DEFAULT_USER": "ihub", "RABBITMQ_DEFAULT_PASS": "${IHUB_MQ_PASSWORD:?}"},
                                "volumes": ["rabbitmq:/var/lib/rabbitmq"],
                                "healthcheck": health("CMD", "rabbitmq-diagnostics", "-q", "ping")}
    if plan["cache"] == "redis":
        services["redis"] = {"image": REDIS, "restart": "unless-stopped", "volumes": ["redis:/data"],
                             "healthcheck": health("CMD", "redis-cli", "ping")}
    return services


def compose(plan, project, variants, versions, auth):
    hub = plan["hub"]
    services = infrastructure(plan)
    volumes = {key: {} for key in services} | {"catalog": {}, "storage": {}}
    depends = {key: READY for key in services}
    split = len(plan["apps"]) > 1
    queue = "rabbitmq" if split else "database"
    env = {"APP_NAME": "Integration Hub", "APP_ENV": "production", "APP_DEBUG": "false",
           "APP_KEY": "${IHUB_APP_KEY:?}", "APP_URL": plan["url"], "LOG_CHANNEL": "stderr",
           "DB_CONNECTION": "pgsql", "DB_HOST": "postgres", "DB_DATABASE": "ihub", "DB_USERNAME": "ihub",
           "SESSION_DRIVER": "database", "SESSION_SECURE_COOKIE": str(plan["url"].startswith("https://")).lower(),
           "DB_PASSWORD": "${IHUB_DB_PASSWORD:?}", "CACHE_STORE": plan["cache"], "REDIS_HOST": "redis",
           "REDIS_CLIENT": "predis", "QUEUE_CONNECTION": queue, "DB_QUEUE": "ihub.system",
           "DB_QUEUE_RETRY_AFTER": "240", "NEW_EVENT_CONNECTION": queue, "NEW_EVENT_QUEUE": "ihub.system",
           "SUPERVISOR_CONNECTION": queue, "SUPERVISOR_QUEUE": "ihub.system",
           "RABBITMQ_HOST": "rabbitmq", "RABBITMQ_PORT": "5672", "RABBITMQ_USER": "ihub",
           "RABBITMQ_PASSWORD": "${IHUB_MQ_PASSWORD:?}", "RABBITMQ_VHOST": "/", "RABBITMQ_QUEUE": "ihub.system",
           "IHUB_HUB": hub, "IHUB_DEPLOYMENT": "true", "IHUB_CATALOG_PATH": CATALOG_PATH,
           "IHUB_OPERATIONS": json.dumps(plan["operations"], separators=(",", ":"), sort_keys=True)}
    if plan.get("monitoring") and urlsplit(plan["url"]).hostname in ("localhost", "127.0.0.1"):
        env["METRICS_GRAFANA_URL"] = f"http://127.0.0.1:{plan['grafana_port']}"
    selected, groups = build_sets(plan)
    sandbox_env = {"DOCKER_HOST": "tcp://sandbox:2376", "DOCKER_TLS_VERIFY": "1", "DOCKER_CERT_PATH": "/certs/client"}
    if "code" in selected:
        # Guest containers run in remapped user namespaces with cgroup limits.
        # Only the code executor has a client certificate for this separate daemon.
        volumes.update({"sandbox-data": {}, "sandbox-client": {}})
        services["sandbox"] = {"image": DOCKER, "restart": "unless-stopped", "privileged": True,
                               "command": ["--userns-remap=default"], "networks": ["sandbox"],
                               "mem_limit": "1g", "pids_limit": 512, "cpus": 2,
                               "environment": {"DOCKER_TLS_CERTDIR": "/certs", "DOCKER_TLS_SAN": "DNS:sandbox"},
                               "volumes": ["sandbox-data:/var/lib/docker", "sandbox-client:/certs/client"],
                               "healthcheck": health("CMD", "docker", "info")}
        images = {"node:22-bookworm-slim": "48e4b67d85f87bd551df43704e24d252f56cc5f8e9718841aace50f19948f0f9",
                  "python:3.12-slim": "f77ac9e44ae96ef2c90b8053ea08c31f8be030f824196b0ae4db6d462c84e51f"}
        prepare = []
        for tag, digest in images.items():
            ref = tag.split(":")[0] + "@sha256:" + digest
            prepare += [f"docker image inspect {ref} >/dev/null 2>&1 || docker pull {ref}", f"docker tag {ref} {tag}"]
        services["sandbox-images"] = {"image": CLI, "profiles": ["setup"], "environment": sandbox_env,
                                      "networks": ["sandbox"],
                                      "volumes": ["sandbox-client:/certs/client:ro"], "depends_on": {"sandbox": READY},
                                      "entrypoint": ["sh", "-ec"],
                                      "command": ["\n".join(prepare)]}
    def image(group):
        return f"{project}-application:{versions[tuple(sorted(group))]}"

    def build(group, target):
        result = {"context": "./" + variants[tuple(sorted(group))], "target": target,
                  "args": {"INSTALL_CLAUDE": "yes" if "ai" in group else "no"}}
        if auth:
            result["secrets"] = ["composer_auth"]
        return result

    def app(service, group, command=None, *, init=False):
        item = {"image": image(group), "build": build(group, "application"), "depends_on": depends.copy(),
                "environment": env | {"IHUB_APPLICATION": service}, "stop_grace_period": "200s",
                "volumes": ["storage:/var/www/html/storage/app", OPERATIONS_VOLUME + ("" if init else ":ro")]}
        files = [plan["environment_file"], plan["service_files"].get(service)]
        if any(files):
            item["env_file"] = [f for f in files if f]
        if not init:
            item["restart"] = "unless-stopped"
            if "code" in plan["apps"][service]:
                item["networks"] = ["default", "sandbox"]
                item["environment"].update(sandbox_env)
                item["volumes"].append("sandbox-client:/certs/client:ro")
                item["depends_on"]["sandbox"] = READY
        if command:
            item["command"] = command
            item["stop_signal"] = "SIGTERM"
            item["init"] = True
        return item

    services["init"] = app(hub, selected, ["sh", "-ec", "php artisan migrate --force && php artisan deployment:catalog " + CATALOG_PATH], init=True)
    services["init"]["profiles"] = ["setup"]
    for service, modules in plan["apps"].items():
        group = groups[service]
        if service == hub or any(CATALOG[m].get("http") for m in modules):
            web = app(service, group)
            web["healthcheck"] = health("CMD", "php", "-r", "exit(@fsockopen('127.0.0.1',9000) ? 0 : 1);")
            services["app-" + service] = web
        if service == hub or any(CATALOG[m]["operations"] for m in modules):
            queues = "ihub.system,default" if service == hub else "ihub." + service
            services["worker-" + service] = app(service, group, ["php", "artisan", "queue:work", queue, "--queue=" + queues,
                                                   "--sleep=1", "--timeout=180", "--tries=1"])
    services["scheduler"] = app(hub, groups[hub], ["php", "artisan", "schedule:work"])
    services["scheduler"]["stop_grace_period"] = "30s"
    services["web"] = {"image": f"{project}-web:{versions['web']}", "build": build(groups[hub], "gateway"),
                       "ports": [f"{plan['bind']}:{plan['port']}:80"], "restart": "unless-stopped",
                       "stop_grace_period": "200s",
                       "depends_on": {key: READY for key in services if key.startswith("app-")},
                       "healthcheck": health("CMD", "wget", "-q", "--spider", "http://127.0.0.1/up")}
    if plan.get("tls"):
        web = services["web"]
        web["ports"].extend(["80:8081", "443:443"])
        web["volumes"] = [
            {"type": "bind", "source": source, "target": "/etc/nginx/tls/" + target,
             "read_only": True, "bind": {"create_host_path": False}}
            for target, source in plan["tls"].items()
        ]
    result = {"name": project, "services": services, "volumes": volumes}
    if "code" in selected:
        result["networks"] = {"default": {}, "sandbox": {}}
    if auth:
        result["secrets"] = {"composer_auth": {"environment": "COMPOSER_AUTH"}}
    if plan.get("monitoring"):
        from monitoring import configure
        configure(result, plan)
    return result


def copy_application(destination):
    destination.mkdir()
    files = ["artisan", "bootstrap/app.php", "bootstrap/providers.php", "package.json", "package-lock.json",
             "vite.config.js", ".npmrc", "scripts/deployment_catalog.json"]
    for directory in ["app", "config", "routes", "resources", "database/migrations", "database/seeders",
                      "database/factories", "packages/integration-hub-metrics"]:
        files.extend(str(f.relative_to(APP)) for f in (APP / directory).rglob("*") if f.is_file()
                     and f.suffix.lower() in {".php", ".css", ".js", ".json", ".svg", ".png", ".webp", ".woff2"})
    files.extend("public/" + f for f in ["index.php", "robots.txt", "hub-mark.svg", "favicon.ico"])
    for relative in files:
        file = APP / relative
        if not file.resolve().is_relative_to(APP):
            raise ValueError(f"Build input outside application: {relative}")
        target = destination / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(file, target)


def stage(plan, state, project, *, module_root=None):
    from deployment_packages import stage_packages
    selected, groups = build_sets(plan)
    sets = sorted({tuple(sorted(group)) for group in [selected, *groups.values()]})
    variants = {group: f"app-{i}" for i, group in enumerate(sets)}
    releases = state / "releases"
    releases.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=releases) as tmp:
        root = Path(tmp)
        for group, folder in variants.items():
            context = root / folder
            context.mkdir()
            packages = context / "packages"
            packages.mkdir()
            stage_packages(APP.parent, packages, [CATALOG[m]["directory"] for m in group],
                           rabbitmq=len(groups) > 1, module_root=module_root)
            copy_application(context / "app")
            shutil.copyfile(APP / "scripts/docker/Dockerfile", context / "Dockerfile")
            (context / "nginx.conf").write_text(nginx(plan), encoding="utf-8", newline="\n")
        versions = {}
        for group, folder in variants.items():
            digest = hashlib.sha256(json.dumps(group).encode())
            context = root / folder
            for file in sorted(f for f in context.rglob("*") if f.is_file() and f.name != "nginx.conf"):
                digest.update(file.relative_to(context).as_posix().encode() + b"\0")
                with file.open("rb") as handle:
                    digest.update(hashlib.file_digest(handle, "sha256").digest())
            versions[group] = digest.hexdigest()[:20]
        hub_version = versions[tuple(sorted(groups[plan["hub"]]))]
        versions["web"] = hashlib.sha256((hub_version + nginx(plan)).encode()).hexdigest()[:20]
        spec = compose(plan, project, variants, versions, bool(os.environ.get("COMPOSER_AUTH")))
        release = hashlib.sha256(json.dumps(spec, sort_keys=True).encode()).hexdigest()[:20]
        output = releases / release
        if not output.exists():
            (root / "compose.json").write_text(json.dumps(spec, indent=2), encoding="utf-8")
            (root / "plan.json").write_text(json.dumps(plan, indent=2), encoding="utf-8")
            # TemporaryDirectory owns root. Publish all files with a single rename.
            prepared = root / "release"
            prepared.mkdir()
            for file in list(root.iterdir()):
                if file != prepared:
                    file.rename(prepared / file.name)
            prepared.rename(output)
        return output


def topology_report(plan, previous=None):
    for service, modules in plan["apps"].items():
        print(f"{service}: {', '.join(modules)}")
    print("Infrastructure:", ", ".join(infrastructure(plan)))
    if plan.get("monitoring"):
        print(f"Monitoring: Prometheus, node-exporter, Grafana on 127.0.0.1:{plan['grafana_port']}")
    if "code" in set().union(*plan["apps"].values()):
        print("Code sandbox: dedicated privileged Docker-in-Docker container, TLS, remapped guest users and cgroup limits")
    print("HTTP:", plan["url"], f"({plan['bind']}:{plan['port']})")
    if previous:
        for op in sorted(set(previous["operations"]) | set(plan["operations"])):
            old = previous["operations"].get(op)
            new = plan["operations"].get(op)
            if old != new:
                print(f"  {op}: {old or '(absent)'} -> {new or '(removed)'}")


def secret_file(state):
    target = state / "secrets.env"
    if target.exists():
        return target
    if (state / "history.json").exists():
        raise ValueError(f"Restore {target} from backup before starting this installation")
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    secret = f"IHUB_APP_KEY=base64:{key}\nIHUB_DB_PASSWORD={secrets.token_hex(24)}\nIHUB_MQ_PASSWORD={secrets.token_hex(24)}\n"
    with os.fdopen(os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as handle:
        handle.write(secret)
    return target


@contextmanager
def deployment_lock(state):
    state.mkdir(mode=0o700, parents=True, exist_ok=True)
    with (state / "lock").open("a+b") as handle:
        try:
            if os.name == "nt":
                import msvcrt
                handle.seek(0)
                msvcrt.locking(handle.fileno(), msvcrt.LK_NBLCK, 1)
            else:
                import fcntl
                fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError as error:
            raise ValueError("Another deployment command is running for this installation") from error
        yield


def run(args, *, output=False):
    process = subprocess.run(args, check=True, stdout=subprocess.PIPE if output else None, text=True, encoding="utf-8")
    return process.stdout.strip() if output else None


def commands(state, release):
    file = release / "compose.json"
    cli = ["docker", "compose", "--env-file", str(state / "secrets.env"), "-f", str(file)]
    override = state / windows_proxy.OVERRIDE
    if override.exists():
        cli += ["-f", str(override)]
        if "grafana" in json.loads(file.read_text(encoding="utf-8"))["services"]:
            dashboard = state / "windows-grafana.yaml"
            dashboard.write_text(windows_proxy.GRAFANA_CONFIG, encoding="ascii")
            cli += ["-f", str(dashboard)]
    return cli


def check_proxy_plan(plan):
    if os.name != "nt" or plan["bind"] != "127.0.0.1" or urlsplit(plan["url"]).scheme != "http":
        raise ValueError("windows-proxy requires Windows, bind: 127.0.0.1 and an HTTP URL")


def start_proxy(state, release, plan):
    gateway = run(commands(state, release) + ["ps", "-q", "web"], output=True)
    if not gateway:
        raise ValueError("The web service is down. Start this installation with ihub up.")
    container = run(["docker", "inspect", "--format", "{{.Name}}", gateway], output=True).lstrip("/")
    windows_proxy.start(state, plan["port"], container)
    grafana = state / "grafana-relay"
    if plan.get("monitoring"):
        dashboard = run(commands(state, release) + ["ps", "-q", "grafana"], output=True)
        if dashboard:
            grafana.mkdir(exist_ok=True)
            windows_proxy.start(grafana, plan["grafana_port"], dashboard, 3000)
    else:
        windows_proxy.stop(grafana)
    conn = http.client.HTTPConnection("127.0.0.1", plan["port"], timeout=10)
    try:
        conn.request("GET", "/up", headers={"Host": urlsplit(plan["url"]).netloc, "Connection": "close"})
        if conn.getresponse().status != 200:
            raise RuntimeError("The gateway health check through the Windows relay failed")
    finally:
        conn.close()


def configure_proxy(state, release, disable):
    plan = json.loads((release / "plan.json").read_text())
    check_proxy_plan(plan)
    override = state / windows_proxy.OVERRIDE
    previous = override.read_text(encoding="ascii") if override.exists() else None
    if disable and previous is None:
        return
    if not run(commands(state, release) + ["ps", "-q", "web"], output=True):
        raise ValueError("Start this installation with ihub up before changing the Windows proxy")
    def apply_web(*extra):
        targets = ["web", "grafana"] if plan.get("monitoring") else ["web"]
        run(commands(state, release) + ["up", "-d", "--no-build", "--no-deps", "--wait", *extra, *targets])

    try:
        if disable:
            windows_proxy.stop(state)
            windows_proxy.stop(state / "grafana-relay")
            override.unlink()
        else:
            override.write_text(windows_proxy.CONFIG, encoding="ascii")
        apply_web()
        if disable:
            cli = commands(state, release)
            # The mirrored network can retain a recently closed Windows socket.
            # Compose can report a healthy nginx while Docker still has no host port.
            deadline = time.monotonic() + 45
            while True:
                published = subprocess.run(cli + ["port", "web", "80"], capture_output=True, text=True)
                if published.stdout.strip() == f"127.0.0.1:{plan['port']}" and published.returncode == 0:
                    break
                if time.monotonic() >= deadline:
                    raise RuntimeError("Docker could not restore its published port. Restoring the Windows relay.")
                time.sleep(3)
                apply_web("--force-recreate")
        else:
            start_proxy(state, release, plan)
    except BaseException:
        if previous is None:
            windows_proxy.stop(state)
            windows_proxy.stop(state / "grafana-relay")
            override.unlink(missing_ok=True)
            apply_web()
        elif disable or previous != windows_proxy.CONFIG:
            override.write_text(previous, encoding="ascii")
            apply_web()
            start_proxy(state, release, plan)
        raise
    print("Restored Docker port publication." if disable else f"Windows gateway ready: {plan['url']}")


def drain(old, doc):
    # Ingress and scheduler are the producers. Keep all consumers on the old routing table until idle.
    services = doc["services"]
    running = run(old + ["ps", "--status", "running", "--services"], output=True).splitlines()
    if "postgres" not in running:
        return
    producers = [service for service in ("web", "scheduler") if service in running]
    if producers:
        run(old + ["stop", *producers])
    deadline = time.monotonic() + 210
    try:
        while True:
            if "rabbitmq" in services:
                lines = run(old + ["exec", "-T", "rabbitmq", "rabbitmqctl", "list_queues", "-q", "name", "messages"], output=True)
                busy = any(cols[-1].isdigit() and int(cols[-1]) > 0 for cols in
                           (line.split() for line in lines.splitlines()) if cols and (cols[0].startswith("ihub.") or cols[0] == "default"))
            else:
                jobs = run(old + ["exec", "-T", "postgres", "psql", "-U", "ihub", "-d", "ihub", "-Atc",
                                  "SELECT count(*) FROM jobs"], output=True)
                busy = int(jobs) > 0
            if not busy:
                break
            if time.monotonic() > deadline:
                raise ValueError("Old queues still contain work. Inspect the workers before changing topology.")
            time.sleep(1)
        consumers = [s for s in running if s.startswith("worker-")]
        if consumers:
            run(old + ["stop", *consumers])
    except BaseException:
        if producers:
            run(old + ["start", *producers])
        raise


def activate(state, release, previous, *, build):
    cli = commands(state, release)
    doc = json.loads((release / "compose.json").read_text())
    services = doc["services"]
    run(cli + ["--profile", "setup", "config", "--quiet"])
    if build:
        representatives = {s["image"]: k for k, s in services.items() if "build" in s}
        run(cli + ["--profile", "setup", "build", *representatives.values()])
    if previous and release != previous:
        old_plan = json.loads((previous / "plan.json").read_text())
        new_plan = json.loads((release / "plan.json").read_text())
        if any(old_plan[key] != new_plan[key] for key in ("apps", "hub", "operations", "cache")):
            drain(commands(state, previous), json.loads((previous / "compose.json").read_text()))
    try:
        infra = [k for k in ("postgres", "rabbitmq", "redis", "sandbox") if k in services]
        run(cli + ["up", "-d", "--no-build", "--wait", *infra])
        if "sandbox" in services:
            run(cli + ["run", "--rm", "--no-deps", "sandbox-images"])
        run(cli + ["run", "--rm", "--no-deps", "init"])
        run(cli + ["up", "-d", "--no-build", "--wait", "--remove-orphans"])
    except (OSError, subprocess.CalledProcessError, KeyboardInterrupt):
        if previous and previous != release:
            print(f"Restoring previous application images {previous.name}", file=sys.stderr)
            old = commands(state, previous)
            run(old + ["run", "--rm", "init"])
            run(old + ["up", "-d", "--no-build", "--wait", "--remove-orphans"])
        raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["validate", "plan", "render", "up", "status", "rollback", "down", "windows-proxy"])
    parser.add_argument("--disable", action="store_true", help="restore standard Docker port publication (windows-proxy)")
    parser.add_argument("-f", "--file", type=Path, default=APP / "deployment.yaml", help="installation YAML")
    parser.add_argument("--project", default="ihub", help="stable Compose project/volume namespace")
    parser.add_argument("--state-dir", type=Path, default=APP / ".ihub", help="persistent release history and generated credentials")
    parser.add_argument("--prepared", help="build the extracted Ansible release in the project's releases directory")
    args = parser.parse_args()
    if args.disable and args.action != "windows-proxy":
        parser.error("--disable applies to windows-proxy")
    if args.prepared is not None and (args.action != "up" or not re.fullmatch("[0-9a-f]{64}", args.prepared)):
        parser.error("--prepared requires up and the SHA-256 of a prepared archive")
    try:
        project = name(args.project, "project")
        state = args.state_dir.resolve() / project
        history_file = state / "history.json"
        pending_file = state / "pending"
        def history():
            return json.loads(history_file.read_text()) if history_file.exists() else []
        if args.action in ("validate", "plan"):
            plan = parse(args.file.resolve())
            if args.action == "validate":
                from deployment_packages import stage_packages
                selected, _ = build_sets(plan)
                with tempfile.TemporaryDirectory() as tmp:
                    stage_packages(APP.parent, Path(tmp), [CATALOG[m]["directory"] for m in sorted(selected)], rabbitmq=len(plan["apps"]) > 1)
                print("Valid topology and package inputs.")
            else:
                prior = history()
                previous = json.loads((state / "releases" / prior[-1] / "plan.json").read_text()) if prior else None
                topology_report(plan, previous)
            return 0
        with deployment_lock(state):
            prior = history()
            previous = state / "releases" / prior[-1] if prior else None
            latest = state / "releases" / pending_file.read_text().strip() if pending_file.exists() else previous
            if args.action in ("status", "down", "rollback", "windows-proxy") and not latest:
                raise ValueError("No active release recorded for this installation")
            if args.action == "windows-proxy":
                configure_proxy(state, latest, args.disable)
                return 0
            if args.action == "status":
                run(commands(state, latest) + ["ps", "-a"])
                if (state / windows_proxy.OVERRIDE).exists():
                    plan = json.loads((latest / "plan.json").read_text())
                    print(f"Windows browser URL: {plan['url']} (local Docker port for WSL is listed under web).")
                return 0
            if args.action == "down":
                run(commands(state, latest) + ["down", "--remove-orphans"])
                if os.name == "nt":
                    windows_proxy.stop(state)
                    windows_proxy.stop(state / "grafana-relay")
                return 0
            if args.action == "rollback":
                if len(prior) < 2:
                    raise ValueError("There is no previous release")
                release = state / "releases" / prior[-2]
            elif args.prepared:
                release = state / "releases" / args.prepared
                if json.loads((release / "compose.json").read_text())["name"] != project:
                    raise ValueError("The prepared Compose project does not match --project")
            else:
                release = stage(parse(args.file.resolve()), state, project)
            if args.action == "render":
                print(release / "compose.json")
                return 0
            active = json.loads((release / "plan.json").read_text())
            use_proxy = (state / windows_proxy.OVERRIDE).exists()
            if use_proxy:
                check_proxy_plan(active)
            if not prior and not (state / "secrets.env").exists():
                for resource in ["container", "volume", "network"]:
                    existing = run(["docker", resource, "ls", "-q", "--filter", f"label=com.docker.compose.project={project}"] +
                                   (["-a"] if resource == "container" else []), output=True)
                    if existing:
                        raise ValueError(f"Compose project {project} already exists. Restore its state directory or use another --project.")
            credentials = secret_file(state)
            if active.get("monitoring") and not re.search(r"(?m)^IHUB_GRAFANA_PASSWORD=", credentials.read_text()):
                with credentials.open("a", encoding="ascii") as stream:
                    stream.write(f"\nIHUB_GRAFANA_PASSWORD={secrets.token_hex(24)}\n")
            pending_file.write_text(release.name, encoding="ascii")
            activate(state, release, previous, build=args.action == "up")
            if not previous or previous != release:
                prior.append(release.name)
                temp = history_file.with_suffix(".new")
                temp.write_text(json.dumps(prior), encoding="ascii")
                temp.replace(history_file)
            pending_file.unlink(missing_ok=True)
            if use_proxy:
                start_proxy(state, release, active)
            print(f"{project}: {release.name} running; configured URL {active['url']}")
            if active["bind"] == "127.0.0.1" and urlsplit(active["url"]).hostname in ("localhost", "127.0.0.1"):
                try:
                    with socket.create_connection(("127.0.0.1", active["port"]), timeout=2):
                        pass
                except OSError:
                    print(f"Docker reports the gateway healthy, but this host could not connect to 127.0.0.1:{active['port']}. "
                          + ("Run ihub.cmd windows-proxy to serve the local site through Docker." if os.name == "nt"
                             else "Check the Docker context and host port forwarding."), file=sys.stderr)
        return 0
    except (ValueError, TypeError, OSError, RuntimeError, http.client.HTTPException, subprocess.CalledProcessError, yaml.YAMLError) as error:
        print(f"ihub: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
