"""Forward a Windows loopback TCP port to the nginx container over Docker's CLI."""

import os
import json
from pathlib import Path
import secrets
import socket
import socketserver
import subprocess
import sys
import threading
import time


OVERRIDE = "windows-loopback.yaml"
# WSL keeps a local Docker endpoint while Windows serves the configured port.
CONFIG = 'services:\n  web:\n    ports: !override ["127.0.0.1::80"]\n'
GRAFANA_CONFIG = 'services:\n  grafana:\n    ports: !override ["127.0.0.1::3000"]\n'
RUN = "windows-loopback.run"


class LoopbackServer(socketserver.ThreadingTCPServer):
    daemon_threads = True
    request_queue_size = 64

    def server_bind(self):
        self.socket.setsockopt(socket.SOL_SOCKET, socket.SO_EXCLUSIVEADDRUSE, 1)
        super().server_bind()


class ForwardConnection(socketserver.BaseRequestHandler):
    def handle(self):
        client = self.request
        client.settimeout(240)
        try:
            first = client.recv(65536)
        except OSError:
            return
        if not first:
            return
        # Each stream keeps the original HTTP host, cookies, body and response.
        with subprocess.Popen(
            ["docker", "exec", "-i", self.server.container, "nc", "127.0.0.1", str(self.server.backend_port)],
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            creationflags=subprocess.CREATE_NO_WINDOW,
        ) as pipe:
            def upload():
                try:
                    data = first
                    while data:
                        pipe.stdin.write(data)
                        pipe.stdin.flush()
                        data = client.recv(65536)
                except (OSError, ValueError):
                    pass
                finally:
                    try:
                        pipe.stdin.close()
                    except OSError:
                        pass

            writer = threading.Thread(target=upload, daemon=True)
            writer.start()
            try:
                while data := pipe.stdout.read1(65536):
                    client.sendall(data)
            except OSError:
                pass
            finally:
                try:
                    client.shutdown(socket.SHUT_RDWR)
                except OSError:
                    pass
                if pipe.poll() is None:
                    pipe.terminate()
                writer.join()


def stop(state):
    marker = state / RUN
    if not marker.exists():
        return
    token = marker.read_text(encoding="ascii")
    marker.unlink()
    ready = state / f"ready-{token}"
    deadline = time.monotonic() + 3
    while ready.exists() and time.monotonic() < deadline:
        time.sleep(0.1)


def serve(state, token, port, container, backend_port):
    marker = state / RUN
    def current():
        try:
            return marker.read_text(encoding="ascii") == token
        except FileNotFoundError:
            return False

    # Docker Desktop and a previous relay may need a moment to release the port.
    deadline = time.monotonic() + 8
    while current():
        try:
            server = LoopbackServer(("127.0.0.1", port), ForwardConnection)
        except OSError as error:
            if error.winerror != 10048 or time.monotonic() >= deadline:
                raise
            time.sleep(0.15)
            continue
        ready = state / f"ready-{token}"
        try:
            with server:
                server.container = container
                server.backend_port = backend_port
                server.timeout = 0.25
                with ready.open("x", encoding="ascii") as status:
                    json.dump([port, container, backend_port], status)
                    status.flush()
                    while current():
                        server.handle_request()
        finally:
            ready.unlink(missing_ok=True)
        break


def start(state, port, container, backend_port=80):
    marker = state / RUN
    if marker.exists():
        previous = state / f"ready-{marker.read_text(encoding='ascii')}"
        if previous.exists() and previous.read_text(encoding="ascii") == json.dumps([port, container, backend_port]):
            # Windows keeps this file open exclusively for deletion while the relay serves.
            try:
                previous.unlink()
            except PermissionError:
                return
        stop(state)
    token = secrets.token_hex(16)
    ready = state / f"ready-{token}"
    tmp = marker.with_suffix(".new")
    tmp.write_text(token, encoding="ascii")
    tmp.replace(marker)
    log = state / "windows-loopback.log"
    with log.open("ab") as errors:
        child = subprocess.Popen(
            [sys.executable, str(Path(__file__).resolve()), str(state), token, str(port), container, str(backend_port)],
            stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=errors,
            creationflags=subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP,
        )
    try:
        deadline = time.monotonic() + 12
        while not ready.exists():
            if child.poll() is not None or time.monotonic() >= deadline:
                raise RuntimeError(f"Windows relay could not listen on 127.0.0.1:{port}. See {log}")
            time.sleep(0.1)
    except BaseException:
        stop(state)
        raise


if __name__ == "__main__":
    if os.name != "nt":
        sys.exit("The Windows loopback relay requires Windows.")
    serve(Path(sys.argv[1]), sys.argv[2], int(sys.argv[3]), sys.argv[4], int(sys.argv[5]))
