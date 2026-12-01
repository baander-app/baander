#!/usr/bin/env python3
"""Verify FFmpeg's explicit playlist selection on the synthetic HDMV release fixture."""

import argparse
import subprocess
from pathlib import Path


def decode(ffmpeg: Path, source: Path, position: str, playlist: int | None) -> subprocess.CompletedProcess[bytes]:
    select = [] if playlist is None else ["-playlist", str(playlist)]
    return subprocess.run(
        [
            str(ffmpeg), "-nostdin", "-hide_banner", "-loglevel", "error",
            "-threads", "2", "-ss", position, "-protocol_whitelist", "file,bluray",
            "-format_whitelist", "mpegts", *select, "-i", f"bluray:{source}",
            "-map", "0:v:0", "-an", "-frames:v", "1", "-filter_threads", "1",
            "-pix_fmt", "rgb24", "-threads", "1", "-f", "rawvideo", "pipe:1",
        ],
        capture_output=True,
        timeout=60,
    )


def frame(ffmpeg: Path, source: Path, position: str) -> bytes:
    result = decode(ffmpeg, source, position, playlist=1)
    if result.returncode:
        raise SystemExit(f"{source} at {position}s: {result.stderr.decode(errors='replace')}")
    if len(result.stdout) != 1920 * 1080 * 3:
        raise SystemExit(f"{source} at {position}s returned an unexpected frame size.")
    return result.stdout


def main() -> None:
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("ffmpeg", type=Path)
    cli.add_argument("hdmv_folder", type=Path)
    cli.add_argument("hdmv_iso", type=Path)
    args = cli.parse_args()
    ffmpeg = args.ffmpeg.resolve(strict=True)
    folder = args.hdmv_folder.resolve(strict=True)
    iso = args.hdmv_iso.resolve(strict=True)

    marker = (110 * 1920 + 160) * 3
    for channel, position in enumerate(("0", "4.2", "8.2")):
        decoded = frame(ffmpeg, folder, position)
        if decoded != frame(ffmpeg, iso, position):
            raise SystemExit(f"Folder and ISO frames differ at {position}s.")
        pixel = decoded[marker:marker + 3]
        if pixel[channel] < 180 or any(value > 60 for index, value in enumerate(pixel) if index != channel):
            raise SystemExit(f"Unexpected chapter marker at {position}s: {list(pixel)}")
        print(f"Folder and ISO decoded the same playlist frame at {position}s.", flush=True)

    if decode(ffmpeg, iso, "0", playlist=None).returncode == 0:
        raise SystemExit("Implicit selection accepted a disc without a long playlist.")
    if decode(ffmpeg, iso, "0", playlist=99999).returncode == 0:
        raise SystemExit("Explicit selection accepted a missing playlist.")
    print("Implicit short-playlist and explicit missing-playlist checks passed.")


if __name__ == "__main__":
    main()
