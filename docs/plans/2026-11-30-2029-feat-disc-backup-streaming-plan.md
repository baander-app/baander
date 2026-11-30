---
title: Disc Backup Streaming and Menus - Plan
type: feat
date: 2026-11-30
topic: disc-backup-streaming
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Disc Backup Streaming and Menus - Plan

## Goal Capsule

- **Objective** — Members can watch DVD-Video and Blu-ray backups from their Baander movie library and use the disc's authored menus in the web player.
- **Product authority** — The user requested ISO and disc folder streaming, selected both Blu-ray menu types, and confirmed DVD menus with a Harry Potter DVD as the concrete example.
- **Open blockers** — None for planning. Playback compatibility needs qualification against authored discs.

## Product Contract

### Summary

A DVD-Video or Blu-ray backup appears as one source on a movie. A member can start the feature from the usual Play action or open Disc Menu to navigate the authored experience.

### Problem Frame

Baander discovers video sources as individual files from an extension allowlist. That model cannot discover a complete disc folder or identify a video disc image. For a disc, the structure supplies playback order, tracks, chapters and navigation that individual clips cannot represent. [Directory scanner](../../src/Library/Infrastructure/Scanner/DirectoryScanner.php#L51) · [Media container table](../../src/Shared/Domain/ValueObject/MediaContainer.php#L59) · [DVD-Video structure](https://ffmpeg.org/ffmpeg-formats.html#dvdvideo) · [Blu-ray navigation](https://images.videolan.org/developers/libbluray.html)

The current movie details Play action starts an available video at its saved position. A member with a disc backup needs that same entry point for the feature and a way to make choices through the original menu. [Movie details playback](../../ui/web/src/features/catalog/pages/MovieDetailPage.tsx#L86) · [Video library and resume position](../../CONCEPTS.md#video-library)

### Key Decisions

- **Both Blu-ray menu types are in the first release.** Governs R6. (session-settled: user-directed — chosen over HDMV first: cover authored menus that use BD-J from the start.)
- **Use Play and Disc Menu as separate actions on the same movie.** The member can resume the feature or start a disc navigation session. Governs R4, R5.
- **Use a Harry Potter DVD for the real-disc acceptance case.** The scene choice must lead to the authored playback location. Governs R7.

### Actors

- A1. An operator adds readable disc backups to a watched movie library and checks the scan result.
- A2. A member with access to the library opens the feature or navigates a disc menu in the web player.

### Requirements

**Disc discovery**

- R1. Discover DVD-Video in ISO images and `VIDEO_TS` folders, and Blu-ray in ISO images and `BDMV` folders. Verify the disc type from its content.
- R2. Treat each recognized backup as one library source. Its internal clips, playlists and menu assets belong to that source.
- R3. Stream directly from the backup as stored by the operator.

**Playback and menus**

- R4. Play starts or resumes the selected disc's feature. When the main feature is ambiguous, offer playable titles for the member to choose.
- R5. Disc Menu opens the authored menu for the selected backup in the web player.
- R6. Support authored DVD-Video menus and both HDMV and BD-J Blu-ray menus.
- R7. Follow the authored menu's selection into the feature, scene or on-disc extra it names. Apply audio and subtitle choices carried by the menu.
- R8. Let the member navigate and activate authored choices using keyboard or touch controls. Provide pointer selection where the menu supports it.
- R9. During content playback, support the usual playback controls and expose the disc's available tracks and chapter markers.

**Availability and access**

- R10. Show a clear reason when a disc cannot be imported or played. If the menu is unavailable and the feature is playable, offer Play.
- R11. Apply existing library access and confinement rules to disc backups and their contents.
- R12. Apply existing playback capacity and cleanup rules to disc playback sessions.
- R13. Record resume and watched state for the selected content according to time spent playing it.
- R14. Isolate active disc menu sessions between players.

### Key Flows

- F1. The operator adds a backup. The library scan recognizes its disc structure, and the movie shows one source for that backup. The member selects Play to start or resume the feature. Covers R1–R4, R9, R13.
- F2. The member opens Disc Menu and makes an authored choice. The player follows it into playback and can return to the menu when the disc provides that action. Covers R5–R9, R14.
- F3. The scanner or player encounters a damaged, missing or unsupported backup. It reports the specific failure at the point of use and offers playable content when available. Covers R10.

### Acceptance Examples

- AE1. A DVD ISO and its folder equivalent each appear as one movie source when imported separately. The internal VOB files do not become catalog entries. Covers R1, R2.
- AE2. A member opens Disc Menu on a readable Harry Potter DVD backup, chooses a scene and sees that scene start. A menu audio or subtitle choice takes effect during the feature. Covers R5–R8.
- AE3. A member navigates an HDMV Blu-ray ISO and a BD-J Blu-ray folder, then starts the feature or an on-disc extra. An authored pop-up menu opens during playback where the disc provides one. The menu paths also work when each backup is opened in its other supported representation. Covers R1, R5–R8.
- AE4. After watching a feature from a disc menu, the member selects Play later and resumes that feature. Visiting an extra or waiting inside a menu leaves the feature's position intact. Covers R4, R13.
- AE5. A readable feature with an unavailable menu still plays through Play, with an explanation at Disc Menu. An ISO that contains no supported video disc structure is reported as unsupported. Covers R1, R10.
- AE6. A member without access to the disc's library cannot open its content or menu. Ending a disc session releases its reserved playback capacity under the normal rules. Covers R11, R12.
- AE7. Two members open the same disc. Each can navigate and start a different authored selection in their own player. Covers R14.

### Scope Boundaries

The first release targets readable backups, including unencrypted or already decrypted images and folders, in movie libraries through Baander's web player. The compatibility statement should identify the disc and menu combinations actually qualified.

### Outstanding Questions

**Deferred to Planning**

- Qualify the disc formats, authored menu transitions and stream combinations on the deployed media runtime, including one HDMV backup and one BD-J backup. Confirm that authored navigation and normal playback can coexist under existing playback capacity and access rules.
- Choose reproducible test discs to cover both representations and menu types. Identify the Harry Potter DVD edition available for the real-disc check and record the edition with the acceptance result.
