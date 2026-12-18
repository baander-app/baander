# Media encoder cost

Measure individual software and hardware encoders with the media-control runner. The recorded results below describe their stated hosts and sources; use the [capacity drill](media-capacity.md) for deployment load.

## Per-job media cost

Cost mode measures each media job kind without the control drill's CPU
pressure. Add `BAANDER_TEST_MEDIA_COST=1` to the
[shared media control command](media-capacity.md#shared-media-control-qualification),
and set
`BAANDER_TEST_MEDIA_COST_ENCODER` to `libx264` (the shipped default) or
`libx265`. The runner writes that encoder into the fixture image's
`.env.prod.local`. The execution unit has no limits; the preflight needs ten
permitted CPUs and 5 GiB of host memory beyond the drill's 15 GiB for eight
1080p encoders.

Preparation generates a 120-second 1920x1080 30 fps H.264/AAC source with mild
temporal noise and three 600-second 44.1 kHz stereo FLAC tracks before the
measured window. The client then runs these phases in order:

1. An idle baseline.
2. One 1080p encode, one stream copy, and one Opus 128k, AAC 192k and MP3 192k
   rendition, each alone.
3. Three 1080p encodes with queued renditions and a fourth video waiting.
4. Four copy requests at once.

The drill's profile admits only three video jobs, so the checkpoint then replays
the recorded 1080p encoder command eight times at once inside the execution unit.

Samplers in both worker units record each process's peak RSS (`VmHWM`), thread
count and per-thread CPU ticks. A host sampler records `cpu.stat` and
`memory.stat` for web, PostgreSQL, Redis, control and execution. The FFmpeg
wrapper adds `-progress` output, so speed is output seconds per wall second over
the window in which output advances. The window starts after three seconds of
output and ends before the worker's 72-second buffer-ahead throttle stops an
encode. `media-cost.json` holds per-phase figures, a summary and the host's load
average at each phase boundary.

The recorded runs on 2026-12-07 used an AMD Ryzen 7 5800X3D (8 cores, 16 threads,
`performance` governor, boost on, 3.44 GHz scaling maximum, 62.7 GiB) and the
project's own FFmpeg 8.1 build in the worker image, with no unit or container
limits. Other heavy host work was paused, and the one-minute load average was
2.1–2.6 before each run. One H.264 run and one HEVC run each measured every
phase with the production thread settings of that day; the table gives the range
across both runs:

| Job (1080p30 source) | Peak RSS | Threads | CPU-s per output s: alone / 3 slots / 8 replayed | Speed: alone / 3 slots / 8 replayed |
|---|---|---|---|---|
| H.264 encode (`libx264`) | 512 MiB | 15 | 1.43 / 1.84 / 2.28–2.35 | 1.81x / 1.43–1.44x / 0.79–0.83x |
| HEVC encode (`libx265`, `pools=6:frame-threads=2`) | 635 MiB | 20 | 3.13 / 4.55–4.58 / 4.64–4.77 | 1.70x / 0.94–0.97x / 0.38–0.40x |
| Video stream copy | 56 MiB | 3 | 0.004 / 0.002–0.003 | 2.0x / 2.0x |
| Opus 128k rendition | 30 MiB | 6 | 0.009–0.010 / 0.012–0.014 | 134x / 80–111x |
| AAC 192k rendition | 49 MiB | 6 | 0.021 / 0.026–0.034 | 52x / 31–43x |
| MP3 192k rendition | 53 MiB | 6 | 0.044 / 0.045–0.056 | 23.5x / 18–23x |

The copy's second column is four copies at once, not three slots, and its 2.0x
speed is the commanded pace, not a CPU limit: the copy command reads its input
at twice real time through `-readrate 2.0` with a 48-second initial burst. Both
encoders kept the thread settings of that day — `-threads:v 2` for `libx264`,
`pools=6:frame-threads=2` for `libx265` — and the FFmpeg process as a whole
peaked at 15 threads for H.264 and 20 for HEVC, including decode, filter, audio
and muxing threads. In an H.264 job's steady window the two encoder threads
used about 0.9 CPU each, the decode thread 0.45, and every other thread 0.15 or
less. At eight encodes the execution unit averaged 15.1 of 16 CPUs with H.264
and 15.3 with HEVC.

The six-pool-thread production setting came from a November sweep on the
previous image (FFmpeg 7.1, Debian 13), measured on 60-second excerpts of real
film content, scaled to 1080p at 6 Mb/s with two frame threads and the
production GOP of 180 frames: with four pool threads every excerpt missed real time at
0.76–0.87x, while six pool threads with two frame threads ran at 1.07–1.21x for
4.7–5.5 CPU-s per output second. SegmentEncoder has kept that setting; the
December runs above measure it directly on the synthetic source, where it
reaches 1.70x alone but 0.94–0.97x with three slots busy.

`libx264` stream encodes also use six encoder threads. On a 1080p30 H.264
source on the 16-thread host above (FFmpeg 8.1, 20-second encodes), `libx264`
reached 0.72x with two threads, 1.22x with four and 1.62x with six; the
six-thread encode used 3.18 CPU-s per output second against 2.97 with two or
four. The December H.264 row above remains its two-thread measurement.

Each media job child in the control unit peaked at 118 MiB with two threads for
video and 83 MiB with one thread for audio. No separate helper process appeared.
The 1080p admission limits held in both runs: a fourth video stayed pending
with no native launch until its startup request returned 503, then ended as
`refused`; a fourth copy request returned 503 with `Retry-After: 2`; and the
queued renditions ran one at a time and all completed during the concurrent
phase. The QoL StreamGovernor reported `learning` with no samples and no active
streams in every phase, so it admitted everything.

Service cgroups, as mean / p95 CPUs and mean anonymous memory (peak
file-backed MiB in brackets):

| Service | Idle | Three 1080p encodes and one rendition |
|---|---|---|
| Web | 0.009 / 0.009, 218 MiB (207 MiB) | 0.029–0.034 / 0.047–0.05, 307–316 MiB (210 MiB) |
| PostgreSQL | 0.045 / 0.134, 366 MiB (239–260 MiB) | 0.131–0.16 / 0.37–0.39, 725–764 MiB (227–251 MiB) |
| Redis | 0.002 / 0.003, 11 MiB | 0.004 / 0.005–0.006, 11 MiB |
| Control unit | 0.017 / 0.2, 222–223 MiB (258 MiB) | 0.162–0.182 / 0.537–0.556, 310–327 MiB (418–420 MiB) |
| Execution unit | 0.054–0.055 / 0.2, 221–222 MiB (277–278 MiB) | 6.18 / 9.43, 1.1 GiB (842 MiB) with H.264; 11.6 / 14.6, 1.6 GiB (711 MiB) with HEVC |

These are measurements of one host and one synthetic source, not derived limits.
Real film content, other frame rates and other CPUs change the figures.

## Hardware encoder cost

Hardware mode measures the application's 1080p hardware encode command on a GPU,
without the worker pair. It needs a worker image built from the checkout and a
render node on the host:

```bash
php scripts/build-application.php --target worker --tag baander-worker:hw-cost
BAANDER_TEST_MEDIA_COST=hardware BAANDER_TEST_IMAGE=baander-worker:hw-cost \
  php scripts/test.php run worker-media-control
```

`BAANDER_TEST_MEDIA_COST_DEVICE` selects the device (default
`/dev/dri/renderD128`), `BAANDER_TEST_MEDIA_COST_ENCODERS` the encoders (default
`h264_vaapi,hevc_vaapi`), `BAANDER_TEST_MEDIA_COST_STEPS` the concurrency steps
(default `1,2,4,8,12,16,24`) and `BAANDER_TEST_MEDIA_COST_STEP_SECONDS` how long a
step may run (default 150). The runner starts one disposable worker-image
container with no network, no capabilities and Docker's default seccomp profile,
and gives it the device and the group that owns it, as worker creation does for
the execution unit. Inside, the fixture generates the same 120-second 1080p30
H.264/AAC source as cost mode, builds the encode command with `SegmentEncoder` for
each hardware encoder, and starts each step's encodes together through the native
daemon's launcher. Every encode decodes,
scales and encodes on the device and encodes AAC audio on the CPU.

Every half second the fixture records each encode's CPU ticks, `VmHWM`, threads,
`-progress` frame count and the per-client DRM engine time and VRAM from
`/proc/<pid>/fdinfo`, and the device's `gpu_busy_percent`, `vcn_busy_percent` and
`mem_info_vram_used`. `media-cost-hardware.json` reports each step over the window
in which every encode had passed three seconds of output and none had stopped
advancing. A step is real time when its slowest stream runs faster than 1.0x, and
the receipt records each encoder's largest real-time step.

The recorded run on 2026-12-07 used an AMD Radeon RX 9070 XT (16 GiB) through
VAAPI with Mesa radeonsi and the project's own FFmpeg 8.1 build in the worker
image, on the Ryzen 7 5800X3D host above with other heavy work paused. The
one-minute load average ranged 1.3–8.4 across the steps, which is the drill's
own decode, scale and audio work. The run added steps 10 and 14 to the default
steps:

| Encoder | Streams | Slowest / aggregate speed | CPU-s per output s | Peak RSS | Device VRAM used |
|---|---|---|---|---|---|
| `h264_vaapi` | 1 | 9.52x / 9.52x | 0.028 | 142 MiB | 2.0 GiB |
| `h264_vaapi` | 4 | 2.40x / 9.62x | 0.028 | 135 MiB | 5.0 GiB |
| `h264_vaapi` | 8 | 1.18x / 9.67x | 0.028 | 139 MiB | 9.1 GiB |
| `h264_vaapi` | 10 | 0.94x / 9.62x | 0.029 | 140 MiB | 11.2 GiB |
| `h264_vaapi` | 16 | 0.59x / 9.85x | 0.049 | 139 MiB | 12.7 GiB |
| `h264_vaapi` | 24 | 0.39x / 9.70x | 0.060 | 140 MiB | 12.7 GiB |
| `hevc_vaapi` | 1 | 14.03x / 14.03x | 0.027 | 162 MiB | 1.4 GiB |
| `hevc_vaapi` | 8 | 1.80x / 14.39x | 0.030 | 162 MiB | 8.5 GiB |
| `hevc_vaapi` | 12 | 1.20x / 14.43x | 0.030 | 161 MiB | 12.6 GiB |
| `hevc_vaapi` | 14 | 1.15x / 16.15x | 0.043 | 162 MiB | 12.8 GiB |
| `hevc_vaapi` | 16 | 1.00x / 16.19x | 0.043 | 165 MiB | 12.8 GiB |
| `hevc_vaapi` | 24 | 0.65x / 15.66x | 0.046 | 164 MiB | 12.8 GiB |

`vcn_busy_percent` read 100 at every step, `gpu_busy_percent` averaged 1–31,
and the encodes' summed engine time equalled the wall time (engine share 1.0):
the video engine bounds the aggregate rate, 9.5–9.9x real time for H.264 and
14–16x for HEVC. Device VRAM grew by just over 1 GiB per stream and levelled
off near 12.8 GiB above twelve streams without errors. Every encode exited
cleanly or ran until its step's deadline. H.264 is real time up to 8 streams
and HEVC up to 16, where the slowest stream runs exactly at the line; 14 keeps
a 15% margin. The hardware video default of 12 follows HEVC, the encoder media
control selects by default, and keeps a 20% margin. These figures are for one
GPU, one synthetic source and one run.

