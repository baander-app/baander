# Transcoding

Bånder selects a delivery path from the receiving client's media capabilities and
whether the deployment is `transcode` or `remux`. Compatible files can play directly; other sources
may use an existing artifact, stream copy or encoding.

Under `transcode`, video encoding produces CMAF segments served through HLS v6 and DASH.
Music can be encoded to Opus, AAC or MP3 when audio transcoding is enabled.
A DVD title always plays encoded, and a Blu-ray title plays encoded or, at the Source quality, as a copy whose audio the worker converts, so disc backups need a `transcode` deployment with video slots; on a server that encodes no video, Movie Details shows the disc version as unplayable with that reason. Under `remux`, audio and video re-encoding are prohibited. See
[Deployment capability and size](../configuration/deployment-profiles.md#deployment-capability-and-size) and
[Audio Transcoding](audio-transcoding.md#audio-transcoding).

Disc backups also need a worker kernel with Landlock ABI 3 or newer: Linux 6.2 or
later with `landlock` among the active security modules listed in
`/sys/kernel/security/lsm`. The disc metadata reader, the menu runtime and every FFmpeg run
on a disc title confine themselves to the backup and refuse to run without it.
Confinement keeps FFmpeg from following a backup member that someone replaced with a
link to a file outside the backup.

Before testing conversion, confirm that the media is in the catalog, its source path is readable, and the independent worker deployment is running with shared output storage. A healthy web endpoint alone does not establish encoder availability. [Storage and Data](../getting-started/storage-and-data.md#shared-media-paths) explains the mounts; [Background Work](../workers/background-work.md) explains the deployment and its recovery boundary.

For a playback failure, first identify the selected delivery path. Original audio
and video need no encoder; active copy or encoding jobs need an admitted worker,
source access and writable derived storage. A compatibility refusal differs from a
job waiting for capacity. Use [Monitoring](../operations/README.md) to check the responsible
job and worker before changing playback settings or restarting services.

## How It Works

The receiving browser reports supported containers, codecs and transports before
it receives a media URL. A remote destination uses its own capabilities. Negotiation
checks the source and access rights, then returns one of these outcomes:

| Outcome | Playback behavior |
|---------|-------------------|
| Original | A signed source file plays through the native media element. |
| Cached | A compatible completed artifact plays without starting a producer. |
| Copy | An owned job repackages selected streams without audio or video re-encoding. Video uses adaptive delivery. |
| Encoded | A `transcode` deployment may start the existing encoding path, subject to audio settings where applicable. |
| Incompatible | Playback stops with an explanation; capacity retries cannot enable a prohibited conversion. |

A cached artifact authorizes delivery only. Missing, partial or evicted output
returns to negotiation; it does not grant permission to regenerate encoded media
under `remux`. Client-rendered text subtitles can accompany original, cached or
adaptive video. A subtitle burn-in request requires re-encoding and is
incompatible with `remux`. See [Subtitles](#subtitles) for rendering and
qualification limits.

For an active video job, web commits the session and its durable execution intent
together. The independent worker claims that intent, probes the source and starts
FFmpeg under its media role. Web serves the published files and keeps the client
connections. The worker publishes the selected codecs, source duration and timeline
start, then writes init and media fragments into the execution generation's
directory. Encoded output uses six-second CMAF segments; copied output retains
source timestamps and keyframe boundaries.

Video jobs are scoped to the playback user, client session, video, selected presentation and quality tier. Their output paths include the job UUID and execution generation. Two clients keep independent controls and jobs even when they use the same account. The client-session request ID remains stable through negotiation, signing, refresh and reconnect. New seek commands use fresh request identities; a retry retains that command's identity.

Adaptive HLS and DASH requests sign an immutable rendition set containing each owned job and its own generation; a manifest cannot substitute another user's job or assume all tiers share one generation.

Encoder selection belongs to the worker. Manifest codec declarations come from the worker's published metadata; web does not probe devices or choose a different encoder while serving a request.

For completed DASH output, the Period duration covers the latest published end
across the selected video and audio tracks, keeping the final audio samples
within the presentation.

Every resource URL in an HLS or DASH manifest inherits the requested manifest's
absolute expiry. HLS subtitle playlists and their VTT files inherit the same
deadline. Repeated playlist reads keep that deadline. Continuing delivery after
it requires a fresh top-level URL from the authenticated signing endpoint.
Requests remain valid during the integer second named by the expiry and are
refused from the following second. Expiry does not interrupt a response admitted
before the deadline or remove bytes already buffered by the player.

The web video player obtains a newer signed URL near expiry while preserving its local position and play or pause intent. For an active job, renewal waits for an active seek or position restoration to finish and refreshes the same owned job. Original and cached delivery renew through negotiation, which may select another permitted path if the prior artifact is no longer available. A media network failure after expiry or an observed signing outage permits one replacement of the affected attachment.

An authenticated report of unavailable media also permits one replacement after a media network failure, provided the attachment was ready and its position restoration had finished. Recovery preserves the cursor for the same execution; a new generation restores its canonical position and play or pause intent. Temporary signing failures preserve accepted playback state, including pending restoration. Decoder errors, failed play requests and explicit signing refusals remain playback failures.

## Subtitles

Open the movie or episode player's **Settings → Subtitles** menu to choose a
track or **Off**. The menu combines embedded tracks with matching sidecar files;
language, title and forced or SDH flags distinguish the choices. SDH means
subtitles for deaf and hard-of-hearing viewers. **Subtitle size** and **Subtitle
background** control native text. **Subtitle timing** adjusts when the chosen
subtitle appears. Authored ASS/SSA tracks retain their own placement and styling.
These controls are implemented; the [subtitle qualification guide](../../part-2-developer-guide/testing/subtitles.md)
separates their code coverage from observed browser and receiver results.

Put sidecars beside the video, using its complete filename stem. For
`The.Example.2026.mkv`, these names match:

| Sidecar | Meaning |
| --- | --- |
| `The.Example.2026.en.srt` | English text |
| `The.Example.2026.en-GB.forced.vtt` | British English forced text |
| `The.Example.2026.en.sdh.ass` | English SDH with authored styling |
| `The.Example.2026.srt` | Text with an unspecified language |

Language and flag suffixes may appear in either order. A file in a child
directory or with a different video stem does not match. Rescan the library
after adding, replacing or removing sidecars. The supported adjacent extensions
are `.srt`, `.ass` and `.vtt`; embedded SSA is a separate supported format.
[Matching rules](../../../src/Catalog/Domain/Service/VideoName/SidecarName.php)

A file that is neither UTF-8 nor UTF-16 is read in the encoding its language used
before Unicode: `The.Example.2026.ru.srt` as windows-1251, for example. Name the
language of such a file. Without it, Bånder judges by the bytes and tells only
Western European, Cyrillic, Japanese and Chinese text apart.
[Encoding rules](../../../src/Shared/Application/Service/TextFileDecoder.php)

Set **Subtitle language** and **Forced subtitles only** in member settings.
A language tag such as `en` or `en-GB` selects matching tracks; `source` follows
the video's default and `off` disables automatic subtitles. Forced-only mode
leaves subtitles off when no matching forced track exists. An explicit episode
selection is remembered for that member and series, including **Off**, and takes
precedence over those defaults. A movie selection lasts for its current playback.
If an episode lacks the remembered SDH variant, an ordinary track in the same
language can substitute for that episode. If neither exists, account defaults
apply. The saved series choice remains available for later episodes.
[Defaults UI](../../../ui/web/src/features/settings/components/SubtitleDefaults.tsx) ·
[Selection rules](../../../src/UserPreference/Domain/Service/SubtitleResolver.php)

| Selection and destination | Rendering and capacity |
| --- | --- |
| SRT/WebVTT on a capable web player | Native text over the video; selecting it adds no video encode. |
| ASS/SSA on a capable web player | Client libass renders the authored script and attached fonts; selecting it adds no video encode. |
| PGS/VobSub on a destination that selects tracks in the file | The original file plays with its embedded subtitle track; a copy or encode burns the subtitle in. |
| PGS/VobSub on a destination that does not select tracks in the file, or any subtitle on a destination without a suitable renderer | Burn-in includes subtitles in every encoded video frame and requires a video transcode slot. |

A text track inside a video is extracted when it is first selected, and the other text
tracks with it. An MP4 file, and a Matroska file made with mkvmerge, FFmpeg or HandBrake,
lists where the track's lines lie, so the server reads only those places. A Matroska file
that does not list them is read whole, which takes minutes for a large film on a slow
disk; MakeMKV lists no subtitles. The players wait for as long as the server prepares the
track, which is up to 50 minutes. The extracted track is kept for a day after its last use.
[Extraction](../../../src/Transcode/Infrastructure/Subtitle/SubtitleAssetWorker.php)

A DVD or Blu-ray title lists the disc's own bitmap subtitles: DVD subpicture streams
and Blu-ray PGS streams. A selected one is burned in, and the encoder reads it from
the same title it opens for the video. Text subtitle streams on a disc title are not
listed, and subtitle files beside a disc backup are not offered.

A burned-in subtitle is drawn on the picture that is sent, after an HDR film has been
converted to SDR, so its white is as bright on an HDR film as on any other. A PGS
subtitle is made for a full Blu-ray frame. Over a film whose black bars were cut off, or
one in another resolution, it is scaled to fit the picture and keeps its own shape.
Text on a film whose pixels are not square keeps its shape too. After a seek, the
encoder reads the PGS or VobSub track of a file from 30 seconds before the new position, so a
caption that has been on screen for longer than that at the position is not shown.

The video itself may still require encoding for codec or quality compatibility.
Burn-in requires an admitted worker and the `transcode` profile even when the
unsubtitled video could play directly. A full slot pool or unavailable rendering
path can refuse the selection; retrying does not enable encoding under `remux`.
See [Delivery compatibility](../../../src/Media/Application/Service/DeliveryCompatibility.php)
and [Subtitle renderer](../../../ui/web/src/features/catalog/hooks/subtitle-renderer.ts).

Physical AirPlay, Chromecast and DLNA subtitle fallback remains unqualified
until a recording shows the selected cue on each receiver. Receiver grants,
sender/receiver adapters and pairing or Cast registration are prerequisites;
a sender preview or successful encode alone cannot establish TV playback.
See the [physical acceptance procedure](../../part-2-developer-guide/testing/subtitles.md#physical-receivers).

## Playback reference

- [Video quality and state](video-transcoding.md): quality tiers, audio profiles, job progress and restart behavior.
- [Audio transcoding](audio-transcoding.md): enablement, bitrate limits, AAC implementation and cached renditions.
- [Hardware acceleration](hardware-acceleration.md): device configuration, encoder qualification and measured capacity limits.

## Worker execution capacity

Under `transcode`, the media role admits as many video jobs and audio renditions at once as the profile has [media slots](../configuration/deployment-profiles.md#media-slots): 8 video and 12 audio by default. Stream copy uses the slots of its kind, and a kind with zero slots is refused. Under `remux`, audio and video copy jobs share the configured copy slots, 1 to 8, and encoding is refused. Each video job has a fresh PHP kernel and runs at most one helper command at a time through the native daemon.

FFmpeg processes and their process groups belong to the worker deployment. Web has no CPU pool or encoder fallback.

Private media jobs use one asynchronous file-I/O thread, configured before the job connects to the native daemon or the database. The shipped Swoole build uses its thread backend for coroutine file reads under the worker's default Docker security restrictions. The worker containers carry no CPU, memory or PID limit, so the slots are the only bound on media work. The native daemon starts each FFmpeg command at nice 10 and with a higher out-of-memory score than the worker's own processes.

Ordinary admission can change within the profile's bounds; all ordinary consumers remain resident when parked. Media slots remain independent of the ordinary target. [What you need](../getting-started/system-requirements.md#choose-media-slots) gives the measured cost of each job and how to choose the slots; see [Worker deployment](../workers/worker-deployment.md) for the storage recipe.

## Video sessions per user

The video slots bound how much video encoding and stream copying runs. A second bound keeps one account from holding all of them: an account holds at most `transcode.sessions_per_user` transcode sessions at once, six by default, admins included. An automatic start takes one session per quality tier, up to three, so six sessions cover two films playing at once. A stream copy, which delivery negotiation starts for a film the client can play once repackaged, takes one session. A session counts from its start until it ends, whether it encodes or copies, waits for a slot or has finished. An open disc menu also counts as one session of its account. It holds a video slot while it shows a menu or a pop-up, or while it waits for one, and gives the slot back while the title it started plays. A menu, or a pop-up menu over the playing title, that receives no input for ten minutes closes with a message to open it again. A title that plays for six hours without input closes its disc menu the same way. Each media worker keeps at most four disc menus without a slot behind their playing titles. When a fifth gives its slot back, a menu waiting to show itself again takes the slot; if none is waiting, the one that gave its slot back first closes with a message to open it again. When a disc menu closes this way while its title plays, the title plays on without it, and opening the menu again starts the disc over. A super administrator changes it under **Admin → Settings → Media → Video sessions per user** or with the [settings commands](../commands/app-settings.md).

A session's sign of life is the last playback report, playback control or stream signing that touched it. A playing client reports every second. A paused browser player renews its stream URL and so renews the sign of life once an hour. A native client that names no playback destination renews its signed stream every 30 seconds while its player is loaded, and an unfinished session with no destination expires after two and a half minutes without a renewal.

- **A start past the limit** ends that account's own session with the oldest sign of life, once it has gone two minutes without one. This can end a film paused on another device. When too few of the account's other sessions have been silent that long, the start is refused with `409` and the reason `transcode_session_limit`; it creates no session and ends none. Delivery negotiation refuses a stream copy past the limit the same way.
- **A start that finds no video slot free**, or under `remux` no copy slot, ends the slot holder with the oldest sign of life, whichever account holds it, once it has gone 70 minutes without one. A paused film that is still open signs within the hour and keeps its slot. Under `remux`, audio copies also run in the copy slots; they belong to no session, so a start waits for them to finish. When no session has been silent that long, the start waits for a slot and is refused with `503` as before.
- **The sessions of the playback a start continues**, the same film and client, never give way to it.

An ended session's client sees it as expired and may start again, which counts toward the limit like any other start.

A start waits up to five seconds for the media worker to accept it. The worker accepts the quality tiers of one start in parallel, so a start of three tiers waits as long as its slowest tier. If a tier is not accepted in time, for example while the worker pair restarts, the start is refused with `503` and `Retry-After: 2`. The web player then tries the start again for the same playback and gets back the sessions an earlier attempt started. After 90 seconds without a start, the start fails.

A web player that leaves its stream ends the session itself: a closed tab, a reload and a move to another site send the cancellation as the page unloads. A tab that crashed, or that could not send it, is ended by the server once the browser tab has held no playback registration for a minute; a scheduled job checks every minute. A tab the browser suspends, such as on a sleeping laptop, is ended the same way, and its player starts a new session at the same position when it wakes. The native client cancels its sessions when `stop()` runs or its start fails or times out; if it is killed without a request, its unfinished session with no playback destination expires after two and a half minutes without a renewed signed stream. A session that holds no playback destination and only signed a stream URL therefore expires on the same bound unless it keeps renewing. A session whose encode has finished holds no encoder, so it also stays after its client closes, until it has gone 24 hours without a sign of life. See [app:transcode:job:cleanup](../commands/app-transcode-job-cleanup.md).

## Disc menus

A disc menu plays the disc's own navigation. The menu runtime captures each warning, transition and menu screen, and the media worker encodes each as a short video, one at a time on the session's video slot. The player shows the first video as soon as it is ready. The worker encodes the menu screen next, ahead of any intro that plays between the two, so **Skip to menu** appears early; the intro is encoded while the first video plays.

A movie library's scan takes an ISO image, or a `VIDEO_TS` (DVD) or `BDMV` (Blu-ray)
folder, as a disc backup. It skips a folder that holds more than 100,000 files and
directories, a Blu-ray's `CERTIFICATE` folder included, with a warning, because every
playback of a disc title checks the whole folder; playback refuses a backup that has
grown past the limit since its scan. A movie whose version is a disc backup shows a
**Disc menu** button beside **Play** on its page. A bonus disc, which adds only extras
to its movie, gets the button too; with several discs the button lists them by name. The
menu opens over the page. Choose a button with the arrow keys and press Enter or the
space bar, or point at it and click; on a touch screen a direction pad appears below the
menu. A button that leads to another menu opens it, and a button that starts the film, a
chapter or an extra plays it in Bånder's player. A DVD's quizzes and galleries play
inside the menu, where their buttons work. Esc or the close button closes the menu.

The worker keeps finished menu videos in `disc-menus/encodes` below `CONVERT_STORAGE_PATH`, keyed by the captured bytes and the encoder's arguments. A menu captured again therefore opens without a new encode, whether the same disc is opened later, from any library, or the viewer returns to a menu within a session. Each time the worker keeps a video, it deletes the least recently used ones until the directory holds at most 1 GiB. The [cache sweep](../commands/app-transcode-cache-sweep.md) leaves the directory alone.

A Blu-ray menu runtime writes the data of BD-J titles to a private scratch directory below `disc-menu-scratch`. The runtime caps each file at 256 MiB. Every 2 seconds the worker measures the whole scratch, counting each entry as at least 4 KiB, and ends the session with *The disc menu stopped: the disc stored more data than a menu may keep.* once it holds more than 1 GiB. The scratch goes with its session when the session closes or fails, or when the cache sweep finds it left behind.

The session's own directory, which holds the scratch beside the menu's captured cells, is bounded too: every 2 seconds the worker measures it, and every piece the runtime appends between two measurements is checked against the last one, so the session ends with *The disc menu stopped: the disc wrote more data than a menu may keep.* once it holds more than 4 GiB. The same measurement ends the session with *The disc menu stopped: the disc started more threads than a menu may use.* once the runtime runs more than 256 threads. Both take the session's directory with them, like any failure.

The runtime itself runs bounded: it may commit at most 2 GiB of private data memory, it runs at the niceness of the native media commands so a transcode keeps its share of the worker, and disc Java code on a Blu-ray runs under the library's own security manager with a 256 MiB heap. The bounded quantities are counted per session, so a member's other sessions are unaffected by one menu's excess.

Blu-ray menus have run only on test discs made for the project; no real Blu-ray disc has been tried, neither its menus nor its titles. The security review of December 2026 left out FFmpeg's own disc inputs and decoders and the libraries libdvdread, libdvdnav, libaacs and libbdplus. The [threat model](../../part-2-developer-guide/architecture/application-threat-model.md) describes what confines a disc and what each check proves.

## Configuration

Enable and cap audio transcoding with its [server settings](audio-transcoding.md#settings). Execution uses the worker deployment's admitted resources and shared storage:

- **Derived output** uses `CONVERT_STORAGE_PATH`, default `/storage/conversions`, mounted at the same path in web and worker.
- **Application storage and state** require shared writable worker volumes covering `APP_HOME/storage` and `APP_HOME/var/transcode_state`, where `APP_HOME` is the application path that the [installation](../getting-started/installation.md) images declare, `/var/www/html`.
- **Source media** is at `/media/<name>` for each [media folder](../getting-started/storage-and-data.md#media-folders) of an installation. The media volume uses an explicit `MEDIA_STORAGE_PATH`, for example `/storage/media`, the path the deployment preset sets, covered by a read-only worker source volume. Use the identical source paths in both roles. Preserve web access needed for authorized library deletion.
- **Capacity** comes from the startup profile: `transcode` permits as many video jobs and audio renditions as its [media slots](../configuration/deployment-profiles.md#media-slots), 8 and 12 by default; `remux` permits as many copy jobs as its shared copy slots and no encoding. The [host manifest](../workers/worker-deployment.md#manifest-format) carries the same profile; it declares no memory or process reservations.

## Checking playback

Start with one known catalog item and check its negotiated delivery kind. For an
active copy or encoding job, confirm that the job leaves `pending`, output becomes
available and the player's source position advances. For original or cached delivery,
check playback progress without expecting a live job. A missing artifact, a pending
job and a terminal compatibility refusal require different fixes.

If playback stops during a restart, identify which role restarted. Web owns the client connection; the worker owns FFmpeg. Restarting web does not restart encoders or repair an unavailable worker. Follow [Troubleshooting](../operations/troubleshooting.md) for evidence collection and [Background Work](../workers/background-work.md) for worker recovery. Do not remove runtime rows or generation files to force replacement work.

Derived output can be regenerated when the source remains readable, but application storage also holds uploads and extracted assets. Follow [Storage and Data](../getting-started/storage-and-data.md#what-must-be-preserved) and [Backup and Recovery](../maintenance/backup-and-recovery.md) before removing storage directories.
