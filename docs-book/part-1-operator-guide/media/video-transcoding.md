# Video transcoding and playback state

Use this reference to interpret video quality, job state, playback controls and restart behavior. Start with [Transcoding](transcoding.md) to identify the delivery path and confirm worker and storage prerequisites.

## Quality Tiers

The `transcode` capability's encoded quality ladder defines six HEVC tiers. The client selects a tier at session creation time based on its capabilities and available bandwidth. Original and copied video retain the source's encoded quality.

| Tier | Resolution | Video Bitrate | Max Bitrate | Buffer Size | Codec |
|------|-----------|---------------|-------------|-------------|-------|
| 360p | 640 x 360 | 800 kbps | 1.2 Mbps | 1.6 Mbps | hvc1 |
| 480p | 854 x 480 | 1.4 Mbps | 2.1 Mbps | 2.8 Mbps | hvc1 |
| 720p | 1280 x 720 | 2.8 Mbps | 4.2 Mbps | 5.6 Mbps | hvc1 |
| 1080p | 1920 x 1080 | 5 Mbps | 7.5 Mbps | 10 Mbps | hvc1 |
| 1440p | 2560 x 1440 | 10 Mbps | 15 Mbps | 20 Mbps | hvc1 |
| 4K | 3840 x 2160 | 20 Mbps | 30 Mbps | 40 Mbps | hvc1 |

The table describes the HEVC ladder. Published manifests describe the actual worker-selected video and audio codecs for that generation.

The quality menu offers, and a session accepts, every tier no taller than the source. A source taller than wide also loses the tiers wider than itself. Each tier's frame is 16:9, but the encoder keeps the source's display aspect, so a 4:3 DVD still plays at 4:3. On Auto, playback starts 360p, 720p and 1080p up to the source's height; a source of 480 to 719 lines starts 360p and 480p instead. The video encoder slots and the user's session share limit how many of these tiers start, keeping the lowest.

### Source quality

The quality menu lists **Source** first after Auto, labelled with the source's height, such as `Source (1080p)`. It plays the source at its own frame size by the first of these paths the player can play:

1. The original file, where the browser plays its container and codecs.
2. A stream copy of H.264 video and AAC audio into fragmented MP4, where the browser plays those codecs but not the source's container.
3. An encode at the source's own frame. The encoder keeps the coded width and height and the sample aspect ratio, and adds no scale filter. Deinterlacing, HDR tone mapping and the 30 fps cap apply as they do for the tiers. A frame with an odd width or height is rounded down to even dimensions.

A source-quality encode takes its bitrates from the smallest tier at least as tall as the source, or from 4K for a taller source, scaled by the ratio of the source frame's pixels to that tier's frame. A 1920 x 1080 source therefore encodes at the 1080p tier's 5 Mbps, and a 720 x 480 DVD at 1.18 Mbps instead of 480p's 1.4 Mbps. The same tier qualifies the encode under the quality policy. A disc title is always encoded, so a DVD title plays at 720 x 480 with its sample aspect ratio and a Blu-ray title at its own frame size.

The menu offers Source only where delivery finds one of these paths for the destination. Each delivery decision reports whether the destination plays the source quality with the current audio and subtitle selection. As for the tiers, an encode uses the worker's video encoder, and delivery does not check that codec against the destination. Source is absent when the destination's maximum resolution is below the source, because the source quality never scales down. It is also absent when only an encode would serve it and the server runs no video encoding, as on a `remux` deployment, or when the quality policy does not qualify that encode. Subtitle burn-in, audio track and timing choices, and changing quality during playback work as they do for the tiers.

### Audio Profiles

An encoded session is assigned an audio profile that controls codec, bitrate, channel layout, sample rate, loudness target, and dynamic range compression. Stream copy preserves the selected source audio instead of applying these transformations.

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
