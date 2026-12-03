---
title: Disc Security Review Fixes - Plan
type: fix
date: 2026-12-03
topic: disc-security-review-fixes
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Disc Security Review Fixes - Plan

## Goal Capsule

- **Objective:** Opening a disc's menu, scanning a disc or playing one of its titles costs at most that one session. A crafted disc backup cannot stop the worker's other jobs, leave a process or files behind, take the host's memory or the storage transcodes share, or reach the known memory-safety defects of the Blu-ray library the images ship.
- **Means:** The runtime's own syscall filter and limits grow (KTD1–KTD6), the PHP parent bounds what it stores and survives any cleanup (KTD7–KTD11), and Debian's libbluray 1.3.4 is rebuilt with upstream's fixes (KTD12–KTD14).
- **Product authority:** The Product Contract below. Its Key Decisions record what the owner chose on 2026-12-02. Planning Contract KTDs decide mechanism within those constraints. Where a fix depends on a choice the owner has not made, the choice is in [Open Decisions for the Owner](#open-decisions-for-the-owner) and the units that wait on it carry a **Decision gate**.
- **Execution profile:**
  - Built with `ce-work` after the owner releases it, as local commits that land under the checkpoint rule in `AGENTS.md`. Each unit is one commit unless its text says otherwise.
  - Another session is changing the disc code. Each unit starts from current `master`, and its first step is to read again the lines its finding rests on. A finding that `master` has closed since `9cf000a11` is recorded in `ROADMAP.md` and its unit is dropped or cut down.
  - Each fix unit starts with its failing test or probe (R13).
  - Source, tests and comments never cite this plan's ids (`AGENTS.md`).
- **Stop conditions:**
  - Stop and ask before building a unit whose decision gate is unanswered.
  - Stop and ask if the BD-J fixture drive fails under a new filter rule or limit. Do not loosen a rule to make it pass.
  - Stop and ask if a fix would need an existing Landlock right or filter denial removed (R13).
  - Stop and ask if a commit of the libbluray series does not apply or compile on 1.3.4, or if a hostile input for L1 or L4 cannot be authored (U12).
  - Stop and ask if the fixture's measured peaks leave less than a factor of two below a recommended limit (U5, U6).
- **Open blockers:** None. The owner answered D1 to D8 on 2026-12-03 (see [Open Decisions for the Owner](#open-decisions-for-the-owner)). Units U1, U3, U7, U8, U9, U11 and U16 had no gate and landed in `8243dfee9` and `8edab7ea5`.
- **Finish:** `ce-work` implements, runs `ce-simplify-code` at phase boundaries and `ce-code-review` before the work is declared complete, applies justified findings, and records each delivered item with its verification checkpoint in `ROADMAP.md`.

---

## Product Contract

### Summary

The plan closes the review's high and medium findings that still stand on `master`. The runtime's syscall filter refuses to act on other processes or to create one, libbluray's security manager takes effect on Java 21, and a Blu-ray runtime gets a memory limit, a thread ceiling and the niceness of other media work. The PHP parent bounds a session's directory, deletes files a newer state replaced, treats the runtime's text as untrusted, and can no longer be stopped by what a disc leaves in its directories. Under D2's recommended option, every image gets libbluray 1.3.4 rebuilt with upstream's 28 C fixes. Six owner decisions gate eight of the sixteen units.

### Problem Frame

Three reviewers read the disc playback code at `d97f1e6bb` on 2026-12-02. `ROADMAP.md`, "Disc security review, December 2026", holds their findings and says how far each was tested. Two chains matter most.

A Blu-ray backup with a BD-J title runs its own Java code without a Java security manager (N1), and that code can load native code from the backup. Native code in the runtime can then set `RLIMIT_CPU` to 0 on any process of the worker's user, which makes the kernel kill it, the container's first process included (N2). The reviewer reproduced both in the worker image. The runtime can also fork a process that outlives the session (N3), start any number of threads (N4), and write forged messages onto its own protocol stream (N5).

The second chain needs no native code. A disc's Java code can leave a directory tree in its scratch that the PHP parent cannot remove (S1); the record calls the disc-side step plausible and not run. The exception leaves the media job with exit status 1. `MediaWorkerRunner::reap()` then throws, the media role exits, and the worker's control unit drains every role and exits (`bin/worker-media-job.php:238-250`, `MediaWorkerRunner.php:306-308`, `WorkerSupervisorRunner.php:170-204`, read at `9cf000a11`). One disc ends all media work on that worker until the deployment replaces it. An `error` message that carries a NUL has the same effect through the database (S9; the record read this path and did not run it). At `9cf000a11` the message is still any string (`DiscMenuRuntimeMessage.php:58-63`), and the run copies it into the failure (`DiscMenuSessionRun.php:253-257`).

Besides these, a signed-in user can fill the converted-media storage with overlay files by pressing keys (S2, read and not run in the record), and the shipped libbluray 1.3.4 lacks 28 upstream C fixes, one of them a heap write in the menu path (L1). The record's libbluray rows are readings of the code: nothing was built or run.

`master` has moved since the review. The table gives each in-scope finding's state at `9cf000a11`, from the lines named. Nothing was run for this table. "Stands" for a libbluray row means the image definition still installs Debian's package; no image was built to read its version.

| Finding | Severity | State at `9cf000a11` | Evidence | Unit |
|---|---|---|---|---|
| N1, no Java security manager in force | High | Stands | `packages/baander-disc-runtime/src/bluray_menu.cpp:1132-1135` sets no `java.security.manager` property. libbluray's `bdj.c` passes none either, at tag 1.3.4 and at 1.5.2 | U4 |
| N2, limits, affinity and priority of other processes | High | Stands | `src/confinement.h:100-165` names none of the calls and ends in allow; the file is unchanged since `d97f1e6bb` | U1 |
| N3, fork and the parent-death signal | Medium | Stands | No rule for `fork`, `vfork`, `clone`, `clone3` or `prctl` in the same filter; the signal is set once (`bluray_menu.cpp:1091-1092`, `menu.cpp:685-686`); the parent stops one pid (`DiscMenuRuntimeProcess.php:222`) | U2 |
| N4, threads, CPU and native memory of a BD-J runtime | Medium | Stands | `src/bluray_confinement.h:72-84` sets `RLIMIT_FSIZE` only, called at `bluray_menu.cpp:1117`. The disk part is S3 | U5, U6 |
| N5, forged messages on the protocol stream | Medium | Stands | `bluray_menu.cpp:1125-1126` keeps the protocol descriptor open to disc code; `DiscMenuSessionRun.php:264-270` appends cells without a cap; `:253-257` copies the runtime's text into the failure. `a3af85f8d` bounds the runtime's own chunks, not a forged stream | U10 and U16, and U4 for the Java route |
| S1, cleanup failure ends the media worker | Medium | Partly closed | Closed: a directory without owner permissions (`WorkerOwnedTree.php:98-103`, `c5649d6f2`, tested in `WorkerOwnedTreeTest.php:60`). Stands: removal builds full paths (`WorkerOwnedTree.php:60`, `:79-82`), the executor's `finally` has no catch (`DiscMenuExecutor.php:97-103`), and the sweep calls `remove()` unguarded (`SweepTranscodeCacheHandler.php:150`). Its `bytes()` call (`:141`) does not throw at this commit: every call in the walk is error-suppressed (`WorkerOwnedTree.php:68-103`) | U7, U8 |
| S2, overlay and presentation files accumulate | Medium | Stands | `DiscMenuSessionRun.php:330-335` writes new files for every overlay revision; `:274-280` and `:382-385` drop arrays and keep files; the runtime numbers presentations upward for the whole session (`bluray_menu.cpp:664`, `menu.cpp:330`) | U9, U10 |
| S3, scratch total unbounded | Medium | Partly closed | Closed for named files PHP can address: `DiscMenuSessionRun.php:39`, `:196`, `:207-220` fail a session above 1 GiB on the 2 s renewal (`c5649d6f2`). The commit message says the bound ran only against the stand-in runtime. Read, not run: an entry whose full path passes PHP's 4,096-byte limit is skipped by the count (`WorkerOwnedTree.php:79-82`), so data below it is not measured. Read by this plan's review, not run: the count takes an entry at its size or 4 KiB (`WorkerOwnedTree.php:33`), so blocks native code preallocates past a file's size with `fallocate`, which the filter does not name, are not counted; and data in a file the runtime unlinks while it keeps the file open is in no tree (the scratch grant includes `REMOVE_FILE`, `bluray_confinement.h:27-29`) | U1, U7, U15; the unlinked-file part is under Deferred / Open Questions |
| L1, L4, L8, L9, L10, missing libbluray fixes | High, medium | Stand | `Dockerfile:110-113` installs Debian's `libbluray2` from `docker/ffmpeg/runtime-packages.txt:8` in stage `base`, which every image descends from; no stage builds or patches the library | U12, U13 |
| N11, crop rectangle read in Baander's decoder (recorded with L4) | Low | Stands | `src/bluray_overlay.h:125-144`: `draw` accepts an object without width | U11, U13 |
| N7, the two decryption libraries (decision 3) | Low | Stands | `Dockerfile:113` installs the list without `--no-install-recommends`; no build file names either package | U14 |

`abb520d90` put FFmpeg and ffprobe on disc titles under a Landlock launcher (`src/Transcode/Infrastructure/FFmpeg/DiscInputConfinement.php:36`, `ProcessExecutor.php:128`). That answers part of the record's FFmpeg reading and of decision 10, and no in-scope fix depends on the rest. The menu presentation encode is not wrapped (`DiscMenuPresentationEncoder.php:49-57`).

Baander has no production deployments (`AGENTS.md`), so member-visible messages and failure behaviour may change without a compatibility path.

### Key Decisions

- **Plan now, build after.** On 2026-12-02 the owner chose, in their words, "Plan now, build after": a fix plan for the high and medium findings is written and reviewed now and built after other work lands, and the libbluray choice and the two decryption libraries are settled as questions inside the plan. The brief for this plan quotes the choice and not the options it was chosen over, so this entry carries no settled-decision label. Governs the execution profile, D2 and D3.
- **High and medium findings are in scope; a low finding only where a fix for a higher one closes it.** From the same choice. Governs R1–R12 and Scope Boundaries.
- **A decision that narrows a capability stays the owner's.** `AGENTS.md`, "Standing decisions". Refusing BD-J discs, removing the decryption libraries and every cap that fails a disc are planned as options. Governs D1, D3, D4, D6, D7.

### Requirements

**Runtime confinement**

- R1. On the shipped Java 21 runtime, a BD-J title's Java code runs under libbluray's security manager, which refuses native library loading, replacing the manager, and file access outside the disc and its storage. The operating-system confinement stays the boundary and holds without the manager. (N1)
- R2. Code in a menu runtime or the metadata reader cannot read or change the resource limits, CPU affinity, scheduling, priority or I/O priority of another process. (N2)
- R3. A menu runtime cannot create a process and cannot change its parent-death signal, so nothing it started outlives the media job. Threads keep working. (N3)
- R4. A Blu-ray runtime's native memory has a kernel-enforced limit, its thread count a ceiling that ends the session, and its niceness is that of native media commands. The sizes are D4's. (N4)

**What the worker stores for a session**

- R5. A session's directory has a byte budget that ends the session whatever the runtime's output says, and every entry counts as at least one block. The size is D6's. (N5, S2)
- R6. Text from a runtime's output reaches a member or the database only as a fixed message or one of the runtime's own known messages, and a warning log only bounded and scrubbed. (N5; closes S9 and S13)
- R7. A session keeps on disk only the overlay and presentation files that its current or its previous published state names. (S2)
- R8. The scratch bound also ends a session whose scratch holds an entry the worker cannot address by path. (S3)
- R9. Nothing a session leaves in its directories can make the media job exit abnormally or stop the cache sweep. A removal that fails is logged, and the sweep tries again. (S1)

**Blu-ray library**

- R10. The libbluray that every image ships, and that the menu runtime, the metadata reader and FFmpeg load, contains the upstream fixes missing from 1.3.4, those for L1, L4, L8, L9 and L10 among them. D2 decides how.
- R11. Baander's overlay decoder refuses an interactive-graphics object without width before it reads the object's runs. (N11)
- R12. If the owner decides so in D3, no image holds `libaacs0` or `libbdplus0`, and an image gate fails when either returns. (N7)

**Proof and records**

- R13. Every fix has a test that fails without it. For a confinement fix the test is a probe that attempts the forbidden action and is refused. No existing Landlock right or filter denial is removed or loosened.
- R14. The runtime's README, the threat model, the operator page, `CONCEPTS.md` and `ROADMAP.md` state what the code does after the fixes, each claim with its evidence, and name what stays open.

### Success Criteria

- Each reproduction the record gives for N1, N2, N3, N4 and N5, run again against the worker image built from the final commit, is refused or ends only its own session.
- The worker's other jobs keep running through every probe in U15.

### Scope Boundaries

**Low findings closed by a planned fix**

| Finding | Closed by | Why it comes for free |
|---|---|---|
| S9, a NUL in an `error` message stops the worker | U16 | R6 keeps runtime text out of the stored state |
| S13, 64 KiB of disc text per failed session in the log | U16 | R6 bounds the logged tail |
| S5, writers that outlive the kill keep `stop()` waiting | U2 | The case needs a runtime that forks. The per-call drain budgets are not planned |
| N6, inotify watches | U1 | The four calls join the same deny list in the same edit, with one probe. The `stat` oracle stays |
| N12, "cap its heap at 512 MiB" | U4 | The probe disc reports the effective heap and the README states it. N12's other statements: the parent-death one becomes true with U2 |

**Not planned**

| Finding | Reason |
|---|---|
| N6 (`stat` oracle), decision 12 | No in-scope fix depends on it. It needs a private mount namespace or an entry in the threat model; U15 records it as residual |
| N7 as a finding | Planned only as D3 with U14, because the owner asked for that question here |
| N8, hardening flags of the two helpers | A build change of its own. U12 keeps Debian's hardening flags for the library it rebuilds |
| N9, `popup` before a playlist and the infinite-still loop | One session's cost. Separate fix in `bluray_menu.cpp` |
| N10, title-jump cycle without data | One slot's cost. Needs an authored movie object to test |
| N12, the scoped form (`dirname` and `basename` instead of the library root) | A change to how the parent starts the runtime, with its own check-to-open window analysis |
| S4, parked runtimes outside the slot count; decision 5 | A bound beside the slot counts is the owner's call. U5 and U6 bound each parked runtime |
| S5, drain budgets | Independent of every in-scope fix |
| S6, presentations per navigation; S7, entries walked per backup; S11, titles bound per backup (decision 7) | Caps that fail or shorten discs, each a low finding with its own value to choose |
| S8, session rows never deleted | A scheduled delete, unrelated to the fixes here |
| S10, access removed during a session | An authorization change of its own |
| S12, source quality admission; decision 9 | Changes the tier some sources are admitted under |
| L2, L3, L5–L7, L11–L28 as findings | Not planned singly; U12's series closes all 28 C rows when D2 is option B |
| The two BD-J visibility changes, `e106dd9c`, `448f8960` | They need libbluray's Java archives rebuilt. They come with option A |
| libudfread 1.1.2; decision 11 | Not rated by its reviewer. Under option B the Debian package stays. Under option A the build must supply libudfread 1.2.0 or newer, and decision 11 then needs an answer inside D2 |
| FFmpeg confinement; decision 10 | `abb520d90` landed the Landlock launcher for disc titles. Confining the menu encode and every other FFmpeg run is work of its own |

**Considered and not built**

- **A seccomp allow list.** Three programs and an in-process JVM share the filter. The record reproduced no gap beyond the calls it names; it lists `unshare`, `bpf`, `keyctl`, `perf_event_open` and SysV IPC as left to the kernel and Docker's profile (`ROADMAP.md:1773-1777`). This plan's review read further gaps, not run, that U1 closes on the deny list: SysV and anonymous shared memory, `memfd_create` and `fallocate`. A reproduced bypass through a call the deny list does not name would change this.
- **`RLIMIT_NPROC` as the thread ceiling.** The kernel counts the tasks of the real user ID, not of the calling process, so the limit would depend on what else the worker's user runs.
- **`RLIMIT_AS` as the memory limit.** A JVM reserves address space far beyond what it commits. `RLIMIT_DATA` counts writable private memory (KTD5).
- **A CPU-rate watch that ends a busy session.** The niceness and the thread ceiling bound the runtime's share. A second policy with its own window and threshold is not what N4 asks for.
- **Moving the menu runtime's out-of-memory order.** The runtime inherits the media job's score, which the job raises at `bin/worker-media-job.php:74`.
- **Killing the runtime's process group.** With R3 the runtime has no descendants to kill.
- **A size-limited tmpfs for the scratch.** Its pages count as memory, and it needs a mount in the worker container recipe. The landed budget bounds the named files in the scratch (D6). It does not see data in a file the runtime unlinks while it keeps the file open (read by this plan's review, not run); that gap is under Deferred / Open Questions.
- **A setting that refuses BD-J discs.** It narrows a capability and no such setting exists. It stays an option under D1.
- **`RLIMIT_CORE`.** The record lists core dumps as not tested and rates nothing. Evidence of a dump filling storage would change this.

#### Deferred to Follow-Up Work

- libbluray 1.5.2 (option A) as its own plan once menus can be qualified against 1.5.x, replacing the patch series with a pinned build.
- The low findings under "Not planned", as one plan.
- Porting `packages/baander-disc-runtime/tests/bluray_fixture_check.py` to PHP (`ROADMAP.md:143-144` records it as Python outside the scanned roots), and an automated caller for the BD-J drives.

### Open Decisions for the Owner

The numbers are those of "Open decisions for the owner" in `ROADMAP.md`. Each entry gives the options, a recommendation, and the units that wait. The recommended option is what the units plan.

**Answered by the owner on 2026-12-03:** D1 (a), pass the property. D2 (B), rebuild 1.3.4 with the series and the two local CVE checks; (A) later as its own plan. D3 (b), keep `libaacs0` and `libbdplus0` and name them in the package list; U14 changes accordingly. D4, all three bounds at 2 GiB, 256 threads and niceness 10. D6 (a), a 4 GiB budget for the session directory. D8 (a), refuse descendants in the filter.

- **D1. BD-J and the security manager (N1).** Waits: U4.
  - (a) Pass `-Djava.security.manager=allow`, so libbluray's own manager takes effect on Java 21.
  - (b) As (a), and add a setting that refuses BD-J discs.
  - (c) Refuse BD-J discs and pass nothing.
  - **Recommendation: (a).** It restores what libbluray intends on every player and narrows nothing: the record's one fixture drive gave the same messages with and without it. (b) and (c) narrow a capability. Java 24 and later refuse the option at start-up, so BD-J then fails closed.
- **D2. Which libbluray (L1, L4, L8, L9, L10).** Waits: U12, U13.
  - (B) Rebuild 1.3.4 with the 31 commits the record names for option B. Soname, ABI, Java archives and the FFmpeg binary stay.
  - (A) Build 1.5.2 in place of the Debian package. It also needs FFmpeg rebuilt against `libbluray.so.4`, the Java archives built with ant, the linked Java runtime's module list re-derived, libudfread 1.2.0 or newer from source, and menus re-qualified against five behaviour changes (`ROADMAP.md`, "libbluray options and recommendation").
  - (C) Keep the package and rely on confinement. It fixes no defect.
  - (E) Wait for Debian. The record sees no movement there.
  - With (B): add two local checks for CVE-2026-112282 and CVE-2026-112283? Debian's tracker lists both as open, and `_parse_extent_start_points` is unchanged from 1.3.4 to 1.5.2. With (A): take `448f8960`, which lets more BD-J discs start?
  - **Recommendation: (B) with the two local checks, and (A) later as its own plan.** (B) is one builder stage and touches neither the FFmpeg image nor the Java archives. (A) changes menu behaviour, and the BD-J evidence is one synthetic fixture. If the owner picks (A), U12 and U13 are replanned before they are built.
- **D3. `libaacs0` and `libbdplus0` (N7).** Waits: U14.
  - (a) Remove both and gate their absence.
  - (b) Keep both, and name them in the package list so the image states what it ships.
  - **Recommendation: (a).** The menu runtime refuses a backup that still needs AACS or BD+ (`bluray_menu.cpp:1148-1150`), and no document describes a use. It removes, in principle, AACS decryption through FFmpeg's `bluray:` input with an operator-supplied key file; the record could not tell whether anyone relies on it. That is why this is the owner's call.
- **D4. Bounds on one Blu-ray runtime (N4).** Waits: U5, U6.
  - A data-size limit, a thread ceiling and a raised niceness, each with a size, or any subset.
  - **Recommendation: all three, at 2 GiB, 256 threads and niceness 10.** Niceness 10 is what the native execution daemon gives every media command (`NativeExecutionDaemon::COMMAND_NICENESS`). The other two are starting values: U5 measures the fixture's peaks first and stops if either leaves less than a factor of two. No real BD-J disc has been measured. These are limits one helper sets on itself and its parent observes, not container ceilings; the deployment tests that refuse container limits stay as they are.
- **D6, with D7's part for N5. Disk budgets (S2, S3, N5).** Waits: U10.
  - The scratch budget landed in `c5649d6f2` at 1 GiB on the 2 s renewal. The plan keeps it.
  - (a) A byte budget for the session directory, measured the same way. Each entry counts at least 4 KiB, so one figure bounds bytes and file counts.
  - (b) As (a), and a separate cap on the number of cell files.
  - (c) A size-limited tmpfs for the scratch as well.
  - **Recommendation: (a) at 4 GiB.** The runtime's own budgets allow about 1.25 GiB of cells at once (1 GiB per navigation, and one more 256 MiB presentation before the previous list's cells are dropped), plus the encoded files of two lists. No reviewer names a size.
- **D8. Descendant processes (N3).** Waits: U2, and U6's first-thread check.
  - (a) Refuse `fork`, `vfork` and `clone` without `CLONE_THREAD`, answer `clone3` with `ENOSYS`, and refuse a change of the parent-death signal.
  - (b) Kill the runtime's whole process group.
  - (c) Replace the deny list with an allow list.
  - **Recommendation: (a).** A JVM needs threads and no processes, and disc code cannot execute a file anyway. (b) loses a child that leaves the group. (c) is laborious under a JVM.

Not carried, because no in-scope fix depends on them: decisions 5 (S4), 9 (S12), 10 (FFmpeg confinement) and 12 (the `stat` oracle), and the parts of decision 7 for S6, S7 and S11. Decision 11 (libudfread) is inside D2.

### Outstanding Questions

Deferred to implementation; none blocks the work.

- Whether Debian's libbluray source package builds its two architecture-dependent packages without the Java toolchain. If it does not, U12 installs the build dependencies the package names, or falls back to the upstream 1.3.4 tarball with `--disable-bdjava-jar`.
- Which overlay revision and presentation sequence a player can still request after a newer state is published. U9 settles its keep rule from `DiscMenuController` and the web client before it deletes anything.
- Whether `WorkerOwnedTree` can remove a tree deeper than PHP's path limit without starting a process. U7 uses coreutils unless the unit finds a way inside PHP that its failing test accepts.
- Whether the BD-J and HDMV drives' transcripts change under the rebuilt library. Upstream says `ad31fd1f` leaves conforming images unchanged.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The shared filter stays a deny list and only grows.** `filter_syscalls` in `packages/baander-disc-runtime/src/confinement.h` serves the metadata reader, the DVD runtime and the Blu-ray runtime (`probe.c:589` and `menu.cpp:697` through `confine_source` at `confinement.h:212`; `bluray_confinement.h:97`). Every new rule returns on its own syscall, as the comment at `:151-152` requires of the `fcntl` and `tgkill` blocks. Every new argument check compares the low 32 bits, as those blocks do: the kernel truncates an `int` or `pid_t` argument to 32 bits after the filter has seen the whole register, so a 64-bit comparison could be passed with a set upper half. Governs R2, R3, R4, R13.
- KTD2. **`prlimit64` passes only for target 0 or the runtime's own pid; the setters for scheduling, affinity, priority and I/O priority are refused whatever the target.** The refused calls are `sched_setaffinity`, `sched_setscheduler`, `sched_setattr`, `sched_setparam`, `setpriority` and `ioprio_set`. The record proposes an argument check on each. That check is not enough for `setpriority` and `ioprio_set`: their first argument selects a process group or a user, and target 0 then means every process of the caller's group or user (`kernel/sys.c:256-283`, `block/ioprio.c:92-130` at v6.12). The kernel lets a process apply all seven calls to another process of the same user (`check_prlimit_permission`, `check_same_owner`, `set_one_prio_perm`, `set_task_ioprio`), and neither Landlock through ABI 11 nor Docker's default seccomp profile refuses them. glibc's `getrlimit` and `setrlimit` are `prlimit64` with pid 0, which HotSpot uses at start-up, so the runtime and the JVM keep them. HotSpot's native sources call none of the six setters under its default `ThreadPriorityPolicy`, and glibc issues them for a new thread only on request. The runtime sets its own niceness before the filter (KTD5). The read-only twins stay open. Governs R2.
- KTD3. **No process, only threads; the parent-death signal cannot change.** The filter refuses `fork` and `vfork` where the architecture has them, lets `clone` pass only with `CLONE_THREAD` in its flags argument, answers `clone3` with `ENOSYS`, and refuses `prctl` when its first argument is `PR_SET_PDEATHSIG`. BPF cannot read `clone3`'s argument structure; on `ENOSYS` glibc falls back to `clone` (`__clone_internal` in `sysdeps/unix/sysv/linux/clone-internal.c`), whose flags are argument 0 on x86-64 and AArch64. A child of `fork` starts without the signal and a process can clear its own (`kernel/fork.c:2453`, `kernel/sys.c:2470-2476` at v6.12), which is what N3 used. Other `prctl` options stay open: glibc and HotSpot use `PR_SET_NAME` for thread names and, on AArch64, the vector-length and tagged-address options. HotSpot's native sources create a process only for `Runtime.exec` and for three error-handling flags that are unset by default; Java callers of `ProcessBuilder` in the JDK class library were not audited. Docker's default seccomp profile already answers `clone3` with `ENOSYS` in a container without `CAP_SYS_ADMIN`, so the fallback is the path worker containers run today. With no descendants, the pid-reuse case the record reads for Landlock ABI 3 to 5 cannot arise. The signal is a property of the thread that set it, the runtime's first thread, and later threads start without it; U6 therefore ends a session whose runtime has lost that thread. Whether a first thread that exits while others run takes the signal with it was not run: this plan's review read Linux v6.12 as keeping an exited group leader, signal included, in the thread list that `forget_original_parent` walks until the whole group exits, in which case the signal still holds. U6 step 3 settles this on the build kernel before it builds its check. Governs R3. Depends on D8.
- KTD4. **`JAVA_TOOL_OPTIONS` gains `-Djava.security.manager=allow`, and its heap option matches libbluray's 256 MiB.** JDK 21 honours `System.setSecurityManager` only when the property is `allow`, and `getSecurityManager()` returns `null` otherwise (`java/lang/System.java:211-213`, `:408-434`, `:503-509`, `:2270-2311` at `jdk-21.0.9-ga`). libbluray's reflection fallback sets the field and the JDK still reports no manager. No libbluray tag from 1.3.4 to 1.5.2 passes the property, so Baander passes it under either answer to D2. HotSpot keeps a `-D` property from `JAVA_TOOL_OPTIONS` that the embedding program does not set again (`Arguments::parse_vm_init_args`, `arguments.cpp:2028-2071`). JDK 24 throws at start-up when a command-line option allows the manager (`System.java:1938-1948` at `jdk-24-ga`), which fails closed. libbluray's own `-Xms256M -Xmx256M` are parsed after the environment's options and win (`bdj.c:920-921`), so the documented 512 MiB was never the cap. Governs R1. Depends on D1.
- KTD5. **The Blu-ray runtime limits its data size and raises its niceness before it confines itself; the parent enforces the thread ceiling.** `RLIMIT_DATA` is set soft and hard beside `limitFileSize()`. Since Linux 4.7 it covers private writable mappings and an `mprotect` that makes a mapping writable (`may_expand_vm`, `mm/mmap.c:2008-2031`; `mm/mprotect.c:647-651` at v6.12), so it bounds the committed heap, thread stacks, direct buffers and `malloc`, and not the address space a JVM reserves. Shared anonymous mappings, `memfd_create` files, `MAP_GROWSDOWN` mappings and SysV segments are not data mappings (`is_data_mapping`, `mm/vma.h` at v6.12), and a SysV segment outlives the session while `shm_rmid_forced` is 0; the shared filter refuses them (U1), so `RLIMIT_DATA` bounds the memory that remains. The niceness is `NativeExecutionDaemon::COMMAND_NICENESS` (`src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php:15`). Threads inherit it from the thread that creates them, and neither the kernel (`RLIMIT_NICE` is 0) nor the filter (KTD2) lets the runtime lower it again. The limits apply to every Blu-ray runtime, because the runtime learns whether a disc has BD-J titles only after confinement. No kernel limit counts one process's threads and HotSpot has no flag that caps Java threads, so the session run reads the runtime's thread count from `/proc/<pid>/status` on the renewal tick and fails the session above the ceiling. Governs R4. Depends on D4.
- KTD6. **A BD-J probe disc proves the Java-side fixes, in the worker image.** A second Xlet in the fixture generator attempts what the review's probe attempted and prints one line per attempt. `tests/bluray_fixture_check.py` gains a drive for it. The check stays Python and hand-run: it lies outside `PythonBoundaryTest`'s scanned roots, and no image build has the fixtures. What must gate every image build goes into the C and C++ tests, which `make check` runs at `Dockerfile:125`. Governs R1, R4, R13.
- KTD7. **One budget bounds a session's directory.** The session run measures `disc-menus/<session>` with `WorkerOwnedTree::bytes()` on the renewal tick, beside `boundScratch()`, and adds the bytes it appended to cells since that measurement, so a flood of cells fails the session before the next tick. The encode cache `disc-menus/encodes` is a sibling and is not measured. Governs R5. Depends on D6.
- KTD8. **A replaced file is deleted after the state that stops naming it is published.** The deletion is a one-shot step outside the session row (`docs/solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md`): it follows a successful `publish()`, and a refused publish ends the loop without deleting. The previous revision's files stay for a fetch in flight. Governs R7.
- KTD9. **The runtime's text is data from the disc.** A member sees `The disc menu failed.`, or the runtime's message when it equals one of the strings the shipped runtime sends (the `fail("…")` calls in `menu.cpp` and `bluray_menu.cpp`; `menu.cpp:170` appends libdvdnav's own error text to a fixed prefix, so that message shows as the fixed text). Logged text is scrubbed of control characters and invalid UTF-8 and cut to 4 KiB at `warning`; the full tail goes to `debug`. Governs R6.
- KTD10. **A tree the worker cannot address by path is over the bound, a walk's memory does not grow with what a disc created, and removal neither builds paths nor loads directories whole.** `WorkerOwnedTree::bytes()` counts an entry that the walk lists and `lstat` cannot reach as past the limit, and counts every other entry at the largest of its size, its allocated bytes (`lstat`'s blocks times 512) and 4 KiB, so space preallocated past a file's size counts. The walk reads each directory as a stream (`opendir` and `readdir`) and keeps no whole-directory array and no list of every directory found; today `entries()` loads each directory with `scandir` and keeps every directory in `$pending` (`WorkerOwnedTree.php:75-87`), and Symfony's `doRemove` loads each directory whole as well (as this plan's review read it). Exhausting the media job's 256 MiB heap (`DeploymentProfile::phpHeapMiB`) is a fatal error that no catch reaches, so the job would exit abnormally whatever KTD11 does. `remove()` runs `chmod -R u+rwx` and `rm -rf` from coreutils in place of Symfony's removal, unless U7 finds a way inside PHP that passes both its deep-tree test and its many-entries test (Outstanding Questions). The record's sessions reviewer ran `Filesystem::remove()` on a tree deeper than the path limit and got an `IOException`; that the count skips such an entry is read from `WorkerOwnedTree.php:79-82` and not run. Both tools are expected to walk by directory handle and so to pass the limit; U7's failing test decides, and whether PHP itself can walk such a tree was not checked. The scratch grant has no `MAKE_SYM` (`bluray_confinement.h:27-29`), so the tree holds no link for either tool to meet. Governs R8, R9.
- KTD11. **Cleanup reports and continues.** The executor's `finally` catches a failed removal and logs it with the session id. The sweep isolates each disc menu unit, logs a failure and goes on to the next. Nothing is swallowed silently. Governs R9.
- KTD12. **Rebuild Debian's own libbluray source package with the series in `debian/patches`, and install the rebuilt `libbluray2` in `base`.** The builder stage starts from the pinned image that `base` starts from (`Dockerfile:26`), not from `base`: `base` copies the built packages, and a stage cannot copy from a stage built on itself. Four places assume the Debian package: `scripts/java-runtime-gate.sh:93` reads the library version from `dpkg-query`, the Landlock read list names `/usr/lib/<multiarch>` (`bluray_menu.cpp:128`), the packaged inventory treats files without a package as review gaps (`packages/baander-images/src/Inventory/ApplicationInventory.php:520`), and `builder-disc-probe` builds against `libbluray-dev` (`Dockerfile:122`). A rebuilt package keeps all four, Debian's hardening flags and one library on disk. Its version sorts above Debian's, and the gate's parsing (`:94-95`) still yields `1.3.4`. An upstream tarball installed beside the package would leave the unpatched file on disk. Governs R10. Depends on D2.
- KTD13. **The FFmpeg image is not rebuilt.** The record states that option B keeps the soname and the ABI; U12's inventory confirms it for the built package. FFmpeg links libbluray as a shared library (`docker/ffmpeg/runtime-packages.txt:8`), and the application image copies only the two binaries from the FFmpeg image (`Dockerfile:109`). The patch files live outside `docker/ffmpeg/`, so `.github/workflows/ffmpeg.yaml` does not start. Governs R10.
- KTD14. **The five rated rows get hostile inputs, run against a sanitizer build.** An out-of-bounds read in an uninstrumented library does not fail a test. The builder stage therefore compiles the same source a second time with AddressSanitizer and UndefinedBehaviorSanitizer and feeds it the inputs. Each input is run once against the source without the series, and must fail there. The other 23 C rows rest on the series applying: every patch is checked before it is applied, as `docker/ffmpeg/Dockerfile:258-261` does. Governs R10, R13.
- KTD15. **Absence is gated by querying the image.** A new `scripts/disc-library-gate.sh` follows the two existing gates' form (`gate: OK` or `gate: FAIL`). It asserts the installed `libbluray2` is the rebuilt version, that `ffmpeg`, `ffprobe` and both disc binaries resolve `libbluray.so.2` to it, and, with D3 (a), that neither decryption package nor library file is present. `ApplicationBuildContractTest` asserts the Dockerfile calls it. Governs R10, R12.

### High-Level Technical Design

The runtime's start order with the new steps, and where the parent enforces what the kernel cannot.

```mermaid
flowchart TB
  job["media job (PHP)"] -->|"proc_open, PATH only"| pd["parent-death signal, close descriptors"]
  pd --> pin["pin backup and scratch"]
  pin --> lim["own limits: file size; new: data size, niceness (U5)"]
  lim --> ll["Landlock layer 1, no-new-privileges"]
  ll --> sf["syscall filter; new: other processes, shared memory, preallocation (U1), no processes, death signal fixed (U2)"]
  sf --> opt["JVM options; new: security manager allowed (U4)"]
  opt --> bd["libbluray opens the disc; rebuilt library (U13)"]
  bd -->|"no BD-J"| narrow["Landlock layer 2: backup only"]
  bd -->|"BD-J"| jvm["JVM threads inside the runtime"]
  narrow --> nav["navigation loop"]
  jvm --> nav
  nav -->|"protocol messages"| run["session run (PHP)"]
  run --> tick["renewal tick, 2 s: lease, scratch budget; new: directory budget (U10), thread ceiling (U6)"]
  run --> text["runtime text; new: fixed message, scrubbed log (U16)"]
  run --> files["session files; new: replaced files deleted (U9)"]
  run --> done["end: stop, remove; new: removal cannot fail the job (U7, U8)"]
```

| Bound | Enforced by | When it bites | What the disc sees |
|---|---|---|---|
| Other processes, new processes, death signal, shared memory, preallocation | Kernel, seccomp | At the call | `EPERM`, `ENOSYS` for `clone3`, `EOPNOTSUPP` for `fallocate` |
| Data size | Kernel, `RLIMIT_DATA` | At the allocation | `ENOMEM`; a JVM that cannot allocate aborts and the session fails |
| File size, 256 MiB (exists) | Kernel, `RLIMIT_FSIZE` | At the write | `EFBIG` |
| Niceness | Kernel scheduler | Under contention | Less CPU per thread |
| Thread ceiling | Session run | Next renewal, within 2 s | Session ends |
| Scratch total, 1 GiB (exists) | Session run | Next renewal | Session ends |
| Session directory | Session run | At a cell append, or next renewal | Session ends |

### Assumptions

- The owner's phrase "the two decryption libraries are settled as questions inside that plan" brings N7 in as D3 and U14, although N7 is rated low.
- The low findings listed as closed by a planned fix are within "closes them for free". The owner may strike any of them without affecting the unit that carries it.
- The recommended sizes in D4 and D6 come from the runtime's own budgets and from reading, not from measurements of real discs.
- The fixture generator's prerequisites (tsMuxeR, Disc Forge Studio, HD Cookbook, a JDK) are available to the implementer, as they were for the fixture drives `ROADMAP.md` records.
- Niceness 10 does not make a BD-J menu too slow to use on a loaded worker. U15 runs the drives under load to see.

### Sequencing

Three strands that touch different files, so they can be built in any order between strands and rebased independently.

1. Runtime package: U1, then U2 (same array), U11, U3, then U4 and U5.
2. PHP session code: U7, U8, U9, then U16, U10 and U6. U9, U16, U10 and U6 change `DiscMenuSessionRun.php` and land one after another; a unit an open gate holds back drops out of that order.
3. Image: U12, then U13, then U14. While D2 is open, U14 can land without them (it then creates the gate script).

U15 comes last and needs every built unit. A unit whose gate is still open is skipped, and U15 records it as open.

### System-Wide Impact

- **Every image.** `base` gets the rebuilt library, and `runtime` gets a new gate. `ci`, `dev`, `production`, `worker`, `dev-runtime` and `dev-operator` descend from them.
- **Three programs share the filter.** The metadata reader and the DVD runtime get the same new refusals as the Blu-ray runtime.
- **Image builds.** New C and C++ checks run inside every application image build, as root, on the build host's kernel.
- **Members.** A session can now end with two new messages (thread ceiling, directory budget), and a runtime failure shows a fixed text.
- **Operators.** `docs-book/part-1-operator-guide/media/transcoding.md` names the new bounds. No setting is added.

### Risks

| Risk | Mitigation |
|---|---|
| The JVM, glibc or a library needs a call the filter now refuses, and fails far from the cause | U1 and U2 keep thread creation and the read-only calls under test; the BD-J, HDMV and pop-up drives run after each; the stop condition forbids loosening a rule to pass |
| `RLIMIT_DATA` at the recommended size is too small for a real BD-J disc | U5 measures first; the size is D4's; only the synthetic fixture is available |
| A host booted with `ignore_rlimit_data` does not enforce the limit | The C check fails on such a build host, which shows it; U15 names it in the threat model |
| The series is unbuilt: the record's reviewer cherry-picked it and compiled nothing | U12's stop condition; `git apply --check` per patch |
| A hostile input for L1 or L4 cannot be authored | Stop condition in U12; the alternative is a source-level harness, or accepting the two patches on the series alone, which the owner decides |
| Debian uploads a fixed libbluray to trixie while this waits | U12 pins the source version; a newer Debian version makes the stage fail, and D2 is then asked again |
| The filter is unverified on AArch64, and no job builds it | `#ifdef` guards as today; U15 records AArch64 as not built |
| Another session changes `DiscMenuSessionRun.php` or the runtime while this waits | Units are small, each re-reads its finding first, and the PHP strand lands serially |
| A check passes on a host-built binary and says nothing about the image | U15 runs in the worker image built from the final commit and records its digest (`docs/model-behavior/2026-12-01-unverified-claims-in-commit-messages.md`) |

---

## Implementation Units

| Unit | Title | Main files | Depends on | Decision gate |
|---|---|---|---|---|
| U1 | Other processes, shared memory and preallocation out of the filter's reach | `src/confinement.h`, `tests/confinement_test.c` | — | — |
| U2 | No descendants, parent-death signal fixed | `src/confinement.h`, `tests/confinement_test.c` | U1 | D8 |
| U3 | BD-J probe disc and its drive | `tests/Fixtures/DiscMenus/bluray/`, `tests/bluray_fixture_check.py` | — | — |
| U4 | Security manager in force | `src/bluray_menu.cpp` | U3 | D1 |
| U5 | Data-size limit and niceness | `src/bluray_confinement.h`, `src/bluray_menu.cpp` | U1, U3 | D4 |
| U6 | Thread ceiling on the renewal tick | `DiscMenuSessionRun.php`, `DiscMenuRuntimeProcess.php` | U16, and U10 when built | D4; D8 for the first-thread check |
| U7 | Disc-written trees that PHP cannot walk safely | `WorkerOwnedTree.php` | — | — |
| U8 | Cleanup failures stay inside the session and the sweep | `DiscMenuExecutor.php`, `SweepTranscodeCacheHandler.php` | U7 | — |
| U9 | Replaced overlay and presentation files deleted | `DiscMenuSessionRun.php` | — | — |
| U10 | Session directory budget | `DiscMenuSessionRun.php`, `DiscMenuExecutor.php` | U16 | D6 |
| U11 | Overlay decoder refuses an object without width | `src/bluray_overlay.h` | — | — |
| U12 | Rebuilt libbluray with its hostile-input check | `Dockerfile`, `docker/libbluray/` | — | D2 |
| U13 | Rebuilt library in every image, gated | `Dockerfile`, `scripts/disc-library-gate.sh` | U12 | D2 |
| U14 | Decryption libraries out of the images | `Dockerfile`, `scripts/disc-library-gate.sh` | U13 when built | D3 |
| U15 | Qualification in the built worker image, documents and records | `ROADMAP.md`, threat model, README | all built units | — |
| U16 | Runtime text treated as untrusted | `DiscMenuSessionRun.php`, `DiscMenuExecutor.php` | U9 | — |

Paths in the table without a directory are under `packages/baander-disc-runtime/` or `src/Transcode/`; each unit gives them in full.

### U1. Other processes, shared memory and preallocation out of the filter's reach

- **Goal:** A process under the shared filter cannot read or change another process's limits, scheduling, affinity, priority or I/O priority, cannot watch a directory, cannot take memory that `RLIMIT_DATA` does not count, and cannot reserve disk space past a file's size.
- **Requirements:** R2, R4, R13, and the scratch bound of S3.
- **Dependencies:** None.
- **Files:**
  - `packages/baander-disc-runtime/src/confinement.h`
  - `packages/baander-disc-runtime/tests/confinement_test.c`
  - `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
  - `packages/baander-disc-runtime/README.md`
- **Approach:**
  1. Add an argument block for `prlimit64` shaped like the `tgkill` block (`confinement.h:160-164`), per KTD2.
  2. Refuse the six setters of KTD2 with `DENY_SYSCALL`.
  3. Refuse `inotify_init`, `inotify_init1`, `inotify_add_watch` and `fanotify_init` (N6's watch part).
  4. Refuse `shmget`, `msgget`, `semget` and `memfd_create`. Add an argument block for `mmap` that returns `EPERM` when the low 32 bits of its flags (argument 3) hold `MAP_GROWSDOWN`, or `MAP_SHARED` together with `MAP_ANONYMOUS` (KTD5).
  5. Answer `fallocate` with `EOPNOTSUPP`, so glibc's `posix_fallocate` falls back to writing, which `RLIMIT_FSIZE` and the scratch count see.
  6. Keep `#ifdef` guards for any number an architecture lacks.
  7. Add the refusals to the README's filter paragraph (`README.md:34-49`).
- **Execution note:** Write the probes first. They aim at a sibling process the test forks before it confines, never at the test runner, and they pass values that change nothing when the call succeeds: a limit read, the sibling's current mask, its current niceness. A red run is then harmless.
- **Patterns to follow:** `check_signals` and its three modes (`tests/confinement_test.c:124-158`); `inChild` and `layersReadsScratchAndNarrowing` (`tests/bluray_menu_test.cpp:219-231`, `:265-310`).
- **Test scenarios:**
  - Under the filter, `prlimit64` on the sibling with no new limit returns `EPERM`. Without the change it returns 0.
  - `prlimit64` with target 0 and with the own pid succeeds, and glibc's `getrlimit` succeeds.
  - `sched_setaffinity`, `sched_setscheduler`, `sched_setparam` and `sched_setattr` on the sibling with its current values return `EPERM`.
  - `setpriority` returns `EPERM` for `PRIO_PROCESS` with the sibling, for `PRIO_PGRP` with 0 and for `PRIO_USER` with 0.
  - `ioprio_set` on the sibling returns `EPERM`.
  - `sched_getaffinity(0)` and `getpriority` still succeed.
  - `inotify_init1` and `fanotify_init` return `EPERM`.
  - `mmap` with `MAP_SHARED | MAP_ANONYMOUS` and with `MAP_GROWSDOWN`, `memfd_create`, `shmget`, `msgget` and `semget` return `EPERM`, and each succeeds without the change. A private anonymous mapping and a read-only shared mapping of a file still succeed.
  - `fallocate` on a scratch file returns `EOPNOTSUPP`, also with `FALLOC_FL_KEEP_SIZE`, and `posix_fallocate` still extends the file by writing.
  - The same sibling probes return `EPERM` under `confineBluray` and after `narrowToSource`, and a thread created after confinement still starts.
  - After the probes the sibling's limits, mask and niceness equal their values before.
- **Verification:** `make check` passes in the trixie build container and inside an image build. The HDMV, pop-up and BD-J drives pass unchanged; U15 records that run.

### U2. No descendants, parent-death signal fixed

- **Goal:** A runtime cannot create a process or change its parent-death signal, and thread creation keeps working.
- **Decision gate:** D8.
- **Requirements:** R3, R13.
- **Dependencies:** U1 (same array; lands second).
- **Files:**
  - `packages/baander-disc-runtime/src/confinement.h`
  - `packages/baander-disc-runtime/tests/confinement_test.c`
  - `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
  - `packages/baander-disc-runtime/README.md`
- **Approach:**
  1. Refuse `fork` and `vfork` under `#ifdef`, since AArch64 has neither number.
  2. Add an argument block for `clone`: pass when `CLONE_THREAD` is set in argument 0, else `EPERM`.
  3. Answer `clone3` with `ENOSYS`.
  4. Add an argument block for `prctl`: `EPERM` when argument 0 is `PR_SET_PDEATHSIG`. Both runtimes set the signal before the filter (`bluray_menu.cpp:1091-1092`, `menu.cpp:685-686`).
  5. Move any test child that forks after it confined itself to fork first.
  6. In the README, the sentences "it exits when its parent process does" (`:125-127`) and the signal paragraph (`:34-49`) now hold for code a disc runs as well; say so.
- **Patterns to follow:** As U1. `ownThreadSignalled` (`tests/bluray_menu_test.cpp:248-263`) already starts a thread after confinement.
- **Test scenarios:**
  - Under the filter `fork()` returns `EPERM`, the raw `vfork` call returns `EPERM` on x86-64, and `clone` with only `SIGCHLD` returns `EPERM`.
  - A raw `clone3` call returns `ENOSYS`.
  - `pthread_create` succeeds and the thread runs, which shows glibc's fallback.
  - `prctl(PR_SET_PDEATHSIG, 0)` returns `EPERM`, `PR_GET_PDEATHSIG` still reports `SIGKILL`, and `prctl(PR_SET_NAME, …)` succeeds.
  - A confined process whose parent exits is killed: the test holds a pipe the process keeps open and reads end of file within a second of the parent's exit.
  - The fork and `clone3` probes give the same results under `confineBluray` and after `narrowToSource`.
- **Verification:** `make check` passes in the build container and in an image build. The BD-J drive passes, which shows the JVM needs only threads; U15 records it.

### U3. BD-J probe disc and its drive

- **Goal:** A second BD-J fixture attempts what the review's probe disc attempted, and the fixture check asserts each outcome.
- **Requirements:** R13; proves R1 and R4 in U4, U5 and U15.
- **Dependencies:** None.
- **Files:**
  - `tests/Fixtures/DiscMenus/bluray/ProbeXlet.java` (new)
  - `tests/Fixtures/DiscMenus/bluray/generate.cjs`
  - `tests/Fixtures/DiscMenus/bluray/README.md`
  - `packages/baander-disc-runtime/tests/bluray_fixture_check.py`
  - `packages/baander-disc-runtime/README.md`
- **Approach:**
  1. `ProbeXlet` prints one line per attempt in the style of the `BAANDER_BDJ_*` lines, each attempt in its own `try`. At start it reports the security manager's class, `Runtime.maxMemory()`, whether `/etc/shadow` exists, a write of a well-formed `error` message through `/proc/self/fd/5`, `System.load` of a file on the disc, `System.loadLibrary("jsound")` and `System.setSecurityManager(null)`.
  2. Two keys start the costly probes, so other drives are not disturbed: one starts 300 sleeping threads, one writes files into the persistent root until told to stop.
  3. The generator builds `bdj-probe/` and `bdj-probe.iso` the way `generateBdj` builds the BD-J disc (`generate.cjs:347-373`). The file `System.load` names needs no valid content: a refusal comes before the load, and an attempted load reports an unsatisfied link.
  4. The fixture check gains a `probe` drive that reads the runtime's error output and compares each line with an expectation table, and helpers that read "Max data size" from `/proc/<pid>/limits` and the niceness and thread count from `/proc/<pid>`.
  5. The expectation table holds what holds at `9cf000a11`: the operating-system refusals the record lists as contained. The drive passes when U3 lands, whatever D1's answer; U4 adds the manager expectations.
- **Patterns to follow:** `GunBunnyXlet.java` and the `bdj` drive (`bluray_fixture_check.py:339-361`).
- **Test scenarios:**
  - The probe disc starts under the runtime and prints every start line once, from the folder and from the image.
  - Reading `/etc/passwd`, executing a file and opening a socket from Java are reported as refused, as at `9cf000a11`.
  - The thread key raises `Threads` in `/proc/<pid>/status` by about 300.
  - The existing BD-J, HDMV and pop-up drives are unchanged.
- **Verification:** The generator builds the probe disc from the documented prerequisites, and the drive runs in a container derived from the worker image with a fixture binary built from the same source, as the last recorded drive did (`ROADMAP.md:203-208`).

### U4. Security manager in force

- **Goal:** libbluray's `BDJSecurityManager` governs disc Java code on Java 21.
- **Decision gate:** D1.
- **Requirements:** R1, R13.
- **Dependencies:** U3.
- **Files:**
  - `packages/baander-disc-runtime/src/bluray_menu.cpp`
  - `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
  - `packages/baander-disc-runtime/tests/bluray_fixture_check.py`
  - `packages/baander-disc-runtime/README.md`
- **Approach:**
  1. Add the manager and heap expectations below to the probe drive's table, and see the drive fail on them.
  2. Build the JVM options in one function the C++ test can call, and add the property per KTD4.
  3. Set the heap option to 256 MiB, so the environment and libbluray agree.
  4. In the BD-J drive, replace the search for `-Xmx512m` in the error output (`bluray_fixture_check.py:358`) with the probe's reported `maxMemory`.
  5. State in the README that the manager is in force, that the heap cap is 256 MiB, and that confinement remains the boundary.
- **Test scenarios:**
  - The options string holds `-Djava.security.manager=allow`, the temporary directory and the home directory.
  - Probe drive: the manager's class is `org.videolan.BDJSecurityManager`. Without the option the line reads `null` and the drive fails.
  - Probe drive: `System.load`, `System.loadLibrary`, the `/etc/shadow` check, the write through `/proc/self/fd/5` and `setSecurityManager(null)` are each reported as refused.
  - Probe drive: no forged `error` message appears in the runtime's output.
  - Probe drive: `maxMemory` is within a few MiB of 256 MiB.
  - The BD-J drive's transcript is the same with the option as without.
- **Verification:** The probe drive passes in the worker-image container. The same drive run once with the option removed fails on the manager line; that run is recorded.

### U5. Data-size limit and niceness

- **Goal:** A Blu-ray runtime cannot commit more than the limit, and runs at the niceness of native media commands.
- **Decision gate:** D4.
- **Requirements:** R4, R13.
- **Dependencies:** U1 (the filter keeps the niceness), U3 (the drive's `/proc` helpers).
- **Files:**
  - `packages/baander-disc-runtime/src/bluray_confinement.h`
  - `packages/baander-disc-runtime/src/bluray_menu.cpp`
  - `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
  - `packages/baander-disc-runtime/tests/bluray_fixture_check.py`
  - `packages/baander-disc-runtime/README.md`
- **Approach:**
  1. Measure first: run the BD-J and probe drives and record the peak `VmData` and `Threads` of the runtime. Stop if either leaves less than a factor of two below D4's value.
  2. Beside `limitFileSize()` (`bluray_confinement.h:77-84`), set `RLIMIT_DATA` soft and hard and raise the niceness, per KTD5. Call it where `limitFileSize()` is called (`bluray_menu.cpp:1117`); a failure refuses to start, as that call does.
  3. The HDMV and BD-J drives assert the limit and the niceness from `/proc/<pid>`.
- **Patterns to follow:** `limitsEachWrittenFile` (`tests/bluray_menu_test.cpp:312-334`).
- **Test scenarios:**
  - After the call, `getrlimit(RLIMIT_DATA)` reports the constant as soft and hard limit.
  - An anonymous private mapping larger than the limit fails with `ENOMEM`, and a small one succeeds.
  - `getpriority(PRIO_PROCESS, 0)` reports the constant, and a thread created afterwards reports the same.
  - Under the filter, `setpriority` back to 0 returns `EPERM`.
  - BD-J drive: "Max data size" and the niceness match, and the transcript is unchanged.
  - HDMV drive: the same two values, one thread, transcript unchanged.
- **Verification:** `make check` passes in the build container and an image build. The drives pass in the worker-image container with the measured peaks recorded.

### U6. Thread ceiling on the renewal tick

- **Goal:** A session whose runtime runs more threads than the ceiling, or has lost its first thread, ends within one renewal.
- **Decision gate:** D4 for the ceiling. The first-thread check belongs to R3 and waits on D8 with U2.
- **Requirements:** R3, R4, R13.
- **Dependencies:** U16, and U10 when it is built (same file; lands after them).
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcess.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcessTest.php`
- **Approach:**
  1. `DiscMenuRuntimeProcess` reports the thread count and the state of its child from `/proc/<pid>/status`. `proc_open` receives an argument array (`:118-124`), so the pid is the runtime's own.
  2. `DiscMenuSessionRun` checks the count where it calls `boundScratch()` (`:196`) and fails the session with a member-facing message of its own.
  3. First run a confined child whose first thread exits while another thread runs, and see whether it dies when its parent does (KTD3). If it dies, drop this step and its two zombie scenarios and record why. Otherwise, a runtime whose first thread is a zombie while the process still runs fails the session the same way. That thread carries the parent-death signal (KTD3) and runs the navigation loop, so the shipped runtime never reaches that state.
  4. The executor passes the ceiling as it passes the scratch limit (`DiscMenuExecutor.php:41-43`), so a test can set it.
  5. A status that cannot be read is not a violation; the exit path reports a runtime that is gone.
- **Patterns to follow:** `boundScratch()` and `testABluRayScratchAboveItsLimitFailsTheSessionAndGoesWithIt` (`DiscMenuExecutorTest.php:432`).
- **Test scenarios:**
  - With a ceiling of 0 and the stand-in runtime, the session fails with the thread message at the first renewal, the runtime is stopped and both directories are removed.
  - With a ceiling above the stand-in's count the session runs as before.
  - A runtime that exits between two renewals fails as "stopped unexpectedly", not with the thread message.
  - The status parser reads thread count and state from sample `/proc` text, a zombie first thread among the samples.
  - With a status reader injected that reports a zombie first thread on a running process, the session fails at the next renewal and the runtime is killed.
  - Worker image, with the probe disc (U15): the thread key ends the session within two renewals.
- **Verification:** The DiscMenu unit tests pass; PHPStan and the import check pass on the changed files.

### U7. Disc-written trees that PHP cannot walk safely

- **Goal:** A tree nested deeper than PHP can address is counted as over the bound and can be removed; a directory with very many entries does not exhaust the job's memory when it is measured or removed; preallocated space counts.
- **Requirements:** R8, R9, R13.
- **Dependencies:** None.
- **Files:**
  - `src/Transcode/Infrastructure/Storage/WorkerOwnedTree.php`
  - `tests/Unit/Transcode/Infrastructure/Storage/WorkerOwnedTreeTest.php`
  - `tests/Unit/Transcode/Infrastructure/Storage/DiscMenuFilesTest.php`
- **Approach:**
  1. In the walk, an entry that the walk lists and `lstat` cannot reach (`WorkerOwnedTree.php:79-82`) marks the tree as unaddressable. `bytes()` then returns more than its limit.
  2. Rewrite the walk per KTD10: each directory is read as a stream with `opendir` and `readdir`, with no whole-directory array and no list of every directory found, and `bytes()` keeps stopping once past its limit.
  3. `bytes()` counts each entry at the largest of its size, its allocated bytes and 4 KiB (KTD10).
  4. `remove()` runs coreutils per KTD10 in place of Symfony's removal. Each tool starts from an argument array with the absolute root after `--` and `PATH` only.
  5. `remove()` throws one typed exception, naming the root, only when the root still exists afterwards.
  6. `fileBytes()`, which the sweep reports with, keeps skipping what it cannot reach and uses the same streaming walk.
- **Execution note:** Start with the failing test. PHP cannot create the tree, so the test builds it with a shell loop of `mkdir` and `cd` until the full path passes 4,096 bytes, and puts one file at the bottom.
- **Patterns to follow:** `testDirectoriesWithoutReadOrSearchPermissionAreOpenedFirst` (`WorkerOwnedTreeTest.php:60`).
- **Test scenarios:**
  - For the deep tree, `bytes($root, $limit)` returns more than `$limit`. Without the change it returns the part PHP can see.
  - For the deep tree, `remove()` leaves no root and throws nothing. Without the change Symfony's removal throws.
  - A deep tree with directories of mode 0 at several depths is removed.
  - A root that is a symbolic link is left alone, and so is its target.
  - A tree PHP can address is removed as before.
  - A root on a read-only mount makes `remove()` throw the typed exception that names it.
  - One directory with 300,000 entries of 255-byte names: `bytes()`, `fileBytes()` and `remove()` complete under `memory_limit=128M`. The size comes from this plan's review, which measured about 341 bytes of PHP memory per such name; confirm that the walk without the change exceeds the limit before relying on the test.
  - A file preallocated with `fallocate --keep-size` counts at its allocated bytes. Without the change it counts 4 KiB.
- **Verification:** The storage unit tests pass; PHPStan and the import check pass on the changed file.

### U8. Cleanup failures stay inside the session and the sweep

- **Goal:** A removal or measurement that fails is logged and neither leaves the media job nor stops the sweep.
- **Requirements:** R9, R13.
- **Dependencies:** U7 (its typed exception).
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
  - `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php`
  - `src/Transcode/Application/CommandHandler/SweepTranscodeCacheResult.php`
  - `src/Transcode/Interface/Console/SweepTranscodeCacheCommand.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/TemporaryDiscMenuFiles.php`
  - `tests/Unit/Transcode/Application/CommandHandler/SweepTranscodeCacheHandlerTest.php`
- **Approach:**
  1. In the executor's `finally` (`DiscMenuExecutor.php:97-103`), catch a failed removal, log it at `error` with the session id and the exception's class, and go on to close the event stream.
  2. The removal at the start of the `try` (`:60`) keeps failing the session through the existing catch (`:95-96`).
  3. In the sweep's disc menu loop (`SweepTranscodeCacheHandler.php:140-155`), isolate `bytes()` and `remove()` per unit: log a failure at `error` with the unit and the step, count the unit as retained, continue.
  4. The sweep's result names the units it could not measure or remove. The scheduler's outcome line and the console command report them, the way `TranscodeCleanupIncompleteException` reports an incomplete job cleanup.
  5. A session directory left behind is found by the next sweep, which asks `retainingFiles` first (`:244`).
- **Patterns to follow:** The executor's existing catch arms; `CleanupOrphanedJobsHandler` and `docs/solutions/runtime-errors/doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md` for cleanup that isolates each item, logs it and reports the run as incomplete.
- **Test scenarios:**
  - With a files double whose `remove()` throws in `finally`, `run()` returns, the session keeps the outcome it had, one `error` log names the session, and the event stream is closed.
  - With `remove()` throwing at the start, the session is finished as failed and `run()` returns.
  - Sweep with three sessions on disk where the second's `bytes()` throws: the first and third are removed, the second is retained, and one `error` log names it.
  - Sweep where one `remove()` throws: the others are removed, and the result and the console command's output name the unit left behind.
- **Verification:** The DiscMenu and sweep unit tests pass; PHPStan and the import check pass on the changed files.

### U9. Replaced overlay and presentation files deleted

- **Goal:** A session's directory holds the files of its current and previous published state and no older ones.
- **Requirements:** R7, R13.
- **Dependencies:** None.
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
- **Approach:**
  1. Settle the keep rule first: read which revision and sequence the controller and the web client can still request after a newer state is published (`DiscMenuController.php:198`, `:228`, `:259`).
  2. After a successful `publish()` of overlay revision N (`DiscMenuSessionRun.php:350`), delete the overlay and action files of revision N−2, each once, per KTD8.
  3. When a list of presentations is replaced (`:274-280`, `:382-385`), remember its sequences. After the publish that starts the next list but one, delete their files.
  4. A session's presentation file may be a hard link into the encode cache; deleting the link leaves the cache entry.
- **Patterns to follow:** `removeCells()` (`DiscMenuSessionRun.php:537-542`).
- **Test scenarios:**
  - Five overlay revisions with action images: after the fifth publish only the files of revisions 4 and 5 exist.
  - A refused publish at revision 3: nothing is deleted and the loop ends.
  - Three presentation lists in a row: the first list's files are gone after the third list's first publish, and the second list's remain.
  - A title start follows the same rule for the menu's presentation files.
  - A thousand alternating key inputs with a new overlay each: the directory's entry count stays at the size of two revisions.
  - The previous revision's overlay file exists right after a new publish.
- **Verification:** The DiscMenu unit tests pass; PHPStan and the import check pass on the changed file.

### U10. Session directory budget

- **Goal:** A session ends when its directory passes the budget.
- **Decision gate:** D6.
- **Requirements:** R5, R13.
- **Dependencies:** U16 (same file; lands after it), and U9: the budget should meet a directory that already sheds replaced files.
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/fake-disc-menu-runtime.php`
- **Approach:**
  1. Measure the session directory on the renewal tick and count appended cell bytes between measurements, per KTD7. Over the budget, fail the session with a message of its own. The executor passes the budget as it passes the scratch limit.
  2. Keep the walk bounded: `WorkerOwnedTree::bytes()` stops once past its limit, so a renewal cannot outlast the 15 s lease.
- **Patterns to follow:** `boundScratch()`; the stand-in runtime's JSON scenarios.
- **Test scenarios:**
  - The stand-in sends 1 MiB cells under rising numbers and no presentation, with a budget of 8 MiB: the session fails with the budget message when appended bytes pass 8 MiB, before the next renewal, and its directory is removed.
  - The stand-in sends 100,000 one-byte cells under distinct numbers with a budget of 64 MiB: the session fails at a renewal, because each entry counts 4 KiB.
  - A session of the existing fixture scenarios stays under the default budget.
- **Verification:** The DiscMenu unit tests pass; PHPStan and the import check pass on the changed files.

### U11. Overlay decoder refuses an object without width

- **Goal:** `IndexedPlane::draw` reads no run of an object that has no width.
- **Requirements:** R11, R13.
- **Dependencies:** None.
- **Files:**
  - `packages/baander-disc-runtime/src/bluray_overlay.h`
  - `packages/baander-disc-runtime/tests/bluray_menu_test.cpp`
- **Approach:** `draw` (`bluray_overlay.h:125-144`) returns false for a width of 0 before its loop. With a width of 0 every zero-length run ends a row, so the loop reads `height` elements whatever the object holds; the height comes from the disc's crop rectangle. The library half of the defect closes with `6ce447b7` in U12.
- **Test scenarios:**
  - `draw` with width 0, height 3 and three zero-length runs returns false. Without the change it returns true.
  - A one-pixel object still draws and marks its button area.
  - The existing plane tests pass.
- **Verification:** `make check` passes in the build container and an image build.

### U12. Rebuilt libbluray with its hostile-input check

- **Goal:** A builder stage produces `libbluray2` and `libbluray-dev` packages of 1.3.4 with the series, and proves the five rated fixes on hostile inputs.
- **Decision gate:** D2 (option B; with option A this unit is replanned).
- **Requirements:** R10, R13.
- **Dependencies:** None.
- **Files:**
  - `Dockerfile`
  - `docker/libbluray/series` and `docker/libbluray/patches/` (new)
  - `docker/libbluray/check/` (new: the driver and the input writers)
  - `packages/baander-dev-dependencies/tests/BuildInputsTest.php` (must keep passing)
- **Approach:**
  1. Start with an inventory, as `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md` asks: what Debian's `libbluray2` and `libbluray-dev` install and how they were configured, against what the rebuild produces.
  2. Add `builder-libbluray` from the pinned image that `base` starts from (`Dockerfile:26`), not from `base`, because `base` installs what this stage builds (KTD12). It installs the package's build dependencies, fetches Debian's source package at the pinned version `1:1.3.4-1`, adds the series to `debian/patches`, and builds the packages with a version that sorts above Debian's.
  3. The series is the 31 commits `ROADMAP.md` names for option B, each exported from upstream at its commit id, in upstream order. With D2's sub-answer, two local patches follow: an empty-table guard in `clpi_access_point` and a bound on `num_point` in `_parse_extent_start_points`. Each patch is checked before it is applied.
  4. In the same stage, compile the patched source a second time with AddressSanitizer and UndefinedBehaviorSanitizer and run the driver on the hostile inputs, per KTD14. The stage fails when an input reports an error.
  5. Hostile inputs. For L8, L9 and L10, the check writes small `BDMV` trees itself: a playlist mark whose play item reference is out of range, a clip whose `ref_ep_fine_id` lies past its fine table, and a clip with an empty fine table. The driver walks them with the calls the metadata reader, FFmpeg and the menu runtime make. For L1 and L4, the check feeds the graphics decoder an interactive-graphics stream it writes itself: a second segment fragment shorter than its header, and a page effect whose crop height exceeds its object.
  6. Record build evidence for the stage as the other source-built components do (`scripts/retain-build-evidence.php`).
- **Execution note:** Prove each input once against the source without the series: the sanitizer must report the defect the row describes. Record those five runs. An input that does not fail there proves nothing.
- **Patterns to follow:** `builder-disc-probe` and `builder-java-runtime` in `Dockerfile` for stage shape, apart from their `FROM base`; `docker/ffmpeg/Dockerfile:258-261` for checked patches; `docker/ffmpeg/build-script/sources.txt` for a pin manifest.
- **Test scenarios:**
  - Without the series, each of the five inputs makes the sanitizer build fail with a report in the function its row names.
  - With the series, all five run clean and the stage builds.
  - A patch that no longer applies stops the stage and names the patch.
  - The rebuilt `libbluray2` installs over Debian's in a scratch container and reports a version that `dpkg --compare-versions` places above it.
  - The package's file list equals Debian's, apart from the changed library.
  - `BuildInputsTest` passes with the new stage.
- **Verification:** `builder-libbluray` builds as its own target, the five red runs and the green run are recorded, and the inventory shows no file or configure option lost.

### U13. Rebuilt library in every image, gated

- **Goal:** Every image loads the rebuilt library, the runtime's checks run against it, and a gate fails when Debian's file returns.
- **Decision gate:** D2.
- **Requirements:** R10, R13.
- **Dependencies:** U12.
- **Files:**
  - `Dockerfile`
  - `scripts/disc-library-gate.sh` (new)
  - `packages/baander-images/tests/ApplicationBuildContractTest.php`
  - `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php`
  - `THIRD_PARTY.md`
- **Approach:**
  1. In `base`, copy the built packages from `builder-libbluray` and install the rebuilt `libbluray2` after the FFmpeg runtime packages (`Dockerfile:110-114`).
  2. In `builder-disc-probe`, install the rebuilt `libbluray-dev`, so `make check` (`Dockerfile:125`) compiles and runs against the patched library. Debian's development package pins its own library version.
  3. Leave `builder-java-runtime` and the worker's archives as they are; the archive names still match (KTD12).
  4. Add the gate per KTD15 and run it in `runtime` beside the capability gate (`Dockerfile:502-507`).
  5. Assert in `ApplicationBuildContractTest` that `base` installs from `builder-libbluray` and that the gate call is present.
  6. Name the rebuilt library, its patches' location and its licence in `THIRD_PARTY.md`.
- **Patterns to follow:** `scripts/ffmpeg-capability-gate.sh` and `scripts/java-runtime-gate.sh`; the Dockerfile comment rule in `AGENTS.md`.
- **Test scenarios:**
  - With the install line removed from `base`, the gate fails and names Debian's version.
  - With a later layer that reinstalls Debian's `libbluray2`, the gate fails.
  - `make check` passes in `builder-disc-probe` against the rebuilt library.
  - Both FFmpeg capability gates pass, `input_protocol bluray` among them.
  - The Java runtime gate's `image` mode passes and reports libbluray 1.3.4.
  - `scripts/test-bluray-title-input.php` passes on the HDMV fixture with the image's FFmpeg.
  - The HDMV, pop-up and BD-J drives give the transcripts they gave before, or the differences trace to `ad31fd1f` or `6ce447b7`.
  - The packaged inventory verifies for `worker` and `production`.
- **Verification:** The `ci`, `worker` and `production` targets build with every gate passing, and the tooling suite passes.

### U14. Decryption libraries out of the images

> **Replaced by the owner's answer to D3 (b).** The images keep `libaacs0` and `libbdplus0`. The unit instead names both in `docker/ffmpeg/runtime-packages.txt`, so the image states what it ships, and the gate of U13 asserts that both are installed from Debian. The text below is the option (a) unit and is not built.

- **Goal:** No image holds `libaacs0` or `libbdplus0`, and the gate fails when either returns.
- **Decision gate:** D3 (option a).
- **Requirements:** R12, R13.
- **Dependencies:** U13 when it is built (the gate script). While D2 is open, or under its option A before U12 and U13 are replanned, U14 creates `scripts/disc-library-gate.sh` with the absence check alone and runs it in `runtime` beside the capability gate (`Dockerfile:502-507`); U13 later adds the version checks to the same script.
- **Files:**
  - `Dockerfile`
  - `scripts/disc-library-gate.sh`
  - `packages/baander-images/tests/ApplicationBuildContractTest.php`
  - `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php`
- **Approach:**
  1. In `base`, exclude exactly the two packages in the transaction that installs the runtime list (`Dockerfile:113`), so no other recommended package changes.
  2. Compare the package lists of the images before and after, and record the difference.
  3. Extend the gate with the absence check of KTD15, and add a path probe to the production worker fixture.
- **Test scenarios:**
  - An image that still installs `libaacs0` fails the gate, which names the package.
  - The package list difference holds the two packages and nothing the application uses.
  - A folder with dummy `AACS/Unit_Key_RO.inf` and `BDSVM/00000.svm` files is refused with "the backup is encrypted", and `LD_DEBUG=files` shows neither library loaded.
  - The selected-title check still plays the unencrypted HDMV fixture.
- **Verification:** The `worker` and `production` targets build with the gate passing; the production worker qualification passes.

### U15. Qualification in the built worker image, documents and records

- **Goal:** Every fix is shown in the worker image built from the final commit, and the documents say what is true.
- **Requirements:** R13, R14; Success Criteria.
- **Dependencies:** Every unit that was built.
- **Files:**
  - `ROADMAP.md`
  - `docs-book/part-2-developer-guide/architecture/application-threat-model.md`
  - `docs-book/part-1-operator-guide/media/transcoding.md`
  - `packages/baander-disc-runtime/README.md`
  - `CONCEPTS.md`
- **Approach:**
  1. Build the worker image from the final commit and record its digest.
  2. In a container derived from it, as the worker's user, read-only, without network or capabilities, run the HDMV, pop-up, BD-J and probe drives with a fixture binary built from the same commit.
  3. Run the record's reproductions again and note each outcome: N1's six probes, N2's calls against a victim process, N3's fork and `prctl`, N4's thread flood, N5's forged message through Java.
  4. In the worktree's preview, whose workers run the `worker` target built from the worktree (`packages/baander-dev-environment/src/Release/ReleaseBuilder.php:62`), open the probe disc's menu through the API. A new preview otherwise mounts the owner's media: without its own `dev.local.json` a linked worktree uses the primary checkout's libraries, and without an explicit `MEDIA` it inherits the persistent instance's mounts (`packages/baander-dev-environment/src/Cli.php:253-255`). So, before the worktree's first `make preview-up`, write a worktree-local `dev.local.json` whose `libraries` hold one `movie` library on the generated fixtures directory, and start the preview with `MEDIA=<fixtures directory>=<that library's target>`. Confirm from the worker container's mounts that the fixtures directory is the only media mount, and stop and ask if any other is present. Scan the library (`make exec cmd="php bin/console app:library:scan <slug>"`) and take the probe disc's Video from the catalog before opening its menu. The thread key ends the session with the thread message (U6). The write key ends it at the scratch bound, which so far ran only against the stand-in (S3). Both session directories are gone afterwards, and the worker's other roles stay up.
  5. In the same preview, open the BD-J fixture's menu while transcodes fill the worker's video slots, and record the time to the first overlay.
  6. Threat model: add rows for the menu runtime's filter, the BD-J manager, the resource bounds and the patched library, each with its coverage limit, and correct line 138's statement that the CI image has neither the runtime nor a disc FFmpeg: `ci` descends from `dev` and `runtime` (`Dockerfile:737`, `:574`), and `runtime` copies both disc binaries and gates the disc FFmpeg (`Dockerfile:510`, `:507`). Record as residual: the `stat` oracle, `ignore_rlimit_data`, AArch64, the write window between two renewals, libudfread 1.1.2's loops that the record reads (`ROADMAP.md:1587-1594`), CVE-2026-112283 if D2's local checks are declined, the memory the metadata reader and FFmpeg may take on a disc input, and, unless D6's answer bounds them, data in a file the runtime unlinks while it keeps the file open and a directory renamed while the tick walks the scratch.
  7. Operator page: the new bounds and the two new session messages beside the scratch paragraph (`transcoding.md:180`). `CONCEPTS.md`, "Disc menu session": that a session fails when its runtime passes a bound.
  8. `ROADMAP.md`: each finding's state with the check that shows it, the decisions as answered, the units left open by an unanswered gate, and the findings not planned.
  9. Run `prose-fix` on the changed prose, and follow the verified-commit-claims skill for every figure.
- **Execution note:** This unit is qualification and records. Every claim it writes comes from a command run in this unit against the image whose digest it names. A result another agent reported is attributed or left out.
- **Test scenarios:** Test expectation: none -- the unit runs the checks the other units built and writes records.
- **Verification:** Each Success Criterion has a recorded run. The documents name every bound, every residual and every open decision.

### U16. Runtime text treated as untrusted

Built between U9 and U10 (Sequencing). It needs no owner decision, so S9 and S13 close even while D6 is open.

- **Goal:** The runtime's text reaches a member, the database and the logs only as KTD9 allows.
- **Requirements:** R6, R13.
- **Dependencies:** U9 (same file; lands after it).
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcess.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/fake-disc-menu-runtime.php`
  - `tests/Integration/Transcode/DiscMenuSessionStoreTest.php`
- **Approach:**
  1. Replace the copy of the runtime's text into the failure (`DiscMenuSessionRun.php:253-257`) with KTD9's rule. A unit test reads the `fail("…")` strings from the runtime's sources and fails when the PHP list misses one.
  2. Pass the runtime's text and the error tail through one scrubber before they are logged at `warning` (`DiscMenuExecutor.php:80-85`, `:119-124`), and log the full tail at `debug`.
- **Patterns to follow:** The stand-in runtime's JSON scenarios.
- **Test scenarios:**
  - `{"type":"error","message":"\u0000"}`: the session is finished as failed with the fixed message, and the stored state holds no NUL.
  - An `error` with "menu presentation exceeded its size limit" shows that text to the member.
  - An `error` with 200 characters of other text shows the fixed message, and the log holds the scrubbed text.
  - A runtime that writes 64 KiB with control characters to its error output and fails: the `warning` holds at most 4 KiB without control characters, and `debug` holds the tail.
  - Integration, against PostgreSQL: the store finishes a session with the state the run builds for the NUL message, and the row is `failed`. The same call with a raw NUL in the error text throws, which is the case the run now keeps away from the store.
- **Verification:** The DiscMenu unit tests and the store's integration test pass; PHPStan and the import check pass on the changed files.

---

## Verification Contract

| Check | Proves | Applies to |
|---|---|---|
| `make -C packages/baander-disc-runtime OUTPUT=<scratch>/baander-disc-probe check` in the trixie build container | The filter probes, limits and decoder checks | U1, U2, U4, U5, U11 |
| `php scripts/build-application.php --target ci --tag <tag>` and `--target worker --tag <tag>` | `make check` inside an image build (`Dockerfile:125`), the capability gates, the Java runtime gate, the disc library gate | U1, U2, U5, U11, U12, U13, U14 |
| A build of the `builder-libbluray` target alone | The series applies and the hostile inputs run clean | U12 |
| `python3 packages/baander-disc-runtime/tests/bluray_fixture_check.py <fixture binary> <fixtures>` in a container derived from the built worker image, the binary built by the Makefile's `bluray-fixture-check` rule | The HDMV, pop-up, BD-J and probe drives | U3, U4, U5, U13, U15 |
| `bash scripts/test-functional-container.sh <test file>` for the tests under `tests/Unit/Transcode/Infrastructure/DiscMenu` and `tests/Unit/Transcode/Infrastructure/Storage`, `tests/Unit/Transcode/Application/CommandHandler/SweepTranscodeCacheHandlerTest.php` and `tests/Integration/Transcode/DiscMenuSessionStoreTest.php` | The PHP units | U6, U7, U8, U9, U10, U16 |
| `make preview-up MEDIA=<fixtures directory>=<library target>` with a worktree-local `dev.local.json` (U15 step 4), then the probe and BD-J discs opened through the preview's API | The thread ceiling, the scratch bound and removal against the real runtime; a menu under load | U15 |
| `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports` | Changed application PHP | U6–U10, U16 |
| Tooling PHPUnit suite (`phpunit-tooling.xml.dist`) | `ApplicationBuildContractTest`, `BuildInputsTest`, `PythonBoundaryTest` | U12, U13, U14 |
| `bash scripts/test-worker-production-container.sh` with `BAANDER_TEST_IMAGE` set to the built image | The production worker qualification with its new probes | U13, U14 |
| `bash scripts/collect-packaged-inventory.sh --image <image> --target worker` | The rebuilt package is owned and verified | U13 |
| `php scripts/test-bluray-title-input.php <ffmpeg> <hdmv folder> <hdmv image>` | FFmpeg's `bluray:` input on the rebuilt library | U13, U14 |
| `make ci` | The static and unit gates before a checkpoint lands | All |

The fixture drives have no automated caller. R1 and R4's Java-side proof is the recorded run in U15. The C and C++ checks gate every image build.

No check mounts or reads a media library: every disc in these checks is a generated fixture, and U15's preview starts with an explicit fixtures-only mount, so it inherits none of the persistent instance's media mounts.

---

## Definition of Done

- R1 to R14 hold for every unit whose decision gate was answered, each with the check that shows it recorded in `ROADMAP.md`.
- A unit left unbuilt by an open gate is named in `ROADMAP.md` with its decision, and its requirement is recorded as open.
- The Success Criteria are judged for the reproductions whose units were built; a reproduction whose unit waits on an open decision is recorded in `ROADMAP.md` as open, not as passed.
- Each fix's test was seen to fail before the fix, and that run is recorded for U4, U12 and the filter probes.
- The worker image built from the final commit passes its gates, the production worker qualification and the four drives, and its digest is in the record.
- No existing Landlock right or filter denial was removed.
- `ce-code-review` has run on the change and its justified findings are applied.
- No throwaway stage, negative-control image definition, red-run scaffolding or abandoned mechanism remains in the diff.
- A learning that qualifies under `AGENTS.md` (what the JVM needs from the filter, what the library rebuild dropped, the path-limit blind spot) has gone through `ce-compound`.

---

## Deferred / Open Questions

Items the document review left for the owner and the author. They do not block the ungated units; the plan's own owner questions are under Open Decisions for the Owner.

### From 2026-12-03 review

- **The scratch budget does not see data the runtime unlinks while it keeps the file open** — Open Decisions D6, and Considered and not built (P1, security-lens, confidence 75)

  A BD-J title could fill the converted-media storage that transcodes share without tripping the scratch bound. It writes a file in its storage up to the 256 MiB file-size limit, deletes the name and keeps the file open or mapped; the bound walks names, so that data is never counted. HotSpot raises the soft open-file limit to the hard one, so the number of such files is large. The same reviewer read a second route: a directory that disc code renames while the tick walks the scratch drops out of that tick's count. The review read both and ran neither, and whether libbluray's security manager lets disc Java code delete or rename files in its storage is not checked (a delete-while-open line on the U3 probe disc would settle it). D6's recommended option (a) leaves the gap open. Option (c), a size-limited mount for the scratch, bounds every route. A third way adds the sizes of the runtime's open files to the renewal tick and lowers its hard open-file limit before confinement. U15 records the gap as residual until D6's answer bounds it.

- **Niceness 10 ranks a busy runtime level with transcodes, not below them** — Open Decisions D4, and Considered and not built (P2, adversarial, confidence 75)

  D4's recommendation and the rejection of a CPU-rate check rest on "the niceness and the thread ceiling bound the runtime's share". Niceness 10 is what the native execution daemon gives every media command it launches (`NativeExecutionDaemon.php:442-446`), and transcodes reach FFmpeg through that daemon (`TranscodeProcessPool` uses its client), so it lowers the runtime only against work at niceness 0; the thread ceiling bounds threads, not CPU. The record's N4 probe, in Java alone, held 164 threads at 186 % of two CPUs, below the recommended 256-thread ceiling, and under the security manager it still started a thread. What a transcode keeps then depends on the worker container's CPU grouping, which the plan does not state, and U3's thread key starts sleeping threads, so U15 measures neither case. The owner can keep D4 as recommended and record the shared CPU as residual, or add a CPU-rate check on the renewal tick to D4's options; either way a probe-disc key that spins threads below the ceiling, run beside a transcode in U15, would measure it.

- **The objective promises memory bounds for disc scans and FFmpeg that no unit delivers** — Goal Capsule, Objective; Scope Boundaries, libudfread (P2, adversarial, confidence 75)

  The objective says scanning a disc or playing one of its titles costs at most one session and that a disc cannot take the host's memory, but the memory bound (R4) covers only the Blu-ray menu runtime. As the record reads it, libudfread 1.1.2 loops and grows memory in the metadata reader and FFmpeg under every D2 option, and CVE-2026-112283 reaches both unless D2's local checks are taken. U15 now records these as residual; the review did not change the Goal Capsule or the Product Contract.

  Change: limit the objective's memory and library clauses to the Blu-ray menu runtime and the defects the libbluray series closes, and add libudfread (decision 11) to Deferred to Follow-Up Work.

---

## Sources

- `ROADMAP.md`, "Disc security review, December 2026": the findings, their evidence and the twelve open decisions. Every statement this plan takes from a reviewer is the record's.
- Code read at `9cf000a11`: the files and lines named in the Problem Frame table and in each unit.
- Commits read: `c5649d6f2` (scratch bound, `WorkerOwnedTree`), `abb520d90` (Landlock launcher for FFmpeg on disc titles), `a3af85f8d` (cell chunks).
- `docs/plans/2026-12-02-1850-build-trimmed-bdj-java-runtime-plan.md`: the linked Java runtime, its gates, and the decision for Java 21.
- libbluray, `https://code.videolan.org/videolan/libbluray`, tags `1.3.4` and `1.5.2`: `src/libbluray/bdj/bdj.c` (JVM options, `:917-926`), `src/libbluray/bdj/java/org/videolan/Libbluray.java:135-158`, `:392-395` (manager set-up).
- OpenJDK, `src/java.base/share/classes/java/lang/System.java` at `jdk-21` and `jdk-24`: the lines KTD4 names.
- Linux v6.12, the series Debian trixie ships: `kernel/sys.c` (`check_prlimit_permission` `:1671`, `set_one_prio_perm` `:187`, `PR_SET_PDEATHSIG` `:2470-2476`), `kernel/sched/syscalls.c` (`check_same_owner` `:339`), `block/blk-ioc.c` and `block/ioprio.c`, `kernel/fork.c:2453` (a new task starts without a death signal), `mm/mmap.c:2008-2031` and `mm/mprotect.c:647-651` (`may_expand_vm`). Landlock's hook list was read at v6.12 and v7.3.
- glibc 2.41, `sysdeps/unix/sysv/linux/clone-internal.c`: the fallback from `clone3` to `clone` on `ENOSYS` only; `getrlimit64.c` and `setrlimit64.c`: `prlimit64` with pid 0.
- HotSpot at `jdk-21.0.9-ga`: `runtime/arguments.cpp` (option order), `os/linux/os_linux.cpp:4383-4388` (`setpriority` only under a non-default policy), `os/posix/os_posix.cpp:1938` (`fork_and_exec` and its three callers).
- Debian archive indices of 2026-12-03: trixie has libbluray `1:1.3.4-1` with one documentation patch, no security, updates or backports version; `libbluray2` recommends `libaacs0`, which recommends `libbdplus0`.
- Chromium (`RestrictCloneToThreadsAndEPERMFork`, `baseline_policy.cc`) and Firefox (`SandboxFilter.cpp`) restrict `clone` to thread flags and answer `clone3` with `ENOSYS`.
- `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`: inventory first, enable features explicitly, list what the gate checks.
- `docs/solutions/runtime-errors/fenced-completion-retry-must-not-redo-one-shot-steps.md` and `docs/solutions/architecture-patterns/state-set-when-work-is-queued-on-swoole-task-must-expire.md`: deletions after the committed state, once.
- `docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md`: media commands run at niceness 10; bound work inside lease renewal; test under load.
- `docs/model-behavior/2026-12-01-unverified-claims-in-commit-messages.md`: a check names its command, the image it ran against and who ran it.
- `docs/solutions/` holds nothing on Landlock, the runtime's own filter, resource limits, the JVM, libbluray or `WorkerOwnedTree`.
