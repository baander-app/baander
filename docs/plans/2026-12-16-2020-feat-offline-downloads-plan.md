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

---

## Product Contract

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

- The ffmpeg build already includes libvmaf (`docker/ffmpeg/Dockerfile:150-156`, `--enable-libvmaf` at `:287`), which the perceptual score in R7 needs.
- Encodes tone-map every HDR source to SDR with Hable today (`src/Transcode/Domain/Service/VideoProcessingRules.php:201-213`, called from `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php:81-83`), and no encode writes HDR metadata. The software encoders and the NVENC ones write 8-bit `yuv420p`; the VAAPI, VideoToolbox and QSV lines set no pixel format.
- Roadmap batch eight removes `SegmentEncoder::encodeInit` and `encodeSegment`; the tone-mapping call above sits in that class, so its place after batch eight is unverified.
- The server's video codecs today are H.264, HEVC and AV1; there is no H.266 encoder yet. The quality ladder has one bitrate per tier regardless of codec (`src/Transcode/Domain/ValueObject/QualityTier.php:107-116`), and the H.266 plan adds a per-codec bitrate factor (`ROADMAP.md`, Playback and transcoding).
- A DVD title is always encoded, never copied (`src/Transcode/Application/Service/CopyPresentationService.php:50-51`), and `/api/stream/video` refuses disc titles (`src/Media/Interface/Controller/OriginalMediaController.php:115-117`).
- Baander has no per-user permission store beyond roles (`src/Auth/Domain/Model/UserState.php:33`) and library access (`user_library_access`); the download permission is new. Guest accounts exist (`UserState.php:42`).
- Viewing progress is recorded through `POST /api/activity/videos/{publicId}/progress` (`src/Activity/Interface/Controller/WatchedController.php:76`); how that progress feeds Up Next was not traced.
- Assumption: the desktop app can report which video codecs and HDR formats its platform decodes, so R2, R3 and R5 can filter by device.

### Outstanding Questions

**Resolve Before Planning**

- None.

**Deferred to Planning**

- Which container a download uses (MP4, or MKV when its tracks need it), and how the desktop app plays MKV and image subtitles offline, given that Chromium's media stack plays MP4 and WebM.
- How an encode is made resumable after a pause (R12), and how the target-size mode meets its size (Success Criteria).
- How many samples, of what length, give the estimate in R7, and which perceptual model matches the device's screen.
- How a device declares its decode capabilities, and whether the existing delivery destination capabilities can carry them.
- How the transfer is authenticated and resumed (R16).
- The default grace period and download storage limit (R14).
- Where HDR passthrough and tone mapping live once batch eight removes the per-segment encoder path.

### Sources / Research

- `STRATEGY.md`: product principles 4 (own your library, no DRM) and 5 (progressive disclosure); Track 4 (devices first, native apps planned).
- `CONCEPTS.md`: Media job slot, Transcode session share, Source quality, Manual video quality.
- `src/Media/Interface/Controller/OriginalMediaController.php:99-117, :302-313`: the original-file route an Original download can build on.
- `src/Transcode/Domain/Service/VideoProcessingRules.php:57-117`: the encoder table (libx264, libx265, NVENC, VAAPI, VideoToolbox, QSV, libsvtav1).
- `src/Transcode/Application/Settings/TranscodeSettingDefinitions.php:17`: `transcode.sessions_per_user`.
- `src/Transcode/Interface/Controller/StreamSigningController.php:40, :144`: playback signing and its library access check.
- `docs-book/part-1-operator-guide/media/video-transcoding.md`: how the quality menu filters tiers by source, policy and encoder.
