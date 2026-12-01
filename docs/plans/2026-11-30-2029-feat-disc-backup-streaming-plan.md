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
- **Means** — Keep one backup identity, use one Video identity per playable title, and run authored navigation inside an isolated media worker process. See KTD1–KTD3.
- **Open blockers** — U1 must establish a browser-capable runtime before building its production integration. Real-disc acceptance needs a readable Harry Potter DVD edition supplied for qualification.
- **Execution** — One feature branch and one release scope. The implementation owner verifies and commits each completed unit locally. Publishing requires user authorization.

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
- A3. The Baander developer reviews the authored menu in the browser preview and accepts its appearance and navigation.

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

- Release images exclude VLC and libVLC. Disposable VLC runs provide comparison captures.
- The Baander developer reviews menu appearance, highlights and navigation in the browser preview. Record the disc, menu mode, representation and approved cases. Automated checks verify playback and lifecycle behavior.
The first release targets readable backups, including unencrypted or already decrypted images and folders, in movie libraries through Baander's web player. The compatibility statement should identify the disc and menu combinations actually qualified.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Separate backup identity, title identity, and source revision.** Library owns a confined backup observation. Catalog associates its stable title keys with normal Video IDs and projects the titles under one movie-visible source. A source revision invalidates stale probes and presentations independently of title identity. Reconcile unchanged sources and missing or returning content by exact identity, and send conflicting title reassignments to review. The current Video stores one timeline and Activity keys resume by Video. [Video entity](../../src/Catalog/Infrastructure/Doctrine/Entity/VideoEntity.php#L12) · [Resume position entity](../../src/Activity/Infrastructure/Doctrine/Entity/ResumePositionEntity.php#L12)
- KTD2. **Use a typed backing source through the existing playback pipeline.** Resolve a file or a confined disc with selected title through Catalog and Library application contracts. Use the title's own timebase, tracks and chapters. Qualify progressive reading, seek and restart from the backup. A disc is a structured source, and the original-file response continues to serve ordinary media files. [Video metadata](../../src/Catalog/Application/Dto/VideoSourceMetadata.php#L18) · [File resolver](../../src/Library/Infrastructure/Filesystem/LibraryMediaFileResolver.php#L21) · [FFmpeg input boundary](../../src/Transcode/Infrastructure/FFmpeg/FFmpegArguments.php#L86)
- KTD3. **Run Baander's disc navigation adapter in a worker-local process.** Use libdvdnav for DVD-Video and libbluray for HDMV and BD-J. The adapter composes the disc-authored graphics and backgrounds and reports navigation, stills, track changes and title transitions. Use FFmpeg for media decode and the selected-title input. Qualify the adapter with the Java runtime needed by BD-J. Governs R5–R8. [FFmpeg DVD demuxer](https://ffmpeg.org/ffmpeg-formats.html#dvdvideo) · [Native HDMV checks](../../tests/Fixtures/DiscMenus/native/README.md) · [libbluray API](https://videolan.videolan.me/libbluray/bluray_8h.html)
- KTD4. **Fence interactive state and output by owner and generation.** Use the existing playback client identity, reservation and ownership lifecycle. Bind user input, selected title, source revision, rendered state and progress to that generation. The runtime keeps the menu live during stills or content EOF until the session ends. Reserve and release a video execution slot through the same admission path. [Control fencing](../../src/Transcode/Application/Service/TranscodePlaybackControl.php#L28) · [Session expiry](../../src/Transcode/Application/Service/StaleTranscodeSessionExpiry.php#L24)
- KTD5. **Confine the helper itself.** Run it with a fresh environment, an unprivileged process identity and an enforced filesystem and network boundary. Give it only the resolved backup, necessary runtime files and private, bounded session scratch. Authorize the backup and resolve its members again on the worker. Use a typed local control channel with bounded messages. Verify that stop and worker failure reap descendants. The ordinary FFmpeg whitelist governs FFmpeg inputs, and the current native launcher does not provide an interactive channel. [Library confinement](../../CONCEPTS.md#library-confinement) · [Worker environment](../../src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php#L114) · [Native command process](../../src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php#L326)
- KTD6. **Keep both entry points in the existing player.** Use the regular negotiated presentation for Play. Disc Menu uses the browser presentation and input strategy qualified by U1. Prefer the existing media delivery path with a separate ordered menu state and input channel if it can follow the browser clock. Prove a separate interactive transport only if the existing path misses the U1 acceptance cases. Menu variants retain the current deployment policy on remux and encoding. [Playback details](../../ui/web/src/features/catalog/components/use-video-detail-playback.ts#L25) · [Delivery rules](../../docs-book/part-1-operator-guide/media/transcoding.md)

### High-Level Technical Design

```mermaid
flowchart LR
    Library["Library backup observation"] --> Catalog["Catalog source and playable Video IDs"]
    Catalog --> Admission["Session and Transcode admission"]
    Admission --> Worker["Owned media worker"]
    Worker --> Title["Selected title stream"]
    Worker --> Menu["Isolated authored navigation"]
    Title --> Player["Web playback"]
    Menu --> Player
    Player -->|"Scoped menu input"| Admission
    Player -->|"Content position"| Activity["Activity resume and watched state"]
```

```mermaid
stateDiagram-v2
    [*] --> Preparing
    Preparing --> Menu
    Preparing --> Content
    Preparing --> Closed: Viewer closes while preparing
    Menu --> Content: Authored title or scene selection
    Content --> Menu: Authored return or pop-up
    Preparing --> Failed
    Menu --> Failed
    Content --> Failed
    Failed --> Closed
    Menu --> Closed
    Content --> Closed
    Closed --> [*]
```

A pop-up can coexist with a running content clock. Report progress only for the selected content clock. During a generation change, retire earlier output and commands before accepting new progress. The session owns cleanup from preparation through close, including while a disc shows a still.

### Assumptions and Risks

- Use original or redistributable authored discs for automated fixtures. Keep the Harry Potter backup private and record the edition, representation, selected scene and observed position in the acceptance record.
- Library commands and controller paths continue to use the established security and deployment policies. Add only the source and menu capabilities needed for web playback. The core release claims only the format/runtime combinations it qualifies.
- The production worker image is the final compatibility authority. Packaging must prove feature flags and runtime dependencies on that image. Record dependency versions, license terms and notices using [the project policy](../../THIRD_PARTY.md) and [the media image capability guidance](../solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md).
- Authored VM and browser clocks may diverge while video buffers or a menu shows a still. U1 records command-to-highlight and selection-to-first-content-frame times alongside clock and generation evidence. A failed gate leaves the agreed menu types in scope and blocks a release claim.
- Apply the [retry guidance](../solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md) to native start, title transitions, output seal and teardown. A retry of persistence must preserve each prior side effect's identity.

---

## Implementation Units

### U1. Prove a confined authored-menu runtime

- **Goal** — Qualify Baander's navigation adapter and browser delivery path for all three authored menu modes.
- **Requirements** — R1, R3, R5–R9, R11, R12, R14.
- **Dependencies** — None. U2 can proceed against the stable source contract in KTD1 while U1 qualifies the runtime.
- **Files** — `scripts/test-disc-menu-runtime.sh` (new), `tests/Fixtures/DiscMenus/` (new), and the smallest runtime proof required under `scripts/` or the proposed media worker package. Keep generated binaries and media outside Git.
- **Approach** — Use reproducible DVD, HDMV and BD-J fixtures with provenance in both folder and image form. Connect the adapter's composed menu output and control channel to a local browser preview. Capture displayed frames, selected title, track and position. Verify source isolation and session cleanup in the worker environment. Keep the prototype boundary private until U3 and U4 adopt it.
- **Test scenarios** — A DVD still responds to direction and activation and plays the chosen scene. HDMV menu selection and a provided pop-up stay aligned with the feature clock. A BD-J menu shows authored graphics and handles directional input. Menu-only states remain interactive. Verify track selection, image and folder parity, independent sessions, a scoped read boundary, and exit on close and worker failure.
- **Verification** — Fixture checks record the runtime, versions, transport and playback behavior. The Baander developer's browser review qualifies the menu appearance and navigation. Record the exact failed gate when a mode falls short of production qualification.

### U2. Discover disc backups as library sources

- **Goal** — Detect and reconcile complete backups as single scoped library sources.
- **Requirements** — R1, R2, R10, R11. Covers F1, AE1, AE5.
- **Dependencies** — None.
- **Files** — `src/Library/Infrastructure/Scanner/DirectoryScanner.php`, `src/Library/Application/MovieScanner.php`, `src/Library/Application/Message/DiscoveredFile.php` and the Library source/index types they use. Add focused cases in `tests/Unit/Library/Infrastructure/Scanner/DirectoryScannerTest.php` and `tests/Integration/LibraryFileIndexPersistenceTest.php`.
- **Approach** — Add a typed disc candidate before disc internals become file candidates. Keep the ordinary extension rules. Validate authored structure by content before marking a candidate playable. Use the existing index observation, transaction and outbox flow so rescan, failure, disappearance and return reconcile together. Stage structural detection separately from claims of runtime playability. Resolve the real backup root and referenced members inside the owning library. Use the project PostgreSQL specialist and persistence guidance if the index design changes.
- **Test scenarios** — Recognizable ISO and folders yield one backup candidate per copy. Unrelated or truncated images and incomplete folders produce attributable scan results. A missing referenced member makes only the dependent backup unavailable. A restart or rescan does not duplicate observations. Escaping and dangling paths fail closed. Ordinary movie files and sidecars still group as before.
- **Verification** — Library discovery and index tests prove atomic grouping and correct availability. Operator scan reports distinguish structural discovery from playback qualification.

### U3. Bind playable disc titles and stream the selected title

- **Goal** — Expose a grouped source on movie details and start or resume its actual title through the current player.
- **Requirements** — R2–R4, R9–R11, R13. Covers AE4, AE5.
- **Dependencies** — U1, U2.
- **Files** — `src/Catalog/Application/Service/MovieFileIngest.php`, `src/Catalog/Infrastructure/VideoService.php`, `src/Catalog/Infrastructure/VideoAvailability.php`, `src/Catalog/Application/Dto/VideoSourceMetadata.php`, relevant Catalog/Library Doctrine mappings and migrations, `src/Transcode/Infrastructure/FFmpeg/`, `src/Activity/Application/CommandHandler/RecordVideoProgressHandler.php` as needed, and related ingest, resolver, resume and playback information tests. Update the worker image and its capability gate for adopted dependencies.
- **Approach** — Persist stable title bindings and revision via KTD1. Attach movie and titles through the current Catalog placement seams. Resolve and probe selected content via KTD2. Classify track/chapter metadata and presentation identity by selected title and revision. Encode or copy under current deployment rules. Keep lifetime bounded by existing read pacing and worker admission.
- **Test scenarios** — Select deterministic title metadata, and offer named or numbered choices on ambiguous discs. Seek across a multi-clip title with the correct timeline and tracks. A changed disc revision refreshes metadata and presentation identity. A returning backup keeps resolvable title progress. Verify a disc extra never completes the feature and ordinary file playback retains its current behavior.
- **Verification** — Scoped ingest and persistence tests cover transaction retries and replacements. Production worker decodes the chosen title, reports correct chapters and tracks, and proves resume/seek from the same backed source.

### U4. Admit and control private menu sessions

- **Goal** — Integrate the U1 runtime through authorized playback ownership and bounded worker execution.
- **Requirements** — R5–R8, R10–R14. Covers F2, F3, AE6, AE7.
- **Dependencies** — U1, U3.
- **Files** — `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php`, `src/Transcode/Application/CommandHandler/CreateTranscodeSessionHandler.php`, `src/Transcode/Application/Service/TranscodePlaybackControl.php`, `src/Transcode/Application/Service/StaleTranscodeSessionExpiry.php`, `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php`, scoped Session and Transcode controller/DTO additions as needed, and targeted control/admission/worker tests.
- **Approach** — Validate source and capability before making capacity room. Use KTD4 and KTD5 for the process and IPC contract. Accept only bounded normalized key, pointer where supported, lifecycle and playback inputs for the current authorized owner. Project an authoritative title change before receiving content progress. Gate degraded menu state separately from feature playability. Preserve existing client contracts through additive actions or fields.
- **Test scenarios** — Full pool, unsupported menu or concurrent start leaves neighboring sessions intact. Stale input and progress after a transition are ignored. Two players on the same disc make independent choices. Failed start, shutdown, revocation and runtime death retire ownership and scratch. A still or EOF stays interactive while it owns a runtime and stops under normal cleanup.
- **Verification** — Routed authorization and generation tests cover cross-account and cross-client refusal. Disposable worker integration proves resource cleanup and context isolation with real menu execution.

### U5. Add Play and Disc Menu to movie playback

- **Goal** — Navigate the original menu and return to existing controls from the movie source.
- **Requirements** — R4–R10, R13, R14.
- **Dependencies** — U3, U4.
- **Files** — `ui/web/src/features/catalog/pages/MovieDetailPage.tsx`, `ui/web/src/features/catalog/components/MovieHeader.tsx`, related playback hooks and active player surfaces, generated API client and affected query inventory if the contract grows, existing Movies tests, and `ui/web/tests/e2e/movies/`.
- **Approach** — Keep selected source and selected title explicit. Show Disc Menu alongside Play when relevant. Reuse the player surface, focus handling and input mapping, including touch direction/select for menus without pointer hit testing. Apply only current session events and selected-title metadata. Surface menu failure with the available feature action.
- **Test scenarios** — Choose the disc source, use keyboard and touch menu navigation, activate a scene and observe correct content and tracks. Open and return from an authored pop-up. Close while preparing and reject late output. Reopen Play with the correct resume. Verify file-only Movies behavior and authorized menu failure fallback.
- **Verification** — Web unit and browser tests verify menu input delivery, resulting content and focus changes. The Baander developer reviews the original menu, its highlights and transitions in a preview that uses the actual worker.

### U6. Qualify release behavior and document compatibility

- **Goal** — Record exactly which input forms, menu types and deployment paths work.
- **Requirements** — R1–R14 and AE1–AE7.
- **Dependencies** — U1–U5.
- **Files** — Disc fixture runner and browser cases, `docs-book/part-1-operator-guide/media/library-management.md`, `docs-book/part-1-operator-guide/media/transcoding.md`, the relevant developer testing page, `THIRD_PARTY.md` and `ROADMAP.md`.
- **Approach** — Run the complete DVD/Blu-ray image and folder matrix on the production worker image. Check its packaged inventory for the absence of VLC and libVLC. Include the supplied Harry Potter DVD in the developer's browser review and record the edition, selected scene and track behavior. Document verified modes, diagnostics and suite results with inline evidence.
- **Test scenarios** — Run the linked acceptance examples against authored discs and exercise ordinary file playback across both deployment policies touched by the implementation.
- **Verification** — Evidence covers source recognition, authored navigation, correct playback, confinement, access, capacity and cleanup. Keep the Harry Potter acceptance item open until the exact disc has been exercised.

---

## Verification Contract

| Gate | Command or evidence | Scope |
| --- | --- | --- |
| Source and backend behavior | `bash scripts/test-backend-container.sh --testsuite Unit,StaticAnalysisRules`, targeted integration via the [testing guide](../../docs-book/part-2-developer-guide/testing/README.md), then `make ci` | U2–U4 |
| Worker capabilities | Build with `php scripts/build-application.php --buildx --target worker --tag baander-worker:test` and use the adopted capabilities and disc runtime fixture matrix | U1, U3, U4 |
| Web and generated contracts | `corepack yarn --cwd ui/web test`, `corepack yarn --cwd ui/web typecheck`, focused lint, and regenerate and check OpenAPI/client when affected | U5 |
| Preview browser scenarios | `make preview-up`, then use `make preview-url` as `E2E_BASE_URL` for focused Movies Playwright cases | U5, U6 |
| Real worker/browser regression | Extend the [production worker movie endpoint runner](../../docs-book/part-2-developer-guide/testing/movie-endpoint-playback.md) with the authored disc cases. Record fixture identities, selected content and tracks, decoded frames, resume and slot outcomes. | U1, U4–U6 |
| Developer visual review | Open the preview and review original artwork, highlights, scene transitions, the Blu-ray pop-up and return to menu. Record the approved cases by disc and representation. | U1, U5, U6 |

## Definition of Done

- DVD-Video, HDMV and BD-J each pass the authored-menu acceptance on both supported backup representations.
- The Baander developer approves the menu appearance and navigation from the actual worker. Release images exclude VLC and libVLC.
- Play and Disc Menu work through the normal movie entry points, with correct title identity and progress.
- Library confinement, per-player isolation, slot accounting and cleanup pass through real worker execution.
- The Harry Potter scene selection result names the readable edition and actual observed scene and track behavior.
- Gate results and supported combinations are recorded in `ROADMAP.md` and the operator guide.
- Remove abandoned experiments and generated fixture artifacts from the shipping diff.
