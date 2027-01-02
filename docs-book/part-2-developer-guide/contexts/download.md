# Download

The Download context is the home of offline downloads, in which a member takes a movie, an episode, an extra or a disc title onto a device as one plain media file. A download is either the **Original**, the library's own file, or a **conversion**, an MP4 the media worker encodes. The context decides who may download and what a download offers, keeps the queue and the storage, runs the preparation, and serves the file to the device.

The encode belongs to Transcode, behind `OfflineEncodeInterface`; the media worker, also in Transcode, takes work from this context through `DownloadWorkSourceInterface`. The [operator manual](../../part-1-operator-guide/media/offline-downloads.md) describes the feature from the outside, and the [API reference](../development/api-reference.md#offline-downloads) lists the codes a client meets.

## Settings

`DownloadSettingDefinitions` defines the download settings in the settings group `Downloads`. A super admin edits the user settings through `PUT /api/admin/users/{publicId}/settings/{key}` and `app:user:setting`; members cannot change them for themselves.

| Key | Scope | Default | Read by |
|-----|-------|---------|---------|
| `download.allowed` | User | `true` | `DownloadEligibility::refusal()` (`downloads_disabled`) |
| `download.max_quality` | User | `unlimited`; the other values are the ladder's tier names, from `RequestedQuality::TIERS` | `DownloadChoices` (`user_cap`) |
| `download.max_active` | User | `0`, which sets no limit; at least 0 | `DownloadIntake`, for a new download and a retry (`active_limit`) |
| `download.slots` | System | `1`; at least 0 | `DownloadChoices`; at 0 it offers only the Original (`no_download_slots`). `DownloadWorkSource::slotLimit()`, which caps it at the video slots, and `DownloadEncodeThreads` |
| `download.storage_limit_gb` | System | `100`, in units of 1024³ bytes; at least 1 | `StorageAdmission` and `AdminDownloadListing` |
| `download.grace_hours` | System | `24`; at least 1 | `ConfirmDownloadFetchHandler` |
| `download.unfetched_days` | System | `30`; at least 1 | `PurgeDownloadsHandler` |

A change of `download.allowed` also ends what the member may no longer have; see [Purge and Revocation](#purge-and-revocation).

## Eligibility

`DownloadEligibility::refusal(member, video)` answers `null` when the member may download the video, and otherwise a `DownloadRefusal`: a stable code that a caller can pass on to explain the refusal. The service checks four conditions in this order and names the first one that fails:

| Refusal | Required condition |
|---------|----------------------|
| `account_disabled` | The account exists and is enabled, read through Auth's `CurrentUserAuthorityReader` |
| `guest_account` | The account is not a guest account (`GuestAccountsInterface::isGuest()`); a guest never downloads, whatever its libraries or settings |
| `downloads_disabled` | The member's `download.allowed` setting is true |
| `media_unavailable` | `PlaybackMediaAccessInterface::assertVideoAccess()` passes without a party |

The first three conditions concern the account alone. `DownloadPermission` holds them, and `DownloadPermissionInterface` publishes them: Reading and Books ask it before they hand out the original file of a magazine issue or a book, which is no download of this context.

Every input is read afresh, so a change applies from the next question, as with `HostingEligibility` for parties. The question is asked for choices, an estimate, a new download and a retry, at each claim of a work child or an Original's checksum, at each transfer request, and in the purge. A download that a refusal ends takes the reason from `DownloadRefusal::cancellation()`: `account_departed` for `account_disabled`, `permission_revoked` for `guest_account` and `downloads_disabled`, and `access_revoked` for `media_unavailable`.

The access check names no party, so a party's playback grant never admits a download; a party member whose own libraries hold the video may download it. The check runs the scoped visibility query that playback runs, which counts a disc title only while the latest scan observed its backup. A title whose backup went missing is therefore refused, as Transcode's `AuthorizedPlayback` refuses it for playback.

An administrator's scope is every library, unless the request authenticates them through a token delegated to another client (`LibraryReadScopeProvider::forUser()`). With that scope the check admits every video, disc titles whose backup is missing included, as `AuthorizedPlayback` admits them for playback.

## Choices

`POST /api/downloads/choices` takes a video and a `DownloadDeviceCapabilities` object that describes the device: the fields Media's `DeliveryDestination` reads, the codecs the device decodes at 10 bits and with the PQ and HLG transfer functions, the Dolby Vision profiles it decodes, whether its display shows HDR, and its screen class. A token delegated to another client needs the `library` scope. A guest or disabled account is refused with `403`, and `error.details.reason` carries the refusal's code. A video that the member's own libraries do not hold answers `404`. A member whose `download.allowed` is false still gets the answer, with every option refused as `downloads_disabled`.

`DownloadChoices` gathers the facts, and `DownloadChoiceRules` decides from them alone. The answer lists the options: the Original, the source's own size and every ladder tier, and each of H.264, HEVC, AV1 and VVC with its rate modes and its HDR option. Every option other than the Original is a converted option. An unavailable option carries a `DownloadChoiceReason`:

| Reason | Options it refuses |
|--------|-------|
| `downloads_disabled` | Every option, while the member's `download.allowed` is false |
| `no_download_slots` | Every converted option, while `download.slots` is 0; the Original stays offered |
| `dolby_vision_profile` | Every converted option of a Dolby Vision profile 5 source when the media worker has no libplacebo device, and its Original on a device that does not decode profile 5 |
| `disc_title` | The Original of a disc title, which is only converted |
| `above_source` | A tier that does not fit inside the source's frame, and the HDR option of an SDR source |
| `device_cannot_decode` | A codec the device does not decode; a frame larger than the device's maximum size; an HDR option unless the device decodes the codec at 10 bits with the source's transfer function and its display shows HDR; an Original that Media's compatibility check refuses |
| `server_cannot_encode` | A codec, bit depth or rate mode that no download encoder the media workers qualified covers; H.264 is never HDR; a frame of a Dolby Vision profile 5 source larger than the libplacebo device converts; every converted option of a DVD title that is not linear, which FFmpeg reads only up to its first jump back |
| `duration_unknown` | The bitrate mode of a source whose probe recorded no duration |
| `user_cap` | A tier above the member's `download.max_quality`; the source's size and the Original count as the reference tier of the source's frame |
| `quality_policy` | A tier the quality policy does not qualify |

VVC is Main 10: a VVC download is 10 bits in SDR as well as HDR, so `DownloadEncoder::outputBitDepth()` forces its bit depth to 10 and the device must list `vvc` in both `videoCodecs` and `tenBitVideoCodecs` for the SDR option; its HDR option also needs the matching PQ or HLG transfer list and an HDR display. `libvvenc` qualifies and encodes with the `qp` quality control and `vbr` bitrate and size controls, using `vvc1` as the sample entry tag. A device's `videoCodecs` and `tenBitVideoCodecs` are both checked at the output bit depth.

The answer also lists the tracks, which carry what a converted download does with them instead of a reason. An audio track is copied when MP4 carries its codec, the device declares that codec, and the device's channel limit, if it sets one, covers the track; any other audio track is converted. A text subtitle track can be carried as a soft track or burned in. An image subtitle track is only burned in, and its `reason` is `image_subtitle`. A selection names subtitle tracks by the key of Catalog's subtitle inventory, `s<stream index>` or the key of a file beside the video, because a file has no stream index.

`DownloadOffer` checks a selection against the choices and answers an `OfferedDownload`: the selection, with the audio tracks that the choices copy written into its `copiedAudioStreams`, and the source. The encode follows that list, so a file holds what the choices promised even if the device declares other codecs later. An average rate or a target size that the audio tracks alone use up is refused with `rate_too_low` (`DownloadSource::leavesRoomForVideo()`).

Media's `OriginalPlayabilityInterface` judges the Original with the compatibility check delivery uses for the original file: the container, the video and the default audio track. The source's Dolby Vision profile comes from the library probe, which reads it from the video stream's configuration record. It is unknown for a video that was probed before the probe read it, and the profile 5 rules then do not apply.

A preset is resolved by `PresetSelection` before the same rules judge it. Its resolution is a ceiling: a tier refused as `above_source` or `user_cap` steps down to the next one, and any other refusal stands. Its audio languages are taken in order, and a title with none of them gets its default track. Its HDR wish is dropped for an SDR source. Its subtitle language takes one track, a plain one before a forced one or one for the hard of hearing, and the default track before its equals; an image track only when the preset burns subtitles in.

## Lifecycle

`RequestDownloadHandler` creates a download in one transaction. It takes the member's request lock, so that a repeated `requestId` finds the first request's download and `download.max_active` is counted once. It checks the selection against the choices and pins the source: its content hash, size and modification time, or for a disc title its hash and catalogued size. An Original starts as `preparing` and waits for a checksum. A conversion starts as `queued`. The download keeps the capabilities that its request declared in `device_capabilities`, for a retry.

| From | To | When |
|------|----|------|
| `queued`, `paused` | `preparing` | A work child claims the download |
| `preparing` | `paused` (`live_playback`, `estimate`) | The media worker takes the slot back |
| `preparing` | `queued` (`slot`) | The media worker stops |
| `preparing` | `queued` (`storage`), or `failed` (`server_storage_full`) | The samples gave the size, and the storage does not admit it |
| `preparing` | `queued` (`storage`) | The encode filled the file system |
| `preparing` | `failed` (`encode_failed`) | Its lease lapsed three times in a row without reaching a later stage: each time its child died |
| `preparing` | `ready` | The file is complete and its checksum is stored |
| `preparing` | `failed` | The preparation failed, with one of the failure reasons |
| `queued` | `failed` (`server_storage_full`) | The reservation alone exceeds the storage limit |
| `ready` | `fetched` | The device confirmed the file's SHA-256 |
| `fetched` | `expired` | The grace period passed |
| `ready` | `released` | Nobody fetched the file in `download.unfetched_days`, or its video was deleted |
| `ready`, `fetched` | `released` | An administrator discarded it, the account was disabled, or the member lost the permission or the video |
| `queued`, `preparing`, `paused` | `cancelled` (reason) | The same, or the member cancelled it |
| `ready`, `fetched` | `cancelled` (`member`) | The member deleted it |
| `failed` | `queued` (`slot`), or `preparing` for an Original | The member retried it |

`queued`, `preparing` and `paused` count as active; `ready` and `fetched` hold a file. Only `failed` can return to work. `RetryDownloadHandler` queues it at the back, and the work continues from what the purge has not yet removed. When the source is no longer the pinned one, the retry creates a new download instead, under the request ID `retry:<public id>`, so that a repeated retry finds it. The new download goes through the choices again with the stored capabilities, the member's quality cap included. A changed source that lacks a chosen track answers `409` with `source_changed`, and so does a download from before the capabilities were stored.

While a download is `preparing`, its `stage` names the step and `progress_percent` the progress of that step:

| Stage | Step |
|-------|------|
| `sampling` | Encodes and scores samples, for a quality level without a measured estimate |
| `audio` | Encodes or copies the audio tracks |
| `video` | Encodes the video chunk by chunk |
| `finishing` | Joins the file and checks it |
| `checksum` | Hashes the file, or the source file of an Original |

`PreparationStage` holds the stages, and `QueueReason`, `PauseReason`, `FailureReason` and `CancellationReason` the reasons. A download that paused, failed or returned to the queue when its worker stopped keeps the stage it stopped in. A retry clears it.

### Storage Admission

A conversion reserves 2.2 times its estimated size: the file, and the chunks it is joined from. The size is computed for a bitrate or a target size, and taken from an estimate of the last 30 days for a quality level. Without one the download reserves nothing, waits for a slot, and measures its samples first.

`StorageAdmission` decides under an advisory lock, taken after the member's request lock and before any row:

1. A reservation larger than the limit fails the download.
2. A download that waits for storage ahead of it makes it wait too, so that smaller ones do not keep taking the room a large one waits for. A download ahead that the file system could not hold even with every other download gone does not count: its reservation is larger than the free space and all files under `downloads/` together. It keeps waiting, because someone may free space on the disk.
3. The file system must hold the reservation beside the reservations of the conversions in work. What the download's own work already wrote counts as held, but at least 1 GiB must be free, also for a reservation of 0, whose samples need room.
4. The reservation must fit under the limit beside the storage in use.

The storage in use is the reservations of the admitted conversions and the bytes of the prepared ones. An Original counts nothing. `StorageRoom` holds the arithmetic. `readmit()` admits waiting downloads in queue order whenever storage may have become free: before a new request, after a cancellation or discard, when a download ends or becomes ready, and in the purge. A download that returned to the queue because its encode filled the disk does not call it, since it would claim itself again while the disk is still full.

## Estimates

`DownloadEstimator` computes the size of an Original, a bitrate and a target size at once. A quality level is measured by the media worker and stored as a `download_estimates` row with a state of its own: `queued`, `running`, `ready`, `failed` or `cancelled`. A result measured in the last 30 days answers without a new measurement, from any member's row, because the cache key names only the source's content hash, the selection, the sampling and the VMAF model. A member has one estimate in work; a new request cancels the others.

`SampleEncoder` encodes one sample for each 150 seconds of the title, at least 32 and at most 48, of about 4 seconds each and in whole GOPs. A title too short for 32 is sampled whole. A few long samples of the same total length miss the size by more, because a title's bitrate changes with its scenes. Their positions are evenly spaced from an offset that the content hash gives, so the same file is sampled in the same places. The estimated video size is the source's own video bytes times the ratio of encoded to source bytes over the samples. That ratio carries the source's changes of bitrate over the whole title, which a plain average of the samples would miss. The audio is predicted from its rates; a copied track's rate comes from its container or, where that states none, from its packets in five stretches of the title (`CopiedAudioRate`). Neither the subtitle tracks nor a burned-in subtitle is part of an estimate. The purge deletes estimates that ended more than 30 days ago.

`VmafScorer` compares every fifth frame of the samples with the source and answers a mean and the fifth percentile. Both pictures reach the model's display height by the same kind of scaling: libplacebo scales in linear light and FFmpeg's `scale` filter does not, and a picture scaled the other way would lose points for that alone. The model follows the device's screen class:

| Model | Screen classes | Assumed viewing distance |
|-------|----------------|--------------------------|
| `vmaf_v1.0.16_5d0h` | `phone`, `tablet` | 5 screen heights |
| `vmaf_v1.0.16_3d0h` | `laptop`, `desktop`, `tv_1080p` | 3 screen heights |
| `vmaf_v1.0.16_1d5h_2160` | `tv_2160p` | 1.5 screen heights |

The models have different scales, so scores compare only within one model. The basis `sdr_approximation` marks an HDR download, whose samples and source were both tone-mapped to SDR before the comparison.

## Encode Pipeline

`OfflineEncodeInterface` is Transcode's contract for the work; `OfflineDownloadEncode` implements it from the classes in `src/Transcode/Infrastructure/FFmpeg/Download/`. The encode is cut into parts, so that a download which gives its slot away continues from its last finished part.

| Class | Role |
|-------|------|
| `ChunkPlanner` | Plans chunks of about 120 seconds that start at keyframes, and of about 30 seconds in the last tenth. It reads packets and decodes nothing, and records how many bytes each chunk takes in the source. A chunk is bounded by time, not by a count of frames, so a title with a variable or telecined rate keeps its length. A chunk may come out with up to a tenth of its frames missing, where the source is damaged; the frames after them keep their time. A DVD title is only cut where it can be entered exactly, at a chapter or an entry point. A disc title of which FFmpeg reads less than nine tenths fails, for a download and for an estimate: FFmpeg's DVD demuxer ends at a title's first jump back and reports no error. |
| `DownloadAudioCommand` | Writes each chosen audio track once over the whole title, because AAC joined across chunks leaves gaps. The tracks in `copiedAudioStreams` are copied, everything else becomes AAC-LC, in 5.1 above two channels. Both start with the video; on a disc title, whose input opens earlier, a copied track is cut there by an output seek. |
| `DownloadSubtitles` | Extracts the chosen subtitles in the download's own child, from the blocks a Matroska source's index lists or in one pass over the source. Playback has its own extraction, which writes all text tracks when the first one is selected. `DownloadCues` moves the text cues to the file's timeline. |
| `BurnInFilters` | Draws one subtitle into the picture: an ASS script with the source's fonts through libass, or an image stream through `overlay`. In an HDR picture, white is drawn at the BT.2408 reference white of 203 cd/m². |
| `DownloadCommandBuilder` | Builds the command of one chunk: its time range, closed GOPs, a pinned codec level, the source's frame times, square pixels and no enlargement. `parameterHash()` digests everything that shapes the chunk. |
| `ChunkManifest` | Keeps `work/chunks.json`: each finished chunk with its frames, bytes, rate, parameter hash and global header. A chunk is written as `.part` and renamed once it is complete. |
| `DownloadRateControl` | Gives each chunk its rate in the bitrate and size modes: from a quarter to twice the average, by what the earlier chunks used and by the square root of the chunk's bitrate in the source, and never above what the codec's highest level allows. Dark scenes and closing credits therefore get less, and the scenes before them more. A size-mode file more than 2% over its target encodes its last chunk again, twice at most, and then fails with `target_exceeded`. A bitrate-mode file more than 5% off its average does the same in either direction, but stands after that. |
| `QualityLevels` | Maps the levels 1 to 5 to each encoder's quality value. The levels are libx264's CRF 29, 26, 23, 20 and 17; every other encoder's values reach a mean VMAF within 1.1 points of libx264's over the calibration titles. `scripts/download-calibration/` holds the tools that measured them. |
| `OfflineMuxer` | Joins chunks and tracks with stream copies into a fast-start MP4 with chapters, tagged `hvc1` or `vvc1` where that applies. It checks each chunk's frames, that all chunks share one global header, the total frames and the end of each audio track, and reads the finished file once through. |

The joined file carries video, audio, `mov_text` subtitle tracks and chapters, with the title's tags and its cover from `DownloadFileMetadata`. The cover is the movie's or the series' poster when this server stores it as JPEG, PNG or WebP; WebP is converted. The tags and the cover are read each time a worker takes the download up, as the member's libraries name the title then.

The adapter answers every foreseen failure as an `OfflineEncodeFailedException` with a reason. `DownloadJobExecutor` ends the download on any other error too, because a child that exits with an error costs the worker its slot and leaves a row that would be claimed again.

### Encoder and Resume

A download pins its encoder when the encode starts. The pin names the encoder and the FFmpeg build. A run that finds another encoder or build discards the whole `work` directory and starts again, because chunks from two encoders do not share a global header. The tone-mapping path is not in the pin but in `DownloadCommandBuilder::parameterHash()`. A resume on another path therefore encodes the video again and keeps the audio; `LibplaceboChainTest` holds this.

A finished chunk is used again when its parameter hash still matches. The join and the checksum are repeated from the start.

### Encoder Qualification

`DownloadEncoderQualification` runs in the media worker after the live encoder is published. It checks `libx264`, `libx265`, `libsvtav1` and `libvvenc`, and the H.264, HEVC and AV1 encoders of a configured hardware accelerator: H.264 at 8 bits, HEVC and AV1 at 8 and 10, VVC at 10.

An encoder qualifies at a bit depth under a rate control when two consecutive one-second chunks share their global header with the file they join into, and that file decodes in software to frames that match the source at 25 dB PSNR or better. In the bitrate modes the second chunk takes twice the first one's rate. A quality control must also follow its value: a second encode 20 steps coarser must be at least a quarter smaller. The controls are `crf` for the software encoders, `qp` for `libvvenc`, `cq` for NVENC, `icq` for Quick Sync and `qvbr` for AMF. VAAPI tries `icq`, `qvbr` and then `cqp` and keeps the first that passes, except on `radeonsi`, where it checks `cqp` alone, the control its levels are calibrated for. The bitrate and size modes use `vbr`. A failed check removes only that rate mode at that bit depth.

Hardware encoders make downloads only when they have been measured: `DownloadEncoder::measured()` names them by driver, today `h264_vaapi` and `av1_vaapi` on Mesa's `radeonsi`. FFmpeg logs the driver when it opens the device, and the driver is part of the cache key. A measured hardware encoder is chosen before the software ones, except for a source that needs a libplacebo device the encoder was not fed from.

The result is cached under `CONVERT_STORAGE_PATH/encoder-qualification` with a key over the FFmpeg build, the test clips and the commands. It reaches the web server in the worker's capability snapshot, which `DownloadChoices` reads. Until it is published every converted option is `server_cannot_encode`.

### Picture Paths

| Source and result | Filter |
|-------------------|--------|
| SDR, or HDR kept as HDR | Scaled in software; HDR is kept at 10 bits |
| HDR10 or HLG to SDR | The software tone map, or libplacebo on a GPU whose driver has been measured |
| Dolby Vision profile 5, to HDR10 or SDR | libplacebo on the worker's device |
| Dolby Vision profile 7 or 8 | Its base layer, as an HDR10, HLG or SDR source |

libplacebo needs a Vulkan device. `LibplaceboDevice` describes one that qualified: it reshaped the FFmpeg image's profile 5 test clip to its reference picture at 40 dB PSNR or better, and its output fed at least one encoder. lavapipe, Mesa's CPU device, converts frames up to 1920x1080, or 1080x1920 upright; a GPU device is used only when `LibplaceboDevice::measured()` names its driver, today Mesa's `radv`. A profile 5 frame without its reshaping metadata would come out in the wrong colors, so `DolbyVisionMetadataCheck` counts the frames that carry it before each chunk or sample is encoded, and a missing one fails the download with `encode_failed`.

## Media Worker

`MediaWorkerRunner` asks `DownloadWorkSource` for work and starts a child process for each item. Estimates come before downloads. Among downloads, one whose worker died comes first, then the paused ones, then the queue.

A download child is admitted when no live video job or disc menu waits, none has waited for 10 seconds, a video slot is free, fewer download children run than `slotLimit()` allows, and the download encoders are qualified. A live job then has two effects:

- **Yield.** A live job without a free slot takes the slot of the download child launched last. The child stops its command and releases the download as `paused` with `live_playback`. An estimate that finds the download limit reached takes a slot from a download in the same way, with the reason `estimate`.
- **Hold.** While a live start waits for its first picture, the runner sends `hold` to the download children that keep their slots, and `release` when the picture is ready or after 10 seconds. The child stops its command with `SIGSTOP` and continues it with `SIGCONT`, and the download stays `preparing`. `ChannelDownloadSlot` ends a hold after 10 seconds by itself, should the runner not answer.

`DownloadJobExecutor` runs in the child. It claims the download under a lease of 30 seconds that it renews every 10, asks for eligibility and compares the source with the pin, and then goes through the stages. A claim of a download whose lease lapsed counts the lapse in `lapsed_leases`, and a later stage ends the count. Between two steps, and while a command runs, `DownloadRun` answers whether to go on: it reads the slot channel, the worker's stop request once a second, and the lease. Download commands run at nice 19, and `DownloadEncodeThreads` gives the download encoders together about half of the CPUs.

An Original needs no slot. A signed message, `ComputeOriginalChecksum`, has an asynchronous handler hash the source file under the same kind of lease. One checksum runs at a time, because one consumer also carries mail and library scans; the end of a checksum queues the next, and the purge does so after a consumer died in one.

## The Member's List

`GET /api/downloads` answers with every download the member has made, newest first. Its `list` parameter asks for a part of them, which `DownloadGroup` names:

| `list` | Downloads |
|--------|-----------|
| `kept` | The server prepares them or keeps their file: `queued`, `preparing`, `paused`, `ready` and `fetched` |
| `undelivered` | They ended without a device having the file, and not because the member wanted it: `failed`, `cancelled` by anyone else, and `released` before a device fetched them |

Expired downloads, those that the member cancelled and those released after a device had fetched them are in neither part. `device` narrows each answer to one device. With `limit` an answer is a page of at most 100, and its `meta.nextCursor`, the public ID of the page's last download, is the `cursor` of the next one. The IDs are UUIDv7, so ordering by them orders by creation, and a download that ends between two reads moves no page. A `cursor` that is not the public ID of one of the member's own downloads answers `422`.

The kept downloads change with every percent of an encode; the undelivered ones do not change until the member retries one. `meta.undelivered` counts them in every answer, so a client that reads only the kept ones knows when to read the others again: that number has changed, or a download has moved between the two parts.

## Transfer

`DownloadTransferController` serves the file at `GET` and `HEAD /api/downloads/{id}/file`. The route takes no `Authorization` header, so that a download manager can fetch it: the URL carries a token instead. `TransferToken` signs `download:<public id>:<transfer generation>:<chain>` with HMAC-SHA256 under `STREAM_URL_HMAC_SECRET`. The chain is the refresh-token chain of the session that read the download. The URL has no expiry time; it ends with the session, with the file, or when the secret is rotated.

`DownloadTransfer` decides each request afresh, in this order:

1. The token matches. An unknown download answers like a wrong token, with `403`.
2. The download is `ready` or `fetched`; otherwise `410`.
3. The session lives and the member may still download the video; otherwise `403`.
4. For an Original, the library file is the pinned one; otherwise `409` with `source_changed`, or `410` when it is gone.

The response supports byte ranges and `If-Range`. Its strong `ETag` is the file's SHA-256, which `Repr-Digest` repeats, so a device resumes only the same file. The device hashes what it stored and sends the result to `POST /api/downloads/{id}/fetched`. That confirmation makes the download `fetched` and starts the grace period; a repeated one changes nothing.

## Purge and Revocation

`DownloadFiles` keeps the files under `CONVERT_STORAGE_PATH/downloads`: `<public id>/file.mp4` and `<public id>/work/` for a download, `estimates/<id>/` for an estimate, `sources/` for the packet indexes that estimates share, and `discarded/` for what is being removed. The streaming cache's sweep leaves the directory alone.

`PurgeDownloadsHandler` runs every 15 minutes and behind `app:download:purge`. It ends the downloads whose grace period or unfetched days have passed, releases the prepared files whose video is gone or whose owner is no longer eligible, removes the directories of ended downloads and settled estimates, removes directories without a row that have not changed for an hour, and admits downloads that wait for storage. A directory goes in two steps, because removing gigabytes takes seconds: under the lock of the download's row it is renamed into `discarded/`, and its files are removed after the commit. What a run leaves there when it breaks off goes at the start of the next one. So does a hidden directory such as `.aB3` beside the downloads or the estimates, which `Filesystem::remove()` leaves when its process is killed.

Losing the right to a video ends the downloads in the transaction that takes the right away. `DownloadLibraryAccessRevocation` answers a changed library assignment and `DownloadSettingChange` a changed `download.allowed`; both call `DownloadRevocation::withdrawIneligible()`, which cancels work and releases files unless the member still reaches the video another way. A library deletion leaves the prepared files to the next purge. The server never reaches files on a device.

## Persistence

Three tables hold the context's rows. Each row belongs to one member, and deleting the member deletes it.

| Table | Aggregate | Repository | Keys beyond the member |
|-------|-----------|------------|------------------------|
| `offline_downloads` | `OfflineDownload` | `OfflineDownloadRepository` | The device, by `(device_public_id, user_id)`, so the device must be the member's own; forgetting the device deletes its downloads. The source video, set to null when the video is deleted, so a prepared file stays for its owner. One download per member and `request_id`. |
| `download_estimates` | `DownloadEstimate` | `DownloadEstimateRepository` | One estimate per member and `cache_key`. |
| `download_presets` | `DownloadPreset` | `DownloadPresetRepository` | The device, as for a download. A name is unique on its device, and a device has one default preset at most. |

`DownloadForeignKeys` declares the foreign keys into Auth's, Session's and Catalog's tables for schema comparison. A `ForeignKeyDeclaration` describes a single-column key, so `DownloadForeignKeys` adds the two composite device keys in its own `postGenerateSchema` listener.

A download's `state` is one of `queued`, `preparing`, `paused`, `ready`, `fetched`, `expired`, `failed`, `cancelled` and `released`; [Lifecycle](#lifecycle) gives the transitions. Its `reason` column holds the code of a queued, paused, failed or cancelled download. The repositories read rows as plain arrays, insert through the unit of work and detach the entity, and make every later change with one DQL update whose predicate is its guard. Those updates take `updated_at` and a lease's expiry from the database clock.

A work child prepares a download under a lease: a holder name, an expiry and the download's `generation`. `claim()` takes a queued or paused download, or a preparing one whose lease has lapsed, and raises its `generation` by one. `renew()` and `recordProgress()` change the row only while it is preparing under the holder's generation, so a holder whose download was claimed again writes nothing. `save()` writes the state, stage and reason only while the row still has the generation the aggregate was read at.

## Account Departure

`DownloadAccountDeparture` takes part in a member's deletion and disable as an `AccountDepartureParticipantInterface`. It runs after Auth has locked the user's row `FOR NO KEY UPDATE`. It locks the member's downloads, then their estimates, `FOR UPDATE` in ID order. On a disable it cancels the downloads and estimates still in work with the reason `account_departed`, and releases ready and fetched downloads. A deletion calls it twice: in its first transaction it does nothing, and in the last it takes the locks and leaves the rows to the foreign key cascade.

The locks come before the `DELETE` of the user row, because the cascade deletes that row before the rows that refer to it. A writer can hold a download row and then need `FOR KEY SHARE` on the user's row in two ways: it inserts a row that refers to the member, or it updates the download row a second time in its transaction, and PostgreSQL checks the foreign keys of a row that its own transaction changed even when the key columns stay the same. Without the early locks, the deletion would wait on the writer's download row while the writer waited on the deleted user row: a deadlock. With them, the deletion waits for the writer while it holds the user's row only `FOR NO KEY UPDATE`, which `FOR KEY SHARE` does not conflict with. A writer that holds both a download and an estimate locks the download first. Presets have no work writer, so the cascade deletes them without locks of their own. `DownloadAccountDeletionLockTest` runs a deletion and a work child in both orders.

Forgetting a device cascades into its downloads with no early locks. A writer that updates a download row a second time in one transaction takes `FOR KEY SHARE` on the device row, which the device's `DELETE` holds while its cascade waits on the download row. Download writers therefore update a download row at most once per transaction.

## Live Updates

The `downloads` family captures the member-scoped rows of `offline_downloads` on `state`, `stage`, `reason`, `progress_percent` and `file_bytes`, and of `download_estimates` on `state`, `reason` and `progress_percent`. A lease renewal or another excluded column writes no hint, and the desktop downloads view refreshes from the family. `download_presets` stays excluded: only the member's own requests change it, and the download dialog reads the presets when it opens.

## Desktop Client

The native client fetches, checks and plays the files. It keeps its own list of transfers, separate from the server's downloads, resumes a partial file with `Range` and `If-Range`, and renames it from `.part` only after its SHA-256 matches. It stores the positions watched offline and reports them later through `POST /api/activity/videos/{publicId}/progress`.

`DownloadList` joins three sources into the rows of the downloads page: the kept downloads, which it reads whole after each live event, the undelivered ones, which it reads in pages of 50 while the page is open, and the files on the device. A download that is in more than one of them has one row. The server's list stops describing a file when its grace period ends, so the client stores the choice of quality, the quality score and the time of the request with the file.

The rules are in `packages/baander-client-core/src/downloads/`, where a later client can share them. `ui/qt/src/desktop/desktop_downloads.cpp` connects them to Qt, and the screens are in `ui/qt/qml/desktop/screens/downloads/`.

The web client has download pages too, in `ui/web/src/features/downloads/`. They show nothing in a browser, because they need functions that only a desktop shell around the page provides, and no current app is such a shell.

## Testing

| Area | Tests |
|------|-------|
| Rules, lifecycle, storage admission | `tests/Unit/Download/` |
| API, permissions, transfer, purge, presets | `tests/Functional/Download/` |
| Slots against live playback | `tests/Unit/Transcode/Infrastructure/Worker/MediaWorkerRunnerDownloadTest.php`, `ChannelDownloadSlotTest.php` beside it, and `tests/Integration/DownloadYieldTest.php` |
| Encode pipeline | `tests/Unit/Transcode/Infrastructure/FFmpeg/Download/`. The tests named `*MediaTest` run FFmpeg and check the files it writes. |
| Encoder qualification | `tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadEncoderQualificationMediaTest.php` |
| Account deletion against a work child | `tests/Integration/DownloadAccountDeletionLockTest.php` |
| Web download pages | `ui/web/src/features/downloads/__tests__/` |
| Native client | `packages/baander-client-core/tests/downloads/`, `ui/qt/tests/downloads/` and `ui/qt/tests/desktop/tst_desktop_downloads.cpp` |

[Backend runners](../testing/backend-runners.md) shows how to run one path. For example, in the CI test image:

```bash
php scripts/test.php run unit tests/Unit/Download/
```

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Auth | `DownloadPermission` reads whether the account is enabled through `CurrentUserAuthorityReader` and whether it is a guest account through `GuestAccountsInterface`; `TransferUrls` and `DownloadTransfer` read sign-in sessions through `SignInSessionsInterface`; `AdminDownloadListing` reads member names through `PeopleDirectoryInterface` |
| Depends on | Media | `DownloadEligibility` checks the member's own access to the video through `PlaybackMediaAccessInterface`; `DownloadChoices` reads the member's library scope through `MediaReadScopeProviderInterface` and judges the Original through `OriginalPlayabilityInterface` |
| Depends on | Catalog | `DownloadChoices` reads the stored probe through `VideoPortInterface::getSourceMetadata()` and the subtitle tracks through `VideoSubtitleInventoryPort`; `DownloadTransfer` and `AdminDownloadListing` read titles through `VideoTitleReadInterface` |
| Depends on | Session | `RequestDownloadHandler` and `DownloadPresets` check that the device is the member's own through `DeviceOwnershipInterface` |
| Depends on | QoL | `DownloadChoices` reads the qualified tiers through `AllowedQualityTiersPortInterface` |
| Depends on | UserPreference | `DownloadPermission` reads `download.allowed` and `DownloadChoices` reads `download.max_quality`, both through `UserSettingsContractInterface` |
| Depends on | Transcode | `DownloadSettingDefinitions` takes the ladder's tier names for `download.max_quality` from `RequestedQuality::TIERS`; `DownloadChoices` reads the media workers' download encoders through `OfflineEncodeInterface`, and the work child encodes, measures and joins through it |
| Depended on by | Transcode | `MediaWorkerRunner` takes and runs download work through `DownloadWorkSourceInterface` |
| Depended on by | Reading | `IssueDownloadPermission` asks through `DownloadPermissionInterface` whether a member may save an issue's file |
| Depended on by | Books | `BookDownloadPermission` asks the same for the EPUB file of a book |
| Depends on | Shared | `DownloadSettingDefinitions` implements `SettingDefinitionProviderInterface`; `DownloadChoices` reads `download.slots` through `SystemSettingsPortInterface`; `DownloadAccountDeparture` implements `AccountDepartureParticipantInterface`, which Auth's delete and disable handlers call; `DownloadLibraryAccessRevocation` and `DownloadSettingChange` implement `LibraryAccessRevocationParticipantInterface` and `UserSettingChangeParticipantInterface` |
| References | Auth, Session, Catalog | Foreign keys from the download tables to `users`, `devices` and `videos` |

`deptrac.yaml` gives the contract through which the media worker takes download work a layer of its own, `Download Work Source Contract`: `DownloadWorkSourceInterface`, `DownloadSlotInterface`, `DownloadWorkItem` and `DownloadYieldReason`. Transcode Infrastructure may use that layer and nothing else of the context. `DownloadPermissionInterface` has the layer `Download Permission Contract`, which Reading and Books Infrastructure may use.
