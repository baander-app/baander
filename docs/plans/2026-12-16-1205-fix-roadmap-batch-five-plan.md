---
title: Roadmap Batch Five, December 2026 - Plan
type: fix
date: 2026-12-16
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
deepened: 2026-12-16
---

# Roadmap Batch Five, December 2026 - Plan

## Goal Capsule

- **Objective:** a member who pauses a movie and moves to a point that falls on a segment boundary sees the frame there in Firefox, as in Chromium, instead of a wait that never ends. An artist merge completes when a member stores a recommendation or favorites the target artist while the merge runs. The two log-agent tests that failed under a CPU limit pass on a loaded runner, and a final log collection that completed is no longer reported incomplete. The owner has the selection replay's figure over the runs since the test runner consolidation landed, with a recommendation on targeted CI runs. The roadmap lists only what is still open.
- **Means:** three parallel worker groups plus the lead (Sequencing). Coverage is compared in whole ticks (KTD2); an artist merge retries a move that meets the target's row (KTD3); the log tests tick until the state they assert, and the agent writes its checkpoint answer atomically (KTD5, KTD6); the replay runs again at the end of the batch (KTD7). Behaviour changes are proven by failing-first tests.
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability, change an API or protocol contract, or change when a paused generation is ready beyond the boundary case of R1: record it in ROADMAP.md and skip the change.
  - U2's two-session test does not fail before its change: change no merge code, and record the attempt with the race still open, as the roadmap entry requires.
  - U3 or U4 finds collected records lost, rather than collected a cycle late or misreported: stop and send the lead the evidence; it becomes a product decision.
  - Neither U4's mechanism test nor its probe (200 checkpoint requests under the limit) shows a partial read: change nothing on the answer's path, and record what they showed (KTD6). R10's fix and the CLI's status line stand on their own tests.
  - U5's figure is under a tenth: U11 of the consolidation plan stays held and the owner decides (KD3). U6 does not start.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - Media libraries and disc backups are the user's data: tests use generated fixtures only.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, after a Greptile review of its local commits, and is pushed to `origin` and `baander-github` (AGENTS.md). Workers in their own linked worktrees take the groups in Sequencing and do not stage or commit. The lead integrates, runs the authoritative checks, commits, and owns the files named under Sequencing.
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Close the fifth roadmap batch. Published-media coverage compares a cursor in the track's own ticks, so a paused seek that lands a float step below a segment's end waits for the next segment before the worker holds its producer. An artist merge that meets a duplicate the target gained while it ran drops the source's copy and completes; favorites follow once their race reproduces. The uncertain-reconnect log test ticks until the state it asserts, and the log agent writes its final checkpoint answer atomically. The selection replay runs again after this batch's landings, and its figure decides U11 of the test runner consolidation under that plan's stop condition.

### Problem Frame

The owner chose this batch on 2026-12-16 at about 02:05 CET ("Plan batch five", the recommended option, whose description named these four items).

**The Firefox drill.** GitHub CI run 49652217511 on `3989f2648` failed `worker-firefox`: the two-command drill timed out in `final-seek-paused` (`ui/web/tests/e2e/two-command/browser.mjs`). Its failure dump shows Firefox 157 paused at 8.332999999999998 s, ready state 1, seeking, buffered `[[6.0315, 8.333]]`, no decoded frame, on generation 17 with start time 16.667 and position 25. The paused thumb, 35.39, made the drill's target 25 s, which is a keyframe of the fixture movie (x264's default interval at 30 fps puts one every 8.333 s). A stream copy starts one keyframe before the target's own (`CopySourceTiming::boundary`), at 16.667, so the local cursor is 25.0 − 16.667 = 8.332999999999998 in PHP and in the browser: one float step below the end of video segment 0, 133 328 ticks at 16 kHz. `PublishedTrack::covers` compares unrounded ticks (133327.99999999997 < 133328) and counted the cursor as covered by segment 0. `TranscodeSessionSubscriber` then reported the paused generation ready and stopped the copy with SIGSTOP. Firefox rounds a seek to whole microseconds, 8 333 000, which is the strict end of the buffered video, and waits for data. hls.js never ends a growing playlist, and for 44 s the video playlist held one segment. The job passed on the three runs before and on `d9f098301` after: the target is 25 only when the paused thumb rounds to 35 or 39, and the worker's 100 ms coverage poll must fall between the copy's publication of audio segment 1 and of video segment 1.

**The artist merge race.** `ArtistRecommendationMerge::merge()` deletes the source's rows that the target duplicates and then updates the rest to the target, at each end, in separate statements. A recommendation under the target key that another session inserts while the merge runs is invisible to the delete's snapshot. When the update reaches the same key, it waits for that transaction and fails with 23505 once it commits, and the whole artist merge rolls back, with the admin merge or MusicBrainz match apply that called it. The member lock the roadmap entry names is an advisory lock per user that only the member write path takes; generation runs store song recommendations only, so members are the writers of artist rows today. `ArtistFavoriteMerge` has the same two-statement shape against `AddFavoriteHandler`. `AlbumFavoriteMerge` already moves favorites in one statement that yields to such a row, and `AlbumMergeRaceTest` proves it with a favorite still in flight.

**The log-agent tests.** Batch four's log worker reproduced the partial-spill flake by limiting the test lane's `app` container with `docker update` after its migrations (ROADMAP.md "Master CI", `ff5beffdd`). Under that harness two other tests failed once each, each at a different setting:

- `testAStreamThatEndedWithoutRecordsReconnectsUncertain`, at `--cpus 0.25` (1 of 20 runs), on its missing-boundary note. Its fake daemon writes headers, body and close in separate steps. A throttle longer than the collector's 50 ms read window splits one session across two ticks, and the note arrives a tick late. No record is lost or duplicated.
- `testIndependentAgentServesAuthenticatedReadsAndBoundedLocalCheckpointThenStopsOnSigterm`, at quota 2500 with period 10000 (1 of 6 runs), with "Final log collection incomplete.". The whole test took 2.38 s. Waiting out its 2 s checkpoint deadline takes at least about 3.4 s, so the checkpoint call failed fast. `CheckpointExchange::process()` writes `<id>.response` in place, while the agent's `/checkpoint` handler polls `result()` from another coroutine with Swoole's file hook on. `result()` reads without a lock and throws on an empty file, and the handler answers 422. The request side already writes a temporary file and renames it. A false "incomplete" makes worker retirement record a collection gap that did not happen. The CLI prints the same line for every non-200 answer and for a transport failure, so the failure does not say which path it took. Beside it, `process()` decodes a request file before it removes it and outside its own error handling, and the collection timer runs `process()` and the regular cycle in one `try`: a request file that cannot be decoded fails every cycle and stops regular collection until someone removes it.

These facts come from batch four's log worker's runs; neither failure was reproduced for this plan.

**The selection replay.** The consolidation plan stops before U11 when selection would save under a tenth of check-job minutes. The replay over the newest 50 GitHub `master` push runs (49113067647 to 49581575975) put the saving at 5.1% (342 of 6,733), with 42 runs selecting everything, mostly because the consolidation kept changing shared inputs, and ROADMAP.md asks for the replay again once U6 to U8 have landed. They have: U8 landed as `2ce219cc8` on 2026-12-15, and `a012f55a2` was the consolidation's last change to a shared input. On 2026-12-16 at 11:40 CET only six completed `master` push runs postdated U8, so the newest 50 still reach back into the consolidation. Selection can also save only what jobs do not claim: nine selectable jobs claim the CI image's whole build context, and the backend group claims all of it except `ui/web/src`. A change to the backend can therefore skip only `frontend-quality`, `dsp-quality` and the six registry jobs (`packages/baander-configuration/resources/test-suites.json`, `selection`). U11 also waits for a passing scheduled full run, and no scheduled `ci.yaml` run had appeared on GitHub by then.

### Key Decisions

- KD1. **The paused-ready rule stays.** A paused generation is ready once the fragment that holds the cursor is published (CONCEPTS.md, "Ready runway"); this batch only decides which fragment holds a cursor at a segment's end. A runway for paused generations would reverse the choice `29a83b3c8` made and is the owner's call (Scope Boundaries). Governs R1, R2.
- KD2. **When both artists hold the same recommendation or favorite, the merge keeps the target's**, also when the target's row arrives while the merge runs. No API answer changes. Governs R3, R4.
- KD3. **Under a tenth, U11 stays held for the owner**, as the consolidation plan's stop condition requires. The owner's standing instruction to take the recommended option does not build it; holding changes nothing. Governs R8.

### Requirements

**Playback**

- R1. A cursor less than half a tick of a track's timescale below the end of a published segment counts as covered only by the next segment. The worker neither reports a paused generation ready nor holds its producer until that segment is published, and stream signing waits for the same segment.
- R2. Coverage of every other cursor, of a track's start lead-in, and of the end of a complete presentation is unchanged. In a complete presentation, a cursor that rounds onto the last segment's end stays covered by that segment.

**Catalog**

- R3. An artist merge completes when another session holds or commits, while the merge runs, a recommendation under the target artist that duplicates one of the source's. The target's row stays, the source's goes, and every moved row keeps its ID, public ID, score, position, origin, user, name and times.
- R4. An artist merge completes when a user who favorited the source favorites the target while the merge runs, and the user keeps one favorite of the target, once a two-session test shows today's merge failing (KTD4).

**Master CI**

- R5. `testAStreamThatEndedWithoutRecordsReconnectsUncertain`, and each sibling that fails when its fake daemon delays its body past the read window, passes however many collector cycles the runner needs, and still asserts the same notes and records.
- R6. A final collection that completed before its deadline is answered complete, and a failed checkpoint names the answer it got. `testIndependentAgentServesAuthenticatedReadsAndBoundedLocalCheckpointThenStopsOnSigterm` passes under the CPU limit that failed it, with its 2.0 s stop bound unchanged.
- R10. A checkpoint request file that cannot be decoded is removed without stopping regular collection.

**CI selection**

- R7. The selection replay runs again after this batch's landings. ROADMAP.md records its saved share, its run window, how many runs selected everything and why, and the share over the runs whose green base already contains `a012f55a2`.
- R8. U11 of the consolidation plan is built only when R7's share over the newest 50 runs is at least a tenth and a scheduled full run has passed on GitHub. Otherwise it stays held and the owner is asked (KD3).

**Record**

- R9. ROADMAP.md loses or corrects each item this batch fixes or closes, with its evidence, and records what stays open.

### Success Criteria

- The boundary cases of U1 fail before its change and pass after. A two-command drill whose final paused target is held at 25 passes in Firefox and in Chromium on a worker image built from the integrated tree, and its receipt shows `final-seek-paused` with `requested` 25.
- U2's race cases fail before its change with SQLSTATE 23505 and pass after.
- The uncertain-reconnect test fails on every run with its daemon's body delayed past the read window before U3, and passes after, delayed or not. U4's mechanism test fails before its change and passes after.
- Twenty consecutive runs of `LogAgentTest.php` pass at `--cpus 0.25`, and twenty runs of the agent test at quota 2500 with period 10000.
- The first GitHub CI run on `master` after the batch passes every job, or each failure is traced to a recorded cause outside these units.

### Scope Boundaries

- Left out by the owner: the Forgejo FFmpeg tag (owner, 2026-12-16: ignore Forgejo), the Dektec SDK pin (a download the owner has not approved), the VATek SDK pin (the lead lands it separately), the Docker Hub token rotation, live-deployment and libvirt proofs, the console log format decision, `ui/rn` and Essentia, Blu-ray fixture work, and `docker/prod/`.
- Considered and not built:
  - A ready runway for paused generations. The research read, but did not test, that Chromium may not decode the last frames of a held presentation that has not ended (`docs/solutions/runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md` saw it at a source's end). KD1 keeps the rule; a drill or player run that stalls with the cursor inside the last frames of a held publication would make it a decision for the owner.
  - A player-side nudge or rounding of the seek target. It would hide a held producer, and a rounded target breaks the drill's fragment-index assertion.
  - A drill that targets a keyframe on purpose. The hold still races the worker's 100 ms poll, so it cannot fail first; U1's unit tests pin the rule.
  - Rows inserted under the source artist's key that commit after the merge's move keep naming the deleted artist, because recommendations and favorites carry no foreign key to artists. Whether every reader skips such a row was not investigated; U7 records it open.
  - A member who favorites the target while the merge's moved favorite is in flight gets the unique-key error from `AddFavoriteHandler`'s ORM insert, which has no `ON CONFLICT`; two concurrent favorites by one user meet the same error today. Not reproduced; U7 records it open.
  - Raising the collector's 50 ms read window, a product constant; batch four's KTD7 rejected that for the same reason as here: a slower runner breaks it again.
  - Moving `LogAgentTest.php` to the native-test manifest, which changes CI placement and fixes no assumption.
  - A request count in the uncertain-reconnect test: a loop that ticks past a session's end opens another, so an exact count would flake on the runners U3 serves.
  - Spool guards beyond R10: failing `request()` on a failed write or rename, sweeping temporary files a crash left, and deriving the answer's path from the request ID. R10's removal already covers a short request file, and a stray temporary file only litters the spool; a spool found filling with them would change the call.
  - A `result()` that treats a partly written answer as not ready; the rename of KTD6 means no reader can see one.
  - A checkpoint queued behind a long regular cycle: the agent's busy guard serializes them, and `compact()` once took 20 to 28 s per sweep at the 500 MB default, against production's 5 s final budget (`docs/solutions/performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md`). The current sweep cost was not measured; a measurement over that budget would make it work.
  - A window option for `select --replay`; the per-run lines already carry each run's base and reason (KTD7).

#### Deferred to Follow-Up Work

- Refreshing three learnings that went stale: the seek-to-end and server-tick documents say their fixes are unmerged (both landed: `7cc63771c`, and `releaseGoneRunner` in `src/Session/Application/Service/PlaybackCoordinator.php`), and the hard-linked dependencies document proposes a runner guard that `StaticCheck::prepareCheckout` has applied to the root `vendor` through `validateDependencies` since `90399d7f9`. This is `ce-compound`'s refresh, outside the batch.

---

## Planning Contract

### Key Technical Decisions

Every decision below with alternatives was taken under the owner's standing instruction to take the recommended option (Assumptions).

- KTD1. **Fix or record.** Each unit ends in a fix verified by its tests or in a ROADMAP.md finding that says why it stopped. The roadmap entry changes in the commit that fixes it.
- KTD2. **Coverage compares whole ticks.** `PublishedTrack::covers` and `coversWithLeadIn` round `position × timescale` to the nearest tick before they add the presentation time offset and compare it with the segment bounds, so a cursor within half a tick below a segment's end lands in the next segment (R1). Firefox places a seek in whole microseconds, rounded, and half a tick is at least 0.5 µs at every timescale up to 1 MHz, so any cursor Firefox rounds onto a segment's end is now covered by the segment after it. Timescales come from the published manifest (Assumptions). Ends stay excluded, so a cursor that rounds onto the last segment's end of a complete presentation would lie in no segment; the subscriber then fails a finished producer that never reported ready ("Encoder exited before publishing complete playable tracks."). `PublishedPresentation::covers` therefore counts such a cursor as covered by the last segment when the presentation is complete (R2). The other callers (`TranscodeSessionSubscriber`'s hold and runway checks, `TranscodeStreamingService::coversCursor`) reach the two predicates through `PublishedPresentation::covers`, so none of them changes. Alternatives: a fixed guard below each segment end, rejected as a second constant to keep in step with the timescale; a runway for paused generations, rejected by KD1; rounding in the player, rejected in Scope Boundaries. Not a bake-off: the alternatives either reverse a settled rule or move the fix away from the predicate that decides the hold.
- KTD3. **An artist merge retries a move that meets the target's row.** Each end keeps today's two statements, the `DELETE … EXISTS` of the source's duplicates and the `UPDATE` of the rest, after the existing delete of rows between the two artists, and runs them under a savepoint inside the caller's transaction. When the `UPDATE` fails with 23505 because another session committed a duplicate under the target key while the update waited for it, the merge rolls back to the savepoint and runs both statements again; the `DELETE` now sees the committed row and drops the source's duplicate, which keeps the target's row (KD2). It rethrows after three attempts, since each further attempt needs another duplicate committed in the same window. The `UPDATE` changes only the merged end, so every row keeps its ID, public ID, origin and other columns; it leaves `user_id` alone, so PostgreSQL runs no foreign-key check on `users`, and a delete by ID that waits on a moved row follows the update and still deletes it. `release()` keeps detaching the managed rows of the source. Alternatives:
  - One statement per end, `WITH moved AS (DELETE … RETURNING …) INSERT … ON CONFLICT DO NOTHING`, as `AlbumFavoriteMerge` moves favorites, rejected: the insert's foreign-key check takes a key-share lock on each moved row's user while the statement holds that user's deleted rows, the child-then-parent order that `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md` traces to a deadlock with account deletion; and a delete by ID that waits on a moved row finds it gone and deletes nothing while reporting success.
  - The member lock, rejected: the merge would have to take one lock per user with rows under the source, and any writer that skips the lock reopens the race, where the unique key decides for every writer.
  - An advisory lock keyed by artist that every recommendation and favorite writer takes, rejected: it adds a lock to every writer and a new step to the catalog lock order, where the unique key already decides.
- KTD4. **The race reproduces with the target's row held in flight, not by interleaving between statements.** The test session inserts a row under the target key and keeps its transaction open. A child process runs the merge, and its update or insert waits on a `transactionid` lock, which `RetagLockRace::awaitLockWait` observes as `AlbumMergeRaceTest` does. The test then commits and reads the child's answer: SQLSTATE 23505 before the change, success after. One held row proves one statement, so each statement gets its own case: the recommendations' source end, their target end, and the favorites move. The child takes a source and a target, as `AlbumMergeRace`'s child does. `ArtistFavoriteMerge` gets the same retry only if its case fails first (R4).
- KTD5. **The uncertain-reconnect test ticks until the state it asserts.** After the rotation, the test ticks a bounded number of times until the missing-boundary note appears; after line 4, until line 4 is collected. Each loop is bounded at 20 ticks, in the loop shape of `ff5beffdd`, and waits on the state that ends its phase, so a later phase cannot pass on an earlier session's issues. The test asserts the same notes and records in the same order. The failing-first proof is deterministic: give the test's fake daemon a `bodyDelay` of 0.2 s, longer than two read windows, and the unchanged test fails at the note on every run. A sibling that uses `stoppedContainer` gets the same loop only if it fails under the same delay; the restart tick of `testRotationWhileTheAgentWasStoppedAfterAPartialSpillReportsTheMissingBoundary` and the single tick of `testExcludedGatewayRecordsNoteEachConditionOnce` are the candidates. The delay cannot reach the six tests built on the streaming fake daemon, so only the CPU-limited runs of the whole file cover them; one that fails there gets the same loop.
- KTD6. **The agent writes its checkpoint answer atomically and reads it once more at its deadline.** `CheckpointExchange::process()` writes the answer to a temporary file in the spool directory and renames it to `<id>.response`, as `request()` already does, so `result()` never reads a partial file. The `/checkpoint` handler in `bin/log-agent.php` calls `result()` once after its wait loop ends, because an answer written during its last 50 ms sleep is otherwise reported as a deadline miss; that edge is read from the code. The test's `--timeout=2` and its 2.0 s stop bound stay: the stop bound tells a drained stop from Swoole's 3 s forced termination (`docs/solutions/runtime-errors/swoole-worker-timer-forces-termination-and-a-parked-generator-exits-255.md`). The CLI's stderr line adds the HTTP status and the agent's `error` after "Final log collection incomplete."; its exit codes stay, and `DockerWorkerContainment` reads only the exit code. `process()` decodes each request inside its per-request handling and removes one it cannot decode (R10). The answer-path change (the atomic write and the last read) lands only when the mechanism test or U4's probe shows a partial read first: decode failures in the test, or 422 answers under the limit. A deadline answer cannot explain the failure, because the handler gives it only after its whole 2 s wait and the failing test took 2.38 s in all; a probe that shows only deadline answers leaves `--timeout=2` as it is and records that they do not explain the failure. Fast 503 "Final collection failed" answers or transport errors stop the answer-path change and go to the lead with the probe's tally and the agent's stderr.
- KTD7. **The replay runs once, at the end of the batch, as the consolidation plan defined it, and the lead derives its breakdown from the output.** `php scripts/test.php select --replay 50` runs after U1 to U4 have landed and their GitHub runs have finished, so its window holds as many post-consolidation runs as possible. Its total decides R8. Each per-run line names the run's base and the reason it ran everything, so the lead counts those runs by cause (consolidation files, other shared inputs, no base) and sums the saved share over the runs whose base contains `a012f55a2`. No code changes.
- KTD8. **One owner per file; no contract change.** Group ownership is in Sequencing. No unit changes `openapi.json`, a migration, the log agent's HTTP answers, or the CLI's arguments. The lead owns `ROADMAP.md` and every other shared hot spot; `tests/Fixtures/Catalog/ArtistMergeRace.php` and `artist-merge.php` are shared fixtures (`MatchApplyRace` uses the first), and `tests/Support/PublishedPresentationFixture.php`, which nine test files use, is a shared helper too, so the lead announces them to live peers before U1 and U2 land.

### High-Level Technical Design

Where a paused seek on a keyframe ends, before and after U1:

```mermaid
flowchart TD
    S[paused seek to source 25 s] --> B[copy starts one keyframe early, at 16.667]
    B --> L[local cursor 8.332999999999998]
    L --> C{which segment covers it?}
    C -- today: float ticks 133327.99999999997 --> S0[segment 0, ends at 133328]
    S0 --> H[worker reports ready and holds the copy]
    H --> F[Firefox seeks 8 333 000 us, the buffered end, and waits]
    C -- U1: rounded ticks 133328 --> S1[segment 1]
    S1 --> W[worker lets the copy publish segment 1, then holds]
    W --> D[Firefox decodes the keyframe at 8.333]
```

The merge race and its reproduction (U2):

```mermaid
sequenceDiagram
    participant T as test session
    participant M as child: artist merge
    participant P as recommendations unique key
    T->>P: insert row under the target key, keep the transaction open
    M->>M: lock both artist rows, delete rows between the two artists
    M->>P: move the source's rows to the target
    P-->>M: wait on the test session's transactionid
    T->>T: observer sees the wait, test commits
    alt today: DELETE ... EXISTS, then UPDATE
        P-->>M: 23505, the merge rolls back
    else U2: the same statements under a savepoint
        P-->>M: 23505
        M->>M: roll back to the savepoint, delete the source's duplicate, update again
        M->>M: delete the source artist, commit
    end
```

A final collection's answer (U4):

```mermaid
sequenceDiagram
    participant CLI as log-agent --checkpoint
    participant H as /checkpoint handler coroutine
    participant S as checkpoint spool
    participant C as collection timer coroutine
    CLI->>H: POST containerId, timeout
    H->>S: write id.request.tmp, rename to id.request
    loop every 50 ms until the deadline
        H->>S: result(id)
    end
    C->>S: read and remove id.request
    C->>C: final collection tick
    alt today
        C->>S: write id.response in place
        Note over H,S: a poll during the write reads an empty file, throws, and the handler answers 422
    else U4
        C->>S: write id.response.tmp, rename to id.response
        H->>S: one more result(id) after the loop
    end
    H-->>CLI: 200 complete, or 503 on a real deadline miss
```

How U5's figure decides U11 (R8, KD3):

```mermaid
flowchart TD
    R[replay over the newest 50 completed master push runs] --> T{saved share at least a tenth?}
    T -- yes --> G{a scheduled full run passed on GitHub?}
    G -- yes --> U6[U6: build the consolidation plan's U11]
    G -- no --> WAIT[record; U6 starts after the first passing scheduled run]
    T -- no --> P{share over runs whose base contains a012f55a2 at least a tenth?}
    P -- yes --> Q1[record; ask the owner, recommending a third replay once the newest 50 runs all postdate the consolidation]
    P -- no --> Q2[record; ask the owner, recommending U11 be closed and select kept for the release gates and the replay]
```

### Assumptions

- The owner's instruction (work through ROADMAP.md and take the recommended option) approves this batch and each decision in KTD2 to KTD7. None removes a capability or changes an API, protocol or argument contract.
- The Firefox cause rests on the CI failure dump, the code, and a check the research ran: the repository's own manifest reader, over an FFmpeg emulation of the copy, answered `covers(25.0 − 16.667)` true and `covers(8.333)` false. It was not reproduced in a browser. Firefox's microsecond rounding and strict end check were read from its upstream source, not from the 157 tag. How Chromium places the same seek, and whether it stalls at a held boundary, was not checked.
- Published timescales stay at or below 1 MHz, where half a tick covers a browser's microsecond rounding. This was read for the drill's fixture only (16 kHz video, 48 kHz audio).
- The merge race and its favorite sibling were read from the code; neither was reproduced before planning.
- The log-agent harness facts (settings, run counts, failing seeds 562130652 and 350697635, the 2.38 s test time) are as batch four's log worker reported them. U4's hypothesis, an answer read while it is written in place, was not reproduced, and where Swoole's file hook runs the write was not checked.
- Under KTD7 the deciding figure will likely stay low, because most of the newest 50 runs predate the consolidation's end; the breakdown is what the owner's decision needs. Selection's behaviour on Forgejo is out of scope (owner, 2026-12-16).
- No scheduled `ci.yaml` run had run on GitHub by 2026-12-16 11:40 CET. The repository's other scheduled workflows start 14 to 20 hours after their cron time (the registry nightly, cron 02:17 UTC, started between 16:04 and 21:44 UTC from 12-11 to 12-15), so the first scheduled CI run is expected late on 2026-12-16 UTC.

### Risks & Dependencies

- U1 changes when the worker holds a paused producer for every encode and copy, but only for a cursor within half a tick of a segment's end. There the worker publishes one more segment before it acknowledges the paused seek.
- U1's browser proof needs a worker image build (10 to 20 minutes) and a drill run per engine (8 to 10 minutes each) on an otherwise idle host; it is the most expensive gate in the batch and runs once per engine.
- U2 changes a fixture that `MatchApplyRace` also uses; its existing modes stay as they are. A test that runs `ANALYZE` or `VACUUM` calls `PgroongaLeftovers::clear()` or is reviewed into `PgroongaCleanupConventionTest`'s list (`docs/solutions/developer-experience/pgroonga-4-0-cleanup-deletes-indexes-of-uncommitted-transactions.md`).
- U2's savepoint is the first in `src/`. `ArtistMergeService::merge` requires the caller's transaction, so the savepoint nests inside it, and a rollback to it leaves the merge's earlier statements in place.
- U4's mechanism test depends on where Swoole runs a hooked file write, so it may not fail first on an idle host; the probe under the CPU limit is then the failing-first evidence.
- The CPU-limited runs take minutes each and share the host's Docker daemon: serialize them, and keep them apart from U1's image build and drill.
- Workers' hard-linked `vendor`, `scripts/vendor` and `node_modules` can lag their worktree's lock files, and only the root `vendor` is guarded (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`). Check them before trusting a gate.
- CI's backend shards run Xdebug coverage, which the local runs here do not; the log-agent evidence names that as not run.
- Commit messages claim only checks the lead ran on the final tree, and attribute worker results (`.agents/skills/verified-commit-claims/SKILL.md`).

### Sequencing

| Group | Units | Owner and order |
|---|---|---|
| Lead | U5 after U1 to U4 have landed and their GitHub runs have finished, then U6 only if U5 clears it, then U7; the ROADMAP.md edit in each unit's commit | lead, main checkout; owns `ROADMAP.md` and the shared hot spots |
| Playback | U1 | worker; owns `src/Transcode/Infrastructure/Packaging/PublishedTrack.php`, `PublishedPresentation.php` beside it, `tests/Unit/Transcode/Infrastructure/Packaging/PublishedPresentationTest.php`, `tests/Unit/Transcode/Infrastructure/Swoole/TranscodeWorkerExecutionTest.php`, `tests/Support/PublishedPresentationFixture.php` |
| Catalog | U2 | worker with the postgres specialist's profile; owns `src/Recommendation/Infrastructure/Doctrine/ArtistRecommendationMerge.php`, `src/Favorites/Infrastructure/Doctrine/ArtistFavoriteMerge.php`, `tests/Integration/ArtistMergeRaceTest.php`, `tests/Integration/ArtistMergeTest.php`, `tests/Fixtures/Catalog/ArtistMergeRace.php`, `tests/Fixtures/Catalog/artist-merge.php` |
| Log | U3, then U4 | worker; owns `tests/Integration/LogAgentTest.php`, `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php`, `bin/log-agent.php`, the new `tests/Unit/Shared/Infrastructure/LogViewer/Agent/CheckpointExchangeTest.php`, and its entry in `scripts/backend-native-tests.json` |

The three worker groups start together and land in the order they finish. U6, if it runs, follows the consolidation plan's own sequencing and ownership of `ci.yaml`.

---

## Implementation Units

### U1. A paused seek on a segment boundary waits for the next segment

**Goal:** a cursor a float step below a segment's end is covered by the next segment, so the worker holds a paused producer only after the fragment the browser seeks into exists.

**Requirements:** R1, R2; KD1.

**Dependencies:** none.

**Files:**
- `src/Transcode/Infrastructure/Packaging/PublishedTrack.php`
- `src/Transcode/Infrastructure/Packaging/PublishedPresentation.php` (the complete tail, KTD2)
- `tests/Support/PublishedPresentationFixture.php` (optional segment durations; today it publishes only 6 000-tick segments at 1 kHz)
- `tests/Unit/Transcode/Infrastructure/Packaging/PublishedPresentationTest.php` (catches the predicate at the boundary; misses the worker's hold)
- `tests/Unit/Transcode/Infrastructure/Swoole/TranscodeWorkerExecutionTest.php` (catches the hold and the ready report; misses the browser)

**Approach:**
1. Round the cursor to whole ticks in `covers()` and `coversWithLeadIn()` (KTD2); the lead-in comparison uses the same rounded value.
2. In `PublishedPresentation::covers`, count a cursor that rounds onto the last segment's end of a complete presentation as covered by that segment (KTD2). Leave every caller unchanged.
3. Prove the drill once per engine on a worker image built from the integrated tree, with the drill's final paused target held at 25 through a local edit of `finalSeekTarget` in `browser.mjs` that is never committed. The drill copies `browser.mjs` from the checkout on each run, so the edit needs no image rebuild.

**Execution note:** write the boundary cases first; they fail on the float comparison. No existing case can: `assertPausedCursorPreroll` uses an exact cursor of 18.0 on the fixture's 6 000-tick segments, and `VideoCopyPresentationTest`'s keyframe gaps are all under the 6 s segment length, so its cursor never lands on a segment end. The defect reproduces at 1 kHz as well (8332.999999999998 < 8333).

**Patterns to follow:** `PublishedPresentationTest`'s `track()` helper, which builds a timeline at any timescale; `62864e286`, which handled the same class of edge at a track's start in ticks.

**Test scenarios:**
- A video track at 16 kHz with one segment `[0, 133328)` and audio at 48 kHz with segments starting at 768 (288 744 ticks, then 288 768): `covers(25.0 − 16.667)` is false; it is true once video segment 1 is published.
- `covers(8.3)` on the same track stays true, and a cursor exactly at a segment's start is covered by that segment.
- A cursor within half a tick below a segment's start is covered by that segment through the lead-in path, as before.
- A complete presentation still covers its last tick at the source end, and covers a cursor that rounds onto its last segment's end; an incomplete one does not.
- In the worker harness, with the fixture publishing an 8 333-tick first segment at 1 kHz and a paused cursor at 25 s on a generation that starts at 16.667 s, the worker sends no SIGSTOP and reports no ready before segment 1 is published, and does both once it is.
- `assertPausedCursorPreroll`'s existing cases pass unchanged.

**Verification:** both test files pass with the new cases, which failed before the change; the other callers' tests pass unchanged (`PreparationStageTest`, the `SegmentEncoder*MediaTest` files, `VideoCopyPresentationTest`); PHPStan passes on the changed files; the Firefox and Chromium drill runs pass and their receipts show `final-seek-paused` with `requested` 25.

### U2. An artist merge yields to the target's row

**Goal:** an artist merge completes when another session stores a duplicate recommendation, or a favorite, under the target while it runs.

**Requirements:** R3, R4; KD2.

**Dependencies:** none.

**Files:**
- `src/Recommendation/Infrastructure/Doctrine/ArtistRecommendationMerge.php`
- `src/Favorites/Infrastructure/Doctrine/ArtistFavoriteMerge.php`, only if its case fails first
- `tests/Fixtures/Catalog/artist-merge.php` and `tests/Fixtures/Catalog/ArtistMergeRace.php` (a `merge` mode that takes a source and a target, runs the merge in one transaction and prints success or the SQLSTATE)
- `tests/Integration/ArtistMergeRaceTest.php` (catches the two-session race on PostgreSQL 18 under READ COMMITTED; misses nothing the single-connection functional tests would add)
- `tests/Integration/ArtistMergeTest.php` (the merge's ordinary semantics)

**Approach:**
1. Add the child's `merge` mode and the race cases (KTD4), and run them against the unchanged merge.
2. If the recommendation cases fail with 23505, run each end under the savepoint retry (KTD3).
3. If the favorite case fails the same way, give `ArtistFavoriteMerge` the same retry; otherwise record it as not reproduced.
4. Follow the postgres-remediation skill: confirm that the retry catches only the unique violation of the moved key, that the savepoint nests in the caller's transaction, and that no migration is needed.

**Execution note:** reproduce first, in `tests/Integration`; `87cc029cc`'s functional race test ran on one connection and could not prove a second session.

**Patterns to follow:** `AlbumMergeRaceTest`'s in-flight favorite case and its child; `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md` for the lock order KTD3 keeps; `RetagLockRace::awaitLockWait`; `docs/solutions/developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md` for the observer.

**Test scenarios:**
- A recommendation from the target artist to an album, under the same name and user as one from the source, is inserted and held uncommitted by the test session. The child's merge waits on `transactionid`; after the commit it succeeds, and the table holds the test session's row and not the source's.
- The same at the target end: a recommendation to the target artist from the same source item, name and user as one to the source.
- The held row's transaction rolls back instead: the merge moves the source's row to the target with its ID and public ID.
- A user who favorited the source favorites the target in an uncommitted transaction while the merge runs: after the commit the merge succeeds and the user has one favorite of the target.
- `ArtistMergeTest`'s cases pass: a moved recommendation keeps its ID, a recommendation between the two artists is deleted, and a duplicate the target already holds is dropped.

**Verification:** the race cases fail before the change with 23505 and pass after; `ArtistMergeTest` and the existing `ArtistMergeRaceTest` cases pass; PHPStan and the import check pass on the changed files.

### U3. The stream-end reconnect tests wait for the expected tick

**Goal:** the uncertain-reconnect test, and each sibling with the same exposure, passes however the runner's throttling falls.

**Requirements:** R5.

**Dependencies:** none.

**Files:** `tests/Integration/LogAgentTest.php`

**Approach:**
1. Run the unchanged test with its fake daemon's `bodyDelay` at 0.2 s; it should fail at the missing-boundary note on every run. Run each `stoppedContainer` sibling the same way.
2. Replace the single ticks of the uncertain test, and of each sibling that failed in step 1, with bounded loops keyed on the asserted state (KTD5).
3. Leave the delay out of the committed test.
4. Give the same loop to any test that fails in the CPU-limited runs of the whole file (KTD5).

**Execution note:** the delayed run is the failing-first proof; the CPU-limited runs are the confirmation.

**Patterns to follow:** the loops in `ff5beffdd` and in `testAFirstCatchUpLargerThanTheTierAdvancesAcrossItsRefusals`; if three or more loops share a shape, a private helper is `ce-simplify-code`'s call.

**Test scenarios:**
- With the body delayed 0.2 s, the changed test passes and asserts the missing-boundary note, then the uncertain-reconnect note and line 4.
- Without the delay, the changed test passes with the same assertions.
- A sibling that failed under the delay passes under it after its change.

**Verification:** the delayed runs fail before and pass after; twenty consecutive runs of the whole file pass at `--cpus 0.25`, which also covers the streaming-daemon tests the delay cannot reach.

### U4. The final checkpoint's answer is written atomically

**Goal:** a final collection that completed is answered complete, under load included, and the spool cannot stop collection.

**Requirements:** R6, R10.

**Dependencies:** U3 (same test file; the Log worker takes them in order).

**Files:**
- `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php`
- `bin/log-agent.php` (the `/checkpoint` handler's last read, the CLI's stderr line)
- `tests/Unit/Shared/Infrastructure/LogViewer/Agent/CheckpointExchangeTest.php`, new, listed in `scripts/backend-native-tests.json` because it runs Swoole coroutines (catches a reader that sees a partial answer; misses the CLI and HTTP path)
- `tests/Integration/LogAgentTest.php` (the agent's own stderr in the checkpoint assertion's message)

**Approach:**
1. Reproduce: under quota 2500 with period 10000 on the lane's `app` container, an uncommitted probe sends 100 to 200 checkpoint requests to one running agent and tallies the answers: 422 is the race, 503 with "deadline expired" a deadline miss, 503 with "Final collection failed" a collection error, and a curl error a crash.
2. Write the mechanism test: one coroutine runs `process()` for fresh requests while another polls `result()`, with `SWOOLE_HOOK_FILE` on, counting decode failures. It fails before the change.
3. Write the answer through a temporary file and a rename, and read it once more after the handler's wait loop (KTD6).
4. Remove a request that cannot be decoded inside `process()`'s per-request handling (KTD6, R10).
5. Name the HTTP status and the agent's error in the CLI's stderr line, and add the agent's stderr to the checkpoint assertion's message, as the file's other agent assertions do.

**Execution note:** reproduce first; step 3 lands only on the evidence KTD6 names.

**Patterns to follow:** `CheckpointExchange::request()`'s temporary file and rename; the native tests listed in `scripts/backend-native-tests.json` for Swoole coroutine tests.

**Test scenarios:**
- With the change, the mechanism test counts no decode failure over its iterations; before it, at least one.
- `process()` leaves `<id>.response` holding the complete answer and no temporary file behind.
- An expired request still gets no answer file, and the stale-answer sweep still removes answers older than 60 s.
- An empty `.request` file beside a valid request: `process()` removes it, answers the valid one and does not throw.
- A checkpoint for a malformed container ID exits 1, and its stderr names 422 and the agent's error.
- The probe under the limit, rerun against the changed agent, shows no 422.
- `testAFinalCollectionIsReportedCompleteWhileStorageMaintenanceFails` and the independent agent test pass unchanged in their assertions.

**Verification:** the mechanism test or the probe showed a partial read before step 3, and neither shows one after (KTD6); the empty-request case fails before and passes after; twenty consecutive filtered runs of the agent test pass at quota 2500 with period 10000; PHPStan passes on the changed files.

### U5. Rerun the selection replay and act on the stop condition

**Goal:** the owner has the replay's figure over the runs since the consolidation, and U11's next step follows the consolidation plan's stop condition.

**Requirements:** R7, R8; KD3.

**Dependencies:** U1 to U4 landed and their GitHub runs finished.

**Files:** `ROADMAP.md` ("Test runner consolidation" and "Resume here")

**Approach:**
1. Fetch `baander-github` so the checkout holds every replayed commit, and run the replay with the GitHub token and repository in the environment (KTD7). Keep the output outside the tree, and copy the figures into the roadmap and the commit message.
2. Count the runs that selected everything by cause, and sum the share over the runs whose base contains `a012f55a2`.
3. Check whether a scheduled `ci.yaml` run has passed on GitHub. A `workflow_dispatch` run does not stand in for it, because the consolidation plan names a scheduled run. If no scheduled run has started a day after its slot, record that in ROADMAP.md as a CI item.
4. Act on R8 as the decision flow in High-Level Technical Design shows. Under a tenth, put the owner question of Open Questions through the question tool, with the recommendation the flow names.

**Test expectation:** none -- a measurement and a roadmap record.

**Verification:** ROADMAP.md names the window (first and last run), the total and post-consolidation shares with their minutes, the runs that selected everything by cause, the scheduled run's state, and U11's state.

### U6. Selection in the workflow, only when U5 clears it

**Goal:** CI runs only the checks a change can affect, as the consolidation plan's U11 defines.

**Requirements:** R8.

**Dependencies:** U5's share at least a tenth, and one passing scheduled full run on GitHub.

**Files, approach, test scenarios and verification:** those of U11 in `docs/plans/2026-12-15-1157-refactor-test-runner-consolidation-plan.md`, which this unit carries out unchanged, under that plan's KTD10 and KTD11. The lead owns it, because it edits `ci.yaml` and `PublicationWorkflowTest.php`.

### U7. Roadmap record

**Goal:** the roadmap states what is true after the batch.

**Requirements:** R9.

**Dependencies:** U1 to U5 (each unit's own ROADMAP.md edit lands with it; this unit is the remainder).

**Files:** `ROADMAP.md`

**Approach:**
1. Remove or correct the `worker-firefox` item under "Master CI" with U1's cause and proof, the two log-agent tests with U3's and U4's evidence, and the artist merge race under "Roadmap open items, 2026-11-26" with U2's result.
2. Record what stays open: the rows that name a deleted artist, the favorite added while a moved favorite is in flight (Scope Boundaries), `AlbumFavoriteMerge`'s one-statement move, which carries the lock order and lost delete KTD3 rejects (not reproduced), the favorite sibling if it did not reproduce, and any log-agent sibling left unchanged.
3. Name the batch's plan and landings under "Resume here".
4. Run `prose-fix` on the changed sections.

**Test expectation:** none -- documentation only.

**Verification:** every closure names its commit and its evidence; `prose-fix`'s audit shows only the intended changes.

---

## Verification Contract

| Change | Check |
|---|---|
| U1 | `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/Packaging tests/Unit/Transcode/Infrastructure/Swoole/TranscodeWorkerExecutionTest.php tests/Unit/Transcode/Infrastructure/Transcode/PreparationStageTest.php tests/Unit/Transcode/Infrastructure/FFmpeg`; `php scripts/test.php run functional tests/Integration/VideoCopyPresentationTest.php`; the web bundle (`corepack yarn build` and `node scripts/verify-build.mjs` in `ui/web`), then a worker image through `php scripts/build-application.php --buildx --target worker --tag <local tag>`, run in the background with no `timeout` (`docs-book/part-2-developer-guide/testing/playback-lifecycle.md`, "Iterating on the drill locally"); `php scripts/test.php run two-command-deployment` with `BAANDER_TEST_IMAGE` set to it, `BAANDER_TEST_DOCKER_SOCKET_PATH=/var/run/docker.sock`, `BAANDER_TEST_BROWSER_CLIENT_CONTROLS=1`, `BAANDER_TEST_TWO_COMMAND_CHECKPOINT=two-command-browser`, a fresh `BAANDER_TEST_ARTIFACTS` directory, and `BAANDER_TEST_BROWSER_ENGINE` set to `firefox`, then `chromium` |
| U2 | `php scripts/test.php run functional tests/Integration/ArtistMergeRaceTest.php tests/Integration/ArtistMergeTest.php` |
| U3, U4 | `php scripts/test.php run functional tests/Integration/LogAgentTest.php` under `docker update` of the lane's `app` container after `Already at the latest version` appears in its `stack-1.log`: the whole file at `--cpus 0.25` for U3, the agent test through `--filter` at `--cpu-period 10000 --cpu-quota 2500` for U4; replay seeds 562130652 and 350697635 once each; the whole file once without a limit; `php scripts/test.php run unit` for the new native test |
| U5 | `php scripts/test.php select --replay 50` with `GITHUB_TOKEN` and `GITHUB_REPOSITORY` set, after `git fetch baander-github`; `gh run list` for the scheduled `ci.yaml` runs |
| Every PHP change | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`; `php scripts/check-backend-container.php --command 'composer check:imports'` |
| Documents | `prose-fix` audit; `git diff --check` |
| Every landing | the Greptile review of the local commits (AGENTS.md), its P0 and P1 findings fixed or answered; the next GitHub run checked at the following checkpoint |

Gate environment on this host: `DOCKER_CONTEXT=default`, `TMPDIR` set to a directory of the run's own on the host's disk, as batch four's gates did, and `BAANDER_TEST_IMAGE` set to a CI image built from the tree under test. A worker in a linked worktree copies `.env` and hard-links `vendor`, `scripts/vendor`, `relay/vendor` and the `node_modules` directories from the main checkout, then checks them against its lock files.

---

## Definition of Done

- U1 to U5 and U7 have landed, each with its verification above passed on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit names the checks with their results.
- U6 has landed, or ROADMAP.md says why it has not started: the share, the scheduled run, or the owner's answer.
- `ce-code-review` ran over the batch and its justified findings are applied.
- ROADMAP.md names each landed unit, each closure and each item left open with its reason; the plan is linked from "Resume here".
- `ce-compound` has captured each verified learning that qualifies under AGENTS.md; the float boundary of U1 and the checkpoint answer of U4 are candidates if their causes are confirmed.
- No code from abandoned attempts remains in the diff: the drill's held target, the body delay and the probe are never committed. Worker worktrees are removed after their work lands, with their receipts copied out first.
- The first GitHub CI run on `master` after the batch was checked at the following checkpoint and its result recorded.

---

## Open Questions

- **Owner, after U5, only if the share is under a tenth:** keep U11 held for a third replay once the newest 50 runs all diff against a base after the consolidation, build U11 anyway, or close it and keep `select` for the release gates and the replay. The recommendation follows U5's post-consolidation share: a third replay if that share reaches a tenth, closing U11 if it does not.
- **Owner, only if Scope Boundaries' runway evidence appears:** whether a paused generation should wait for a runway past the cursor. Nothing in this batch is blocked on it.

---

## Sources

- ROADMAP.md: "Resume here", "Master CI", "Test runner consolidation", "Roadmap open items, 2026-11-26".
- `docs/plans/2026-12-15-1157-refactor-test-runner-consolidation-plan.md` (the stop condition in its Goal Capsule, U9, U11, KTD10, KTD11) and `docs/plans/2026-12-15-2123-fix-roadmap-batch-four-plan.md` (U7, KTD7, the shape of this plan).
- GitHub CI run 49652217511 on `3989f2648`, job `worker-firefox`: "Timed out waiting for final-seek-paused to restore the source cursor and decode on its new generation"; `scripts/test.php run two-command-deployment: failed (exit 1) in 482.4 s`. Its `failure.json`: Firefox 157.0, time 8.332999999999998, paused, ready 1, seeking, buffered `[[6.0315, 8.333]]`, decoded frames 0; generation 17, position 25, start time 16.667; the final pause's thumb 35.39. Run 49688432700 on `d9f098301` passed `worker-firefox`.
- Code read for U1: `PublishedTrack::covers` and `coversWithLeadIn`; `PublishedPresentation::covers`; `TranscodeSessionSubscriber` (the hold near `$mustPause`, the ready path, `coversRunway`); `TranscodeStreamingService::coversCursor`; `CopySourceTiming::boundary`; the drill's `finalSeekTarget`, `seekSourceAndDecode` and failure dump; the fixture's `testsrc2` build in `tests/Fixtures/TwoCommand/deployment.php`; hls.js 1.7.4's fragment finder, stream-end and gap controller. `php -r` gives 25.0 − 16.667 = 8.332999999999998 and ×16000 = 133327.99999999997.
- Code read for U2: `ArtistRecommendationMerge`, `ArtistFavoriteMerge`, `AlbumFavoriteMerge`, `ArtistMergeService`, `RecommendationRepository::insertUnlessStored` and `lockMemberRecommendations`, `CreateRecommendationHandler`, `SaveRecommendationHandler`, `AddFavoriteHandler`, `RecommendationEntity`'s keys, `ArtistMergeRaceTest` and its fixtures, `AlbumMergeRaceTest`, `RetagLockRace::awaitLockWait`.
- Code read for U3 and U4: `LogAgentTest.php` (the two tests, `stoppedContainer` and its `bodyDelay`), `Collector.php` (the 50 ms windows, the one-second cycle drain), `DockerLogSession`, `CheckpointExchange`, `bin/log-agent.php` (the CLI, the `/checkpoint` handler, the server's hook flags), `DockerWorkerContainment::checkpointLogs()`; `ff5beffdd`.
- Code read for U5: `packages/baander-dev-ci/src/Suites/Replay.php`, `Select.php`, `ForgeRuns`, and the catalog's `selection` block. `gh run list` on 2026-12-16 at about 11:40 CET: master push runs 49554834876 to 49688432700, none scheduled for `ci.yaml`; the scheduled runs of `registry-nightly.yaml` and `dependency-advisories.yaml`.
- `docs/solutions/`: `runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md`, `best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md`, `architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`, `developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md`, `runtime-errors/swoole-worker-timer-forces-termination-and-a-parked-generator-exits-255.md`, `performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md`, `developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`, `developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md`.
- External: Firefox's media source (`TimeUnit::FromSeconds` rounds to the microsecond; `MediaSourceTrackDemuxer::DoSeek` answers waiting-for-data unless the buffered range strictly contains the time, and caps a seek past the end only after `endOfStream`), read from upstream `main`.
