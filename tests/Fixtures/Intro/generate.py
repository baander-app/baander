#!/usr/bin/env python3
"""Write deterministic PCM inputs and labels; no downloaded or personal media."""
import argparse
import array
import hashlib
import json
import math
import random
import struct
import subprocess
import wave
from pathlib import Path

RATE = 11025
VERSION = "synthetic-intro-v2"


def music(seed, seconds):
    rng = random.Random(seed)
    notes = [rng.choice([130.81, 146.83, 164.81, 174.61, 196, 220, 246.94, 261.63, 293.66, 329.63]) for _ in range(seconds * 4 + 1)]
    samples = []
    for i in range(seconds * RATE):
        t = i / RATE
        note = notes[int(t * 4)]
        envelope = 0.55 + 0.45 * math.exp(-8 * (t % 0.25))
        value = sum(math.sin(2 * math.pi * note * harmonic * t) / harmonic for harmonic in (1, 2, 3, 5))
        samples.append(int(6500 * envelope * value))
    return samples


def generate_delayed(output):
    """Put the same 30-second title after three different cold opens."""
    rows = []
    theme = array.array("h", music(104729, 30))
    for number, start in enumerate((120, 170, 300), start=1):
        identity = f"delayed-{number}"
        background = array.array("h", music(234571 + (number - 1) * 17, 32))
        track = (background * 19)[:start * RATE] + theme
        track.extend((background * 19)[:(600 - start - 30) * RATE])
        wav = output / f"{identity}.wav"
        with wave.open(str(wav), "wb") as stream:
            stream.setparams((1, 2, RATE, 0, "NONE", "not compressed"))
            stream.writeframes(track.tobytes())
        container = wav.with_suffix(".mkv")
        subprocess.run(["ffmpeg", "-nostdin", "-v", "error", "-y", "-i", str(wav),
                        "-c:a", "pcm_s16le", "-fflags", "+bitexact", "-flags:a", "+bitexact",
                        str(container)], check=True)
        rows.append({
            "split": "development", "season": "delayed-titles", "episode": identity,
            "seasonNumber": 1, "episodeNumber": number, "edition": "selected-default",
            "path": "fingerprint", "expected": {"startMs": start * 1000, "endMs": (start + 30) * 1000},
            "source": {"linkId": identity, "episodeId": identity, "fileId": identity,
                       "fileHash": hashlib.sha256(container.read_bytes()).hexdigest(), "path": container.name,
                       "durationMs": 600000, "audioStreamIndex": 0, "sourceTimestampOrigin": 0, "chapters": []},
        })
    manifest = {"version": "delayed-titles-v1", "kind": "synthetic", "episodes": rows}
    (output / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")
    print(output / "manifest.json")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--delayed-titles", action="store_true", help="generate the two-to-five-minute cold-open cohort")
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    if args.delayed_titles:
        generate_delayed(args.output)
        return
    rows = []
    for split, seed in (("development", 104729), ("held-out", 7919)):
        theme = music(seed, 30)
        specs = [
            ("chapter", 8, "chapter"),
            ("standard", 12, "shared"),
            ("cold-open", 47, "shared"),
            ("alternate-edition", 23, "shared"),
            ("pilot", None, "absent"),
            ("unique-intro-miss", 31, "unique"),
            ("late-intro", 70, "late"),
        ]
        for number, (name, start, kind) in enumerate(specs):
            identity = f"{split}-{name}"
            path = args.output / f"{identity}.wav"
            samples = music(seed + 100 + number, 125)
            if start is not None:
                segment = music(seed + 500, 30) if kind == "unique" else theme
                samples[start * RATE:(start + 30) * RATE] = segment
            # The same music under closing credits must not change the intro label.
            if kind == "shared":
                samples[90 * RATE:120 * RATE] = theme
            with wave.open(str(path), "wb") as stream:
                stream.setparams((1, 2, RATE, 0, "NONE", "not compressed"))
                stream.writeframes(struct.pack(f"<{len(samples)}h", *samples))
            digest = hashlib.sha256(path.read_bytes()).hexdigest()
            source = {"linkId": identity, "episodeId": identity, "fileId": identity,
                      "fileHash": digest, "path": str(path.resolve()), "durationMs": 125000,
                      "audioStreamIndex": 0, "sourceTimestampOrigin": 0.0,
                      "chapters": [{"start": start, "end": start + 30, "title": "Opening"}] if kind == "chapter" else []}
            rows.append({"split": split, "season": f"{VERSION}-{split}", "episode": identity,
                         "seasonNumber": 1, "episodeNumber": number + 1,
                         "edition": "selected-alternate" if name == "alternate-edition" else "selected-default",
                         "provenance": "Generated PCM; boundaries fixed before detector execution; not independently labeled television.",
                         "expected": None if start is None else {"startMs": start * 1000, "endMs": (start + 30) * 1000},
                         "path": "chapter" if kind == "chapter" else "fingerprint", "source": source})
        # Two labeled occurrences share a single selected file.
        combined = (list(reversed(samples)) * 2)[:170 * RATE]
        for start in (15, 105):
            combined[start * RATE:(start + 30) * RATE] = theme
        path = args.output / f"{split}-multi-episode.wav"
        with wave.open(str(path), "wb") as stream:
            stream.setparams((1, 2, RATE, 0, "NONE", "not compressed"))
            stream.writeframes(struct.pack(f"<{len(combined)}h", *combined))
        digest = hashlib.sha256(path.read_bytes()).hexdigest()
        headings = [{"title": f"S01E{8 + i:02}", "start": i * 85, "end": (i + 1) * 85} for i in (0, 1)]
        for i, start in enumerate((15, 105)):
            identity = f"{split}-multi-{i}"
            rows.append({"split": split, "season": f"{VERSION}-{split}", "episode": identity,
                         "seasonNumber": 1, "episodeNumber": i + 8,
                         "edition": "selected-shared-file", "provenance": "Generated PCM with episode chapter headings embedded in Matroska.",
                         "expected": {"startMs": start * 1000, "endMs": (start + 30) * 1000}, "path": "fingerprint",
                         "source": {"linkId": identity, "episodeId": identity, "fileId": f"{split}-multi-file", "fileHash": digest,
                                    "path": str(path.resolve()), "durationMs": 170000, "audioStreamIndex": 0,
                                    "sourceTimestampOrigin": 0.0, "chapters": headings}})
    converted = {}
    for row in rows:
        original = row["source"]["path"]
        if original not in converted:
            container = str(Path(original).with_suffix(".mkv"))
            metadata = Path(original).with_suffix(".ffmetadata")
            chapter_text = ";FFMETADATA1\n"
            for chapter in row["source"]["chapters"]:
                chapter_text += f"[CHAPTER]\nTIMEBASE=1/1000\nSTART={int(chapter['start'] * 1000)}\nEND={int(chapter['end'] * 1000)}\ntitle={chapter['title']}\n"
            metadata.write_text(chapter_text)
            subprocess.run(["ffmpeg", "-nostdin", "-v", "error", "-y", "-i", original,
                            "-i", str(metadata), "-map_metadata", "1", "-map_chapters", "1",
                            "-c:a", "pcm_s16le", "-fflags", "+bitexact", "-flags:a", "+bitexact", container], check=True)
            converted[original] = (container, hashlib.sha256(Path(container).read_bytes()).hexdigest())
        container, digest = converted[original]
        row["source"]["path"], row["source"]["fileHash"] = Path(container).name, digest
    manifest = {"version": VERSION, "kind": "synthetic", "episodes": rows}
    (args.output / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")
    print(args.output / "manifest.json")


if __name__ == "__main__":
    main()
