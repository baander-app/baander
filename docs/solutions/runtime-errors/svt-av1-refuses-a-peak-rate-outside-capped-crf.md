---
title: SVT-AV1 refuses a peak rate outside capped CRF, so libsvtav1 encodes VBR with each segment capped
date: "2026-12-02"
category: runtime-errors
module: Transcode stream encoding (VideoProcessingRules, SegmentEncoder)
problem_type: runtime_error
component: background_job
symptoms:
  - "Every libsvtav1 stream encode exits 234 before it writes a segment"
  - "FFmpeg logs Svt[error] Max Bitrate only supported with CRF mode, then Error setting encoder parameters (0x80001005)"
  - "The worker still qualifies libsvtav1 at start, because its software test encode carries no rate control"
root_cause: wrong_api
resolution_type: code_fix
severity: high
framework_version: ffmpeg 8.1 with SVT-AV1 4.0.1 (baander-worker image)
related_components: [testing_framework]
retire_when: "SVT-AV1 accepts a peak rate in VBR mode: in the worker image, `ffmpeg -f lavfi -i testsrc2 -t 1 -c:v libsvtav1 -b:v 800k -maxrate 1200k -f null -` exits 0"
tags: [ffmpeg, svt-av1, libsvtav1, rate-control, maxrate, capped-crf, vbr, maxsection-pct, segment-encoder]
---

# SVT-AV1 refuses a peak rate outside capped CRF, so libsvtav1 encodes VBR with each segment capped

## Problem

The stream encode gave every encoder the same rate control: the tier's average rate
as `-b:v`, its peak rate as `-maxrate` and its buffer as `-bufsize`. SVT-AV1 4.0.1
refuses that combination, so with `VIDEO_ENCODER=libsvtav1` no stream encode produced
a segment.

## Symptoms

- The encode exits 234 at encoder open:
  `Svt[error]: Max Bitrate only supported with CRF mode`, then
  `[libsvtav1] Error setting encoder parameters: bad parameter (0x80001005)`.
- Worker start does not catch it. Software qualification runs a bare `-c:v <encoder>`
  test encode to the null muxer, without codec flags or rate control
  (`src/Transcode/Infrastructure/FFmpeg/HardwareCapabilitiesProber.php:476`); only
  hardware encoders get the round trip with the application's flags.
- An option-name check against `ffmpeg -h encoder=libsvtav1` does not catch it
  either: `-maxrate` is a generic codec option every encoder declares. SVT-AV1 refuses
  the value combination, not the option.

## What Didn't Work

FFmpeg 8.1's `libsvtav1.c` (`config_enc_params`) maps the generic options this way:
a nonzero `-b:v` selects VBR (`rate_control_mode` 1) unless `-maxrate` equals it,
which selects CBR; `-maxrate` always becomes SVT's `max_bit_rate`; a nonzero `-crf`
switches to CRF (`rate_control_mode` 0) whatever `-b:v` says. The SVT-AV1 3.1.2 header
(`EbSvtAv1Enc.h`, the version at hand; the image runs 4.0.1) documents `max_bit_rate` as
applying only to CRF mode, `maximum_buffer_size_ms` (FFmpeg's `-bufsize`) as applying
only to CBR, and `mbr_over_shoot_pct` as defaulting to 50. For 4.0.1 this session has
the refusal above and a `-bufsize` effect within run-to-run noise. Two ways of keeping a peak rate were measured on
Big Buck Bunny (1080p30 H.264 source) with the application's argv and SVT preset 6:

- **Capped CRF** (`-crf N -maxrate <peak> -bufsize <buffer>`). The cap is soft under
  SVT's default `mbr-overshoot-pct` (50 in the 3.1.2 header). On the 60 s window at 420 s, the hardest
  stretch of the film, 360p segments reached 1.136 times the peak rate at CRF 30 and
  1.061 times at CRF 35, above the video bandwidth the manifests declare (1.05 times
  the peak rate).
  With `mbr-overshoot-pct=0` the cap held (0.699 times), but the average fell to
  0.775 times the tier rate. A CRF value sets a picture quality, so one value lands at
  a different share of each tier's rate: CRF 35 averaged 0.971 of the 360p rate but 0.618 at 720p and 0.603 at 1080p. Holding a
  ladder's average would need a CRF table per tier, which the Source quality and the
  hardware bitrate multiplier do not have.
- **VBR at `-b:v` alone.** The average holds (0.982 of the 360p rate over the whole
  film), but nothing caps a segment: after an easy opening the second segment of a
  fresh encode reached 1.020 times the peak rate on a 60 s window and 1.025 times over
  the whole film. Every seek starts a fresh encode, so this opening overshoot recurs.

Dropping `-bufsize` from the VBR command changed nothing measurable: two runs of the
same argv differ by more than the runs with and without it, as SVT-AV1 runs are not
bit-identical across runs here.

## Solution

`VideoProcessingRules::rateControlFlags()` gives `libsvtav1` only `-b:v <average>`
(`src/Transcode/Domain/Service/VideoProcessingRules.php:153`); every other encoder
keeps `-b:v -maxrate -bufsize`, so their argv and presentation fingerprints are
unchanged. The SVT parameters add `maxsection-pct=150`
(`VideoProcessingRules.php:25` and `:78`): SVT's VBR caps each GOP at that
percentage of the target rate, a GOP is one six-second segment (`keyint=180` and the
forced keyframes), and every tier's peak rate is 1.5 times its average.
`SegmentEncoder::buildStreamArgs()` takes the rate control from that function
(`src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php:393`).

Measured with the final argv on the 60 s windows at 0 s and 420 s; the harness added
`-t 60` and passed the window end as the source duration:

| Tier | Window | Average, share of video bitrate | Largest segment, share of max bitrate | Decode errors |
|------|--------|------|------|------|
| 360p | 0-60 s | 1.000 (0.80 of 0.8 Mbps) | 0.924 (1.11 of 1.2 Mbps) | 0 |
| 360p | 420-480 s | 1.005 (0.80 of 0.8 Mbps) | 0.768 (0.92 of 1.2 Mbps) | 0 |
| 720p | 0-60 s | 0.877 (2.46 of 2.8 Mbps) | 0.899 (3.78 of 4.2 Mbps) | 0 |
| 720p | 420-480 s | 0.937 (2.62 of 2.8 Mbps) | 0.822 (3.45 of 4.2 Mbps) | 0 |
| 1080p | 0-60 s | 0.807 (4.04 of 5.0 Mbps) | 0.909 (6.82 of 7.5 Mbps) | 0 |
| 1080p | 420-480 s | 0.863 (4.32 of 5.0 Mbps) | 0.781 (5.86 of 7.5 Mbps) | 0 |

Over the whole film at 360p, the same parameters averaged 0.982 of the tier rate and
the largest segment was 0.982 of the peak rate. A leaky bucket at the peak rate and
buffer still runs dry briefly on some windows (by 0.39 Mbit over the whole film at
360p), with or without the section cap, consistent with the header's statement that
the buffer applies only to CBR.

## Why This Works

SVT-AV1 takes a peak rate only in capped CRF, and capped CRF targets a quality, not
the tier's average. VBR targets the average, and `maxsection-pct` bounds what one GOP
may spend relative to it. Because the stream encode forces a keyframe every six
seconds and sets `keyint` to six seconds at 30 fps, a GOP is the unit a player
fetches, so the cap applies to what the manifests' declared bandwidth describes. Only
a 30 fps source was measured. At 24 or 25 fps the forced keyframes still fall every six
seconds, but `keyint=180` spans longer than that, and whether SVT-AV1 starts a new
section budget at a forced keyframe was not measured.

## Prevention

- `SegmentEncoderMediaTest` encodes 14-second sources with `libsvtav1` fresh and
  restarted (`tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderMediaTest.php:358`).
  On the old rate control both cases failed with the SVT error above.
- `VideoProcessingRulesTest` ties `maxsection-pct` to every ladder tier's and a
  Source tier's peak-to-average ratio, so a ladder change that breaks the 1.5 ratio
  fails there.
- Before giving an encoder a new rate-control combination, encode with it in the
  worker image: an option-name check cannot see a combination the library refuses.
- Worker start now qualifies a software encoder by encoding a test clip with the
  application's codec flags and rate control through the DASH muxer and decoding it
  back (`HardwareCapabilitiesProber::roundTrip()`), so a refusal of this class stops
  the worker with `software_encoder_unavailable` instead of failing every session.
  `SoftwareEncoderQualificationMediaTest` adds the old peak rate and buffer to the
  `libsvtav1` clip and expects that stop with the reason
  `Svt[error]: Max Bitrate only supported with CRF mode`.
