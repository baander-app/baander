#!/usr/bin/env python3
"""Cross-platform verification for a Bånder Qt media prefix.

The prefix must carry libmpv 0.42+ linked against FFmpeg 8.1 built with the
LGPLv2.1+ configuration (libbac, libplacebo, OpenSSL, platform hardware
acceleration; no GPL or non-free components), the libbac static library,
FFmpeg shared libraries and matching headers/pkg-config files.
"""

from __future__ import annotations

import argparse
import ctypes
import os
import re
import shlex
import shutil
import stat
import struct
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import NoReturn

FORBIDDEN_CONFIG_FLAGS = (
    "--enable-gpl",
    "--enable-nonfree",
    "--enable-libfdk-aac",
    "--enable-libx264",
    "--enable-libx265",
    "--enable-libxvid",
    "--enable-libvidstab",
    "--enable-libdvdnav",
    "--enable-libdvdread",
)
REQUIRED_CONFIG_FLAGS = (
    "--enable-libbac",
    "--enable-libplacebo",
    "--enable-openssl",
    "--enable-shared",
    "--disable-static",
    "--enable-version3",
)
FORBIDDEN_LIBRARY_PREFIXES = (
    "libfdk", "libx264", "libx265", "libxvid", "libvidstab", "libdvdnav", "libdvdread",
)
REQUIRED_DECODERS = (
    "h264",
    "hevc",
    "vvc",
    "av1",
    "aac",
    "ac3",
    "eac3",
    "dca",
    "truehd",
    "flac",
    "opus",
    "vorbis",
    "mp3",
    "mpeg2video",
    "vp9",
)
# The sound chain of the client, the filters of its analysis and the video output.
REQUIRED_FILTERS = ("baander_sound", "asplit", "ebur128", "astats", "pan", "bandpass", "ametadata", "libplacebo")
WINDOWS_SYSTEM_DLLS = {
    "advapi32.dll", "avicap32.dll", "avrt.dll", "bcrypt.dll", "cfgmgr32.dll",
    "comctl32.dll", "comdlg32.dll", "crypt32.dll", "d2d1.dll", "d3d11.dll",
    "d3d9.dll", "d3dcompiler_47.dll", "dbghelp.dll", "dnsapi.dll",
    "dwmapi.dll", "dwrite.dll", "dxgi.dll", "dxva2.dll", "gdi32.dll",
    "imm32.dll", "iphlpapi.dll", "kernel32.dll", "ksuser.dll", "mf.dll",
    "mfplat.dll", "mfreadwrite.dll", "mfuuid.dll", "msimg32.dll",
    "msvcrt.dll", "ncrypt.dll", "netapi32.dll", "ntdll.dll", "ole32.dll",
    "oleaut32.dll", "opengl32.dll", "pathcch.dll", "powrprof.dll",
    "propsys.dll", "psapi.dll", "rpcrt4.dll", "secur32.dll", "setupapi.dll",
    "shcore.dll", "shell32.dll", "shlwapi.dll", "ucrtbase.dll", "user32.dll",
    "userenv.dll", "usp10.dll", "uxtheme.dll", "version.dll", "winhttp.dll",
    "winmm.dll", "ws2_32.dll", "wtsapi32.dll",
}
WINDOWS_RUNTIME_PREFIXES = (
    "avcodec", "avdevice", "avfilter", "avformat", "avutil", "swresample",
    "swscale", "mpv", "libmpv", "placebo", "libplacebo", "shaderc",
    "libcrypto", "libssl", "vulkan-1.dll", "zlib", "libz", "libgcc",
    "libstdc++", "libwinpthread", "libiconv", "libintl", "liblzma",
    "libbz2", "libzstd", "libssp", "libwinpthread",
)


def fail(message: str) -> NoReturn:
    print(f"qt media check failed: {message}", file=sys.stderr)
    raise SystemExit(1)


def require(condition: bool, message: str) -> None:
    if not condition:
        fail(message)


# As in build-qt-media-native.py.
MACOS_MINIMUM = (15, 0)


def host_platform() -> str:
    if sys.platform == "darwin":
        return "macos"
    if os.name == "nt" or sys.platform.startswith(("win", "cygwin", "msys")):
        return "windows"
    return "linux"


def host_arch() -> str:
    machine = os.uname().machine if hasattr(os, "uname") else os.environ.get("PROCESSOR_ARCHITECTURE", "x86_64")
    normalized = machine.lower()
    if normalized in ("arm64", "aarch64"):
        return "arm64"
    return "x86_64"


def run(command: list[str], env: dict[str, str] | None = None, timeout: int = 120) -> subprocess.CompletedProcess[str]:
    try:
        return subprocess.run(
            command,
            env=env,
            text=True,
            encoding="utf-8",
            errors="replace",
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            timeout=timeout,
            check=False,
        )
    except FileNotFoundError:
        fail(f"required tool is missing: {command[0]}")
    except subprocess.TimeoutExpired:
        fail(f"command timed out: {' '.join(command)}")


def first_match_line(text: str, pattern: str) -> str:
    match = re.search(pattern, text, re.MULTILINE)
    return match.group(1).strip() if match else ""


def has_codec(text: str, name: str) -> bool:
    return re.search(r"^\s*[A-Z.]+\s+" + re.escape(name) + r"(?:\s|$)", text, re.MULTILINE) is not None


def has_listed(text: str, name: str) -> bool:
    return re.search(r"^\s*" + re.escape(name) + r"(?:\s|$)", text, re.MULTILINE) is not None


def has_filter(text: str, name: str) -> bool:
    return re.search(r"^\s*[A-Z.]+\s+" + re.escape(name) + r"(?:\s|$)", text, re.MULTILINE) is not None


def command_env(prefix: Path, platform: str) -> dict[str, str]:
    env = os.environ.copy()
    libdir = prefix / "lib"
    bindir = prefix / "bin"
    if platform == "windows":
        env["PATH"] = str(bindir) + os.pathsep + env.get("PATH", "")
    elif platform == "macos":
        env["DYLD_LIBRARY_PATH"] = str(libdir) + (":" + env["DYLD_LIBRARY_PATH"] if env.get("DYLD_LIBRARY_PATH") else "")
    else:
        env["LD_LIBRARY_PATH"] = str(libdir) + (":" + env["LD_LIBRARY_PATH"] if env.get("LD_LIBRARY_PATH") else "")
    return env


def binaries(prefix: Path, platform: str) -> tuple[Path, Path]:
    suffix = ".exe" if platform == "windows" else ""
    return prefix / "bin" / f"ffmpeg{suffix}", prefix / "bin" / f"ffprobe{suffix}"


def find_lib(prefix: Path, platform: str, stem: str, windows_only_bin: bool = False) -> Path | None:
    libdir = prefix / "lib"
    bindir = prefix / "bin"
    patterns: list[tuple[Path, tuple[str, ...]]]
    if platform == "windows":
        patterns = [(bindir, (f"{stem}*.dll", f"lib{stem}*.dll"))]
    elif platform == "macos":
        patterns = [(libdir, (f"lib{stem}*.dylib",))]
        if not windows_only_bin:
            patterns.append((bindir, (f"lib{stem}*.dylib",)))
    else:
        patterns = [(libdir, (f"lib{stem}.so", f"lib{stem}.so.*"))]
    for directory, globs in patterns:
        for pattern in globs:
            matches = sorted(directory.glob(pattern))
            if matches:
                return matches[0]
    return None


def require_files(prefix: Path, platform: str) -> dict[str, object]:
    require((prefix / "include" / "mpv" / "client.h").is_file(), "include/mpv/client.h is missing")
    require((prefix / "include" / "bac" / "aac.h").is_file(), "include/bac/aac.h is missing")
    for header in ("libavfilter/baander_sound.h", "libavformat/avformat.h", "libavcodec/avcodec.h", "libavutil/avutil.h", "libswresample/swresample.h"):
        require((prefix / "include" / header).is_file(), f"include/{header} is missing")
    for pc in ("libavfilter", "libavformat", "libavcodec", "libavutil", "libswresample", "bac"):
        candidates = [prefix / "lib" / "pkgconfig" / f"{pc}.pc", prefix / "lib64" / "pkgconfig" / f"{pc}.pc"]
        require(any(path.is_file() for path in candidates), f"{pc} pkg-config file is missing")
    if platform == "windows":
        static_bac = [prefix / "lib" / name for name in ("bac.lib", "libbac.lib", "libbac.a")]
    else:
        static_bac = [prefix / "lib" / "libbac.a"]
    require(any(path.is_file() for path in static_bac), "libbac static library is missing")
    found: dict[str, object] = {}
    for stem in ("avcodec", "avfilter", "avformat", "avutil", "swresample"):
        path = find_lib(prefix, platform, stem)
        require(path is not None, f"shared FFmpeg library {stem} is missing")
        found[stem] = path
    # libplacebo may be linked statically into FFmpeg (the Docker build) or
    # shipped as a shared library (native builds); verify the FFmpeg filter and
    # configuration separately.
    found["placebo"] = find_lib(prefix, platform, "placebo")
    mpv = find_lib(prefix, platform, "mpv")
    require(mpv is not None, "libmpv shared library is missing")
    found["mpv"] = mpv
    ffmpeg, ffprobe = binaries(prefix, platform)
    require(ffmpeg.is_file() and os.access(ffmpeg, os.X_OK), f"ffmpeg executable is missing at {ffmpeg}")
    require(ffprobe.is_file() and os.access(ffprobe, os.X_OK), f"ffprobe executable is missing at {ffprobe}")
    found["ffmpeg"] = ffmpeg
    found["ffprobe"] = ffprobe
    return found


def parse_buildconf(text: str) -> str:
    """The configure options without the quotes that configure puts around a value such as '@rpath'."""
    lines = text.splitlines()
    for index, line in enumerate(lines):
        if "configuration:" not in line:
            continue
        rest = line.split("configuration:", 1)[1].strip()
        if rest:
            return " ".join(shlex.split(rest))
        parts: list[str] = []
        for next_line in lines[index + 1:]:
            stripped = next_line.strip()
            if not stripped:
                break
            if not stripped.startswith(("--", "'")):
                break
            parts.append(stripped)
        return " ".join(shlex.split(" ".join(parts)))
    return ""


def check_ffmpeg(prefix: Path, platform: str, found: dict[str, object], env: dict[str, str]) -> str:
    ffmpeg = str(found["ffmpeg"])
    version = run([ffmpeg, "-hide_banner", "-version"], env=env)
    require(version.returncode == 0, f"ffmpeg -version failed: {version.stdout}")
    require("ffmpeg version 8.1" in version.stdout, f"FFmpeg is not version 8.1: {version.stdout.splitlines()[:1]}")
    buildconf = run([ffmpeg, "-hide_banner", "-buildconf"], env=env)
    require(buildconf.returncode == 0, f"ffmpeg -buildconf failed: {buildconf.stdout}")
    config = parse_buildconf(buildconf.stdout) or parse_buildconf(version.stdout)
    require(bool(config), "FFmpeg did not report its configuration line")
    for flag in REQUIRED_CONFIG_FLAGS:
        require(flag in config.split(), f"FFmpeg configuration lacks {flag}")
    for flag in FORBIDDEN_CONFIG_FLAGS:
        require(flag not in config, f"FFmpeg configuration contains forbidden {flag}")
    lower = config.lower()
    require("libfdk-aac" not in lower and "libfdk_aac" not in lower, "FFmpeg configuration contains libfdk_aac")
    platform_flags = {
        "macos": ("--enable-videotoolbox", "--enable-audiotoolbox", "--install-name-dir=@rpath"),
        "windows": ("--enable-d3d11va", "--enable-dxva2", "--enable-vulkan"),
        "linux": ("--enable-vaapi", "--enable-vulkan"),
    }[platform]
    for flag in platform_flags:
        require(flag in config, f"FFmpeg configuration lacks {flag} for {platform}")

    encoders = run([ffmpeg, "-hide_banner", "-encoders"], env=env).stdout
    decoders = run([ffmpeg, "-hide_banner", "-decoders"], env=env).stdout
    for codec in ("libbac", "aac"):
        require(has_codec(encoders, codec), f"{codec} encoder is missing")
        require(has_codec(decoders, codec), f"{codec} decoder is missing")
    for codec in ("libfdk_aac", "libx264", "libx265", "libxvid", "libvidstab"):
        require(codec not in encoders and codec not in decoders, f"forbidden codec {codec} is present")
    for codec in REQUIRED_DECODERS:
        require(has_codec(decoders, codec), f"{codec} decoder is missing")

    muxers = run([ffmpeg, "-hide_banner", "-muxers"], env=env).stdout
    require(re.search(r"^\s*[A-Z.]+\s+spdif(?:\s|$)", muxers, re.MULTILINE) is not None, "spdif muxer is missing")
    protocols = run([ffmpeg, "-hide_banner", "-protocols"], env=env).stdout
    require(has_listed(protocols, "https"), "https protocol is missing")
    require(has_listed(protocols, "tls"), "tls protocol is missing")
    filters = run([ffmpeg, "-hide_banner", "-filters"], env=env).stdout
    for name in REQUIRED_FILTERS:
        require(has_filter(filters, name), f"{name} filter is missing")
    hwaccels = run([ffmpeg, "-hide_banner", "-hwaccels"], env=env).stdout
    hw_required = {"macos": ("videotoolbox",), "windows": ("d3d11va", "dxva2"), "linux": ("vaapi", "vulkan")}[platform]
    for name in hw_required:
        require(has_listed(hwaccels, name), f"{name} hwaccel is missing")
    require(has_listed(hwaccels, "vulkan"), "vulkan hwaccel is missing")

    with tempfile.TemporaryDirectory(prefix="baander-qt-media-check-") as tmp:
        work = Path(tmp)
        bac = work / "bac.aac"
        result = run([
            ffmpeg, "-hide_banner", "-v", "error", "-y", "-f", "lavfi",
            "-i", "sine=frequency=440:sample_rate=48000:duration=0.2",
            "-c:a", "libbac", "-b:a", "128k", "-f", "adts", str(bac),
        ], env=env)
        require(result.returncode == 0 and bac.is_file() and bac.stat().st_size > 0, f"libbac encode failed: {result.stdout}")
        # A program that has set no functions for it, such as this one, gets the samples back.
        sums = [run([
            ffmpeg, "-hide_banner", "-v", "error", "-f", "lavfi",
            "-i", "sine=frequency=440:sample_rate=48000:duration=0.2",
            "-af", audio_filter, "-c:a", "pcm_f32le", "-f", "md5", "-",
        ], env=env) for audio_filter in ("aformat=sample_fmts=flt", "baander_sound=key=1")]
        require(all(result.returncode == 0 for result in sums), f"baander_sound failed: {sums[-1].stdout}")
        require(sums[0].stdout == sums[1].stdout, "baander_sound changed samples that nobody processes")
        spdif = work / "tone.spdif"
        result = run([
            ffmpeg, "-hide_banner", "-v", "error", "-y", "-f", "lavfi",
            "-i", "sine=frequency=440:sample_rate=48000:duration=0.2",
            "-c:a", "ac3", "-f", "spdif", str(spdif),
        ], env=env)
        require(result.returncode == 0 and spdif.is_file() and spdif.stat().st_size > 0, f"spdif muxer failed: {result.stdout}")
    return config


def check_mpv(prefix: Path, platform: str, found: dict[str, object], env: dict[str, str]) -> None:
    libmpv = str(found["mpv"])
    if platform == "windows":
        try:
            os.add_dll_directory(str(prefix / "bin"))  # type: ignore[attr-defined]
        except (AttributeError, FileNotFoundError):
            pass
    try:
        loaded = ctypes.CDLL(libmpv)
        api = loaded.mpv_client_api_version
        api.restype = ctypes.c_ulong
        require(api() != 0, "libmpv client API version is 0")
    except OSError as error:
        fail(f"libmpv could not be loaded: {error}")
    mpv_bin = prefix / "bin" / ("mpv.exe" if platform == "windows" else "mpv")
    if mpv_bin.is_file() and os.access(mpv_bin, os.X_OK):
        version = run([str(mpv_bin), "--no-config", "-v", "--version"], env=env)
        require(version.returncode == 0, "mpv --version failed")
        require("-Dgpl=false" in version.stdout, "mpv configuration lacks -Dgpl=false")
        require("-Dlibmpv=true" in version.stdout, "mpv configuration lacks -Dlibmpv=true")
        features = first_match_line(version.stdout, r"List of enabled features: (.*)")
        for feature in ("vulkan", "libplacebo"):
            require(f" {feature} " in f" {features} ", f"libmpv feature {feature} is missing")
        platform_features = {
            "linux": ("wayland", "pipewire", "alsa", "vaapi", "vaapi-wayland"),
            "macos": ("coreaudio", "videotoolbox"),
            "windows": ("wasapi", "d3d11"),
        }[platform]
        for feature in platform_features:
            if feature == "wasapi":
                require("wasapi" in features or "wasapi" in version.stdout.lower(), "libmpv WASAPI feature is missing")
            else:
                require(feature in features, f"libmpv feature {feature} is missing")
        for vo in ("gpu-next",):
            help_text = run([str(mpv_bin), "--no-config", "--vo=help"], env=env).stdout
            require(re.search(r"^\s*" + re.escape(vo) + r"(?:\s|$)", help_text, re.MULTILINE) is not None, f"mpv {vo} output is missing")
    else:
        # cplayer=false (native libmpv builds) has no mpv command; provenance records its configuration.
        pass


def check_vulkan_proc_addr(prefix: Path, platform: str, found: dict[str, object], env: dict[str, str]) -> None:
    target = Path(found["placebo"]) if found.get("placebo") else Path(found["mpv"])
    if platform == "windows":
        result = run(["objdump", "-p", str(target)], env=env)
        require("vkGetInstanceProcAddr" in result.stdout,
                f"{target.name} does not import vkGetInstanceProcAddr (libplacebo built without vk-proc-addr)")
    elif platform == "macos":
        result = run(["nm", "-u", str(target)], env=env)
        require("_vkGetInstanceProcAddr" in result.stdout,
                f"{target.name} does not reference vkGetInstanceProcAddr (libplacebo built without vk-proc-addr)")
    else:
        result = run(["nm", "-D", "--undefined-only", str(target)], env=env)
        require("vkGetInstanceProcAddr" in result.stdout,
                f"{target.name} does not reference vkGetInstanceProcAddr (libplacebo built without vk-proc-addr)")


def parse_ldd(text: str) -> list[tuple[str, str]]:
    dependencies: list[tuple[str, str]] = []
    for line in text.splitlines():
        match = re.match(r"\s*(\S+)\s+=>\s+(\S+)", line)
        if match:
            dependencies.append((match.group(1), match.group(2)))
        elif re.match(r"\s*\S+\s+\(0x", line):
            dependencies.append((line.split()[0], line.split()[0]))
    return dependencies


def check_linux_linkage(prefix: Path, found: dict[str, object]) -> None:
    libdirs = [prefix / "lib", prefix / "lib64"]
    libdir = next((directory for directory in libdirs if directory.is_dir()), prefix / "lib")
    names = ["mpv", "avcodec", "avfilter", "avformat", "avutil", "swresample"]
    if found.get("placebo"):
        names.append("placebo")
    names += ["ffmpeg", "ffprobe"]
    for name in names:
        target = Path(found[name])
        ldd = run(["ldd", str(target)])
        require(ldd.returncode == 0, f"ldd failed for {target.name}: {ldd.stdout}")
        require("not found" not in ldd.stdout, f"{target.name} has unresolved shared libraries: {ldd.stdout}")
        for dependency, resolved in parse_ldd(ldd.stdout):
            require(not dependency.lower().startswith(FORBIDDEN_LIBRARY_PREFIXES),
                    f"{target.name} links forbidden library {dependency}")
            if dependency.startswith(("libav", "libsw", "libmpv", "libplacebo")):
                require(Path(resolved).resolve().is_relative_to(libdir.resolve()),
                        f"{target.name} links {dependency} outside the prefix: {resolved}")
    check_paths = [found[name] for name in ("mpv", "avcodec", "avfilter", "avformat", "avutil", "swresample")]
    if found.get("placebo"):
        check_paths.append(found["placebo"])
    check_paths += [found["ffmpeg"], found["ffprobe"]]
    for path in check_paths:
        dynamic = run(["readelf", "-d", str(Path(path))])
        if dynamic.returncode != 0:
            continue
        for line in dynamic.stdout.splitlines():
            if "RPATH" in line or "RUNPATH" in line:
                value = line.split("[", 1)[-1].split("]", 1)[0]
                for entry in value.split(":"):
                    if not entry:
                        continue
                    if "$ORIGIN" in entry:
                        continue
                    require(Path(entry).is_absolute() and Path(entry).exists() and Path(entry).resolve().is_relative_to(prefix.resolve()),
                            f"{Path(path).name} has an absolute or stale rpath {entry}")


def macos_minimum(load_commands: str) -> tuple[int, ...]:
    """The oldest macOS of `otool -l`, from LC_BUILD_VERSION or the older LC_VERSION_MIN_MACOSX."""
    match = re.search(r"cmd LC_BUILD_VERSION\n(?:.*\n)*?\s*minos (\S+)", load_commands) \
        or re.search(r"cmd LC_VERSION_MIN_MACOSX\n(?:.*\n)*?\s*version (\S+)", load_commands)
    require(match is not None, "a library names no minimum macOS")
    return tuple(int(part) for part in match.group(1).split("."))


def check_macos_linkage(prefix: Path, found: dict[str, object]) -> None:
    libraries = sorted(path for path in (prefix / "lib").glob("*.dylib") if not path.is_symlink())
    for target in [*libraries, Path(found["ffmpeg"]), Path(found["ffprobe"])]:
        linked = run(["otool", "-L", str(target)])
        require(linked.returncode == 0, f"otool -L failed for {target.name}: {linked.stdout}")
        lines = [line.strip() for line in linked.stdout.splitlines() if line.strip()]
        for line in lines[1:]:
            dependency = line.split(" (", 1)[0].strip()
            require("not found" not in line, f"{target.name} has a missing dependency: {line}")
            require(not Path(dependency).name.lower().startswith(FORBIDDEN_LIBRARY_PREFIXES),
                    f"{target.name} links forbidden library {dependency}")
            if dependency.startswith("@rpath/"):
                require((prefix / "lib" / dependency[len("@rpath/"):]).is_file(),
                        f"{target.name} links missing @rpath dependency {dependency}")
                continue
            if dependency.startswith(("@loader_path/", "@executable_path/")):
                relative = dependency.split("/", 1)[1]
                require((target.parent / relative).resolve().is_file(),
                        f"{target.name} links unresolved relative dependency {dependency}")
                continue
            if dependency.startswith(("/usr/lib/", "/System/Library/", "/Library/Apple/")):
                continue
            fail(f"{target.name} has an absolute non-system dependency: {dependency}")
        if target.suffix == ".dylib":
            ident = run(["otool", "-D", str(target)])
            id_lines = [line.strip() for line in ident.stdout.splitlines() if line.strip() and not line.endswith(":")]
            if id_lines:
                require(id_lines[0].startswith(("@rpath/", "@loader_path/")),
                        f"{target.name} has a non-relocatable install name: {id_lines[0]}")
        rpaths = run(["otool", "-l", str(target)]).stdout
        minimum = macos_minimum(rpaths)
        require(minimum <= MACOS_MINIMUM,
                f"{target.name} needs macOS {'.'.join(map(str, minimum))}, and the client runs from {'.'.join(map(str, MACOS_MINIMUM))} on")
        rpath_values = re.findall(r"cmd LC_RPATH.*?\n(?:.*\n)*?\s*path (.+?) \(offset", rpaths)
        for rpath in rpath_values:
            require(rpath.startswith(("@loader_path", "@executable_path", "@rpath")),
                    f"{target.name} has an absolute rpath: {rpath}")
        require(any(rpath.startswith(("@loader_path", "@executable_path")) for rpath in rpath_values),
                f"{target.name} has no @loader_path/@executable_path rpath")


def pe_imports(path: Path) -> list[str]:
    data = path.read_bytes()
    if len(data) < 0x40 or data[:2] != b"MZ":
        fail(f"{path.name} is not a PE file")
    offset = struct.unpack_from("<I", data, 0x3C)[0]
    if data[offset:offset + 4] != b"PE\0\0":
        fail(f"{path.name} has an invalid PE header")
    coff = offset + 4
    machine, section_count, _, _, _, optional_size, _ = struct.unpack_from("<HHIIIHH", data, coff)
    optional = coff + 20
    magic = struct.unpack_from("<H", data, optional)[0]
    if magic == 0x20B:
        import_rva, _ = struct.unpack_from("<II", data, optional + 112 + 8)
    elif magic == 0x10B:
        import_rva, _ = struct.unpack_from("<II", data, optional + 96 + 8)
    else:
        fail(f"{path.name} has an unknown optional header")
    section_table = optional + optional_size
    sections = []
    for index in range(section_count):
        base = section_table + index * 40
        virtual_size, virtual_address, raw_size, raw_pointer = struct.unpack_from("<IIII", data, base + 8)
        sections.append((virtual_address, virtual_size, raw_pointer, raw_size))

    def rva_to_offset(rva: int) -> int | None:
        for virtual_address, virtual_size, raw_pointer, raw_size in sections:
            if virtual_address <= rva < virtual_address + max(virtual_size, raw_size):
                pointer = raw_pointer + (rva - virtual_address)
                return pointer if pointer < len(data) else None
        return None

    imports: list[str] = []
    if import_rva == 0:
        return imports
    descriptor = rva_to_offset(import_rva)
    if descriptor is None:
        return imports
    while descriptor + 20 <= len(data):
        original_first_thunk, timestamp, forwarder, name_rva, first_thunk = struct.unpack_from("<IIIII", data, descriptor)
        if original_first_thunk == 0 and timestamp == 0 and forwarder == 0 and name_rva == 0 and first_thunk == 0:
            break
        if name_rva:
            name_offset = rva_to_offset(name_rva)
            if name_offset is not None:
                end = data.find(b"\0", name_offset)
                if end >= 0:
                    imports.append(data[name_offset:end].decode("ascii", errors="replace"))
        descriptor += 20
    return imports


def check_windows_linkage(prefix: Path, found: dict[str, object]) -> None:
    bindir = prefix / "bin"
    libdir = prefix / "lib"
    files = sorted(list(bindir.glob("*.dll")) + list(bindir.glob("*.exe")))
    require(bool(files), "no Windows DLL or executable files are present in bin/")
    available = {path.name.lower(): path for path in bindir.glob("*.dll")}
    for path in files:
        for imported in pe_imports(path):
            require("/" not in imported and "\\" not in imported and ":" not in imported,
                    f"{path.name} imports an absolute path: {imported}")
            require(not imported.lower().startswith(FORBIDDEN_LIBRARY_PREFIXES),
                    f"{path.name} imports forbidden library {imported}")
            lowered = imported.lower()
            if lowered in available:
                continue
            if lowered in WINDOWS_SYSTEM_DLLS or lowered.startswith(("api-ms-win-", "ext-ms-")):
                continue
            fail(f"{path.name} imports {imported}, which is neither in bin/ nor part of Windows")
    for stem in ("avcodec", "avfilter", "avformat", "avutil", "swresample"):
        require(any((libdir / name).is_file() for name in (f"{stem}.lib", f"lib{stem}.lib", f"lib{stem}.dll.a", f"lib{stem}.a")),
                f"{stem} import library is missing in lib/")
    require(any((libdir / name).is_file() for name in ("mpv.lib", "libmpv.lib", "libmpv.dll.a", "libmpv.a")),
            "libmpv import library is missing in lib/")
    require(any((libdir / name).is_file() for name in ("bac.lib", "libbac.lib", "libbac.a")),
            "libbac static library is missing in lib/")


def check_provenance(prefix: Path, platform: str, found: dict[str, object]) -> None:
    provenance = prefix / "share" / "baander-qt-media" / "provenance.txt"
    require(provenance.is_file(), "prefix provenance file is missing")
    text = provenance.read_text(encoding="utf-8", errors="replace")
    require("FFmpeg" in text and "8.1" in text, "provenance does not name FFmpeg 8.1")
    require("lgpl" in text.lower(), "provenance does not state the LGPL license")
    require("apache" in text.lower() and "libbac" in text.lower(), "provenance does not name libbac's Apache-2.0 license")
    require("-Dgpl=false" in text or "gpl=false" in text.lower(), "provenance does not record libmpv -Dgpl=false")
    require(platform in text.lower(), f"provenance does not name target platform {platform}")
    if host_platform() == platform:
        require("ffmpeg" in text.lower(), "provenance does not name FFmpeg")


def main() -> int:
    parser = argparse.ArgumentParser(description="Verify a Bånder Qt media prefix")
    parser.add_argument("--prefix", required=True, help="Qt media prefix directory")
    args = parser.parse_args()
    prefix = Path(args.prefix).expanduser().resolve()
    require(prefix.is_dir(), f"prefix does not exist: {prefix}")
    platform = host_platform()
    found = require_files(prefix, platform)
    env = command_env(prefix, platform)
    config = check_ffmpeg(prefix, platform, found, env)
    check_mpv(prefix, platform, found, env)
    check_vulkan_proc_addr(prefix, platform, found, env)
    if platform == "linux":
        check_linux_linkage(prefix, found)
    elif platform == "macos":
        check_macos_linkage(prefix, found)
    else:
        check_windows_linkage(prefix, found)
    check_provenance(prefix, platform, found)
    print(f"Qt media check passed: {platform} {host_arch()}, FFmpeg 8.1 LGPL configuration, libbac, libplacebo, libmpv {found['mpv']}")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except SystemExit:
        raise
