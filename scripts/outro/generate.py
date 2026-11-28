#!/usr/bin/env python3
"""Generate original video, frozen visual credit labels, and separate season splits."""
import argparse
import hashlib
import json
import subprocess
import wave
from pathlib import Path

import numpy as np

RATE = 11025
VERSION = "synthetic-outro-v1"


def music(seed, seconds):
    rng = np.random.default_rng(seed)
    t = np.arange(seconds * RATE) / RATE
    notes = rng.choice([130.81, 146.83, 164.81, 174.61, 196, 220, 246.94, 261.63, 293.66, 329.63], seconds * 4 + 1)
    frequency = notes[(t * 4).astype(int)]
    envelope = 0.55 + 0.45 * np.exp(-8 * (t % 0.25))
    signal = sum(np.sin(2 * np.pi * frequency * harmonic * t) / harmonic for harmonic in (1, 2, 3, 5))
    return (6500 * envelope * signal).astype("<i2")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path)
    parser.add_argument("--ffmpeg", default="ffmpeg")
    parser.add_argument("--variant", type=int, choices=[1, 2], default=1)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    rows = []
    seeds = (("development", 104729), ("held-out", 7919)) if args.variant == 1 else (("development", 15485863), ("held-out", 32452843))
    version = VERSION if args.variant == 1 else "synthetic-outro-visual-v2"
    for split, seed in seeds:
        theme = music(seed, 30)
        # First visual credit and acoustic onset are independent labels.
        specs = [
            ("reference-a", 70, 70, True, 125),
            ("reference-b", 80, 80, True, 125),
            ("chapterless", 90, 90, False, 125),
            ("opening-theme", 95, 95, False, 135),
            ("music-over-dialogue", 105, 90, False, 135),
            ("no-credits", None, 90, False, 125),
            ("post-credits-scene", 60, 60, False, 125),
            ("alternate-edition", 85, 85, False, 125),
            ("shared-owned", 70, 70, True, 200),
            ("shared-unowned", 70, 70, False, 200),
        ]
        if args.variant == 2:
            specs.extend((name, None, 90, False, 135) for name in ("generic-title-card", "upper-left-card", "subtitle-scene", "bright-object"))
        for number, (name, credit, acoustic, chapter, duration) in enumerate(specs, 1):
            shift = int(np.random.default_rng(seed + number).integers(-8, 9)) if args.variant == 2 else 0
            acoustic += shift
            credit = credit + shift if credit is not None else None
            duration += 15 if args.variant == 2 else 0
            identity = f"{split}-{name}"
            audio = music(seed + 100 + number, duration)
            audio[acoustic * RATE:(acoustic + 30) * RATE] = theme
            intervals = [] if credit is None else [(credit, credit + (20 if name == "post-credits-scene" else 30))]
            chapters = [(credit, credit + 30, "End Credits")] if chapter and not name.startswith("shared-") else []
            if name == "opening-theme":
                audio[10 * RATE:40 * RATE] = theme
            if name.startswith("shared-"):
                second = 170 + shift
                audio[second * RATE:(second + 30) * RATE] = theme
                intervals.append((second, second + 30))
                if chapter:
                    chapters = [(0, 100, "S01E09"), (credit, min(credit + 30, 100), "End Credits"), (100, duration, "S01E10"), (second, second + 30, "End Credits")]
            wav = args.output / f"{identity}.wav"
            with wave.open(str(wav), "wb") as stream:
                stream.setparams((1, 2, RATE, 0, "NONE", "not compressed"))
                stream.writeframes(audio.tobytes())
            metadata = args.output / f"{identity}.ffmetadata"
            metadata.write_text(";FFMETADATA1\n" + "".join(f"[CHAPTER]\nTIMEBASE=1/1000\nSTART={start * 1000}\nEND={end * 1000}\ntitle={title}\n" for start, end, title in chapters))
            filters = ["drawtext=text='SCENE':fontcolor=white:fontsize=22:x=10:y=10"]
            for start, end in intervals:
                condition = f"gte(t,{start})*lt(t,{end})"
                filters.extend([f"drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='{condition}'", f"drawtext=text='END CREDITS':fontcolor=white:fontsize=22:x=(w-tw)/2:y=(h-th)/2:enable='{condition}'"])
                if args.variant == 2:
                    filters.extend(f"drawtext=text='{text}':fontcolor=white:fontsize=12:x=(w-tw)/2:y={y}:enable='{condition}'" for text, y in (("CAST AND CREW", 40), ("ACTOR ONE AS CHARACTER", 120), ("DIRECTED BY ORIGINAL FIXTURE", 145)))
            if name in ("generic-title-card", "upper-left-card", "bright-object"):
                condition = f"gte(t,{acoustic})*lt(t,{acoustic + 30})"
                filters.append(f"drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='{condition}'")
                if name == "bright-object":
                    filters.append(f"drawbox=x=145:y=75:w=30:h=30:color=white:t=fill:enable='{condition}'")
                else:
                    position = "x=(w-tw)/2:y=(h-th)/2" if name == "generic-title-card" else "x=10:y=10"
                    filters.append(f"drawtext=text='EPISODE TITLE':fontcolor=white:fontsize=22:{position}:enable='{condition}'")
            if name == "subtitle-scene":
                filters.append(f"drawtext=text='Ordinary dialogue':fontcolor=white:fontsize=16:x=(w-tw)/2:y=h-25:enable='gte(t,{acoustic})*lt(t,{acoustic + 30})'")
            container = args.output / f"{identity}.mkv"
            subprocess.run([args.ffmpeg, "-nostdin", "-v", "error", "-y", "-f", "lavfi", "-i", f"color=c=navy:s=320x180:r=10:d={duration}", "-i", str(wav), "-i", str(metadata), "-map", "0:v", "-map", "1:a", "-map_metadata", "2", "-map_chapters", "2", "-vf", ",".join(filters), "-c:v", "ffv1", "-threads", "1", "-c:a", "pcm_s16le", "-fflags", "+bitexact", "-flags:v", "+bitexact", "-flags:a", "+bitexact", str(container)], check=True)
            digest = hashlib.sha256(container.read_bytes()).hexdigest()
            for member in range(2 if name.startswith("shared-") else 1):
                episode = identity + (f"-{member + 1}" if name.startswith("shared-") else "")
                expected = intervals[member][0] * 1000 if intervals else None
                rows.append({"split": split, "season": f"{version}-{split}", "episode": episode, "edition": "selected-alternate" if name == "alternate-edition" else "selected-default", "case": name,
                             "seasonNumber": 1, "episodeNumber": (9 + member if name.startswith("shared-") else number),
                             "path": "chapter" if chapter else "fingerprint", "expectedStartMs": expected,
                             "expectedAbstention": credit is None or name == "shared-unowned",
                             "visualCreditIntervalsMs": [[a * 1000, b * 1000] for a, b in intervals],
                             "source": {"linkId": episode, "episodeId": episode, "fileId": identity, "fileHash": digest, "path": container.name, "durationMs": duration * 1000, "audioStreamIndex": 1, "sourceTimestampOrigin": 0.0, "chapters": []}})
            wav.unlink()
            metadata.unlink()
    manifest = {"version": version, "kind": "synthetic", "labelProvenance": "Original generated picture and audio. First-credit labels are fixed insertion times, independent of detector output. No external media.", "episodes": rows}
    (args.output / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")
    print(args.output / "manifest.json")


if __name__ == "__main__":
    main()
