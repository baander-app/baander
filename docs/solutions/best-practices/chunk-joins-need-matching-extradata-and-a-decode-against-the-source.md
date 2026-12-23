---
title: Encoded chunks join into one file only when their extradata match and the join decodes to its source
date: "2026-12-17"
category: best-practices
module: Transcode download encoding (DownloadEncoderQualification and the chunk join it qualifies encoders for)
problem_type: best_practice
component: background_job
severity: high
applies_when:
  - Encoding video as separately encoded chunks that the concat demuxer joins with stream copy
  - Adding an encoder, an encoder option or a rate control to download encoding or its qualification
  - Qualifying a new GPU, driver or FFmpeg build for downloads
  - Changing the qualification's chunk rates, test frame or checks, or dropping one of its checks
tags: [ffmpeg, concat-demuxer, extradata, chunked-encode, encoder-qualification, x265, vaapi, hvc1]
---

# Encoded chunks join into one file only when their extradata match and the join decodes to its source

## Context

A download is designed to encode its video in chunks, each chunk in its own FFmpeg
process, and to join them with the concat demuxer and `-c copy` into one MP4. When
this was written, only the qualification that decides which encoders the chunk encode
may use had landed on `master`; the chunk encode and the join had not. The joined
file has one sample entry, and the concat demuxer gives it the first chunk's codec
extradata (the global header: `avcC`, `hvcC` or `av1C`). Every later chunk's samples
are then decoded against that header. The join itself reports no error when a later chunk's
extradata differ: in the runs below, it wrote the first chunk's header and printed
nothing at `-loglevel error`.

The downloads plan
(`git show 09b68b78d:docs/plans/2026-12-16-2020-feat-offline-downloads-plan.md`)
had the qualification compare only the extradata hashes of two test chunks and their
join. The agent that implemented the qualification ran it on the development host's
AMD RX 9070 XT and found that this comparison accepts `hevc_vaapi` joins that decode
to garbage. It added a decode of the join against its source, which landed in commit
`09b68b78d` (`feat(transcode): download encoder qualification`).

## Guidance

A chunk join is sound only when both of these hold, and the qualification checks both
(`DownloadEncoderQualification::passes()`):

1. **Every chunk carries the same extradata as the join.** ffprobe prints each file's
   `extradata_hash`, and the check needs all three hashes to be equal.
2. **The join decodes cleanly against its source.** FFmpeg decodes the joined file in
   software beside the generated source. The decoder must report no errors, all 60
   frames must decode, and every frame must score at least 25 dB PSNR
   (`decodeMismatch()`, `MINIMUM_PSNR`).

Neither check implies the other. Each one catches a broken join that the other
passes:

- **Matching extradata, broken join.** `hevc_vaapi` under the `hvc1` tag hands the
  muxer parameter sets other than those its slices were coded with. This is the defect
  the live encoder qualification already records
  (`HardwareCapabilitiesProber::MINIMUM_PSNR` and the operator guide's hardware
  acceleration page). Every chunk carries the same wrong header, so the comparison
  passes. In the implementing agent's one-off run, every QVBR and VBR join, at 8 and
  at 10 bits, decoded at 5.1 to 5.4 dB with `cu_qp_delta` or `CABAC_MAX_BIN` errors.
  The 8-bit VBR join decoded only 33 of 60 frames.
- **A clean decode, mismatched extradata.** libx264 derives the level it writes from
  the VBV peak rate and buffer. A join of a level 3.0 chunk and a level 3.2 chunk
  decodes in FFmpeg's software decoder without errors, all 60 frames at 36.4 dB or
  more, while the joined file declares level 3.0 for both. Only the header comparison
  sees that the file misstates its level.

Whether the chunks' extradata match depends on the encoder and its options:

| Encoder | What changes the extradata between chunks | What keeps it equal |
|---|---|---|
| libx265 | Its info SEI, which carries the option string with the rate (`bitrate=500 vbv-bufsize=1000 vbv-maxrate=750`) | `-x265-params info=0` (the qualification sets `log-level=error:info=0`) |
| libx265 | The level, derived from the VBV peak rate and buffer: 2.1 at a 750 kbit/s peak, 3 at 6 Mbit/s (ffprobe reports `general_level_idc`, 63 and 90) | A pinned level, `-x265-params level-idc=4` |
| libx264 | The level, derived the same way: 3.0 at a 750 kbit/s peak, 3.2 at 15 Mbit/s | A pinned level, `-level 4.0` |
| h264_vaapi | In VBR, a header that differs between chunks at different rates; the implementing agent attributed it to the rate written into the header | None found; only its quality mode qualifies, whose chunks share one rate |

The qualification does not pin a level. It keeps both chunks' peaks inside one level
instead (`CHUNK_BITRATES`, 500 and 1,000 kbit/s average with peaks at 1.5 times), and
in the quality modes that take a peak rate it gives both chunks the same peak
(`QUALITY_PEAK_BITRATE`). A passing check therefore proves nothing about chunks whose
peaks cross a level boundary or differ in the quality modes. A download encode whose
chunks take different rates must pin profile, level and tier, as the plan requires,
and keep the extradata comparison before its join.

## Why This Matters

Either check looks redundant next to the other. The decode costs one more FFmpeg run
per check, and the header comparison looks unnecessary once the decode passes.
Without the decode, the qualification would have offered `hevc_vaapi` on that GPU
for every rate mode, and its downloads would decode as noise. Without the header
comparison, the qualification would rest on the decode alone, and the decode passes a
join whose chunks differ in level (the libx264 case above). It would also go on to
decode the libx265 joins without `info=0` and the `h264_vaapi` VBR joins, whose chunks
carry different headers; whether those decode cleanly was not measured.

The code names both mechanisms in docblocks (`CHUNK_BITRATES` and `encoderOptions()`).
It does not record the measured levels and hashes, or that the decode alone passes a
join of chunks at different levels. The tables in this document record those.

## When to Apply

- Before changing what the qualification compares or decodes, or the rates and frame
  of its test chunks.
- Before giving download encoding a new encoder, encoder option or rate control:
  run a two-chunk join at two different rates and compare the extradata.
- When qualifying a new GPU or driver: `hevc_vaapi`, whose live qualification fails
  on its `hvc1` parameter sets, failed chunk joins in the same way.
- When the download encode's chunk rates span more than one level.

## Examples

### Checks run for this document

These runs used the CI image `baander-ci-b7:local` (FFmpeg 8.1) without network
access. Each case encoded two one-second chunks of `testsrc2` at 640x360 and 30 fps:
the source's first second and its second second, as the qualification builds them.
Both chunks took `-pix_fmt yuv420p -an -f mp4`. Chunk 0 used
`-b:v 500000 -maxrate 750000 -bufsize 1000000`, and chunk 1 the average and peak
shown, with a buffer of twice the average. Each file was probed with:

```sh
ffprobe -v error -select_streams v:0 -show_entries stream=level,extradata_hash \
  -show_data_hash SHA256 -of default=noprint_wrappers=1 chunk-N.mp4
```

| Case | Chunk 1 rate | Chunk 0 level and hash | Chunk 1 level and hash |
|---|---|---|---|
| libx265 `-tag:v hvc1 -x265-params log-level=error` | 1 Mbit/s, peak 1.5 Mbit/s | 63, `60851a67…` | 63, `2465da96…` |
| libx265 with `:info=0` | 1 Mbit/s, peak 1.5 Mbit/s | 63, `8c2680f0…` | 63, `8c2680f0…` |
| libx265 with `:info=0` | 4 Mbit/s, peak 6 Mbit/s | 63, `8c2680f0…` | 90, `617f789f…` |
| libx265 with `:info=0:level-idc=4` | 4 Mbit/s, peak 6 Mbit/s | 120, `e8357705…` | 120, `e8357705…` |
| libx264 | 10 Mbit/s, peak 15 Mbit/s | 30, `2f0be10b…` | 32, `3fe04f1a…` |
| libx264 `-level 4.0` | 10 Mbit/s, peak 15 Mbit/s | 40, `dddd8eb6…` | 40, `dddd8eb6…` |

With `info` on, `grep -a -o` on the two libx265 files found
`bitrate=500 vbv-bufsize=1000 vbv-maxrate=750` and
`bitrate=1000 vbv-bufsize=2000 vbv-maxrate=1500`. With `info=0` it found neither.

The unpinned libx264 pair was then joined and decoded against its source:

```sh
printf 'ffconcat version 1.0\nfile c0.mp4\nfile c1.mp4\n' > list.ffconcat
ffmpeg -nostdin -y -loglevel error -f concat -i list.ffconcat -map 0:v -c copy -f mp4 join.mp4
ffmpeg -nostdin -loglevel level+error -i join.mp4 \
  -f lavfi -i 'testsrc2=s=640x360:r=30:d=2,trim=start=0:duration=2,setpts=PTS-STARTPTS' \
  -lavfi '[0:v]format=yuv420p[d];[1:v]format=yuv420p[s];[d][s]psnr=shortest=1:stats_file=psnr.log' \
  -f null -
```

The join printed nothing. The joined file reported level 30 and chunk 0's hash
`2f0be10b…`. The decode exited 0 with no error lines and wrote 60 frames to
`psnr.log`. The lowest per-frame `psnr_avg` was 36.41 dB, and 36.60 dB in an earlier
run of the same case.

### The implementing agent's one-off hardware run

The agent that implemented the qualification ran it once on the development host's
RX 9070 XT through VAAPI (Mesa radeonsi), in the CI image with the render node
passed in. The run is not a committed test, and neither the commit nor this document
repeated it:

| Encoder | Qualified | Left out, with the logged reason |
|---|---|---|
| `av1_vaapi` | 8 and 10 bits: quality through QVBR, bitrate, size | ICQ: `Driver does not support ICQ RC mode (supported modes: CQP, CBR, VBR, QVBR)` |
| `h264_vaapi` | 8 bits: quality through QVBR | ICQ, as above; VBR: `The chunks and their join carry different global headers`, chunk 1's hash differing and the join's equal to chunk 0's |
| `hevc_vaapi` | nothing | ICQ, as above; QVBR and VBR at 8 and 10 bits: `The joined file does not match its source`, at 5.1 to 5.4 dB |

AMD's VAAPI driver offers no ICQ, and the QVBR of the table above controls no quality: the
driver accepts QVBR's quality value and ignores it. On 2026-12-23, on the same GPU with
the worker image's Mesa 25.0.7, ten seconds of a film at QVBR 14, 24 and 34 with
`-b:v 20M -maxrate 30M` came out at 5,446 kbit/s each from `h264_vaapi` and at 58,115
kbit/s each from `av1_vaapi`, above the peak it was given. Neither the header comparison
nor the decode can see that, so the qualification now also encodes the first chunk at a
quality value 20 coarser and rejects a control whose file is not at least a quarter
smaller; the software encoders' files come out at 8% to 18% of the size. Constant QP
follows its value on that GPU (a minute of the film from `h264_vaapi` took 11.9 Mbit/s at
14 and 0.5 Mbit/s at 32), so it is the third control the quality mode tries, and the one
both VAAPI encoders now qualify with.

The implementing agent reported that the qualification adds about 8 s
(7.9 s measured) to a media worker's first start per FFmpeg build without hardware,
and about 12 s (12.2 s) with VAAPI on that GPU. Later starts read the result from
`encoder-qualification/download-<key>.json` under `CONVERT_STORAGE_PATH`, keyed by
the FFmpeg binary's hash and every check command.

### Not verified

- NVENC, QSV and AMF never ran on hardware. The implementing agent reported checking
  their flags only against the CI FFmpeg's `ffmpeg -h encoder=` option lists.
- `hevc_vaapi` was tried only under `hvc1`. A join tagged `hev1`, which keeps
  parameter sets in the samples, was not tried.
- The results in the table of the one-off hardware run are the implementing agent's. A run
  of the qualification with the quality check, on 2026-12-23 on the same GPU, again left
  `hevc_vaapi` out and left `h264_vaapi` without the bitrate modes.
- The tests in
  `tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadEncoderQualificationMediaTest.php`
  hold each check's rejection path. `testARateModeWhoseChunksCarryDifferentGlobalHeadersIsLeftOut`
  removes `:info=0` and expects libx265 to lose its bitrate and size modes, and
  `testAnEncoderWhoseJoinedFileDoesNotDecodeToItsSourceIsLeftOut` negates the frames
  and expects libx264 to be left out. The implementing agent reported that each test
  failed with its check disabled. Those mutation runs were not repeated here.

## Related

- [Hardware acceleration](../../../docs-book/part-1-operator-guide/media/hardware-acceleration.md):
  the live qualification's round trip and the `hevc_vaapi` `hvc1` parameter-set defect.
- [SVT-AV1 refuses a peak rate outside capped CRF](../runtime-errors/svt-av1-refuses-a-peak-rate-outside-capped-crf.md):
  why the libsvtav1 bitrate check passes `-b:v` alone.
- [Moving the images to Debian 13](debian-13-base-images-change-collation-time-zone-links-and-vaapi-limits.md):
  why the test chunks are 640x360 (RDNA4's `hevc_vaapi` refuses widths below 384).
