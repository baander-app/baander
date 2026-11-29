---
title: Movie transcode recovery - Plan
date: 2026-11-29
type: fix
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Movie transcode recovery - Plan

## Goal Capsule

- **Objective.** A viewer can jump within a movie or change its quality or burned-in subtitles and promptly return to smooth playback at the intended position.
- **Product authority.** The requester confirmed all three controls, NVMe and HDD coverage, and a like-for-like Plex comparison where available on 2026-11-29.
- **Open blockers.** Planning can proceed. HDD qualification requires a physical spinning disk. Plex comparison requires a local setup that can force equivalent on-the-fly transcoding.

- **Means.** Attribute delay at the existing control and publication boundaries, then tune the measured causes (KTD1–KTD4).
- **Execution.** Implement on `fix/movie-transcode-recovery` with local unit commits and one change set. The lead owns integration, verification and the roadmap. Push only on request.
- **Authority and stop conditions.** The confirmed Product Contract governs behavior. If a public contract change proves necessary, request approval for that part and continue independent work. Record missing physical or matched-Plex evidence against its own qualification gate.

---

## Product Contract

### Summary

Improve recovery in the web movie player when an on-the-fly transcode must produce new media. A seek should land at the requested source position. A quality or burned-in subtitle change should take effect at the viewer's current position, with the picture and audio advancing smoothly once playback resumes.

### Problem Frame

A viewer on the persistent instance skipped about 15 minutes ahead in *2 Fast 2 Furious*. Playback resumed on its own but still skipped and lagged. The viewer reported similar interruptions on quality and burned-in subtitle changes. A read-only source check identified 3840 × 2160 HEVC and nine PGS subtitle tracks on NVMe. The report gives no measured recovery duration. HDD latency and the performance gap to Plex remain to be measured under controlled conditions. Existing browser checks allow 60 seconds for seek recovery and 90 seconds for a quality switch. [Seek check](../../tests/e2e/transcode-seek.spec.ts#L64) · [Quality check](../../ui/web/tests/e2e/playback-destinations/cinema-player.spec.ts#L210)

An encode restart can begin three six-second segments before the requested position. Worker readiness waits for coverage of the position and for outstanding subtitle extraction to finish. Seeks with bitmap burn-in also open a subtitle input at the beginning of the source to preserve a cue already active at the destination. A quality or burn-in switch releases the existing presentation before negotiating its replacement. These paths identify where to measure elapsed time. The persistent logs inspected during an updater activation did not establish which path dominated the reported stall. [Worker restart](../../src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php#L252) · [Worker readiness](../../src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php#L413) · [Six-second segments](../../src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php#L25) · [Bitmap input](../../src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php#L290) · [Player replacement](../../ui/web/src/features/catalog/hooks/useBaanderPlayer.ts#L2248)

### Key Decisions

- **Improve recovery under a single available video slot.** An improvement that relies on overlap cannot serve that case. A switch can keep playing current media while the replacement prepares when capacity permits. Governed by R5 and R6.
- **Measure the picture the viewer asked for.** A manifest response or a frame from the previous presentation can arrive well before the requested result. Governed by R7 and R8.

### Requirements

**Playback**

- R1. A seek within a movie resumes at the requested [source position](../../CONCEPTS.md#source-position), including a jump beyond the currently published window.
- R2. A manual quality change presents the requested quality at the viewer's source position and preserves the selected audio and subtitles.
- R3. Turning burned-in subtitles on or off updates the picture at the viewer's source position, with accurate cue timing when enabled.
- R4. All three controls preserve the viewer's play or pause intent. A paused player shows the new position or presentation and waits for Play.
- R5. A newer control supersedes unfinished work so the most recent intent for each control determines the result. If recovery fails, the player reports the failure and provides a way to continue or retry.
- R6. Recovery works when the deployment has a single video slot. Existing [video slot limits](../../CONCEPTS.md#media-job-slot) and [manual quality selection rules](../../CONCEPTS.md#manual-video-quality) govern admission.

**Responsiveness**

- R7. Measure each control from the viewer's action to stable playback of the requested result. For playing cases, stop the clock at the first correct frame that begins an uninterrupted observation window with advancing video and synchronized audio. A jump or rebuffer restarts the observation window. For paused cases measure to the correct displayed frame. Also record any interruption of the previous picture during a presentation switch.
- R8. Qualify repeated cold and warm trials on physical NVMe and HDD. Record median and 95th-percentile recovery time, interruption time and failed trials for each control and storage condition. Build the baseline with the same movie file, target time, client, network, quality, audio, subtitle mode and encoder hardware used for the measured change. Where Plex can run the equivalent transcode, use the same conditions for the comparison and verify that it transcodes video.

### Key Flows

- F1. **Seek outside the published window.** The viewer commits a seek and the player requests media at the new source position. The player shows the requested frames and resumes or holds according to viewer intent. Covers R1, R4–R7.
- F2. **Change presentation.** The viewer selects another quality tier or toggles burn-in. Playback reaches the requested presentation at the current source position. If another control intervenes, the viewer sees its resulting position and presentation. Covers R2–R7.

```mermaid
flowchart LR
    A["Seek, quality change, or burn-in toggle"] --> B["Prepare media for the latest request"]
    B --> C{"Requested picture ready?"}
    C -->|Waiting| B
    C -->|Ready| D["Advance smoothly or show the paused frame"]
    B -->|New control| B
    B -->|Failure| E["Show a way to continue or retry"]
```

### Acceptance Examples

- AE1. **Long seek.** From a growing transcode, jump 15 minutes forward into an unpublished region and then seek back. Repeat with burn-in off and on, including a destination inside an active PGS cue. Verify the requested picture, synchronized audio and sustained playback. Covers R1, R3, R7, R8.
- AE2. **Switch at a late position.** At roughly 15 minutes, switch between two encoded quality tiers and toggle PGS burn-in on and off. Observe the requested video height or visible cue change, check source position continuity and run the case with one video slot. Covers R2–R4, R6–R8.
- AE3. **Pause and supersede.** While paused, request a distant seek and a presentation change before recovery finishes. The final position and selection appear and stay paused. On Play, the correct picture and audio advance together. Covers R1–R5, R7.
- AE4. **Failed switch.** Force a transient failure preparing the replacement. The player offers a way to continue playback or retry, and a later result from the failed request cannot replace the viewer's subsequent choice. Covers R5 and R6.

### Success Criteria

- Publish the baseline and candidate recovery results for each R8 condition. Agree on per-control latency budgets before tuning. Use the matched Plex recovery times as the target where available and record any remaining gap. Establish Baander budgets from its own baseline for cases without a matched Plex run.
- Meet the agreed budgets and pass AE1–AE4. Count trial timeouts as failures and keep them in the results.

### Scope Boundaries

- Focus on on-the-fly movie playback in the web player. Automatic rendition choice, receiver handoff and library-wide pre-encoding are outside this work.
- The [subtitle playback plan](2026-11-29-1136-feat-subtitle-playback-and-qualification-plan.md#u5-negotiate-video-delivery-and-encode-only-when-required) owns subtitle format negotiation and selection correctness. Its burn-in transition behavior applies here. This plan qualifies responsiveness for those transitions.
- Use this movie for local reproduction. Use rights-cleared media that reproduces the relevant characteristics for repeatable repository checks.

### Deferred to Planning

- Choose the target tolerances, observation window and repeat count for the R7–R8 measurements. Establish comparable baselines at the normal web controls. Time request acceptance, slot admission, source seek and subtitle preparation, first playable media publication, and browser recovery so the longest stages determine the implementation priorities.
- Decide whether earlier publication, reuse of playable output or a prepared handoff can meet the budgets while preserving timing, admission and the latest control intent.

---

## Planning Contract

**Product Contract preservation.** Product Contract unchanged. KTD1–KTD4 resolve its deferred planning questions.

### Key Technical Decisions

- KTD1. **Time the control through sustained playback.** Correlate the browser action and response with slot admission, old process reap, new process spawn, first source output, first A/V publication covering the target, signing, first fragment and displayed frames. Include subtitle resolution or scan where it gates progress. Use the browser's clock for recovery and interruption, and process-local monotonic clocks for stage durations. Join records by an opaque operation identifier or the owner, job, generation and control revision. Report the precision of cross-process ordering. Use opt-in, bounded diagnostics and redact signed URLs and source paths. [Player seek marks](../../ui/web/src/features/catalog/hooks/useBaanderPlayer.ts#L1305) · [Browser diagnostics](../../ui/web/tests/e2e/playback-destinations/video-diagnostics.ts) · [Why to attribute periodic discovery separately](../solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)
- KTD2. **Give the current generation less work before it can play.** For qualified dense encode inputs, trial one preceding segment on the existing grid against today's three. Move closer only if the first published A/V interval still covers the exact target and has enough usable media for stable playback. Preserve the current start for sparse or unqualified timing paths until they pass the same correctness tests. If the trace points to publication cadence or browser refill, address that stage instead. Keep package duration and readiness semantics coherent across HLS and DASH. FFmpeg input seeking can decode from an earlier source seek point, so output preroll and source preroll are distinct measurements. [Worker restart](../../src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php#L252) · [Publication coverage](../../src/Transcode/Infrastructure/Packaging/PublishedPresentation.php#L30) · [FFmpeg input seeking](https://ffmpeg.org/ffmpeg.html#Main-options)
- KTD3. **Carry current intent through the existing control path.** Keep the latest cursor, quality, subtitle and play/pause values available across retirement, negotiation and restore. Reconcile them using existing request, presentation and generation fences. Let the current request own attachment, rollback and error reporting. The signed start presently admits without a starting cursor or status, and the browser then sends seek and pause. Measure whether a process actually starts at zero and is then discarded. Skip launches superseded before spawn where ownership permits. If passing a cursor into admission requires changing the API, stop for approval on that branch of work. [Signing start](../../src/Transcode/Interface/Controller/StreamSigningController.php#L262) · [Player restore](../../ui/web/src/features/catalog/hooks/useBaanderPlayer.ts#L848) · [Fenced one-shot effects](../solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md)
- KTD4. **Preserve bitmap cues spanning a restart.** If the trace confirms the bitmap read from the beginning is a material bottleneck, use a cue-safe, revision-bound input for the selected stream. First assess whether the existing subtitle asset preparation lease and cache budget can carry a lossless bitmap-only asset. Qualify the selected input and demuxer with the packaged FFmpeg. Retain the source path for formats or cases where the optimized path cannot reconstruct the active cue. Include asset preparation in cold timing. Burn-in currently uses software on hardware profiles, so record the actual encode mode for each leg. [Bitmap input](../../src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php#L290) · [Software burn-in](../../src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php#L53) · [Asset preparation](../../src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php)

### High-Level Technical Design

The application commits controls and the worker publishes media for that execution generation. The browser joins them at the requested source position. The timing sample completes only after the displayed result passes the R7 observation window.

```mermaid
sequenceDiagram
    participant Player as Movie player
    participant Control as Signing and playback control
    participant Worker as Transcode worker
    participant Media as Signed media
    Player->>Control: Request seek or replacement
    Control->>Worker: Commit the desired state
    Worker->>Media: Publish init and playable A/V for current generation
    Player->>Control: Refresh current playback state
    Control-->>Player: Return active generation and signed manifest when ready
    Player->>Media: Read requested presentation
    Media-->>Player: Deliver fragments for the intended position
    Note over Player: Validate the displayed result and later playback
```

The player settles current controls only. A failure during a current replacement uses its last accepted presentation and the latest cursor and play/pause intent to recover or retry. The same path must work after the previous execution has released the only slot.

```mermaid
stateDiagram-v2
    [*] --> Attached
    Attached --> Preparing: Control needs new media
    Preparing --> Preparing: Newer control
    Preparing --> Restoring: Current target is playable
    Restoring --> Preparing: Newer control
    Restoring --> Attached: Current result displayed
    Preparing --> Recoverable: Current request failed
    Restoring --> Recoverable: Current request failed
    Recoverable --> Preparing: Continue or retry
```

### Measurement Protocol

- Use a deterministic fixture of at least 16 minutes with moving 4K HEVC, known picture and audio markers around the targets and a PGS cue spanning a late target. Keep ordinary-motion and selected endpoint semantics. The physical repro may also use the reported movie, with fixture results supplying signal alignment proof where the movie has silence or unmarked frames. Use the real player and its controls for acceptance.
- Start timing at the committed seek gesture or menu selection. Observe 12 seconds of advancing video and audio for a playing result, including at least one later fragment. Use a seek landing tolerance of 250 ms for the motion fixture and a 150 ms bound on relative A/V marker error, after applying any selected corrections. Restart the stability window on an unsolicited playback jump, a stall or a lost source clock. Record the start of the first passing window as the recovery time. For a paused result record the first correct displayed frame and confirm it remains paused until Play.
- Take at least 20 trials per measured control, direction, device and cache condition, with a predeclared timeout and nearest-rank p95. Keep failures in the denominator and report a percentile as unreached if its rank falls beyond the successful trials. Cold trials start with fresh playback output and a documented uncached source preparation. Warm trials use a primed source but still force on-the-fly video encoding. Keep generated output on the same device across the NVMe and HDD source comparison. Record backing devices, source hash, cache preparation, product and browser versions, actual codecs and acceleration, tier, slot count and network path. Avoid global cache resets on a shared machine.
- For matched Plex trials select a conversion quality and inspect expanded Dashboard stream details before and after the control. A Direct Play or Direct Stream result, or a materially different output or acceleration path, goes in a diagnostic row. Verify image burn with the selected cue visible and use the same browser timing definition. [Plex Web quality and subtitle settings](https://support.plex.tv/articles/200289408-plex-web-app-settings/) · [Plex Dashboard](https://support.plex.tv/articles/200871837-status-and-dashboard/) · [Hardware transcode verification](https://support.plex.tv/articles/115002178853-using-hardware-accelerated-streaming/)

### Constraints and Gates

- Begin with one video slot. Verify multi-slot behavior as preservation coverage. A prepared handoff is optional and needs measured benefit plus existing admission; it cannot close a failing single-slot case. Preserve per-owner execution, signed-resource scope, timeline, end-of-source behavior and the published media contracts.
- Agree on the per-control p50 and p95 budgets and allowed failure count from the U1 baseline before changing timing. If a physical rig is unavailable, record which condition remains pending and continue independent correctness work. Matched Plex figures qualify comparison only when the workload and active transcode path are verified.
- Use the isolated preview for browser automation and fixture creation. Keep the persistent movie as a read-only repro source. The existing Playwright setup rejects the persistent URL. Keep private media, signed URLs and raw temporary receipts out of tracked documents. [Development environment](../../docs-book/part-2-developer-guide/getting-started/development-environment.md) · [Playwright target guard](../../ui/web/tests/e2e/playwright.config.ts#L3)

---

## Implementation Units

### U1. Establish a reproducible recovery baseline

**Goal.** Attribute waiting and unstable playback to the control, producer, delivery or attachment phase.

**Requirements.** R7, R8 and the baseline portions of AE1–AE4.

**Dependencies.** None.

**Files.** Extend `tests/Fixtures/Playback/video-fixture.php` and `ui/web/tests/e2e/playback-destinations/video-diagnostics.ts`. Reuse `tests/Fixtures/Transcode/Subtitles/generate.py`, `ui/web/tests/e2e/playback-destinations/subtitle-pixels.ts` and the sampling patterns in `ui/web/tests/e2e/transcode-adaptive/entry.ts`. For missing stage markers, use `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts`, `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php` and `src/Transcode/Infrastructure/Swoole/TranscodeStreamManager.php`. Create `ui/web/tests/e2e/playback-destinations/movie-transcode-recovery.spec.ts`.

**Approach.** Add an opt-in real-player fixture and observer. Verify its duration, active video transcode, actual transport, source clock and visible cue with negative controls. Add bounded stage markers where existing browser and worker events lack attribution. Freeze the baseline procedure and publish a first breakdown before choosing the tuning work in U2–U4. Keep physical timing as a dedicated run so routine CI can use deterministic correctness assertions.

**Test scenarios.**

- The observer ignores a stale frame, wrong rendition or wrong cue and restarts the window when playback jumps or stalls after a correct first frame.
- The fixture exposes measurable paired A/V markers and an active PGS cue crossing the requested target.
- The long seek proves the destination was beyond current publication before committing the action. The switch proves both sides are live encoded presentations under the recorded conditions.
- Captures retain failed and retried trials with their diagnostics. Keep attempts from automatic Playwright retries separate from the timed sample.

**Verification.** Run the Chromium preview gate and establish the physical baseline where available. Uses V1 and V4.

### U2. Keep play state and selection coherent through replacement

**Goal.** Shorten avoidable player-side waits and ensure the correct presentation survives overlapping actions and preparation failures.

**Requirements.** R1–R7, F1, F2, AE2–AE4.

**Dependencies.** U1 for measurements.

**Files.** `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts`, `ui/web/src/features/catalog/hooks/__tests__/useBaanderPlayer.test.ts` and the U1 browser spec. Read `src/Transcode/Interface/Controller/StreamSigningController.php` and `src/Transcode/Application/Service/TranscodePlaybackControl.php` for the existing boundary.

**Approach.** Follow KTD3 and reuse the existing owner, request and attachment guards. Preserve the early saved-cursor seek when signing returns an owned session. Verify that a refactor cannot delay it until manifest readiness. Remove any measured redundant wait or refresh without treating the signing response as a playable attachment. On single-slot failure, restore the last accepted presentation at the latest desired cursor and pause state, using the existing recovery surface. Keep the visible selection tied to the current request and preserve the existing exact-end landing behavior.

**Test scenarios.**

- Seek to 900 seconds, choose a quality tier during preparation, then toggle PGS and pause. Complete responses out of order. The final cursor, quality, subtitle and pause state all reflect the latest value of each control.
- Lose the response to an accepted seek. The retry or canonical read does not create a second effective control or attach an older generation.
- With one slot, let the old session retire, then fail replacement admission, first-media publication or attachment. The player can continue or retry. A late failure or completion cannot overwrite a newer choice.
- Restore a paused and a playing result and keep the completed HLS last-second and exact-end cases green. [Tail landing regression](../solutions/runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md)

**Verification.** V1 and V2.

### U3. Reduce worker restart and first-publication delay

**Goal.** Supply usable media near the requested source position with less avoidable work.

**Requirements.** R1, R4–R8, F1, AE1 and AE3.

**Dependencies.** U1 for attribution. Coordinate with U2 through the existing signed readiness contract.

**Files.** `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`, `src/Transcode/Infrastructure/Swoole/TranscodeStreamManager.php`, `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` and, if publication timing is the measured bottleneck, `src/Transcode/Infrastructure/Packaging/PublishedPresentation.php` and `src/Transcode/Infrastructure/Transcode/TranscodeStreamingService.php`. Extend `tests/Integration/TranscodeExecutionIntentTest.php`, `tests/Integration/TranscodeControlRevisionTest.php` and `tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderPublicationTest.php`.

**Approach.** Follow KTD2 and KTD3. Check authority immediately before process launch and keep process reaping and publication generation-fenced. Trial the shorter preroll only if the baseline shows it matters. Verify source-time mapping, signed A/V coverage, playlist timing, first refill and sustained production before retaining it. Preserve copy pacing and endpoint handling. If stock encoder throughput remains below playback speed, report that separately from startup latency. [Copy pacing constraint](../solutions/performance-issues/pace-a-stream-copy-with-a-read-rate-burst-counted-from-the-seek-boundary.md)

**Test scenarios.**

- Seek into dense motion past publication in a growing encode. The output covers the target in A/V, restores the source clock and continues at the selected height.
- Repeat with nonzero timestamp origin, selected or delayed audio, sparse video and a near-end target. Existing start and endpoint guarantees still hold.
- Supersede a launch or readiness write. Old process or files cannot publish as current, and reaping or sealing is performed once.
- Signed HLS and DASH delivery both remain decodable, keep duration metadata coherent and resume across a later fragment.

**Verification.** V1, V3 and V4.

### U4. Characterize and reduce bitmap burn-in startup cost

**Goal.** Keep overlapping cues correct with a bounded startup path where bitmap processing dominates.

**Requirements.** R1, R3, R4, R6–R8, AE1 and AE2.

**Dependencies.** U1 for attribution. Coordinate with U3 on the start boundary.

**Files.** `src/Transcode/Infrastructure/Transcode/SubtitleBurnInResolver.php`, `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` and `tests/Unit/Transcode/Infrastructure/FFmpeg/SubtitleBurnInTest.php`. If KTD4 calls for prepared assets, extend `src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php`, `src/Transcode/Infrastructure/Subtitle/SubtitleAssetWorker.php` and `tests/Unit/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparationTest.php`.

**Approach.** Establish whether the cost is source read amplification, preparation, encoder mode or steady-state throughput. Apply KTD4 only where the evidence supports it. A prepared input must retain cue timestamps, palette and clears, follow the existing revision and confinement checks and remain bounded and safe to retry. If bitmap preparation cannot improve cold performance safely, record the evidence and keep the current input for that case.

**Test scenarios.**

- A late seek lands inside a PGS cue and visibly retains it until its original end. A subsequent seek outside the cue clears it.
- Burn-in on and off at the same late cursor both reach the intended presentation. An audio track and a selected subtitle correction remain aligned across restart.
- A cold or invalidated asset and concurrent requests respect the same storage limits and authorization. Asset failure or missing optimized support falls back only to a currently authorized source.
- Before retaining a bitmap optimization, verify existing VobSub and DVB behavior where supported by the available assets and test separate software and hardware-profile results.

**Verification.** V1, V3 and V4. Document an evidence-based no-change outcome for this unit if no bitmap optimization earns its cost.

### U5. Qualify the end-to-end result

**Goal.** Show which controls meet the latency budgets at each tested storage condition and record any remaining gap.

**Requirements.** R1–R8, AE1–AE4 and Success Criteria.

**Dependencies.** U1–U4.

**Files.** The U1 browser spec, `ui/web/tests/e2e/two-command/browser.mjs`, `docs-book/part-2-developer-guide/testing/adaptive-playback.md` and `ROADMAP.md`. Add a tracked verification summary under `docs/verification/` with the measured revision and reproducible settings.

**Approach.** Run the agreed matrix and compare against the original baseline. Qualify Chromium and Firefox for the affected web delivery paths and record the negotiated transport. Run the one-slot cases on a disposable transcode preset with `size.videoSlots` set to `1`, or a focused worker drill using the one-slot profile in V1. Import the generated movie in the target deployment and use its ordinary Cinema controls. Collect browser-side timings from the target page and verify its effective admission profile. Use the reported movie for local reproduction where available. Record skipped or non-comparable cells with the specific reason.

**Test scenarios.**

- Forward and backward seeks, quality switches in both directions and burn-in on and off meet the budgets on cold and warm physical storage.
- Paused, superseded and failed controls settle as specified in AE3 and AE4. The baseline and candidate verify the same workloads and account for failures.
- Each browser run observes the requested frames, visible cue or cue clearance where applicable, synchronized A/V and the later fragment. A warm cached completed artifact or a direct-play result cannot stand in for an on-the-fly case.

**Verification.** V1–V5.

---

## Verification Contract

| Check | Evidence |
| --- | --- |
| V1. Product browser | For the ordinary preview, run the recovery, Cinema, manual-quality and subtitle qualification specs with `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless` after `make preview-up`. Tag the recovery cases for Firefox. Use a dedicated runner or a manual browser run on the disposable one-slot deployment. The preview worker uses the default slot profile, and the default Playwright fixture client provisions that preview. For the worker drill, select the profile with `BAANDER_TEST_DEPLOYMENT_PROFILE` and reuse the real-player observation in `ui/web/tests/e2e/two-command/browser.mjs`. Verify the effective web and worker slot count with `app:deployment:profile:show` and the target's admission observations. [Preview worker default](../../packages/baander-dev-environment/src/Worker/WorkerDeployment.php#L120) · [Fixture client](../../ui/web/tests/e2e/live-updates/capacity-fixtures.ts#L61) · [Slot configuration](../../docs-book/part-1-operator-guide/configuration/deployment-profiles.md#media-slots) · [Drill profile](../../packages/baander-dev-qualification/src/Fixtures/Worker/DrillProfile.php#L14) |
| V2. Web state and static checks | Run `yarn --cwd ui/web test src/features/catalog/hooks/__tests__/useBaanderPlayer.test.ts`, web typecheck and lint. Use the normal adapter and generated/shared client paths. |
| V3. Native and execution tests | Run the named tests for FFmpeg publication, bitmap subtitles, the execution intent and control revision through `bash scripts/test-backend-container.sh`. Use the packaged FFmpeg and keep the existing audio-delay, sparse, endpoint and timestamp-origin gates. Verify the exact failing stage before attributing a regression to storage. |
| V4. Performance matrix | Record raw trial outcomes sufficiently to reproduce medians and p95, and publish the conditions, sample counts, failures and before/after numbers under Measurement Protocol. Separately document unmatched Plex or unavailable hardware cases. |
| V5. Integration gates | Run the authoritative CI-image lane through `make ci` and record suite counts, static gates, image and tested revision in the roadmap. [Testing guide](../../docs-book/part-2-developer-guide/testing/README.md) |

---

## Definition of Done

- U1 establishes an attributable baseline and records the agreed latency budgets before tuning.
- AE1–AE4 pass at the ordinary player controls, with the single-slot case verified and measured recovery backed by the requested displayed result.
- NVMe and HDD results meet the agreed budgets. Report any matched Plex gap and any case whose hardware or transcode path limits comparability.
- The integrated gates pass, and the roadmap cites the test counts, verified revisions and durable performance summary.
