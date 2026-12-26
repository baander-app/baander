# Hardware acceleration

Configure and qualify the encoder on the worker deployment. Start with [Transcoding](transcoding.md) to confirm that the selected delivery path requires encoding and that the deployment permits it.

## Hardware Acceleration

A `transcode` worker encodes video in software unless the deployment profile names
a hardware encoder. A `remux` deployment cannot re-encode, so it accepts no
hardware encoder and skips encoder qualification.

Name the encoder in the managed preset's private configuration with a top-level
`hardware` entry beside `capability` and `size`:

```json
"hardware": {"accelerator": "vaapi", "device": "/dev/dri/renderD128"}
```

| Field | Meaning |
|-------|---------|
| `accelerator` | `vaapi`, `qsv`, `nvenc` or `amf` |
| `device` | The device node the encoder opens. `vaapi`, `qsv` and `amf` require one; `nvenc` takes none |
| `group` | Preset only, optional: the numeric group that opens the device. By default the controller reads the group that owns the device node on the Docker host |

A source install builds the same profile with
[app:deployment:profile:show](../commands/app-deployment-profile-show.md) and its
`--hardware-accelerator` and `--hardware-device` options, and sets the worker
manifest's `deviceGroup`; see [Worker deployment](../workers/worker-deployment.md).
The hardware encoder is part of the profile, so web, workers and the worker manifest
agree on it, and changing it changes the profile fingerprint. A hardware encoder
requires at least one video slot.

Only the execution worker receives the device, at the same path, and the device's
group as a supplementary group. Web and the control worker receive neither. `nvenc`
instead gives the execution worker the host's NVIDIA GPUs through the NVIDIA
container runtime, with the compute, utility and video capabilities; the host must
provide that runtime. Creation, start and readiness compare the execution
container's devices, groups and GPU requests with the admitted recipe. The
containers still carry no CPU or memory limits.

At worker start, media control qualifies the accelerator's HEVC encoder on the configured device. The encoder encodes a one-second test clip at 640x360, the smallest tier the ladder encodes. The clip gets the encoder's codec flags, including its `hvc1` or `avc1` tag, and the 360p tier's bitrate, peak rate and buffer, which neither the encoder's factor nor the bitrate multiplier scales. The DASH muxer writes it as fragmented MP4. FFmpeg then decodes the clip in software from its DASH manifest and compares each frame with the clip's source. The encoder qualifies when the encode succeeds, the decoder reports no errors, all 30 frames decode, and every frame scores at least 25 dB PSNR against its source.

A stream encode multiplies its tier's bitrate, peak rate and buffer by its encoder's factor, which [Bitrate per encoder](video-transcoding.md#bitrate-per-encoder) lists, and a hardware stream encode multiplies them by `HW_BITRATE_MULTIPLIER` as well. Every worker image sets that multiplier to 1.0, and neither the preset's `environment` nor the worker credentials change it. It does not reach a software encode, nor a subtitle burn-in, because a hardware worker burns subtitles in with the software encoder `libx264`. NVENC, Quick Sync and AMF workers also encode a video that its file marks as turned, such as one filmed upright on a phone, with `libx264`. A VAAPI worker decodes such a video in software and keeps its hardware encoder. A value that is not a finite number above 0 stops the media worker at start. For a number such as 0, the `worker_media_failure` log line carries `"reason": "invalid_bitrate_multiplier"` with a `detail` that names `HW_BITRATE_MULTIPLIER` and the value. A value that is not a number, or is empty, stops the worker while it reads its configuration; the line then carries `"reason": "invalid_environment_variable"` with a `detail` that names the variable but not the value. [debug:hw-transcode](../commands/debug-hw-transcode.md) shows the factor, the multiplier and, for each sample tier, the rates a stream encode uses.

Media control writes the clip under `CONVERT_STORAGE_PATH`, in `encoder-qualification/`, because the execution worker that runs FFmpeg shares that storage, and removes it after the comparison. On an AMD Radeon RX 9070 the qualification of one encoder takes about 0.2 seconds.

If the HEVC encoder fails, media control qualifies the accelerator's H.264 encoder, such as `h264_vaapi`, and uses it if it passes. When `VIDEO_ENCODER` names one of the accelerator's two encoders, media control qualifies only that one. If no encoder qualifies, media control stops instead of encoding in software, and the worker deployment does not become ready. Each rejection is logged as `Encoder failed qualification` with its reason. Once an encoder qualifies, media control measures the encoder's largest frame with one-frame trial encodes, which decide the tiers above 4K the deployment offers; [Tiers above 4K](video-transcoding.md#tiers-above-4k) describes the measurement.

When no encoder qualifies, the `worker_media_failure` log line carries `"reason": "hardware_encoder_unavailable"` with the first encoder tried, the device, and each tried encoder with its reason. The reason is the first line that FFmpeg or the encoder library marked as an error, the last lines of FFmpeg's output when none is marked, or how the decoded clip differed from its source.

Without a hardware encoder, the worker qualifies the software encoder that `VIDEO_ENCODER` names when it is `libx264`, `libx265`, `libsvtav1` or `libvvenc`, and `libx265` otherwise. The software encoder encodes the same test clip with its own codec flags and the rate control its stream encodes use, and the decoded clip faces the same comparison. `VIDEO_ENCODER` alone never selects a hardware encoder. With the worker image's FFmpeg 8.1 on a 16-thread host, qualification took 0.26 seconds for `libx264`, 0.51 seconds for `libx265` and 0.65 seconds for `libsvtav1`; `libvvenc` qualifies through the same VVC Main 10 round trip.

No other encoder replaces a software encoder that fails. Media control stops, and the `worker_media_failure` log line carries `"reason": "software_encoder_unavailable"` with the encoder and its reason. An encoder that refuses an option of the stream encode therefore stops the worker at start instead of failing every stream encode later. SVT-AV1 4.0.1, for example, refuses a peak rate outside capped CRF mode, which `libsvtav1` stream encodes passed before they took the average rate alone; with that option, the reason reads `Svt[error]: Max Bitrate only supported with CRF mode`.

In the `compact` [worker layout](../configuration/deployment-profiles.md#worker-layout), media control runs inside the `control-loops` process, and the same fields arrive in a `worker_control_loops_failure` line instead of `worker_media_failure`.

With the worker image's FFmpeg 8.1 and Mesa 25.0.7 radeonsi driver, `hevc_vaapi` fails this qualification on an RX 9070 (gfx1201). The parameter sets the encoder hands the muxer for the MP4 sample entry differ from those in its slices. Under an `hvc1` sample entry the MP4 muxer drops the copies in the slices, so a decoder reads the wrong ones: the clip decodes with errors at about 5 dB PSNR. Media control then uses `h264_vaapi`, unless `VIDEO_ENCODER` names `hevc_vaapi`, in which case the worker deployment does not become ready.

Set `VIDEO_ENCODER` in the managed preset's `environment` object, or in the
`runtimeEnvironment` of the [worker credentials](../workers/worker-deployment.md#credentials-format)
for a source install. Either value reaches the media worker and overrides the one in
the image's `.env`.

With a hardware encoder, unset video slots take the measured hardware default of
12. Audio stays at 12, and the video maximum still follows the pooler bound: at the
16 GB starting point, 142 slots without audio slots, or 134 beside the 12 audio slots.

The default of 12 follows `hevc_vaapi`, the encoder media control tries first. On an AMD Radeon RX 9070 XT with VAAPI, every 1080p stream ran at 1.12x real time or faster with 12 streams, and at 1.08x or faster with 14. `h264_vaapi` keeps up with fewer streams: 1.12x with 8 and 0.91x with 10. A deployment that uses `h264_vaapi`, because `VIDEO_ENCODER` names it or because `hevc_vaapi` failed qualification, should therefore set `videoSlots` to 8 on that GPU. The video engine was fully busy at every step.

Each stream used about 0.03 CPU seconds per second of output up to 12 streams, and up to 0.063 at 14 and 16. The [hardware cost measurement](../../part-2-developer-guide/testing/media-encoder-cost.md#hardware-encoder-cost) records the figures. Other GPUs, codecs and sources sustain different counts, so set `videoSlots` after trying the host's own load.

A VAAPI encode decodes the source on the GPU when the GPU has a decoder for its codec. When it has none, FFmpeg decodes in software and the encode uploads each frame to the GPU before scaling and encoding it there. The worker image's radeonsi driver, Mesa 25.0.7, lists no MPEG-2 decoder for an RX 9070 (gfx1201), so a DVD title takes that path there. A tier that changes the frame's shape, such as a 720x480 DVD frame scaled to 1280x720, keeps the source's display aspect, as the software encoders do.

The worker image carries Mesa's VAAPI driver, radeonsi, which serves AMD GPUs, plus
Intel's iHD VAAPI driver and the oneVPL dispatcher runtime for `qsv`; it carries no
i965 driver and no AMD `amf` runtime. `nvenc` uses NVIDIA's driver libraries, which the NVIDIA
container toolkit injects into the execution container when the host runs it; without
that runtime the test encode fails at start. VAAPI has been measured on the reference
host's AMD Radeon RX 9070 XT. QSV and NVENC have not been run on matching hardware
here: the image lists their encoders and resolves their libraries, while an actual
qualification needs an Intel GPU with iHD or an NVIDIA GPU with the container toolkit.

The worker image also carries the Khronos Vulkan loader and Mesa's Vulkan drivers,
on which FFmpeg's libplacebo filter runs: lavapipe on the CPU, RADV for AMD GPUs and
ANV for Intel GPUs. lavapipe needs no device node, so every worker has it. RADV opens
the render node that a VAAPI worker on AMD already receives. With the image's Mesa
25.0.7 it lists an RX 9070 XT as `AMD Radeon Graphics (RADV GFX1201)`, and libplacebo
reshapes the FFmpeg image's Dolby Vision profile 5 test clip there as accurately as
on lavapipe: both give back the original picture at about 53 dB PSNR. NVIDIA's Vulkan
driver needs the container toolkit's `graphics` capability, which the worker recipe
does not grant.

Both Quick Sync encoders run without look-ahead, FFmpeg 8.1's default for each.
`h264_qsv` gets `-look_ahead 0`, which keeps the VBR rate control that holds the
tier's peak rate and buffer; its look-ahead mode ignores both. `hevc_qsv` has no
look-ahead mode and gets `-look_ahead_depth 0`. No Intel GPU has run these encoders. In
the worker image, FFmpeg 8.1 accepts both options for their encoder, and an encode
without an Intel device stops when it opens the device or the encoder's session.

Under Docker's default seccomp profile, Mesa's amdgpu driver logs `amdgpu: os_same_file_description couldn't determine if two DRM fds reference the same file description` once per FFmpeg process. The profile refuses the `kcmp` system call that Mesa uses to compare descriptors unless the container holds `CAP_SYS_PTRACE`. Without that comparison, Mesa treats two descriptors of one opened device as distinct.

The difference matters only when Mesa passes buffers between them as kernel buffer handles, which FFmpeg's decode, scale and encode pipeline does not do: on the RX 9070 XT, 20-second H.264 and HEVC encodes produced bit-identical output with the default profile and without seccomp. Keep the default profile; do not add `CAP_SYS_PTRACE` or disable seccomp to silence the line.

### Encoders and GPUs for downloads

[Offline downloads](offline-downloads.md) choose their encoder apart from live playback. A `transcode` worker checks `libx264`, `libx265`, `libsvtav1` and `libvvenc`, and on a hardware profile the H.264, HEVC and AV1 encoders of the named accelerator. One worker can therefore make downloads in several codecs while live playback uses one encoder.

Hardware encoders and GPU drivers are used for downloads only when they have been measured. The measurement covers how closely an encoder keeps to a chosen rate or quality and what its work costs a playback start on the same GPU. A device that has not been measured is still checked, but downloads encode in software and convert Dolby Vision on the CPU.

Measured so far are the H.264 and AV1 encoders of AMD GPUs with Mesa's `radeonsi` driver, on an RX 9070 XT. Downloads in those codecs use them before the software encoders. They leave the CPU to other work, but their files are larger than a software encoder's at the same quality level. A quality level aims at the same picture quality with every encoder. HEVC on that driver, and every encoder of NVIDIA, Intel and Apple hardware, is not in use for downloads.

The check runs after each worker start, once the live encoder is ready, and pauses while a playback start needs the machine. For each encoder, bit depth and rate control the worker encodes two consecutive one-second parts and joins them. The encoder passes when the joined file decodes without errors and matches the source picture. A quality control must also follow its value: a second encode 20 steps coarser has to come out at least a quarter smaller, because a driver can accept a control and then ignore its number. An encoder that fails one of these checks loses only that rate control at that bit depth.

A worker with a VAAPI device then also checks that GPU's Vulkan device, and every worker checks lavapipe. The device has to turn a Dolby Vision profile 5 test clip back into its original picture, and its output has to feed at least one of the encoders that passed. Downloads use the GPU's Vulkan device when its driver has been measured, which so far is RADV, Mesa's Vulkan driver for AMD GPUs. It converts Dolby Vision profile 5 at every size and also turns other HDR pictures into SDR. Without such a GPU, downloads convert profile 5 on lavapipe, up to 1920x1080 only, and other HDR pictures with a software filter.

The difference is large. On 2026-12-24 a 3840x2160 profile 5 video at 30 frames a second was converted on a machine with an RX 9070 XT and a Ryzen 7 5800X3D, with eight threads for FFmpeg:

| Download | RADV on the RX 9070 XT | lavapipe on the CPU |
|----------|------------------------|---------------------|
| 4K AV1, HDR10 | 45 frames a second | Not offered |
| 4K AV1, SDR | 48 frames a second | Not offered |
| 1080p H.264, SDR | 62 frames a second | 2.7 frames a second |
| 1080p AV1, HDR10 | Not measured | 3.0 frames a second |

At those rates, a two-hour film at 24 frames a second takes about an hour in 4K on the GPU, and 16 to 18 hours in 1080p on the CPU. The conversions on the GPU held 0.4 to 1.0 GB of its memory. The worker's memory peaked at 1.2 to 1.7 GB when the GPU also encoded, and at 1.5 to 2.1 GB for the 1080p downloads on the CPU. The software AV1 encoder needs more at 4K: 5.2 GB for an HDR10 film.

The result is kept in the worker's encoder qualification directory. A later start with the same FFmpeg build, device and checks reads it instead of encoding again. Until the first result is there, converted downloads are refused with `server_cannot_encode`.

At the log level `info`, which [`BAANDER_LOG_LEVEL`](../operations/health-and-metrics.md#log-level) sets, the worker log shows what a worker offers:

| Message | Meaning |
|---------|---------|
| `Qualified the download encoders` or `Read the qualified download encoders from the cache` | The check is done; the entry lists each encoder |
| `A download encoder check failed` | One encoder failed at one bit depth and rate control; the entry names them with the reason |
| `A Vulkan device failed the libplacebo check` | The device did not reproduce the test clip; without another device, Dolby Vision profile 5 sources cannot be converted |
| `A Vulkan device fed no download encoder` | The device passed the clip, but no encoder took its output |
| `No Vulkan device was qualified: the Dolby Vision known-answer clips are missing` | The image lacks the test clips, so profile 5 sources cannot be converted |
