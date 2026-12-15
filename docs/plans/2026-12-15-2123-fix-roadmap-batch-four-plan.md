---
title: Roadmap Batch Four, December 2026 - Plan
type: fix
date: 2026-12-15
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Four, December 2026 - Plan

## Goal Capsule

- **Objective:** a disc that a member opens, or one authored to attack the worker, can no longer crash the Blu-ray menu runtime, keep it busy on a core with no limit, or make it open a file outside its library through a swapped directory. The shipped disc helpers are built with standard compiler and linker hardening. A chain of timed Blu-ray stills cleans up its pictures at each still, as DVD menus do. A disc menu whose worker died stops counting against its member and leaves the database a day later. The backend tests that failed on `master` today pass on a loaded CI runner. The roadmap lists only what is still open, with the evidence for each closure.
- **Means:** fix the open findings N8, N9, N10 and the scoped form of N12 of the December disc security review, its two recorded limits, and the log-agent test that failed GitHub CI run 49631792472. Record N6's residual in the threat model. Four parallel worker groups plus the lead (Sequencing). Behaviour changes are proven by failing-first tests.
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability, or change an API, socket, runtime argument or protocol contract: record it in ROADMAP.md and skip the change. No unit changes `openapi.json`, adds a runtime failure text or adds a protocol message type (KTD8).
  - U6 needs a migration: the postgres specialist writes it and the lead announces the `migrations/` hot spot to live peers before landing.
  - U7 finds that collected lines are lost rather than deferred to the next cycle: stop and send the lead the evidence; it becomes a product fix with its own decision.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - Media libraries and disc backups are the user's data: tests use generated fixtures only, and a preview mounts a library read-only.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, after a Greptile review of its local commits, and is pushed to `origin` and `baander-github` (AGENTS.md). Workers in their own linked worktrees take the groups in Sequencing and do not stage or commit. The lead integrates, runs the authoritative checks, commits, and owns the files named under Sequencing.
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Close the fourth roadmap batch. The disc helpers build with Debian's hardening set, and their package check refuses binaries without it. The Blu-ray runtime tests its phase before it reads playlist data for a pop-up, and bounds the pop-up read-ahead and each navigation by every libbluray call, as the DVD runtime does. A Blu-ray timed still announces its end with `navigate`. The disc menu runtime opens a backup beneath the library root. The cache sweep fails menus whose worker is gone, so the existing purge removes them. The log-agent tests wait for the whole stream before they spill. The threat model records the `stat` oracle.

### Problem Frame

The disc security review of 2026-12-02 left N8, N9, N10 and the scoped form of N12 open, and the fixes of 2026-12-03 left two limits (ROADMAP.md, "Findings in the runtime, the image and the sessions"). `readelf` on the shipped `baander-disc-menu` and `baander-disc-probe` showed no stack canary import, no `*_chk` import and no immediate binding, while both hand stack buffers to the disc libraries. A member who sends `popup` before any playlist has started crashes the runtime with a null dereference (reproduced: `SIGSEGV`, exit 134). A disc whose pop-up read-ahead meets an infinite still spins on one core and stops reading commands, `stop` included. HDMV movie objects that jump between titles in a cycle keep the runtime running without end, because only data and empty reads count. The parent passes the backup's parent directory as the root that `RESOLVE_BENEATH` confines, although the runtime README says the library root. The cache sweep never touches an open session, so a menu whose worker died and whose player never returns keeps its row and keeps counting as held. Separately, GitHub CI run 49631792472 on `4f8ea46d5` failed one backend lane: `LogAgentTest::testARestartAfterAPartialSpillResumesAtTheLastContainerRecordOnDisk` collected 1418 of 1500 lines in its setup, while run 49610134271 on `6dafdb7a7`, which contains the same test, passed. ROADMAP.md also claims N6's `stat` oracle is "recorded as a residual in the threat model", and the threat model has no such entry.

### Key Decisions

- **The sweep fails a lapsed open session; it never deletes one.** A player that reads such a session today gets it failed with the lapsed-worker reason, and the final-session purge removes it a day later. Failing it in the sweep gives the same answer without waiting for a read, so no API answer changes. Deleting it outright would answer 404 where a returning player now sees the failure. Governs R7.
- **Runtime limits answer with texts members already see.** A navigation that exhausts its budget fails with the existing read-budget text, and a pop-up whose read-ahead ends early answers `ignored`, as it does in other states. `DiscMenuRuntimeProcess::FAILURES`, the member-visible set, does not change. Governs R3, R4.
- **The Blu-ray runtime starts sending `navigate` reason `still`.** The message is part of protocol v1, the DVD runtime sends it, and the parent accepts it for Blu-ray. It is a behaviour change within the contract, not a contract change. Governs R5.

### Requirements

**Native disc helpers**

- R1. The built `baander-disc-probe` and `baander-disc-menu` are compiled with `-fstack-protector-strong`, `_FORTIFY_SOURCE=3`, `-fstack-clash-protection`, the target architecture's control-flow protection and `_GLIBCXX_ASSERTIONS`, and linked with `-z relro -z now`. The package's `make check` fails when a binary lacks a property `readelf` can show.
- R2. A `popup` command received before any playlist has started answers `ignored`, and the runtime keeps running.
- R3. The pop-up read-ahead ends after a bounded number of libbluray calls even when every call returns no data, answers `ignored` when that bound ends it, and the runtime keeps reading commands.
- R4. A navigation whose libbluray calls return only events fails after a bounded number of calls with the existing text "navigation exceeded its read budget before a stable menu", as the DVD runtime's does.
- R5. When a Blu-ray timed still ends, the runtime sends `navigate` with reason `still` before it continues, so the next presentation starts a new list and the previous list's files are retired.

**Sessions and paths**

- R6. The disc menu runtime opens a backup with the canonical library root as its root and the backup's canonical path relative to that root (`.` when the backup is the root), so `RESOLVE_BENEATH` confines the open to the library.
- R7. The transcode cache sweep fails each `menu` or `content` session whose worker lease lapsed, keeping its presentations and giving the lapsed-worker reason a player's read gives. The final-session purge then deletes the row a day later, and the session stops counting among its member's held sessions.

**Master CI**

- R8. The log-agent partial-spill tests collect the container's whole stream before they spill, however many collector cycles that takes on the runner, and still prove what they prove today.

**Record**

- R9. The application threat model records the `stat`, `statx` and `readlink` oracle as a residual of the disc runtimes. ROADMAP.md loses or corrects each item this batch fixes or finds closed, with its evidence (U8).

### Success Criteria

- The `builder-disc-probe` image stage builds on this host and its `make check` passes, the hardening check included. `readelf` on its output shows `GNU_RELRO`, `BIND_NOW` and a `__stack_chk_fail` import in both binaries.
- `LogAgentTest` passes 20 consecutive runs on this host under a CPU limit that made the unchanged test fail at least once, or, if no limit reproduces the failure, 20 runs at the CI shard's 8 processes.
- The first GitHub CI run on `master` after the batch passes every job, or each failure is traced to a recorded cause unrelated to these units.

### Scope Boundaries

- Left out:
  - Disc playback checkpoint items 2, 4, 5, 8, 10 and 11 need hardware, real discs, generated Blu-ray fixtures or owner decisions (the A/53 caption SEI, the unused `SegmentEncoder` port methods). Items 6 and 7 are documented design limits with no fix named. Item 9 needs a container-level change (`hidepid` or a narrower `/proc` grant), which is a deployment decision for the owner.
  - Checkpoint item 12, the commit-claims guard's stale runs: telling a stale run needs a rule for which edits invalidate which checks, and a whole-transcript rule would block every commit whose message cites a test run made before a documentation edit. It stays open in ROADMAP.md with that reason.
  - Master CI's `worker-chromium` and `browser-playback` timeouts of runs 49336102320 and 49337546368: no failure since, and nothing to diagnose without a failing log. They stay open.
  - The Forgejo FFmpeg tag, the Docker Hub token rotation, live-deployment load proofs, the libvirt guest, the console log handler's log format, the runner's U11 hold, `ui/rn`, Essentia and `docker/prod/`.
  - FFmpeg's own confinement and the libudfread loops, which the review kept outside its scope, and a private mount namespace for the disc runtimes, a container recipe change.
- Closed without code (U8 records them):
  - N6's directory watches: `8243dfee9` refuses `inotify_init`, `inotify_init1`, `inotify_add_watch` and `fanotify_init` (`packages/baander-disc-runtime/src/confinement.h`), with probes in `tests/filter_probes.h`.
  - N12's heap, parent-death and signal statements: `03b6318cc` (README 256 MiB, `-Xmx256m` asserted in `tests/bluray_menu_test.cpp`, fork refused and `PR_SET_PDEATHSIG` locked).
  - Checkpoint item 3, `bluray_fixture_check.py` outside the scanned roots: `a012f55a2` names it as a path exception in `PythonBoundaryTest`.
- Considered and not built:
  - Checkpoint item 1, copy failures: a run that lost its lease leaves the failure record to the lease's next owner by design, and a claim held after its revision moved ends when the lease expires. Not reproduced. A reproduction of a claim that outlives its lease would make it a unit.
  - A separate image gate for the hardening (KTD2).
  - New Blu-ray fixtures for N9's second part and N10: authoring them needs tsMuxeR, Disc Forge Studio and HD Cookbook sources that no host or image here has. Header-helper tests prove the accounting; the fixture drive stays the end-to-end check where fixtures exist.
  - A parent-side state check before forwarding `popup`: the store queues `popup` only while the session is `content` (`DiscMenuControl.php`, enforced in `DiscMenuSessionStore`), and `content` follows a playlist. R2 closes the runtime side.
  - A `RESOLVE_NO_SYMLINKS` open for the menu runtime (KTD5).
  - Refusing the path-based xattr reads in the seccomp filter: whether the JVM, libbluray and libdvdnav call them cannot be tested here without Blu-ray fixtures. U8 records them as a residual; a fixture drive that runs with them refused would make the refusal a unit.

---

## Planning Contract

### Key Technical Decisions

Every decision below with alternatives was taken on 2026-12-15 under the owner's standing instruction of that day to work through ROADMAP.md autonomously and take the recommended option (Assumptions).

- KTD1. **Fix or record.** Each unit ends in a fix verified by its tests or in a ROADMAP.md finding that says why it stopped. The roadmap entry changes in the commit that fixes it.
- KTD2. **Hardening lives in the package Makefile and is checked by `make check`.** The flags go into variables of their own, appended to every compile and link line (`MENU_CPPFLAGS` does not take `CPPFLAGS`, so a define placed there would miss the menu binary), so a caller's `CFLAGS` still replaces only the optimisation level. Rules:
  - FORTIFY is `-U_FORTIFY_SOURCE -D_FORTIFY_SOURCE=3`, because `-Werror` turns a compiler's predefined level into a redefinition error.
  - Control-flow protection follows `$(CC) -dumpmachine`: `-fcf-protection` on x86-64, `-mbranch-protection=standard` on AArch64, none elsewhere. The README says the filter builds on AArch64, and GCC rejects `-fcf-protection` there.
  - A `make check` step runs `readelf` on `$(OUTPUT)` and `$(MENU_OUTPUT)` and fails without `GNU_RELRO` (`-lW`), `BIND_NOW` or `FLAGS_1 … NOW` (`-dW`), a `__stack_chk_fail` import, or at least one `__*_chk` import (`--dyn-syms -W`). If a hardened build shows a binary without a `__*_chk` import, the worker reports it with the binary's fortifiable calls before the check is relaxed for that binary. IBT and shadow-stack notes, stack-clash protection and `_GLIBCXX_ASSERTIONS` leave no reliable marker and are not checked.
  - The image build runs that check in `builder-disc-probe` (`Dockerfile`), and the binaries the runtime stage copies are those files.
  Alternatives: `dpkg-buildflags` (the `toolchain` stage installs `dpkg-dev`, so the stage has it), rejected because it would tie the package's build to Debian's tooling and its trixie output (FORTIFY level, `_GLIBCXX_ASSERTIONS`) was not read; a new image gate script, rejected because a copy cannot change an ELF property and `make check` runs wherever the package builds.
- KTD3. **One budget rule for every libbluray call, in a header helper.** A call that returns data charges its length, as today. A call that returns no data charges one `AlignedUnit` (6144 bytes). In `step()` the charge goes toward `ReadBudget` (1 GiB per navigation), so an event-only cycle fails after at most 174,763 calls (DVD: 160,000), with the existing text (R4). In the pop-up read-ahead the charge goes toward `PopUpBytes` (64 MiB), so the loop ends after at most 10,923 calls and answers `ignored` (R3). The budget resets where `bytes_` resets today. The accounting moves into a helper in `src/bluray_menu.h`, or a new header next to it, so `tests/bluray_menu_test.cpp` can drive it, because the `Navigator` sits in an anonymous namespace no test reaches. Alternative: a separate call counter beside `bytes_`, rejected as a second budget with its own reset points.
- KTD4. **The pop-up tests its phase before it reads playlist data.** `popUp()` answers `ignored` unless the phase is `Content` and the playlist information is present, before `info_->clip_count` is read. Every other `info_` user already tests first.
- KTD5. **The runtime gets the canonical root and the canonical relative path.** `LibraryDiscBackups::resolve()` already canonicalises the library root and the backup with `StoragePathBoundary` and checks the member walk; it hands both on through `ResolvedDiscBackup` and `DiscTitleSource`, with the relative path computed from the canonical pair (`.` when equal). `DiscMenuRuntimeProcess::start()` takes the root and relative path and refuses a non-absolute root, or an empty or absolute relative path, before it spawns. The runtime's argument grammar is unchanged. Alternatives: the stored root and stored relative path, as the metadata scan passes (`MovieScanner`), rejected because the runtime would then open a path other than the one the play-time walk checked; a `RESOLVE_NO_SYMLINKS` open, rejected because it changes `open_source()`, which the probe shares, and would refuse libraries with symlinked folders.
- KTD6. **The sweep fails lapsed sessions in batches through the store.** A new store method fails `menu` and `content` rows matching the existing lapse rule (no claim, or a lease at or past now), with the lapsed-worker reason and kept presentations, as `failLapsed()` does. It works in batches of `DISC_MENU_SESSION_BATCH`, selecting with `FOR UPDATE SKIP LOCKED` so it never waits on a player's read that is failing the same row. `SweepTranscodeCacheHandler` calls it before `deleteFinal()`. The select reads the open rows through the existing partial index on open statuses, proven by an `EXPLAIN`-based integration test as the purge's test does. A migration is added only if that plan shows a scan of the table. The in-memory store refuses the method, as it refuses `deleteFinal()`. `preparing` rows keep today's handling. Alternatives: deleting open rows older than a day, rejected by the Product Contract's first Key Decision; failing sessions when a worker restarts, rejected because a replacement worker does not know its predecessor's sessions.
- KTD7. **The flake is the test's single-cycle assumption.** A non-final collector cycle reads each container stream for at most one second (`Collector.php`, the `seconds:` argument of the stream read), and the next cycle continues from the checkpoint. `collectThenSpillPart()` asserts that one `tick()` collected all 1500 lines, and on a loaded runner it got 1418. The helper ticks until the checkpoint's sequence reaches the total, with a bounded number of cycles, as `testAFirstCatchUpLargerThanTheTierAdvancesAcrossItsRefusals` does, and keeps its assertion as the loop's exit check. The worker checks the other `LogAgentTest` setups for the same assumption. Alternative: raising the window in the test's configuration, rejected because a slower runner breaks it again.
- KTD8. **One owner per file; no contract change.** Group ownership is in Sequencing. No unit changes `openapi.json`, the runtime's argument grammar, `DiscMenuRuntimeProcess::FAILURES` or the protocol's message types. The lead owns `ROADMAP.md`, `CONCEPTS.md` (the sweep entry changes with U6) and the threat model.

### High-Level Technical Design

How one libbluray call is charged (U2, U3):

```mermaid
flowchart TD
    C[bd_read_ext returns] --> D{bytes returned?}
    D -- yes --> B1[charge the bytes]
    D -- no --> B2[charge one AlignedUnit]
    B1 --> W{where?}
    B2 --> W
    W -- step, per navigation --> S{charged past ReadBudget?}
    S -- yes --> F[fail: navigation exceeded its read budget before a stable menu]
    S -- no --> E{empty, eventless reads past EmptyReadLimit?}
    E -- yes --> T[finish: stopped, as today]
    E -- no --> N[next call]
    W -- pop-up read-ahead --> P{charged past PopUpBytes, or a loop end reached?}
    P -- bound reached --> I[answer ignored, read commands again]
    P -- loop end --> O[open the pop-up, as today]
    P -- neither --> N2[next call]
```

The path a disc menu's backup takes to the runtime (U5):

```mermaid
flowchart LR
    L[LibraryDiscBackups::resolve canonical root and backup, member walk] --> R[ResolvedDiscBackup + canonical root, relative path]
    R --> C[DiscTitleVideoLookup to DiscTitleSource]
    C --> X[DiscMenuExecutor]
    X --> P[DiscMenuRuntimeProcess::start root, relative]
    P --> N[runtime: open_source root, relative with RESOLVE_BENEATH]
```

An open disc menu session's end when its worker dies (U6):

```mermaid
stateDiagram-v2
    menu --> failed: player read finds the lease lapsed (today)
    content --> failed: player read finds the lease lapsed (today)
    menu --> failed: sweep finds the lease lapsed (new)
    content --> failed: sweep finds the lease lapsed (new)
    failed --> deleted: sweep, a day after created_at and updated_at
```

### Assumptions

- The owner's instruction of 2026-12-15 (work through ROADMAP.md autonomously and take the recommended option when prompted) approves this batch and each decision in KTD2 to KTD7. None removes a capability or changes an API, socket, argument or protocol contract.
- The runtime code was read at `4f8ea46d5`, not run: no host here has the libbluray, libdvdnav or libdvdread development files, so every C change builds and tests only inside the `builder-disc-probe` image stage.
- Each binary is expected to import a `__*_chk` function once built with FORTIFY, because both copy into stack buffers; this is unverified until the stage builds, and KTD2 says what happens if one does not.
- The cause in KTD7 is read from the code and the CI log (1418 of 1500 at `LogAgentTest.php:1269`, called from `:943`); it was not reproduced before planning.
- No generated Blu-ray fixtures exist on this host (batch three's search, repeated by this batch's research).

### Risks & Dependencies

- `_GLIBCXX_ASSERTIONS` turns a latent out-of-range `operator[]` into an abort. The unit tests in `make check` exercise the headers; the fixture drives that would exercise the navigators cannot run here.
- The `builder-disc-probe` stage installs the rebuilt `libbluray-dev`, so a cold build also builds libbluray. Workers and the lead share Docker's layer cache; the Native worker runs the stage build, and the lead repeats it once on the integrated tree.
- U5 changes two port DTOs across the Library, Catalog and Transcode contexts; deptrac and PHPStan gate the dependency directions.
- U6's statement runs against rows a player's read can fail at the same moment; `SKIP LOCKED` and the lapse rule's re-check under the row lock keep the two from failing a row twice.
- Workers' hard-linked `vendor` and `node_modules` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`); check them before trusting a gate.
- Commit messages claim only checks the lead ran on the final tree, and attribute worker results (`.agents/skills/verified-commit-claims/SKILL.md`).

### Sequencing

| Group | Units | Owner and order |
|---|---|---|
| Lead | U8 last, the ROADMAP.md edit in each unit's commit, CONCEPTS.md with U6 | lead, main checkout; owns `ROADMAP.md`, `CONCEPTS.md`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md` |
| Native | U1, then U4's runtime change, then U2 and U3 | worker; owns `packages/baander-disc-runtime/` (sources, tests, Makefile, README) and, only if the stage command must change, the `builder-disc-probe` stage of `Dockerfile` with `packages/baander-images/tests/ApplicationBuildContractTest.php` |
| Paths | U5, and U4's PHP side | worker; owns `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`, `src/Library/Application/Port/ResolvedDiscBackup.php`, `src/Library/Infrastructure/LibraryDiscBackups.php`, `src/Catalog/Application/Port/DiscTitleSource.php`, `src/Catalog/Infrastructure/DiscTitleVideoLookup.php`, `src/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcess.php`, `DiscMenuExecutor.php` beside it, and their tests |
| Sessions | U6 | worker with the postgres specialist's profile; owns `src/Transcode/Infrastructure/Doctrine/DiscMenuSessionStore.php`, `src/Transcode/Application/Port/DiscMenuSessionStoreInterface.php`, `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php`, `tests/Unit/Transcode/Infrastructure/DiscMenu/InMemoryDiscMenuSessionStore.php`, and their tests |
| Log | U7 | worker; owns `tests/Integration/LogAgentTest.php` |

U4 lands as one commit carrying the Native group's runtime change and the Paths group's test change. U1 lands first among the Native units because U2 to U4 are verified in its hardened build.

---

## Implementation Units

### U1. Hardened disc helper build

**Goal:** both disc helpers build with the hardening set, and `make check` refuses a build without it.

**Requirements:** R1.

**Dependencies:** none.

**Files:**
- `packages/baander-disc-runtime/Makefile`
- `packages/baander-disc-runtime/tests/confinement_test.c`
- `packages/baander-disc-runtime/README.md` (build section)
- `Dockerfile` and `packages/baander-images/tests/ApplicationBuildContractTest.php`, only if the stage's command changes

**Approach:**
1. Add the hardening compile and link variables per KTD2 and append them to every compile and link line, the confinement tests and the `bluray-fixture-check` rebuild included.
2. Check the results of the one-byte `read` and `write` calls that `tests/confinement_test.c` discards with `(void)`: under FORTIFY, glibc marks them `warn_unused_result`, a cast does not silence that, and `-Werror` fails the build (reproduced by the feasibility review with GCC 16 at `-O2 -D_FORTIFY_SOURCE=3`). A write that does not return 1 makes the child exit non-zero; a read that does not return 1 fails the parent.
3. Add the `readelf` check to `check`, run against `$(OUTPUT)` and `$(MENU_OUTPUT)` after they build. Report each missing property by binary and name.
4. Build the `builder-disc-probe` stage through `php scripts/build-application.php` (Verification Contract) and record the `readelf` output before and after for the commit message.

**Patterns to follow:** `scripts/disc-library-gate.sh` for the failure accumulation and the one-line summary; the Makefile's existing `check` recipe.

**Test scenarios:**
- The stage builds and `make check` passes; the check prints both binaries with every required property.
- A build with the hardening variables emptied on the command line fails the check, naming the missing property for each binary (run once, not kept as a test).

**Verification:** the stage build log shows the check passing, and `readelf` on both outputs shows `GNU_RELRO`, `BIND_NOW` and `__stack_chk_fail`.

### U2. Pop-up guards in the Blu-ray runtime

**Goal:** a `popup` before any playlist answers `ignored`, and the pop-up read-ahead always ends.

**Requirements:** R2, R3.

**Dependencies:** U1 (built and checked in the hardened build).

**Files:**
- `packages/baander-disc-runtime/src/bluray_menu.cpp`
- `packages/baander-disc-runtime/src/bluray_menu.h` or a new header beside it (the budget helper of KTD3)
- `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
- `packages/baander-disc-runtime/tests/bluray_fixture_check.py` (a `popup` sent right after `ready` on the BD-J fixtures, expecting `ignored`)

**Approach:**
1. Move the phase and playlist test ahead of the first `info_` read in `popUp()` (KTD4).
2. Charge each read-ahead call through the budget helper toward `PopUpBytes`, and answer `ignored` when the bound ends the loop (KTD3).

**Execution note:** write the helper's tests first; they fail to compile or fail on the old accounting.

**Test scenarios:**
- The helper charges a zero-length call one aligned unit, and a run of zero-length calls reaches the pop-up bound after exactly `PopUpBytes / AlignedUnit` calls, rounded up.
- The helper charges a data call its length, and a mix of data and empty calls reaches the bound at the summed charge.
- A reset clears the charge.
- The fixture drive's `popup 0 0.000` right after `ready` answers `ignored` and the session continues (runs where fixtures exist; it cannot run on this host).

**Verification:** `make check` passes in the stage with the new tests; the drive's new case is in the file for hosts with fixtures.

### U3. Every libbluray call counts toward the navigation budget

**Goal:** a cycle of title jumps that returns only events fails the navigation after a bounded number of calls.

**Requirements:** R4.

**Dependencies:** U2 (the budget helper).

**Files:**
- `packages/baander-disc-runtime/src/bluray_menu.cpp`
- `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
- `packages/baander-disc-runtime/README.md` (the read budget's description)

**Approach:** `step()` charges every call through the helper toward `ReadBudget` and fails with the existing text when it passes (KTD3); the empty-read rule stays as it is. The reset points stay where `bytes_` resets today.

**Test scenarios:**
- A run of event-only calls reaches the navigation bound after `ReadBudget / AlignedUnit` calls, rounded up, and the helper's verdict is the budget failure, not a stop.
- Interleaved events and data reach the bound at the summed charge.
- A navigation reset clears the charge, so a new navigation starts with the whole budget.

**Verification:** `make check` passes in the stage. The budget failure text in `bluray_menu.cpp` is unchanged, and `DiscMenuExecutorTest`'s comparison of the runtime's `fail()` texts with `DiscMenuRuntimeProcess::FAILURES` passes unchanged.

### U4. A Blu-ray timed still announces its end

**Goal:** the Blu-ray runtime sends `navigate` reason `still` when a timed still ends, and the parent's tests pin what follows.

**Requirements:** R5.

**Dependencies:** U1.

**Files:**
- `packages/baander-disc-runtime/src/bluray_menu.cpp` (Native)
- `packages/baander-disc-runtime/README.md` (the Blu-ray difference table and the timed-still sentence) (Native)
- `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php` (Paths)
- `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php` (Paths)

**Approach:**
1. `wait()` sends `navigate("still")` before it skips the still, as the DVD runtime's `endStill()` does; the decision state `settle()` already cleared is cleared again harmlessly.
2. The PHP case that pins today's shared list ("The Blu-ray runtime ends a timed still without a navigate message, so the stills share one list") becomes a case with `navigate` `still` between the stills.
3. `DiscMenuSessionRun::$timedStillShown` exists because the Blu-ray runtime sent no `navigate` after a timed still, and its docblock says so. Once both runtimes send it, the `navigate` already restarts the list and its count. Remove the field and its reset if the changed case passes without it; otherwise correct its docblock and say in the commit why it stays.

**Test scenarios:**
- A Blu-ray scenario that shows a still, sends `navigate` `still` and shows a second still starts a new presentation list for the second still and retires the first list's files.
- The per-navigation presentation count restarts after the timed still, as it does for DVD.

**Verification:** `make check` passes in the stage; `DiscMenuExecutorTest` passes with the changed case.

### U5. The disc menu runtime opens beneath the library root

**Goal:** the runtime confines a backup's open to the library root, as the README states.

**Requirements:** R6.

**Dependencies:** none.

**Files:**
- `src/Library/Application/Port/ResolvedDiscBackup.php`
- `src/Library/Infrastructure/LibraryDiscBackups.php`
- `src/Catalog/Application/Port/DiscTitleSource.php`
- `src/Catalog/Infrastructure/DiscTitleVideoLookup.php`
- `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
- `src/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcess.php`
- Tests: `tests/Unit/Library/Infrastructure/LibraryDiscBackupsTest.php`, `tests/Unit/Catalog/Infrastructure/VideoServiceTest.php`, `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcessTest.php`, `DiscMenuRuntimeMalformedMessageTest.php` and `DiscMenuExecutorTest.php` beside it, `tests/Unit/Transcode/Application/Service/DiscMenuSessionsTest.php`, `tests/Functional/Transcode/DiscMenuControllerTest.php`, `tests/Integration/TranscodeSessionSharePersistenceTest.php`

**Approach:**
1. `ResolvedDiscBackup` gains the canonical library root and the relative path computed from the canonical pair (KTD5).
2. `DiscTitleSource` carries them. Its stored relative path has no reader in `src/`; the implementer keeps it or replaces it, and the commit says which.
3. `DiscMenuRuntimeProcess::start()` takes the root and relative path in place of the backup path and keeps its refusals.

**Patterns to follow:** `NativeDiscProbe` (`[EXECUTABLE, format, libraryRoot, relativePath]`) and `MovieScanner`'s call to it.

**Test scenarios:**
- A backup at `<library>/Film/Film Disc.iso` starts the runtime with the canonical library root and `Film/Film Disc.iso`.
- A backup that is the library root itself starts with the root and `.`.
- A library root reached through a symbolic link starts with the link's target as the root, and the relative path is the same as without the link.
- `start()` refuses a relative root, an empty relative path and an absolute relative path without spawning.
- The fake runtime still finds its scenario file through the joined root and relative path.

**Verification:** the listed tests pass, and PHPStan and deptrac pass on the changed files.

### U6. The sweep fails menus whose worker is gone

**Goal:** an open session whose worker died ends without its player and leaves the table a day later.

**Requirements:** R7.

**Dependencies:** none.

**Files:**
- `src/Transcode/Application/Port/DiscMenuSessionStoreInterface.php`
- `src/Transcode/Infrastructure/Doctrine/DiscMenuSessionStore.php`
- `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php`
- `tests/Unit/Transcode/Infrastructure/DiscMenu/InMemoryDiscMenuSessionStore.php`
- `tests/Integration/Transcode/DiscMenuSessionStoreTest.php`
- `tests/Unit/Transcode/Application/CommandHandler/SweepTranscodeCacheHandlerTest.php`
- `CONCEPTS.md` (the sweep rule; lead)

**Approach:** per KTD6. The integration test that pins "open sessions stay at any age" splits into a live-lease case that stays and a lapsed case that fails. The handler's docblock states the new order.

**Execution note:** start with the failing integration case for a lapsed `menu` row.

**Test scenarios:**
- A `menu` row whose lease expired is failed by the sweep with the lapsed-worker reason and its presentations kept; its revision increases by one.
- A `content` row with no claim is failed the same way.
- A `menu` row with a live lease and a `preparing` row are left unchanged.
- A row the sweep failed is deleted by the purge only after its `updated_at` is a day old.
- A lapsed session the sweep failed no longer counts among its member's held sessions.
- More lapsed rows than one batch are all failed across batches.
- The select plan reads the partial index on open statuses, not a scan of the table (`EXPLAIN`, as the purge's test does).
- The handler calls the new method before the purge, and the in-memory store refuses it.

**Verification:** the store's integration tests and the handler's unit tests pass; PHPStan passes on the changed files.

### U7. The partial-spill log tests collect the whole stream

**Goal:** the two partial-spill tests pass on a loaded runner.

**Requirements:** R8.

**Dependencies:** none.

**Files:** `tests/Integration/LogAgentTest.php`

**Approach:** per KTD7, in `collectThenSpillPart()` and any other setup the worker finds with the single-cycle assumption. The restart step of the first test is one `tick()` as well, and its assertions expect exactly one reconnect (the last cursor, `total + 1` lines, one replay). It only has to collect the lines left in memory after the spill, so it has more margin than the setup; the runs below cover it. If it fails there, the worker reports before changing what the test asserts.

**Execution note:** reproduce first. Run the unchanged test under a CPU limit until it fails with a short count, then change it and repeat the same runs.

**Test scenarios:**
- Under the CPU limit that broke the unchanged test, both partial-spill tests pass 20 runs in a row. If no limit makes the unchanged test fail, the 20 runs are made at the CI shard's 8 processes, and the record says the failure was not reproduced.
- The setup still asserts that the container session collected every line, now as the loop's exit condition.

**Verification:** the reproduction, or the failed attempts to reproduce, and the 20 passing runs are recorded with their command and limit.

### U8. Threat model and roadmap record

**Goal:** the documents state what is true after the batch.

**Requirements:** R9.

**Dependencies:** U1 to U7 (each unit's own ROADMAP.md edit lands with it; this unit is the remainder).

**Files:**
- `docs-book/part-2-developer-guide/architecture/application-threat-model.md`
- `ROADMAP.md`

**Approach:**
1. Add the path calls that Landlock leaves unmediated and the filter allows to the residuals of the disc runtime rows: the `stat` family (`stat`, `statx`, `statfs`), `access` and `faccessat2`, `readlink`, and the path-based xattr reads (`getxattr`, `lgetxattr`, `listxattr`, `llistxattr`; the filter refuses only the xattr writes and removals, `src/confinement.h`). The xattr reads return attribute values, not only metadata. The filter cannot tell paths apart, and only a private mount namespace would remove the class. Name the menu runtime's open beneath the library root (U5) where the table describes the runtime's file access.
2. In the "Disc menu resource bounds" row, add the per-navigation read budget (every libbluray call charged, U3) and the pop-up read-ahead bound (U2) with their tests, and extend its residual: a timed still's end, or a BD-J navigation without input, restarts the read budget as it restarts the presentation count, until the ten-minute wait for input ends the session.
3. Correct the disc security review's "Left open" paragraph and its findings table entries for N6, N8, N9, N10 and N12, the two limits, and checkpoint item 3, each with its commit or reason.
4. Run `prose-fix` on both documents.

**Test expectation:** none -- documentation only.

**Verification:** `prose-fix`'s audit shows only the intended changes, and every closure in ROADMAP.md names its commit.

---

## Verification Contract

| Change | Check |
|---|---|
| Native C (U1 to U4) | `php scripts/build-application.php --target builder-disc-probe --tag <local tag> --log <log file>` from the checkout, run in the background with no `timeout` (a bare `docker build` stops at `base`, which refuses the default `FFMPEG_IMAGE`; the script fills it from the tooling catalog); its `make check` passes, the hardening check included; `readelf -lW`, `-dW` and `--dyn-syms -W` on both outputs, read from the built image |
| PHP (U4 test, U5, U6) | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`; `php scripts/test.php run unit <paths>`; `php scripts/test.php run functional <paths>` for the integration and functional tests; `php scripts/check-backend-container.php --command 'composer check:imports'`; deptrac through `php scripts/check-backend-container.php --command 'vendor/bin/deptrac analyse --no-cache --no-progress'` |
| U7 | `php scripts/test.php run functional tests/Integration/LogAgentTest.php`, repeated 20 times under the reproducing CPU limit |
| Build contract, only if `Dockerfile` changes | the tooling PHPUnit configuration over `packages/baander-images/tests/ApplicationBuildContractTest.php` |
| Documents | `prose-fix` audit; `git diff --check` |
| Every landing | the Greptile review of the local commits (AGENTS.md); its P0 and P1 findings fixed or answered |

Gate environment on this host: `DOCKER_CONTEXT=default`, `TMPDIR=/var/tmp/lead-gates`, `BAANDER_TEST_IMAGE` set to a CI image built from the tree under test.

---

## Definition of Done

- Every unit's verification above passed on the integrated tree, run by the lead, and its commit names the checks with their results.
- The `builder-disc-probe` stage of the integrated tree builds once more after the last Native unit lands.
- `ce-code-review` ran over the batch and its justified findings are applied.
- ROADMAP.md names each landed unit, each closure and each item left open with its reason; the plan's file is linked from "Resume here".
- No code from abandoned attempts remains in the diff; worker worktrees are removed after their work lands.
- The first GitHub CI run on `master` after the batch was checked at the following checkpoint and its result recorded.

---

## Sources

- ROADMAP.md: "Master CI", "Disc playback checkpoint (2026-12-02, night)", "Disc security review, December 2026"; the review's full record in `git show 0c908102d:ROADMAP.md`.
- The fix plan of the review's gates: `docs/plans/2026-12-03-0921-fix-disc-security-review-findings-plan.md`.
- GitHub CI run 49631792472 on `4f8ea46d5`, job `backend-shard (3, stack-1,stack-2)`, lane `stack-1`: "Failed asserting that 1418 is identical to 1500" at `tests/Integration/LogAgentTest.php:1269`; run 49610134271 on `6dafdb7a7` passed.
- `docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`, `docs/solutions/developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md`.
