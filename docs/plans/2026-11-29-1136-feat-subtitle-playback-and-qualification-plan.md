---
title: Subtitle playback and qualification - Plan
date: 2026-11-29
type: feat
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Subtitle playback and qualification - Plan

## Goal Capsule

- **Objective.** A viewer can read the chosen subtitles at the intended time on the web player or playback destination and carry that choice into the next episode.
- **Product authority.** The requester confirmed the rendering rules, series fallback and physical receiver acceptance on 2026-11-29.
- **Open blockers.** Planning can proceed. Physical fallback acceptance needs suitable Chromecast and DLNA receivers. The roadmap lists an iPhone 13 and Apple TV 4K for AirPlay. [Receiver availability](../../ROADMAP.md#playback-destinations-and-notifications)
- **Means.** Resolve a catalogued track for each viewing, then select native text, client libass or an encoded presentation (KTD1–KTD4).
- **Execution.** One local feature branch, `feat/subtitle-playback-and-qualification`, with a commit per unit. The lead owns integration, verification and roadmap checkpoints. Push only on request.
- **Authority and stop conditions.** The confirmed Product Contract governs behavior. The playback-destinations plan owns the receiver infrastructure. Stop the affected qualification when the route, hardware or visible evidence is missing. Continue independent units. Ask before narrowing a capability or changing an established public contract.

## Product Contract

### Summary

One caption menu will expose embedded and sidecar tracks for movies and episodes. The playback destination will render the selected track locally when it can preserve the presentation, or receive video with the subtitles burned in. Each member can set defaults and remember a different choice for a series.

### Current evidence

The browser lifecycle tests set TextTrack mode directly and observe selection across seeks and playback renewal. The Matroska tests also observe when a signed embedded cue becomes active and clears. Neither observation establishes what a viewer can select in the menu or read on screen. The current movie selection lasts for the playback owner’s lifetime. [Playback lifecycle](../../docs-book/part-2-developer-guide/testing/playback-lifecycle.md) · [Adaptive playback](../../docs-book/part-2-developer-guide/testing/adaptive-playback.md) · [Roadmap evidence limits](../../ROADMAP.md#playback-investigation-and-evidence-limits)

### Key decisions

- **Same-language substitution for a missing SDH track.** Governs R9. (session-settled: user-directed — chosen over applying account defaults or switching captions off: the viewer keeps English dialogue for this episode and can recover SDH on the next.)
- **Physical receiver acceptance.** Governs R12. (session-settled: user-directed — chosen over a simulated client or AirPlay alone: closing fallback requires visible playback on all three receiver families.)

### Requirements

**Track discovery and delivery**

- R1. Discover embedded SRT, ASS, SSA and WebVTT in MKV and MP4 where the container supports the encoding. Extract a selected track on demand and reuse the cached extraction while its source and track are current.
- R2. Match adjacent `.srt`, `.ass` and `.vtt` files to their video and read language, forced and SDH designations from the filename. SDH identifies subtitles for deaf and hard-of-hearing viewers.
- R3. The movie and episode caption menu offers Off and lists embedded and sidecar choices, distinguishing tracks that share a language by available title and flags.

**Rendering and video delivery**

- R4. Render SRT and WebVTT through native browser text tracks with viewer-adjustable text size and background.
- R5. Render ASS and SSA in the web client with libass, preserving authored styling, positioning and MKV font attachments.
- R6. Selecting a client-renderable text track adds no video encode, including when the source video can already play directly or with stream copy.
- R7. Burn PGS and VobSub into the video, and use burn-in for a selected text track when the destination cannot render it faithfully. Document that burn-in forces a video transcode.

**Member preferences**

- R8. Save the member’s preferred subtitle language and forced-only mode across sessions. Forced-only selects a matching forced track and leaves captions off when none exists.
- R9. A member’s explicit series choice, including Off, takes precedence over account defaults and survives reloads and device changes. Match by language and track characteristics across episodes. When an episode lacks the chosen SDH track, use an ordinary track in the same language if available.
- R10. Preserve the saved series choice after a temporary substitution. If the episode offers neither the saved choice nor its allowed substitute, apply account defaults for that episode. A member's choice applies only to that member and series.

**Qualification**

- R11. Exercise the viewer-facing caption menu in end-to-end browser playback and verify visible cues against the fixture timeline on HLS and DASH. Record the browser, transport and fixture for each passing case.
- R12. Close casting and TV fallback only when burned-in subtitles are visibly playing on physical AirPlay, Chromecast and DLNA receivers. Record the sender, receiver, selected track and transcode for each run.

### Key flows

- F1. **Choose a track.** The member opens the caption menu, identifies a track by language and flags, and selects it. The playback destination determines the rendering path. Choosing Off clears the visible subtitle. Covers R1–R7, R11.
- F2. **Continue a series.** The player resolves the member’s saved choice against the next episode’s tracks. A missing variant changes only what that episode displays. Covers R8–R10.
- F3. **Cast with captions.** The member chooses a destination while a track is selected. When the destination needs burn-in, the receiver shows the chosen subtitle in the video at the same source time. Covers R7, R12.

| Selected track | Web player | Client without a suitable renderer |
|---|---|---|
| SRT or WebVTT | Native text track on the web | Video transcode |
| ASS or SSA | Client-side libass on the web | Video transcode |
| PGS or VobSub | Video transcode under R7 | Video transcode |

### Acceptance examples

- AE1. **Select and read.** Use SRT and WebVTT fixtures with known words and cue windows. In the actual caption menu select a track. Verify the expected text appears over the video during the cue, clears after it, and reappears on seeking back. Exercise Off, text size and background and verify each visible change. Include the browser’s native caption menu in the native-track check. Covers R3, R4, R11.
- AE2. **Read authored typesetting.** A styled ASS fixture places a sign away from the dialogue line and uses a distinctive glyph from a font attached only to the MKV. Verify the glyph, position and timing in the displayed frame. Include an SSA case and confirm that selecting either track leaves a playable source video unencoded. Covers R5, R6, R11.
- AE3. **Read an image track.** Select PGS and VobSub fixtures, observe a video encode, and verify the expected subtitle bitmap appears in the decoded picture during the cue and clears afterward. Repeat the fallback check with text on a destination unable to render that format. Covers R7, R11, R12.
- AE4. **Identify and reuse the source.** Exercise valid MKV and MP4 embedded tracks and all three sidecar extensions, including ordinary, forced and SDH tracks in the same language. Verify that the selected label matches the displayed content, that a second request reuses the extraction, and that replacing the source cannot serve the old cues. Check playback evidence for video stream copy or original delivery when the source permits it. Covers R1–R3, R6.
- AE5. **Follow a series across devices.** Choose English SDH, reopen playback on another device, then play an episode with ordinary English only. The following episode restores SDH even when its stream index differs. Repeat with Off, another series, another member and a forced-only default on an episode without a matching forced track. Covers R8–R10.
- AE6. **Close the evidence gaps.** Exercise HLS and DASH through real browser playback. Record timed, visible output for the four requested fixtures (SRT, WebVTT, attached-font ASS and PGS). Qualify receiver burn-in separately on each physical receiver family. Update the subtitle entries in the roadmap with the passing cases and identify any outstanding combinations. Covers R11, R12.

### Scope boundaries

Browser subtitle acceptance and physical receiver acceptance can finish independently. The native Safari/HLS subtitle path needs evidence on that path before it can be called qualified. General Safari playback, full live FFmpeg DASH completion, formal CMAF and interactive audio switching retain their own roadmap checkpoints. Native client development is outside this work.

### Deferred to planning

Choose the client libass distribution, extraction cache design, fixture encodings appropriate to each container and the browser observation method. The visual checks must distinguish a rendered subtitle from a merely active cue. Preserve existing subtitle timing correction and seek behavior. [Subtitle timing correction](../../CONCEPTS.md#subtitle-timing-correction)

## Planning Contract

Product Contract unchanged. The requester confirmed that this plan owns subtitle selection, burn-in and physical evidence. Receiver grants, senders, companion and adapters are dependencies from the [playback-destinations plan, units U4–U7](2026-11-01-1840-feat-playback-destinations-and-notifications-plan.md#pr2-receiver-delivery-and-local-dlna-companion).

### Key technical decisions

- KTD1. **Separate the file track from the series choice.** Catalog exposes an authorized inventory for the selected placement and video revision. Keep the existing embedded source subtitle track key (`sN`), scoped to that file. Give sidecars a distinct opaque identity linked to the indexed sidecar and its revision. Keep language, title, forced, SDH and default dispositions as metadata. The same track can outlive a seek. Only semantic characteristics carry over to another file. [Source subtitle track key](../../CONCEPTS.md#source-subtitle-track-key)
- KTD2. **Cache source-timed subtitle assets independently of video execution.** Transcode prepares WebVTT for native text, an authored ASS script for ASS/SSA, and verified font attachments as separate assets. Include source revision, track or attachment identity, sidecar revision where applicable, output kind and preparation version in the cache key. Authorize each delivery before serving cached bytes. Apply generation start and the member’s timing correction at presentation time. The existing pool already publishes temporary files atomically and the existing signed HLS routes have callers. Reuse those properties. [FFmpeg extraction](../../src/Transcode/Infrastructure/FFmpeg/FFmpegArguments.php) · [Subtitle extraction tests](../../tests/Integration/Transcode/Infrastructure/Swoole/SubtitleExtractionTest.php)
- KTD3. **Decide from the selected track and actual destination.** Original, cached, copy and encoded video can all carry an independent client renderer. A client-side choice does not enter the video presentation fingerprint. A burned-in choice does, including its asset revisions, applied offset, relevant fonts and render profile. Check this identity before live sharing or completed-artifact reuse. Video encoded for another reason still needs the selected overlay on every applicable rendition. [Compatibility decisions](../../src/Media/Application/Service/DeliveryCompatibility.php) · [Presentation identity](../../src/Transcode/Domain/ValueObject/PresentationSelection.php)
- KTD4. **Use JASSUB for authored ASS and SSA.** Pin a verified published package and its matching worker, WASM and font assets in the web build. Lazy-load them on selection and supply MKV font bytes from the authorized asset service. Use packaged assets and disable network font discovery. Its single-thread fallback permits an initial implementation under the existing site headers. Probe worker/WASM/canvas initialization and that the surface can display the overlay, including fullscreen. If initialization or rendering fails, dispose the instance and renegotiate burn-in once for that selection. Preserve the previous playback or surface the admission error if fallback fails. [JASSUB requirements and font loading](https://github.com/ThaUnknown/jassub#requirements) · [Current web security headers](../../src/Shared/Infrastructure/EventListener/SecurityHeadersListener.php)
- KTD5. **Keep one subtitle owner per media element.** The player’s catalogue, user gestures and current native track mode feed the same selection controller. Only one of native text, the libass overlay or burned-in video is visible. Use one signed standalone track representation across original, HLS and DASH in the web player. Preserve HLS manifest subtitle groups and signed child routes for manifest consumers. Reconcile manifest and catalogue tracks by source identity to prevent duplicate cues. The DASH browser gate must enter through the actual playback owner. [Native attachment](../../ui/web/src/features/catalog/hooks/native-playback.ts) · [HLS attachment](../../ui/web/src/features/catalog/hooks/hls-playback.ts) · [dash.js setup](https://dashif.org/dash.js/pages/quickstart/setup.html)
- KTD6. **UserPreference owns remembered intent.** Use the existing scalar settings registry for language and forced-only. Add a mapped series-choice record scoped to member and series. The absence of a choice means inherit, an explicit Off record suppresses captions, and a track record holds semantic characteristics. Only an explicit member command writes intent. A fallback, track list refresh, worker renewal or receiver acknowledgement cannot rewrite it. [Preference writer](../../src/UserPreference/Infrastructure/Doctrine/VersionedPreferencesWriter.php) · [Authorized title lookup](../../src/Catalog/Infrastructure/Doctrine/WatchableTitleLookup.php)

### High-level technical design

The following sketches show ownership and timing. Type names for additions are provisional.

```mermaid
flowchart LR
    L[Library scan and probe] --> C[Catalog inventory for placement and revision]
    C --> M[Media delivery decision]
    P[UserPreference intent] --> M
    S[Session owner and destination capabilities] --> M
    M -->|native or libass| A[Signed subtitle and font assets]
    A --> W[Player attachment]
    M -->|burn-in| E[Transcode admission and encoder]
    E --> W
    E --> D[Receiver grant and physical display]
```

| Boundary | Proposed additive contract | Authority |
|---|---|---|
| Inventory | Playback information adds source identity/revision, format, dispositions and render choices alongside the existing description | Catalog checks placement, video and grants before exposing tracks |
| Intent | A selection command contains Off or a current track reference and the expected viewing revision. A reset removes the series override | Authenticated member, authorized episode/series and current playback owner |
| Delivery | Advertise supported render modes and transports. Return effective track, render mode, reason and actual video transport | Media resolves intent against current inventory and destination, keeping selected asset URLs scoped |
| Preparation | Authorized asset request resolves a revision-qualified key to ready bytes or bounded pending/failure state | Transcode worker owns preparation and publication. A cache hit grants no access |
| Execution | Session commands and acknowledgements carry the presentation revision through a switch or handoff | Only the accepted owner can apply a late result |

**Selection order.** Explicit series Off → Off. Otherwise try the semantic series match, then the R9 substitute when eligible, then the member defaults. Normalize equivalent language codes and rank exact language tags first. Within matching variants prefer matching title when present, then the source default flag, then stable inventory order. A forced-only default filters before ranking. With no member settings or series choice, preserve existing source-default behavior. Never infer a durable Off merely because no native track is showing.

**Rendering and clocks.** Off releases the active renderer. Native/ASS switches update the subtitle attachment in place. A transition into or out of burn-in negotiates the target presentation, restores the accepted source position and play/pause state, and acknowledges the switch. Keep the preceding presentation recoverable on admission failure. For a generation starting at source second 6, a cue at source seconds 12–14 appears at local seconds 6–8. Apply an offset of +1 second once, making that 7–9. The same mapping must hold after seeking back. Dispose workers, cues, timers and pending fetches when the revision, placement or owner changes.

**Preparation lifecycle.** Missing → one leased producer → validated temporary output → atomic publish. A second consumer joins preparation. A cancelled consumer releases its interest; another active consumer may finish it. A failure or source replacement removes the incomplete output, releases the lease and permits a bounded retry. Cleanup reclaims abandoned work and evicts unused entries under the existing storage policy or a defined byte/age bound for this cache. A late result may populate only its original key.

## Implementation Units

### U1. Establish fixtures and characterize the current player

**Covers** R1–R7, R11 and AE1–AE4, AE6. Start here.

**Files and work.** Extend `tests/Fixtures/Transcode/`, `ui/web/tests/e2e/playback-destinations/cinema-player.spec.ts` and the adaptive browser fixture runner. Inventory existing coverage for the Cinema Settings combobox, browser-native controls, seek and renewal. Create short rights-cleared clips with a flat video background, fixed cue windows and unique expected marks. Include MKV with SubRip and styled ASS plus a purpose-built font, SSA, a valid MP4 timed-text representation, real WebVTT, PGS and VobSub, and the three sidecar extensions. Record actual ffprobe stream indices, codecs, offsets and attachment metadata. Use a small redistributable bitmap stream if the project FFmpeg lacks an image-subtitle encoder.

**Proof.** Demonstrate a normal viewer gesture on the Cinema menu and separately on the browser-native menu where native controls are available. Compare displayed frames at the same media time with captions Off, on and cleared. Disable the renderer as a negative control. A video-element canvas cannot see browser chrome or a sibling overlay. Record which engines allow native-menu input and capture. If native chrome needs headed or physical capture, keep its checkpoint open until an actual gesture and display are recorded. Commit passing characterization and reusable fixtures; land each new product gate with the behavior it exercises.

### U2. Discover and authorize embedded tracks, sidecars and fonts

**Covers** R1–R3, AE4. Depends on U1 for fixtures.

**Files and work.** Extend `src/Library/Application/{MovieScanner,TvScanner}.php`, `src/Library/Application/DTO/MediaFile.php`, `src/Catalog/Domain/Service/VideoName/SidecarName.php`, `VideoSidecarIndex`, `VideoProbeResult`, `SubtitleTrackInfo` and the Catalog playback information port, service and resource. Use the existing indexed video basename in its exact directory. Parse suffix tokens from the right, allowing language tags, forced and SDH in either order, and preserve the video stem including dots. Missing metadata stays unknown. Support embedded hearing-impaired disposition and approved font attachment types. List tracks without extracting their contents. Return opaque references and stable labels instead of file paths.

**Proof.** Scan movie and TV libraries with ordinary, forced and SDH variants, dotted titles, regional language tags and untagged tracks. A child directory, another title or an inaccessible placement contributes no match. Show that replacement, rename, deletion and rescan refresh the inventory. Duplicate-language streams keep distinct identities. Preserve existing NFO and artwork matching.

### U3. Prepare selected assets and serve them from the playback grant

**Covers** R1, R2, R4, R5, R11 and AE4. Depends on U2.

**Files and work.** Extend `FFmpegArguments`, `TranscodeProcessPool`, `TranscodeSessionSubscriber`, `TranscodeStreamingService`, the stream-signing adapters and delivery controllers. Implement KTD2 for original, completed-file and adaptive playback without requiring a video producer for file delivery. Keep FFmpeg outside request handlers. Read sidecars through the bounded library port. Convert SRT to source-timed WebVTT, retain WebVTT cue settings and preserve ASS styles, script headers and positioning when extracting ASS or normalizing SSA. Extract allowed fonts by verified stream index into server-generated names. Check source/asset identity before publication and enforce per-asset and per-source budgets, process deadlines and cache eviction. Bind asset grants to the active authorized video/placement, asset, revision and expiry. Refresh requires fresh authorization. Decouple HLS group enumeration from the existing generation-local file-exists check. Advertise supported tracks from the scoped inventory and prepare the requested rendition on its first fetch. A playlist fetch alone must not queue every track.

**Proof.** Observe zero preparation for Off, one fill under concurrent requests, reuse after seek or replay, and fresh output after source/sidecar replacement. Cover malformed files, wrong asset or placement, stale grants, process death, abandoned partials and successful retry. An HLS client can still list existing groups and fetch the selected signed WebVTT child with its inherited expiry. Keep the signed Matroska cue timing checks green.

### U4. Store defaults and resolve series choices

**Covers** R8–R10 and AE5. Depends on U2. Can proceed alongside U3.

**Files and work.** Extend `src/UserPreference/`, `src/Catalog/Infrastructure/Doctrine/WatchableTitleLookup.php`, the corresponding application ports, `migrations/` and the existing member settings UI. Register language and forced-only as validated scalar settings, independent of UI locale. UserPreference maps a series-choice row with native UUID references to user and series, uniqueness on the pair, a series-leading FK index and a check for Off versus normalized track attributes. Name constraints per the [database naming rules](../../docs-book/part-2-developer-guide/development/database-naming.md). Use the member from authentication and the series from authorized episode/video lookup. Write through a version-checked command, handle a competing first insert, and treat a retry of the same accepted change as idempotent. Persist only the explicit choice. Return remembered intent and effective episode selection separately. A fresh installation and an upgraded local database both start inheriting defaults without a data backfill. [PostgreSQL schema guidance](https://wiki.postgresql.org/wiki/Don't_Do_This)

**Proof.** Test two independent sessions/devices, two members and two series. Cover Off versus absent, language aliases, ties, reordered streams, forced-only without a match, missing SDH with ordinary English, and the return of SDH. Exercise concurrent writes, stale revisions and unauthorized placement. Verify FK cleanup, mapping and names in the project PostgreSQL image on fresh install and upgrade. Check the existing settings API, admin and CLI surfaces where registry-driven.

### U5. Negotiate video delivery and encode only when required

**Covers** R3, R6, R7 and AE2–AE4. Depends on U2–U3.

**Files and work.** Extend `src/Media/Application/Service/{DeliveryCompatibility,DeliveryDecisionService}.php`, delivery request/resource DTOs, Transcode admission, `CompletedVideoArtifactAdapter`, `PresentationSelection` and `SegmentEncoder`. Remove the blanket original/cache exclusion for independent subtitles only where the selected video and audio already meet current compatibility rules. Preserve unmodified callers, other reasons to encode, source access and slot policy. Resolve destination claims against supported render modes. Carry selected burn-in data through every copy/encode decision, live-share key, completed selection and worker generation. Text burn-in uses libass with the source fonts. Bitmap streams require subtitle decoding and compositing with their palette, alpha, canvas dimensions and timestamps. Apply the appropriate overlays to every quality tier, including hardware surfaces through a supported filter path. If capacity or the hardware filter path cannot serve the choice, use existing permitted software/admission behavior and report failure explicitly. [FFmpeg filters](https://ffmpeg.org/ffmpeg-filters.html) · [Shipped libass build](../../docker/ffmpeg/Dockerfile)

**Proof.** For direct and stream-copy fixtures record the video codec operation, producer/slot identity and uninterrupted clock across client-rendered switches. Extracting subtitles is allowed. For PGS, VobSub and incapable text clients inspect decoded frames of actual FFmpeg output. Cover a video requiring encoding already, two users requesting different tracks, cache reuse for an identical burn-in, Off, offsets, saturation and cancellation. A non-burned cached artifact cannot satisfy burn-in or vice versa.

### U6. Attach the selected renderer to the real web player

**Covers** R3–R6, R8–R11, F1–F2 and AE1–AE2, AE5. Depends on U3–U5.

**Files and work.** Extend `CinemaSettings.tsx`, `MoviePlayerOverlay.tsx`, `useBaanderPlayer.ts`, `subtitle-selection.ts`, `subtitle-offset.ts`, `native-playback.ts`, `hls-playback.ts`, the presentation store and `ui/web/package.json`. Reuse the existing caption combobox. Expose the inventory before preparation, retain the selected identity through loading, and display recoverable failures. Keep native track metadata available for menu enumeration while loading cue bytes on selection. For native text apply size/background through cue styling. Use the asset identity to reconcile native-menu changes with application choices and suppress events caused by programmatic reattachment. The application menu must accept Off explicitly even when all cues are already hidden. Keep a choice made on a movie within the movie’s current owner unless applying an account setting. Render ASS on the video content rectangle, accounting for letterboxing and fullscreen. Manage disposal, pending renders and time offsets by viewing and presentation revision.

**Proof.** Switch SRT → styled ASS → Off while a previous fetch is in flight, pause and seek at nonzero origin, renew the grant, change episode, enter fullscreen and unmount. Assert one renderer and no ghost cues. Use screen crops to verify size/background, a distinct attached-font glyph, placement, disappearance and seek re-entry. Repeat AE5 using separate authenticated browser contexts. Run a production web build to verify worker/WASM URLs and notices for the pinned package and its bundled libraries.

### U7. Negotiate and play DASH through the product entry point

**Covers** R4–R7, R11 and AE6. Depends on U3, U5–U6.

**Files and work.** Extend `ui/web/src/features/player/services/media-delivery.ts`, the playback attachment dispatch in `useBaanderPlayer.ts`, the Media decisions and stream-signing paths that select the negotiated manifest. Promote the pinned `dashjs` dependency from the test/build context to a lazy product import. Advertise DASH only after a positive capability check. Select the adapter from the granted transport for copied and encoded presentations, including refresh and seek. Preserve the current HLS preference where supported. Use a supported DASH-only destination capability profile in acceptance so the ordinary negotiation returns the MPD. Feed KTD5’s independent subtitles to that attachment and honor manifest expiry on every child. The current DASH generator accepts audio and video only. A standalone subtitle resource suffices for this web product path; do not advertise an in-manifest text representation unless one is delivered. [Manifest generator](../../src/Transcode/Infrastructure/DASH/DashManifestGenerator.php)

**Proof.** From the movie/episode player reach a real signed MPD, decode advancing frames, then select, clear and seek a subtitle. Record the MPD, child delivery, playback origin and timed screen crops. Exercise retry, owner replacement and dispose. Reject HLS fallback and the standalone publication harness as evidence for this gate. Re-run HLS qualification on its own path.

### U8. Carry subtitle choices through receiver handoff

**Covers** R7, R12, F3 and AE3, AE6. Depends on U5–U6 for subtitle behavior. Physical execution also depends on the destination plan’s grants, sender/receiver adapters, pairing or Cast registration where required, and actual receivers.

**Files and work.** Extend the existing `src/Session/` coordination and acknowledgement boundaries and their web destination adapters. Route selections to the playing destination under its current incarnation and session revision. On handoff resolve the selected track against receiver capabilities, grant only the resulting presentation, and preserve source position and pause state. Commit intent/command under the existing lock order. Run extraction and encode outside the transaction. Report saved intent and active receiver choice separately until acknowledgement. Fence superseded commands and renew receiver-specific grants. Preserve the existing restriction on direct wireless playback in the coordinated browser until the authorized receiver route is available.

**Proof.** Use a capability-limited destination for deterministic tests of transfer, expiration, stale acknowledgements, no slot, failed receiver startup and return to local rendering. Then play through iPhone/Safari → Apple TV, supported Cast sender → physical Chromecast, and companion → physical DLNA renderer. Capture visible cue, clearance and seek on the receiver with the selected file/track, sender/receiver versions and correlated burn-in execution. Record each independently. A simulated receiver does not close R12.

### U9. Qualify the matrix and publish the evidence

**Covers** R1–R12 and AE1–AE6. Browser work depends on U1–U7. Physical closeout depends on U8.

**Files and work.** Update the existing browser/FFmpeg runners, the operator playback guide, `docs-book/part-2-developer-guide/testing/` and `ROADMAP.md`. Document sidecar names, default precedence, native styling versus authored ASS, and which selections consume a video transcode slot. Record passing browser, transport, fixture and source interval in tracked documentation. Update the subtitle clauses in the roadmap individually as each passes. Retain every unrelated limit in that paragraph.

**Proof.** Apply the matrix below against the recorded revision. Independently inspect the visible evidence before closing each item. For an unavailable receiver record the missing prerequisite and leave its row open.

## Verification Contract

| Gate | Evidence that passes |
|---|---|
| HLS and DASH web playback | On each transport use the product menu for SRT, WebVTT, attached-font ASS and PGS. Show the expected mark during its cue, its absence outside the window, and its return after seeking back. Verify actual transport and media time. Include SSA and VobSub as additional format cases. |
| Native caption menu | Use the existing uncoordinated native-controls path where exposed (coordinated playback owns its Cinema controls), record a real menu gesture, chosen track and visible cue/Off result. Automate the application menu checks regardless of engine-specific native chrome access. Record manual native evidence separately where needed. |
| Styled and bitmap output | Compare controlled screen crops against reviewed glyph/bitmap masks at the authored coordinates. Test with the font omitted or wrong subtitle selected to demonstrate that the oracle fails. Align samples to decoded frames and allow documented engine-specific raster tolerances. |
| Timing and continuity | Check cue appearance and clearance before/after seek, paused restoration, offset change, quality/rendition change, grant renewal and replay. Verify no duplicate track, renderer or late completion applies. |
| Delivery and cache | Correlate source revision and selected track to producer operation, video encode count and reused assets. Cover direct, copy, cached original-compatible, already-encoded video, and positive burn-in. |
| Preferences | Two devices for one member, another member and series, reordered streams and one missing variant. Inspect both saved and effective selections. |
| Physical and Safari coverage | One physical result per AirPlay, Chromecast and DLNA receiver. Safari/native HLS needs its own visible native-HLS result. Linux WebKit and sender screenshots cannot close those rows. |

Run focused PHP tests with `bash scripts/test-backend-container.sh` or `bash scripts/test-functional-container.sh <file>` in the CI image. Use `make phpstan PHPSTAN_OPTIONS="<paths>"` on affected PHP paths. For the web run `yarn --cwd ui/web typecheck`, `yarn --cwd ui/web test` and `yarn --cwd ui/web build`. Regenerate the API client for public resource changes and run `yarn --cwd ui/web generate:check` against the committed output. Use `make preview-up` and the explicit isolated URL from `make preview-url` as `E2E_BASE_URL` for Playwright. Run the named adaptive/continuity scenarios through `scripts/test-transcode-adaptive-browser.sh` and `scripts/test-two-command-browser-checkpoint.sh` with the fixture settings in the test guides. Serialize shared browser/deployment lanes. Run `make ci` and simplify at phase boundaries after U3, U7 and final integration. [Testing guide](../../docs-book/part-2-developer-guide/testing/README.md) · [Adaptive fixture settings](../../docs-book/part-2-developer-guide/testing/adaptive-playback.md) · [Browser gate timing](../solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)

## Definition of Done

Each unit lands with its targeted checks and records the revision, suite counts and static gates in the roadmap. New routes and generated clients agree, temporary fixtures/processes are cleaned up, and source/sidecar files and local user data are preserved. Run the project code review before shipping and apply justified findings. Browser qualification can close when its observed cases pass. Full subtitle acceptance requires the separate three-family physical checkpoint in R12.
