# debug:hw-transcode

Show the hardware encoder profile the media worker resolved, with sample FFmpeg commands. The command does not probe hardware itself. A media worker with video encoder slots probes the hardware when it starts and publishes what it found to `CONVERT_STORAGE_PATH/worker-encoder-capabilities.json`; the command reads that last observation and names the worker that made it and when. From it the command prints the active `EncoderProfile` with the largest frame its encoder takes, the FFmpeg input/decoder flags it produces, per-source-codec decoder resolution, sample encode commands for each quality tier, and a reference table of all hardware accelerators. Use this to verify that GPU detection and hardware transcoding are configured correctly.

## Quick start

```bash
make exec cmd="php bin/console debug:hw-transcode"
```

## What the command prints

The output is organized into sections:

- **Resolved Encoder Profile** — accelerator, encoder, decoder, hwaccel method/device/output format, whether the profile is hardware-backed, the encoder's bitrate factor, the bitrate multiplier, the encoder's largest frame, and the tallest quality tier it takes. **Max Encode Frame** shows the result of the hardware encoder's trials at worker start: the largest trial frame that encoded, or 4096x2304 when none did, followed by the largest upright frame when the encoder took one with more lines. It reads `not measured (4096x2304 applies)` when the worker reported no measurement for its hardware encoder, and `not measured (software encoder)` for `libx265`, `libx264`, `libsvtav1` and `libvvenc`, whose limits are fixed. **Largest Tier** names the tallest tier within the encoder's limit, such as `12K` for `libx265`.
- **FFmpeg Input Flags** — the hwaccel flags and decoder flags the profile generates.
- **Decoder Resolution Per Source Codec** (hardware profiles only) — which decoder is selected for `h264`, `hevc`, `vvc`, `av1`, `mpeg2video`, and `vp9` sources.
- **Sample FFmpeg Commands** — for each quality tier (720p, 1080p, 4K), a test encode of an h264 source that uses the stream command's encoder flags and discards its output (`-f null -`). The bitrate, peak rate and buffer are the ones a stream encode of that tier uses: the tier's own times the encoder's [bitrate factor](../media/video-transcoding.md#bitrate-per-encoder), and for a hardware encoder times the bitrate multiplier as well.
- **AAC Implementations** — the three positions of the `transcode.aac_implementation` setting (`bac`, `fdk_aac`, `ffmpeg`), the FFmpeg codec name behind each, and whether the FFmpeg binary offers it as encoder and as decoder. A `No` means an encode that selects that position fails before it starts.
- **Hardware Accelerator Reference** — every `HardwareAccelerator` case with its HEVC/H264 encoders, hwaccel method, hardware-tonemap support, and whether it needs a device path.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The worker's last observation was read and printed |
| 1 | No worker observation is available, for example because no media worker with video encoder slots has started; the command prints `Worker encoder capabilities are unavailable` |

## Tips

- This is a diagnostics command in the `debug:` namespace — it makes no changes and is safe to run any time.
- The profile is the media worker's observation, so it reflects the GPU access of the worker container, not of the container the command runs in. The observation is not a live measurement: restart the worker after a hardware or configuration change. A software profile where you expect hardware indicates a detection or configuration problem.
- The command takes no arguments. Everything it reports comes from the worker's last observation and the resolved configuration, except the AAC rows: those come from the FFmpeg binary of the container the command runs in.
