---
title: Continue Watching, Up Next and episode autoplay - Plan
type: feat
date: 2026-11-28
topic: episodic-viewing
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Continue Watching, Up Next and episode autoplay - Plan

## Goal Capsule

- **Objective.** A member can pick up a movie or series on another device and continue into the next episode when the credits begin.
- **Product authority.** This plan covers both web rows, their member APIs, episode outro detection and the web player's autoplay behavior.
- **Dependencies.** The TV library supplies playable episodes in the series' selected order. Skip Intro supplies episode and file specific segment analysis. [TV library checkpoint](https://github.com/baander-app/baander/blob/0c908102da0032438109c493ad82f441444b9907/ROADMAP.md#tv-series-libraries-checkpoint-2026-11-28) · [Skip Intro checkpoint](../../ROADMAP.md#skip-intro-for-tv-episodes)
- **Means.** The server selects the rows from personal viewing state and records an autoplay transition at the destination's acknowledgement (KTD1–KTD4).
- **Execution.** One local feature branch, `feat/episodic-viewing`, with independently checked units and one eventual change for review. The implementer owns integration, verification and the delivery checkpoint. The owner decides when to push.
- **Stop conditions.** Preserve local viewing history, intro contracts and the confirmed product rules. Report any missing held-out detection evidence at the acceptance checkpoint.

---

## Product Contract

### Summary

Continue Watching will reopen a movie or episode at the member's saved position. Up Next will offer the next unwatched episode when the member has finished watching the current one. At the first credits, the player will give the member time to cancel before advancing.

### Problem Frame

The TV Home component labels a row Continue Watching, but its recent-activity feed returns no TV entries. The active TV landing route opens the series browser. [Web routes](../../ui/web/src/features/layout/routes.tsx) Movie Home shows recently watched titles. Neither listing tells a member which unfinished file to resume or which episode follows the one they finished. Baander already records the resume position per member and file and the watched mark per member and title. [TV Home](../../ui/web/src/features/tv/pages/TVHomePage.tsx) · [Movie Home](../../ui/web/src/features/movies/pages/MoviesHomePage.tsx) · [Recent activity](../../src/Activity/Interface/Controller/UserRecentController.php) · [Viewing state](../../CONCEPTS.md#watched-state)

### Key Decisions

- **Follow the member forward.** An earlier missed or unmarked episode should not send a member back through a season. Governs R4 and R6.
- **Give an unfinished series one place to resume.** Once the next episode is in progress, the member chose to find it in Continue Watching. Governs R5.
- **Offer the first credits.** The member can cancel to see a mid-credits or post-credits scene. Governs R8, R10 and R11.

### Requirements

**Continue Watching and Up Next**

- R1. Provide a member API endpoint for each row. The web rows use the same selection and ordering that native and TV clients receive.
- R2. Continue Watching lists playable movies and episodes with a positive saved resume position, most recently played first. Opening an entry resumes the corresponding file, including a partial rewatch.
- R3. Both endpoints return only titles the requesting member can currently play and enough title, episode and playback information to open each entry.
- R4. Up Next selects one available unwatched episode per active series by moving forward from the member's last watched episode in the series' selected order. It crosses season boundaries and excludes season-zero specials by default.
- R5. While a series has an episode in progress, Continue Watching handles the resume and Up Next omits the series. A series with no eligible successor also drops out of Up Next.
- R6. Unmarking an earlier episode preserves the member's place farther ahead. Unmarking the episode they just finished makes that episode eligible again, with its resume position cleared.
- R7. Up Next expires a series after an operator-configurable period since the member last played it, initially 30 days. Playback reactivates the series, and expiry preserves watched marks and resume positions.

**Outro detection and autoplay**

- R8. Extend episode segment analysis to identify the start of the first end credits on the timeline of the episode and edition being played. Leave an uncertain or unattributable boundary unknown.
- R9. Autoplay is enabled by default. A member can disable it across devices while retaining access to both rows.
- R10. With autoplay enabled and a playable successor available, the active player shows its title and starts a 10-second countdown at the detected credits. When the credits boundary is unknown, start the countdown at playback end.
- R11. Cancelling the countdown keeps the current episode playing through any remaining scenes and suppresses further automatic advance for that viewing. Disabling autoplay suppresses both the countdown and the automatic advance.
- R12. When the countdown advances playback, mark the departing episode watched even if the credits began before the ordinary completion threshold. Showing or cancelling the countdown retains the usual progress rules.
- R13. Advance once on the active viewing destination. On a multi-episode file, preserve the following episode on the same timeline and never restart it from the beginning of the file or skip its remaining content.

### Actors and Flows

- A1. A member watches on one or more devices, marks titles watched or unwatched, and controls autoplay.
- A2. An operator sets the inactivity period.
- F1. A1 pauses an episode. Another device reads the rows and opens the same episode at its saved position. Finishing it makes the next eligible episode available on that device's next read.
- F2. During playback, the active player determines the successor using the current episode and the same catalog order as Up Next. It applies R8–R13 to play that successor or let A1 finish the credits.

```mermaid
flowchart TD
    P[Episode in progress] --> C[Continue Watching]
    P -->|Finish episode| F[Look forward in series order]
    F -->|Eligible successor and recent playback| U[Up Next]
    U -->|Start successor| P
    U -->|Inactivity window expires| H[Hide series from Up Next]
```

### Acceptance Examples

- AE1. **Cross-device season boundary (R1–R5).** A member finishes the S01 finale on a TV. On the next web read, S02E01 appears in Up Next. A season-zero special stays out. Pausing S02E01 at 12:00 moves the series to Continue Watching, and a third device resumes at 12:00.
- AE2. **Unwatched edits (R2, R4–R6).** After finishing E05, the member unmarks E02. Up Next still offers E06, and E02 has no resume entry. In a separate run, unmarking E05 itself makes E05 eligible again. Restarting it and pausing halfway puts it in Continue Watching.
- AE3. **Member and file identity (R1–R3).** A member pauses one edition of a movie at 24:00. The row opens that edition on another device. Another member cannot see this position, and loss of access removes the entry.
- AE4. **Inactivity (R5, R7).** With the window set to seven days, a series last played eight days ago has no Up Next entry. Its watched marks survive. Playing and finishing another episode makes the series eligible again.
- AE5. **First credits and cancellation (R8–R12).** E05's credits begin at 88% and a scene follows. If the countdown expires, E06 starts and E05 counts as watched. Cancelling lets the scene play and the countdown stays dismissed through playback end.
- AE6. **Preference and missing marker (R8–R11).** With no reliable credits boundary, the enabled player waits for the end and offers the full countdown. Disable autoplay on one device, then play the episode on another. No countdown appears and playback stops at the end. Up Next remains available.
- AE7. **Shared file and final episode (R3–R5, R8, R12, R13).** E01 and E02 occupy one file. Advancing at E01's identified credits leaves E02 available on that file and marks only E01 at that transition. If the internal boundary cannot be attributed to E01, playback continues through E02. At the final episode of a series with no playable successor, the player offers no countdown.

### Scope Boundaries

Native and TV clients consume the row APIs. This plan covers client changes in the web application. Continue Watching covers movies and episodes. Outro detection and autoplay cover episodes. Personal rows follow Baander's existing watch-party progress policy. [Resume position](../../CONCEPTS.md#resume-position)

### Detection Evidence

Validate first-credit timing against independently labeled episodes and editions. Report correct starts, missed starts and false triggers separately, including chapters, chapterless credits, theme music before the credits, post-credits scenes and shared files. An unknown marker exercises the end-of-playback fallback. The existing intro accuracy report distinguishes generated fixtures from real seasons. [Skip Intro accuracy report](../verification/skip-intro-accuracy.md)

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Record the opened title on accepted progress.** Activity owns the file resume, title watched mark and member-series playback record. Catalog validates which title and placement the member opened. A watched timestamp alone can come from a manual edit. Applies to R2–R7. [Progress handler](../../src/Activity/Application/CommandHandler/RecordVideoProgressHandler.php) · [Resume repository](../../src/Activity/Infrastructure/Doctrine/Repository/ResumePositionRepository.php)
- KTD2. **Use one ordered successor lookup with two starting points.** Up Next starts at the last episode the member finished through playback and consults its current watched mark. The player starts strictly after the episode it is playing, even while the home row is suppressed. Both use current library grants, selected ordering and actual file availability. Applies to R3–R7 and R10. [Catalog query](../../src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php)
- KTD3. **Keep the credits point and the successor start separate.** Extend the season analysis worker with episode/file-specific first-credit evidence. For an internal shared-file transition, also require an attributable start for the following episode. Applies to R8, R10 and R13. [Chapter ownership](../../src/Catalog/Application/Intro/EpisodeChapterOwnership.php) · [Analysis handler](../../src/Catalog/Application/MessageHandler/DrainIntroAnalysisHandler.php)
- KTD4. **Let Session own the advance.** Use an additive operation bound to the current viewing and endpoint capability. Persist the source episode and chosen target with the runner command. The successful acknowledgement applies early completion once. Applies to R9–R13. [Coordinator](../../src/Session/Application/Service/PlaybackCoordinator.php) · [Browser session recovery evidence](../solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)
- KTD5. **Expose the combined row through the API and filter it on the media homes.** The routed TV landing page shows episodes and Up Next. Movies Home adds movie resumes beside Recently Watched. Applies to R1–R3. [Routes](../../ui/web/src/features/layout/routes.tsx) · [Movie Home](../../ui/web/src/features/movies/pages/MoviesHomePage.tsx)

### Data ownership and compatibility

The physical file remains the unit of resume. Store its validated viewing origin on the same conditional write as the position. Store the member's last accepted playback instant and last completed episode identity per series. Compare accepted observation times across devices and files before replacing the series record. A deliberate rewatch can establish a new last-completed episode. Clearing a mark by hand changes eligibility without advancing playback time. Catalog resolves retained episode identities against the current provider ordering whenever it reads the row.

Use a forward migration that retains every file cursor, clear fence and watched mark. For pre-existing positive cursors, recover the opened title where there is a unique current playable attribution. For an ambiguous shared file, preserve the existing title-page resume and wait for a validated opening to identify a row card. Recover a historical series anchor only where playback evidence identifies both the completion and the episode. Manual marks and clear timestamps alone cannot establish this. Include a seeded upgrade in U1.

Across contexts, call application ports. Catalog owns library access, episode ordering, availability and the read resources. Activity owns viewing writes and the projection of member state. Session owns command admission, replay, transfer and acknowledgement. Catalog workers publish segment evidence and its file revision. UTC instants, named keys and indexes, lock order and schema checks follow the [database naming guide](../../docs-book/part-2-developer-guide/development/database-naming.md) and [PostgreSQL guidance](../../.agents/skills/postgres-remediation/SKILL.md).

---

## Implementation Units

### U1. Preserve viewing origin and series progress

**Covers R2, R4–R7, R12 and AE2–AE4.** Extend the accepted resume upsert, the Catalog watchable target, the progress handler and the watched-mark remap path. [Watchable lookup](../../src/Catalog/Infrastructure/Doctrine/WatchableTitleLookup.php) · [Manual watched handler](../../src/Activity/Application/CommandHandler/SetWatchedHandler.php) · [Mark reassignment](../../src/Activity/Infrastructure/Doctrine/WatchedMarkMove.php)

Add nullable validated origin to file state and a unique member/series record with playback time, completed episode and completion observation time. Keep the existing movement threshold, clock-skew handling, manual clear fence and watch-party exclusion. Update the projection only after an accepted personal report, inside the parent-locked transaction. An older report on another file cannot move the series back. On full completion of a shared file, apply the existing marks to its linked episodes and anchor at the last completed regular episode in the current order. On ordinary partial playback, update series activity without moving the completion anchor.

Carry unambiguous origin and anchor changes through catalog reassignment, merge or provider reordering. Drop invalid attribution while retaining the file resume. Update user-scoped live-query invalidation for accepted origin changes, anchor changes and manual clears. Test new and upgraded databases, an older second-device report, unmark versus late progress, account isolation, shared files across libraries, remapping and replay. Inspect actual PostgreSQL constraints and triggers as well as Doctrine schema synchronization.

### U2. Serve both rows and resolve playable successors

**Depends on U1. Covers R1–R7 and AE1–AE4.** Add authenticated private, non-shared-cache GET endpoints for Continue Watching and Up Next under the member API. Give Continue Watching an optional movie/episode filter and use stable pagination. Provide a scoped episode/file read for the player's next candidate. Publish native OpenAPI resources and regenerate the web client. [Catalog read port](../../src/Catalog/Application/Port/MemberVideoCatalogReadInterface.php) · [Video viewing projection](../../src/Catalog/Infrastructure/Doctrine/Query/VideoViewingProjection.php)

Return public title and video identities, movie/episode kind, display title, series and season/episode labels where applicable, and the precise file cursor for resume. Group multiple versions of a title into one entry using its most recently played available version. Suppress a series from Up Next only for a currently playable positive episode resume. Rank eligible series by last personal playback, with a stable public-ID tie-break. Exclude season zero for ordinary successor selection, skip watched or unavailable candidates, and stop when no playable later episode exists. An unmarked current anchor is eligible in the home row. Apply the expiry at the configured cutoff on reads, including when no background job or database write occurs. Return the earliest expiry for the visible Up Next page so the web client can refetch at that instant. Use the existing operator settings surface for the positive day count with default 30. [Activity settings](../../src/Activity/Application/Settings/ActivitySettingDefinitions.php)

Reduce candidates in batches, check real file availability before returning an item, and fill the requested page after exclusions. Verify grant revocation, missing paths, stable ties, an earlier unmark, rewatch, time expiry and season boundaries against PostgreSQL. Inspect representative query plans for members with large histories and many series. Verify API authorization and generated public-ID contracts.

### U3. Publish attributable first-credit evidence

**Can proceed alongside U1. Covers R8, R10, R13 and AE5–AE7.** Extend the existing season worker, leased checkpoints and revision-fenced publication. Store the first-credit point by placement/episode link and file revision. The current intro schema accepts only intro decisions. Introduce an outro-specific point representation and isolate writes by segment kind. Keep existing intro intervals, corrections, routes, enablement and rerun behavior. Queue outro analysis for existing playable TV seasons and on subsequent scans or replacements. The intro enablement check applies only to intro work. Use the playback-end fallback while the worker has no reliable credits point. [Intro schema](../../migrations/Version20261128170000.php) · [Library settings](../../src/Library/Application/Service/LibraryIntroSettings.php) · [Intro decision store](../../src/Catalog/Infrastructure/Doctrine/Repository/IntroDecisionStore.php)

Prefer the earliest usable end-credit chapter within the attributed episode range. For chapterless episodes, use the existing bounded audio extraction to locate recurring end-credit candidates across distinct episodes. Establish first *visual* credit onset through corroborating evidence, such as alignment with independently attributed credit chapters or a validated visual transition at the acoustic candidate. Reject opening themes, music that starts over dialogue and competing matches without enough evidence. Search within each owned episode, including the earlier part of a shared file. Persist unknown when evidence cannot distinguish the onset. Qualify the chapterless path against U7 before letting its candidates drive a countdown. [Intro detector](../../src/Catalog/Application/Intro/IntroDetector.php) · [Audio extraction](../../src/Transcode/Infrastructure/FFmpeg/RawAudioFingerprintAdapter.php)

Deduplicate compatible extraction windows within the existing worker budget. Fence checkpoints and reads by file hash, placement, episode membership, analysis generation and evidence version. A stale lease, changed edition or reassignment cannot publish or serve an old marker. An intro-only disable or purge must leave valid outro evidence intact. Serve the known point, current edition and proven episode ranges through the scoped playback read. Verify chapter-only and chapterless paths, worker resume, simultaneous replacements, no conflict with a manual intro, and no guessed internal boundary.

### U4. Coordinate and acknowledge one advance

**Depends on U1–U3. Covers R9–R13 and AE5–AE7.** Extend Session's operation, authenticated controller, store and coordinator. Keep ordinary load, pause and acknowledgement payloads valid for existing clients. Store the member autoplay setting through the user preference definitions, default true. [Session controller](../../src/Session/Interface/Controller/PlaybackController.php) · [Playback store](../../src/Session/Application/Port/PlaybackStoreInterface.php) · [Video preferences](../../src/UserPreference/Application/Settings/VideoSettingDefinitions.php)

For each viewing, identify the source by logical title, file and viewing generation. Bind a countdown cancellation to this viewing, including reconnects and transfers. Watch-party playback does not admit a personal advance or update member history. A fresh explicit load starts a new viewing. At expiration, send the advertised successor identity, source generation, expected revision, active incarnation and stable request ID. Under the Session lock, authenticate endpoint ownership, check transfer and pending-command state, preference, cancellation, library access and current successor. Refuse stale source or changed target. Persist the chosen transition with the dispatched command. No new operation should give arbitrary controllers authority to complete an episode.

For different files, prepare the successor through the existing load path. For adjacent episodes in the same file with a proven start, switch viewing identity on the existing presentation and seek to the successor start only if the cursor is earlier. Preserve a later cursor inside that successor. If no internal start can be attributed, let the file run through. At physical file end, use the last episode actually covered by full-file completion to look forward, without replaying episodes from that file.

Apply the Activity completion through an application port in the successful runner acknowledgement transaction. Mark only the departing episode for an early transition, update the series record, fence delayed source progress by its viewing generation, and immediately assign the absolute cursor to the successor for an internal switch. Distinguish an applied load from command enqueue, disclosure, rejection and expiry. Replayed acknowledgements are idempotent. Preserve the ordinary physical-file completion threshold for natural playback. Extend coordinated progress reports with the viewing generation, preserve the existing progress endpoint for other callers, and exercise the file's clear fence for a delayed legacy report. Document and test the acquisition order from Session to catalog parent to Activity rows, including manual edits and transfer races.

### U5. Put both rows on their routed pages

**Depends on U2. Covers R1–R7 and AE1–AE4.** Render the episode rows on the actual `/tv` route, which currently shares the series browser with `/tv/shows` and `/tv/browse`. Keep the existing series listing and browse aliases. Add the movie-filtered row on `/movies` alongside the current Recently Watched section. [Series browser](../../ui/web/src/features/tv/pages/TVSeriesPage.tsx) · [Media home component](../../ui/web/src/shared/components/media-type-home-page.tsx) · [Playback intent](../../ui/web/src/features/catalog/services/video-playback.ts)

Use generated queries keyed by signed-in member and filter. Refetch on relevant live updates, return to the page, changes of access and the next expiry boundary while the page is visible. Open the returned file and title identity directly with its server cursor. Reuse existing media cards, loading feedback, link names and keyboard navigation. Verify the actual landing routes, versions with different resumes, both member accounts, manual unmark, expired series and an update observed by a second browser.

### U6. Show and cancel the countdown on the active player

**Depends on U2–U4. Covers R8–R13 and AE5–AE7.** Keep countdown state in the coordinated runtime and render it in the active video overlay. Provide the autoplay toggle in member video settings. [Playback runtime](../../ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx) · [Player callbacks](../../ui/web/src/features/catalog/hooks/useBaanderPlayer.ts) · [Overlay](../../ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx) · [Viewing reporter](../../ui/web/src/features/catalog/hooks/use-video-viewing-reporter.ts)

On eligible playback crossing the known boundary, show successor title, seconds remaining and a keyboard-accessible Cancel action. Use one deadline for the local countdown, announce the offer once to assistive technology and keep Cancel usable in fullscreen. Suspend it while the member pauses, dismiss it on seek back before credits, and recheck the setting and ownership before dispatch. A visible cancellation takes effect immediately and survives refresh for that viewing. Block early automatic advance when ownership, preference or segment evidence is unresolved.

Natural end already pauses the coordinated session. Preserve that reconciliation and allow a full 10-second fallback for an eligible episode without a marker. If known credits end less than 10 seconds after onset, finish the existing countdown once while the presentation is stopped. Handle direct and HLS end paths, manual pause versus natural stop, seeking, cancellation, teardown, remote transfers, command rejection and retry. On a same-file transition flush the departing reporter, change logical identity and preserve decoding/cursor continuity. Verify actual playing media and absolute source time in both browsers. [HLS end restoration](../solutions/runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md)

### U7. Qualify detection and the cross-device flow

**Depends on U1–U6 for final acceptance. Start independent labeling before U3 tuning. Covers R1–R13 and AE1–AE7.** Extend the benchmark method with separate development and held-out seasons. Pin the episode, edition, hash, chapter provenance, first visual credit and any verified internal successor start. Include real and generated media, ambiguous negatives, music starting over dialogue, alternate edits and closing scenes. Keep labels independent of detector output. [Intro benchmark](../../scripts/intro/benchmark.php) · [Prior detection results](../verification/skip-intro-accuracy.md)

Freeze the detector before held-out evaluation. Report correct starts within two seconds of the label, misses, premature/other false triggers, failures and signed timing errors. Separate chapters from chapterless input and generated clips from real episodes. Include all eligible labels in the denominators. Demonstrate both evidence paths on positive cases and abstention on ambiguous inputs. If real examples or a usable chapterless path are missing, record the unverified cases and keep detection acceptance open.

Exercise AE1–AE7 through the member endpoints and routed web pages. Run a two-device case with the destination transfer racing an expired countdown and a same-file case with a late E01 progress report after E02 starts. Check the stored marks, cursor, active title and runner acknowledgement in addition to visible cards.

---

## Verification Contract

| Gate | Evidence required |
|---|---|
| Activity and catalog | Run the focused cases in the CI image, including [watched commands](../../tests/Functional/Activity/WatchedControllerTest.php), [member catalog reads](../../tests/Integration/MemberVideoCatalogReadTest.php), new row API acceptance and two-connection races. Confirm fresh install and preservation of seeded local data. |
| Detection | Run [detector](../../tests/Unit/Catalog/Application/Intro/IntroDetectorTest.php), [worker](../../tests/Unit/Catalog/Application/MessageHandler/DrainIntroAnalysisHandlerTest.php), [leased run](../../tests/Integration/IntroAnalysisRunsTest.php) and real FFmpeg cases in the CI image. Publish U7's labeled results separately from regression suite totals. |
| Session | Exercise request replay, duplicate acknowledgement, late reporter, cancellation, stale revision, rejected load, missing target, reconnect and transfer using disposable backend services. Assert one acknowledged transition and its committed state. |
| Web and public clients | Regenerate OpenAPI and the tracked client. Run `yarn --cwd ui/web generate:check`, `typecheck`, `lint` and `test` using the respective package scripts. With the isolated preview ready, run the TV, movies and coordinated-playback Playwright cases on Chromium and Firefox using the explicit preview URL. |
| Repository | Run `make ci` and the full applicable web gates. Check Doctrine mappings, PostgreSQL schema sync, named constraints, authorization matrices and generated public IDs. Record commands, counts, static gates and any open evidence in the roadmap. [Testing guide](../../docs-book/part-2-developer-guide/testing/README.md) |

---

## Definition of Done

- U1–U2 pass database, authorization and row contract checks, including fresh and upgraded member data.
- U3 and U7 produce independently labeled first-credit results and preserve existing Skip Intro behavior.
- U4–U6 prove that a second device sees the correct episode and that cancellation, preference and a destination change cannot cause a duplicate advance.
- All seven acceptance examples are exercised. The roadmap records the revision, suite counts, static gates, detection denominators and any unmet criterion. Remove abandoned experiments and temporary fixtures from the delivery diff.
