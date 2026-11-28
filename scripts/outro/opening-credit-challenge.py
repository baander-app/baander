#!/usr/bin/env python3
"""Add a development-only opening cast card without changing closing-credit labels."""
import argparse
import hashlib
import json
import os
import subprocess
from pathlib import Path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--ffmpeg", default="ffmpeg")
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    manifest = json.loads(args.manifest.read_text())
    rows = [row for row in manifest["episodes"] if row["split"] == "development"]
    for row in rows:
        source = Path(row["source"]["path"])
        row["source"]["path"] = str(source if source.is_absolute() else args.manifest.parent / source)
    target = next(row for row in rows if row["case"] == "opening-theme")
    if hashlib.sha256(Path(target["source"]["path"]).read_bytes()).hexdigest() != target["source"]["fileHash"]:
        raise ValueError("The selected source changed after its labels were frozen")
    output = args.output / "opening-cast-card.mkv"
    condition = "gte(t,10)*lt(t,40)"
    filters = [f"drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='{condition}'"]
    filters.extend(f"drawtext=text='{text}':fontcolor=white:fontsize=14:x=(w-tw)/2:y={y}:enable='{condition}'" for text, y in (
        ("STARRING ORIGINAL ACTORS", 40), ("ACTOR ONE AS CHARACTER", 80), ("PRODUCED BY ORIGINAL FIXTURE", 120)))
    subprocess.run([args.ffmpeg, "-nostdin", "-v", "error", "-y", "-i", target["source"]["path"], "-map", "0:v:0", "-map", "0:a:0", "-vf", ",".join(filters), "-c:v", "ffv1", "-threads", "1", "-c:a", "copy", "-fflags", "+bitexact", "-flags:v", "+bitexact", str(output)], check=True)
    target["source"]["path"] = str(output)
    target["source"]["fileHash"] = hashlib.sha256(output.read_bytes()).hexdigest()
    target["case"] = "opening-cast-card"
    target["expectedAbstention"] = True
    for row in rows:
        row["source"]["path"] = os.path.relpath(row["source"]["path"], args.output)
    manifest.update(version="opening-cast-card-development-v1", episodes=rows)
    manifest["labelProvenance"] = "Original generated development media. A visual opening cast card was inserted at 10-40 seconds over the existing opening theme. All closing-credit labels remain unchanged. Multiple plausible sequences require abstention. No held-out media included."
    output_manifest = args.output / "manifest.json"
    output_manifest.write_text(json.dumps(manifest, indent=2) + "\n")
    print(output_manifest)


if __name__ == "__main__":
    main()
