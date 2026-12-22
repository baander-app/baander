#!/bin/sh
# Generates the two-minute film that tst_preview_desktop plays and downloads, with two audio tracks,
# a subtitle and two chapters. Runs in the preview's application container; ui/qt/README.md has the
# commands.
set -eu
folder="${1:?usage: make-check-film.sh <library directory>}/Qt Check Film (2020)"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$folder"
printf '1\n00:00:01,000 --> 00:00:10,000\nFirst line\n\n2\n00:01:00,000 --> 00:01:10,000\nSecond line\n' > "$work/subtitle.srt"
printf ';FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1\nSTART=0\nEND=60\ntitle=Opening\n[CHAPTER]\nTIMEBASE=1/1\nSTART=60\nEND=120\ntitle=Ending\n' > "$work/chapters.txt"
ffmpeg -v error -y -f lavfi -i testsrc2=s=640x360:r=24:d=120 -f lavfi -i sine=440:d=120 -f lavfi -i sine=880:d=120 \
    -i "$work/subtitle.srt" -i "$work/chapters.txt" -map 0:v -map 1:a -map 2:a -map 3:s -map_metadata 4 -map_chapters 4 \
    -c:v libx264 -preset veryfast -pix_fmt yuv420p -g 48 -c:a aac -c:s mov_text \
    -metadata:s:a:0 language=eng -metadata:s:a:1 language=dan -metadata:s:s:0 language=eng \
    -movflags +faststart "$folder/Qt Check Film (2020).mp4"
