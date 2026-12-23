# Smoke fixtures

This directory holds short synthetic AAC streams that the FFmpeg image's smoke
(`../smoke.sh`) and the PHP media tests decode. Only Bånder Audio Core's encoder writes
these layouts and the MPEG Surround stream, and the image builds the core without its
tools, so neither the smoke nor a media test can write them at run time. Streams from
FFmpeg's own `aac` encoder are not kept here: the smoke writes them itself. The image's
final stage copies this directory beside `smoke.sh` after the FFmpeg compile, so a
change here does not rebuild FFmpeg.

| File | Stream |
| --- | --- |
| `bac-6.1.aac` | 6.1 (C, L R, Ls Rs, Cs, LFE) with a program config element (PCE), 0.5 s |
| `bac-7.1-back.aac` | 7.1 with a second back pair, the layout of channel configuration 12, with a PCE, 0.5 s |
| `bac-7.1-rear-surround.aac` | 7.1 with a side and a back pair, with a PCE, 0.5 s |
| `bac-7.1-top-front.aac` | 5.1 with a top front pair, the layout of channel configuration 14, with a PCE and its height extension, 0.5 s |
| `bac-7.1-front-centre.aac` | channel configuration 7 in the ADTS header, 0.5 s |
| `mps-525.aac` | AAC-LC with MPEG Surround, tree 525 (5.1 over a stereo core), in ADTS, 1 s |
| `mps-525.loas` | the same access units in LOAS |
| `mps-525-latm.wav` | `mps-525.loas` in a WAVE file, which stores LATM under format tag 0x1602 |
| `aac-in-wav-tag-1601.wav` | an ADTS stream from FFmpeg's `aac` encoder in a WAVE file with format tag 0x1601, which FFmpeg 8.1 maps to no codec |

Every channel of a layout stream carries its own tone: source channel k, in the order of
the source layout, has the frequency and level of `SIGNALS_TONES[k]` in
`tests/Fixtures/Audio/DecodingDefaults/signals.php`. The surround source has a quiet tone
per channel and, in every channel but the LFE, a 256-sample 2 kHz burst at samples 12,000
and 45,500 of 48,000. `SHA256SUMS` lists the streams.

## Regenerating

The commands run from the repository root. They follow the decision note's
([Files and commands](../../../docs/verification/audio-decoding-defaults.md#files-and-commands))
with `generate.sh --short`, and copy part of its output here.

```sh
repo=$PWD
dir=/tmp/smoke-fixtures   # a new directory outside the repository
image=$(jq -r .images.ffmpeg.reference packages/baander-configuration/resources/tooling-defaults.json)
mkdir "$dir" "$dir/bin"
cmake -S packages/baander-audio-core -B "$dir/build" -DCMAKE_BUILD_TYPE=Release -DBAC_AAC_BUILD_TESTS=OFF
cmake --build "$dir/build" --target mps-enc
printf '#!/bin/sh\nexec docker run --rm -i --network none --cpus 1 -u %s -v %s:%s -w "$PWD" --entrypoint ffmpeg %s "$@"\n' \
    "$(id -u):$(id -g)" "$dir" "$dir" "$image" > "$dir/bin/ffmpeg"
chmod +x "$dir/bin/ffmpeg"
BAC_BUILD="$dir/build" FFMPEG="$dir/bin/ffmpeg" tests/Fixtures/Audio/DecodingDefaults/generate.sh --short "$dir/files"
(cd "$dir/files" && cp layout/bac-6.1.aac layout/bac-7.1-back.aac layout/bac-7.1-rear-surround.aac \
    layout/bac-7.1-top-front.aac layout/bac-7.1-front-centre.aac surround/mps-525.aac surround/mps-525.loas \
    surround/mps-525-latm.wav unidentified/aac-in-wav-tag-1601.wav "$repo/docker/ffmpeg/smoke-fixtures/")
(cd docker/ffmpeg/smoke-fixtures && sha256sum *.aac *.loas *.wav > SHA256SUMS)
```

`image` is the FFmpeg image that the repository pins. On 2026-12-17 one run with the image
pinned then (digest `29a74416bfe0…`) and two with a local build of the same Dockerfile
wrote every file listed here byte for byte. The layout streams are encoded
from sources that FFmpeg's `aevalsrc` writes, and the two WAVE files hold FFmpeg output,
so another FFmpeg release may write other bytes. A change to the core's encoder moves
the layout and surround streams too. `measure.sh` from the same folder, run on
`"$dir/files"`, prints the decision note's layout and delay findings for these files.
