#!/usr/bin/env python3
"""Disposable loopback bridge for checking frames and keys from a native menu."""

import argparse
import contextlib
import io
import json
import os
import select
import pty
import secrets
import signal
import socket
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from PIL import ImageGrab


KEYS = {
    "ArrowUp": "key key-nav-up",
    "ArrowDown": "key key-nav-down",
    "ArrowLeft": "key key-nav-left",
    "ArrowRight": "key key-nav-right",
    "Enter": "key key-nav-activate",
}
VIEW = """<!doctype html>
<meta charset="utf-8">
<title>Disc menu runtime proof</title>
<h1>Disc menu runtime proof</h1>
<img id="frame" width="640" style="max-width:100%;height:auto" alt="Captured native player frame">
<div id="controls"></div>
<p id="status" role="status"></p>
<script>
const frame = document.querySelector('#frame');
const buttons = document.querySelector('#controls');
const status = document.querySelector('#status');
const keys = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter'];
let revision = 0;

async function press(key) {
  try {
    const reply = await fetch('key', {method: 'POST', body: key});
    if (!reply.ok) throw new Error('Menu input failed');
    status.textContent = '';
  } catch {
    status.textContent = 'Menu input failed';
  }
}

async function nextFrame() {
  frame.src = 'frame?index=' + revision++;
}

frame.addEventListener('load', () => setTimeout(nextFrame, 100));
frame.addEventListener('error', () => setTimeout(nextFrame, 250));
for (const key of keys) {
  const button = document.createElement('button');
  button.textContent = key;
  button.addEventListener('click', () => press(key));
  buttons.append(button);
}
document.addEventListener('keydown', (event) => {
  if (keys.includes(event.key)) {
    event.preventDefault();
    press(event.key);
  }
});
nextFrame();
</script>
"""


def stop(child):
    if child.poll() is not None:
        return
    child.terminate()
    try:
        child.wait(timeout=3)
    except subprocess.TimeoutExpired:
        child.kill()
        child.wait(timeout=3)


def start_display(log, geometry):
    read_fd, write_fd = os.pipe()
    process = subprocess.Popen(
        ["Xvfb", "-displayfd", str(write_fd), "-screen", "0", geometry + "x24",
         "-nolisten", "tcp", "-ac", "-extension", "DRI3"],
        stdin=subprocess.DEVNULL,
        stdout=log,
        stderr=log,
        pass_fds=(write_fd,),
    )
    os.close(write_fd)
    try:
        if not select.select([read_fd], [], [], 5)[0]:
            raise TimeoutError("Xvfb did not start within five seconds")
        with os.fdopen(read_fd) as ready:
            read_fd = None
            number = ready.readline().strip()
    except BaseException:
        stop(process)
        if read_fd is not None:
            os.close(read_fd)
        raise
    if not number.isdecimal():
        stop(process)
        raise RuntimeError("Xvfb did not return a display number")
    return process, ":" + number


class Bridge:
    def __init__(self, display, control):
        self.display = display
        self.control = control
        self.frame_lock = threading.Lock()
        self.command_lock = threading.Lock()

    def frame(self):
        with self.frame_lock:
            output = io.BytesIO()
            frame = ImageGrab.grab(xdisplay=self.display)
            frame.thumbnail((640, 480))
            frame.save(output, format="JPEG", quality=88)
            return output.getvalue()

    def request(self, command):
        with self.command_lock, socket.socket(socket.AF_UNIX) as link:
            link.settimeout(0.2)
            link.connect(str(self.control))
            link.sendall(command.encode("ascii") + b"\n")
            response = bytearray()
            while len(response) < 65536:
                try:
                    data = link.recv(4096)
                except TimeoutError:
                    break
                if not data:
                    break
                response.extend(data)
            return response.decode("utf-8", "replace")


def handler_for(bridge, token):
    root = "/" + token + "/"

    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            path = self.path.split("?", 1)[0]
            if path == root:
                self.reply(200, "text/html; charset=utf-8", VIEW.encode("utf-8"))
            elif path == root + "frame":
                try:
                    frame = bridge.frame()
                except (OSError, RuntimeError):
                    self.send_error(503)
                    return
                self.reply(200, "image/jpeg", frame)
            elif path == root + "state":
                state = {name: bridge.request(name) for name in (
                    "title", "chapter", "get_time"
                )}
                self.reply(200, "application/json", json.dumps(state).encode())
            else:
                self.send_error(404)

        def do_POST(self):
            if self.path != root + "key":
                self.send_error(404)
                return
            size = self.headers.get("content-length", "")
            if not size.isdecimal() or not 1 <= int(size) <= 16:
                self.send_error(400)
                return
            key = self.rfile.read(int(size)).decode("ascii", "replace")
            command = KEYS.get(key)
            if command is None:
                self.send_error(400)
                return
            try:
                response = bridge.request(command).encode()
            except OSError:
                self.send_error(503)
                return
            self.reply(200, "text/plain; charset=utf-8", response)

        def reply(self, status, content_type, data):
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(data)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(data)

    return Handler


def start_player(args, display, directory, log):
    command = [
        "/usr/bin/cvlc", "--ignore-config", "--no-one-instance", "--no-dbus", "-vv",
        "--intf", "oldrc", "--rc-fake-tty", "--rc-unix", str(directory / "control.sock"),
        "--quiet-synchro", "--no-video-title-show", "--no-osd", "--fullscreen",
        "--video-x", "0", "--video-y", "0", "--aout", "dummy",
        "--vout", args.vout, "--avcodec-hw", "none", "--dvdnav-menu", "--bluray-menu",
        args.kind + "://" + str(args.source),
    ]
    env = dict(os.environ, HOME=str(directory), DISPLAY=display, LANG="C.UTF-8",
               LIBGL_ALWAYS_SOFTWARE="1")
    master, slave = pty.openpty()
    try:
        player = subprocess.Popen(command, env=env, stdin=slave, stdout=log, stderr=log)
    except BaseException:
        os.close(master)
        raise
    finally:
        os.close(slave)
    return player, master


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("kind", choices=("dvd", "bluray"))
    parser.add_argument("source", type=lambda value: Path(value).resolve(strict=True))
    parser.add_argument("--log", type=Path, required=True)
    parser.add_argument("--vout", choices=("xcb_x11", "gl"), default="gl")
    args = parser.parse_args()
    args.log.mkdir(parents=True, exist_ok=True)

    def interrupted(*_):
        raise KeyboardInterrupt

    signal.signal(signal.SIGTERM, interrupted)
    with tempfile.TemporaryDirectory(prefix="baander-disc-") as work, contextlib.ExitStack() as cleanup:
        directory = Path(work)
        display_log = cleanup.enter_context((args.log / "xvfb.log").open("wb"))
        player_log = cleanup.enter_context((args.log / "vlc.log").open("wb"))
        geometry = "1920x1080" if args.kind == "bluray" else "640x480"
        display_child, display = start_display(display_log, geometry)
        cleanup.callback(stop, display_child)
        player, tty = start_player(args, display, directory, player_log)
        cleanup.callback(os.close, tty)
        cleanup.callback(stop, player)
        control = directory / "control.sock"
        for _ in range(50):
            if control.is_socket():
                break
            if player.poll() is not None:
                raise RuntimeError("Player exited before producing a control socket")
            time.sleep(0.1)
        else:
            raise TimeoutError("Player did not produce a control socket")
        token = secrets.token_urlsafe(15)
        server = ThreadingHTTPServer(("127.0.0.1", 0), handler_for(Bridge(display, control), token))
        with server:
            print(f"http://127.0.0.1:{server.server_port}/{token}/", flush=True)
            try:
                server.serve_forever()
            except KeyboardInterrupt:
                pass


if __name__ == "__main__":
    main()
