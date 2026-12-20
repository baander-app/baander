#!/usr/bin/env python3
"""Build the Bånder Qt media prefix natively on macOS, Windows and Linux.

The prefix mirrors the Docker qt-media-export layout:
  bin/  include/  lib/  lib/pkgconfig/  share/baander-qt-media/

It builds Bånder Audio Core as a static PIC library, libplacebo 7.387.0 and
FFmpeg 8.1 as shared libraries with the strict LGPLv2.1+ configuration
(libbac, libplacebo, OpenSSL and platform acceleration; no GPL/non-free
options or libraries), then libmpv 0.42.0 with -Dgpl=false.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
from pathlib import Path

SCRIPT_PATH = Path(__file__).resolve()
REPO_ROOT = SCRIPT_PATH.parents[2]
SOURCES_MANIFEST = REPO_ROOT / "docker" / "ffmpeg" / "build-script" / "sources.txt"
MPV_VERSION = "0.42.0"
MPV_URL = f"https://github.com/mpv-player/mpv/archive/refs/tags/v{MPV_VERSION}.tar.gz"
MPV_SHA256 = "bcfebbfa2b65a6d88dc97ea18117831072373e38b5785a2afb874ed4df5070dd"
FFMPEG_ARCHIVE = "FFmpeg-release-8.1.tar.gz"
LIBPLACEBO_ARCHIVE = "libplacebo-7.387.0.tar.gz"
LIBPLACEBO_COMMIT = "275f7dea27924cdd34ab2e6c20e448b6bc4fab65"
LIBPLACEBO_SUBMODULES = {
    "libplacebo-7.387.0-vulkan-headers.tar.gz": "Vulkan-Headers",
    "libplacebo-7.387.0-fast-float.tar.gz": "fast_float",
    "libplacebo-7.387.0-jinja.tar.gz": "jinja",
    "libplacebo-7.387.0-markupsafe.tar.gz": "markupsafe",
}
STAMP_NAME = "native-stamp"
PROVENANCE_NAME = "provenance.txt"
EXCLUDE_NAMES = {".git", "__pycache__", "compile_commands.json", "cmake-build", "build", "node_modules"}
EXCLUDE_SUFFIXES = {".pyc", ".pyo"}


class BuildError(RuntimeError):
    pass


def log(message: str) -> None:
    print(f"[qt-media-native] {message}", flush=True)


def run(command: list[str], *, env: dict[str, str] | None = None, cwd: Path | None = None,
        capture: bool = False, check: bool = True) -> subprocess.CompletedProcess[str]:
    printable = " ".join(str(part) for part in command)
    log(f"> {printable}")
    try:
        result = subprocess.run(
            [str(part) for part in command],
            cwd=str(cwd) if cwd is not None else None,
            env=env,
            text=True,
            encoding="utf-8",
            errors="replace",
            stdout=subprocess.PIPE if capture else None,
            stderr=subprocess.STDOUT if capture else None,
            check=False,
        )
    except FileNotFoundError as error:
        raise BuildError(f"required tool not found: {command[0]} ({error})") from error
    if check and result.returncode != 0:
        if capture and result.stdout:
            print(result.stdout[-6000:], file=sys.stderr)
        raise BuildError(f"command failed with exit code {result.returncode}: {printable}")
    return result


def require_tool(name: str) -> str:
    path = shutil.which(name)
    if not path:
        raise BuildError(f"required host tool is missing: {name}")
    return path


def platform_name() -> str:
    if sys.platform == "darwin":
        return "macos"
    if os.name == "nt" or sys.platform.startswith(("win", "cygwin", "msys")):
        return "windows"
    return "linux"


def default_arch() -> str:
    machine = os.uname().machine if hasattr(os, "uname") else os.environ.get("PROCESSOR_ARCHITECTURE", "x86_64")
    return "arm64" if machine.lower() in ("arm64", "aarch64") else "x86_64"


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for block in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(block)
    return digest.hexdigest()


def tree_hash(*roots: Path) -> str:
    digest = hashlib.sha256()
    files: list[Path] = []
    for root in roots:
        if root.is_file():
            files.append(root)
            continue
        if not root.is_dir():
            continue
        for path in root.rglob("*"):
            if any(part in EXCLUDE_NAMES for part in path.parts):
                continue
            if path.is_file() and path.suffix not in EXCLUDE_SUFFIXES:
                files.append(path)
    for path in sorted(files, key=lambda item: item.as_posix()):
        try:
            relative = path.relative_to(REPO_ROOT).as_posix()
        except ValueError:
            relative = path.as_posix()
        digest.update(relative.encode("utf-8"))
        digest.update(b"\0")
        digest.update(path.read_bytes())
        digest.update(b"\0")
    return digest.hexdigest()


def parse_sources() -> dict[str, dict[str, str]]:
    entries: dict[str, dict[str, str]] = {}
    for raw in SOURCES_MANIFEST.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        parts = line.split()
        if len(parts) < 3:
            continue
        entry = {"pin": parts[1], "source": parts[2]}
        if len(parts) > 3:
            entry["layout"] = parts[3]
        entries[parts[0]] = entry
    return entries


def download(url: str, destination: Path, expected_sha256: str) -> Path:
    destination.parent.mkdir(parents=True, exist_ok=True)
    if destination.is_file() and sha256_file(destination) == expected_sha256:
        return destination
    if destination.exists():
        destination.unlink()
    log(f"download {url}")
    request = urllib.request.Request(url, headers={"User-Agent": "baander-qt-media-native/1"})
    partial = destination.with_name(destination.name + ".part")
    try:
        with urllib.request.urlopen(request, timeout=120) as response, partial.open("wb") as handle:
            while True:
                block = response.read(1024 * 1024)
                if not block:
                    break
                handle.write(block)
    except Exception as error:
        partial.unlink(missing_ok=True)
        raise BuildError(f"download failed for {url}: {error}") from error
    actual = sha256_file(partial)
    if actual != expected_sha256:
        partial.unlink(missing_ok=True)
        raise BuildError(f"sha256 mismatch for {url}: got {actual}, expected {expected_sha256}")
    partial.replace(destination)
    return destination


def fetch_git_archive(entry: dict[str, str], destination: Path) -> Path:
    pin = entry["pin"]
    if not pin.startswith("git:"):
        raise BuildError(f"unsupported source pin {pin}")
    commit = pin.split(":", 1)[1]
    if destination.is_file():
        return destination
    destination.parent.mkdir(parents=True, exist_ok=True)
    temporary = Path(tempfile.mkdtemp(prefix="baander-git-source-"))
    partial = destination.with_name(destination.name + ".part")
    try:
        run(["git", "-c", "init.defaultBranch=source", "init", "-q", temporary])
        run(["git", "-C", temporary, "fetch", "-q", "--depth", "1", entry["source"], commit])
        head = run(["git", "-C", temporary, "rev-parse", "FETCH_HEAD"], capture=True).stdout.strip()
        if head != commit:
            raise BuildError(f"fetched {entry['source']} at {head}, expected {commit}")
        prefix = "" if entry.get("layout") == "flat" else destination.name[: -len(".tar.gz")] + "/"
        run(["git", "-C", temporary, "archive", "--format=tar.gz", f"--prefix={prefix}",
             "-o", partial, "FETCH_HEAD"])
        partial.replace(destination)
    finally:
        shutil.rmtree(temporary, ignore_errors=True)
    return destination


def safe_extract(archive: Path, destination: Path) -> None:
    destination.mkdir(parents=True, exist_ok=True)
    root = destination.resolve()
    with tarfile.open(archive, "r:*") as tar:
        members = []
        for member in tar.getmembers():
            target = (destination / member.name).resolve()
            if not target.is_relative_to(root):
                raise BuildError(f"archive {archive} contains an unsafe path {member.name}")
            members.append(member)
        tar.extractall(destination, members=members, filter="data")


def extract_fresh(archive: Path, destination: Path) -> None:
    if destination.exists():
        shutil.rmtree(destination)
    destination.mkdir(parents=True, exist_ok=True)
    root = destination.resolve()
    with tarfile.open(archive, "r:*") as tar:
        members = tar.getmembers()
        top = members[0].name.split("/", 1)[0] if members else ""
        for member in members:
            target = (destination / member.name).resolve()
            if not target.is_relative_to(root):
                raise BuildError(f"archive {archive} contains an unsafe path {member.name}")
            tar.extract(member, destination, filter="data")
    if top:
        extracted = destination / top
        if extracted.is_dir():
            stage = destination / ".extracted"
            if stage.exists():
                shutil.rmtree(stage)
            extracted.rename(stage)
            for child in list(destination.iterdir()):
                if child != stage:
                    if child.is_dir():
                        shutil.rmtree(child)
                    else:
                        child.unlink()
            for child in list(stage.iterdir()):
                child.rename(destination / child.name)
            shutil.rmtree(stage, ignore_errors=True)


def ensure_sources(build_dir: Path, platform: str, env: dict[str, str]) -> dict[str, Path]:
    entries = parse_sources()
    cache = build_dir / "source-cache"
    cache.mkdir(parents=True, exist_ok=True)
    ffmpeg_entry = entries.get(FFMPEG_ARCHIVE)
    if not ffmpeg_entry or not ffmpeg_entry["pin"].startswith("sha256:"):
        raise BuildError(f"{FFMPEG_ARCHIVE} is missing from {SOURCES_MANIFEST}")
    ffmpeg_archive = download(ffmpeg_entry["source"], cache / FFMPEG_ARCHIVE, ffmpeg_entry["pin"].split(":", 1)[1])
    placeb_entry = entries.get(LIBPLACEBO_ARCHIVE)
    if not placeb_entry:
        raise BuildError(f"{LIBPLACEBO_ARCHIVE} is missing from {SOURCES_MANIFEST}")
    placeb_archive = fetch_git_archive(placeb_entry, cache / LIBPLACEBO_ARCHIVE)
    sub_archives: dict[str, Path] = {}
    for filename, directory in LIBPLACEBO_SUBMODULES.items():
        entry = entries.get(filename)
        if not entry:
            raise BuildError(f"{filename} is missing from {SOURCES_MANIFEST}")
        sub_archives[directory] = fetch_git_archive(entry, cache / filename)
    mpv_archive = download(MPV_URL, cache / f"mpv-{MPV_VERSION}.tar.gz", MPV_SHA256)

    ffmpeg_src = build_dir / "ffmpeg-src"
    extract_fresh(ffmpeg_archive, ffmpeg_src)
    placeb_src = build_dir / "libplacebo-src"
    extract_fresh(placeb_archive, placeb_src)
    for directory, archive in sub_archives.items():
        target = placeb_src / "3rdparty" / directory
        if target.exists():
            shutil.rmtree(target)
        target.mkdir(parents=True, exist_ok=True)
        with tarfile.open(archive, "r:*") as tar:
            tar.extractall(target, filter="data")
        # git archive has one top-level directory; strip it like the Docker stage.
        children = [child for child in target.iterdir()]
        if len(children) == 1 and children[0].is_dir():
            nested = children[0]
            for child in list(nested.iterdir()):
                child.rename(target / child.name)
            nested.rmdir()
    mpv_src = build_dir / "mpv-src"
    extract_fresh(mpv_archive, mpv_src)

    bac_dir = REPO_ROOT / "packages" / "baander-audio-core"
    ffmpeg_src_lib = ffmpeg_src / "libavcodec"
    for source in (REPO_ROOT / "docker" / "ffmpeg" / "bac" / "libavcodec").glob("*.c"):
        shutil.copy2(source, ffmpeg_src_lib / source.name)
    apply_patch(ffmpeg_src, REPO_ROOT / "docker" / "ffmpeg" / "bac" / "ffmpeg-8.1-libbac.patch")
    apply_patch(ffmpeg_src, REPO_ROOT / "docker" / "ffmpeg" / "disc" / "ffmpeg-8.1-explicit-bluray-playlist.patch")
    return {
        "ffmpeg": ffmpeg_src,
        "libplacebo": placeb_src,
        "mpv": mpv_src,
        "bac": bac_dir,
        "ffmpeg_archive_sha": ffmpeg_entry["pin"].split(":", 1)[1],
    }


def apply_patch(source: Path, patch: Path) -> None:
    if not patch.is_file():
        raise BuildError(f"patch is missing: {patch}")
    reverse = run(["git", "-C", source, "apply", "--reverse", "--check", patch], capture=True, check=False)
    if reverse.returncode == 0:
        log(f"patch already applied: {patch.name}")
        return
    check = run(["git", "-C", source, "apply", "--check", patch], capture=True, check=False)
    if check.returncode != 0:
        raise BuildError(f"patch does not apply: {patch.name}\n{check.stdout}")
    run(["git", "-C", source, "apply", patch])


def host_env(prefix: Path, platform: str, arch: str) -> dict[str, str]:
    env = os.environ.copy()
    pkg_paths: list[str] = [str(prefix / "lib" / "pkgconfig")]
    include_paths: list[str] = [str(prefix / "include")]
    lib_paths: list[str] = [str(prefix / "lib")]
    if platform == "macos":
        brew = shutil.which("brew")
        if brew:
            for formula in ("openssl@3", "shaderc", "vulkan-loader", "vulkan-headers", "libplacebo"):
                result = run([brew, "--prefix", formula], capture=True, check=False)
                base = result.stdout.strip() if result.returncode == 0 else ""
                if base:
                    pkg_paths.append(str(Path(base) / "lib" / "pkgconfig"))
                    include_paths.append(str(Path(base) / "include"))
                    lib_paths.append(str(Path(base) / "lib"))
            result = run([brew, "--prefix"], capture=True, check=False)
            if result.returncode == 0 and result.stdout.strip():
                brew_prefix = Path(result.stdout.strip())
                pkg_paths.append(str(brew_prefix / "lib" / "pkgconfig"))
                include_paths.append(str(brew_prefix / "include"))
                lib_paths.append(str(brew_prefix / "lib"))
    existing_pc = env.get("PKG_CONFIG_PATH", "")
    if existing_pc:
        pkg_paths.append(existing_pc)
    env["PKG_CONFIG_PATH"] = os.pathsep.join(dict.fromkeys(pkg_paths))
    existing_cflags = env.get("CFLAGS", "")
    env["CFLAGS"] = " ".join(f"-I{path}" for path in include_paths) + (f" {existing_cflags}" if existing_cflags else "")
    existing_ldflags = env.get("LDFLAGS", "")
    env["LDFLAGS"] = " ".join(f"-L{path}" for path in lib_paths) + (f" {existing_ldflags}" if existing_ldflags else "")
    env["PATH"] = str(prefix / "bin") + os.pathsep + env.get("PATH", "")
    if platform == "macos":
        if not env.get("CC"):
            env["CC"] = shutil.which("clang") or "clang"
        if not env.get("CXX"):
            env["CXX"] = shutil.which("clang++") or "clang++"
    elif platform == "windows":
        if not env.get("CC"):
            env["CC"] = shutil.which("gcc") or shutil.which("clang") or "gcc"
        if not env.get("CXX"):
            env["CXX"] = shutil.which("g++") or shutil.which("clang++") or "g++"
    else:
        if not env.get("CC"):
            env["CC"] = shutil.which("gcc") or shutil.which("clang") or "cc"
        if not env.get("CXX"):
            env["CXX"] = shutil.which("g++") or shutil.which("clang++") or "c++"
    return env


def build_bac(prefix: Path, build_dir: Path, platform: str, arch: str, jobs: int, env: dict[str, str]) -> None:
    source = REPO_ROOT / "packages" / "baander-audio-core"
    build = build_dir / "bac-build"
    if build.exists():
        shutil.rmtree(build)
    configure = [
        "cmake", "-S", str(source), "-B", str(build), "-G", "Ninja",
        "-DCMAKE_BUILD_TYPE=Release",
        f"-DCMAKE_INSTALL_PREFIX={prefix.as_posix()}",
        "-DCMAKE_INSTALL_LIBDIR=lib",
        "-DCMAKE_INSTALL_INCLUDEDIR=include",
        "-DCMAKE_INSTALL_BINDIR=bin",
        "-DCMAKE_POSITION_INDEPENDENT_CODE=ON",
        "-DBAC_AAC_BUILD_ENCODER=ON",
        "-DBAC_AAC_BUILD_DECODER=ON",
        "-DBAC_AAC_BUILD_TESTS=OFF",
        "-DBAC_AAC_BUILD_TOOLS=OFF",
        "-DBAC_AAC_SHARED=OFF",
    ]
    if platform == "macos":
        configure.append(f"-DCMAKE_OSX_ARCHITECTURES={arch}")
    run(configure, env=env)
    run(["cmake", "--build", build, "--target", "install", "--parallel", str(jobs)], env=env)


def build_libplacebo(prefix: Path, build_dir: Path, sources: dict[str, Path], platform: str, jobs: int, env: dict[str, str]) -> None:
    build = build_dir / "libplacebo-build"
    if build.exists():
        shutil.rmtree(build)
    setup = [
        "meson", "setup", str(build), str(sources["libplacebo"]),
        f"--prefix={prefix.as_posix()}",
        "--libdir=lib",
        "--buildtype=release",
        "--default-library=shared",
        "--wrap-mode=nodownload",
        "-Dvulkan=enabled",
        "-Dshaderc=enabled",
        "-Dglslang=disabled",
        "-Dvk-proc-addr=enabled",
        "-Ddovi=enabled",
        "-Dlibdovi=disabled",
        "-Dlcms=disabled",
        "-Dopengl=disabled",
        "-Dd3d11=disabled",
        "-Dxxhash=disabled",
        "-Dunwind=disabled",
        "-Ddemos=false",
        "-Dtests=false",
    ]
    run(setup, env=env)
    run(["meson", "compile", "-C", build, "-j", str(jobs)], env=env)
    run(["meson", "install", "-C", build], env=env)


def ffmpeg_configure_args(prefix: Path, platform: str) -> list[str]:
    args = [
        f"--prefix={prefix.as_posix()}",
        f"--pkgconfigdir={(prefix / 'lib' / 'pkgconfig').as_posix()}",
        "--enable-shared",
        "--disable-static",
        "--enable-version3",
        "--disable-debug",
        "--enable-libbac",
        "--enable-libplacebo",
        "--enable-openssl",
        "--enable-vulkan",
        "--disable-ffplay",
        "--disable-doc",
        "--disable-htmlpages",
        "--disable-manpages",
        "--disable-podpages",
        "--disable-txtpages",
    ]
    if platform == "macos":
        args += ["--enable-videotoolbox", "--enable-audiotoolbox", "--install-name-dir=@rpath",
                 "--disable-xlib", "--disable-libxcb"]
    elif platform == "windows":
        args += ["--enable-d3d11va", "--enable-dxva2", "--disable-xlib", "--disable-libxcb"]
    else:
        args += ["--enable-vaapi", "--enable-libdrm", "--enable-vulkan", "--disable-xlib", "--disable-libxcb"]
    return args


def build_ffmpeg(prefix: Path, build_dir: Path, sources: dict[str, Path], platform: str, jobs: int, env: dict[str, str]) -> None:
    source = sources["ffmpeg"]
    # Run the shell script relative to cwd so MSYS bash does not have to parse a
    # native Windows path with backslashes.
    configure = ["bash", "configure", *ffmpeg_configure_args(prefix, platform)]
    if platform == "linux":
        configure.append("--enable-vaapi")
    if platform != "windows":
        if env.get("CXX") and ("clang" in env["CXX"] or "g++" in env["CXX"]):
            configure.append(f"--extra-libs={' -lc++' if platform == 'macos' else ' -lstdc++'}")
    if platform == "macos":
        configure.append(f"--extra-ldflags=-L{(prefix / 'lib').as_posix()} -Wl,-rpath,@loader_path/../lib")
    else:
        configure.append(f"--extra-ldflags=-L{(prefix / 'lib').as_posix()}")
    configure.append(f"--extra-cflags=-I{(prefix / 'include').as_posix()}")
    run(configure, cwd=source, env=env)
    run(["make", "-j", str(jobs)], cwd=source, env=env)
    run(["make", "install"], cwd=source, env=env)


def build_mpv(prefix: Path, build_dir: Path, sources: dict[str, Path], platform: str, jobs: int, env: dict[str, str]) -> None:
    build = build_dir / "mpv-build"
    if build.exists():
        shutil.rmtree(build)
    setup = [
        "meson", "setup", str(build), str(sources["mpv"]),
        f"--prefix={prefix.as_posix()}",
        "--libdir=lib",
        "--buildtype=release",
        "--default-library=shared",
        "--wrap-mode=nodownload",
        "-Dgpl=false",
        "-Dlibmpv=true",
        "-Dcplayer=false",
        "-Dlibplacebo=enabled",
        "-Dvulkan=enabled",
        "-Dx11=disabled",
        "-Dxv=disabled",
        "-Dgl-x11=disabled",
        "-Dwayland=disabled",
        "-Dalsa=disabled",
        "-Dpipewire=disabled",
        "-Dpulse=disabled",
        "-Djack=disabled",
        "-Dcaca=disabled",
        "-Doss-audio=disabled",
        "-Dopenal=disabled",
        "-Drubberband=disabled",
        "-Dlibarchive=disabled",
        "-Djavascript=disabled",
        "-Dlua=disabled",
        "-Dlibcurl=disabled",
        "-Dlibbluray=disabled",
        "-Ddvdnav=disabled",
        "-Ddvda=disabled",
        "-Dcdda=disabled",
        "-Ddvbin=disabled",
        "-Djpeg=disabled",
        "-Duchardet=disabled",
        "-Dzimg=disabled",
        "-Dsixel=disabled",
        "-Dvapoursynth=disabled",
        "-Dmanpage-build=disabled",
        "-Dhtml-build=disabled",
        "-Dpdf-build=disabled",
        "-Dtests=false",
        "-Dbuild-date=false",
    ]
    if platform == "macos":
        setup += ["-Dcoreaudio=enabled", "-Dvideotoolbox-gl=enabled"]
    elif platform == "windows":
        setup += ["-Dwasapi=enabled", "-Dd3d11=enabled"]
    run(setup, env=env)
    run(["meson", "compile", "-C", build, "-j", str(jobs)], env=env)
    run(["meson", "install", "-C", build], env=env)


def is_system_macos_dependency(path: str) -> bool:
    return path.startswith(("/usr/lib/", "/System/Library/", "/Library/Apple/"))


def otool_dependencies(path: Path) -> list[str]:
    linked = run(["otool", "-L", str(path)], capture=True, check=False)
    if linked.returncode != 0:
        return []
    dependencies: list[str] = []
    for line in linked.stdout.splitlines()[1:]:
        if " (" not in line:
            continue
        dependency = line.split(" (", 1)[0].strip()
        if dependency:
            dependencies.append(dependency)
    return dependencies


def bundle_macos_dependencies(prefix: Path) -> None:
    """Copy non-system dylib dependencies into prefix/lib so the prefix is relocatable."""
    libdir = prefix / "lib"
    libdir.mkdir(parents=True, exist_ok=True)
    pending: list[Path] = []
    for directory in (prefix / "bin", libdir):
        if directory.is_dir():
            pending.extend(path for path in directory.iterdir() if path.is_file())
    seen = {path.name for path in libdir.iterdir()}
    while pending:
        path = pending.pop()
        for dependency in otool_dependencies(path):
            if is_system_macos_dependency(dependency):
                continue
            name = Path(dependency).name
            if dependency.startswith(("@rpath/", "@loader_path/", "@executable_path/")):
                if name not in seen and not (libdir / name).exists():
                    raise BuildError(f"{path.name} depends on unresolved {dependency}")
                continue
            source = Path(dependency)
            if not source.is_file():
                raise BuildError(f"{path.name} depends on missing library {dependency}")
            target = libdir / name
            if name in seen:
                continue
            shutil.copy2(source, target)
            seen.add(name)
            pending.append(target)


def rewrite_macos_prefix(prefix: Path) -> None:
    if not sys.platform == "darwin":
        return
    bundle_macos_dependencies(prefix)
    targets: list[Path] = []
    for directory in (prefix / "bin", prefix / "lib"):
        if not directory.is_dir():
            continue
        for path in directory.iterdir():
            if not path.is_file():
                continue
            if path.suffix == ".dylib" or (directory.name == "bin" and os.access(path, os.X_OK)):
                targets.append(path)
    for path in targets:
        linked = run(["otool", "-L", path], capture=True, check=False)
        if linked.returncode != 0:
            continue
        lines = [line.strip() for line in linked.stdout.splitlines() if line.strip()]
        for line in lines[1:]:
            dependency = line.split(" (", 1)[0].strip()
            if not dependency or dependency.startswith(("@rpath/", "@loader_path/", "@executable_path/", "/usr/lib/", "/System/Library/", "/Library/Apple/")):
                continue
            replacement = "@rpath/" + Path(dependency).name
            run(["install_name_tool", "-change", dependency, replacement, path], capture=True, check=False)
        if path.suffix == ".dylib":
            ident = run(["otool", "-D", path], capture=True, check=False)
            id_lines = [line.strip() for line in ident.stdout.splitlines() if line.strip() and not line.endswith(":")]
            if id_lines and not id_lines[0].startswith(("@rpath/", "@loader_path/", "@executable_path/")):
                run(["install_name_tool", "-id", "@rpath/" + path.name, path], capture=True, check=False)
            rpath = "@loader_path"
        else:
            rpath = "@executable_path/../lib"
        existing = run(["otool", "-l", path], capture=True, check=False).stdout
        if f"path {rpath} (offset" not in existing:
            run(["install_name_tool", "-add_rpath", rpath, path], capture=True, check=False)


def msys_to_path(value: str) -> Path | None:
    candidate = Path(value)
    if candidate.exists():
        return candidate
    match = re.match(r"^/([a-zA-Z])/(.*)$", value)
    if match:
        converted = Path(f"{match.group(1).upper()}:/{match.group(2)}")
        if converted.exists():
            return converted
    match = re.match(r"^/(usr|mingw64|ucrt64|clang64)/(.*)$", value)
    if match:
        bash = shutil.which("bash")
        if bash:
            root = Path(bash).resolve().parent.parent.parent
            converted = root / match.group(1) / match.group(2)
            if converted.exists():
                return converted
    return None


def ensure_windows_import_libs(prefix: Path) -> None:
    libdir = prefix / "lib"
    if not libdir.is_dir():
        return
    for archive in list(libdir.glob("*.dll.a")) + list(libdir.glob("*.a")):
        if archive.name == "libbac.a":
            continue
        name = archive.name
        if name.endswith(".dll.a"):
            stripped = name[:-len(".dll.a")]
        elif name.startswith("lib") and name.endswith(".a"):
            stripped = name[len("lib"):-len(".a")]
        else:
            continue
        if stripped.startswith("lib"):
            stripped = stripped[3:]
        target = libdir / f"{stripped}.lib"
        if not target.exists():
            shutil.copy2(archive, target)


def copy_windows_runtime_dlls(prefix: Path) -> None:
    if os.name != "nt" and not sys.platform.startswith(("win", "cygwin", "msys")):
        return
    bindir = prefix / "bin"
    bindir.mkdir(parents=True, exist_ok=True)
    known = {
        "libcrypto-3-x64.dll", "libssl-3-x64.dll", "libcrypto-3.dll", "libssl-3.dll",
        "libgcc_s_seh-1.dll", "libstdc++-6.dll", "libwinpthread-1.dll",
        "libgcc_s_dw2-1.dll", "libgomp-1.dll", "libssp-0.dll", "zlib1.dll",
        "zlib.dll", "shaderc_shared.dll", "vulkan-1.dll", "liblzma-5.dll",
        "libbz2-1.dll", "libiconv-2.dll", "libintl-8.dll", "libzstd.dll",
    }
    copies = 0
    dirs: list[Path] = []
    for tool in ("gcc", "g++", "clang", "clang++", "cc", "pkg-config", "meson", "cmake"):
        path = shutil.which(tool)
        if path:
            dirs.append(Path(path).parent)
    for var in ("MSYSTEM_PREFIX", "MINGW_PREFIX"):
        value = os.environ.get(var)
        if value:
            dirs.append(Path(value) / "bin")
    for directory in dirs:
        if not directory.is_dir():
            continue
        for name in known:
            candidate = directory / name
            if candidate.is_file() and not (bindir / name).exists():
                shutil.copy2(candidate, bindir / name)
                copies += 1
                if copies > 30:
                    break
    ldd = shutil.which("ldd")
    if ldd:
        for binary in list(bindir.glob("*.dll")) + list(bindir.glob("*.exe")):
            result = run([ldd, str(binary)], capture=True, check=False)
            for line in result.stdout.splitlines():
                match = re.match(r"\s*\S+\s+=>\s+(\S+)\s+\(0x", line)
                if not match:
                    continue
                source = msys_to_path(match.group(1))
                if source is None or not source.is_file():
                    continue
                if source.resolve().parent == bindir.resolve():
                    continue
                destination = bindir / source.name
                if not destination.exists():
                    shutil.copy2(source, destination)


def toolchain_text(platform: str, env: dict[str, str]) -> str:
    parts: list[str] = []
    for label, command in (("CC", [env.get("CC", "cc"), "--version"]), ("CXX", [env.get("CXX", "c++"), "--version"]),
                           ("CMake", ["cmake", "--version"]), ("Meson", ["meson", "--version"]), ("Ninja", ["ninja", "--version"])):
        result = run(command, env=env, capture=True, check=False)
        line = (result.stdout.splitlines() or [""])[0].strip()
        if line:
            parts.append(f"{label}: {line}")
    return "; ".join(parts)


def write_provenance(prefix: Path, platform: str, arch: str, env: dict[str, str], sources: dict[str, Path]) -> None:
    share = prefix / "share" / "baander-qt-media"
    share.mkdir(parents=True, exist_ok=True)
    commit = run(["git", "-C", REPO_ROOT, "rev-parse", "HEAD"], capture=True, check=False).stdout.strip() or "unknown"
    bac_hash = tree_hash(REPO_ROOT / "packages" / "baander-audio-core")
    docker_hash = tree_hash(REPO_ROOT / "docker" / "ffmpeg")
    script_hash = sha256_file(SCRIPT_PATH)
    platform_label = {"macos": "macOS", "windows": "Windows", "linux": "Linux"}[platform]
    platform_flags = {
        "macos": "--enable-videotoolbox --enable-audiotoolbox --install-name-dir=@rpath --enable-vulkan",
        "windows": "--enable-d3d11va --enable-dxva2 --enable-vulkan",
        "linux": "--enable-vaapi --enable-libdrm --enable-vulkan",
    }[platform]
    lines = [
        "Bånder Qt media prefix (native)",
        f"Target: {platform} {arch} ({platform_label})",
        f"Built: {time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())}",
        f"Toolchain: {toolchain_text(platform, env)}",
        f"Repository commit: {commit}",
        f"Source hashes: packages/baander-audio-core tree sha256:{bac_hash}; docker/ffmpeg tree sha256:{docker_hash}; build-qt-media-native.py sha256:{script_hash}",
        f"FFmpeg: 8.1 from docker/ffmpeg ({FFMPEG_ARCHIVE} sha256:{sources['ffmpeg_archive_sha']}; libbac and disc playlist patches)",
        f"FFmpeg configuration: --enable-shared --disable-static --enable-libbac --enable-libplacebo --enable-openssl --enable-vulkan --enable-version3 {platform_flags} (H.264/HEVC/VVC/AV1 decoders)",
        f"libplacebo: 7.387.0 commit {LIBPLACEBO_COMMIT} (Vulkan loader, vkGetInstanceProcAddr and Shaderc)",
        f"libmpv: {MPV_VERSION} ({MPV_URL}, sha256:{MPV_SHA256}) built with -Dgpl=false -Dlibmpv=true -Dlibplacebo=enabled -Dvulkan=enabled",
        "License manifest:",
        "  - Bånder Audio Core (libbac): Apache-2.0",
        "  - FFmpeg 8.1: LGPL-2.1-or-later (no GPL or non-free components)",
        "  - libplacebo 7.387.0: LGPL-2.1-or-later",
        "  - libmpv 0.42.0: LGPL-2.1-or-later (-Dgpl=false)",
        "Source manifest: docker/ffmpeg/build-script/sources.txt",
    ]
    (share / PROVENANCE_NAME).write_text("\n".join(lines) + "\n", encoding="utf-8")


def stamp_for(platform: str, arch: str, env: dict[str, str]) -> dict[str, object]:
    return {
        "version": 1,
        "platform": platform,
        "arch": arch,
        "inputs": tree_hash(
            REPO_ROOT / "packages" / "baander-audio-core",
            REPO_ROOT / "docker" / "ffmpeg",
            SCRIPT_PATH,
        ),
    }


def prefix_ready(prefix: Path, platform: str) -> bool:
    required = [
        prefix / "include" / "mpv" / "client.h",
        prefix / "include" / "bac" / "aac.h",
        prefix / "share" / "baander-qt-media" / PROVENANCE_NAME,
    ]
    suffix = ".exe" if platform == "windows" else ""
    required += [prefix / "bin" / f"ffmpeg{suffix}", prefix / "bin" / f"ffprobe{suffix}"]
    required += [prefix / "lib" / "pkgconfig" / "libavcodec.pc"]
    if not all(path.is_file() for path in required):
        return False
    if platform == "windows":
        return any((prefix / "bin").glob("*.dll"))
    if platform == "macos":
        return any((prefix / "lib").glob("libmpv*.dylib"))
    return any((prefix / "lib").glob("libmpv.so*"))


def read_stamp(prefix: Path) -> dict[str, object] | None:
    path = prefix / "share" / "baander-qt-media" / STAMP_NAME
    if not path.is_file():
        return None
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None


def main() -> int:
    parser = argparse.ArgumentParser(description="Build the Bånder Qt media prefix natively")
    parser.add_argument("--prefix", default=str(REPO_ROOT / "ui" / "qt" / "build" / "qt-media"),
                        help="Install prefix (default: ui/qt/build/qt-media)")
    parser.add_argument("--arch", choices=("arm64", "x86_64"), default=default_arch(),
                        help="Target architecture (default: host architecture)")
    parser.add_argument("--platform", choices=("linux", "macos", "windows"), default=None,
                        help="Target platform (default: host; override for dry-run planning)")
    parser.add_argument("--jobs", type=int, default=max(1, os.cpu_count() or 2), help="Parallel build jobs")
    parser.add_argument("--build-dir", default=os.environ.get("BAANDER_QT_MEDIA_BUILD_DIR"),
                        help="Directory for extracted sources and build trees")
    parser.add_argument("--source-cache", default=None, help="Directory for downloaded source archives")
    parser.add_argument("--force", action="store_true", help="Rebuild even when the prefix stamp matches")
    parser.add_argument("--dry-run", action="store_true", help="Print the build plan without running tools")
    args = parser.parse_args()

    platform = args.platform or platform_name()
    if args.platform and args.platform != platform_name() and not args.dry_run:
        raise SystemExit("--platform differs from the host platform; only --dry-run may override it")
    if args.jobs < 1:
        raise SystemExit("--jobs must be at least 1")
    prefix = Path(args.prefix).expanduser().resolve()
    build_dir = Path(args.build_dir).expanduser().resolve() if args.build_dir else (
        Path(tempfile.gettempdir()) / f"baander-qt-media-{platform}-{args.arch}-build"
    )

    if args.dry_run:
        log(f"platform={platform} arch={args.arch} jobs={args.jobs}")
        log(f"prefix={prefix}")
        log(f"build_dir={build_dir}")
        log("steps: baander-audio-core static PIC -> libplacebo shared (Vulkan/Shaderc) -> FFmpeg 8.1 shared (LGPL, libbac/libplacebo/OpenSSL, platform video) -> libmpv 0.42.0 (-Dgpl=false, libmpv=true) -> platform runtime/install-name rewrite + provenance")
        return 0

    for tool in ("cmake", "meson", "ninja", "pkg-config", "git", "make", "bash"):
        require_tool(tool)
    if platform == "macos":
        require_tool("install_name_tool")
        require_tool("otool")
    if platform in ("linux", "windows"):
        require_tool("nasm")

    stamp = stamp_for(platform, args.arch, {})
    if not args.force and prefix_ready(prefix, platform) and read_stamp(prefix) == stamp:
        log(f"prefix is up to date at {prefix}")
        return 0

    env = host_env(prefix, platform, args.arch)
    build_dir.mkdir(parents=True, exist_ok=True)
    if args.source_cache:
        cache = Path(args.source_cache).expanduser().resolve()
        cache.mkdir(parents=True, exist_ok=True)
        (build_dir / "source-cache").mkdir(parents=True, exist_ok=True)
        # Sources are cached under build_dir/source-cache; if a separate cache is requested,
        # mirror/point through a symlink on POSIX or copy directory on Windows.
        link = build_dir / "source-cache"
        if link.exists() and not link.is_symlink():
            shutil.rmtree(link)
        if link.is_symlink() or link.exists():
            link.unlink()
        try:
            link.symlink_to(cache, target_is_directory=True)
        except OSError:
            shutil.rmtree(link, ignore_errors=True)
            shutil.copytree(cache, link, dirs_exist_ok=True)
    log(f"preparing sources in {build_dir}")
    sources = ensure_sources(build_dir, platform, env)
    if prefix.exists():
        shutil.rmtree(prefix)
    prefix.mkdir(parents=True, exist_ok=True)

    build_bac(prefix, build_dir, platform, args.arch, args.jobs, env)
    build_libplacebo(prefix, build_dir, sources, platform, args.jobs, env)
    build_ffmpeg(prefix, build_dir, sources, platform, args.jobs, env)
    build_mpv(prefix, build_dir, sources, platform, args.jobs, env)

    if platform == "macos":
        rewrite_macos_prefix(prefix)
    elif platform == "windows":
        ensure_windows_import_libs(prefix)
        copy_windows_runtime_dlls(prefix)
    else:
        patchelf = shutil.which("patchelf")
        if patchelf:
            libdir = prefix / "lib"
            for library in list(libdir.glob("lib*.so.*")):
                if library.is_file():
                    run([patchelf, "--set-rpath", "$ORIGIN", library], check=False)
            for tool_name in ("ffmpeg", "ffprobe"):
                tool = prefix / "bin" / tool_name
                if tool.is_file():
                    run([patchelf, "--set-rpath", "$ORIGIN/../lib", tool], check=False)

    write_provenance(prefix, platform, args.arch, env, sources)
    if not prefix_ready(prefix, platform):
        raise BuildError("the prefix was built but required media files are missing")
    share = prefix / "share" / "baander-qt-media"
    (share / STAMP_NAME).write_text(json.dumps(stamp, indent=2) + "\n", encoding="utf-8")
    (share / "build-qt-media-native.py").write_text(SCRIPT_PATH.read_text(encoding="utf-8"), encoding="utf-8")
    log(f"Qt media prefix built at {prefix}")
    log(f"Verify with: python3 docker/ffmpeg/qt-media-check.py --prefix {prefix}")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except BuildError as error:
        print(f"qt-media-native build failed: {error}", file=sys.stderr)
        raise SystemExit(1)
