---
title: Skip Intro for TV episodes - Plan
type: feat
date: 2026-11-28
topic: skip-intro
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Skip Intro for TV episodes - Plan

## Goal Capsule

- **Objective.** Members can skip a familiar TV title sequence and resume at the first scene after it, even when a cold open moves the sequence later in the episode.
- **Means.** A season worker uses named chapters and compares audio fingerprints across episodes.
- **Product authority.** This contract covers Skip Intro for TV libraries and the web player.
- **Dependencies.** TV series scanning, season and episode browsing, and episode playback provide the underlying library and player. See the [TV library checkpoint](https://github.com/baander-app/baander/blob/0c908102da0032438109c493ad82f441444b9907/ROADMAP.md#tv-series-libraries-checkpoint-2026-11-28).
- **Open blockers.** None for implementation planning.
- **Delivery.** One feature branch, `feat/skip-intro`, with local unit commits. The implementation lead owns integration, CI-image checks and the measured results. Shipping requires the owner's instruction.
- **Stop conditions.** A wrong-file seek, a lost manual correction or a scan that waits for the whole season fails acceptance. Report missing corpus evidence before claiming detection quality.

## Product Contract

### Summary

Baander will record where each episode's intro starts and ends. During that interval, a member can skip to the end with one action or have the player do it automatically.

### Key Decisions

- Admin corrections survive season analysis, including an explicit finding of no intro. (session-settled: user-approved — chosen over replacing corrections on rerun: a known false match would otherwise return.)
- A skip target belongs to an episode in the file being played. (session-settled: user-approved — chosen over copying an offset to all episodes linked to a file: each intro can occupy a different position on their shared timeline.) See [Multi-episode file](../../CONCEPTS.md#multi-episode-file).
- Evaluate correct detections and false segments separately. (session-settled: user-approved — chosen over a single aggregate accuracy figure: it could hide false skips or misses on episodes without named chapters.)

### Requirements

**Season analysis**

- R1. Analyze each season in the worker queue so scanning and playback can proceed while analysis is queued or running.
- R2. Prefer a chapter named “Intro” or “Opening” when its start and end define a valid interval on the episode's playback timeline. The current probe retains chapter titles and normalizes chapter times to that timeline. [VideoChapterTest](../../tests/Unit/Transcode/Domain/ValueObject/VideoChapterTest.php)
- R3. If an episode lacks a usable named chapter, compare its audio fingerprints with other episodes in the season to locate the shared title sequence in that episode.
- R4. Leave the episode without a detected segment when its own audio does not support a match and it has no usable named chapter.
- R5. Store the segment type and both boundaries for the episode on the timeline of the file that supplied the evidence.

**Member playback**

- R6. Show **Skip Intro** from the segment start up to, but excluding, its end. Activating it seeks to the end.
- R7. A member can opt into automatic skipping. With the preference enabled, playback inside a known intro advances to its end.

**Library administration**

- R8. An admin can enable or disable intro analysis for each TV library. Analysis starts disabled for every TV library across all deployment presets.
- R9. An admin can request fresh analysis of one season.
- R10. An admin can set an episode's start and end or mark it as having no intro. This manual decision takes precedence over both detection sources on subsequent runs.

### Actors and Key Flows

- A1. The member watches an episode and chooses whether to skip automatically.
- A2. The library admin controls analysis and corrects results.
- A3. The season worker resolves the intro for each episode.

- F1. On an enabled library, a season becomes available or A2 requests a rerun. A3 retains manual decisions and evaluates the other episodes under R2–R5.
- F2. A1 starts or resumes an episode. The player compares the current position with that file's intro interval. R6 and R7 govern what happens inside it. Elsewhere playback continues normally.
- F3. A2 corrects a boundary or clears a false intro under R10. On the next season run, A3 can update other episodes while the correction remains in effect.

### Acceptance Examples

- AE1. **Named chapter before fingerprinting (R2, R3).** An “Opening” chapter runs from 08:10 to 09:40 after a cold open. Even if the theme audio begins at 08:13, the episode gets the chapter's boundaries.
- AE2. **Pilot without a title sequence (R3, R4, R6, R7).** Later episodes share a theme. The pilot has neither a matching sequence nor an intro chapter. The pilot plays straight through for members with either preference.
- AE3. **Two episodes in one file (R5, R6).** Two verified intros occupy 03:10–04:30 and 27:20–28:40 on the same timeline. At 27:25, Skip Intro seeks to 28:40. The first interval supplies no evidence for a second occurrence.
- AE4. **Button and auto-skip (R6, R7).** For the interval in AE1, the button is absent at 08:09, available at 08:10 and gone at 09:40. A member who opted in and resumes at 08:45 continues from 09:40.
- AE5. **Correction and rerun (R9, R10).** An admin shortens one detected intro and marks a second episode as having no intro. After a rerun, playback uses the corrected end for the first episode and offers no skip for the second.
- AE6. **Independent work (R1, R8).** With low-power defaults, scanning a season starts no intro analysis. After the admin enables analysis, a scan can finish and a member can start and continue playback while the season job is still pending or running.

### Success Criteria

Use a labeled test set of seasons with a consistent intro. Include delayed intros after cold opens, pilots and other episodes with no intro, and files with and without usable named chapters. Score automatic results before any admin corrections.

| Measure | Numerator | Denominator |
| --- | --- | --- |
| Intro hit rate | Episodes whose detected start **and** end are each within two seconds of the labeled boundary | All labeled episodes with an intro, including misses |
| False-segment rate | Episodes assigned an intro despite the no-intro label | All labeled episodes without an intro |

Publish both rates with their counts, overall and split by the analysis path (usable named chapter or fingerprint fallback). Assign a fingerprint miss to the fallback group. Report a group with an empty denominator as unmeasured. The no-intro examples must play through without a false skip, and AE6 must demonstrate scan and playback progress independently of analysis.

### Scope Boundaries

Intro is the only segment type delivered here. The stored type leaves room for recap and credits. Detecting, editing or skipping those segments is future work.

## Planning Contract

**Product Contract preservation.** Changed R8 with owner approval to apply the off default to all presets. The other requirements, acceptance examples and scoring rules carry forward.

### Key Technical Decisions

- KTD1. Persist one TV library opt-in with a database default of false, including previously scanned libraries. Enabling schedules existing seasons. Disabling stops further analysis and publication. Previously verified intervals remain available to playback and manual editing. Only the analysis switch controls CPU work. (session-settled: user-approved — chosen over enabling analysis on larger presets: the admin decides when a season backlog starts consuming CPU.) Governs R1 and R8. [Deployment profiles](../../docs-book/part-1-operator-guide/configuration/deployment-profiles.md#deployment-capability-and-size)
- KTD2. Catalog owns an effective segment decision keyed by **episode-placement link and segment type**. The link identifies both the library and the physical cut. A manual veto is an explicit row that survives a worker miss. A changed file hash invalidates the old timeline, including manual offsets. Removing an assignment retires its decision. Governs R4, R5 and R10. [Episode placement](../../src/Catalog/Infrastructure/Doctrine/Entity/VideoPlacementEpisodeEntity.php)
- KTD3. Run a season as bounded, resumable turns on the ordinary worker queue. Persist its dirty generation, lease, phase and cursor. Each turn commits before scheduling its successor at the tail. This lets a scan use the sole ordinary consumer between turns. Playback keeps its own media slots. Governs R1 and R9. [Messenger routing](../../config/packages/messenger.php) · [4 GB preset](../../deploy/preset/example-4gb-remux.json)
- KTD4. Use the Chromaprint muxer already built into the shipped FFmpeg. Decode bounded audio windows and compare raw fingerprint words locally. Calibrate the fingerprint step and analysis delay against labeled audio in the actual worker image before converting matches to file offsets. Governs R2–R5. [FFmpeg build](../../docker/ffmpeg/Dockerfile) · [FFmpeg muxer](https://github.com/FFmpeg/FFmpeg/blob/master/libavformat/chromaprint.c) · [Chromaprint timing API](https://github.com/acoustid/chromaprint/blob/v1.5.1/src/chromaprint.h)
- KTD5. Deliver intervals for the exact playback placement. The active playback runtime performs auto-skip through the coordinated seek used by the manual control. A member Boolean setting supplies consent independently of music player preferences. Governs R5–R7. [Video controls](../../docs-book/part-2-developer-guide/development/video-playback-controls.md)

### Work and data flow

```mermaid
flowchart LR
    Ingest[Placement change or library enable] --> Dirty[Season generation]
    Admin[Admin rerun] --> Dirty
    Dirty --> Worker[Claim one analysis turn]
    Worker --> Chapter[Resolve usable chapters]
    Chapter --> Audio[Compare unresolved audio]
    Audio --> Owner[Establish which episode owns the interval]
    Chapter --> Owner
    Owner --> Apply[Check generation, placement and file]
    Worker -->|more work| Dirty
    Apply --> Decision[Episode-placement decision]
    Edit[Admin correction or veto] --> Decision
    Decision --> Read[Scoped file intervals]
    Read --> Seek[Player seek on the source timeline]
```

| Current state | Event | Result |
| --- | --- | --- |
| Dirty season | Worker obtains lease | Capture the generation and ordered source identities |
| Claimed turn | More windows or comparisons remain | Save cursor and bounded work products, release the turn, enqueue continuation |
| Claimed turn | Source changes, opt-in is revoked or lease expires | Refuse stale publication and recover current enabled work from durable state |
| Valid current generation | Reliable automatic result or genuine miss | Replace or clear the previous automatic decision, preserving any manual decision |
| Valid current generation | Decode error, missing input or ambiguous ownership | Record the reason, retry recoverable work and publish no new skip for that candidate |

## Implementation Units

### U1. Persist library settings and episode-placement decisions

**Covers R4, R5, R8 and R10.** Start with the Library setting and Catalog persistence. Add an additive Doctrine migration with a false default for the TV analysis flag. Give each decision a scalar UUID, unique link/type pair, observed file hash, evidence version, source and outcome. Use integer milliseconds for the two elapsed offsets. Enforce both-null for a veto and both-present with nonnegative start below end for an interval. Check the end against the current probe duration in the application service. Use named constraints, a cascading link FK and ordinary B-tree indexes. [Database naming](../../docs-book/part-2-developer-guide/development/database-naming.md) · [Library entity](../../src/Library/Infrastructure/Doctrine/Entity/LibraryEntity.php)

Protect every automatic update and deletion with a manual-source guard in the write statement. Admin writes can replace either source. Reject manual intervals that overlap another effective interval on the same placement. Read only current link/hash decisions. Exercise a fresh migration, an upgrade from the preceding migration, same episode in two editions, shared bytes across libraries, veto reload, parent deletion after read and concurrent worker/admin writes on PostgreSQL. Verify schema validation and constraint names.

### U2. Extract and match intro evidence

**Covers R2–R5 and AE1–AE3.** Build a Catalog detector with a media extraction port. Implement the native adapter where the existing FFmpeg/probe facilities live and wire it through the allowed context boundary. For named chapters, trim and case-fold the title, accept exact Intro or Opening, and use valid normalized bounds. Retain chapter-backed episodes as possible fingerprint references for peers.

For fallback, select the probed default audio track, or the first usable audio track when none is marked default. Record the track and extractor version. Scan overlapping windows across the file so a late cold open or a second episode remains discoverable. Bound native time, bytes and PHP comparison work per turn. Record each window's source offset, account for stream start and fingerprint context at window edges, and merge duplicate candidates from overlapping windows. Run FFmpeg with argument arrays and accept only complete raw words from a successful process. Separate extraction failure from a valid comparison with no match.

Use an index of informative fingerprint anchors to propose relative offsets, then extend candidates in both directions by word similarity. Count support from distinct episode identities and source files, excluding another edition of the same episode as an independent vote. Reject silence, brief repeated logos and ambiguous rivals. Use named intro references when available. For unmarked seasons, assess recurrence, relative episode position and competing end-credit matches on a development cohort. Freeze the minimum span, support and score margins before the held-out run. If the best candidate cannot be distinguished from a repeated credits sequence, abstain.

On a multi-episode file, apply the same ownership check to every named chapter and every fingerprint match. An “Intro” chapter identifies an interval in the file. Assign it to an episode only with independent evidence, such as chapter-defined episode ranges or surrounding audio aligned to a known single-episode edition. Link order alone cannot establish that association. Leave an ambiguous chapter unassigned and evaluate the episode through fingerprint fallback. Prove both resolved occurrences in AE3. Test a shared file whose first episode has no intro and whose second has the file's only “Opening” chapter, both with and without evidence that attributes the chapter to the second episode. Check translated or edited audio, misleading credits, differing offsets, window seams, unusable chapters, single-episode seasons and a nonzero media origin. Use the actual worker binary for time calibration and end-to-end extraction. [Chapter normalization](../../src/Transcode/Domain/ValueObject/VideoProbeResult.php) · [Process executor](../../src/Transcode/Infrastructure/FFmpeg/ProcessExecutor.php)

### U3. Schedule and publish bounded season runs

**Depends on U1 and U2. Covers R1–R5, R8, R9 and AE6.** Mark affected seasons dirty with the committed placement change. Cover ingest, metadata refresh, manual reassignment, file replacement and removal. Invalidate old and new seasons when a file moves. The scan-complete notification can precede placement and cannot supply this trigger. [TV ingest](../../src/Catalog/Application/Service/TvLibraryIngest.php) · [Placement service](../../src/Catalog/Infrastructure/VideoPlacementService.php)

Key durable work by library and season. Use a transactional wake-up or a post-commit wake-up backed by a sweep of due rows. Coalesce duplicate deliveries. A rerun during a claim advances the requested generation. Register a CPU-class message and codec on ordinary async. Claim a bounded extraction or comparison slice, save progress and yield. Store reusable work products under the run generation, with bounded disk use and cleanup on completion, supersession or abandoned leases. Recover after a process restart even if scratch data was lost.

Keep native work outside database transactions. Implement a real wall-time bound and cancellation on the ordinary process path: the current local `proc_open` branch of `ProcessExecutor` drops the continuation predicate. Drain output safely, terminate and reap the child on cancellation or timeout, and cover a real cancelled child. Before publishing, obtain the placement writer's series lock before its claim lock and follow the file index writer's lock order. Check current enablement, generation, lease, link and available hash inside the short transaction. Retry recoverable failure and never convert it into a no-intro verdict. Preserve pending work that arrived during the claim. [Queue fencing precedent](../../docs/solutions/architecture-patterns/state-set-when-work-is-queued-on-swoole-task-must-expire.md)

Verify duplicate and expired deliveries, cancellation, disable/re-enable, lost wake-up, cohort changes and manual edits during extraction with separate database connections. Run one ordinary consumer with a deliberately unfinished season. Prove a second scan commits a file and playback starts and advances before the season finishes.

### U4. Expose administration through HTTP, console and web

**Depends on U1 and U3. Covers R8–R10 and AE5–AE6.** Share application commands and queries for reading/updating library opt-in, inspecting a season, requesting a rerun, and setting an interval or veto for a selected episode-placement link. Enabling marks the current library backlog due. Reject new reruns on disabled libraries. Keep manual corrections available. Validate ownership, TV library kind, finite duration and both boundaries on the server.

Extend the TV library settings panel for the switch. In the TV admin surface, provide a season rerun action and an editor that identifies the episode and file edition, current source and effective interval. Explicitly distinguish a manual veto from a pending result. Use admin-guarded routes and CLI counterparts, with identical results and validation. Route the web rerun to the queue. Follow the inline job-monitor and queued execution conventions for CLI through the same season runner. Add command documentation, index entries and parity coverage. [Video match controller](../../src/Catalog/Interface/Controller/VideoMatchController.php) · [Admin and console rules](../../.agents/rules/admin-cli-parity.md)

Check HTTP/CLI agreement, forbidden member writes, invalid edition, reversed or overlapping offsets, reruns on a disabled library, and a veto that survives an enabled rerun. A failed save leaves the editor showing the persisted value.

### U5. Deliver intervals and skip through the active player

**Depends on U1. Covers R5–R7 and AE2–AE4.** Add an episode-scoped read for the chosen video edition alongside existing playback information. Resolve the episode to its library, authorize the supplied episode/file pair, then return all effective intervals on that placement in start order. The second episode in a shared file stays reachable while the viewing context still names the first. Include episode ID, segment type, start and end in source-file seconds. Exclude vetoes, stale hashes and inaccessible associations. Document the additive read in OpenAPI and update generated types, live-query coverage and sampled refresh so a correction reaches an open player. Other playback callers retain their existing contract. [Playback information service](../../src/Catalog/Infrastructure/VideoPlaybackInformationService.php)

Register `video.auto_skip_intro` as a user-scoped Boolean defaulting to false. Use the existing user settings read, save and reset paths. Add a labeled switch in web Settings. Put a keyboard-operable Skip Intro control in the existing video overlay. Use the coordinator's `requestPlayback` seek to the active interval's end. Compute membership from confirmed source-file time, including the encoded presentation offset.

The local runtime that owns the active destination issues auto-skip after playback or resume enters the interval. A controller showing a remote player can request a manual seek but cannot issue a second automatic one. Scope one outstanding seek to the exact source, interval and entry. Handle pending/rejected seeks without a command loop. Leaving and deliberately re-entering restores eligibility. Paused scrubbing preserves pause. Use a separate query key for each episode/file pair and discard stale results after source changes. [Video runtime](../../ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx) · [Player overlay](../../ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx)

Verify exact endpoint inclusion, saved/reset preference, resume inside, rewind, source switch, alternate edition, two members with different grants or settings, remote ownership and failure of a seek. Check actual playback and saved progress after both original delivery and an encoded seek in Chromium and Firefox. [TV browser suite](../../ui/web/tests/e2e/tv/series-playback.spec.ts)

### U6. Measure accuracy and publish acceptance evidence

**Depends on U2–U5. Covers R1–R10 and AE1–AE6.** Prepare labeled seasons with independently recorded episode/file identities, intro boundaries or confirmed absence, usable-chapter status, and provenance. Separate development and held-out seasons. Include chapterless consistent intros, pilots, delayed cold opens, credits sharing the theme, alternate editions and multi-episode files. Generated files give deterministic timing and concurrency checks. Report those separately from the measured season cohort. Use redistributable or locally authorized media and publish labels or aggregate evidence as rights permit.

Run the release detector without manual corrections. Count every labeled episode in its applicable denominator, including missed, failed and ambiguous detections. Fix the episode/edition selection in the manifest before running so extra editions cannot inflate the rate. Record the test set version, detector version, counts, both rates, path breakdowns and boundary error for misses. Record zero-denominator cells as unmeasured. Put results and the one-consumer drill in maintained documentation and link them from the roadmap. The approved contract sets the two-second tolerance and requires publication. It supplies no percentage cutoff. If a season corpus is unavailable, qualify the deterministic examples and leave the season hit rate open.

## Verification Contract

| Evidence | Gate |
| --- | --- |
| Catalog, worker, HTTP and CLI | Run focused PHPUnit suites in the CI image, then `make ci`. Include PostgreSQL fresh/upgrade schema validation, naming, race, admin parity, command docs and Messenger wiring checks. |
| Native detection | Use the shipped worker FFmpeg to extract and compare real audio. Check calibrated start/end, actual process cancellation and the versioned held-out season report in U6. |
| Web and playback | Run `yarn --cwd ui/web test` and the web type gate. Start the isolated preview with `make preview-up`, then `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless`. Use real media and observe a completed seek and subsequent progress. |
| Worker isolation | On a disposable one-consumer instance record season generation, scan commit and player progress before final publication, then verify the season completes. A queue receipt alone cannot prove progress. |
| Release evidence | Run the applicable repository release gates when shipping. Record actual suite counts, static gates, measured rates and any failed examples in `ROADMAP.md`. |

Use the [testing guide](../../docs-book/part-2-developer-guide/testing/README.md) for runners. For browser assertions, wait for the accepted seek and subsequent media progression. [Browser gate precedent](../../docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)

## Definition of Done

- The chapter, fingerprint, manual and no-intro paths work from scan through playback on the correct file and library.
- All six acceptance examples pass, including two occurrences in a shared file and progress on a single-consumer host.
- Admin and CLI corrections survive reruns and stale workers. A member's opt-in affects only that member's playback.
- The published cohort report and roadmap checkpoint identify the tested versions, denominators and verification results. The implementation lead completes simplification and code review before shipping.
