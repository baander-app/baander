#!/usr/bin/env python3
"""Check native disc menu frames and keys through a disposable container."""

import argparse
import contextlib
import os
import re
import secrets
import signal
import subprocess
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import urlsplit


ROOT = Path(__file__).resolve().parent


def docker(*args, **kwargs):
    return subprocess.run(["docker", *args], timeout=15, **kwargs)


def handler_for(name, endpoint):
    origin = urlsplit(endpoint)
    root = origin.path

    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            path = urlsplit(self.path).path
            content_types = {
                root: "text/html; charset=utf-8",
                root + "frame": "image/jpeg",
                root + "state": "application/json",
            }
            if path not in content_types:
                self.send_error(404)
                return
            self.forward(content_types[path], self.path)

        def do_POST(self):
            length = self.headers.get("content-length", "")
            if self.path != root + "key" or not length.isdecimal() or not 1 <= int(length) <= 16:
                self.send_error(400)
                return
            key = self.rfile.read(int(length)).decode("ascii", "replace")
            if key not in ("ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight", "Enter"):
                self.send_error(400)
                return
            self.forward("text/plain; charset=utf-8", self.path, "-X", "POST", "--data", key)

        def forward(self, response_type, path, *args):
            # Docker exec reaches only the isolated bridge's loopback endpoint.
            url = f"http://{origin.netloc}{path}"
            try:
                reply = docker("exec", name, "curl", "--max-time", "3", "-fsS",
                               *args, url, capture_output=True)
            except subprocess.SubprocessError:
                self.send_error(502)
                return
            if reply.returncode != 0:
                self.send_error(502)
                return
            self.send_response(200)
            self.send_header("Content-Type", response_type)
            self.send_header("Content-Length", str(len(reply.stdout)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            with contextlib.suppress(BrokenPipeError, ConnectionResetError):
                self.wfile.write(reply.stdout)

        def log_message(self, *_):
            pass

    return Handler


def wait_for_endpoint(name):
    for _ in range(70):
        logs = docker("logs", name, capture_output=True, check=True).stdout.decode(errors="replace")
        match = re.search(r"^http://127\.0\.0\.1:[0-9]+/[A-Za-z0-9_-]+/", logs, re.M)
        if match:
            return match.group()
        state = docker("inspect", "--format", "{{.State.Running}}", name,
                       capture_output=True, check=True)
        if state.stdout.strip() != b"true":
            raise RuntimeError("Disc probe container exited before opening its bridge")
        time.sleep(0.1)
    raise TimeoutError("Disc probe container did not open its loopback bridge")


def redact_bridge_url(data, token=None):
    if token:
        data = data.replace(token.encode(), b"[redacted]")
    return re.sub(rb"(http://127\.0\.0\.1:[0-9]+/)[A-Za-z0-9_-]+/",
                  rb"\1[redacted]/", data)


def collect_logs(name, output, token):
    for filename, arguments in (
        ("container.log", ("logs", name)),
        ("vlc.log", ("exec", name, "cat", "/tmp/probe-log/vlc.log")),
        ("xvfb.log", ("exec", name, "cat", "/tmp/probe-log/xvfb.log")),
    ):
        try:
            result = docker(*arguments, capture_output=True)
            (output / filename).write_bytes(redact_bridge_url(result.stdout + result.stderr, token))
        except (OSError, subprocess.SubprocessError) as error:
            (output / filename).write_text(str(error))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("image")
    parser.add_argument("format", choices=("hdmv", "popup", "dvd-chapter"))
    parser.add_argument("source", type=lambda value: Path(value).resolve(strict=True))
    parser.add_argument("output", type=lambda value: Path(value).resolve())
    args = parser.parse_args()

    def interrupted(*_):
        raise KeyboardInterrupt

    signal.signal(signal.SIGTERM, interrupted)
    args.output.mkdir(parents=True, exist_ok=False)
    name = "baander-disc-browser-" + secrets.token_hex(6)
    source = "/disc.iso" if args.source.is_file() else "/disc"
    private_token = None
    try:
        docker(
            "run", "--pull=never", "-d", "--name", name, "--network", "none",
            "--read-only", "--cap-drop", "ALL", "--security-opt", "no-new-privileges",
            "--tmpfs", "/tmp:rw,nosuid,nodev,size=256m,mode=1777",
            "--user", f"{os.getuid()}:{os.getgid()}",
            "-v", f"{args.source}:{source}:ro,z",
            "--entrypoint", "/usr/bin/python3", args.image,
            "/disc-browser-probe.py", "dvd" if args.format == "dvd-chapter" else "bluray",
            source, "--log", "/tmp/probe-log",
            check=True, stdout=subprocess.DEVNULL,
        )
        endpoint = wait_for_endpoint(name)
        private_token = urlsplit(endpoint).path.strip("/")
        server = ThreadingHTTPServer(("127.0.0.1", 0), handler_for(name, endpoint))
        relay = threading.Thread(target=server.serve_forever, daemon=True)
        relay.start()
        try:
            token = urlsplit(endpoint).path
            env = dict(os.environ,
                       DISC_PROBE_URL=f"http://127.0.0.1:{server.server_port}{token}",
                       DISC_PROBE_OUTPUT=str(args.output), DISC_PROBE_FORMAT=args.format)
            result = subprocess.run(["node", str(ROOT / "verify.cjs")], env=env,
                                    capture_output=True, text=True, timeout=60)
            (args.output / "browser.log").write_bytes(
                redact_bridge_url((result.stdout + result.stderr).encode(), private_token))
            print(redact_bridge_url(result.stdout.encode(), private_token).decode(), end="")
            if result.returncode:
                raise SystemExit(f"Chromium check failed. See {args.output / 'browser.log'}.")
        finally:
            server.shutdown()
            server.server_close()
            relay.join(timeout=5)
    finally:
        try:
            collect_logs(name, args.output, private_token)
        finally:
            with contextlib.suppress(OSError, subprocess.SubprocessError):
                docker("rm", "-f", name, capture_output=True)


if __name__ == "__main__":
    main()
