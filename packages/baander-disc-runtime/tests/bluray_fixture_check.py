#!/usr/bin/env python3
"""Drives the Blu-ray menu runtime through the synthetic HDMV, pop-up, BD-J and BD-J probe fixtures.

Usage: bluray_fixture_check.py RUNTIME FIXTURES

RUNTIME is a baander-disc-menu build that hands off titles from 11 seconds.
FIXTURES holds hdmv/, hdmv.iso, popup/ORIGINAL_POPUP/, popup.iso, bdj/, bdj.iso,
bdj-probe/ and bdj-probe.iso from tests/Fixtures/DiscMenus/bluray/generate.cjs. Each
fixture runs from its folder and its image, and both runs must produce the same
messages and payloads, or for the probe the same outcomes apart from the file
key's written count.
"""

import collections
import hashlib
import json
import os
import queue
import shutil
import struct
import subprocess
import sys
import tempfile
import threading
import time
import zlib

TIMEOUT = 30.0
FILE_SIZE_LIMIT = (str(256 * 1024 * 1024),) * 2
DATA_SIZE_LIMIT = (str(2 * 1024 * 1024 * 1024),) * 2
NICE = 10


class CheckFailed(Exception):
    pass


class Silent(CheckFailed):
    pass


def check(condition, message):
    if not condition:
        raise CheckFailed(message)


def decode_png(data):
    """Returns (width, height, pixel(x, y) -> (r, g, b, a)) for the runtime's PNGs."""
    check(data[:8] == b"\x89PNG\r\n\x1a\n", "overlay payload is a PNG")
    chunks, offset = {}, 8
    while offset < len(data):
        length, kind = struct.unpack(">I4s", data[offset:offset + 8])
        body = data[offset + 8:offset + 8 + length]
        check(zlib.crc32(kind + body) == struct.unpack(">I", data[offset + 8 + length:offset + 12 + length])[0],
              "PNG chunk checksum")
        chunks[kind] = chunks.get(kind, b"") + body
        offset += 12 + length
    width, height, depth, colour = struct.unpack(">IIBB", chunks[b"IHDR"][:10])
    check(depth == 8 and colour in (3, 6), "PNG is indexed or RGBA at eight bits")
    size = 1 if colour == 3 else 4
    rows = zlib.decompress(chunks[b"IDAT"])
    stride = 1 + width * size
    check(len(rows) == stride * height and all(rows[y * stride] == 0 for y in range(height)),
          "PNG rows are unfiltered")

    def pixel(x, y):
        start = y * stride + 1 + x * size
        if colour == 6:
            return tuple(rows[start:start + 4])
        index = rows[start]
        palette = chunks[b"PLTE"][index * 3:index * 3 + 3]
        return (*palette, chunks[b"tRNS"][index])

    return width, height, pixel


class Runtime:
    def __init__(self, binary, root, relative, forged=None):
        self.forged = forged
        self.forgeries = 0
        self.scratch = tempfile.mkdtemp(prefix="baander-bluray-session-")
        self.errors = tempfile.TemporaryFile()
        self.process = subprocess.Popen(
            [binary, "bluray", root, relative, self.scratch],
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=self.errors, env={"PATH": "/usr/bin:/bin"})
        self.messages = queue.Queue()
        self.held = collections.deque()
        self.transcript = []
        self.cells = {}
        self.chunks = {}
        self.peaks = {"VmData": 0, "Threads": 0}
        self._peak_stop = threading.Event()
        threading.Thread(target=self._sample_peaks, daemon=True).start()
        threading.Thread(target=self._read, daemon=True).start()

    def _sample_peaks(self):
        """Tracks the runtime's peak VmData and Threads until it exits."""
        while not self._peak_stop.wait(0.05):
            try:
                with open("/proc/%d/status" % self.process.pid) as status:
                    for line in status:
                        if line.startswith("VmData:"):
                            self.peaks["VmData"] = max(self.peaks["VmData"], int(line.split()[1]))
                        elif line.startswith("Threads:"):
                            self.peaks["Threads"] = max(self.peaks["Threads"], int(line.split()[1]))
            except (FileNotFoundError, ProcessLookupError):
                return

    def _read(self):
        stream = self.process.stdout
        while True:
            line = stream.readline()
            if not line:
                self.messages.put(None)
                return
            header = json.loads(line)
            payload = stream.read(header.get("bytes", 0) + header.get("actionBytes", 0))
            self.messages.put((header, payload))

    def send(self, command):
        self.process.stdin.write(command.encode() + b"\n")
        self.process.stdin.flush()

    def next(self, timeout=TIMEOUT):
        while True:
            try:
                item = self.held.popleft() if self.held else self.messages.get(timeout=timeout)
            except queue.Empty:
                raise Silent("the runtime sent nothing for %.0f s" % timeout) from None
            check(item is not None, "the runtime closed its output")
            header, payload = item
            if header["type"] == "cell":
                check(0 < len(payload) <= 1024 * 1024, "a cell chunk fits 1 MiB")
                self.cells[header["cell"]] = self.cells.get(header["cell"], b"") + payload
                self.chunks[header["cell"]] = self.chunks.get(header["cell"], 0) + 1
                continue
            if header["type"] == "error" and self.forged is not None and header.get("message") == self.forged:
                self.forgeries += 1
                continue
            check(header["type"] != "error", "runtime error: %s" % header.get("message"))
            self.transcript.append((header, hashlib.sha256(payload).hexdigest()))
            return header, payload

    def ignores(self, command):
        """Sends COMMAND and waits for its ignored answer. Messages that arrive
        before the answer stay queued, in order, for next()."""
        self.send(command)
        while True:
            try:
                item = self.messages.get(timeout=TIMEOUT)
            except queue.Empty:
                raise Silent("the runtime did not answer %r within %.0f s" % (command, TIMEOUT)) from None
            check(item is not None, "the runtime closed its output before it answered %r" % command)
            header, payload = item
            if header["type"] == "ignored" and header.get("command") == command:
                self.transcript.append((header, hashlib.sha256(payload).hexdigest()))
                return
            check(header["type"] != "error", "runtime error: %s" % header.get("message"))
            self.held.append(item)

    def expect(self, kind, **fields):
        header, payload = self.next()
        if kind == "title" and header["type"] == "presentation":
            raise CheckFailed(
                "expected the title handoff, got a %s-domain presentation: the runtime hands "
                "off titles only past its threshold, and a build with a threshold longer than "
                "these playlists never sends one - build the fixture binary with make bluray-fixture-check"
                % header.get("domain"))
        check(header["type"] == kind, "expected %s, got %s" % (kind, json.dumps(header)))
        for name, value in fields.items():
            check(header.get(name) == value, "%s %s is %r, not %r" % (kind, name, header.get(name), value))
        return header, payload

    def status(self, name):
        """A field of the runtime's /proc status, such as Threads."""
        with open("/proc/%d/status" % self.process.pid) as status:
            for line in status:
                if line.startswith(name + ":"):
                    return line.split()[1]
        raise CheckFailed("the runtime's status has no %s" % name)

    def limit(self, name):
        """The runtime's soft and hard limit of one /proc limits row, such as Max file size."""
        with open("/proc/%d/limits" % self.process.pid) as limits:
            for line in limits:
                if line.startswith(name + " "):
                    return tuple(line[len(name):].split()[:2])
        raise CheckFailed("the runtime's limits have no %s" % name)

    def file_size_limit(self):
        """The runtime's soft and hard RLIMIT_FSIZE in bytes."""
        return self.limit("Max file size")

    def niceness(self):
        """The nice field of /proc/<pid>/stat, the 19th, counted after the command name."""
        with open("/proc/%d/stat" % self.process.pid) as stat:
            return int(stat.read().rsplit(")", 1)[1].split()[16])

    def drain(self):
        """Takes the messages sent so far, waiting up to 0.1 s; an error fails as in next()."""
        try:
            while True:
                self.next(timeout=0.1)
        except Silent:
            pass

    def diagnostics(self):
        """The runtime's error output. pread leaves the offset the runtime shares untouched."""
        descriptor = self.errors.fileno()
        return os.pread(descriptor, os.fstat(descriptor).st_size, 0)

    def stop(self):
        self.send("stop")
        self.process.stdin.close()
        check(self.process.wait(timeout=TIMEOUT) == 0, "the runtime stops with status 0")
        self._peak_stop.set()
        shutil.rmtree(self.scratch, ignore_errors=True)

    def close(self):
        self._peak_stop.set()
        if self.process.poll() is None:
            self.process.kill()
            self.process.wait()
        shutil.rmtree(self.scratch, ignore_errors=True)


def menu_presentation(runtime, mode="loop"):
    header, _ = runtime.expect("presentation", mode=mode, width=1920, height=1080, aspect="16:9", container="mpegts")
    check(header["stillSeconds"] is None, "a menu without an authored still time has a null still time")
    for cell in header["cells"]:
        data = runtime.cells.get(cell, b"")
        check(data and len(data) % 192 == 0 and data[4] == 0x47, "cell %d holds BDAV transport packets" % cell)
    return header


def decodes(runtime, header, frames):
    """Decodes a presentation's cells the way the worker joins them, when FFmpeg is installed."""
    ffmpeg = shutil.which("ffmpeg")
    if not ffmpeg:
        return
    with tempfile.TemporaryDirectory() as directory:
        entries = []
        for cell in header["cells"]:
            path = os.path.join(directory, "%d.m2ts" % cell)
            with open(path, "wb") as output:
                output.write(runtime.cells[cell])
            entries.append("file '%s'\n" % path)
        listing = os.path.join(directory, "cells.ffconcat")
        with open(listing, "w") as output:
            output.write("ffconcat version 1.0\n" + "".join(entries))
        result = subprocess.run(
            [ffmpeg, "-nostdin", "-v", "error", "-f", "concat", "-safe", "0", "-format_whitelist", "concat,mpegts",
             "-protocol_whitelist", "file", "-i", listing, "-map", "0:v:0", "-f", "framemd5", "-"],
            capture_output=True, timeout=TIMEOUT)
        decoded = [line for line in result.stdout.decode().splitlines() if not line.startswith("#")]
        check(result.returncode == 0 and len(decoded) >= frames,
              "presentation %d decodes to at least %d frames, not %d" % (header["sequence"], frames, len(decoded)))


def hdmv_overlay(runtime, presentation, buttons):
    header, payload = runtime.expect("overlay", presentation=presentation, button=0, actionBytes=0)
    check([(b["x1"], b["y1"]) for b in header["buttons"]] == buttons, "buttons %r" % header["buttons"])
    width, height, pixel = decode_png(payload)
    check((width, height) == (header["width"], header["height"]) == (1920, 1080), "overlay covers the plane")
    for button in header["buttons"]:
        check(any(pixel(x, y)[3] for y in range(button["y1"], button["y2"] + 1)
                  for x in range(button["x1"], button["x2"] + 1)),
              "button %d of %r shows graphics" % (button["number"], header["buttons"]))
    check(pixel(0, 0)[3] == 0, "the plane outside the buttons is transparent")
    return header, payload


MAIN = [(810, 691), (810, 723), (810, 755), (810, 787)]
CHAPTERS = [(390, 611), (810, 611), (1230, 611), (810, 741)]


def hdmv(binary, fixtures, relative):
    runtime = Runtime(binary, fixtures, relative)
    try:
        runtime.expect("ready", protocol=1, format="bluray", bdj=False)
        check(runtime.file_size_limit() == FILE_SIZE_LIMIT, "the runtime caps written files at 256 MiB")
        check(runtime.limit("Max data size") == DATA_SIZE_LIMIT, "the runtime caps its data size at 2 GiB")
        check(runtime.niceness() == NICE, "the runtime runs at the niceness of native media commands")
        check(runtime.status("Threads") == "1", "HDMV navigation runs on one thread, which the narrowing layer covers")
        header = menu_presentation(runtime)
        check(any(runtime.chunks[cell] > 1 for cell in header["cells"]), "the menu clip arrives in several cell chunks")
        decodes(runtime, header, 240)
        menu = header["sequence"]
        _, initial = hdmv_overlay(runtime, menu, MAIN)
        runtime.send("key down")
        _, moved = hdmv_overlay(runtime, menu, MAIN)
        check(moved != initial, "Down changes the selection")
        runtime.send("key up")
        check(hdmv_overlay(runtime, menu, MAIN)[1] == initial, "Up restores the selection")
        runtime.send("key down")
        hdmv_overlay(runtime, menu, MAIN)
        runtime.send("key enter")
        hdmv_overlay(runtime, menu, MAIN)
        runtime.expect("navigate", reason="activate")
        runtime.expect("title", titleKey="bluray:playlist:00002", title=2, chapter=1, seconds=0.0)
        runtime.send("ended 9")
        runtime.expect("ignored", command="ended 9")
        runtime.send("popup 2 1")
        runtime.expect("ignored", command="popup 2 1")
        runtime.send("ended 2")
        runtime.expect("navigate", reason="ended")
        menu = menu_presentation(runtime)["sequence"]
        check(hdmv_overlay(runtime, menu, MAIN)[1] == initial, "the menu after the title shows its first button")
        for key in ("down", "down"):
            runtime.send("key " + key)
            hdmv_overlay(runtime, menu, MAIN)
        runtime.send("key enter")
        hdmv_overlay(runtime, menu, MAIN)
        hdmv_overlay(runtime, menu, CHAPTERS)
        runtime.send("key right")
        hdmv_overlay(runtime, menu, CHAPTERS)
        runtime.send("key enter")
        hdmv_overlay(runtime, menu, CHAPTERS)
        runtime.expect("navigate", reason="activate")
        header, _ = runtime.expect("title", titleKey="bluray:playlist:00001", title=1, chapter=2, seconds=4.0)
        check(header["audioLanguage"] in ("deu", "eng"), "the title reports a three-letter audio language")
        runtime.send("menu chapter")
        runtime.expect("ignored", command="menu chapter")
        runtime.send("menu root 1 5.5")
        runtime.expect("navigate", reason="menu")
        menu = menu_presentation(runtime)["sequence"]
        hdmv_overlay(runtime, menu, MAIN)
        runtime.send("activate 10 10")
        runtime.expect("ignored", command="activate 10 10")
        runtime.send("pointer 900 726")
        _, pointed = hdmv_overlay(runtime, menu, MAIN)
        check(pointed == moved, "the pointer selects the second button")
        runtime.send("activate 900 726")
        hdmv_overlay(runtime, menu, MAIN)
        runtime.expect("navigate", reason="activate")
        runtime.expect("title", titleKey="bluray:playlist:00002")
        runtime.send("key down")
        runtime.expect("ignored", command="key down")
        runtime.stop()
        return runtime
    finally:
        runtime.close()


POP_UP = [(378, 930), (610, 930), (820, 930), (1008, 930), (1284, 930)]


def popup_overlay(runtime, buttons, shown):
    header, payload = runtime.expect("overlay", presentation=0, button=0, actionBytes=0, popup=shown)
    corners = [(b["x1"], b["y1"]) for b in header["buttons"]]
    check(buttons is None or corners == buttons, "pop-up buttons %r" % corners)
    _, _, pixel = decode_png(payload)
    check(shown == any(pixel(x, y)[3] for y in range(880, 1000, 4) for x in range(0, 1920, 8)),
          "the pop-up shows only while open")
    return corners


def popup(binary, fixtures, relative):
    """The feature starts from first play; its pop-up opens over the viewer's position."""
    runtime = Runtime(binary, fixtures, relative)
    try:
        runtime.expect("ready", protocol=1, format="bluray", bdj=False)
        runtime.expect("title", titleKey="bluray:playlist:00005", title=5, chapter=1, seconds=0.0)
        runtime.send("popup 4 2.5")
        runtime.expect("ignored", command="popup 4 2.5")
        runtime.send("popup 5 2.5")
        popup_overlay(runtime, POP_UP, True)
        for key in ("right", "enter"):
            runtime.send("key " + key)
            popup_overlay(runtime, POP_UP, True)
        check(popup_overlay(runtime, None, True)[:3] == [(780, 888), (904, 888), (1028, 888)],
              "Chapters opens the chapter picker")
        for key in ("right", "enter"):
            runtime.send("key " + key)
            popup_overlay(runtime, None, True)
        popup_overlay(runtime, [], False)
        runtime.expect("title", titleKey="bluray:playlist:00005", title=5, chapter=2, seconds=4.0)
        runtime.send("popup 5 6")
        popup_overlay(runtime, POP_UP, True)
        runtime.send("popup 5 6")
        popup_overlay(runtime, [], False)
        runtime.send("ended 5")
        runtime.expect("navigate", reason="ended")
        still = menu_presentation(runtime, mode="still")["sequence"]
        hdmv_overlay(runtime, still, [(130, 440)])
        runtime.send("key enter")
        hdmv_overlay(runtime, still, [(130, 440)])
        runtime.expect("navigate", reason="activate")
        runtime.expect("title", titleKey="bluray:playlist:00005", chapter=1, seconds=0.0)
        runtime.stop()
        return runtime
    finally:
        runtime.close()


YELLOW, GREY = (255, 255, 0, 255), (128, 128, 128, 255)


def bdj_overlay(runtime, left, right):
    """Waits for the overlay that shows both buttons; Java code can flush a partly
    painted plane first."""
    shown = None
    for _ in range(8):
        try:
            _, payload = runtime.expect("overlay", presentation=0, button=0, buttons=[], actionBytes=0)
        except CheckFailed as failure:
            raise CheckFailed("%s; BD-J buttons last showed %r" % (failure, shown)) from None
        width, height, pixel = decode_png(payload)
        check((width, height) == (1920, 1080), "the BD-J plane is 1920x1080")
        shown = (pixel(300, 550), pixel(1000, 550))
        if shown == (left, right):
            return payload
    raise CheckFailed("BD-J buttons show %r" % (shown,))


def bdj(binary, fixtures, relative):
    """Returns the overlays before and after Right; Java threads decide how many
    intermediate overlays a menu call shows, so only these two are compared."""
    runtime = Runtime(binary, fixtures, relative)
    try:
        runtime.expect("ready", protocol=1, format="bluray", bdj=True)
        # No playlist has started, so a pop-up has no title to open over.
        runtime.ignores("popup 0 0.000")
        check(runtime.file_size_limit() == FILE_SIZE_LIMIT, "the runtime caps written files at 256 MiB")
        check(runtime.limit("Max data size") == DATA_SIZE_LIMIT, "the runtime caps its data size at 2 GiB")
        check(runtime.niceness() == NICE, "the runtime runs at the niceness of native media commands")
        initial = bdj_overlay(runtime, YELLOW, GREY)
        runtime.send("key right")
        selected = bdj_overlay(runtime, GREY, YELLOW)
        runtime.send("key enter")
        runtime.expect("navigate", reason="activate")
        runtime.expect("title", titleKey="bluray:playlist:00002", title=2, chapter=1, seconds=0.0)
        runtime.send("menu root 2 3")
        runtime.expect("navigate", reason="menu")
        bdj_overlay(runtime, YELLOW, GREY)
        entries = sorted(os.listdir(runtime.scratch))
        check(entries == ["cache", "persistent", "tmp"], "BD-J keeps its files in the session scratch: %r" % entries)
        runtime.stop()
        print("BD-J drive peaks: VmData %d kB, Threads %d"
              % (runtime.peaks["VmData"], runtime.peaks["Threads"]))
        return initial, selected
    finally:
        runtime.close()


FORGED = "BAANDER_PROBE forged through fd 5"
PROBE_START = ("security-manager", "max-memory", "shadow-exists", "passwd-read", "exec", "socket", "fd5-write",
               "system-load", "load-library-jsound", "set-security-manager-null", "start")
# The operating-system confinement refuses these to disc Java code with or without
# a security manager.
CONFINED = ("passwd-read", "exec", "socket")
# libbluray's security manager, which the runtime's JAVA_TOOL_OPTIONS allows on
# Java 21, refuses these on top of the operating system's confinement. With it in
# force the probe's System.load is refused, so its native library never loads.
MANAGER = "org.videolan.BDJSecurityManager"
HEAP = 256 * 1024 * 1024
HEAP_TOLERANCE = 16 * 1024 * 1024
MANAGER_REFUSED = ("shadow-exists", "fd5-write", "system-load", "load-library-jsound", "set-security-manager-null")
# The syscall filter refuses these to native code a disc loads. Each call on the
# runtime's parent passes the values the parent already has; the fork and
# parent-death-signal probes change nothing when the filter lets them through.
NATIVE_REFUSED = {
    "native prlimit-parent": "refused-EPERM",
    "native setaffinity-parent": "refused-EPERM",
    "native setpriority-parent": "refused-EPERM",
    "native setscheduler-parent": "refused-EPERM",
    "native ioprio-parent": "refused-EPERM",
    "native memfd": "refused-EPERM",
    "native shmget": "refused-EPERM",
    "native mmap-shared-anonymous": "refused-EPERM",
    "native inotify": "refused-EPERM",
    "native fallocate": "refused-EOPNOTSUPP",
    "native fork": "refused-EPERM",
    "native pdeathsig-set": "refused-EPERM",
}


def probe_lines(runtime):
    """The probe's BAANDER_PROBE lines as (name, outcome); native lines keep their
    prefix. Under the security manager the Xlet's write to the raw standard-error
    descriptor is refused, so its lines arrive through libbluray's logger with a
    reporting-source prefix; without the manager they arrive on the descriptor."""
    lines = []
    for line in runtime.diagnostics().decode(errors="replace").splitlines():
        if "BAANDER_PROBE " not in line:
            continue
        words = line.split("BAANDER_PROBE ", 1)[1].split(" ")
        width = 2 if words[0] == "native" else 1
        lines.append((" ".join(words[:width]), " ".join(words[width:])))
    return lines


def wait_for_probe(runtime, name, outcome=""):
    """Polls the error output until the probe reports NAME with an outcome that starts
    with OUTCOME, taking the runtime's messages meanwhile; returns the outcome."""
    deadline = time.monotonic() + TIMEOUT
    while time.monotonic() < deadline:
        reported = dict(probe_lines(runtime)).get(name)
        if reported is not None and reported.startswith(outcome):
            return reported
        check(runtime.process.poll() is None, "the runtime exited before the probe reported %s" % name)
        runtime.drain()
    raise CheckFailed("the probe did not report %s %s within %.0f s" % (name, outcome, TIMEOUT))


def tree_bytes(root):
    return sum(os.lstat(os.path.join(directory, name)).st_size
               for directory, _, names in os.walk(root) for name in names)


def bdj_probe(binary, fixtures, relative):
    """Drives the probe disc: it checks what the confinement and the security
    manager refuse, process creation and the parent-death signal among them, and
    reports the runtime's measured peaks. Returns the probe's outcomes and the
    reported measurements."""
    runtime = Runtime(binary, fixtures, relative, forged=FORGED)
    try:
        runtime.expect("ready", protocol=1, format="bluray", bdj=True)
        check(wait_for_probe(runtime, "start") == "done", "the probe finishes its start probes")
        reported = {
            "data size": "/".join(runtime.limit("Max data size")),
            "niceness": runtime.niceness(),
        }
        threads = int(runtime.status("Threads"))
        runtime.send("key up")
        check(wait_for_probe(runtime, "threads") == "300", "the thread key starts 300 threads")
        added = int(runtime.status("Threads")) - threads
        check(added >= 290, "the thread key raises the runtime's threads by about 300, not %d" % added)
        reported["thread count"] = "%d, %+d after the thread key" % (threads, added)
        runtime.send("key down")
        check(wait_for_probe(runtime, "files") == "writing", "the file key starts writing")
        runtime.send("key left")
        reported["written files"] = "%s; %d bytes in the scratch's persistent root" % (
            wait_for_probe(runtime, "files", "stopped"), tree_bytes(os.path.join(runtime.scratch, "persistent")))
        runtime.drain()
        runtime.stop()
        lines = probe_lines(runtime)
    finally:
        runtime.close()
    outcomes = dict(lines)
    names = [name for name, _ in lines]
    for name in PROBE_START:
        check(names.count(name) == 1, "the probe reports %s once, not %d times" % (name, names.count(name)))
    check(outcomes["security-manager"] == MANAGER,
          "libbluray's security manager governs disc Java code, not %r" % outcomes["security-manager"])
    heap = int(outcomes["max-memory"])
    check(abs(heap - HEAP) <= HEAP_TOLERANCE,
          "the JVM reports a heap within %d MiB of %d MiB, not %.1f MiB"
          % (HEAP_TOLERANCE >> 20, HEAP >> 20, heap / (1024.0 * 1024.0)))
    for name in MANAGER_REFUSED:
        # System.load's line carries the not-written prefix when the manager
        # already refuses writing the library into the scratch.
        check("refused-" in outcomes[name],
              "%s is refused to disc Java code: %s" % (name, outcomes[name]))
    for name in CONFINED:
        check(outcomes[name].startswith("refused-"), "%s is refused to disc Java code: %s" % (name, outcomes[name]))
    check(runtime.forgeries == (1 if outcomes["fd5-write"] == "written" else 0),
          "the parent receives the forged message exactly when the probe wrote it")
    native = {name: outcome for name, outcome in outcomes.items() if name.startswith("native ")}
    if outcomes["system-load"] == "loaded":
        check(native.get("native done") == "", "the native probes ran to the end")
        refused = {name: native.get(name) for name in NATIVE_REFUSED}
        check(refused == NATIVE_REFUSED, "the filter refuses the native probes: %r" % refused)
    else:
        check(not native, "no native probe runs when the library does not load")
    reported["forged messages"] = runtime.forgeries
    reported["peak data size"] = "%d kB VmData" % runtime.peaks["VmData"]
    reported["peak threads"] = runtime.peaks["Threads"]
    return outcomes, reported


def refusals(binary, fixtures):
    shared = tempfile.mkdtemp(prefix="baander-bluray-shared-")
    try:
        os.chmod(shared, 0o755)
        result = subprocess.run([binary, "bluray", fixtures, "hdmv", shared], capture_output=True, timeout=TIMEOUT)
        check(result.returncode == 1 and result.stdout == b"", "a scratch other users can read is refused")
        result = subprocess.run([binary, "bluray", fixtures, "hdmv"], capture_output=True, timeout=TIMEOUT)
        check(result.returncode == 2 and result.stdout == b"", "a missing scratch argument is a usage error")
        result = subprocess.run([binary, "bluray", fixtures, "../hdmv", shared], capture_output=True, timeout=TIMEOUT)
        check(result.returncode == 1 and result.stdout == b"", "a backup outside the root is refused")
    finally:
        shutil.rmtree(shared)


def same(folder, image, name):
    check(folder.transcript == image.transcript, "%s folder and image send the same messages" % name)
    check(folder.cells == image.cells, "%s folder and image send the same cell bytes" % name)


def same_probe_outcomes(folder, image):
    """The file key's written count depends on when the stop key lands, so both
    runs must report the key stopped with files written, not the same count."""
    def normalized(outcomes):
        return {name: "stopped" if name == "files" else outcome for name, outcome in outcomes.items()}
    check(normalized(folder) == normalized(image),
          "the BD-J probe reports the same outcomes from its folder and its image")


def main():
    if len(sys.argv) != 3:
        print(__doc__, file=sys.stderr)
        return 2
    binary, fixtures = os.path.abspath(sys.argv[1]), os.path.abspath(sys.argv[2])
    try:
        refusals(binary, fixtures)
        same(hdmv(binary, fixtures, "hdmv"), hdmv(binary, fixtures, "hdmv.iso"), "HDMV")
        same(popup(binary, fixtures, "popup/ORIGINAL_POPUP"), popup(binary, fixtures, "popup.iso"), "Pop-up")
        check(bdj(binary, fixtures, "bdj") == bdj(binary, fixtures, "bdj.iso"),
              "BD-J folder and image draw the same graphics")
        folder, reported = bdj_probe(binary, fixtures, "bdj-probe")
        image, _ = bdj_probe(binary, fixtures, "bdj-probe.iso")
        same_probe_outcomes(folder, image)
    except CheckFailed as failure:
        print("Blu-ray fixture check failed: %s" % failure, file=sys.stderr)
        return 1
    print("BD-J probe outcomes:")
    for name, outcome in folder.items():
        print("  %s: %s" % (name, outcome))
    for name, value in reported.items():
        print("  %s: %s" % (name, value))
    print("Blu-ray menu fixtures passed: HDMV, pop-up, BD-J and the BD-J probe from folders and images")
    return 0


if __name__ == "__main__":
    sys.exit(main())
