---
title: Offline Downloads with Quality Control - Plan
type: feat
date: 2026-12-16
topic: offline-downloads
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Offline Downloads with Quality Control - Plan

## Goal Capsule

- **Objective:** a Baander member can take a movie, an episode or a disc title offline on their desktop at the resolution, codec and quality their screen and storage call for, and knows the file's size and quality before the encode runs, without making anyone who is watching live wait.
- **Product authority:** the owner, through the decisions of 2026-12-16 recorded under Key Decisions. This plan covers downloads with quality control only; automatic sync of next-up episodes, offline music, outcome-first selection and the native apps are not active scope (see How This Work Fits Together).
- **Open blockers:** none.
- **Owner decisions:** the owner settled eleven questions on 2026-12-16 (Owner Decisions). Ten follow the planner's recommendation. Decision 10 does not: libplacebo with Vulkan joins the FFmpeg image (KTD21, U22). Open Questions holds two questions that decision raised, about converting profile 5 and scoring HDR output on lavapipe; the units assume their recommended options, and only U5, U10, U20 and U22 depend on them.
- **Means:** a new Download context owns the offline download, its API, its storage and its lifecycle (KTD1, KTD2). Download work is a media job kind that takes only free video slots and that the media worker takes back for live playback (KTD3). A download-only FFmpeg pipeline encodes audio once and video in restartable closed-GOP chunks, then joins them into one MP4 (KTD4 to KTD10). Quality-level estimates come from sample encodes scored with VMAF (KTD9). libplacebo on a Vulkan device converts Dolby Vision profile 5 and tone-maps on a measured GPU (KTD21). A revocable per-download capability authorizes the transfer (KTD12). On the desktop, the main process stores, verifies and serves the files, and the renderer plays them offline (KTD16 to KTD19).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. An Owner Decision governs the unit text it names. A unit overrides neither.
- **Stop conditions:**
  - A U20 measurement shows that a rate mode misses its success criterion on an encoder family after calibration: the estimate is more than 15% off, a target-size file is more than 2% over, or an average rate is more than 5% off. The choices keep that encoder and mode hidden, and the lead asks the owner whether to drop the combination or relax the criterion.
  - Taking a slot back from a download takes more than 2 s at the 95th percentile, from the live pending row to the live claim. Or time to first picture with a download on the last slot differs from the free-slot path by more than the variation between repeated runs. Either way, U11 does not land download creation, and the lead brings the measurement to the owner.
  - A change would remove or narrow a capability, or change a documented API answer, the OAuth scope set or live playback negotiation: record it under Open Questions and skip the change.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - While batch seven runs, any edit under `src/Auth` beyond the `ScopeRouteMap` route lines: stop and ask the lead.
  - Batch eight has not landed its removal of the per-segment encoder path or its record of media worker slots: U2, U7 and U8 wait. Nothing builds on `SegmentEncoder::encodeInit` or `encodeSegment`, on `FFmpegAdapter`'s init and segment methods, on `FMP4SegmentWriter` or on `resolveInitSegmentPath`.
  - Tests use generated fixtures or openly licensed test sequences. Media libraries and disc backups are the user's data: mount them read-only. `ui/rn` and Essentia stay untouched. VLC and libVLC stay out of every image.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, whose message carries the unit's checks and their results, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow). U1's FFmpeg image is published by `.github/workflows/ffmpeg.yaml` before the pin moves.
- **Who finishes:** `ce-work` implements and verifies. `ce-simplify-code` runs when each group is done. `ce-code-review` runs over the feature before it is declared complete, and its justified findings are applied. The lead lands each unit, owns the shared hot spots, and runs U20's measurements and U21.

---

## Product Contract

Product Contract preservation: unchanged from the brainstorm of 2026-12-16, except that planning corrected or completed five entries under Dependencies / Assumptions and replaced the Deferred to Planning list with the decisions that resolve it.

### Summary

The server prepares downloads of movies, episodes and disc titles as single plain media files, and the desktop app is the first client that requests, stores and plays them offline. A person chooses resolution, codec and one rate mode, sees the size and quality before starting, and saves the choice as a preset for the device. Download encodes use only video slots that live playback leaves free.

### Problem Frame

Baander has no download, offline or device-sync feature in the server, the web app or the desktop app, so nothing in the library can be watched without a connection to the server.

The download tools people know from other media servers offer a few coarse presets that tie resolution to bitrate. On a sharp screen, such as a tablet's, compression artefacts show more than a lower resolution does: a person would rather have a clean 1080p encode than a starved 2160p one of the same size, and a preset ladder cannot express that choice. Baander's own streaming ladder has the same coupling: each tier fixes one resolution and one bitrate (1080p is always 5 Mbps), whatever the codec or the title's complexity.

Downloads also compete for the resource that bounds all media work, the video slots. A long, high-quality encode that holds a slot could make someone pressing play wait, which the product's playback targets do not allow.

### Actors

- A1. Member: a person with library access who downloads titles to their device and watches them offline.
- A2. Administrator: grants or revokes the download permission, sets per-user caps, the download slot limit and the download storage limit.
- A3. Desktop app: lists choices, shows estimates, stores finished files, plays them offline and reports offline progress.
- A4. Server: prepares estimates and download files on video slots, keeps finished files until they are fetched, and records progress.
- A5. Live viewer: anyone starting playback while download encodes run; their start takes priority.

### Key Decisions

- **Downloads are single plain media files that any player opens.** Own-your-library and no-DRM principles in `STRATEGY.md`. Governs R11, R21. (session-settled: user-directed — chosen over an app-private store and over a plain file under an app-managed library: the person keeps a file they can take anywhere)
- **Full quality control with per-device presets.** The complaint is the lost control; presets make the full control a one-action choice after the first setup. Governs R2, R9. (session-settled: user-directed — chosen over resolution plus a quality level only, and over resolution plus a bitrate list)
- **A measured preview for the quality-level mode.** Only measurement gives a real size for a constant-quality encode; the same samples yield a perceptual score. Governs R7. (session-settled: user-directed — chosen over an estimate computed from the rate alone, and over outcome-first selection, which stays a follow-up)
- **Downloads queue behind live playback.** Live playback must never wait for a download. Governs R10, R12. (session-settled: user-directed — chosen over equal footing with playback starts and over dedicated download slots)
- **Video only, disc titles included.** Offline music has a different quality model and sync unit and gets its own brainstorm. Governs R1, R3. (session-settled: user-directed — chosen over video and music together, and over excluding disc titles)
- **A per-user download permission, on by default.** Governs R17, R18. (session-settled: user-directed — chosen over off-by-default and over no separate permission)
- **Revocation stops new downloads only.** Files on devices are plain files the server cannot reach. Governs R20. (session-settled: user-directed — chosen over the app deleting its downloads when told and over expiring downloads)
- **The desktop app is the first client, on an API the native apps will use.** Governs R24. (session-settled: user-directed — chosen over the web app, over both clients at once, and over a server-only first step)
- **HDR is kept where the codec and the device support it.** The motivating case is an HDR tablet screen; encodes tone-map every HDR source to SDR today. Governs R5. (session-settled: user-approved — proposed in the scoping synthesis with its cost named, the largest addition beyond the download pipeline; the owner confirmed)
- **Offline progress syncs back, and the most recent viewing wins.** Keeps resume and Up Next right after offline viewing. Governs R22. (session-settled: user-approved — proposed in the scoping synthesis; the owner confirmed)

### Requirements

**Choosing a download**

- R1. A member can download a movie, an episode or a disc backup's title from the desktop app.
- R2. The person chooses a resolution (a quality ladder height up to the source's, or the source's own size), a video codec that the server encodes and the device decodes, and exactly one rate mode: quality level, average bitrate or target file size.
- R3. An Original choice downloads the untouched source file when the device can play it; a disc title is never offered as its disc image, only converted.
- R4. The person chooses which audio and subtitle tracks the file carries; an audio track the device cannot play is converted, and an image subtitle is burned in only when the person asks for it.
- R5. An HDR source stays HDR in the download when the chosen codec and the device support HDR; otherwise the encode tone-maps it to SDR.
- R6. Chapters, artwork and the title's metadata (title, year, series, season and episode number) travel inside the file.
- R7. Before the download starts, the person sees its estimated size: computed from the rate in the bitrate and target-size modes, and in the quality-level mode measured from sample encodes spread across the title, together with a perceptual quality score of those samples.
- R8. The dialog does not offer a choice the item cannot get, such as a resolution above the source, a codec the server cannot encode, or a tier the quality policy refuses, and it says why the choice is missing.
- R9. A person saves the current choices as a named preset for this device, marks one preset as the device's default, and starts a download from a preset in one action.

**Preparation and capacity**

- R10. Download encodes and sample encodes run only on video slots that no live playback needs, at most an administrator-set number at once (default 1).
- R11. The server prepares each download as one plain media file that common players open without Baander.
- R12. When a live playback start finds no free video slot and a download encode holds one, the start takes that slot; the download pauses and later resumes from where it stopped.
- R13. The device shows each download's state: queued with its position, preparing with progress, paused for live playback, transferring, done, or failed with a reason.
- R14. A finished file stays on the server until the device has fetched it and a grace period has passed, within an administrator-set download storage limit that is separate from the streaming cache budget.
- R15. When the download storage limit is reached, new downloads wait; the server does not evict a finished file that its device has not fetched.
- R16. A transfer interrupted by a lost connection resumes without starting over.

**Permission and access**

- R17. A per-user download permission, on for new members, decides who may start downloads; guest accounts and party joiners never download.
- R18. An administrator can cap a user's download resolution and the number of downloads they have queued or preparing at once.
- R19. Starting a download requires the same library access as playing the item.
- R20. Revoking a user's download permission or library access stops their new downloads and cancels their queued and preparing ones; files already on their devices stay, and the administrator screen says so.

**Offline playback**

- R21. The desktop app plays its downloads with no connection to the server, with the chosen audio and subtitle tracks and the chapters.
- R22. Progress and watched state from offline viewing reach the server when the app reconnects; when the server holds progress for the same item, the more recent viewing wins.
- R23. The app lists the device's downloads with their sizes, the total and the free disk space, and lets the person delete a download.

**Client contract**

- R24. Every step the desktop app takes (listing choices, estimating, starting, monitoring, transferring and reporting offline progress) goes through a documented public API that the planned native apps can use unchanged.

### Key Flows

- F1. First download with a quality level
  - **Trigger:** a member opens Download on a movie in the desktop app.
  - **Actors:** A1, A3, A4
  - **Steps:** the app shows the choices the movie and device allow; the member picks 1080p, HEVC and a quality level; the server runs sample encodes on a free download slot and returns a size estimate with a perceptual score; the member saves the choices as a preset and starts the download; the server queues it, encodes it, and the app fetches the finished file.
  - **Outcome:** the movie plays offline in the app and opens in another player.
  - **Covered by:** R2, R7, R9, R10, R11, R13, R21
- F2. A live start takes a download's slot
  - **Trigger:** every video slot is busy and one runs a download encode when a viewer presses play.
  - **Actors:** A5, A4, A3
  - **Steps:** the playback start takes the download's slot; the download shows as paused for live playback; when a slot frees, the download resumes from where it stopped.
  - **Outcome:** the viewer does not wait, and the download finishes without restarting.
  - **Covered by:** R10, R12, R13
- F3. Offline viewing comes back
  - **Trigger:** the app reconnects after the member watched downloads offline.
  - **Actors:** A1, A3, A4
  - **Steps:** the app reports each offline viewing's progress and watched state; the server keeps the more recent of its own record and the reported one.
  - **Outcome:** resume points and Up Next reflect the offline viewing.
  - **Covered by:** R22

### Acceptance Examples

- AE1. **Covers R2, R5, R7.** Given a 2160p HDR source and a device that decodes HEVC and shows HDR, when the member picks 1080p, HEVC and a quality level, then the dialog shows a measured size and a perceptual score, and the finished file is 1080p HEVC with HDR kept.
- AE2. **Covers R5.** Given the same source and a device that cannot show HDR, when the member downloads it at 1080p, then the file is tone-mapped to SDR.
- AE3. **Covers R2, R8.** Given a device that does not decode AV1, when the member opens Download, then AV1 is not offered and the dialog says the device cannot play it.
- AE4. **Covers R3.** Given a DVD backup, when the member opens Download on its main title, then Original is not offered and the title downloads as a converted file.
- AE5. **Covers R12, R13.** Given a running download encode on the last free video slot, when a viewer starts playback, then playback starts without waiting, the download shows as paused for live playback, and it later completes as one valid file.
- AE6. **Covers R15.** Given a full download storage limit and finished files that their devices have not fetched, when a member starts a new download, then it waits as queued and no unfetched file is removed.
- AE7. **Covers R22.** Given a member who watched an episode to 40:00 offline on Saturday and to 12:00 online on another device on Sunday, when the app reconnects on Monday, then the resume point stays 12:00.
- AE8. **Covers R20.** Given a member with two queued downloads and three finished files on their laptop, when an administrator revokes their download permission, then both queued downloads are cancelled, the three files stay on the laptop, and the member cannot start a new download.

### Success Criteria

- In the quality-level mode, the estimate falls within 15% of the finished file's size across a test set of titles that mixes animation, film grain, dark scenes and sports.
- In the target-size mode, no finished file exceeds its target by more than 2%; in the average-bitrate mode, the file's average rate is within 5% of the chosen rate.
- With download encodes running, the time from pressing play to the first picture is the same as without them, within the variation of repeated runs.
- A finished file opens with its chosen audio and subtitle tracks and its chapters in the operating system's own player and in one other common player.

### Scope Boundaries

**Deferred for later**

- Automatic downloads of the next unwatched episodes of a series; it builds on this plan's pipeline and device presets.
- Offline music: albums and playlists in a chosen audio format and bitrate.
- Outcome-first selection, where the person states a screen and a size budget and the server picks resolution, codec and rate by measurement.
- Downloads in the web app.
- H.266: the codec list in R2 grows when Baander's H.266 encoder lands.
- The native iOS and Android apps themselves; this plan gives them the API (R24).

**Outside this product's identity**

- DRM, download licences or leases, and remote deletion of files on a device.

<!-- ce-section: work-relationships -->
### How This Work Fits Together

This plan covers offline downloads with quality control. The areas below are the current understanding of the work around it, not a committed roadmap.

- Automatic sync of next-up episodes: depends on this plan's download pipeline, device presets and offline progress sync. Still to decide: the per-series rules, the device storage budget and what happens to watched episodes.
- Offline music: shares the download pipeline, the transfer and the offline progress sync. Still to decide: its quality model (the audio ladder) and its sync unit (album, playlist).
- Native iOS and Android apps: depend on the public API (R24).
- Outcome-first selection: depends on the sample encodes and perceptual scores (R7).
- H.266 encoding: can proceed independently; when it lands it extends R2's codec list.

### Dependencies / Assumptions

- The ffmpeg build links libvmaf 3.0.0 (`docker/ffmpeg/Dockerfile:150-158`, `--enable-libvmaf` at `:287`), but no VMAF model loads in the pinned images. `vmaf_v0.6.1`, `vmaf_4k_v0.6.1`, `vmaf_v0.6.1neg` and `vmaf_b_v0.6.3` each fail with "no such built-in model", and the release worker image holds no model file. The capability gate does not check libvmaf (`docker/ffmpeg/expected-capabilities.txt`). R7's perceptual score therefore needs U1. (Corrected during planning; the brainstorm read the build flag as a working filter.)
- Encodes tone-map every HDR source to SDR with Hable today (`src/Transcode/Domain/Service/VideoProcessingRules.php:201-213`, called from `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php:81-83`), and no encode writes HDR metadata. The software encoders and the NVENC ones write 8-bit `yuv420p`; the VAAPI, VideoToolbox and QSV lines set no pixel format.
- Roadmap batch eight removes `SegmentEncoder::encodeInit` and `encodeSegment`. The tone-mapping call survives it. It sits in `SegmentEncoder::buildVideoFilters`, which feeds the live command (`src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php:378`) and the streaming presentation identity (`src/Transcode/Infrastructure/FFmpeg/EncodePresentationIdentity.php:51`). (Corrected during planning; the brainstorm left its place after batch eight unverified.)
- The server's video codecs today are H.264, HEVC and AV1; there is no H.266 encoder yet. The quality ladder has one bitrate per tier regardless of codec (`src/Transcode/Domain/ValueObject/QualityTier.php:107-116`), and the H.266 plan adds a per-codec bitrate factor (`ROADMAP.md`, Playback and transcoding).
- A DVD title is always encoded, never copied (`src/Transcode/Application/Service/CopyPresentationService.php:50-51`), and `/api/stream/video` refuses disc titles (`src/Media/Interface/Controller/OriginalMediaController.php:115-117`).
- User-scope settings already serve as per-user permissions. "May host parties" (`party.may_host`) is a user-scope boolean, on by default, that only a super admin edits (`src/Party/Application/Settings/PartySettingDefinitions.php:82-90`). It is enforced with a guest refusal (`src/Party/Application/Service/HostingEligibility.php`). The download permission and caps follow it. Guest accounts exist (`src/Auth/Domain/Model/UserState.php:42`). (Corrected during planning; the brainstorm found no per-user store beyond roles and library access.)
- Viewing progress is recorded through `POST /api/activity/videos/{publicId}/progress` (`src/Activity/Interface/Controller/WatchedController.php:76`). The more recent observation already wins there: `ResumePositionRepository` updates a position only for a newer `reportedAt` (`src/Activity/Infrastructure/Doctrine/Repository/ResumePositionRepository.php:37-59`). Up Next reads `series_viewing_progress`, which advances with `GREATEST` (`src/Activity/Infrastructure/Doctrine/SeriesViewingProgress.php:23-33`). (Traced during planning.)
- Assumption: the desktop app can report which video codecs and HDR formats its platform decodes, so R2, R3 and R5 can filter by device. Planning found that Electron's `navigator.mediaCapabilities.decodingInfo` reports them. The desktop app's `--disable-gpu` switch (`ui/electron/src/main/flags.ts`) makes HEVC undecodable (Owner Decision 7).

### Outstanding Questions

**Resolve Before Planning**

- None.

**Deferred to Planning** (each item is resolved by the decisions named)

- The container, and how the desktop app plays MKV and image subtitles offline: MP4 only, with text subtitles as `mov_text` (KTD10). The desktop player reads its tracks and chapters from the app's manifest (KTD17, KTD18). Image subtitles follow Owner Decision 6.
- How an encode resumes after a pause, and how the target-size mode meets its size: audio once, then video in restartable closed-GOP chunks (KTD4), with a budget loop across the chunks (KTD8).
- How many samples of what length give R7's estimate, and which perceptual model matches the screen: 6 to 12 samples of 20 s, a ratio estimator, and VMAF v1 models chosen by screen class (KTD9).
- How a device declares its decode capabilities: in each choices, estimate and create request, as a download capability object modelled on `DeliveryDestination`. Live delivery's request and negotiation stay unchanged (KTD14, KTD19).
- How the transfer is authenticated and resumed: a per-download capability token, checked against the stored row on every request, with a strong ETag, Last-Modified and `Range` (KTD12).
- The default grace period and storage limit: 24 hours after the device confirms its fetch, and 100 GB (KTD11).
- Where HDR passthrough and tone mapping live after batch eight: tone mapping for streaming stays in `SegmentEncoder::buildVideoFilters`. Downloads get their own command builder, which shares only the input clauses (KTD5, KTD6).

### Sources / Research

- `STRATEGY.md`: product principles 4 (own your library, no DRM) and 5 (progressive disclosure); Track 4 (devices first, native apps planned).
- `CONCEPTS.md`: Media job slot, Transcode session share, Source quality, Manual video quality.
- `src/Media/Interface/Controller/OriginalMediaController.php:99-117, :302-313`: the original-file route an Original download can build on.
- `src/Transcode/Domain/Service/VideoProcessingRules.php:57-117`: the encoder table (libx264, libx265, NVENC, VAAPI, VideoToolbox, QSV, libsvtav1).
- `src/Transcode/Application/Settings/TranscodeSettingDefinitions.php:17`: `transcode.sessions_per_user`.
- `src/Transcode/Interface/Controller/StreamSigningController.php:40, :144`: playback signing and its library access check.
- `docs-book/part-1-operator-guide/media/video-transcoding.md`: how the quality menu filters tiers by source, policy and encoder.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A new Download context owns the offline download; Transcode owns every FFmpeg command and the media worker.**
  - `src/Download` has the usual four layers. It owns three tables: `offline_downloads`, `download_presets` and `download_estimates`. It also owns the API, the settings, the storage directory, the transfer route and the lifecycle.
  - Transcode publishes `App\Transcode\Application\Port\OfflineEncodeInterface`, which covers download encoder qualification, the chunk plan, audio, chunk and sample encodes, scoring, and the join and mux. Its implementation lives under `src/Transcode/Infrastructure/FFmpeg/Download/`.
  - Download publishes `App\Download\Application\Port\DownloadWorkSourceInterface`. The media worker runner asks it for the next claimable work item, the running count and the effective slot limit. The download job child runs Download's executor through the same contract.
  - The two contracts depend on each other, as Media and Transcode already do. `deptrac.yaml` gets a layer per contract, and nothing else crosses the boundary.
  - Rejected: download rows as `transcode_jobs` or `transcode_sessions`. Silent sessions end after 2 minutes (`TranscodeSessionShare.php:45`), stale ones after 24 hours, and orphan cleanup removes jobs with no references. Download rows would also fall under the `transcode_%` deletion lock order.
- KTD2. **One server state machine, with stable reason codes.**
  - States are `queued`, `preparing`, `paused`, `ready`, `fetched`, `expired`, `failed`, `cancelled` and `released`.
  - `preparing` carries a stage: `sampling`, `audio`, `video`, `finishing` or `checksum`, and its progress in whole percent. `sampling` runs only for a quality-level download that has no cached estimate for its selection (KTD11).
  - `queued` carries a wait reason (`slot` or `storage`) and a position in the global queue, computed at read time. Other members' rows are never shown.
  - `paused` carries `live_playback`, or `estimate` under Owner Decision 4.
  - `failed` and `cancelled` carry stable codes. Failure codes are `source_unavailable`, `source_changed`, `encoder_unavailable`, `server_storage_full`, `encode_failed`, `run_time_exceeded` and `target_exceeded`. Cancellation codes are `member`, `permission_revoked`, `access_revoked`, `account_departed` and `admin`. Forgetting a device needs no code: its foreign key cascade deletes the device's rows (U4).
  - `released` means a ready or fetched row whose owner can no longer fetch it (Owner Decision 3).
  - The device-side states of R13 map from these: "transferring" is `ready` with a local transfer running, and "done" is `fetched` or a verified local file. The API reference documents the mapping, so native apps read it the same way.
  - An Original download has no slot stage. It goes from `preparing` (stage `checksum`) to `ready`.
  - Retry re-queues the same row when its pinned identity still matches (KTD7). Otherwise retry creates a new row.
- KTD3. **The media worker admits downloads after live work and takes their slots back; the web side treats a download's slot as free.**
  - A new media job kind, `download`, runs on a video slot. It joins `['video','audio','disc-menu']` in `bin/worker-media-job.php:62`, and `MediaWorkerRunner::slotKind('download')` answers `video`, as `disc-menu` does (`MediaWorkerRunner.php:397-401`). Estimate runs and encode runs are both download work items.
  - The runner admits a download item only when all three hold:
    - no live video or disc-menu admission is pending;
    - a video slot is free;
    - fewer download children run than `min(download.slots, number of video slots)`.

    Paused rows come ahead of queued rows, each in creation order, through a partial index under `FOR UPDATE SKIP LOCKED`. A row is admitted again only after no live work has been pending for 10 s, so a busy server does not pause and resume the same download every few seconds. U20 confirms the 10 s.
  - While download children run, the runner checks for pending live work every 250 ms. When a pending live row may take a slot and none is free, the runner sends `yield` to one download child per such row on its slot channel. This reuses the disc-menu socket-pair channel (`ChannelDiscMenuSlot`). The child serves its slot channel during every step: sampling, audio, each chunk, the join, and the SHA-256, which it hashes in pieces. On `yield`, it asks the native daemon to kill its running command and waits until the daemon reports that attempt exited. It then keeps its closed chunks, moves its row to `paused` under its lease generation, releases the claim and exits 0. A yield during sampling, audio or finishing restarts that step on resume.
  - The runner never kills a yielding child. Killing the PHP child leaves its FFmpeg running in the daemon, and the daemon poisons itself, refusing all media work, when the slot's next client generation connects while the old one still owns a running command (`NativeExecutionDaemon.php:206-211`). A child that exits non-zero or by a signal still makes the runner demand deployment containment (`MediaWorkerRunner.php:403-430`). U8 measures the whole path against the 5 s admission window (`TranscodeRuntimeState.php:48`).
  - Every pending live row may take a download's slot: each tier of a start, Auto's extra tiers included (`AuthorizedPlayback.php:334`), a party start and a disc menu. The web side counts a download-held slot as free and asks for tiers accordingly, and `TranscodeStartupWait::await` refuses the whole start when any one tier misses the deadline. At the default `download.slots` of 1, one play still pauses at most one download.
  - The web side's slot count (`TranscodeSessionShareStore::occupiedVideoSlots`, `TranscodeSessionShare::everyVideoSlotOccupied`) counts a download-held slot as free. A start therefore never ends another member's silent session (`TranscodeSessionShare.php:248-305`) while a download holds a slot. This reads batch eight's record of media worker slots, which must carry the holder's kind. If that record lacks the kind, U8 adds it.
  - Download commands run at niceness 19, and live commands keep 10 (`NativeExecutionDaemon.php:15`). The daemon takes the niceness from a per-command field that only the download child sets. This is Baander's own process priority, not a container limit.
  - A download that filters through libplacebo still holds one video slot, on a GPU or on lavapipe, and yields the same way: its FFmpeg command ends, and the Vulkan context ends with that process (KTD21). No GPU or Vulkan budget is added beside the slot count.
  - Rejected:
    - Preempting on the web side alone needs an exact database slot count, and the runner would still re-admit the download in the same step.
    - SIGSTOP keeps the child's pooled connections and NVENC sessions, and does not survive a restart.
    - A park mode changes `MediaSlotBounds` and the pooler arithmetic.
- KTD4. **Audio once, then video in restartable closed-GOP chunks, joined by stream copy.**
  - At claim, the child builds a chunk plan from the source's keyframe index. It probes keyframes only, without decoding. Disc titles snap to chapter starts and entry points from the disc reader.
  - Chunks are about 120 s of source. The last 10% of the title uses chunks of about 30 s, so the budget loop can correct finely (KTD8). U20 tunes both lengths per encoder family and tone-mapping path (KTD21), with preemption loss in mind.
  - Each chosen audio track is encoded once over the whole title, before any video, and its bytes are measured. Joining AAC across chunks leaves gaps at the seams.
  - Each video chunk is a zero-based MP4, seeked with `-ss` before `-i` and bounded with `-frames:v`. It is written to a temporary name and renamed when FFmpeg exits 0.
  - A preempted chunk starts again from its own start. Closed chunks are kept.
  - The work directory holds a chunk manifest with one record per chunk: index, start time, frame count, bytes, encoder parameter hash and extradata hash. A resume rebuilds the remaining budget from it, with no other state.
  - Encoders pin profile, level and tier. x265 gets `open-gop=0`, and SVT-AV1 its closed-GOP default. Hardware encoders force IDR frames. Every encode sets `-dolbyvision 0`.
  - Before the join, the child checks each chunk's frame count and that every chunk's extradata hash matches.
  - The join uses the concat demuxer with `-c copy`, plus the audio files, subtitles, chapters, metadata and cover art (KTD10). It applies `-tag:v hvc1` for HEVC and `-movflags +faststart`.
  - After the join, the child checks the total frame count, that video and audio durations agree, and a packet-level probe of the output. The output is then renamed to its final name.
  - The SHA-256 is a recorded one-shot step under the lease fence. A retry of finishing does not compute it twice (`docs/solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md`).
  - Every chunk command stays far below the daemon's 86,400 s limit (`NativeExecutionDaemon.php:327`). A command that reaches it fails the download with `run_time_exceeded`. Progress comes from closed chunks, never from `-progress pipe:1`: more than 1 MiB on stdout kills a command (`NativeExecutionProtocol.php:15`).
  - Rejected:
    - DASH segments from the streaming muxer: AAC priming repeats at each run's join, and the tier-bound rate control comes with them.
    - One long process suspended with SIGSTOP (KTD3).
    - Fragment salvage after a kill: it would move chunk boundaries under the budget loop, for at most one chunk of saved work.
- KTD5. **Picture rules for downloads, and HDR kept only where codec and device carry it.**
  - The chosen ladder height is a bounding box: the frame keeps the source's display aspect, with square pixels, even dimensions and no upscaling. Choosing the source's own size keeps its frame.
  - The scaler is lanczos for software. Hardware scalers use their best interpolation.
  - The frame rate is kept, with no 30 fps cap. Interlaced sources are deinterlaced with `bwdif`.
  - The default output is 8-bit SDR `yuv420p`.
  - HDR is kept only when the codec is HEVC Main10 or AV1 10-bit and the device declares, for that codec at 10 bits, the source's transfer function (PQ or HLG) and an HDR display. The output is then `yuv420p10le`, or `p010` on hardware, with BT.2020 tags. Mastering display and content light level metadata pass through from the source frames. FFmpeg 8.1 does this for libx265 and libsvtav1, and for NVENC with the SDK 13 headers in the build (nv-codec-headers 13.0.19.0, `docker/ffmpeg/Dockerfile:173-178`). It does it for VAAPI with `-sei hdr`.
  - H.264 downloads are always SDR. Otherwise the encode tone-maps to BT.709. On a worker with a measured GPU Vulkan device, libplacebo does it (KTD21); elsewhere the software chain does, with the method `VideoProcessingRules::resolveToneMapMethod` picks (Hable). A Dolby Vision profile 5 source is the exception: libplacebo reshapes and tone-maps it on lavapipe, for output up to 1080p (KTD21).
  - Dolby Vision sources are handled by profile:
    - 7 and 8.x: encode the HDR10 or HLG base layer with `-dolbyvision 0`;
    - 5: has no compatible base layer. libplacebo applies the RPU's reshaping, which gives BT.2020 PQ (KTD21). The encode keeps it as HDR10 under the HDR rule above, or tone-maps it to SDR. On a server where no worker records a libplacebo device, no converted choice is offered, with `dolby_vision_profile`. Original is offered only to a device that declares profile 5 decoding (KTD14). Owner Decision 10 governs this rule.
  - The download pipeline probes HDR side data itself, with one ffprobe of stream side data and the first frame's. The library probe and `videos.probe` stay unchanged.
- KTD6. **Downloads get their own command builder; the streaming command does not change.**
  - After batch eight, the input clauses of `SegmentEncoder::buildStreamArgs` move into a shared `SourceInputClauses` class: input, sparse-source handling, seek and the DVD and Blu-ray entry (`SegmentEncoder.php:181-327`). Both builders use it.
  - The streaming tuning stays streaming-only: the tier scale, the 30 fps cap, `no-sao`, `no-deblock`, `no-scenecut`, GOP 180, forced keyframes, loudness and DRC, and the bitrate multiplier.
  - A snapshot test of the streaming argv for each encoder family, and `EncodePresentationIdentityTest`, prove the streaming command and the cached presentation identities unchanged. U2's NVENC HDR fix is the one deliberate streaming change. It lands first, and U7 takes the snapshot after it.
  - Disc titles keep their read confinement (`DiscInputConfinement.php:26-37`) for the chunk and audio commands. The join reads only the work directory and runs unconfined.
- KTD7. **Each download chooses its encoder from a download qualification and pins it.**
  - At worker start, media control qualifies download encoders next to the live one (`MediaWorkerBootstrap.php:74-76`): libx264, libx265 and libsvtav1 always, plus the configured hardware family's H.264, HEVC and AV1 encoders. Each is checked at 8 bits and 10 bits and in each rate mode, with a short test encode. The result goes into a download section of the encoder snapshot.
  - "A codec the server encodes" means a codec that a qualified download encoder covers in the requested mode and bit depth.
  - Qualification also records which Vulkan devices run libplacebo (KTD21).
  - The child prefers a hardware encoder only from a family that U20 has measured on a host with that hardware. Until then, hardware workers make downloads and estimates with the software encoders, and U21's roadmap entry names each family not yet measured. The build host lets U20 measure only VAAPI on AMD (Owner Decision 11).
  - Each download pins its encoder identity and FFmpeg build at first claim, and pins the source's content hash, size and modification time at creation.
  - A resume that finds another encoder identity discards the closed chunks and starts again, when the codec is still covered. Otherwise the download fails with `encoder_unavailable`.
  - A changed source fails the download with `source_changed`.
- KTD8. **Rate control per encoder and mode, with a budget loop across chunks.**
  - The quality mode offers five named levels. A per-encoder table maps each level to the encoder's constant-quality control: CRF for libx264, libx265 and libsvtav1, CQ for NVENC VBR, and ICQ or LA_ICQ through `-global_quality` for QSV. VAAPI uses ICQ or QVBR only when qualification proves the driver supports it, and otherwise offers no quality mode.
  - U9 ships the table from the encoders' documented defaults. U20 recalibrates it against VMAF bands.
  - The average-bitrate mode measures the whole file: size × 8 / duration. The target-size mode caps the whole file.
  - The video budget is the target size, or rate × duration, minus a 1% margin, the measured audio bytes, subtitles, chapters, cover art and an MP4 index estimate. The index estimate is about 0.73 KB per second for one video and one AAC track, plus about 0.31 KB per second for each further audio track.
  - Each chunk's budget is the remaining budget, weighted by duration, or by sample complexity when an estimate exists. After each chunk, the remainder is recomputed from the chunk's actual bytes.
  - Encoder settings by family:
    - x264 and x265: one-pass ABR with VBV;
    - SVT-AV1: VBR without `-maxrate`, which it refuses outside CRF;
    - hardware: VBR with lookahead, and `-multipass fullres` on NVENC.
  - A file still more than 2% over target re-encodes its last chunk at a lower budget, up to twice, then fails with `target_exceeded`.
  - Two-pass per chunk is enabled for an encoder only where U20 measures that the loop misses its criterion.
  - Download encodes never apply `HW_BITRATE_MULTIPLIER`.
- KTD9. **Rate-mode estimates are computed; quality-mode estimates are measured and scored.**
  - Bitrate and target-size estimates come from KTD8's arithmetic, at once, with no slot.
  - A quality-level estimate is a download work item, admitted like a download.
  - Samples:
    - count: the duration divided by 12 minutes, rounded up, clamped to 6 to 12;
    - length: 20 s each;
    - placement: evenly spaced, with an offset derived from the content hash so a repeat lands on the same samples, each starting at a source keyframe, snapped to chapter starts on disc titles;
    - settings: the final encode's, keyint included.
  - The size prediction is a ratio estimator: the source's video bytes × Σ encoded sample bytes ÷ Σ source sample bytes, plus KTD8's audio and overhead. The source's video bytes come from one demux-only pass, cached by content hash.
  - Scoring uses libvmaf v1 models, chosen by the screen class the device declares:
    - phone or tablet: `vmaf_v1.0.16_5d0h`;
    - laptop, desktop or 1080p TV: `vmaf_v1.0.16_3d0h`;
    - 4K TV: `vmaf_v1.0.16_1d5h_2160`.

    Both inputs are scaled with bicubic to the smaller of the display height and the source height. Timestamps are reset, and `n_subsample=5`.
  - The answer carries the model name with the mean and the 5th-percentile score, since v0 and v1 scores do not compare.
  - HDR-kept output is scored on copies of both inputs tone-mapped to SDR by libplacebo: on the worker's measured GPU Vulkan device, otherwise on lavapipe (KTD21). One libplacebo pass tone-maps and scales each copy. Both copies take the same tone curve: peak detection off, HDR10+ metadata deleted from both inputs (`sidedata=mode=delete:type=DYNAMIC_HDR_PLUS`), and the same static HDR metadata on each, so the score measures the encode and not a difference in tone mapping. The VMAF v1 models are trained on SDR, and no released libvmaf scores HDR, so the answer labels such a score an SDR approximation (Owner Decision 10).
  - An HDR source with SDR output is scored against the source tone-mapped by the encode's own path, for the same reason. A profile 5 source's reference is reshaped by libplacebo first.
  - Results are cached by content hash, selection, encoder identity, tone-mapping path and model for 30 days.
  - A member has at most one estimate in flight: a new request replaces their pending one.
- KTD10. **One MP4 with chosen tracks, chapters, artwork and metadata.**
  - Video is H.264, HEVC (`hvc1`) or AV1.
  - Audio is copied when the device declares its codec and MP4 carries it: AAC, AC-3, E-AC-3, FLAC, Opus, MP3 or ALAC. Otherwise it is converted to AAC-LC, keeping up to 5.1 channels; 7.1 is downmixed. Converted audio gets no loudness normalization or DRC.
  - The primary track comes first and is the default.
  - Text subtitles (SRT, ASS, WebVTT, `mov_text`) become `mov_text`. The chosen default track carries the default disposition.
  - Image subtitles are burned in on request and otherwise left out (Owner Decision 6).
  - Chapters come through an ffmetadata file, from the probe's chapters or the disc reader's (`MovieDiscIngest.php:538-543`).
  - Metadata tags are `title`, `date`, `show`, `season_number`, `episode_sort` and `episode_id`.
  - Cover art is an `attached_pic` taken from the title's poster through Media's image port.
  - The output uses `+faststart`.
  - MKV is not offered: everything a download carries fits in MP4, and Windows and macOS players handle MP4 best.
  - Original downloads stay byte-identical (Owner Decision 9).
- KTD11. **Download storage sits beside the streaming cache but outside its budget, reserved before encodes start.**
  - Files live under `CONVERT_STORAGE_PATH/downloads/<download public id>/`, with `work/` for chunks and audio. This adds no new environment variable or `.env.test` override. The deployment preset already mounts the path in the web container and the worker pair (`packages/baander-deployment/src/Presets/Renderer.php:92`, `:210-216`).
  - `SegmentFileResolver::getVideoDirectories()` excludes `downloads`.
  - The sweep counts unit directories it never deletes toward the streaming budget (`SweepTranscodeCacheHandler.php:204-217`, `:340-343`). These include `encoder-qualification`, `qol-state`, `subtitle-assets` and `timeline-previews`. The same unit stops counting them.
  - System settings:
    - `download.storage_limit_gb`: default 100;
    - `download.grace_hours`: default 24;
    - `download.unfetched_days`: default 30 (Owner Decision 3).
  - Before its first audio or video encode, a download reserves 2.2 × its estimated size: the final file, plus the chunks it holds until the join. At `ready`, the reservation drops to the file's size.
  - A quality-level download with no cached estimate for its selection, such as a one-action preset start or a native app that skipped the estimate, first runs KTD9's samples as stage `sampling`. The result goes into the estimate cache and onto the row, and the reservation uses it. The API reference documents this order for every client.
  - Admission requires that reservations plus kept files fit under the limit, and that the filesystem's free space covers the reservation. Otherwise the row waits in `queued` with reason `storage` (AE6). An out-of-space error during an encode also returns the row to `queued` with reason `storage`, keeping its chunks. A download whose reservation alone exceeds the limit fails with `server_storage_full`.
  - A scheduled `app:download:purge` runs every 15 minutes, seeded into `scheduled_jobs`. It removes:
    - the file of a fetched row past its grace period, and marks the row `expired`;
    - the files of released, cancelled and failed rows;
    - work directories and files that have no row.
  - Lowering the limit below current use removes nothing; new downloads wait.
- KTD12. **The transfer uses a revocable per-download capability; the route re-checks access on every request.**
  - The token is an HMAC-SHA256 under `STREAM_URL_HMAC_SECRET` over `download:<public id>:<transfer generation>:<refresh token chain id>`. The chain is the sign-in session whose access token read the download resource. Stream signatures sign a path, which starts with `/`, so the prefix keeps the two apart. Rotating the secret revokes every transfer URL; the app then re-reads the download resource. The transfer URL is `GET` or `HEAD` `/api/downloads/{publicId}/file?chain=<chain id>&token=<token>`, public in `security.yaml`. It appears in the download resource while the row is `ready` or `fetched`.
  - The parameter is named `token` so that `StreamSignatureRedactionProcessor` and `LogNormalizer`, which redact only `sig`, `token` and `ticket` (`StreamSignatureRedactionProcessor.php:62`), keep it out of the access log and the admin log viewer.
  - The token does not expire by time. It lives as long as the row's file and the session that read it, so iOS background transfers, whose URL and headers are fixed at task creation, can resume. Bumping the generation, releasing or expiring the row, or ending the session revokes it. Logout, a credential change, a client revocation and refresh-token reuse detection all end the chain (`CONCEPTS.md`, Credential epoch), so a stolen session's URLs stop working when the member secures the account.
  - Each request checks:
    - the token against the current generation and the chain;
    - that the chain is still live, through a read-only Auth port that lands after batch seven (Risks);
    - the row state;
    - the owner's permission and guest status;
    - library access without a party (KTD13);
    - for Original, the source's size and modification time.

    A refusal answers 403 when access is gone and 410 when the file is gone. A changed source answers 409 `source_changed`.
  - The response is a `SwooleBinaryFileResponse` with:
    - `Accept-Ranges`, `Range`, `416` and `If-Range`;
    - a strong ETag built from the SHA-256, and `Last-Modified` from `ready_at`;
    - `Repr-Digest: sha-256`;
    - `Cache-Control: private, no-store`;
    - `Content-Disposition: attachment` with a name such as `Title (Year).mp4` or `Series - S01E02 - Episode.mp4`. The UTF-8 name goes in `filename*`, with `/` and `\` replaced. The `filename` fallback is transliterated to ASCII, without `%` or control characters, because `HeaderUtils::makeDisposition` throws on either (`OriginalMediaController.php:310-312` sends a bare `attachment` for this reason).
  - An Original download serves the library file itself: no slot, no reservation, no copy. A Messenger handler computes its SHA-256 off the request path as a recorded one-shot step.
  - `POST /api/downloads/{publicId}/fetched {sha256}` confirms a fetch. It moves the row to `fetched` and starts the grace period.
    - A repeat answers 200.
    - A wrong checksum answers 422 and keeps the row `ready`.
    - A cancelled, released or expired row answers 410.
  - A member who lost the local file inside the grace period fetches again with the same URL.
  - Rejected:
    - DPoP per request: background transfer daemons cannot sign a proof for each retry.
    - `HmacStreamAuthAdapter` URLs: capped at 24 hours, and an iOS resume cannot change its URL.
- KTD13. **Eligibility is read afresh at every step; two admin actions also cancel at once.**
  - A member may download when all of these hold:
    - their `download.allowed` user setting is true;
    - they are not a guest (`GuestAccountsInterface::isGuest`);
    - their account is enabled;
    - `PlaybackMediaAccessInterface::assertVideoAccess(owner, video, null)` passes, which never passes a party.

    Party membership itself does not block (Owner Decision 2).
  - The check runs at the choices, estimate and create requests, at each claim and resume, and on every transfer request. Whether `PlaybackMediaAccess` covers disc titles whose backup is no longer observed, as the Transcode SQL does (`AuthorizedPlayback.php:118-124`), is unverified. U3 tests it and fixes Media if it does not.
  - User-scope settings, edited by a super admin through the existing route (Owner Decision 1):
    - `download.allowed`: boolean, default true;
    - `download.max_quality`: a ladder tier name, or unlimited;
    - `download.max_active`: integer, 0 for unlimited, counting queued, preparing and paused rows.
  - System-scope settings:
    - `download.slots`: integer, minimum 0, default 1, clamped at run time to the video slot count;
    - `download.storage_limit_gb` and `download.grace_hours` (KTD11).
  - Two new Shared ports cancel at once: `LibraryAccessRevocationParticipantInterface`, called by `RevokeLibraryAccessHandler` after its delete, and `UserSettingChangeParticipantInterface`, called by `SetUserSettingHandler` and `ResetUserSettingHandler`. They are tagged and auto-configured, like `AccountDepartureParticipantInterface`.
    - Admin writes reach those handlers: `AdminUserSettings` calls `UserSettingsContract`, which invokes them (`src/UserPreference/Infrastructure/UserSettingsContract.php:62-67`).
    - Download's participants re-run the owner's access check per video, because a video can be reachable through another library.
    - They cancel failing queued, preparing and paused rows, and release failing ready and fetched rows (Owner Decision 3).
  - Other losses of access are caught by the re-checks and by the purge's re-evaluation of ready rows: a library deletion, a demotion, a removed source or a backup no longer observed.
  - A Download `AccountDepartureParticipantInterface` cancels on disable and on delete, inside that transaction. It locks the user's `offline_downloads` rows, then `download_estimates` rows, `FOR UPDATE ORDER BY id`, after the user row lock `DeleteUserHandler` holds.
  - The child's progress and lease writers lock one download row per transaction. The departure and revocation participants lock their rows `FOR UPDATE ORDER BY id`, after the user row lock their caller holds. No download writer takes a `users` or `devices` row lock. For `offline_downloads` and `download_estimates`, that rules out the parent-cascade deadlock (`docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`).
  - A child whose row is gone treats it as a cancel.
- KTD14. **The public API, R24's contract.**
  - Requests name a video public id. For a movie with several versions, the dialog chooses among them as the player does.
  - All routes sit under `/api/downloads` and `/api/devices/{devicePublicId}/download-presets`, with OpenAPI attributes and stable error codes:
    - `POST /api/downloads/choices`, with the item and the device capabilities;
    - `POST /api/downloads/estimates` and `GET /api/downloads/estimates/{publicId}`;
    - `POST /api/downloads`, idempotent on a client `requestId`;
    - `GET /api/downloads?device=`;
    - `GET /api/downloads/{publicId}`;
    - `DELETE /api/downloads/{publicId}`, which cancels or removes the server copy;
    - `POST /api/downloads/{publicId}/retry`;
    - `POST /api/downloads/{publicId}/fetched`;
    - the transfer route (KTD12);
    - preset CRUD (KTD15).
  - Device capabilities travel in each choices, estimate and create request as a `DownloadDeviceCapabilities` object:
    - the `DeliveryDestination` fields that Media's compatibility check reads: containers, video and audio codecs, maximum size and channels, bit depth and pixel formats;
    - per codec, the 10-bit support and HDR transfer functions (PQ, HLG);
    - the Dolby Vision profiles the device decodes;
    - whether the display shows HDR;
    - the screen class.

    Nothing is stored per device. `DeliveryRequest` and live negotiation stay unchanged.
  - The choices answer lists every resolution, codec, rate mode, track and HDR option. Each unavailable option carries a reason code: `above_source`, `server_cannot_encode`, `device_cannot_decode`, `quality_policy`, `user_cap`, `disc_title`, `dolby_vision_profile`, `downloads_disabled` and `no_download_slots`.
    - Resolutions are the ladder (`QualityTier::ladder()`) up to the source, plus the source's own size, filtered by the QoL policy's `qualifiedTierNames()` and the user's cap.
    - Original is offered when Media's `DeliveryCompatibility::isCompatible` holds for the device: container, video and audio. Download reaches it through a new Media contract, because `videoEncodingReason` is private and checks only the video. Original is never offered for a disc title, and for a Dolby Vision profile 5 source only to a device that declares profile 5 (KTD5).
  - Each route gets a `ScopeRouteMap` line: the transfer route in `PUBLIC_ROUTES`, the admin routes in `FIRST_PARTY_ROUTES`, and the others in `SCOPED_ROUTES` under `library` (Owner Decision 8). The transfer route also gets a `security.yaml` `PUBLIC_ACCESS` line and a firewall test.
  - Live updates use a new `downloads` family for user-scope rows of `offline_downloads` and `download_estimates`. Captured columns are state, stage, progress, reason and file bytes; lease renewals are not captured. Progress changes once per chunk, which keeps the cadence bounded.
  - A queued row's position changes when other members' rows move, so the app re-reads the list every 30 s while it shows a queued row.
  - The admin list refreshes through the existing `admin-media` family.
- KTD15. **Presets belong to a device and store choices, with resolution as a ceiling.**
  - A preset's name is unique per device. A partial unique index allows one default per device.
  - Tracks differ per title, so a preset stores track rules, never track ids: preferred audio languages in order, a subtitle language or none, and the burn-in flag. A start resolves them against the item. With no audio track in a preferred language, it takes the item's default audio track. With no subtitle track in the preferred language, it takes none.
  - `download_presets` references `devices(public_id, user_id)` `ON DELETE CASCADE`, as `eq_output_assignments` does, and ownership is checked through `DeviceOwnershipInterface`.
  - A one-action start re-validates the preset against the item's current choices, clamping its resolution to the source and the cap. When any other choice is unavailable, it answers 409 with the reason codes, and the app opens the dialog.
  - A quality preset's start follows Owner Decision 5.
- KTD16. **The desktop runtime enables what downloads need, and only that.**
  - `ui/electron/src/main/flags.ts` loses `disable-gpu`. A settings switch turns hardware acceleration off at the next start through `app.disableHardwareAcceleration()` (Owner Decision 7).
  - The main window gets `enableBlinkFeatures: 'AudioVideoTracks'`, which lets the player choose among several audio tracks. A runtime smoke test pins it on the shipped Electron: a generated fixture with two AAC tracks must report two `audioTracks` and switch between them.
  - A `baander-media:` scheme is registered as privileged, with stream support. It serves only manifest entries by download id, never arbitrary paths, and answers `Range` with 206. It is added to the CSP's `media-src` in `contentSecurityPolicy()` (`ui/electron/src/renderer/bootstrap.ts:38-51`).
  - Rejected: MSE with an MP4 demuxer in the renderer. It would rebuild seeking and buffering for every track choice, while the two-track smoke test guards the flag.
- KTD17. **The main process owns the device identity, the manifest and the bytes; the renderer owns every API call.**
  - The DPoP key is non-exportable in the renderer's IndexedDB, so the renderer makes every API call. The main process moves bytes from the capability URL.
  - The main process keeps the device id in `userData`. On first start it adopts the renderer's existing localStorage id, so the registered device stays the same, and "Clear Storage" no longer resets it.
  - The manifest and the offline progress queue are keyed by server origin and user public id. A replay runs only while that account is signed in to that server.
  - Files go to a user-visible folder: `app.getPath('videos')/Baander` by default, changeable in settings. NSIS deletes `userData` on uninstall, and the files must stay. The manifest stores each file's own absolute path, so changing the folder affects only new downloads, and existing files stay where they are and stay playable.
  - The main process builds each local file name itself from the API's title fields, never from `Content-Disposition`. It removes path separators, `..`, control characters, the characters Windows forbids (`<>:"/\|?*`), trailing dots and spaces, and reserved device names such as `CON`, and caps the length. The extension comes from an allowlist: `.mp4`, or the Original's own media extension. The resolved path must lie inside the folder, and an existing file gets a numeric suffix rather than being overwritten.
  - Transfers use Electron's `net` module on the default session, which runs on Chromium's network stack and so trusts the same certificate store and proxy as the renderer. Node's `https` uses its bundled roots by default, so it would refuse a server whose certificate chains to a CA that only the operating system trusts, as the mkcert previews do. Requests set `Range` and `If-Range` by hand and write into a `.part` file. They resume after a restart and check free space with `statfs` before starting and while running. After completion, the main process computes the SHA-256 and the renderer confirms the fetch.
  - At completion, the main process reads the MP4's `mov_text` tracks and chapter list with mp4box.js into the manifest as WebVTT cues and chapter times. The track labels and languages come from the API. Chromium shows no in-band text tracks, and MP4 handler names are not titles.
  - At start, the app checks each manifest entry's path. A missing file shows as missing, with fetch-again inside the grace period, or remove.
- KTD18. **Offline playback runs outside the session machinery, and progress replays through the existing endpoint.**
  - The downloads page and an offline player route sit outside `ProtectedRoute`, for the account that owns the files. They work signed out and without the network.
  - In the desktop app, the sign-in and connection-error screens link to the downloads page, and the app opens that page by itself when the server cannot be reached at start. With manifests for one account, the page opens that account's downloads. With manifests for several accounts in this operating-system profile, it first lists those accounts to choose from; their files already sit in the same user-visible folder.
  - The player plays `baander-media:` URLs in a plain `<video>`. Through the `VideoPresentationCommands` seam it reuses `CinemaSettings`, `CinemaTimeline` and the subtitle renderer, fed from the manifest's cues and chapters.
  - The player records the latest observation per video in the main-process queue.
  - On reconnect, the app sends `POST /api/activity/videos/{publicId}/progress` with the observed `reportedAt`, action `pause`, or `end` past the completion point, and no `sourceGeneration`. The existing upsert keeps the more recent viewing (AE7).
  - A 404, for access gone or a source replaced, drops the entry, and the downloads list says so.
  - The offline player offers no manual watched toggle, so Activity stays unchanged.
- KTD19. **A download-only capability probe; live negotiation stays as it is.**
  - The probe calls `navigator.mediaCapabilities.decodingInfo` with `type: 'file'` for H.264, HEVC Main and Main10, and AV1 at 8 and 10 bits, with `transferFunction` `pq` and `hlg`, and Dolby Vision profile 5 (`dvh1.05`). It also reads `matchMedia('(dynamic-range: high)')`, the audio codecs from `canPlayType`, and the screen class from the display size.
  - It feeds only the download requests. `media-delivery.ts`, which sends `maxBitDepth: 8` and `supportsHdr: false` for live playback, does not change.
- KTD20. **Success criteria are measured before they are claimed.**
  - U20 builds a calibration corpus from openly licensed sequences: animation, film grain, dark low-motion, high-motion sport or action, an episode, plus one DVD and one Blu-ray title from the owner's backups, read-only.
  - It records the error distributions per encoder family and mode, the preemption latency, and time to first picture on three paths: a free slot, a download on the last slot, and an estimate on the last slot. In the last two, the download runs on the worker's preferred download encoder. The live start then shares the CPU with a software download, and on a hardware host whose family U20 has measured, it also shares the GPU's encode engine. The download-on-the-last-slot path also runs with a profile 5 conversion as the download, once on lavapipe and once on RADV.
  - The build host has an AMD Radeon RX 9070 XT and a Ryzen 7 5800X3D, so U20 measures VAAPI on AMD, libplacebo on RADV and libplacebo on lavapipe. NVENC, QSV, AMF and VideoToolbox stay off until someone measures them on their own hardware (Owner Decision 11), and so do NVIDIA's and Intel's Vulkan drivers (KTD21).
  - Combinations that miss stay hidden (Stop conditions), and so do hardware families that no host has measured (KTD7).
- KTD21. **libplacebo on a Vulkan device converts Dolby Vision profile 5, tone-maps on a measured GPU and tone-maps the copies that HDR scores read (Owner Decision 10).**
  - The pinned image already enables FFmpeg's Vulkan hwcontext and libglslang (`ffmpeg -buildconf`), from the Vulkan-Headers 1.4.341.0 and glslang 16.2.0 the build script builds (`docker/ffmpeg/build-script/sources.txt:74-78`). FFmpeg loads `libvulkan.so.1` with `dlopen` at run time (`libavutil/hwcontext_vulkan.c`, n8.1, lines 646-652), and `ldd` of the pinned binary lists no Vulkan library. The binaries link glibc and Debian's shared libraries dynamically (`docker/ffmpeg/Dockerfile:303-305`), so the loader and the drivers can come from Debian packages. A fully static binary could not load them: the Khronos loader no longer supports static linking, and musl's `dlopen` is a stub.
  - U22 builds libplacebo as a static library and configures FFmpeg with `--enable-libplacebo`. FFmpeg 8.1 requires libplacebo 5.229.0 or later, and API 278 or later to import its Vulkan device (`configure`, `vf_libplacebo.c`). U22 pins the newest release that FFmpeg 8.1 builds against and that passes the known-answer profile 5 test (U22), starting from v7.387.0 (2026-10-25); v7.360.1 is the release before it. The build host's packaged FFmpeg 8.1.3 already links `libplacebo.so.387` (`ldd /usr/bin/ffmpeg`), so the build is likely to succeed, and the test decides.
    - Meson options: `vulkan` on; `vk-proc-addr` off, so libplacebo links no loader and takes `vkGetInstanceProcAddr` from FFmpeg's device; `glslang` on, against the build's glslang; `dovi` on, because it guards the reshaping shader; `libdovi`, `lcms`, `opengl`, `d3d11`, `demos`, `tests` and `xxhash` off.
    - Build inputs, pre-seeded in `sources.txt` with checksums because the build runs without network: the libplacebo tarball and the submodules its tag pins (Vulkan-Headers v1.4.345 for `vk.xml`, jinja, markupsafe, fast_float and glad), plus Python 3 and Meson 1.3.0 or later in the builder.
    - A pinned dovi_tool, pre-seeded in `sources.txt` with its checksum. The builder uses it to make a few-frame profile 5 clip from an HEVC Main10 stream its own libx265 encodes. The FFmpeg image ships the clip, not dovi_tool, and the application image copies it from `ffmpeg-dist` for qualification's reshape and the media tests.
    - With `vk-proc-addr` off, the filter runs only on a device FFmpeg created, and fftools accepts one filter device per command (`fftools/ffmpeg_opt.c`). VAAPI encoders need a VAAPI frames context, and FFmpeg derives a VAAPI device only from DRM or from the device it was itself derived from (`libavutil/hwcontext_vaapi.c`, `libavutil/hwcontext.c`). So the command takes one of two shapes:
      - On RADV, the command initialises the worker's VAAPI device and derives the Vulkan device from it: `-init_hw_device vaapi=va:<node> -init_hw_device vulkan=pl@va -filter_hw_device pl`. libplacebo outputs a software frame, and `hwupload=derive_device=vaapi` hands it to the VAAPI encoder, or the frame goes straight to a software encoder.
      - On lavapipe, the command passes `-init_hw_device vulkan=pl:llvmpipe -filter_hw_device pl`. No VAAPI device derives from lavapipe, so a download on that path pins a software encoder.
  - Both runtime images gain the Khronos loader and Mesa's Vulkan drivers, `libvulkan1` and `mesa-vulkan-drivers` (RADV, ANV and lavapipe), from a new list beside `runtime-packages.txt`. That file holds what `ldd` reports, and FFmpeg loads these with `dlopen`. The application image installs the list in its `base` stage, beside `runtime-packages.txt` (`Dockerfile:214-218`), so the runtime, worker and CI images all carry lavapipe. The FFmpeg builder installs it too, for the smoke.
    - RADV opens the render node that a VAAPI worker on AMD already receives (`docs-book/part-1-operator-guide/media/hardware-acceleration.md`). Whether trixie's Mesa 25.0.7 runs libplacebo on RDNA4 is unverified; that release already fails `hevc_vaapi` qualification on this GPU. U22 checks it. If it fails, RADV stays off and AMD workers use lavapipe until a newer Mesa passes.
    - NVIDIA's Vulkan driver needs the container toolkit's `graphics` capability, which the worker recipe does not grant (`src/Shared/Infrastructure/Worker/DeploymentContainerRecipe.php:18`). It stays off until someone measures it, as the NVENC family does under Owner Decision 11.
    - lavapipe needs no device node, so every worker has it.
    - libplacebo depends on the Vulkan loader, glslang and optional libraries only. Nothing added pulls in VLC or libVLC.
  - Download qualification (KTD7) runs a short libplacebo tone map and a profile 5 reshape on each Vulkan device the worker sees, through each command shape into each download encoder it records, and records the results in the download section of the encoder snapshot. The pin records the encoder and the tone-mapping path as one pair. A GPU device is used only where U20 has measured it, which is RADV on AMD. Every other worker has lavapipe only.
    - Profile 5 conversion always runs through libplacebo: on the measured GPU device where the worker has one, otherwise on lavapipe for output up to 1080p (Open Question 1). Where no worker has a measured GPU, 2160p profile 5 output carries `server_cannot_encode`.
    - A download's HDR10 and HLG tone mapping runs through libplacebo on a measured GPU device. Without one, the encode uses KTD5's software chain, because lavapipe is slow: in a measurement on the build host (FFmpeg 8.1.3, 16 threads, tone mapping alone, no decode or encode), lavapipe took about 1.0 CPU-second per 1080p frame and 4.25 per 4K frame, about 12.5 and 3.1 frames per second.
    - Scoring is the exception. Owner Decision 10 puts HDR scores on libplacebo copies, so a worker without a measured GPU tone-maps them on lavapipe (KTD9, Open Question 2). A 2-hour 4K title has 10 samples of 480 frames, 9,600 frames in two copies. At 4.25 CPU-seconds per frame, scoring at 2160 lines for a 4K TV takes about 11 CPU-hours, about 50 minutes at 3.1 frames per second on the build host. At the 1.9 CPU-seconds per frame a reviewer measured for 4K to 1080p (96 frames, the build host's FFmpeg 8.1.3), the desktop class takes about 5 CPU-hours, about 20 minutes on 16 threads. U20 measures both.
    - The path a download takes (libplacebo on a GPU, libplacebo on lavapipe, or the software chain) is part of its encoder pin (KTD7) and of the estimate cache key (KTD9). A resume on a worker without that path starts again, as after an encoder change. A profile 5 download on a worker with no libplacebo device fails with `encoder_unavailable`.
  - FFmpeg's HEVC decoder attaches the RPU as `AV_FRAME_DATA_DOVI_METADATA` without any option (`libavcodec/hevc/hevcdec.c`), and the filter's `apply_dolbyvision`, on by default, reshapes the frame to BT.2020 PQ. HDR10 output keeps that colour space. SDR output sets `colorspace=bt709:color_primaries=bt709:color_trc=bt709` and libplacebo's tone mapping. libplacebo's Dolby Vision support covers profiles 5 and 8.x since its commit 775a9325 (2021). FFmpeg refuses a profile 5 RPU that carries NLQ data (`libavcodec/dovi_rpudec.c`), and its HEVC decoder ignores an RPU parse error under every `err_detect` flag (`libavcodec/hevc/hevcdec.c`, n8.1.4, lines 3782-3788). libplacebo then passes the frame through unreshaped, in the wrong colours. So before each profile 5 chunk's encode, an ffprobe pass over the chunk's frames confirms that every frame carries Dolby Vision metadata, and the chunk fails with `encode_failed` otherwise. The pass decodes the chunk a second time; U20 measures what it adds.
  - Profiles 7 and 8 set `apply_dolbyvision=0` and keep KTD5's base-layer rule, so every path encodes the same base layer.
  - A download holds one video slot whatever its path, so the slot count bounds concurrent conversions.
    - On a GPU, libplacebo's shaders share the GPU with live VAAPI scaling and tone mapping, while encoding stays on the fixed-function engine. The same measurement tone-mapped 48 4K frames in 0.5 s on the build host's RX 9070 XT, start-up included, with the host's Mesa 26.2.8. The worker image's Mesa is Debian trixie's 25.0.7.
    - On lavapipe, the conversion runs as threads of the download's FFmpeg, at its niceness 19, with a thread pool sized from the host's CPUs unless `LP_NUM_THREADS` sets it. The measured 4K process peaked at 860 MB. At about 3 frames per second, the tone mapping alone of a 2-hour 4K film at 24 fps would take about 15 hours, with the slot held throughout. That is why Open Question 1's recommended option keeps lavapipe to 1080p output.
  - A yield works as before: the chunk's FFmpeg command ends, and the Vulkan context ends with that process. A lavapipe chunk holds more work, so U20 tunes chunk lengths per path as well as per encoder family (KTD4).
  - U2's hybrid chain stays the live NVENC fix. Live tone mapping does not move to libplacebo: live delivery does not change in this plan, and NVIDIA workers get no Vulkan driver.
  - Rejected:
    - A static loader shim, as some static FFmpeg builds use: the image links glibc dynamically and can load the system loader.
    - libdovi: FFmpeg parses the RPU itself.
    - HDR10 and HLG tone mapping on lavapipe for a download's encode: at about 4.25 CPU-seconds per 4K frame it is slow, and the software chain already serves these sources. No one has compared the two chains' costs.

### High-Level Technical Design

These sketches show the intended shape for review. The units decide names, signatures and file layout.

```mermaid
flowchart LR
  subgraph Desktop
    R[Renderer: dialog, list, offline player] -->|IPC| M[Main process: manifest, transfer, baander-media scheme]
  end
  R -->|DPoP API| API[Download API]
  API --> T[(offline_downloads, download_presets, download_estimates)]
  W[MediaWorkerRunner] -->|next item, running count, limit| S[DownloadWorkSource]
  S --> T
  W -->|download child on a video slot, yield on live demand| C[Download job child]
  C -->|OfflineEncode| E[Transcode download builder]
  E -->|FFmpeg at niceness 19| D[Native execution daemon]
  C --> F[CONVERT_STORAGE_PATH/downloads]
  M -->|capability URL, Range, If-Range| X[Transfer route]
  X --> F
  L[Live start: pending row that may take a slot] --> W
```

```mermaid
stateDiagram-v2
  [*] --> queued: create (requestId)
  queued --> preparing: claim (slot free, storage reserved)
  preparing --> paused: live start or estimate takes the slot
  paused --> preparing: claimed again
  preparing --> queued: lease lapsed, or out of space
  preparing --> ready: joined, verified, checksummed
  ready --> fetched: device confirms the checksum
  fetched --> expired: grace passed, file removed
  queued --> cancelled
  preparing --> cancelled
  paused --> cancelled
  preparing --> failed
  failed --> queued: retry (pins hold)
  ready --> cancelled: delete
  fetched --> cancelled: delete
  ready --> released: owner can no longer fetch
  fetched --> released: owner can no longer fetch
```

Taking a slot back (KTD3), which must fit inside the 5 s admission window:

```mermaid
sequenceDiagram
  participant Web as Web start
  participant DB as PostgreSQL
  participant Run as MediaWorkerRunner
  participant Child as Download child
  participant Dmn as Native daemon
  Web->>DB: pending runtime row that may take a slot (deadline now + 5 s)
  Run->>DB: pending live work? (every 250 ms while download children run)
  Run->>Child: yield (slot channel)
  Child->>Dmn: kill the running command
  Dmn-->>Child: attempt exited
  Child->>DB: row to paused under its lease generation, claim released
  Child-->>Run: exit 0
  Run->>Run: reap, slot free
  Run->>DB: claim the live row for a new video child
```

A download child's run, in order:

1. Claim the row under a new lease generation.
2. Check eligibility and the pins.
3. For a quality-level download without a cached estimate, run the samples. Reserve storage.
4. Load or build the chunk plan.
5. Encode any missing audio.
6. Encode each missing chunk, writing progress after each one.
7. Join, verify and checksum.
8. Move the row to `ready` and release the reservation surplus.

A `yield` at any step stops the running command once the daemon confirms it exited, and leaves the row `paused`. Closed chunks are kept; a yield during steps 3, 5 or 7 restarts that step on resume.

### Assumptions

- Batch eight's record of media worker slots can carry the holder's kind, or accept it from U8. Its design does not exist yet.
- The native daemon can kill a client's running command within about 1 s (`NativeExecutionDaemon.php:285-287`). U8 measures this.
- FFmpeg 8.1's concat demuxer joins zero-based MP4 chunks from separate processes into one file without gaps for libx264, libx265 and libsvtav1. External research showed this on host FFmpeg 8.1.3, not on `ffmpeg-baander-static`. U7's media tests confirm it for the pinned image and add the hardware families where CI has the hardware.
- Upgrading libvmaf to 3.2.x restores the built-in models and adds the v1 models. Why 3.0.0's built-in models fail in this build is not known (a meson default or a missing build tool). U1 finds out. U1 found it: libvmaf's meson build skips the models without an error when it finds no xxd, which the builder lacked (74c693b57; the record is `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`).
- Chromium in the shipped Electron switches audio tracks in a local MP4 with `AudioVideoTracks` enabled. A Linux probe showed this; Windows and macOS are unverified.
- Windows' and macOS' own players open the MP4 with its tracks and chapters. Only the Linux host was available to planning.
- A user-scope integer setting with 0 meaning unlimited fits `SettingDefinition`'s min and max rules (`src/Shared/Domain/Model/Setting/SettingDefinition.php:68-75`).
- FFmpeg 8.1 builds against libplacebo v7.387.0 and reshapes profile 5 correctly with it. That release changed the units of the Dolby Vision pivot and NLQ fields that FFmpeg maps. The host's packaged FFmpeg 8.1.3 links it, so the build is likely to work; a wrong reshape would still compile. U22 falls back to v7.360.1 if the build or the known-answer test fails.
- The Dolby Vision metadata that FFmpeg's HEVC decoder attaches survives hardware decoding. It is attached before the hardware stage in the decoder's code, but no one has run it. U22 tests it on VAAPI decode, and decodes profile 5 in software if the metadata is lost.
- lavapipe runs in a container that has no device nodes, and RADV runs in the worker container with the render node it already gets. Both ran on the host only.
- `dovi_tool generate` writes a profile 5 RPU with identity reshaping for the known-answer clip. If it cannot, U22 stops and reports to the lead, because the profile 5 path then has no known-answer test. No openly licensed real profile 5 clip is known.

### Risks & Dependencies

- Batch eight blocks U2, U7 and U8. U7 edits `SegmentEncoder` after batch eight's removal, and U8 builds on its slot record. Their workers branch from a `master` that contains both items.
- `ScopeRouteMap.php` is in `src/Auth`, where batch seven works, and is a hot spot. The lead adds the route lines after batch seven lands, in the same commit as the routes.
- The transfer route's session check (KTD12) needs two read-only answers from Auth: the refresh token chain behind the current access token, and whether a chain is still live. Their port and adapter are `src/Auth` edits, so they land after batch seven, with U12.
- A preemption that misses the 5 s window would make a live start answer 503, the opposite of R12. U8 measures before U11 opens creation (Stop conditions).
- A software download at niceness 19 still uses memory bandwidth and disk I/O beside live encodes. U20's time-to-first-picture runs include a software x265 4K download.
- Hardware encoders may change extradata between processes, or refuse a pinned level. U7's extradata gate fails such a join loudly. Qualification (U6) excludes an encoder that fails a two-chunk join.
- The 15% estimate criterion rests on a ratio estimator whose published support is anecdotal (one user's five films, within about 3%). U20 decides.
- SVT-AV1 runs are not bit-identical from run to run (`docs/solutions/runtime-errors/svt-av1-refuses-a-peak-rate-outside-capped-crf.md`), which adds noise to sample measurements. U20 repeats each AV1 estimate and records the spread beside the error.
- A Blu-ray title without entry points can take minutes to seek (doc measurement, `docs-book/part-2-developer-guide/contexts/transcode.md`). Resumes and samples on disc titles snap to chapter starts, and U20 times a Blu-ray resume.
- Device forgetting cascades to the device's downloads and presets. `DELETE /api/devices/{publicId}` does not warn. The desktop never forgets its own device, and the files on disk stay. The purge removes the orphaned server files.
- Shared hot spots this plan edits: `deptrac.yaml`, `config/services.yaml`, `migrations/`, `openapi.json` and the generated client, `CONCEPTS.md`, `ROADMAP.md`, `tests/Fixtures/LiveUpdates/` (`capture-sources.json`, `protocol.json`), `config/packages/security.yaml`, the Electron npm manifest and lock file, `.github/workflows/ci.yaml`'s FFmpeg tag, and `packages/baander-configuration/resources/tooling-defaults.json`. The lead edits them and announces each edit to peers.
- `AccountDeletionTranscodeLockTest` guards only `transcode_%` tables. U4 adds the same guard for the download tables.
- `mesa-vulkan-drivers` grows every application image. A local worker image already carries `libllvm19` and `mesa-libgallium` 25.0.7 through `mesa-va-drivers` (`dpkg -l`), so the new packages add the Vulkan loader and drivers on top of them. No one has measured the size; U22 records both images' sizes before and after.
- lavapipe sizes its thread pool from the host's CPUs unless `LP_NUM_THREADS` sets it, and whether it honours a container's CPU quota is unverified. A lavapipe download can therefore run many threads beside live work. They run at niceness 19, and U20's time-to-first-picture runs include a lavapipe conversion. Niceness does not divide cache or memory bandwidth, and those runs cover only the build host's 16-thread CPU, so a smaller host's result is unmeasured.
- CI runners have no GPU. CI exercises the libplacebo path on lavapipe only; the RADV path is measured on the build host (U20).
- NVIDIA workers get no Vulkan driver, because the worker recipe grants no `graphics` capability, so they convert profile 5 on lavapipe. Granting it is separate work, after someone has measured NVIDIA's Vulkan driver in a slim image.

### Sequencing

| Group | Units | Owner and owned files |
|---|---|---|
| Lead | U1's and U22's pins, every hot-spot edit, the Auth port for U12, the Vulkan runtime packages in the application `Dockerfile`, U22's Vulkan section of `hardware-acceleration.md`, U20, U21 | main checkout; the hot spots above |
| Build | U1, U22's image half, U2 | worker; `docker/ffmpeg/`, `scripts/ffmpeg-capability-gate.sh`, `VideoFilterBuilder.php` and its tests |
| Download domain | U3, U4, U5, U10's Download half, U11, U12, U13, U14, U15 in that order, and U22's profile 5 rule after U22's pipeline half | worker with the postgres specialist's profile; `src/Download/` except `src/Download/Infrastructure/Worker/` and `DownloadWorkSource`; its tests; `DownloadController` with U10's estimate routes; `DownloadEstimator`; the Media contract for Original; the Library and UserPreference participant calls; the web admin items |
| Encode | U6, U7, U9, U10's Transcode half, U22's pipeline half | worker; `src/Transcode/Infrastructure/FFmpeg/Download/` (`SampleEncoder`, `VmafScorer` and `SourceVideoBytes` among them), `OfflineEncodeInterface`, `SourceInputClauses`, `SegmentEncoder` (after batch eight), `MediaWorkerBootstrap`, media tests |
| Runner | U8 | worker; `MediaWorkerRunner.php`, `bin/worker-media-job.php`, `TranscodeSessionShare*`, `src/Download/Infrastructure/Worker/DownloadJobExecutor.php`, `src/Download/Infrastructure/DownloadWorkSource.php`, the native daemon's niceness field |
| Desktop | U16, U17, U18, U19 | worker; `ui/electron/`, `ui/web/src/features/downloads/`, the session device-id helper |

Build, Download domain (U3, U4) and Encode (U6) start at once. Build's U2 starts when batch eight is on `master`; Encode's U7 starts after U2, and Runner's U8 after batch eight. U22's image half starts after U1, and its pipeline half after U7 and U10. The Download domain worker makes U22's profile 5 rule in `DownloadChoices` after the pipeline half. U10's Download half starts when its Transcode half and U8 have landed; the executor then passes to the Download domain worker for the `sampling` stage. U11 lands only after U8's preemption measurement passes. Desktop starts U16 at once and U17 when U12's transfer route exists. U20 runs when U8, U9, U10, U11 and U22 are on `master`. The lead serializes heavy media test runs and the preview measurements.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | The FFmpeg image loads VMAF models and gates what downloads use | `docker/ffmpeg/Dockerfile`, `expected-capabilities.txt`, `smoke.sh`, `tooling-defaults.json` | none |
| U2 | NVENC tone mapping uses the hybrid software chain | `VideoFilterBuilder.php` | batch eight |
| U3 | Download context, settings and eligibility | `src/Download/`, `DownloadSettingDefinitions`, `DownloadEligibility` | none |
| U4 | Schema, aggregates, live capture and account departure | migration, `src/Download/Domain`, `src/Download/Infrastructure/Doctrine` | U3 |
| U5 | Choices with reasons | `DownloadChoices`, `DownloadDeviceCapabilities`, choices route | U3, U6 |
| U6 | Download encoder qualification | `DownloadEncoderQualification`, encoder snapshot | none |
| U7 | Download command builder, chunks and join | `SourceInputClauses`, `src/Transcode/Infrastructure/FFmpeg/Download/` | U2, U6, batch eight |
| U8 | Download job kind, admission and yielding | `MediaWorkerRunner.php`, `bin/worker-media-job.php`, `TranscodeSessionShare*`, native daemon | U4, U7, batch eight |
| U9 | Rate control and the budget loop | `DownloadRateControl`, quality table | U7 |
| U10 | Estimates: samples, ratio and VMAF | `DownloadEstimator`, `VmafScorer`, estimate routes | U1, U5, U8, U9 |
| U11 | Download requests and lifecycle | `DownloadController`, create, list, cancel, retry, storage admission | U4, U5, U8, U10 |
| U12 | Transfer, fetch confirmation, purge and the sweep's budget | `DownloadTransferController`, purge command, `SegmentFileResolver`, `SweepTranscodeCacheHandler` | U11 |
| U13 | Device presets | `DownloadPresetController`, presets repository | U4, U5, U11 |
| U14 | Revocation and release | Shared participant ports, Library and UserPreference handlers, Download participants | U11, U12 |
| U15 | Admin surfaces | admin routes and commands, web admin items | U14 |
| U16 | Desktop runtime for downloads | `flags.ts`, `main-window.ts`, the renderer's `bootstrap.ts`, `baander-media` scheme, smoke test | none |
| U17 | Desktop download service | `ui/electron/src/main/services/downloads/`, IPC module, preload bridge, device id | U12, U16 |
| U18 | Desktop download UI | `ui/web/src/features/downloads/`, item actions | U10, U11, U13, U17 |
| U19 | Desktop offline player and progress replay | offline routes, player, progress queue | U17, U18 |
| U20 | Calibration and measurements | corpus scripts, quality table values, measurement records | U8, U9, U10, U11, U22 |
| U21 | Docs, concepts and roadmap | docs-book pages, `CONCEPTS.md`, `ROADMAP.md`, this plan's removal | U1 to U20, U22 |
| U22 | libplacebo with Vulkan for downloads | `docker/ffmpeg/`, the Vulkan runtime packages, the libplacebo chain, qualification's Vulkan section | U1, U5, U6, U7, U10 |

### U1. The FFmpeg image loads VMAF models and gates what downloads use

**Goal:** the published FFmpeg image scores with VMAF v1 models. Its capability gate fails a build that drops anything the download pipeline needs.

**Requirements:** R7, R11.

**Dependencies:** none.

**Files:**
- `docker/ffmpeg/Dockerfile` (the libvmaf stage)
- `docker/ffmpeg/expected-capabilities.txt`, `docker/ffmpeg/smoke.sh`, `scripts/ffmpeg-capability-gate.sh`
- `packages/baander-configuration/resources/tooling-defaults.json:59` and the `BAANDER_FFMPEG_IMAGE` tag in `.github/workflows/ci.yaml` (lead)

**Approach:**
- Raise libvmaf to the current 3.2.x release with a checked SHA-256, and build its built-in models.
- Find why 3.0.0's built-in names fail, and record the cause in the commit message.
- Gates:
  - `filter libvmaf`;
  - model loads for `vmaf_v1.0.16_3d0h`, `_5d0h` and `_1d5h_2160`, and for `vmaf_v0.6.1`, which tests may compare against;
  - the `mp4` and `ffmetadata` muxers;
  - the `concat` demuxer;
  - the `mov_text` encoder;
  - 10-bit `libx265` and `libsvtav1` encodes;
  - the `-dolbyvision` option on both.
- Publish through `ffmpeg.yaml`, then move the pin.
- As landed (74c693b57, 1195b4af0, then the pin commit): the image change and every gate entry the pinned image already passed landed first. The four `vmaf_model` lines and `filter sidedata` (used by the streaming and download tone maps) landed with the GHCR pin of GitHub's build of 2683acc64 (`sha256:d04ba90f…`). Forgejo's tag in `ci.yaml` stays at its 2026-11-26 build: the owner set Forgejo aside on 2026-12-16, and this session has no Forgejo access to confirm its registry holds a newer build.

**Patterns to follow:** the existing builder stages and their checksum lines; `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`.

**Test scenarios:**
- The smoke run scores a generated pair with each gated model and prints a score.
- A build without libvmaf, or without a model, fails the gate.
- The release worker image built on the new pin passes the existing media tests.

**Verification:**
- `ffmpeg.yaml` passes on the branch.
- The gate fails against the old image.
- `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/` passes on the new pin.

### U2. NVENC tone mapping uses the hybrid software chain

**Goal:** an HDR source tone-maps on NVENC workers, in streaming and in downloads, instead of emitting `tonemap_cuda`, which the build lacks.

**Requirements:** R5.

**Dependencies:** batch eight (its edits to the encoder path).

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/VideoFilterBuilder.php` (`tonemap`, `:63-123`)
- `tests/Unit/Transcode/Infrastructure/FFmpeg/` (filter builder tests)

**Approach:** NVENC takes the chain VAAPI and QSV already use (`:93-110`): download from the GPU, tone-map in software, upload with `hwupload_cuda`. The streaming argv changes only for NVENC with HDR input, which fails today (`ROADMAP.md`, Media capacity and hardware). The streaming presentation identity changes only for that case.

**Patterns to follow:** the VAAPI and QSV branches of `tonemap`.

**Test scenarios:**
- The NVENC HDR filter string contains no `tonemap_cuda`, and it parses in `ffmpeg -filter_complex` dry runs.
- The SDR and non-NVENC strings are unchanged.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/`. The NVENC run itself needs hardware: the commit message says it was not run, and U21 keeps the roadmap's hardware check open.

### U3. Download context, settings and eligibility

**Goal:** the Download context exists with its settings, and one service decides whether a member may download an item.

**Requirements:** R17, R18, R19.

**Dependencies:** none.

**Files:**
- `src/Download/Application/Settings/DownloadSettingDefinitions.php` (the settings of KTD11 and KTD13)
- `src/Download/Application/Service/DownloadEligibility.php`
- `deptrac.yaml` (lead): the Download layers, its consumed contracts (Guest Account, Media Playback Access, User Settings, Device Ownership, System Settings) and its published ones
- `docs-book/part-2-developer-guide/contexts/download.md`, linked from `contexts/README.md`
- tests under `tests/Unit/Download/` and `tests/Functional/Download/`

**Approach:** KTD13. The eligibility service returns a reason rather than throwing, so the choices answer can say why. It reads settings afresh, as `HostingEligibility` does.

**Execution note:** start with the disc-title test. It decides whether Media needs a fix.

**Patterns to follow:** `src/Party/Application/Settings/PartySettingDefinitions.php:82-90`, `src/Party/Application/Service/HostingEligibility.php`.

**Test scenarios:**
- A new member is eligible by default.
- A member with `download.allowed` false is refused with `downloads_disabled`.
- A guest with a library grant is refused.
- A disabled account is refused.
- A member without access to the video's library is refused.
- A party member who reaches a video only through the party's grant is refused. The same member with their own access is eligible.
- A disc title whose backup is no longer observed is refused, as `AuthorizedPlayback` refuses it.
- A super admin can set the user settings through `PUT /api/admin/users/{publicId}/settings/{key}`, and a plain admin gets 403.

**Verification:**
- `php scripts/test.php run unit tests/Unit/Download/`
- `php scripts/test.php run functional tests/Functional/Download/`
- `composer deptrac`, `make phpstan`, `composer check:imports`

### U4. Schema, aggregates, live capture and account departure

**Goal:** the three tables, their aggregates and repositories, the `downloads` live family, and cancellation on account departure, with a proven lock order.

**Requirements:** R13, R14, R20, R24.

**Dependencies:** U3.

**Files:**
- `migrations/Version2026121…` (lead allocates the timestamp)
- `src/Download/Domain/Model/` (`OfflineDownload` with its state object, `DownloadPreset`, `DownloadEstimate`, the state and reason enums, `DownloadSelection`)
- `src/Download/Infrastructure/Doctrine/` (repositories, `DownloadForeignKeys`)
- `src/Download/Infrastructure/Departure/DownloadAccountDeparture.php`
- `src/Shared/Application/LiveUpdates/LiveFamily.php`, `ui/web/src/shared/live/protocol.ts`, `tests/Fixtures/LiveUpdates/protocol.json` and `capture-sources.json` (lead)
- `tests/Integration/DownloadAccountDeletionLockTest.php`

**Approach:**
- Columns use `uuid`, `text`, `jsonb`, `bigint` and `timestamptz`. The immutable request is a `jsonb` selection; everything queried has its own column.
- `offline_downloads` columns:
  - `public_id`, `user_id`, `device_public_id`, and `video_id` with `ON DELETE SET NULL`, so a ready row outlives its source;
  - `state` with a check constraint, `stage`, `reason`, `progress_percent`;
  - `selection`, `encoder_pin`, `source_pin`, `request_id`;
  - `generation`, `lease_holder`, `lease_expires_at` (database clock), `transfer_generation`;
  - `reserved_bytes`, `file_bytes`, `sha256`;
  - `queued_at`, `ready_at`, `fetched_at`, `purge_after`, `created_at`, `updated_at`.
- `download_estimates` holds the requesting user, the cache key, the state, the result and the lease columns.
- Constraints:
  - unique `(user_id, request_id)`;
  - foreign keys to `users(id)` and `devices(public_id, user_id)`, both `ON DELETE CASCADE`;
  - a partial index on `(state, queued_at, id)` for queued and paused rows;
  - a partial index on `purge_after`.
- Names follow `docs-book/part-2-developer-guide/development/database-naming.md`: `fk_offline_downloads_user_id`, `idx_offline_downloads_state_queued_at_id`, `chk_offline_downloads_state` and so on.
- The migration sets `SET LOCAL lock_timeout`. As landed, it installs no capture triggers: the web live-coverage census requires a client consumer for every live family, and none reads downloads before U18. The `downloads` family, its triggers (in a new migration) and its coverage descriptor move to U18.
- Departure follows KTD13's lock order.

**Execution note:** the postgres specialist's profile applies. Audit against `.agents/skills/postgres-remediation/SKILL.md`.

**Patterns to follow:**
- `src/UserPreference/Infrastructure/Doctrine/EqOutputAssignmentSchemaListener.php` (the device foreign key)
- `src/Transcode/Infrastructure/Doctrine/AudioRenditionRuntime.php` (pending, claim and defer under a lease)
- `src/Party/Application/Service/PartyAccountDeparture.php`
- `tests/Integration/AccountDeletionTranscodeLockTest.php:222-262`
- `migrations/Version20261212200000.php:96-108` (capture triggers)

**Test scenarios:**
- A duplicate `request_id` for one user is refused by the constraint.
- Deleting the device removes its downloads and presets.
- Deleting the source video keeps a ready row and nulls its video.
- A lease past `lease_expires_at` is claimable again in generation + 1, and the old holder's write is refused.
- Account deletion concurrent with a child's progress write and lease renewal completes without deadlock, in both orders.
- Disable cancels queued rows with `account_departed`.
- A state change produces one `downloads` hint for the owner. A lease renewal produces none.
- `CaptureCoverageTest` passes with the new tables.

**Verification:**
- `php scripts/test.php run functional tests/Integration/DownloadAccountDeletionLockTest.php`
- `php scripts/test.php run unit tests/Unit/Download/ tests/Unit/Shared/LiveUpdates/`
- the migration applied on a fresh database
- `make phpstan`, `composer check:imports`

### U5. Choices with reasons

**Goal:** for one item and one device, the server lists every resolution, codec, rate mode, track and HDR option, and says why an unavailable one is missing.

**Requirements:** R2, R3, R4, R5, R8, R24.

**Dependencies:** U3, U6.

**Files:**
- `src/Download/Interface/Request/DownloadDeviceCapabilities.php`
- `src/Download/Application/Service/DownloadChoices.php`
- `src/Download/Interface/Controller/DownloadController.php` (`choices`)
- `src/Download/Interface/Resource/DownloadChoicesResource.php`
- a Media contract for Original playability, over `DeliveryCompatibility::isCompatible`, and its `deptrac.yaml` layer (lead)

**Approach:** KTD14's choices rules.
- Source facts come from `VideoService::getSourceMetadata` and the HDR side-data probe (KTD5).
- The server's codecs come from U6's snapshot.
- Original uses the new Media contract, which checks container, video and audio against the device's `DeliveryDestination` fields.
- The audio tracks list the action each one would take, copy or convert. The subtitle tracks list text tracks as soft and image tracks as burn-in only.
- The route accepts a delegated `library` token and refuses guests.

**Patterns to follow:** `src/Media/Interface/Request/DeliveryRequest.php` (validation), `src/Transcode/Infrastructure/VideoQualityChoices.php`.

**Test scenarios:**
- Covers AE3: a device without AV1 gets AV1 with `device_cannot_decode`.
- Covers AE4: a DVD title gets no Original, with `disc_title`.
- A 1080p source offers nothing above 1080p, with `above_source`, and offers the source's own size.
- A user capped at 720p sees 1080p with `user_cap`.
- An HDR source on a device without HDR offers HDR with `device_cannot_decode` and SDR as available.
- An HEVC Main10 PQ device with an HDR display gets HDR kept on HEVC and AV1, but not on H.264.
- On a server where no worker records a libplacebo device (before U22), a Dolby Vision profile 5 source marks every converted option `dolby_vision_profile`. It offers Original to a device that declares profile 5, and nothing to one that does not. U22 adds the converted choices.
- An MKV whose video the device plays but whose DTS audio it does not offers no Original.
- An AC-3 track on a device without AC-3 shows "convert".
- With `download.slots` at 0, the answer offers Original only and says the server prepares no downloads.

**Verification:**
- `php scripts/test.php run functional tests/Functional/Download/DownloadChoicesTest.php`
- `php scripts/test.php run unit tests/Unit/Download/`
- `composer openapi` and `OpenApiSpecTest`

### U6. Download encoder qualification

**Goal:** each worker publishes which encoders can make downloads, at which bit depths and in which rate modes.

**Requirements:** R2, R5, R8.

**Dependencies:** none.

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/Download/DownloadEncoderQualification.php`
- `src/Transcode/Infrastructure/Worker/MediaWorkerBootstrap.php`
- `src/Transcode/Infrastructure/FFmpeg/WorkerEncoderCapabilitiesSnapshot.php` (a download section)
- `src/Transcode/Application/Port/OfflineEncodeInterface.php` (the qualification read)

**Approach:** KTD7.
- Each candidate encodes two short generated chunks at 8 and 10 bits in each rate mode, then joins them with the concat demuxer and compares the extradata hashes. A candidate that fails a step is left out, and the reason is logged.
- Qualification runs once at worker start and is cached in `encoder-qualification`, keyed by FFmpeg build and device.
- The live encoder's qualification is unchanged.

**Patterns to follow:** `src/Transcode/Infrastructure/FFmpeg/HardwareCapabilitiesProber.php:166-200`.

**Test scenarios:**
- On the CI image, libx264, libx265 and libsvtav1 qualify at 8 bits, and libx265 and libsvtav1 at 10 bits.
- A candidate whose join produces differing extradata is left out.
- A worker started without hardware publishes software encoders only.
- The live encoder snapshot that video children require (`bin/worker-media-job.php:151-160`) is unchanged.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadEncoderQualificationMediaTest.php tests/Unit/Transcode/Infrastructure/Worker/`

- As landed, the startup order (after U6 and U22): qualifying the download encoders
  before the live snapshot made a fresh worker answer live starts 503 for about 10.6 s
  on a cache miss. `WorkerEncoderStartup` now runs `qualify()` in a PHP Fiber that
  suspends at its first native command, so the live snapshot is published first and the
  runner resumes the qualification once per step. No download or estimate is admitted
  until it settles. A live start's hold stops the awaited qualification command as it
  stops download children, and shutdown stops and releases that command and destroys
  the Fiber, so no partial result is cached. `worker_media_ready` now means live work is
  admitted. On a cache miss the first snapshot has no download section, so the choices
  answer `server_cannot_encode` until qualification ends, and a steady run of live
  starts can keep it held.

### U7. Download command builder, chunks and join

**Goal:** a download is encoded as audio files plus closed-GOP chunks, and joined into one verified MP4 with its tracks, chapters, metadata and artwork. The streaming command stays the same.

**Requirements:** R4, R5, R6, R11, R12.

**Dependencies:** U2 (the snapshot's baseline includes its NVENC HDR fix), U6, batch eight.

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/SourceInputClauses.php`, with `SegmentEncoder.php` using it
- `src/Transcode/Infrastructure/FFmpeg/Download/` (`ChunkPlanner`, `DownloadCommandBuilder`, `DownloadAudioCommand`, `OfflineMuxer`, `HdrSideDataProbe`, `ChunkManifest`)
- tests: `SegmentEncoderArgvSnapshotTest`, `EncodePresentationIdentityTest`, `DownloadChunkJoinMediaTest`, `DownloadMuxMediaTest`, `DownloadHdrMediaTest`

**Approach:** KTD4, KTD5, KTD6 and KTD10.
- The snapshot test is written first, against `buildStreamArgs` with U2 landed, before the extraction.
- The cover art is read through Media's image port. Which method serves the poster file is settled here.
- Fixtures are generated: `testsrc2`, with HDR metadata injected for the HDR cases.

**Execution note:** test first. The argv snapshot and the join gates fail before the code exists.

**Patterns to follow:** `tests/Unit/Transcode/Infrastructure/FFmpeg/EncoderOptionsMediaTest.php`, `CopySourceTimingTest.php`, `DiscInputConfinementTest.php`.

**Test scenarios:**
- The streaming argv for every encoder family, tier and HDR case is byte-identical to the snapshot taken before the extraction.
- For each software encoder, three chunks of a 23.976 fps source with B-frames join with exact frame counts, no gaps or duplicate timestamps, and a clean `-v error` decode. The same holds when chunk 2 is killed midway and encoded again.
- A chunk whose extradata differs fails the join with a named error.
- Covers AE1's file half: an HDR10 2160p source at 1080p with HDR kept yields a 10-bit HEVC Main10 file with `colr` and `mdcv`/`clli` boxes. An HLG source keeps HLG.
- Covers AE2: the same source with HDR off yields 8-bit BT.709.
- A Dolby Vision 8.1 fixture encodes without an RPU. As landed, this holds at unit level only: FFmpeg cannot write an RPU-carrying fixture, and the media check moves to U22, whose builder generates Dolby Vision clips with dovi_tool.
- An interlaced fixture is deinterlaced. A 50 fps source keeps 50 fps.
- An anamorphic DVD-like fixture comes out with square pixels at its display aspect.
- An SRT and an ASS track come out as `mov_text`. Chapters, title, date, show and episode tags, the cover art, the `hvc1` tag and `moov` before `mdat` are all present.
- An AC-3 5.1 track becomes AAC 5.1. A 7.1 track becomes 5.1. An AAC track is copied.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/` and `make phpstan` on the changed paths.

### U8. Download job kind, admission and yielding

**Goal:** download work runs on video slots that live playback leaves free. A live start takes a download's slot inside the admission window, and the download resumes later.

**Requirements:** R10, R12, R13; F2.

**Dependencies:** U4, U7, batch eight (slot record and removal).

**Files:**
- `bin/worker-media-job.php` (the `download` kind)
- `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php` (admission, the yield message)
- `src/Download/Infrastructure/Worker/DownloadJobExecutor.php` (claim, run, yield in every step, defer)
- `src/Download/Infrastructure/DownloadWorkSource.php`
- `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php`, `src/Transcode/Application/Service/TranscodeSessionShare.php`, and the pending row's flag in its migration (lead)
- `src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php`, `NativeMediaCommand.php` (per-command niceness)
- `tests/Unit/Transcode/Infrastructure/Worker/MediaWorkerRunnerTest.php`
- `tests/Integration/DownloadYieldTest.php`

**Approach:**
- KTD3.
- The child uses no more pooled connections than a video job does (`MediaSlotBounds.php:24-47`).
- A `yield` while a chunk is being written keeps the previous chunks. The row returns to `paused` with `live_playback`, or `estimate` when the slot went to an estimate (Owner Decision 4).
- Worker stop (SIGTERM) also defers the row, to `queued`.
- The executor checks eligibility and the pins at each claim (KTD7, KTD13).

**Execution note:** measure before opening creation. The latency numbers go into the commit message, and U11 waits on them.

**Patterns to follow:**
- `MediaWorkerRunner`'s disc-menu channel (`:224-340`)
- `src/Transcode/Infrastructure/Worker/ChannelDiscMenuSlot.php`
- `AudioRenditionRuntime::defer()`

**Test scenarios:**
- With one video slot and a running download, a pending first-tier live row gets the slot. The download child exits 0 and the row is `paused` with `live_playback`. Covers AE5 with U7's join test for "one valid file".
- An Auto start whose tier count equals the free slots plus the download-held slots gets every tier accepted, and the downloads pause.
- A download is not admitted while any live or disc-menu row is pending, nor within 10 s of the last one.
- A paused row is admitted before an older queued row.
- `download.slots` 2 on 8 video slots runs two downloads. `download.slots` 9 on 8 slots runs at most 8.
- Against the real native daemon, a yield during audio, a chunk, the join and the checksum each ends with exit 0 after the daemon reports the command exited. The next live child on that slot connects, and the daemon's handshake stays ready.
- A download child that exits non-zero or by a signal makes the runner demand containment, as a video child does.
- `everyVideoSlotOccupied()` is false while a download holds the last slot. `makeRoom` then ends no other member's silent session.
- A download's FFmpeg runs at niceness 19, and a live one at 10.
- A worker restart mid-chunk resumes from the closed chunks and yields one valid file.

**Verification:**
- `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/Worker/`
- `php scripts/test.php run functional tests/Integration/DownloadYieldTest.php`
- In the preview (`make preview-up`), a loop of 50 live starts against a running download, with the distribution of yield-to-claim latency and of time to first picture. Both are recorded in the commit message.

- As landed (U8's commit records the distributions): taking a slot back meets its bound, pending row to claim p95 1420 ms over 50 starts with downloads on all eight video slots. Time to first picture trips the stop condition: p50 5056 ms there, 4880 ms with downloads on seven slots and the start on the free eighth, against 2904 ms (sd 170) with no download. The cost is CPU contention, not the yield, so U11 does not open download creation until a remedy brings the slot-taken-back and free-slot paths within run-to-run variation, or the owner decides. The first remedy to measure caps each download encode's threads: at niceness 19 a thread weighs 15 against a live thread's 110 at niceness 10, so eight x264 downloads at their default thread count outweigh one live encode. Also left by U8: U9's rate control is not wired into the encode (a constant rate per chunk stands in), audio file bytes and packet counts are not probed, no retry count persists across a resume, `OfflineEncodeError` has no case for `DownloadJoinError::TargetExceeded`, and the encode carries no subtitles, tags or cover art and uses software encoders only.
- The thread cap landed after U8. Each download encode runs
  `max(1, intdiv(online CPUs, 2 × min(download slots, video slots)))` threads
  (`DownloadEncodeThreads`), set as decoder, filter and encoder options that
  `parameterHash()` leaves out, so closed chunks keep their hash. In the preview on the
  build host (16 threads, eight video slots, 2026-12-17), time to first picture with
  downloads on all eight slots fell from p50 5056 ms to 4130 ms (30 starts), against
  2848 and 2989 ms on a free slot in the same window. Adding `SCHED_IDLE` gave 3840 ms;
  pinning the downloads to cores 4-7, a diagnostic only, gave 3684 ms over 15 starts.
  Throughput held: 48 downloads on eight slots took 194 s capped against 192 s
  uncapped. One download beside a start on a free slot cost about 300 to 475 ms over
  the free path, in a window that other test suites overlapped. Every variant stays
  outside the free path's run-to-run spread of about 200 ms, so the stop condition
  still trips. About 300 to 400 ms of the gap is the yield itself, from pending row to
  claim; about 400 ms after the claim is unexplained, and shared cache, memory bandwidth
  and storage I/O are unmeasured candidates.
- The owner decided on 2026-12-17: while a live start waits for its first picture, the
  worker pauses the running download encodes and resumes them after the start's first
  segment, or after about 10 s at most. The owner accepts the slot-yield cost on the
  last slot (about 300 to 400 ms). U11 opens once that pause has landed and one quiet
  measurement shows no other cost remains.
- The pause landed after the owner's decision. The code calls it a hold, because a
  paused download is one a yield took the slot from. While a live start's runtime is
  pending or accepted, on this worker or another, the media worker runner says `hold` on
  the slot channel of every download child it does not take a slot back from, and
  `release` once each start is ready, gone or 10 s past when the runner first saw it; a
  start past that bound holds no more. The child's native client stops the running
  command's process group with SIGSTOP and continues it with SIGCONT, and the checksum
  waits between pieces. The run keeps renewing its lease, and the execution daemon does
  not count stopped time against a command's deadline, so a held download is neither
  reclaimed as stalled nor failed as overdue; a live stream the throttle pauses gets the
  same deadline credit. Starts close together share one hold, which ends when the last
  of them is ready or past the bound. The child also ends a hold 10 s after the last
  `hold` line it read, so a lost `release`, a dead runner or a failed start cannot hold
  the work longer. Estimates run in the same download children through the same native
  client, so they are held too; no test or measurement has observed an estimate held.
  Disc-menu starts do not hold the downloads, because the runner's pending check returns
  only their ids. In the preview on the build host (2026-12-17, 20:17 to 20:33 CET, with
  the host reserved for the measurement and no other test suite running at any phase
  boundary), time to first picture with downloads on all eight slots was p50 2971 ms
  (p95 3087, sd 76, 30 starts), against 2877 ms (p95 3072, sd 133, 30 starts) on a free
  slot earlier in the same run. Of the 94 ms difference, 85 ms falls between pending row
  and claim (p50 580 against 495 ms, p95 675 against 542 ms), which is the cost of
  taking the last slot back; from the claim on, the two phases match (p50 2376 and 2381
  ms). A closing free phase gave p50 2687 ms (p95 3022, sd 213, 20 starts). Each start
  stopped the other seven downloads' commands p50 156 ms (p95 251 ms) after its pending
  row appeared, and all 210 stayed stopped p50 1.6 s, at most 2.0 s. With one download
  beside a start on a free slot, first picture took p50 2630 ms (sd 70, 30 starts),
  below both free phases; the download's command stopped p50 205 ms (p95 479 ms) after
  the pending row, for p50 1.2 s. One of those 30 stops has no recorded continue: the
  slot's next command ran 3 s later, so the process ended within one 20 ms sampler poll
  of its continue or was killed while stopped, which the sampler cannot tell apart. The
  throughput phase runs no live start: 48 downloads on eight slots took 174 s, against
  194 s with the thread cap in an earlier window under other conditions, so the hold
  cost no throughput. Taking the last slot back is the only cost left, and the owner
  accepted it.

### U9. Rate control and the budget loop

**Goal:** downloads hit their average rate within 5% and stay under their target size by at most 2%, and the quality mode maps named levels per encoder.

**Requirements:** R2, R7.

**Dependencies:** U7.

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/Download/DownloadRateControl.php` (the table and budget arithmetic)
- `src/Transcode/Infrastructure/FFmpeg/Download/QualityLevels.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadRateControlTest.php`, `DownloadBudgetMediaTest.php`

**Approach:** KTD8. The budget arithmetic is a pure function of the plan, the chunk records and the measured non-video bytes, so a resume recomputes it. The overhead model is a function of frame and audio-frame counts.

**Patterns to follow:** `VideoProcessingRules::rateControlFlags` (shape only; nothing is shared with the streaming table).

**Test scenarios:**
- The budget after a chunk that overshot by 10% lowers the remaining chunks' budgets so that the plan's total holds.
- A last chunk that leaves the file 3% over target is encoded again lower. A file still over after two retries fails with `target_exceeded`.
- On generated 10-minute fixtures with each software encoder, the average-bitrate mode lands within 5%, and target size within +2% and not below 90%.
- SVT-AV1 gets no `-maxrate` in any mode.
- No download argv contains the bitrate multiplier.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadRateControlTest.php tests/Unit/Transcode/Infrastructure/FFmpeg/DownloadBudgetMediaTest.php`

- As landed: both tests sit in `tests/Unit/Transcode/Infrastructure/FFmpeg/Download/`, beside U7's. The overhead model replaces KTD8's flat 0.73 KB/s index figure with 10 bytes per interleaved run per audio track, Σ 10 × min(video frames, track packets), measured on FFmpeg 8.1 under 4 GiB; the flat figure counted the chunk and audio files' own indexes twice. Quality levels are the ints 1 to 5, STANDARD each encoder's default, with entries for the software encoders and VAAPI only, because `DownloadVideo` refuses NVENC, QSV and AMF until U20 measures them; that a lower VAAPI QVBR value means higher quality on Mesa is assumed. The caller (U8's job) passes each audio file's bytes and packet count, because `OfflineMuxer::chunkHeader` probes video only, and holds the previous attempt's `ChunkRate` and bytes for `retryRate()`; a resume in the middle of a retry needs the retry count persisted. The retry path ran on unit fixtures only, not on real media.

### U10. Estimates: samples, ratio and VMAF

**Goal:** the dialog gets a rate-mode estimate at once, and a measured quality-mode estimate with a perceptual score within minutes.

**Requirements:** R7, R10; F1.

**Dependencies:** U1, U5, U8, U9.

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/Download/` (`SampleEncoder`, `VmafScorer`, `SourceVideoBytes`)
- `src/Download/Application/Service/DownloadEstimator.php`
- the estimate routes in `DownloadController`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/VmafScorerMediaTest.php`, `tests/Functional/Download/DownloadEstimateTest.php`

**Approach:** KTD9.
- An estimate run is a download work item: it is admitted, yielded and resumed like a download, and keeps its finished samples.
- U10 adds the `sampling` stage to U8's executor (KTD11): a quality-level download with no cached estimate runs the same samples first, caches the result, writes it to the row and reserves storage from it.
- The answer carries the predicted bytes, the model name, the mean and 5th-percentile scores, the sample count, and the basis of the score.
- When the server is busy, the answer says the estimate is waiting for a free slot, with its position.
- HDR-kept output is scored on copies tone-mapped by the software chain, with the same settings on both, until U22 moves the scoring to libplacebo. The answer labels both an SDR approximation (Owner Decision 10).
- The scorer never hands libvmaf frames below a model's minimum: FFmpeg 8.1 crashes (exit 139, "SpEED: image too small") instead of failing when `vmaf_v1.0.16_5d0h` scores fewer than 266 lines or `_3d0h` and `_1d5h_2160` fewer than 160 (measured by U1; widths were tested only for 5d0h). It scales both inputs up to the floor, or refuses the sample, and a test proves it.

**Patterns to follow:** U8's executor; `HardwareCapabilitiesProber`'s PSNR read (`:418-432`) for parsing filter output.

**Test scenarios:**
- A bitrate-mode request answers 200 with a computed size and no score.
- A quality-mode request answers 202, then completes with a size and a `vmaf_v1.0.16_3d0h` score for a desktop screen class, and `_5d0h` for a tablet.
- A 22-minute episode takes 6 samples, and a 2-hour film 10.
- A repeat request for the same selection returns the cached result.
- A second request by the same member replaces the first pending one.
- An HDR source with SDR output is scored against the tone-mapped source.
- An HDR-kept estimate carries a score labelled an SDR approximation.
- A live start yields an estimate run, which completes later with all samples.
- A quality-level download created without an estimate shows stage `sampling`, then its measured size, and reserves 2.2 × that size before its audio encode. A yield during `sampling` keeps the finished samples.

**Verification:**
- `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/VmafScorerMediaTest.php`
- `php scripts/test.php run functional tests/Functional/Download/DownloadEstimateTest.php`
- `composer openapi`

- As landed: a 22-minute episode takes 6 samples, a 2-hour film 10 and a 4-hour cut 12;
  samples hold whole GOPs, so a short title with coarse GOPs gets fewer than 6, and the
  5th percentile is pooled over every scored frame. VMAF pairs frames by timestamp, so
  both inputs are retimed with `settb=1/25,setpts=N`: `setpts=PTS-STARTPTS` mispaired
  one frame in five when a Matroska source (millisecond time base) met an MP4 sample,
  and those frames scored about 45. Sample records keep `JSON_PRESERVE_ZERO_FRACTION`,
  so a score of 100.0 reads back as a float. The sampling stage scores with the desktop
  model (3d0h) and takes a fresh cached result for its sample key under any model. The
  retry count stays in the chunk manifest, not the database. The reservation of
  2.2 × the estimate is written without U11's admission check. The index cache lives
  under `downloads/sources/` without expiry and estimate samples under
  `downloads/estimates/<id>`, both for U12's purge. Answering an ended estimate with
  another member's result stamps its `updated_at`, which extends its freshness.
  Subtitles and burn-in are not in estimate requests. A disc title's source pin holds
  its hash and size only. Open: a Matroska source's copied AAC track with no known rate
  is priced at the 192 kb/s conversion rate (measured +25.4% on a test file, all of it
  audio; the fix is per-stream audio byte totals in the source pass); two cold-cache
  estimates of one source both run ffprobe; and a quality download without an estimate
  reads its source twice, for the sample index and for the chunk plan.

### U11. Download requests and lifecycle

**Goal:** a member starts, lists, monitors, cancels and retries downloads through the API, within their caps and the storage limit.

**Requirements:** R1, R10, R13, R14, R15, R18, R19, R24.

**Dependencies:** U4, U5, U8 (its latency measurement passed), U10 (the encode path with rate control and the `sampling` stage).

**Files:**
- `src/Download/Interface/Controller/DownloadController.php` (create, list, show, cancel, retry)
- `src/Download/Application/Command/` and handlers
- `src/Download/Application/Service/StorageAdmission.php`
- `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php` route lines (lead, after batch seven)
- `openapi.json` and `ui/web/src/shared/api-client/gen/` (lead)

**Approach:** KTD2, KTD11 (reservation and the storage wait) and KTD14.
- Create validates the selection against U5's choices, re-checks eligibility and `download.max_active`, pins the source, and stores the row `queued`.
- A repeated `requestId` returns the existing row with 200.
- Cancel in `queued`, `preparing` or `paused` signals a running child through its row, and the purge removes the work directory.
- Delete of a `ready` or `fetched` row moves it to `cancelled` and frees its storage.

**Patterns to follow:** `DeliveryRequest.requestId`, `src/Party/Interface/Controller/` (admin parity markers), `AbstractResource::from()`.

**Test scenarios:**
- Create answers 201. A repeat with the same `requestId` answers 200 with the same row.
- A member at `download.max_active` gets 409 `active_limit`.
- A member with the permission off gets 403 `downloads_disabled`.
- A guest gets 403.
- Covers AE6: with reservations and unfetched files filling the limit, a new download stays `queued` with `storage`, and no file is removed.
- The list shows queue positions, paused first, then by creation.
- Cancel of a preparing row stops its child, and the row ends `cancelled` with `member`.
- Retry of a failed row whose pins hold re-queues the same row.
- A rate-mode download reserves 2.2 × its computed size before its first encode, and a quality-level one reserves from its estimate (U10).
- A delegated token with the `library` scope reaches every route except the admin ones. `ScopeRouteInventoryTest` passes.
- `OpenApiSpecTest` documents every route.

**Verification:**
- `php scripts/test.php run functional tests/Functional/Download/`
- `php scripts/test.php run unit tests/Unit/Auth/Infrastructure/Security/OAuth/ScopeRouteInventoryTest.php`
- `composer openapi`
- `cd ui/web && yarn generate:check`

- As landed: the five routes are `download_create`, `download_list`, `download_show`,
  `download_delete` and `download_retry`, all under the `library` scope. A create body
  names the device by its public ID (`deviceId`) beside the capabilities the choices
  check, and carries the client's `requestId`, a UUID. A refused member gets 403 before
  the device is checked; a device that is not the member's gets 422 `unknown_device`.
  `download.max_active` and `download.storage_limit_gb` are enforced, the latter in
  units of 1024³ bytes.
- Admission (`StorageAdmission`): a conversion reserves 2.2 × its computed size in the
  bitrate and size modes. A quality level reserves from a result its samples got within
  30 days, copied to the row, or reserves nothing until its work child measures it and
  admits it again through `admitMeasured()`, which replaces the executor's direct
  `recordEstimate()`. The queue is strict: a download waits for storage while one
  queued before it does. Usage is the reservations of admitted conversions (queued for
  a slot, preparing or paused) plus the files of `ready` and `fetched` ones; Originals
  count for nothing. A reservation over the limit alone fails the download
  `server_storage_full`, and create still answers 201. Free space is read at
  `CONVERT_STORAGE_PATH`; a failed read holds nothing back. Downloads waiting for
  storage are admitted again in a transaction of their own, before a create, a retry or
  a measured admission and after a cancellation, so no transaction that inserts a
  download holds another download's row. A completion, a failure and U12's purge do not
  admit waiting downloads yet; U12 adds that call.
- An Original starts `preparing` at stage `checksum`, takes no slot and reserves
  nothing. Nothing advances it until U12's checksum handler.
- Retry: a failed download whose source pin still holds is queued again as the same
  row, at the back of the queue (200). A changed source gets a new download of the same
  selection under the request ID `retry:<public id>` (201; a repeat answers 200). The
  device's capabilities are not stored, so the new download is not checked against the
  choices again.
- Delete cancels a queued, preparing, paused, ready or fetched download under its row
  lock; a work child stops at its next fenced write (progress, encoder pin or the
  10-second lease renewal). An ended download is answered as it stands.
- The list is newest first and unpaginated. `queuePosition` counts every member's
  waiting downloads, paused first, then by `queued_at`, and a download waiting for
  storage counts within the storage queue.
- Left out: subtitles in the create request (the choices name tracks by key, the
  selection stores stream indexes, and U8's encode carries none), an out-of-space error
  during an encode (it needs an `OfflineEncodeError` case), and title fields in the
  resource.
- Open: `storageInUse()` and the storage-queue queries have no partial index, so they
  scan `offline_downloads` under the admission lock; the list looks up each distinct
  video through the Catalog port one at a time. No test runs two writers at once, so
  the lock order (member, then admission, then rows) is reasoned, not tested.

### U12. Transfer, fetch confirmation, purge and the sweep's budget

**Goal:** a device fetches a finished file with resume, confirms it, and the server frees the file after the grace period. Neither downloads nor non-unit directories count against the streaming cache budget.

**Requirements:** R3, R14, R15, R16.

**Dependencies:** U11.

**Files:**
- `src/Download/Interface/Controller/DownloadTransferController.php`, `src/Download/Infrastructure/Transfer/TransferToken.php`
- a read-only Auth port for the current access token's refresh token chain and whether a chain is live, with its `src/Auth` adapter (lead, after batch seven) and its `deptrac.yaml` layer
- `src/Download/Application/MessageHandler/ComputeOriginalChecksumHandler.php`
- `src/Download/Interface/Console/DownloadPurgeCommand.php` (`app:download:purge`, schedulable) and its `scheduled_jobs` seed in the migration (lead)
- `config/packages/security.yaml` (lead), `tests/Integration/SignedDeliveryFirewallTest.php` or a sibling
- `src/Transcode/Infrastructure/Storage/SegmentFileResolver.php`, `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php`

**Approach:** KTD11 and KTD12. The transfer controller follows `OriginalMediaController::file()` (`:302-313`) for headers and `ownScope` (`:259-280`) for the per-request check, with an explicit strong ETag rather than `setAutoEtag()`, which hashes the whole file on every response.

**Patterns to follow:** `src/Media/Interface/Controller/OriginalMediaController.php`, `packages/swoole-bundle/src/Bridge/Symfony/HttpFoundation/SwooleBinaryFileResponse.php`, an existing `SchedulableCommandInterface` command and its seed.

**Test scenarios:**
- A ranged `GET` answers 206 with `Content-Range`. `If-Range` with the ETag answers 206, and with a stale ETag answers 200 with the full file. An unsatisfiable range answers 416.
- `HEAD` carries `Accept-Ranges`, ETag, Last-Modified, `Repr-Digest` and the attachment name.
- `HEAD` for a non-ASCII title (`Amélie (2001)`) and for a title with `/` and `%` answers 200 with an ASCII `filename` and a UTF-8 `filename*`.
- A wrong token answers 403. A token of an older transfer generation answers 403. An expired or released row answers 410.
- A URL issued to a session answers 403 after that member's password change, after the issuing client's revocation and after logout. The app's re-read of the resource then returns a working URL.
- The access log record of a transfer request carries `token=[redacted]` in its message and in its `url` field.
- A range request after the owner lost library access through a library deletion answers 403 until the purge releases the row.
- An Original download streams the library file. A changed library file answers 409 `source_changed`.
- A confirm with the right checksum moves the row to `fetched` with `purge_after` = now + grace. A repeat answers 200, a wrong checksum 422, and a cancelled row 410.
- The purge removes files past their grace period, files of cancelled rows and directories without rows, and leaves ready and fetched-in-grace files.
- The cache sweep's budget ignores `downloads`, `encoder-qualification`, `qol-state`, `subtitle-assets` and `timeline-previews`, and still deletes video units by TTL and LRU.

**Verification:**
- `php scripts/test.php run functional tests tests/Functional/Download/DownloadTransferTest.php tests/Integration/SignedDeliveryFirewallTest.php`
- `php scripts/test.php run unit tests/Unit/Transcode/Application/CommandHandler/`
- `CommandDocsCoverageTest`

- As landed: the transfer route is `GET`/`HEAD /api/downloads/{download}/file?chain=&token=`, public in security.yaml and `ScopeRouteMap`, with an HMAC-SHA256 capability under `STREAM_URL_HMAC_SECRET` over `download:<public id>:<transfer generation>:<chain>`. `DownloadResource::transferUrl` is present only while the row is `ready` or `fetched` and the request authenticated with an access token whose sign-in session has a chain; `DownloadTransfer` re-checks the token, state, live session, eligibility and, for an Original, the source pin on every request. A changed library file answers 409 `source_changed`; a stale token or ended session answers 403; a row that no longer holds a file answers 410. The response sets a strong ETag from the file's SHA-256, Last-Modified from `ready_at`, `Repr-Digest`, an attachment name with an ASCII fallback, and supports ranged GET and `If-Range` through `SwooleBinaryFileResponse`.
- Fetch confirmation is `POST /api/downloads/{download}/fetched {sha256}`: a matching checksum moves a ready row to `fetched` with `purge_after` from `download.grace_hours`; a repeat keeps that deadline, a mismatch stays 422, a non-ready row 409 `not_ready`, and an ended row 410. Originals start at stage `checksum`: the create handler queues a signed `ComputeOriginalChecksum` message after the transaction commits, and its handler claims a lease, hashes the library file in 8 MiB pieces while renewing and recording progress, re-checks eligibility and the source pin, and completes or fails the row with `source_changed` / `source_unavailable`. Retrying a failed Original queues its checksum again.
- `app:download:purge` runs `PurgeDownloadsCommand` inline and a seeded `scheduled_jobs` row runs it every 15 minutes. It expires fetched rows past their grace, releases ready rows after `download.unfetched_days` or when their video is gone, removes ended rows' files under row locks, removes orphan download and estimate directories once unchanged for an hour (estimates after a minute), drops source indexes after 30 days, re-queues unclaimed Original checksums after 15 minutes, and admits storage waiters after its transactions. `DownloadJobExecutor` also re-admits storage waiters when a download ends or becomes ready. The migration renumbers to `Version20261220170000` to remain after the existing migration history; it adds the transfer/purge indexes and the schedule. The cache sweep now ignores `downloads`, `encoder-qualification`, `qol-state`, `subtitle-assets` and `timeline-previews` in both directory listing and size accounting.
- Transfer authorization uses `SignInSessionsInterface`: a chain is live while it holds an unconsumed, unexpired refresh token for an enabled, in-epoch account and a non-revoked client, so access-token rotation keeps URLs working and logout, password change from another session, client revocation and refresh reuse end them. The signed-in-devices command constructor now has an application-layer `forChain()` factory so the controller no longer imports Auth Domain; the audio-track inventory port is a published Catalog contract in deptrac.
- Open: a transfer URL is not checked against a production-firewall integration test separate from the functional suite; `SignedDeliveryFirewallTest` covers other signed routes and `DownloadTransferTest` covers logout, revocation and password-change expiry through the test firewall.

### U13. Device presets

**Goal:** a member saves, renames, deletes and defaults presets per device, and starts a download from one in one action.

**Requirements:** R9, R24.

**Dependencies:** U4, U5, U11 (the create handler it extends).

**Files:**
- `src/Download/Interface/Controller/DownloadPresetController.php`
- `src/Download/Infrastructure/Doctrine/DownloadPresetRepository.php`
- the create handler's preset path

**Approach:** KTD15.
- Setting a default clears the previous one in the same transaction. The partial unique index backs this up.
- The preset routes check device ownership through `DeviceOwnershipInterface`.

**Patterns to follow:** `src/UserPreference/Infrastructure/EqOutputAssignmentAdapter.php`.

**Test scenarios:**
- Two presets with the same name on one device conflict with 409. The same name on two devices is fine.
- Marking a second default unmarks the first.
- A preset of another member's device answers 404.
- Starting from a 2160p preset on a 1080p source starts a 1080p download.
- A preset saved with audio languages Danish then English starts with the English track on an item without Danish audio, and with no subtitles on an item without its subtitle language.
- Starting from an HEVC preset on a device that no longer decodes HEVC answers 409 with `device_cannot_decode`.
- Forgetting the device removes its presets.

**Verification:** `php scripts/test.php run functional tests/Functional/Download/DownloadPresetTest.php` and `composer openapi`.

- As landed: four routes under `/api/devices/{deviceId}/download-presets` and the
  `library` scope manage a device's presets: `download_preset_list`,
  `download_preset_create`, `download_preset_update` and `download_preset_delete`.
  Update is a `PATCH` of `name`, `isDefault` or both; delete answers 204. A device that
  is not the member's answers 404, and so does a preset of another device. A name is
  trimmed and has 1 to 64 characters; a name the device already has answers 409
  `name_taken`. A resolution that is neither `source` nor a ladder tier, a codec that
  downloads are not encoded to, or a quality level above 5 answers 400.
- Preset writes are serialized by a transaction-scoped advisory lock per member and
  device. A new preset is inserted unmarked, and only then is the previous default
  unmarked and the new one marked. The insert's foreign keys take their key-share locks
  on the device and user rows before any preset row is locked, which is the order a
  deletion's cascade takes
  ([a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md](../solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md)).
  U4's schema already holds presets, so U13 adds no migration.
- A start sends `presetId` in place of `selection` to `POST /api/downloads`; a request
  that names both or neither answers 422. The checks run in this order: a repeated
  `requestId` (200), a refused member (403, `downloads_disabled` included), a device that
  is not the member's (422 `unknown_device`), a preset that is not the device's (422
  `unknown_preset`), a choice the preset cannot have (409 with the choice's reason), and
  an unreadable source (404). The download then joins the queue as a selection's does.
- A preset's resolution is a ceiling. A source whose frame's reference tier is at or
  below the ceiling keeps its own frame, named `source` or by the tier of that frame,
  such as `1080p` for 1920x1080. A larger source takes the ceiling's tier. A tier
  refused as `above_source` or `user_cap` gives way to the next one down. Any other
  refusal answers 409, including `quality_policy`, and `server_cannot_encode` for a
  Dolby Vision profile 5 source larger than lavapipe converts.
- Each audio language takes one track in that language, the default one first, in the
  preset's order. Languages are compared after `SubtitleLanguage::normalize`, so `dan`
  matches `da`. An item with none of the languages takes its default track, or else its
  first. A preset that keeps HDR makes an SDR download of an SDR source; on an HDR
  source, a device that cannot show HDR answers 409 `device_cannot_decode`.
- Left out: subtitles. A preset stores its subtitle language and burn-in flag, but a
  start carries no subtitles, because neither the create request nor the encode carries
  any yet (U11). The scenario "no subtitles on an item without its subtitle language"
  therefore holds only because no start carries subtitles. A preset is always a
  conversion, as U4's `PresetChoices` requires.
- Open: no test runs two writers on one device at once, so the lock order is reasoned,
  not tested.

### U14. Revocation and release

**Goal:** revoking a member's permission or library access cancels their queued, preparing and paused downloads at once. A finished file they can no longer fetch is released, and the files on their devices are untouched.

**Requirements:** R15, R17, R20.

**Dependencies:** U11, U12.

**Files:**
- `src/Shared/Application/Port/LibraryAccessRevocationParticipantInterface.php`, `UserSettingChangeParticipantInterface.php`
- `src/Library/Application/CommandHandler/RevokeLibraryAccessHandler.php`
- `src/UserPreference/Application/CommandHandler/SetUserSettingHandler.php`, `ResetUserSettingHandler.php`
- `src/Download/Infrastructure/Revocation/` (the two participants)
- the purge's re-evaluation of ready rows

**Approach:** KTD13. The Library and UserPreference handlers call every tagged participant after their write, inside their transaction where one exists. Each participant writes only Download rows. Ready and fetched rows that fail the check move to `released` (Owner Decision 3).

**Patterns to follow:** `src/Shared/Application/Port/AccountDepartureParticipantInterface.php` and `DeleteUserHandler`'s participant loop.

**Test scenarios:**
- Covers AE8: a member with two queued downloads and three fetched ones loses the permission. Both queued rows are `cancelled` with `permission_revoked`, the three server copies are `released`, and new creates answer 403. The desktop's manifest keeps the three files (U17 test).
- A video reachable through two libraries keeps its download when one library is revoked.
- `app:user:setting` setting `download.allowed` false cancels as the HTTP route does.
- Resetting the setting to its default lets new downloads start. Cancelled rows stay cancelled.
- Deleting a library releases the affected ready rows at the next purge.

**Verification:**
- `php scripts/test.php run functional tests/Functional/Download/DownloadRevocationTest.php`
- `php scripts/test.php run unit tests/Unit/Library/ tests/Unit/UserPreference/`
- `composer deptrac`

- As landed: Library and UserPreference call tagged `libraryAccessRevoked` and
  `userSettingChanged` participants inside a `TransactionPortInterface` transaction after
  their write. Download's participants lock the member's `offline_downloads` rows in ID
  order and re-run `DownloadEligibility::refusalForDownload()` for rows still in work or
  holding a file; failing active rows are cancelled with the refusal's reason and held
  files are released. The purge re-evaluates both `ready` and `fetched` rows in ID-keyed
  `FOR UPDATE SKIP LOCKED` batches before removing directories, and its `released` count
  and outcome wording include rows released for lost eligibility. The existing download
  fixtures grant the member the video's library so their rows remain eligible.

### U15. Admin surfaces

**Goal:** an administrator sees who holds download storage and in which states. A super admin grants, revokes and caps downloads per user. The screen says that files on devices stay.

**Requirements:** R18, R20.

**Dependencies:** U14.

**Files:**
- `src/Download/Interface/Controller/AdminDownloadController.php` with `#[CliCounterpart]`
- `src/Download/Interface/Console/DownloadListCommand.php` (`app:download:list`) and `DownloadDiscardCommand.php` (`app:download:discard`, Owner Decision 3)
- `docs-book/part-1-operator-guide/commands/app-download-*.md`
- `ui/web/src/features/admin/components/users/DownloadPermissionItem.tsx`, the caps items, and an admin downloads list under admin media

**Approach:**
- The list shows holder, title, device, state, reason, size and age, with storage use against the limit.
- Discard cancels a queued, preparing or paused row with `admin`, or releases a ready or fetched one, and frees its storage. The CLI runs it inline.
- The user items copy `HostingPermissionItem` and state that files already on devices stay.
- `.agents/rules/admin-cli-parity.md` and `.agents/rules/frontend.md` apply, as does `ui/DESIGN.md`.

**Patterns to follow:** `ui/web/src/features/admin/components/users/HostingPermissionItem.tsx`, `ui/web/src/features/admin/hooks/use-users.ts:123`, an `AdminCommandSupport` command.

**Test scenarios:**
- A plain admin can list, and only a super admin can change permission and caps.
- `app:download:list` prints what the route returns.
- Discard frees storage, and a queued download then starts.
- The permission toggle's text mentions that files on devices stay, and a component test checks it.

**Verification:**
- `php scripts/test.php run functional tests/Functional/Download/AdminDownloadTest.php`
- `AdminCliParityTest` and `CommandDocsCoverageTest`
- `cd ui/web && yarn typecheck && yarn lint && yarn test`

- As landed: `GET /api/admin/downloads` lists every member's downloads newest first with
  holder public ID and name, video public ID and title, device, state, reason, size and
  age; its `meta` carries `storageInUseBytes` and `storageLimitBytes`. `DELETE
  /api/admin/downloads/{download}` locks any member's download `FOR UPDATE`, cancels work
  with `admin`, releases a ready or fetched file, and admits downloads waiting for the
  storage after the transaction commits. Both routes require `ROLE_ADMIN`, are marked
  first-party in `ScopeRouteMap`, and pair with `app:download:list` and
  `app:download:discard`; the command pages sit in the operator guide. The web admin
  media tabs gain a Downloads list with storage use, state and reason labels, and a
  confirmed discard action; the super admin user action menu gains the download toggle
  and the highest-resolution and active-download caps, with the toggle saying files on
  devices stay. The admin list samples under the existing `admin-media` live family until
  `offline_downloads` joins live capture. Pre-existing gate gaps exposed by the full
  unit and web runs were also closed: the movie artwork routes joined the first-party
  and mutation route inventories, and the companion pairing read and typography joined
  session live coverage and the type roles.

### U16. Desktop runtime for downloads

**Goal:** the desktop app can decode HEVC and HDR where the hardware allows, switch audio tracks in a local file, and play downloaded files through a scoped scheme.

**Requirements:** R2, R5, R21.

**Dependencies:** none. Owner Decision 7 settles the GPU change.

**Files:**
- `ui/electron/src/main/flags.ts`
- `ui/electron/src/main/windows/main-window.ts`
- `ui/electron/src/renderer/bootstrap.ts` (`contentSecurityPolicy()`)
- `ui/electron/src/main/protocols/baander-media.ts`
- `ui/electron/tests/runtime-smoke.mjs`, `ui/electron/tests/ipc-security.test.ts`

**Approach:** KTD16. The scheme handler resolves a download id through the manifest service (U17 provides it; U16 lands it with a stub) and refuses anything else.

**Patterns to follow:** the existing `baander` protocol registration (deep links), the runtime smoke test.

**Test scenarios:**
- The smoke test finds no `disable-gpu` switch. With the setting off, `app.disableHardwareAcceleration()` is called.
- A generated MP4 with two AAC tracks reports two `audioTracks`, and switching changes the active track.
- A `baander-media:` request with `Range` answers 206 for a manifest file, and refuses a path outside the downloads folder.
- The CSP allows `media-src baander-media:`.

**Verification:** `cd ui/electron && yarn tsc && yarn test && yarn test:smoke`.

- As landed (7eade5fd8): the start flags no longer pass `disable-gpu`. A "Desktop app"
  section in Settings, shown only in the desktop app, turns hardware acceleration off.
  The value lives in `config.json`, defaults to on, and takes effect at the next start
  through `app.disableHardwareAcceleration()`. The main window enables
  `AudioVideoTracks`, the content policy allows `media-src baander-media:`, and both
  privileged schemes register in one `registerSchemesAsPrivileged` call.
- The scheme serves `baander-media://download/<public id>`. The id must match
  `PublicId`'s 21-character pattern. `DownloadFiles.fileFor(id)` names a folder and a
  file. The file's real path, with symlinks resolved, must lie inside the folder's
  real path, and the file must be a regular file. Anything else answers 404, and a URL
  that names no single id is refused before the lookup. A single range answers 206, a
  start past the end 416, and only GET is served. U17 implements
  `fileFor`, which returns `{ folder, path }`, both absolute. Until then
  `NO_STORED_DOWNLOADS` resolves no id. In the web client, `createMediaElementSource`
  runs only on the music player's two `Audio` elements (`use-audio-playback.ts`), so
  the video player U19 reuses sends no audio through Web Audio. While that holds,
  playing from the scheme needs no CORS privilege.
- The smoke test plays a two-AAC-track fixture from the scheme with a 206 answer and
  sees both `audioTracks`. Switching tracks moves the loudest tone from 440 Hz to
  2 kHz. That check plays from a blob URL, because Web Audio receives media from
  another origin as silence.
- A follow-up corrects the smoke harness. With `ozone-platform-hint=auto`, Chromium
  chose Wayland whenever `WAYLAND_DISPLAY` and `XDG_SESSION_TYPE=wayland` were set. On
  the build host the windows therefore opened on the developer's session, with a
  2133x1200 primary display, instead of Xvfb's 1280x800. On Xvfb itself Chromium has
  no GPU, and `app.isHardwareAccelerationEnabled()` is false with the setting on, so
  the old check failed there (`false !== true`). The harness now drops both variables,
  asserts the Xvfb screen size, and tells the two starts apart by the `disable-gpu`
  switch that `app.disableHardwareAcceleration()` adds. A build whose start skips that
  call fails with "the setting turns the GPU off".
- Decoding, measured on 2026-12-17 on the build host. The run used the installed
  Electron 45.4.1 (Chrome 156.0.8078.100); `yarn.lock` pins 45.7.0. It ran in a
  Wayland session with the RX 9070 XT (PCI 1002:7550), Mesa 26.2.8, libva 2.24 on the DRM
  render node and `radeonsi_drv_video.so`. The shipped start flags and scheme handler
  served a bare hidden window, not the built app.
  - Five 1080p fixtures played from the scheme through `VaapiVideoDecoder`, with
    `kIsPlatformVideoDecoder` true: H.264, HEVC Main, HEVC Main 10 PQ with HDR10
    metadata, HEVC Main 10 HLG and AV1 10-bit PQ. The GPU process's amdgpu `fdinfo`
    counted 70 to 115 ms on its `enc` engine per 2 s of playback. With acceleration
    off, the GPU process still held two DRM clients, and the engine counted nothing.
  - With acceleration off, H.264 decoded in `FFmpegVideoDecoder`, AV1 in
    `Dav1dVideoDecoder`, and every HEVC file failed with media error 4. Turning the
    setting off therefore stops HEVC playback, including HEVC downloads; the
    setting's description does not say so. On Xvfb, Chromium falls back to software,
    and HEVC fails the same way.
  - `decodingInfo` reported HEVC Main and Main 10 supported and power-efficient, with
    PQ at 1080p and 2160p and with HLG. It reported Dolby Vision `dvh1.05.06`
    unsupported. The AV1 HDR result constrains U18's probe.
  - Not verified: HDR output, because `(dynamic-range: high)` was false and the
    screen reported 24-bit colour; 2160p playback; X11 sessions; Windows and macOS;
    Electron 45.7.0.

### U17. Desktop download service

**Goal:** the main process keeps the device identity, the manifest and the files, transfers with resume, verifies, and reads tracks and chapters for the offline player.

**Requirements:** R16, R21, R23.

**Dependencies:** U12, U16.

**Files:**
- `ui/electron/src/main/services/downloads/` (`DeviceIdentity`, `DownloadManifest`, `TransferEngine`, `Mp4TrackReader`, `OfflineProgressQueue`)
- `ui/electron/src/ipc/modules/downloads.ts`, `ui/electron/src/preload/bridges/downloads.ts`
- `ui/web/src/types.d.ts`
- `ui/web/src/features/session/utils/device-id.ts` (read from the bridge when present)
- `ui/electron/package.json` (mp4box, lead)

**Approach:** KTD17. The IPC surface:
- list downloads with sizes, the folder total and free space;
- start a transfer from a capability URL;
- pause and resume a transfer;
- delete;
- reveal in the folder;
- read the manifest's tracks and chapters;
- enqueue and drain progress.

Every handler validates its input, per the existing IPC security test.

**Patterns to follow:** existing modules in `ui/electron/src/ipc/modules/` and bridges in `ui/electron/src/preload/bridges/`.

**Test scenarios:**
- The device id survives clearing renderer storage. The first start adopts the renderer's id.
- A transfer interrupted at 40% resumes with `If-Range` from 40% after an app restart. A changed ETag restarts from zero.
- A transfer from an HTTPS origin whose certificate chains to a CA that only the operating system trusts completes.
- Titles `Face/Off (1997)`, `../../escape` and `CON` produce file names inside the downloads folder, and a second download of the same title gets a numeric suffix instead of overwriting the first.
- After the folder setting changes, existing downloads still play from their old paths, and new ones go to the new folder.
- A SHA-256 mismatch marks the file failed and keeps the `.part` file for a retry.
- Low free space pauses the transfer with a reason.
- Manifests of two accounts on the same server stay apart. A replay drains only the signed-in account's queue.
- A file deleted from the folder shows as missing.
- Track reading yields WebVTT cues and chapter times from a U7 fixture.

**Verification:** `cd ui/electron && yarn tsc && yarn test`.

- As landed: `ui/electron/src/main/services/downloads/` holds `DeviceIdentity`,
  `DownloadManifest`, `TransferEngine`, `Mp4TrackReader`, `OfflineProgressQueue`,
  `DownloadService`, the Electron `net` request adapter and shared types. Identity and
  the per-account manifest live under `userData/downloads/`; the renderer adopts its
  legacy localStorage id through the synchronous `claimDeviceId` bridge and keeps the
  main-process id after clearing storage. Transfers write into `<videos>/Baander` by
  default, or the folder chosen through `setFolder`, with `Range` and `If-Range`
  resumes, `.part` files, streaming SHA-256 verification, free-space checks through
  `statfs`, and `mp4box` reads of audio, `mov_text` WebVTT cues and chapter tracks at
  completion. The bridge exposes list, start, pause, resume, delete, reveal,
  read-tracks, enqueue/drain/ack/discard progress, get/set folder and change events;
  every async handler takes validated input and the sync id handler requires a trusted
  window. The engine defaults to Electron's `net.request` on the default session, so
  HTTPS uses Chromium's OS certificate store; that OS-CA path was not separately
  exercised by the Node tests. Checks run: `yarn tsc`, `yarn test` (131 tests passed),
  `yarn build`; web `yarn typecheck`, `yarn lint` (0 errors) and device-id tests.

### U18. Desktop download UI

**Goal:** a member opens Download on a movie, an episode or a disc title in the desktop app, sees the choices and the estimate, saves presets, and follows each download's state.

**Requirements:** R1, R2, R4, R5, R7, R8, R9, R13, R23; F1.

**Dependencies:** U10, U11, U13, U17.

**Files:**
- `ui/web/src/features/downloads/` (capability probe, `DownloadDialog`, `PresetPicker`, `DownloadsPage`, hooks on the generated client, the `downloads` live subscription)
- the `downloads` live family, moved here from U4: `LiveFamily`, `ui/web/src/shared/live/protocol.ts`, `protocol.json`, a migration with `query_live_capture_row` triggers on `offline_downloads` (state, stage, reason, progress and file bytes; no hint for a lease renewal) and `download_estimates`, both reclassified as captured in `capture-sources.json`, and a `LIVE_COVERAGE` descriptor
- `ui/web/src/features/movies/hooks/use-movie-item-actions.ts`, `ui/web/src/features/tv/pages/TVDetailPage.tsx`, and the disc title's action surface

**Approach:**
- KTD19 and KTD14. Everything renders only when `window.BaanderElectron?.downloads` exists, so the web app gets no download UI.
- KTD19's probe sends the full AV1 codec string for each transfer function: colour fields `09.16.09` for PQ (`av01.0.08M.10.0.110.09.16.09.0`) and `09.18.09` for HLG. The short `av01.0.08M.10` defaults its colour fields to BT.709, and `decodingInfo` then reports PQ and HLG unsupported. The BT.709 reading is inferred: a full string whose transfer is PQ, asked for HLG, is refused too, and so is the reverse. Evidence from 2026-12-17, Electron 45.4.1 (Chrome 156.0.8078.100) on the build host's RX 9070 XT: the short string answered `supported: false` with `pq` and with `hlg`, and the full PQ and HLG strings answered `supported: true` and `powerEfficient: true`. A 10-bit PQ AV1 file played through `VaapiVideoDecoder`. HEVC does not have this problem: `hvc1.2.4.L120.B0` answers PQ and HLG supported without colour fields. The record is `docs/solutions/best-practices/decodinginfo-reports-av1-hdr-only-with-the-full-codec-string.md`.
- Each unavailable option shows its reason.
- The quality mode's estimate has four states in the dialog: waiting for a slot with its position, measuring, measured with size and score, and failed with a retry. Start stays disabled in the quality mode until the estimate is measured, since R7 puts the size before the start; only the preset path of Owner Decision 5 starts without it. Changing a choice requests a new estimate, which replaces the pending one (KTD9). Closing the dialog leaves the run to finish into the cache. The dialog warns when the estimate exceeds free space.
- Each item gets "Download…", which opens the dialog, and, when the device has a default preset, "Download with <preset name>", the one-action start of R9. The dialog's preset picker saves, renames, deletes and marks the default, and shows a name conflict inline.
- The downloads page shows the totals and free space, and per row:

  | Row | Shows | Actions |
  |---|---|---|
  | `queued` | the wait reason and position | delete |
  | `preparing` | the stage and its percent | delete |
  | `paused` | paused for live playback or for an estimate | delete |
  | `ready`, transfer running | transferred bytes and percent | pause transfer, delete |
  | `ready`, transfer paused | the pause reason, low space included | resume transfer, delete |
  | `fetched` or a verified local file | the size | play, reveal in folder, delete |
  | file missing | missing | fetch again inside the grace period, remove |
  | local checksum mismatch | the mismatch | retry the transfer, remove |
  | `failed` | the reason code's text | retry, remove |
  | `cancelled`, `released` or `expired` without a local file | the reason code's text | remove |

  Delete asks for confirmation. It removes the local file and the manifest entry, and calls `DELETE /api/downloads/{publicId}` while the server row is `queued`, `preparing`, `paused`, `ready` or `fetched`, so its reservation or file is freed at once. Remove drops the entry of a row the server no longer holds.
- `ui/DESIGN.md` and `.agents/rules/frontend.md` apply.

**Patterns to follow:** the AppShell's Electron gate (`ui/web/src/features/layout/components/AppShell.tsx:79`), existing admin and catalog dialogs.

**Test scenarios:**
- Covers AE3 in the UI: AV1 is shown disabled with "this device cannot play AV1".
- The probe's AV1 PQ and HLG queries carry the full codec string, with transfer 16 and 18.
- Covers AE1's dialog half: a quality-mode estimate shows size and score.
- The download controls do not render in a browser without the bridge.
- Saving a preset and starting from it sends the preset id. A 409 opens the dialog with reasons.
- Start is disabled in the quality mode while the estimate waits or measures, and enabled once it is measured.
- Deleting a `ready` row asks for confirmation, removes the local file and sends `DELETE` for the server row.
- A `downloads` live hint refreshes one row.
- The page lists totals and free space from the bridge.

**Verification:** `cd ui/web && yarn typecheck && yarn lint && yarn test`.

- As landed: the `downloads` live family captures member-scoped `offline_downloads`
  state, stage, reason, progress and file bytes and `download_estimates` state,
  reason and progress, with no hint for lease renewals; `download_presets` stays
  excluded. `ui/web/src/features/downloads/` probes device decoding (full AV1 PQ/HLG
  codec strings), resolves/registers the current device public ID, lists and follows
  downloads with a 30s queued-row refresh, opens a choices/estimate/preset download
  dialog with unavailable reasons and estimate warning, drains offline progress, and
  shows totals, free space and the per-state row actions in a desktop-only `/downloads`
  page. Movie, TV episode, extras and disc title item menus gain Download… and default
  preset start actions, and a desktop Settings link opens the page. Subtitle choices
  are editable in the dialog and stored in presets; the create-selection API has no
  subtitle fields yet. Play opens the bridge's `baander-media:` URL in a temporary
  dialog video until U19's offline player. Backend checks: unit LiveUpdates passed (37
  tests); backend InitialSchemaMigrationTest and CommittedCaptureTest passed (60
  tests). Web checks: yarn typecheck, yarn lint (0 errors, 15 existing warnings) and
  yarn test passed (437 files, 5076 tests).

### U19. Desktop offline player and progress replay

**Goal:** the desktop app plays its downloads with no connection, with the chosen tracks and chapters, and sends offline progress back when it reconnects.

**Requirements:** R21, R22; F3.

**Dependencies:** U17, U18.

**Files:**
- `ui/web/src/features/downloads/offline/` (the route outside `ProtectedRoute`, `OfflinePlayer`)
- `ui/web/src/app/` routing
- the progress replay service

**Approach:** KTD18.
- With the network down and a signed-out session, the downloads page and player still open for the account that owns the manifest. The sign-in and connection-error screens link there, and a start without the server opens it (KTD18).
- Replay sends one report per video, the latest observation, in order of observation time.

**Patterns to follow:** `ui/web/src/features/catalog/components/CinemaSettings.tsx`, `CinemaTimeline.tsx`, `ui/web/src/features/catalog/hooks/video-presentation.ts`, `ui/web/src/features/catalog/services/video-viewing-reporter.ts`.

**Test scenarios:**
- Offline with an expired session, a downloaded file plays. Its second audio track can be chosen, its subtitles show, and its chapters appear on the timeline.
- Covers AE7: an offline report observed Saturday at 40:00, sent Monday after a Sunday server position of 12:00, leaves 12:00. A component test checks the request, and a functional test in U11's suite checks the server result.
- An offline completion sends `end`. Up Next then moves to the next episode unless the server holds a newer viewing.
- A 404 replay drops the entry and the page says so.
- Started with the server unreachable, the app opens the downloads page. With manifests of two accounts, it lists both accounts first.

**Verification:** `cd ui/web && yarn typecheck && yarn lint && yarn test` and `cd ui/electron && yarn test:smoke`.

- As landed: `/downloads` and `/downloads/play/:downloadId` sit in the public routes outside
  `ProtectedRoute`; the downloads page reads the manifest accounts first (auto-opening a single
  account and asking which when several exist), plays a finished file in the browser's plain
  video element through `baander-media:`, and reuses `CinemaSettings`, `CinemaTimeline` and the
  subtitle renderer with the manifest's audio tracks, WebVTT cues and chapters. A desktop start
  probes `/live` once and opens `/downloads` when the server is unreachable; the sign-in and
  startup error screens link to it. Transfers carry the item's title kind and ID into the
  manifest so the offline player queues pause, periodic pause and completion `end` reports with
  their observed time. The signed-in account drains the manifest queue on reconnect, sends one
  report per video in observation order without `sourceGeneration`, drops a 403/404 entry and
  tells the page. The Electron bridge gains `accounts` and validates/stores title metadata.
  Checks run: `cd ui/web && yarn typecheck` passed, `yarn lint` (0 errors, 15 existing
  warnings), `yarn test` passed (439 files, 5086 tests); `cd ui/electron && yarn tsc` passed,
  `yarn test` passed (133 tests), `yarn build` passed. `tests/Functional/Download/DownloadRequestTest.php`
  and `tests/Functional/Activity/WatchedControllerTest.php` passed (28 tests); PHPStan reported
  no errors on them. `yarn test:smoke` could not launch because the Electron binary is absent in
  this checkout (`node_modules/electron/dist/electron` ENOENT).

### U20. Calibration and measurements

**Goal:** the quality levels are calibrated, and each success criterion is measured with its distribution recorded.

**Requirements:** Success Criteria; R7, R10, R12.

**Dependencies:** U8, U9, U10, U11, U22.

**Files:**
- `scripts/download-calibration/` (corpus fetch with checksums, the measurement runner; not part of any image)
- `src/Transcode/Infrastructure/FFmpeg/Download/QualityLevels.php` (calibrated values)
- the commit messages that carry the numbers

**Approach:** KTD20. For each encoder family and mode, the unit records:
- the estimate error distribution;
- target-size overshoot;
- average-rate error;
- the yield latency;
- time to first picture on the three paths, 20 runs each, in the preview;
- the operating system player checks on the platforms available, naming the ones not run.

The build host has an AMD Radeon RX 9070 XT (Navi 48, RDNA4) on `/dev/dri/renderD128` and a Ryzen 7 5800X3D, so U20 measures one hardware family, VAAPI on AMD, and libplacebo on RADV and on lavapipe (Owner Decision 11). With the worker image's Mesa 25.0.7, `hevc_vaapi` fails the live qualification on this GPU (`hardware-acceleration.md`), so the VAAPI rows cover the VAAPI encoders that pass download qualification. NVENC, QSV, AMF and VideoToolbox stay off for downloads until someone measures them on their own hardware, and so do NVIDIA's and Intel's Vulkan drivers (KTD21).

For libplacebo, the unit also records the conversion speed of a real profile 5 title on RADV and on lavapipe, its peak memory, the GPU memory a conversion holds on RADV, and the time of a 4K HDR10 quality estimate scored on lavapipe at the desktop and 4K TV screen classes.

A miss triggers the stop condition. The commit message names each hardware family and Vulkan device measured, on which host, and each one not measured, which stays off for downloads (KTD7, KTD21).

**Execution note:** the lead runs these serially in the preview. No other heavy suite runs at the same time.

**Test scenarios:**
- Each quality level's VMAF band holds across the corpus per encoder.
- The estimate stays within 15% on every corpus title, for each encoder family offered.
- Target size is never over +2%, and the average rate is within 5%.
- Time to first picture with a download or an estimate on the last slot matches the free-slot runs within their variation, also while the download is a profile 5 conversion on lavapipe or on RADV.
- A Blu-ray and a DVD title resume after a yield and join cleanly.

**Verification:** the recorded distributions in the commit message. Any hidden combination is listed there and in U21's roadmap entry.

### U21. Docs, concepts and roadmap

**Goal:** operators, developers and native-app authors can find how downloads work, and the roadmap and plans reflect what remains.

**Requirements:** R24.

**Dependencies:** U1 to U20, U22.

**Files:**
- `docs-book/part-1-operator-guide/media/offline-downloads.md` (new), `configuration/server-settings.md`, `media/hardware-acceleration.md` (download encoder families and the Vulkan devices measured, after U22's Vulkan section)
- `docs-book/part-2-developer-guide/contexts/download.md`, `development/api-reference.md` (states, reasons, the transfer contract)
- `CONCEPTS.md`: Offline download and Download preset lose "Planned"; new entries for Download slot limit, Download storage limit and Download transfer token
- `ROADMAP.md`: an entry for this plan when U1 lands, narrowed as units land; removed with the plan when U21 lands. Hardware download encoder families and Vulkan drivers that no host has measured stay as open roadmap items

**Approach:** `prose-fix` on every page. Each claim cites the code or test that holds it.

**Test scenarios:**
- The docs build passes.
- `CommandDocsCoverageTest` passes.
- Every API state and reason code in OpenAPI appears in the API reference.

**Verification:** `make docs` in the preview, `php scripts/test.php run unit tests/Unit/Docs/`, and the prose-fix audit.

### U22. libplacebo with Vulkan for downloads

**Goal:** the FFmpeg image carries libplacebo, and both runtime images carry a Vulkan loader and Mesa's drivers. Workers qualify their Vulkan devices. Downloads convert Dolby Vision profile 5, tone-map on a measured GPU, and score HDR output through libplacebo.

**Requirements:** R2, R5, R7; AE1.

**Dependencies:** U1 (the same image files and pin, edited in turn), U5, U6, U7, U10. The image half needs only U1.

**Files:**
- `docker/ffmpeg/Dockerfile` (a libplacebo stage, `--enable-libplacebo` and the profile 5 clip), `docker/ffmpeg/build-script/sources.txt` (libplacebo, its submodules and dovi_tool)
- `docker/ffmpeg/expected-capabilities.txt` (`filter libplacebo`), `docker/ffmpeg/smoke.sh`
- `docker/ffmpeg/vulkan-runtime-packages.txt` (new), installed by the FFmpeg image's builder and runtime stages, and by the application `Dockerfile`'s `base` stage (lead)
- `src/Transcode/Infrastructure/FFmpeg/Download/` (the libplacebo chain, the tone-mapping path in the command builder, the Vulkan section of `DownloadEncoderQualification`, and `VmafScorer`)
- `src/Download/Application/Service/DownloadChoices.php` (the profile 5 rule)
- `docs-book/part-1-operator-guide/media/hardware-acceleration.md` (the Vulkan section)
- tests: `LibplaceboChainTest`, `DownloadDolbyVisionMediaTest`, `DownloadEncoderQualificationMediaTest`
- `packages/baander-configuration/resources/tooling-defaults.json:59` and the `BAANDER_FFMPEG_IMAGE` tag in `.github/workflows/ci.yaml` (lead)

**Approach:** KTD21.
- The libplacebo stage builds against the glslang and Vulkan headers that the build script's stage built, or builds its own glslang from the same pinned sources. The unit picks whichever keeps the library stages parallel.
- The smoke runs a libplacebo tone map and a profile 5 reshape on lavapipe (`-init_hw_device vulkan=pl:llvmpipe`), the device every builder and CI runner has.
- The profile 5 clip is generated in the builder, with a known answer. A generated PQ BT.2020 picture is converted to IPT-PQ-c2 with the matrices the RPU declares, encoded as HEVC Main10, and given an RPU with identity reshaping (`dovi_tool generate`, then `dovi_tool inject-rpu`). A correct reshape gives back the original picture. The smoke, worker qualification and the media tests all use that clip. dovi_tool stays in the builder and enters no release image.
- The commit message records the size of both images before and after.

**Patterns to follow:** the existing builder stages, and the pre-seeded glslang submodules in `sources.txt` (`:75-78`); `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`.

**Test scenarios:**
- The gate fails a build without the `libplacebo` filter.
- On lavapipe, the smoke's PQ BT.2020 fixture tone-maps to BT.709, and the profile 5 fixture comes out BT.2020 PQ with no Dolby Vision side data left.
- Known answer: the reshaped profile 5 clip matches the original PQ picture above 40 dB PSNR, on lavapipe in the smoke and on RADV on the build host. A failure moves the pin to v7.360.1 and runs the test again.
- `ldd` of the new binary lists no Vulkan library, and both runtime images resolve `libvulkan.so.1` and the lavapipe driver. Neither image's package list holds VLC or libVLC.
- Qualification on a worker without a GPU records lavapipe. On the build host's RX 9070 XT it also records RADV, which downloads do not use until U20 has recorded its measurement.
- Covers AE1's file half for profile 5: a profile 5 source offers HDR10 on HEVC Main10 and AV1 10-bit to a device with PQ and an HDR display, SDR on every codec, and Original only to a device that declares profile 5.
- On a server whose workers have lavapipe only, a 2160p profile 5 source offers converted output up to 1080p, and 2160p carries `server_cannot_encode`.
- On a server where no worker records a libplacebo device, the profile 5 choices keep `dolby_vision_profile`, and a profile 5 download fails with `encoder_unavailable`.
- A profile 8.1 fixture encodes its base layer, with `apply_dolbyvision=0`, on the libplacebo path and on the software chain alike.
- A profile 5 fixture with a corrupted RPU fails with `encode_failed` and writes no chunk.
- On the build host, one chunk encodes on each command shape: RADV derived from the VAAPI device into `h264_vaapi` through `hwupload=derive_device=vaapi`, and lavapipe into a software encoder. Each command names one filter device.
- A resume on a worker with another tone-mapping path discards the closed chunks and starts again.
- HDR-kept output is scored on libplacebo tone-mapped copies, and the answer labels the score an SDR approximation.
- An HDR10 fixture that carries HDR10+ metadata, scored against a lossless HDR10 copy of itself without it, scores at least 99, so both copies take the same tone curve. The same holds for the profile 5 fixture against its lossless HDR10 conversion.

**Verification:**
- `ffmpeg.yaml` passes on the branch, and the gate fails against the old image.
- `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/`
- `php scripts/test.php run functional tests/Functional/Download/DownloadChoicesTest.php`
- the image sizes before and after, in the commit message

- As landed: the image half is on master (6cfffb451: libplacebo v7.387.0 with Vulkan, the Vulkan runtime list, the known-answer clips, the `vulkan_device` gate kind), and the pin of GitHub's build of be11cc27e (`sha256:29a74416…`) added `filter libplacebo`, the application image's copy of the clips at `/opt/baander/dolby-vision/` and the operator guide's Vulkan paragraph. The RPU survives VAAPI decode on the build host, and Mesa 25.0.7 calls RADV not conformant (U20 needs both). The code half waits for U10.
- As landed, the code half:
  - Qualification checks each Vulkan device the worker has: lavapipe always, and on a VAAPI worker the GPU's device derived from its VAAPI device. A device qualifies when its reshape of `profile5.mp4` matches `reference.mkv` at 40 dB PSNR or more on all eight frames. Each qualified encoder then encodes the reshaped clip, as BT.2020 PQ at 10 bits and tone-mapped BT.709 at 8, and must keep the colour tags and decode to the same picture. The snapshot's download section lists each device with the encoders and bit depths it fed.
  - In the CI image, qualification records lavapipe feeding `libx264` at 8 bits and `libx265` and `libsvtav1` at 8 and 10. With the RX 9070 XT passed into the CI image by hand, it also records RADV feeding those encoders, `h264_vaapi` and `av1_vaapi`, through `hwupload=derive_device=vaapi` with one filter device per command; `hevc_vaapi` fails its own qualification there. No GPU driver is measured, so downloads do not use RADV. A qualification that misses its cache takes about 13 s on the build host instead of 8, and about 25 s with the GPU.
  - A profile 5 download runs one libplacebo pass on the worker's device, lavapipe today: it reshapes, scales with lanczos and, for SDR, tone-maps. On lavapipe, output larger than 1920×1080 fails with `encoder_unavailable`, as does a profile 5 download on a worker with no device. HDR10 and HLG keep KTD5's software chain; the code that sends them to a measured GPU is in place. Profiles 7 and 8 pass `apply_dolbyvision=0`.
  - Before each profile 5 chunk or sample, FFmpeg decodes the chunk's frames and counts those that carry Dolby Vision metadata. KTD21 named ffprobe; FFmpeg with `sidedata=mode=select` and `-progress` keeps the output to a count. A frame without the metadata fails the encode with `encode_failed` before a chunk is written.
  - A sample that keeps HDR is scored on copies that libplacebo tone-maps on the scoring device, lavapipe without a measured GPU (Open Question 2), after both copies lose their HDR10, HDR10+ and Dolby Vision metadata. A profile 5 reference is reshaped first. Without a device, the software chain tone-maps both. An SDR sample from libplacebo is scored against the source through the encode's own libplacebo filter. The HDR10+ fixture scores at least 99 on average against its lossless HDR10 copy; without the HDR10+ deletion it scored 39.3. The profile 5 clip is one still picture, which VMAF's motion feature holds below 99 even against itself (94.3 here), so its test requires its conversion to score within 1 of that ceiling.
  - A profile 5 source offers converted choices where a worker records a libplacebo device: SDR on every codec, and HDR10 on HEVC and AV1 at 10 bits for a device that shows PQ, each only through an encoder the device feeds. On lavapipe, a resolution whose frame exceeds 1920×1080 carries `server_cannot_encode`. Without a device, the converted choices keep `dolby_vision_profile`. The choice rules read the device through `QualifiedDownloadEncoders`, so `LibplaceboDevice` joins the Transcode Offline Encode Contract layer in `deptrac.yaml`.
  - This reverses KTD5's "library probe unchanged". A profile 5 stream carries no PQ tags, so without its profile the library probe reads it as SDR HEVC. `FFprobeArguments` now asks for `stream_side_data=dv_profile`, and `VideoProbeResult` and `VideoSourceMetadata` carry `dolbyVisionProfile`. The profile is stored in the `videos.probe` JSON, so no migration is needed. A video probed earlier reads as unknown until it is probed again, which is acceptable before release.
  - The path, `libplacebo-<driver>` or `software`, is part of `DownloadCommandBuilder::parameterHash`, so a resume on another path encodes every chunk again, and of the estimate's sample identity. The stored row pin stays encoder plus build, a deviation from KTD21. Widening `EncoderPin`, `DownloadRun` and `EstimateRun` touches code that U11 and the download hold (fe6c5f01f) were changing at the same time, so it stays open.
  - Open: the native execution daemon passes no environment to FFmpeg, so `LP_NUM_THREADS` cannot reach it and lavapipe sizes its pool from the host's CPUs. The operator guide's Vulkan section is the lead's. The GPU evidence comes from hand runs only: `scripts/test.php` passes no render node into its containers, and a skipped test fails its run.

---

## Verification Contract

| Units | Commands and evidence |
|---|---|
| U1 | `.github/workflows/ffmpeg.yaml` on the branch; `docker/ffmpeg/smoke.sh` and `scripts/ffmpeg-capability-gate.sh` failing on the old image and passing on the new one; `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/` on the new pin |
| U2 | `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/`; the NVENC hardware run named as not run |
| U3, U4 | `php scripts/test.php run unit tests/Unit/Download/ tests/Unit/Shared/LiveUpdates/`; `php scripts/test.php run functional tests/Functional/Download/ tests/Integration/DownloadAccountDeletionLockTest.php`; the migration on a fresh database |
| U5, U10, U11, U13 | `php scripts/test.php run functional tests/Functional/Download/`; `composer openapi`; `OpenApiSpecTest`; `ScopeRouteInventoryTest`; `cd ui/web && yarn generate:check` |
| U6, U7, U9, U10 | `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/`, including the streaming argv snapshot and `EncodePresentationIdentityTest` |
| U8 | `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/Worker/`; `php scripts/test.php run functional tests/Integration/DownloadYieldTest.php`; the preview loop's latency and time-to-first-picture distributions |
| U12, U14, U15 | `php scripts/test.php run functional tests/Functional/Download/ tests/Integration/SignedDeliveryFirewallTest.php`; `php scripts/test.php run unit tests/Unit/Transcode/Application/CommandHandler/ tests/Unit/Library/ tests/Unit/UserPreference/ tests/Unit/Docs/`; `AdminCliParityTest` |
| U15, U18, U19 (web) | `cd ui/web && yarn typecheck && yarn lint && yarn test` |
| U16, U17, U19 (desktop) | `cd ui/electron && yarn tsc && yarn test && yarn test:smoke` |
| U20 | the calibration runner's records in the commit message; the stop condition applied to any miss |
| U22 | `.github/workflows/ffmpeg.yaml` on the branch; the gate failing on the old image; `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg/`; `php scripts/test.php run functional tests/Functional/Download/DownloadChoicesTest.php`; both image sizes before and after |
| U21 | `make docs` in the preview; `php scripts/test.php run unit tests/Unit/Docs/`; the prose-fix audit |
| PHP under `src/`, `tests/`, `bin/` | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'`, `composer check:imports`, `composer deptrac` |

## Definition of Done

- U1 to U22 have landed on `master` and are pushed to both remotes. Each passed its verification on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit message names the checks and their results.
- The success criteria are measured (U20). Any encoder and mode that missed, and any hardware family not measured, is hidden and named in `ROADMAP.md`.
- Live playback starts are measured as unaffected by downloads (U8, U20).
- Code, tests, comments and docblocks cite no plan ids; they state behaviour in plain words.
- No calibration script output, throwaway fixture or experiment remains outside `scripts/download-calibration/`.
- `ce-simplify-code` ran per group and `ce-code-review` over the feature; their justified findings are applied.
- `ce-compound` ran for each verified learning that qualifies: the chunk join's conditions, the yield latency's mechanism, and the VMAF model build fix.
- The units follow the Owner Decisions, and each entry under Open Questions is answered.
- This plan is removed in the commit that lands its last unit, and links to it become `git show <rev>:<path>`.

## Owner Decisions

The owner settled these on 2026-12-16, and the units follow them. Each names the units it governs.

1. **Who changes a member's download permission and caps:** a super admin, through the existing `PUT /api/admin/users/{publicId}/settings/{key}` and `app:user:setting`, which require `ROLE_SUPER_ADMIN` (`src/Auth/Interface/Controller/AdminUserSettingsController.php`). It is how "May host parties" works, and it needs no Auth change. Units: U3, U15.
2. **What "party joiners never download" means:** a download never rests on a party's playback grant. A joiner who has their own library access may download. Units: U3.
3. **A finished file its owner can no longer fetch:** it is released automatically when the owner fails the fetch check. Admins get a list with a discard action and its CLI counterpart. A `download.unfetched_days` system setting, default 30, releases a file left unfetched that long, which narrows R15 and AE6 for such files. A forgotten device needs nothing more: its foreign key cascade deletes its rows, and the purge removes their files. Units: U3, U12, U14, U15.
4. **Estimates and running downloads:** an estimate may take a running download's slot when the download slot limit is reached. The download pauses, showing "paused for an estimate", and resumes after the samples. Units: U8, U10.
5. **A one-action start from a quality-level preset:** it queues at once. The download runs its samples first, as stage `sampling`, and shows the measured estimate before any audio or video encode (KTD11). On an idle server the encode follows the samples at once, so the person sees the size after the download has started. Units: U13, U18.
6. **Image subtitles (PGS, VobSub):** offered only as burn-in, with the reason that the file cannot carry them for the app's player. Units: U5, U7, U18.
7. **The desktop app's `--disable-gpu` switch:** removed, with a settings switch that turns hardware acceleration off at the next start. Units: U16.
8. **The OAuth scope of the download routes:** the existing `library` scope. Units: U11, U12, U13.
9. **Original downloads:** byte-identical to the source. R6 applies to converted downloads, and the app shows the title's metadata from its manifest. Units: U7, U12.
10. **HDR scores and Dolby Vision profile 5:** libplacebo with Vulkan joins the FFmpeg image, and the workers get a Vulkan device (KTD21). Profile 5 sources get converted downloads, and HDR output is scored on libplacebo tone-mapped copies. The owner chose this over the planner's recommendation, which scored with the software tone-mapping chain and offered profile 5 sources as Original only. Units: U22, U5, U10, U20.
11. **Hardware download encoders:** built now, each family offered only after U20 has measured it (KTD7). The build host has an AMD Radeon RX 9070 XT (Navi 48, RDNA4) on `/dev/dri/renderD128` and a Ryzen 7 5800X3D, so U20 measures VAAPI on AMD only. NVENC, QSV, AMF and VideoToolbox stay off for downloads until someone measures them on their own hardware. Units: U6, U20, U21.

## Open Questions

Each question names the units it changes. The units assume the recommended option. On 2026-12-17 the owner asked the agents to run autonomously and take the recommended option where they would otherwise ask, so the lead took (b) on question 1 and (a) on question 2. The owner may revise either; each names the units that would change.

1. **May a worker without a measured GPU convert Dolby Vision profile 5 on lavapipe?** lavapipe's cost scales with the host's CPUs. For a 2-hour film at 24 fps, tone mapping alone (no decode or encode, KTD21) takes:
   - 4K source to 4K SDR output: about 4.25 CPU-seconds per frame, about 204 CPU-hours. That is about 15 hours on the build host's 16 threads, and more than two days on a 4-CPU server.
   - 4K source to 1080p output: about 1.9 CPU-seconds per frame (a reviewer's 96-frame run on the build host), about 91 CPU-hours. That is roughly 6 to 7 hours on the build host, and about a day on a 4-CPU server.
   - HDR10 output needs the reshape only, which no one has measured.

   The conversion holds a download slot throughout. `download.slots` defaults to 1, and a paused row goes ahead of queued rows (KTD3), so every other download on the server waits behind it. Units: U22, U5, U20.
   - (a) Yes, at every resolution. Every server converts profile 5, and a 4K conversion can hold the only download slot for days on a small host. The operator's only lever is the slot count.
   - (b) Up to 1080p output. 2160p profile 5 output needs a measured GPU and otherwise carries `server_cannot_encode`. **Recommended:** every server still converts profile 5 at the sizes a desktop screen uses, at less than half of (a)'s CPU cost. A small host still holds its slot for about a day.
   - (c) Never. Profile 5 conversion needs a measured GPU, and other servers keep `dolby_vision_profile` on the converted options.
2. **May a worker without a measured GPU tone-map HDR scoring copies on lavapipe?** Owner Decision 10 puts HDR scores on libplacebo copies, and on such a worker libplacebo runs on lavapipe (KTD9, KTD21). For a 2-hour 4K HDR10 title kept HDR, the quality estimate then spends about 5 CPU-hours tone-mapping at the desktop screen class and about 11 at the 4K TV class: about 20 and 50 minutes on the build host, longer on smaller hosts. The dialog keeps Start disabled until the estimate is measured; a preset start does not wait (Owner Decision 5). Units: U10, U22, U20.
   - (a) Yes. **Recommended:** it follows Owner Decision 10 as decided, and only the quality mode's estimate waits; rate modes need no samples. U20 records the time, and the operator guide states it.
   - (b) On such a worker, score HDR-kept output on copies tone-mapped by the software chain, labelled the same SDR approximation. No one has measured whether the software chain is faster.
   - (c) On such a worker, the HDR-kept estimate gives the size without a score.

## Sources

- Product contract and grounding: this plan's Product Contract; `/tmp/compound-engineering-1000/ce-brainstorm/offline-downloads-2003/grounding.md` (session scratch, not tracked).
- Encode path:
  - `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` (`buildVideoFilters` `:74-107`, `buildStreamArgs` `:181-327`, `forSubtitleBurnIn` `:55-60`)
  - `src/Transcode/Domain/Service/VideoProcessingRules.php` (`rateControlFlags` `:153-159`, `resolveToneMapMethod` `:201-214`)
  - `src/Transcode/Infrastructure/FFmpeg/VideoFilterBuilder.php` (`tonemap` `:63-123`)
  - `src/Transcode/Infrastructure/FFmpeg/HardwareCapabilitiesProber.php`, `src/Transcode/Infrastructure/Worker/MediaWorkerBootstrap.php:74-76`
  - `src/Transcode/Infrastructure/FFmpeg/EncodePresentationIdentity.php:51`, `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php:378`
  - `ROADMAP.md` (batch eight; Media capacity and hardware)
- Build: `docker/ffmpeg/Dockerfile:150-158, :173-178, :287`, `docker/ffmpeg/build-script/sources.txt` (FFmpeg 8.1, SVT-AV1 4.0.1, zimg 3.0.6), `docker/ffmpeg/expected-capabilities.txt`, `packages/baander-configuration/resources/tooling-defaults.json:59`.
- Slots and the worker:
  - `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php` (`:153-186`, `:224-340`, `:397-430`), `bin/worker-media-job.php:62, :151-160`
  - `src/Transcode/Infrastructure/Doctrine/TranscodeRuntimeState.php:48, :140`
  - `src/Transcode/Application/Service/TranscodeSessionShare.php:45, :161-164, :248-305`
  - `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php:118-124, :334`
  - `src/Shared/Application/DTO/MediaSlotBounds.php`, `src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php:15, :285-287, :327`, `NativeExecutionProtocol.php:15`
  - `src/Transcode/Infrastructure/Doctrine/AudioRenditionRuntime.php`
- Storage: `src/Transcode/Infrastructure/Storage/SegmentFileResolver.php:58-72`, `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php:204-217, :340-343`.
- Access and settings:
  - `src/Media/Application/Port/PlaybackMediaAccessInterface.php`, `src/Media/Application/Service/PlaybackMediaAccess.php:41-55`
  - `src/Auth/Application/Port/GuestAccountsInterface.php`, `src/Auth/Application/Service/AdminUserSettings.php`, `src/UserPreference/Infrastructure/UserSettingsContract.php:62-67`
  - `src/Library/Application/CommandHandler/RevokeLibraryAccessHandler.php`
  - `src/Shared/Application/Port/AccountDepartureParticipantInterface.php`, `src/Auth/Application/CommandHandler/User/DeleteUserHandler.php`
  - `src/Shared/Domain/Model/Setting/SettingDefinition.php`
  - `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `tests/Unit/Auth/Infrastructure/Security/OAuth/ScopeRouteInventoryTest.php`
- Delivery and transfer: `src/Media/Application/DTO/DeliveryDestination.php`, `src/Media/Application/Service/DeliveryCompatibility.php:151-226`, `src/Media/Interface/Controller/OriginalMediaController.php:259-313`, `src/Transcode/Infrastructure/Auth/HmacStreamAuthAdapter.php:13, :20, :57`, `packages/swoole-bundle/src/Bridge/Symfony/HttpFoundation/SwooleBinaryFileResponse.php`.
- Devices and presets: `src/Session/Infrastructure/Doctrine/Entity/DeviceEntity.php`, `src/Session/Interface/Controller/DeviceController.php`, `src/UserPreference/Infrastructure/Doctrine/EqOutputAssignmentSchemaListener.php`, `src/Session/Application/Port/DeviceOwnershipInterface.php`.
- Progress: `src/Activity/Interface/Request/RecordVideoProgressRequest.php`, `src/Activity/Application/CommandHandler/RecordVideoProgressHandler.php`, `src/Activity/Infrastructure/Doctrine/Repository/ResumePositionRepository.php:37-59`, `src/Activity/Infrastructure/Doctrine/SeriesViewingProgress.php:23-33`.
- Live updates: `src/Shared/Application/LiveUpdates/LiveFamily.php`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `migrations/Version20261212200000.php:96-108`, `docs-book/part-2-developer-guide/architecture/live-updates.md`.
- Desktop: `ui/electron/src/main/flags.ts`, `ui/electron/electron-builder.yml:62`, `ui/web/src/features/player/services/media-delivery.ts:148-190`, `ui/web/src/features/session/utils/device-id.ts:22-29`, `ui/web/packages/baander-player/src/offline/OfflineStore.ts` (not built on: it stores segments, against the one-file decision).
- Learnings:
  - `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`
  - `docs/solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md`
  - `docs/solutions/runtime-errors/svt-av1-refuses-a-peak-rate-outside-capped-crf.md`
  - `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`
- libplacebo and Vulkan, read 2026-12-16 at FFmpeg n8.1 and libplacebo v7.387.0:
  - FFmpeg: `libavfilter/vf_libplacebo.c` and `doc/filters.texi` (options, `apply_dolbyvision`, Dolby Vision output space), `configure` (`libplacebo_filter_deps`, the minimum version), `libavutil/hwcontext_vulkan.c` (the `dlopen` of the loader), `libavcodec/hevc/hevcdec.c` and `libavcodec/dovi_rpudec.c` (RPU side data, the NLQ refusal), `fftools/ffmpeg_opt.c` (one filter device), `libavutil/hwcontext.c` and `libavutil/hwcontext_vaapi.c` (device derivation), `libavfilter/f_sidedata.c` (side data types)
  - libplacebo: `meson_options.txt`, the v7.387.0 and v7.360.1 release notes, commit 775a9325 (Dolby Vision reshaping)
  - Debian trixie package versions: `libvulkan1` 1.4.309.0, `mesa-vulkan-drivers` 25.0.7
  - on the build host (FFmpeg 8.1.3, Mesa 26.2.8): `vulkaninfo --summary` lists the RX 9070 XT (RADV GFX1201) and llvmpipe; a research agent's lavapipe and RADV tone-mapping runs, quoted in KTD21; `ffmpeg -buildconf`, `-filters` and `ldd` on the pinned image; `dpkg -l` in a local worker image
- External, read 2026-12-16:
  - the FFmpeg formats documentation (concat demuxer) and Changelog (HDR metadata passthrough in 7.0 and 7.1)
  - x265 CLI documentation (`open-gop`); SVT-AV1 `Docs/Parameters.md`
  - Netflix VMAF `models_v1.md` and FAQ
  - RFC 9110 (ranges, strong validators); RFC 9530 (`Repr-Digest`)
  - Electron `DownloadItem` and `Session` documentation
  - Apple's background download documentation; Android's user-initiated data transfer jobs
  - Chromium's removal of in-band text tracks (crbug 826419)
