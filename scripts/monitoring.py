"""Optional, private scrapers and a provisioned operator dashboard."""

import json

PROMETHEUS = "prom/prometheus:v3.5.0@sha256:63805ebb8d2b3920190daf1cb14a60871b16fd38bed42b857a3182bc621f4996"
GRAFANA = "grafana/grafana:12.3.3@sha256:9e1e77ade304069aee3196e9a4f210830e96e80ce9a2640891eccc324b152faf"
NODE = "prom/node-exporter:v1.9.1@sha256:d00a542e409ee618a4edc67da14dd48c5da66726bbd5537ab2af9c1dfc442c8a"


def dashboard(plan):
    charts = [
        ("Запуски и вызовы за 5 минут", "ihub_activity_5m", "{{kind}} · {{status}}", "short"),
        ("Задания за 5 минут", "ihub_executions_5m", "{{module}} · {{status}}", "short"),
        ("Ожидают выполнения", "ihub_waiting", "{{service}}", "short"),
        ("Работающие процессы очереди", "ihub_workers", "{{service}}", "short"),
        ("Среднее время выполнения", "ihub_duration_ms_5m", "{{module}}", "ms"),
        ("Длительные процессы", "ihub_stuck", "В работе", "short"),
        ("CPU хоста", '100 - avg(rate(node_cpu_seconds_total{mode="idle"}[3m])) * 100', "CPU", "percent"),
        ("Оперативная память хоста", "node_memory_MemTotal_bytes - node_memory_MemAvailable_bytes", "Занято", "bytes"),
        ("Память воркеров", "ihub_worker_memory_bytes", "{{service}}", "bytes"),
        ("CPU воркеров", "sum by(service)(rate(ihub_worker_cpu_seconds_total[3m]))", "{{service}}", "cores"),
        ("Подключения PostgreSQL", "ihub_postgres_connections", "Подключения", "short"),
        ("Доступность", 'up or ihub_component_up', "{{job}} {{component}}", "short"),
    ]
    if "redis" == plan["cache"]:
        charts.append(("Redis", "ihub_redis_memory_bytes", "Память", "bytes"))
    if len(plan["apps"]) > 1:
        charts.append(("Очередь RabbitMQ", "rabbitmq_queue_messages_ready", "Задания", "short"))
    return {"title": "Integration Hub", "uid": "ihub", "schemaVersion": 39, "refresh": "30s",
            "time": {"from": "now-6h", "to": "now"}, "panels": [
                {"id": i + 1, "type": "timeseries", "title": title,
                 "gridPos": {"x": i % 2 * 12, "y": i // 2 * 8, "w": 12, "h": 8},
                 "datasource": {"type": "prometheus", "uid": "ihub-prom"},
                 "fieldConfig": {"defaults": {"unit": unit}, "overrides": []},
                 "targets": [{"refId": "A", "expr": query, "legendFormat": legend}]}
                for i, (title, query, legend, unit) in enumerate(charts)]}


def configure(spec, plan):
    services = spec["services"]
    spec["volumes"].update({"grafana": {}, "prometheus": {}})
    configs = spec["configs"] = {}

    def mount(key, target, content):
        configs[key] = {"content": content if isinstance(content, str) else json.dumps(content, ensure_ascii=False)}
        return {"source": key, "target": target}

    targets = {"ihub": "web:8082", "host": "node-exporter:9100"}
    if "rabbitmq" in services:
        services["rabbitmq"]["configs"] = [
            mount("rabbit-plugins", "/etc/rabbitmq/enabled_plugins", "[rabbitmq_prometheus].\n")]
        targets["rabbitmq"] = "rabbitmq:15692"
    services["node-exporter"] = {"image": NODE, "restart": "unless-stopped",
                                "command": ["--collector.disable-defaults", "--collector.cpu", "--collector.meminfo"]}
    scrapes = [{"job_name": key, "static_configs": [{"targets": [target]}]} for key, target in targets.items()]
    rules = [{"alert": "TargetDown", "expr": "up == 0 or ihub_component_up == 0", "for": "2m"},
             {"alert": "WorkerDown", "expr": "ihub_workers == 0", "for": "4m"},
             {"alert": "StuckProcess", "expr": "ihub_stuck > 0", "for": "1m"}]
    services["prometheus"] = {
        "image": PROMETHEUS, "restart": "unless-stopped", "volumes": ["prometheus:/prometheus"],
        "configs": [mount("prom-config", "/etc/prometheus/prometheus.yml",
                          {"global": {"scrape_interval": "30s"}, "rule_files": ["/etc/prometheus/rules.yml"],
                           "scrape_configs": scrapes}),
                    mount("prom-rules", "/etc/prometheus/rules.yml", {"groups": [{"name": "ihub", "rules": rules}]})]}
    services["grafana"] = {
        "image": GRAFANA, "restart": "unless-stopped", "volumes": ["grafana:/var/lib/grafana"],
        "ports": [f"127.0.0.1:{plan['grafana_port']}:3000"],
        "environment": {"GF_SECURITY_ADMIN_PASSWORD": "${IHUB_GRAFANA_PASSWORD:?}",
                        "GF_USERS_ALLOW_SIGN_UP": "false", "GF_ANALYTICS_REPORTING_ENABLED": "false",
                        "GF_DASHBOARDS_DEFAULT_HOME_DASHBOARD_PATH": "/etc/grafana/ihub/dashboard.json"},
        "configs": [mount("datasource", "/etc/grafana/provisioning/datasources/ihub.yaml",
                          {"apiVersion": 1, "datasources": [{"name": "Prometheus", "uid": "ihub-prom",
                            "type": "prometheus", "access": "proxy", "url": "http://prometheus:9090", "isDefault": True}]}),
                    mount("provider", "/etc/grafana/provisioning/dashboards/ihub.yaml",
                          {"apiVersion": 1, "providers": [{"name": "ihub", "type": "file",
                                                          "options": {"path": "/etc/grafana/ihub"}}]}),
                    mount("dashboard", "/etc/grafana/ihub/dashboard.json", dashboard(plan))]}
