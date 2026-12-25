# Video transcoding and playback state

Use this reference to interpret video quality, job state, playback controls and restart behavior. Start with [Transcoding](transcoding.md) to identify the delivery path and confirm worker and storage prerequisites.

## Quality Tiers

The `transcode` capability's encoded quality ladder defines ten HEVC tiers. The client selects a tier at session creation time based on its capabilities and available bandwidth. Original and copied video retain the source's encoded quality.

| Tier | Menu label | Resolution | Video Bitrate | Max Bitrate | Buffer Size | Declared codec |
|------|------------|------------|---------------|-------------|-------------|----------------|
| 360p | 360p | 640 x 360 | 800 kbps | 1.2 Mbps | 1.6 Mbps | `hvc1.1.6.L93.B0` |
| 480p | 480p | 854 x 480 | 1.4 Mbps | 2.1 Mbps | 2.8 Mbps | `hvc1.1.6.L93.B0` |
| 720p | 720p | 1280 x 720 | 2.8 Mbps | 4.2 Mbps | 5.6 Mbps | `hvc1.1.6.L93.B0` |
| 1080p | 1080p | 1920 x 1080 | 5 Mbps | 7.5 Mbps | 10 Mbps | `hvc1.1.6.L120.B0` |
| 1440p | 1440p | 2560 x 1440 | 10 Mbps | 15 Mbps | 20 Mbps | `hvc1.1.6.L150.B0` |
| 4K | 2160p / 4K | 3840 x 2160 | 20 Mbps | 30 Mbps | 40 Mbps | `hvc1.1.6.L186.B0` |
| 6K | 3456p / 6K | 6144 x 3456 | 40 Mbps | 60 Mbps | 80 Mbps | `hvc1.1.6.L186.B0` |
| 8K | 4320p / 8K | 7680 x 4320 | 56 Mbps | 84 Mbps | 112 Mbps | `hvc1.1.6.L186.B0` |
| 10K | 5760p / 10K | 10240 x 5760 | 88 Mbps | 132 Mbps | 176 Mbps | `hvc1.1.6.L189.B0` |
| 12K | 6912p / 12K | 12288 x 6912 | 114 Mbps | 171 Mbps | 228 Mbps | `hvc1.1.6.L210.B0` |

The table describes the HEVC ladder. A `libvvenc` encode writes VVC Main 10 at 10 bits even from an SDR source, tags the sample entry `vvc1`, and declares `vvc1.1.L<level>.CQA` at the lowest VVC level that holds its frame, frame rate and tier peak rate. Published manifests describe the video and audio codecs the worker actually produced for that generation, including the level its encoder signalled.

Each encode aims at its tier's video bitrate, times the factor of its encoder that [Bitrate per encoder](#bitrate-per-encoder) lists. The max bitrate and the buffer size take the same factor. `libx264`, `libx265`, `libvvenc` and the hardware encoders also get the max bitrate as their peak rate and the buffer size as their buffer. SVT-AV1 takes a peak rate only in its capped CRF mode, which aims at a picture quality rather than a bitrate, and documents its buffer for CBR mode only. `libsvtav1` therefore encodes VBR at the video bitrate and caps each six-second segment at the max bitrate, one and a half times the video bitrate. On one-minute stretches of *Big Buck Bunny* (1080p at 30 fps) from its start and from 7:00, encoded in the worker image, the 360p, 720p and 1080p tiers averaged 0.81 to 1.005 times their video bitrate, and no six-second segment went above 0.93 times the max bitrate; over the whole film at 360p, the largest segment reached 0.98 times it. Without a buffer in VBR mode, a single second within a segment can run above the max bitrate: the busiest second of the 360p opening reached 2.1 times it.

The quality menu offers, and a session accepts, every tier that is no taller than the source, that the quality policy qualifies, and whose frame the worker's encoder takes. A source that shows taller than wide, such as a video filmed on an upright phone, gets the same tiers standing upright, up to its own width: a 1080 x 1920 video plays at 1080p as 1080 x 1920 and at 720p as 720 x 1280. A hardware encoder takes the upright tiers within the frames the worker measured for it at start. A recording that is stored taller than wide but shows wide, such as a 544 x 576 broadcast, keeps the frames of the table. Delivery refuses, and the player hides, a tier larger than the destination's maximum resolution. Each tier's frame is 16:9, but the encoder keeps the source's display aspect, so a 4:3 DVD still plays at 4:3. On Auto, playback starts 360p, 720p and 1080p up to the source's height; a source of 480 to 719 lines starts 360p and 480p instead. For an upright source its width decides. The video encoder slots and the user's session share limit how many of these tiers start, keeping the lowest.

### Bitrate per encoder

The table holds the rates of `libx265`. Another encoder needs more or fewer bits for the same picture, so a stream encode multiplies its tier's video bitrate, max bitrate and buffer size by the factor of the encoder that runs:

| Worker encoder | Factor | Video bitrate at 1080p |
|----------------|--------|------------------------|
| `libx265` (default) | 1 | 5 Mbps |
| `libx264` | 1.15 | 5.75 Mbps |
| `libsvtav1` | 1.05 | 5.25 Mbps |
| `libvvenc` | 0.7 | 3.5 Mbps |
| `h264_vaapi` | 1.55 | 7.75 Mbps |
| `hevc_vaapi` | 1.55 | 7.75 Mbps |
| `h264_nvenc`, `h264_qsv`, `h264_amf`, `h264_videotoolbox` | 1.15, not measured | 5.75 Mbps |
| `hevc_nvenc`, `hevc_qsv`, `hevc_amf`, `hevc_videotoolbox` | 1, not measured | 5 Mbps |

A factor is the share of the table's rate at which the encoder reaches the VMAF score that `libx265` has at that rate: the median over two 36-second stretches of each of five films at 360p, 720p and 1080p, rounded to a twentieth and measured in the worker image on 2026-12-25. `libvvenc` was measured on 12-second stretches at 360p and 720p only. Films differ from the median: `libx264` needed less than the table's rate on an animated film and up to 1.38 times it on a dark one, and `libsvtav1` between 0.7 and more than 1.4 times. An encoder that this host cannot run takes the lowest factor measured for its codec.

The factors of the VAAPI encoders come from an AMD Radeon RX 9070 and compare the encoders alone: every encoder got pictures scaled by the same software filter. In a stream the card scales too, and more roughly: at 360p that cost `h264_vaapi` about two to six VMAF points on four of the five films. The factors leave this loss out, because it stays about the same at three times the bitrate.

A factor above 1 also means larger segments, on the network and in the conversion storage. `HW_BITRATE_MULTIPLIER` multiplies a hardware encoder's rates once more, as [Hardware acceleration](hardware-acceleration.md#hardware-acceleration) describes. The HLS and DASH manifests announce the peak rate that the encode was given, plus five percent for the container.

### Tiers above 4K

A larger frame of the same picture needs fewer bits per pixel, so a tier above 4K scales 4K's 20 Mbps by the 0.75th power of its pixel count over 4K's and rounds to an even Mbps. Its peak rate and buffer are 1.5 and 2 times that rate, as for every tier. 6K and 8K declare HEVC level 6.2, as 4K does. 10K and 12K declare the lowest level whose Main tier holds the frame at the 30 frames per second an encode is capped to, with the tier's peak rate and buffer: level 6.3 for 10K and level 7 for 12K. x265 4.0, the encoder in the worker image, signals the same levels for these frames at 30 frames per second. Baander does not claim that browsers decode these tiers.

The worker's encoder decides which of these tiers a deployment offers:

| Worker encoder | Largest frame | Tiers above 4K |
|----------------|---------------|----------------|
| `libx265` (default) | No limit | 6K, 8K, 10K, 12K |
| `libx264` | 8192 x 4352, the frame of H.264 level 6.2 | 6K, 8K |
| `libsvtav1` | 4096 x 2304 | None |
| `libvvenc` | 80,216,064 luma samples, VVC level 6.3 | 6K, 8K, 10K |
| A hardware encoder: NVENC, VAAPI, Quick Sync, AMF or VideoToolbox | Measured at worker start | The tiers within the measured frame |

Test encodes in the worker image back the `libx265` and `libsvtav1` rows. `libx264` encodes larger frames too, but H.264 defines no level above 6.2, so the ladder stops at that level's frame. SVT-AV1 4.0 marks frames of 8K and above as experimental, and one 6K test frame took it over 4 GB of memory, so it keeps the 4K ladder. `libvvenc` encodes frames up to VVC level 6.3's 80,216,064 luma samples, so its ladder stops at 10K's 10,240 x 5,760 frame; 12K's frame is larger.

A hardware encoder's limit depends on the device generation, so the worker measures it at start. Once the encoder qualifies, the worker encodes one frame on its device at each of 6144 x 3456, 7680 x 4320, 8192 x 4320 (DCI 8K), 10240 x 5760 and 12288 x 6912 in turn. Each trial may run for 10 seconds, and the first refusal or timeout ends the measurement. A device may take more lines than its widest frame has, so the worker then tries the tiers' frames standing upright, from 1440 x 2560 on, that the measured frame does not hold. The worker reports the largest frame of each kind that encoded with its encoder capabilities; when the 6144 x 3456 trial already fails, the encoder keeps 4096 x 2304. On an AMD Radeon RX 9070 the `hevc_vaapi` and `av1_vaapi` encoders each measured 8192 x 4320, in 2.3 and 1.7 seconds; the driver refused 10240 x 5760. With the worker image's FFmpeg 8.1 and Mesa 25.0.7, `hevc_vaapi` fails qualification on that GPU, as [Hardware acceleration](hardware-acceleration.md#hardware-acceleration) describes, and `h264_vaapi` takes its place; `h264_vaapi` refused the 6144 x 3456 trial, so the encoder keeps 4096 x 2304 and no tier above 4K is offered there. It did encode an upright 2160 x 3840 frame, so an upright 4K phone video plays there at every tier up to 4K. A refusal returns in well under a second, so a device that takes no frame above 4096 x 2304 adds almost nothing to startup. [`debug:hw-transcode`](../commands/debug-hw-transcode.md) shows the measured frame and the tallest tier within it.

Until a worker reports its encoder, the ladder stops at 4096 x 2304. A start that names a tier or a source frame larger than the encoder takes is refused before any encode begins, with `422` and reason `requested_quality_unavailable`, from session creation and stream signing alike. Asking again gets the same answer until the encoder changes. When the web player meets this refusal, or delivery negotiation no longer offers the chosen tier, on a quality change or on a restart after its sessions expired, it continues in Auto quality and tells the viewer that the chosen quality is not available. A refused start on Auto ends playback as before.

### Source quality

The quality menu lists **Source** first after Auto, labelled with the source's height, or its width when it shows upright, such as `Source (1080p)`. It plays the source at its own frame size by the first of these paths the player can play:

1. The original file, where the browser plays its container and codecs.
2. A stream copy into fragmented MP4, where the browser plays the source's codecs but not its container: H.264, HEVC or VVC video with AAC audio, or the H.264, HEVC or VVC video of a Blu-ray title with its audio converted to AAC.
3. An encode at the source's own frame. The encoder keeps the coded width and height and the sample aspect ratio, and adds no scale filter. A video whose file asks the player to turn it, as a phone writes one filmed upright, is turned first, and its frame is that of the turned picture. Deinterlacing, HDR tone mapping and the 30 fps cap apply as they do for the tiers. A frame with an odd width or height is rounded down to even dimensions.

A source-quality encode takes its bitrates from its reference tier, scaled by the ratio of the source frame's pixels to that tier's frame. The reference tier is the smallest tier whose frame holds the source's pixels, with a margin of about 14 percent, the excess of the 4096 x 2304 frame every encoder takes over the 4K tier's 3840 x 2160; a larger source takes 12K, the tallest tier. The tier follows the pixel count, not the height, so a frame far wider than 16:9 pays for all its pixels. The encoder's factor applies to the result, as it does to a tier. With `libx265`, a 1920 x 1080 source therefore encodes at the 1080p tier's 5 Mbps, a 720 x 480 DVD at 1.18 Mbps instead of 480p's 1.4 Mbps, a DCI 4096 x 2160 source at 21.3 Mbps from the 4K tier, a 5120 x 1440 source at 17.8 Mbps from the 4K tier, and a 5120 x 2880 source at 27.8 Mbps from the 6K tier. The same tier qualifies the encode under the quality policy, so a source whose pixels need a tier above 4K needs a worker encoder that takes that tier's frame. The encode declares the HEVC level of the smallest tier whose own frame holds the source's pixels and whose level admits the source's width and height. H.265 limits each dimension to the square root of eight times the level's largest picture size, so a 2880 x 320 source declares level 4, not the 720p tier's level 3.1. A source that no tier holds declares the lowest of levels 7, 7.1 and 7.2 whose Main tier holds its picture, peak rate and buffer at 30 frames per second; a 15360 x 8640 source declares level 7.1, because its 356 Mbit buffer exceeds level 7's 240 Mbit. When none of them does, the source declares level 8.5, which sets no limits. A DVD title is always encoded and plays at 720 x 480 with its sample aspect ratio. At the Source quality a Blu-ray title plays as a copy where the browser plays its video, as [Blu-ray titles](#blu-ray-titles) describes, and otherwise as an encode at its own frame size.

The menu offers Source only where delivery finds one of these paths for the destination. Each delivery decision reports whether the destination plays the source quality with the current audio and subtitle selection. As for the tiers, an encode uses the worker's video encoder, and delivery does not check that codec against the destination. Source is absent when the destination's maximum resolution is below the source, because the source quality never scales down. It is also absent when only an encode would serve it and the server runs no video encoding, as on a `remux` deployment, or when the quality policy does not qualify that encode. Subtitle burn-in, audio track and timing choices, and changing quality during playback work as they do for the tiers.

### Blu-ray titles

A Blu-ray title usually carries H.264 video, and an Ultra HD disc carries HEVC. Where the browser plays a title's video, the Source quality plays a copy: its H.264, HEVC or VVC video passes into fragmented MP4 unchanged. A copy passes only AAC audio unchanged, and a disc carries AC-3, E-AC-3, DTS, TrueHD or LPCM instead, so the worker converts the selected audio to the session's stereo AAC. The conversion applies an encode's surround downmix and sample rate but no loudness or dynamics processing. It is an encode that runs on the copy's video slot, so a `remux` deployment, which encodes nothing, plays no disc title. Auto and the tiers keep encoding a Blu-ray title until the copy has been measured on real discs.

At the Source quality the title is encoded instead when the destination lacks HLS or DASH, MP4 or AAC, when its video is VC-1 or MPEG-2, or when the destination does not play its pixel format, bit depth or HDR. A burned-in subtitle also needs an encode. A DVD title is always encoded, because browsers decode neither its MPEG-2 video nor its AC-3 audio.

The copy opens the playlist through FFmpeg's `bluray:` input under the disc runtime's confinement, as an encode does. It takes the title's length from the disc's playlist, because FFmpeg estimates a transport stream's length from its bitrate: on the synthetic HDMV disc that estimate ended the 12.012-second feature 0.876 seconds early.

A seek in a Blu-ray title, in a copy or an encode, starts from an entry point that the library scan recorded: about every five seconds of the title, the byte offset at which a keyframe starts. The worker reads from the latest entry point at least a second before the cursor. A copy then starts at that keyframe, and an encode drops the frames before the cursor. A copy of a title with entry points also starts without reading the whole playlist first. A title has no entry points when its clips do not play on one clock, when its first clip does not start on a keyframe, or when the disc's longer titles already hold the 10,000 entry points a disc can list. A title scanned before Baander listed entry points has none until the library is scanned again.

Without entry points, the worker lists the playlist's keyframes before the first copy by reading the whole playlist: a 401 MB title took 776 ms from the page cache, and a disc read from storage has not been measured. Each keyframe adds about 111 bytes to the listing, so a title with more than some 9,400 keyframes, about 2 hours 37 minutes at one a second, exceeds the worker's output limit and its copy fails. As for a file, a seek restarts the copy at the keyframe before the last one at or before the cursor. Such a seek, in a copy or an encode, can be slow: with FFmpeg 8.1 one took 17.5 seconds on the 12-second synthetic feature and 172 seconds on a 120-second title at 25 Mbps. With entry points the same seek on that title wrote its first copied segment after 0.24 seconds. The [Transcode context](../../part-2-developer-guide/contexts/transcode.md) records the measurements.

A file's copy first reads the whole file and compares its digest with the source hash. A disc title's source hash names the revision of the disc's confirmed title table, not its content, so the copy compares that revision with the latest scan and does not read the disc first. The title's encode does not read it first either.

### Audio Profiles

An encoded session is assigned an audio profile that controls codec, bitrate, channel layout, sample rate, loudness target, and dynamic range compression. Stream copy preserves the selected source audio instead of applying these transformations, with two exceptions. A Blu-ray title's audio is converted, as [Blu-ray titles](#blu-ray-titles) describes. AAC that becomes audible more than one AAC frame, about 21 ms, after the copy's first video frame is converted the same way, to the session's stereo AAC with silence before it: copied, it would carry its delay in an MP4 edit that Chromium ignores, and Chromium would play it early by that delay. A `remux` deployment, which encodes nothing, copies such audio anyway and logs a warning with the delay.

| Profile | Codec | Bitrate | Channels | Sample Rate | Loudness Standard | DRC |
|---------|-------|---------|----------|-------------|-------------------|-----|
| mobile_mono | AAC | 32 kbps | 1.0 (mono) | 44.1 kHz | Mobile (-14 LUFS) | On |
| mobile_stereo | AAC | 64 kbps | 2.0 (stereo) | 44.1 kHz | Mobile (-14 LUFS) | On |
| streaming_stereo | AAC | 128 kbps | 2.0 (stereo) | 48 kHz | Streaming (-16 LUFS) | Off |
| streaming_5.1 | AAC | 256 kbps | 5.1 (surround) | 48 kHz | Streaming (-16 LUFS) | Off |
| broadcast_stereo | AAC | 192 kbps | 2.0 (stereo) | 48 kHz | EBU R128 (-23 LUFS) | Off |
| broadcast_5.1 | AAC | 384 kbps | 5.1 (surround) | 48 kHz | EBU R128 (-23 LUFS) | Off |
| hifi_stereo | AAC | 256 kbps | 2.0 (stereo) | 48 kHz | Dialogue (-20 LUFS) | Off |
| opus_stereo | Opus | 96 kbps | 2.0 (stereo) | 48 kHz | Streaming (-16 LUFS) | Off |

## Job Monitoring and State

### Segment-by-Segment Tracking

Each transcode job tracks progress per-segment. When a segment completes, the job records the segment index, output file path, file size, and duration, and this data is persisted to the database. Manifests are built from the generation's published index on storage, not from these rows.

State transitions for a transcode job: `pending` -> `in_progress` -> `completed` (or `failed` / `cancelled`).

### Playback controls and generations

Each client session has independent controls and execution generations. A seek preserves pause intent, and temporary control failures need not detach the media. A worker publishes output only for its current generation. See [Playback controls and generations](../../part-2-developer-guide/development/video-playback-controls.md#playback-controls-and-generations) for the client recovery rules, cursor mapping, readiness thresholds and ended-session responses.

### Worker learning state

Each video child restores the worker's quality-governor learning, starts resource
sampling and monitoring, then persists its new samples when it stops. Learning
state lives under `CONVERT_STORAGE_PATH/qol-state`. A bounded file lock merges
new samples with stored learning so independent children do not overwrite each
other's updates.

### Restarts

A web restart [drains client connections](../maintenance/web-server-restarts.md#stopping-and-restarting-the-web-server) while the independent worker keeps encoding. Reconnecting clients read persisted desired state and obtain the current generation; attaching again does not create another encoder for the same owned execution.

A worker stop closes admission and stops its job children and encoder groups. A replacement requires explicit deployment recovery and retirement of the old container. Execution claims use database-clock leases, ownership tokens and generation checks; replacement work cannot publish through an old claim. PostgreSQL runtime rows are authoritative. Files under `var/transcode_state/` do not authorize execution.

See [Monitoring](../operations/README.md) for job status and [Worker deployment](../workers/worker-deployment.md) for recovery.
