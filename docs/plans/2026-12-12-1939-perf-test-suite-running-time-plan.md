---
title: Test-suite running time - Plan
type: perf
date: 2026-12-12
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Test-suite running time - Plan

## Goal Capsule

- **Objective:** A push to `master` or a pull request gets its complete CI verdict about one hour after its run starts on GitHub instead of about four. The time a run waits in the queue behind earlier runs does not change. A complete verdict means every check ran to a pass or a failure and the backend tests produced one merged coverage report. Locally, `make ci` gives the same verdict in less time. The constraints that must keep holding are R1 to R4: the same tests, the same covered lines, Xdebug.
- **Means:** `quality-gate` is split into parallel jobs that share one image build, and the backend lanes are sharded across jobs and merged into one coverage report (KTD6, KTD5). Per-file coverage overhead is cut (KTD2, KTD3), and four duplicate runs are removed with the user's consent (Key Decisions).
- **Authority:** the Key Decisions the user settled override the R-IDs; R-IDs override KTDs; units override neither. `AGENTS.md` applies throughout.
- **Execution profile:** each unit lands on `master` as its own verified commit and is pushed to `origin` and `baander-github`, with no pull requests (`AGENTS.md`). Phase B's units are the exception: they are committed locally in order and land together, still as separate commits, once the phase B comparison has passed. Phases A to E run in order. Within a phase, workers may take units whose files do not overlap; the lead integrates the shared files (`.github/workflows/ci.yaml`, `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `Makefile`, `ROADMAP.md`).
- **Stop conditions:**
  - `scripts/compare-backend-runs.php` reports an identity, executable-line or covered-line difference that the unit cannot trace to a consented duplicate removal: stop phase B and report the difference.
  - The first landing of U13 shows that a forge cannot hand the images to a consumer job: stop before moving checks into parallel jobs and report the measurements.
  - A change would remove or narrow a capability beyond the four consented duplicates: ask first.
- **Finishing:** this session implements the units through `ce-work`, lands them and pushes them. GitHub and Forgejo run results are checked at later checkpoints, not awaited.

---

## Product Contract

### Summary

The plan cuts the critical path of Baander's CI from about four hours to about one hour on GitHub, and shortens `make ci`. First it makes every check reach a verdict: the backend step gets the budget it needs, and the tooling step gets past its failing dependency checks. Next it removes the per-file static analysis that dominates coverage lanes and balances the stack lanes by measured duration. It then removes the four duplicate runs the user approved and runs the tooling suite in parallel. Finally it splits `quality-gate` into parallel jobs that share one image build, with the backend lanes spread over shard jobs and merged into one coverage report.

### Problem Frame

`quality-gate` runs about sixty checks one after another in one job. On GitHub's 4-vCPU runner that job takes about four hours (runs 48905100046 and 48953720595). `master` pushes queue behind each other: run 48905100046 was created at 00:21 and started at 03:25.

Two checks currently give no verdict:

- **Backend coverage.** "PHPUnit with coverage" stops at the coordinator's default 3,600 s budget. Run 48953720595 ended with exit 124 after 3,656 s, so CI has no backend verdict.
- **PHP tooling.** "PHP tooling regressions" runs under `sh -e` and fails at `check:php-dependencies:local` before reaching PHPUnit. The step has failed this way since 2026-12-03 for three reasons:
  - the Dockerfile has two `FROM php:` lines since `2ea76dc13`;
  - `8dee11a61` changed two forked Swoole bundle files without updating their inventory hashes;
  - the preset image defaults `presetGateway` and `presetRedis` are not pinned by digest.
  As a result, the tooling PHPUnit, PHPStan, architecture and format commands have not run in CI since then. "Python-free workflow contracts" fails too, on the same pin finding inside the tooling suite.

Research agents in this session measured where the time goes; the figures below are theirs and were not rerun by the plan author:

- **Coverage lanes.** A fresh PHPUnit worker spends 2.3 to 3.3 s per test file with Xdebug, against 0.22 to 0.30 s without coverage. Each fresh worker warms the static-analysis cache over all 3,183 source files and then seeds every file it did not load as uncovered.
- **Stack lanes.** Files go to the stack lanes round-robin in path order, so one lane runs long while others wait.
- **Tooling suite.** Each tooling run is serial: about 43 min in the CI runtime (the last passing run took 2,562 s) and about 50 min in the Python-free runtime (3,024 s). Most of that time is waiting. Every faked `docker` call runs in its own process group, and `RunningProcess::pump()` waits the full 250 ms `DESCENDANT_GRACE` after the group leader exits, even when the group is already empty (`packages/baander-process/src/Execution/RunningProcess.php:172`, `:182`). On one `WorkerCleanupTest` data set, 43 calls took about 320 ms each: 13.7 s of wall time against 1.8 s of CPU.
- **Duplicates.** Four runs repeat assertions that run elsewhere in the same image.

The BuildKit cache never refreshed because its save step depended on every check passing; `5473df2f5` fixed that.

### Requirements

**Coverage and test identity**

- R1. Every test identity the suite runs today still runs in a complete CI run. A test whose run a consented duplicate removal deletes still runs in the remaining copy.
- R2. The merged backend coverage has the same executable and covered line sets as a reference run at the pre-change commit. `scripts/compare-backend-runs.php` compares the two with one pinned random seed and reports no difference.
- R3. Xdebug stays the coverage driver.
- R4. A lane or shard that fails, times out or is missing fails the backend verdict. Partial coverage is never published as a result.

**CI verdict and speed**

- R5. Every CI check runs to a verdict: the backend run finishes inside its budget, and "PHP tooling regressions" reaches its PHPUnit and PHPStan commands.
- R6. On GitHub with a warm BuildKit cache, every `ci.yaml` job of a `master` push finishes within 70 minutes of the run's start.
- R7. `build-and-push` runs only after every qualification check passed, on both forges.
- R8. The split workflow runs correctly on Forgejo whatever its runner layout: one runner or several, one Docker daemon or several.
- R9. Re-running the failed jobs of a run reuses that run's images, random seed and database image, and a backend merge never mixes results from different attempts.
- R10. The `master`-only writes (the coverage baseline, the BuildKit cache and the `:latest` image) happen only while the run's commit is the head of `master`. The coverage baseline is stored only after every qualification check passed, as it is today.

**Duplicate runs**

- R11. The `--filter Development` tooling run inside "Development instance safety and source admission" is removed; the step keeps its database drill and its source-bind drill.
- R12. The "Backend runner regressions" step is removed.
- R13. The production image probes run once per worker image per job, before that job's first operator drill.
- R14. The frontend checks run in one workflow job, which keeps the coverage, design-token, desktop and typography checks that `frontend.yaml` adds today.
- R15. R11 and R12 land only after "PHP tooling regressions" runs the tooling suite again (R5), because that step keeps running their assertions.

**Local runs and image builds**

- R16. `make ci` builds one check image per source snapshot, runs its static checks in one container, and leaves no per-call `baander-check:*` tags behind.
- R17. A change to the FFmpeg pin or to the libbluray build no longer rebuilds TSDuck, Swoole or the PHP extensions.
- R18. A full local backend run with coverage at `BAANDER_TEST_PROCESSES=4` takes at least 25% less elapsed time than a reference run of the pre-change commit under the same host conditions.

### Key Decisions

- **Xdebug stays the coverage driver.** (session-settled: user-directed — chosen over switching to PCOV or measuring PCOV for a later switch: PCOV changed covered lines in the measured selection even with the opcache optimizer off; `docs/solutions/developer-experience/pcov-cannot-replace-xdebug-without-changing-the-covered-lines.md`) Governs R2, R3.
- **Four duplicate runs are removed:** the Development rerun, "Backend runner regressions", the repeated production probes and the second frontend copy. (session-settled: user-directed — chosen over keeping them: each repeats assertions that run in the same image elsewhere) Governs R11, R12, R13, R14, R15.
- **Three near-duplicates stay:** the "Worker deployment operator lifecycle" drill, the subsumed test cases (about 6 s) and the untested `packages/tsduck-php-ffi/tests`. (session-settled: user-directed — chosen over removing them: the drill alone runs the production policy on the CI fixture image, and the cases cost seconds) Governs R1.
- **The backend is sharded across parallel jobs.** (session-settled: user-directed — chosen over one backend job, about 90 minutes, or keeping one job: only sharding reaches about one hour) Governs R6, R8.
- **The job split works on any Forgejo runner layout.** A consumer job uses the run's images when its runner's Docker daemon already has them, and otherwise downloads the image archive through Forgejo's artifact fork. The split lands on both forges together. (session-settled: user-directed — chosen over waiting for the runner configuration or keeping Forgejo on one serial job: the workflow tree and `master` are shared by both forges, and a forge-conditional split would stop Forgejo from publishing) Governs R8.
- **`presetGateway` and `presetRedis` are pinned by digest.** They take the digests the catalog already pins for `images.nginx` and `images.developmentRedis`; generated presets and their examples change. (session-settled: user-directed — chosen over a dependency-policy exemption: the catalog already pins these images) Governs R5.

### Success Criteria

- A named GitHub `master` run with a warm cache meets R6. The roadmap records its id and duration.
- `scripts/compare-backend-runs.php` reports no identity, executable-line or covered-line difference between the phase B reference and candidate runs, and between a sharded-and-merged run and a single run of the same commit and seed (R1, R2).
- A named Forgejo run of the split workflow completes (R8).
- The local full-run elapsed time meets R18.

### Scope Boundaries

- No assertion changes, no change of coverage driver, and no test deletions beyond the four consented duplicates.
- No new CI workflows, gates or jobs for `ui/rn` or Essentia.
- No change to the GitHub plan or to Forgejo runner configuration; Q1 only reads the configuration.

#### Deferred to Follow-Up Work

- **Moving `COPY scripts/retain-build-evidence.php` after the compiles** (Dockerfile lines 42, 300 and 433). This needs separate evidence stages, PECL sources kept outside the `/tmp/pecl` cache mount, and Swoole's pre-configure source tree. The evidence script changes rarely.
- **Building TSDuck as its own pinned image**, like the FFmpeg image. With U12 in place, TSDuck rebuilds only when its own inputs or the toolchain change.
- **`XDEBUG_MODE=off` for the other test files that start PHP children.** About 115 files reference `PHP_BINARY` without setting the mode. Their share of lane time is unmeasured, and each child needs a check that it does not rely on Xdebug.
- **The three `ui/web` production builds** in `quality-gate`, `frontend-quality` and `build-and-push`.
- **`--tmpfs /tmp` for the tooling containers.** `ControllerPayloadTest` fsyncs about 1,276 files per publish. It took 23.9 s on tmpfs and more than 14 minutes on overlay over the old btrfs Docker root. GitHub's ext4 runner has not been measured.
- **Pause injection in the web workflow fixtures.** `Fixtures/Web/RuntimeWorkflow.php` sleeps for 4 s, 6 s and 6 s and retries every second (lines 164, 463, 501 and 554). The saving of at least 16 s per workflow test is inferred, not measured.

### Outstanding Questions

- Q1. (Not blocking.) What is the Forgejo runner layout: the number of runners serving `docker-cli`, each runner's `runner.capacity`, and whether they share one Docker daemon? The design works either way (Key Decision); the answer only tunes how many shard jobs Forgejo runs at once.
- Q2. (Not blocking; answered by U13's first landing.) Can a job in a re-run attempt download an artifact uploaded in attempt 1? GitHub documents that job outputs persist across re-runs but says nothing about artifacts. If it cannot, the load step fails with a message to re-run all jobs (KTD16), the same rule that applies after the one-day retention.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The CI backend budget is raised on the CI step, not in the default.** "PHPUnit with coverage" and the later shard jobs set `BAANDER_TEST_TIMEOUT=5400`, the value `make phpunit` already uses (`Makefile:104-105`), and the backend jobs get a `timeout-minutes` above it. The 3,600 s default stays: `ToolingConfigurationTest.php:65` pins it, and `Comparison`, `StaticCheck`, `StackIsolation` and the development CLI read the same `backend` budget.
- KTD2. **The coverage static-analysis cache is warmed once per run, with Xdebug off.** `discover` runs PHPUnit's `--warm-coverage-cache` in the discovery container whenever coverage reports are requested, through `BackendTestRunner::process()`. `SourceExceptions.php:1229-1235` allows exactly one `proc_open` in `scripts/backend-test-runner.php`, so the call must go through that method. The cache travels with the run directory into every lane and stays out of the artifacts `collectLane` copies back. A cache built in the discovery container is valid in the lanes because its key covers file content, versions and the executable-lines classifier, not paths (`CachingSourceAnalyser.php:76-83`). The earlier research measured 3,183 of 3,183 hits.
- KTD3. **Uncovered files are seeded once, in `finalize`.** Lanes run with `includeUncoveredFiles="false"`, an XML-only setting that `laneConfiguration` adds because `phpunit.xml.dist` has no `<coverage>` element. After merging the lane `.cov` files, `finalize` adds every filter file that no lane loaded, as uncovered. It uses the same executable-lines classifier the Xdebug lanes used: with Xdebug off it falls back to `linesDependOnCompilation=true`, which is the value the Xdebug driver reports. The seed is written under `run/` with its own result record and digest, so `compare-backend-runs.php`, which merges only `run/*.cov` and checks the Clover denominators, sees the same data. `finalize`'s rule that every lane reports identical `coveredFiles()` becomes a subset rule: the same `basePath`, and every lane's files inside the filter. The seed copies the lanes' build information (runtime, driver information with granularity, and git information), so it passes `SebastianBergmann\CodeCoverage\Serialization\Merger::merge()` with its default checks. The Merger can relax those checks, but relaxing them would also let a lane from another image through.
- KTD4. **Stack lanes are filled longest-first from committed weights.** A committed per-file weight file feeds a longest-processing-time assignment. Ties break by path and then by the lowest lane index. A file without a weight gets the median weight. A generator script rebuilds the file from a coverage run's lane JUnit plus a per-file constant for worker start-up. An entry for a missing file fails a coordinator test, as `scripts/backend-native-tests.json` does. Rejected options: the previous run's JUnit, because fetching it needs per-forge API access and it reshuffles lane neighbours on every run; PHPUnit's result cache, because no lane keeps it.
- KTD5. **A shard is a lane selection over one deterministic discovery.** A shard runs the coordinator with an environment-selected subset of lanes, a pinned random seed and a pinned run id. In CI the seed and run id are outputs of the `build` job, which persist across re-runs. Every shard therefore discovers identically and writes the same manifests. A shard runs only its lanes, skips `finalize` and report publishing, and still fails when one of its lanes fails. A merge step checks:
  - that every shard's discovery and manifests are byte-equal;
  - that the shards' lanes are disjoint and together cover every manifest;
  - that every identity was observed, and that every lane's status, run id and digests are valid;
  - that every shard ran on the same image ID;
  - that no lane is unclaimed, naming any lane that the shard selections and `BAANDER_TEST_PROCESSES` leave out.

  Only then does it run `finalize` (KTD3) over the union. Its output has the shape of a single run directory, so `compare-backend-runs.php` reads it unchanged. Every shard uses the same `BAANDER_TEST_PROCESSES`, because that value sets both the ordinary process count and the number of stack lanes (`Coordinator.php:53`, `:68`). Sharding works locally too, so a single run and a sharded-and-merged run of one commit can be compared on one machine. A selected run prints its selection, seed and run id at the start, and `make ci` refuses to run with a lane selection set.
- KTD6. **The CI graph has one image build and parallel consumers.** Every job carries a `timeout-minutes`, and every job that writes evidence uploads it, with GitHub and Forgejo twins under job-specific names. A `build` job builds the CI and worker images, saves the BuildKit cache on `master` and hands the images on (KTD7). The consumer jobs are static analysis, the tooling suite in both runtimes, development safety, the backend shards, the backend coverage merge (with the metrics and the pull-request comment), browser playback, the worker drills per browser engine, and two groups of runtime drills. A `production-image` job with no `needs` builds the web frontend and the production image as `build-and-push` does today, cold and without importing the BuildKit cache, while the qualification runs. It checks the packaged inventory and uploads the image as a one-day archive. Today that cold build takes 1,015 s, well inside the qualification window. `build-and-push` needs every qualification job and `production-image`, receives the image as KTD7 describes, and pushes it. No build then sits between the last check and the push, and the published image keeps today's property: code that runs in a test job cannot reach it through the shared BuildKit cache. Rejected options: building the production image from the restored cache after the qualification (the critical path's last 10 minutes), and publishing the production stage that `build` builds under the worker image (a cache-built image). A final Forgejo-only job with `always()` runs after every consumer. It removes the run's images (the CI, worker, production and WebSocket proxy images and the `baander-tooling` image) and its builders on the daemon it runs on; GitHub's runners are discarded anyway. On a layout with several daemons, a job that loaded the archive leaves the images on its own daemon, which that cleanup job cannot reach. So every Forgejo job first removes, on its own daemon, the workflow's run-scoped images created more than a day ago. It selects them by the run-scoped tag's repository name or a CI label, so it touches no other image on the daemon. At most 17 jobs run at once, under the Free organization's cap of 20 concurrent jobs. `cancel-in-progress` stays false on `master`.
- KTD7. **The images travel as one zstd archive artifact, and a consumer skips the download when its daemon already has them.** The `build` job puts both images into one archive with `docker save` and uploads it with one day of retention: on GitHub through `actions/upload-artifact` v7 (`archive: false`), on Forgejo through the Forgejo fork the repository's upload composite uses. A consumer first looks for the images by tag on its own daemon. Only if they are missing does it download the archive (on Forgejo through `code.forgejo.org/forgejo/download-artifact`) and stream it back with `zstd -d | docker load`, which stays inside the GitHub runner's 14 GB disk. A failed receive fails the job at that step, so later test steps do not run against a missing image. The quota is no obstacle: the spec-flow research agent read 14.29 GB of unexpired artifacts in the repository at 19:12 CET on 2026-12-12, and today's 589 MB `backend-verification` upload had succeeded at 17:48. The one-day retention stays in case enforcement starts later. Rejected options: pushing run-scoped tags to a registry (fork pull requests, cleanup and privacy), and rebuilding per job (a pull request's cold build would repeat in every job).
- KTD8. **Image tags are run-scoped, and builder names are job-scoped.** `CI_IMAGE` drops `run_attempt`, which it carries today (`ci.yaml:21`): `docker save` keeps the attempt-1 tag, so in attempt 2 the tag would no longer match the loaded image. The tag reaches consumers as a `build` job output. `CI_BUILDER` keeps the attempt and gains a job component, so one job's `always()` removal cannot take another job's builder on a shared daemon. Image removal moves from the end of `quality-gate` (`ci.yaml:573-576`) to the final cleanup job, together with the per-job removal of older run images (KTD6).
- KTD9. **An empty process group finishes at once, and the tooling suite runs under ParaTest in both runtimes.** `RunningProcess::pump()` stops waiting for descendants when no live member of the owned group remains. It reads the group's members from `/proc/<pid>/stat`, ignoring zombies, inside a local error handler. The `@` operator does not work there: PHPUnit's handler then throws from Swoole timer callbacks. The tooling investigator measured the sum of test times falling by 67% and 80% in two host windows, and ParaTest's wall time falling from 627 s to 166 s at 8 processes. Both runtimes run the full suite with ParaTest at 4 processes, matching GitHub's 4 vCPUs. The Python-free image is then built without running the tests, and the suite runs in it with `docker run`, so that run produces JUnit as well. Both full runs stay, because the Python-free run is the only one that checks the minimal extension set and the absence of Python. The dependency inventory checks move into their own step, which the tooling suite follows with `if: ${{ !cancelled() }}`, so a dependency finding no longer hides the suite. Rejected option: splitting the suite into a testsuite matrix, which needs an identity check across the legs and saves less than removing the wait.
- KTD10. **`make ci` builds one image and provisions one container.** `StaticCheck` accepts several commands, provisions one container, runs the commands in order and stops at the first failure. Its image is tagged with the snapshot digest and built with `--provenance=false`, following `Runtime::databaseImage` (`Runtime.php:326-345`). `make ci` passes that image to `make phpunit` as `BAANDER_TEST_IMAGE` and removes the tags it created when it ends.
- KTD11. **The production probes write a receipt keyed by image ID.** `Production::main` reads an optional receipt path from the environment. When the receipt names the same `sha256:` image ID it skips the five probes (`Production.php:89-143`). Otherwise it runs them and writes the receipt atomically, only after all five pass. Without the variable, behaviour is unchanged.
- KTD12. **The frontend checks keep the `ci.yaml` job.** `build-and-push` needs `frontend-quality`, and `needs:` cannot cross workflows. `frontend.yaml`'s extra checks and its coverage machinery move into `frontend-quality`, and `frontend.yaml` is deleted.
- KTD13. **The Dockerfile gets a `toolchain` stage.** A `php-base` stage holds the single `FROM php:` line. A `toolchain` stage holds the two apt layers. The builders for PHP, Swoole and TSDuck derive from `toolchain`, and `base` (the FFmpeg copy, runtime packages and libbluray) derives from `toolchain` too. `builder-disc-probe` and `builder-java-runtime` stay on `base`, because they need the rebuilt libbluray.
- KTD14. **Child PHP processes of coverage runs start with Xdebug off** where the cost is measured: the lane setup commands (`Runtime.php:385-392`) and the race children of `RefreshTokenGraceTest`. Children never collect coverage, so the covered lines cannot change.
- KTD15. **`docker exec` paths run under umask 022.** `StaticCheck`, `Runtime` and `StackIsolation` currently run checks under umask 0000, unlike CI's `docker run` (`docs/solutions/developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md`; `ROADMAP.md` open item). U11 changes `StaticCheck` and U3 and U6 change `Runtime`, so the defect sits beside touched code.
- KTD16. **Re-runs reuse the run's inputs, and a merge never reads a stale attempt.**
  - The `build` job resolves the PostgreSQL image's `:latest` tag to a digest once and passes it to every job as an output with the image tag, seed and run id. Shards of one run can therefore not test against different database images.
  - A shard uploads its merge input only when it succeeds, under a fixed name, and uploads its evidence with `always()` under a name that carries the attempt, following `registry-nightly.yaml:59`.
  - The fixed-name uploads (the image archives and the merge inputs) set `overwrite: true`, and the merge inputs keep the archives' one-day retention. Without it, `upload-artifact` refuses a name the run already holds, so "re-run all jobs" would fail at the first upload of attempt 2. U13's first landing confirms the Forgejo fork's equivalent input.
  - When the image archive cannot be downloaded, because it expired after a day or because a re-run attempt cannot see it (Q2), the load step fails with a message to re-run all jobs.
- KTD17. **`master`-only writes check that the run's commit is still the head of `master`.** Saving the BuildKit cache, storing the coverage baseline and pushing `:latest` are skipped when a newer commit is already on `master`, so re-running an old run cannot roll them back. `build-and-push`, which already needs every qualification job, stores the baseline from the merge job's metrics. The baseline keeps today's meaning: a commit becomes the baseline only when the whole qualification passed.

### High-Level Technical Design

The diagrams show the intended shape, not a specification; job and step names follow the units.

CI job graph after U13 and U14:

```mermaid
flowchart TB
  build[build: CI and worker images, BuildKit cache save on master]
  build --> static[static analysis]
  build --> toolci[tooling suite, CI runtime]
  build --> toolpf[tooling suite, Python-free runtime]
  build --> dev[development safety]
  build --> shards[backend shards 1..N]
  shards --> merge[backend coverage: merge, metrics, comment]
  build --> browser[browser playback]
  build --> wchrome[worker drills, Chromium]
  build --> wfox[worker drills, Firefox]
  build --> rtw[runtime drills, workers]
  build --> rts[runtime drills, services]
  prod[production image: cold build, inventory] --> bp[build-and-push: push, coverage baseline on master]
  fq[frontend quality] --> bp
  static & toolci & toolpf & dev & merge & browser & wchrome & wfox & rtw & rts --> bp
  bp --> cleanup[cleanup: images and builders, always]
```

Backend shard flow (KTD2, KTD3, KTD5):

```mermaid
flowchart TB
  d[discover: pinned seed and run id, coverage cache warmed with Xdebug off] --> p[partition: ordinary, native, stack lanes by weight]
  p --> s1[shard 1 runs its lanes] & s2[shard 2 runs its lanes] & s3[shard N runs its lanes]
  s1 & s2 & s3 --> m[merge: equal discovery and manifests, disjoint covering lanes, digests]
  m --> f[finalize: merge lane coverage, seed unloaded files once, render reports]
  f --> c[compare-backend-runs against the reference]
```

### Assumptions

- GitHub's Free plan allows 20 concurrent jobs across the organization. Two overlapping runs therefore queue some jobs.
- `ubuntu-latest` has 4 vCPU, 16 GB of memory and a documented 14 GB of free SSD.
- Per-file costs in CI scale like the local measurements. In CI, stack-2 ran 2,524 tests in 54.3 min with two stack lanes; the local four-lane baseline needed 2,220 to 2,500 s per lane.
- On Forgejo, consumer jobs may land on any runner; KTD7 covers one daemon and several.

### Risks

| Risk | Mitigation |
|---|---|
| GitHub starts enforcing the 500 MB Free artifact quota on the public repository | One-day retention keeps the stored total low. If uploads are refused, U13's load step fails loudly; fall back to rebuilding from the restored BuildKit cache and report the change. |
| The organization's 20-job cap queues shard jobs behind short jobs of another run | Keep the peak at 17 jobs per run. Record queueing in the first measured runs before tuning `max-parallel`. |
| Forgejo does not start `always()` jobs after a cancelled run, so the run's images stay on the daemon | Check the first cancelled Forgejo run of the split and record the result in the roadmap. |
| One Forgejo runner runs the split's jobs one after another, slower than today's single job | Accepted for correctness (Key Decision). Q1's answer tunes the Forgejo shard count. |
| New lane neighbours expose cross-file coupling through shared limiters (`coverage-runs-push-the-stack-lanes-past-the-backend-budget.md`) | Run the full suite with two different seeds after U4 and after U14. Fix a failing test at its cause, for example with unique client addresses, and never move it back to its old lane. |
| Parallel jobs change runner load, and timing-dependent browser drills flip | Keep each drill's own waits. Record a flip as a defect in that drill, not as a reason to serialize. |
| Coverage shards compete for CPU on one Forgejo host | Every shard gets the 5,400 s budget (KTD1). |
| The seeded coverage differs from per-lane seeding | R2's comparison catches it; the comparison is the gate. |
| Hot-spot collisions with parallel sessions (`.github/workflows/`, `Makefile`, `composer.json`, `ROADMAP.md`, `tooling-defaults.json`) | Message peers before editing a hot spot that another session entry lists, and before every landing. |

### System-Wide Impact

- **Every session's landings.** All parallel sessions land on `master`, and the changed CI gives each of them its verdict. U1 to U8 keep the single-job shape; only U13 and U14 change the graph, and both are announced to peers as contract changes.
- **Developer interface.** The coordinator gains a lane selection and a pinned run id (U5), and `make ci` builds its own image (U11). The coordinator interface table in `backend-runners.md` lists every new variable.
- **Publication.** `build-and-push` keeps its contract of publishing only after every qualification check (R7). It also gains the baseline store and the head-of-`master` guard (KTD17).
- **Forgejo host.** Parallel jobs share the host's CPU and its Docker daemon. The cleanup job and job-scoped builder names (KTD8) keep one job from removing another's resources.

### Sequencing

Phase A gives every check a verdict. Phase B changes the backend coordinator, is verified as a whole against one reference run, and lands together once that comparison passes. Phase C removes the duplicates, parallelizes the tooling suite and cleans up the local runs. Phase D changes the image's stage graph. Phase E changes the CI graph and needs A to D.

```mermaid
flowchart TB
  U2 --> U13
  U1 --> U7 --> U8
  U1 --> U12
  U3 --> U4 --> U5 --> U14
  U3 --> U6
  U8 & U9 & U10 & U7 & U15 --> U13 --> U14
  U11
```

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Tooling step reaches its suite | `Dockerfile`, `packages/swoole-bundle/upstream-review.json`, `packages/baander-configuration/resources/tooling-defaults.json`, `deploy/preset/example-*.json`, `ci.yaml` | none |
| U2 | CI backend budget | `ci.yaml`, `PublicationWorkflowTest.php` | none |
| U3 | Coverage cache warmed once, uncovered files seeded once | `scripts/backend-test-runner.php`, `Coordinator.php`, `Runtime.php` | none |
| U4 | Stack lanes balanced by weight | `Coordinator.php`, new weight file and generator | U3 |
| U5 | Lane selection and merge | `Coordinator.php`, `scripts/backend-test-runner.php`, `Comparison.php`, `CONCEPTS.md` | U4 |
| U6 | Slow test files and Xdebug-free children | `tests/Integration/OpenApiSpecTest.php`, `OAuthProductionConfigurationTest.php`, `RefreshTokenGraceTest.php`, `Runtime.php` | U3 |
| U7 | Tooling suite under ParaTest | `RunningProcess.php`, `messaging-docker.php`, `ci.yaml`, `docker/runner/tooling-test.Dockerfile` | U1 |
| U8 | Tooling duplicates removed | `scripts/test-dev-environment-container.php`, `ci.yaml` | U1, U7 |
| U9 | Production probe receipt | `Production.php`, `ci.yaml` | none |
| U10 | One frontend check job | `ci.yaml`, `frontend.yaml` (deleted), `PublicationWorkflowTest.php` | none |
| U11 | `make ci` with one image and one container | `Makefile`, `StaticCheck.php`, `Runtime.php`, `StackIsolation.php` | none |
| U12 | Toolchain stage in the Dockerfile | `Dockerfile`, `ApplicationBuildContractTest.php` | U1 |
| U13 | `quality-gate` split into parallel jobs | `ci.yaml`, `.github/actions/`, `PublicationWorkflowTest.php` | U2, U7, U8, U9, U10, U15 |
| U14 | Backend shards in CI | `ci.yaml`, `PublicationWorkflowTest.php` | U5, U13 |
| U15 | PID 1 drain drill passes | `packages/baander-dev-qualification/src/Fixtures/Web/ShutdownWorkflow.php` | none |

### Phase A: every check reaches a verdict

### U1. Tooling step reaches its suite

- **Goal:** "PHP tooling regressions" runs its PHPUnit, PHPStan, architecture and format commands again, and they pass.
- **Requirements:** R5 (Key Decision on preset pins), KTD9 (dependency checks in their own step).
- **Dependencies:** none.
- **Files:**
  - `Dockerfile` (a `php-base` stage holds the single `FROM php:` line);
  - `packages/swoole-bundle/upstream-review.json` (records at about lines 796 and 6045);
  - `packages/baander-configuration/resources/tooling-defaults.json` (`presetGateway`, `presetRedis`);
  - `deploy/preset/example-*.json`, regenerated with the generator;
  - `packages/baander-deployment/tests/PresetGeneratorTest.php`;
  - `dev.local.example.json` and the operator and developer docs that print the tags (`docs-book/part-1-operator-guide/getting-started/installation.md`, `docs-book/part-2-developer-guide/getting-started/workflow-tooling.md`);
  - `.github/workflows/ci.yaml` and `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`;
  - `packages/baander-dev-qualification/tests/QualificationMaintenancePollTest.php` (line 133);
  - whatever the full tooling suite then shows failing.
- **Approach:**
  - `builder-libbluray` and `base` derive from `php-base`. This clears the `php-image` gap, which requires exactly one `^FROM php:` line.
  - `current_local_sha256` for `ServerStopCommand.php` and `ApiServer.php` takes the HEAD hashes, following the precedent of `b8d9a3dc5`. Because `8dee11a61` changed their behaviour, the records' disposition text changes too: `ApiServer` now reports the master and manager PIDs, and `ServerStopCommand` exits 1 when the master PID is below 1.
  - The two preset images take the catalog's digests, and each digest gets one owner: the preset roles should resolve to the `images.nginx` and `images.developmentRedis` entries. If the catalog cannot express that, both pins are kept and a test asserts that each pair stays equal. The example presets are regenerated, not edited by hand; the change also starts a `website.yaml` run through its `deploy/preset/**` filter.
  - The JavaScript and PHP dependency checks move into a step of their own before the tooling step, and the tooling step gets `if: ${{ !cancelled() }}`.
  - `QualificationMaintenancePollTest::testTheFirstImportWaitsForCatalogIngestionAndSignsInAgainBeforeTheMetadataSync` back-dates its marker's `monotonic` value by more than the 5 s `COLD_MINIMUM_SECONDS` (`Qualification.php:33`). Today it passes only when enough process overhead accumulates first. It fails in the Python-free image, whose PHP starts faster, and it would fail everywhere once U7 removes the wait.
  - The full tooling suite, both groups, then runs in the CI image under umask 022. Every failure gets fixed. A failure in an area a live session owns goes to that session instead.
- **Patterns:** `b8d9a3dc5` for inventory hash updates; `BuildInputs::catalog` (`packages/baander-dev-dependencies/src/Php/BuildInputs.php:251`).
- **Test scenarios:**
  - `check:php-dependencies:local` on the tree exits 0, with no gap and no finding.
  - `BuildInputsTest::testEveryRepositoryBuildInputIsPinned` passes; the CI tooling log shows it failing today.
  - The `PresetGeneratorTest` examples equal the regenerated files byte for byte.
  - Changing the digest of `images.nginx` changes the generated gateway image too, or the pair-equality test fails.
  - `PhpDependencyInventoryTest` still rejects differing duplicate assignments (lines 99-104).
  - `ApplicationBuildContractTest` passes with the new stage: `base` still holds the libbluray install and the FFmpeg copy, and the stage parents are as the test expects.
  - `PublicationWorkflowTest` pins the dependency checks as a separate step, and pins the tooling step to run when that step fails.
  - The poll test passes in the CI image and in the Python-free image.
- **Verification:**
  - The CI image builds from the changed Dockerfile.
  - The tooling suite passes in both groups.
  - Tooling PHPStan, the format check and the architecture check pass.
  - The dependency checks exit 0, and `PublicationWorkflowTest` passes.
  - The roadmap records the first `master` run in which "PHP tooling regressions" reaches PHPUnit, by run id.
- **Execution note:** the local build cache was pruned at 19:00 CET on 2026-12-12, so the first image build compiles TSDuck from scratch. Run it in the background and stream it to a log.

### U2. CI backend budget

- **Goal:** CI's backend coverage step finishes instead of being killed at 3,600 s.
- **Requirements:** R5, KTD1.
- **Dependencies:** none.
- **Files:** `.github/workflows/ci.yaml` ("PHPUnit with coverage"), `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `docs-book/part-2-developer-guide/contributing/continuous-integration.md`.
- **Approach:** the step sets `BAANDER_TEST_TIMEOUT: 5400`. `quality-gate` keeps GitHub's 6-hour job limit until U13 replaces the job.
- **Test scenarios:** a new `PublicationWorkflowTest` case pins every CI step that runs `scripts/test-backend-container.sh` with coverage to a `BAANDER_TEST_TIMEOUT` of at least 5,400.
- **Verification:** `PublicationWorkflowTest` passes. The roadmap records the first CI run whose backend step ends with a verdict instead of exit 124.

### U15. PID 1 drain drill passes

- **Goal:** "Web server drain on stop (PID 1)" passes, so a green run reaches `build-and-push` and the R6 run can time the whole graph.
- **Requirements:** R6, R7.
- **Dependencies:** none.
- **Files:** `packages/baander-dev-qualification/src/Fixtures/Web/ShutdownWorkflow.php`, its tooling test and `packages/baander-dev-qualification/tests/Fixtures/web-shutdown-docker.php`; `docs-book/part-2-developer-guide/testing/` only if the drill's documented setup changes.
- **Approach:** the drill fails in both runs the plan cites (48905100046 and 48953720595). In run 48953720595 the web container's `app:serve` stops because the file `/var/www/html/config/secrets/oauth/access-token.secret` "does not exist or cannot be read". `.dockerignore` keeps `config/secrets/` out of the CI image, and the workflow writes that secret only in its client container (`ShutdownWorkflow.php:279-281`); `9100b8253` added that step. The web container gets the secret the same way before `app:serve` starts. No other live session owns this file; if one claims it before the unit starts, the defect goes to that session instead.
- **Test scenarios:**
  - The tooling test of the drill's container setup shows the web container receiving the access-token secret before the server starts.
  - The drill passes locally in the CI image.
- **Verification:** the drill and its tooling test pass locally. The roadmap records the first CI run in which the step passes.

### Phase B: backend coordinator

Phase B is verified as one block. Before U3, take a reference run at the base commit with a pinned seed under the current host conditions, after the Docker data-root move at 19:08 CET on 2026-12-12. After U6, take a candidate run at the phase's last commit with the same seed. Both runs use one CI image: the coordinator copies the checkout and its dependencies into the containers, and phase B does not change the Dockerfile. R2 and R18 compare the two.

Phase B's units stay local commits until that comparison and U4's second-seed run pass. Each unit's own check before then is its focused tests. The units then land on `master` together, as separate commits, so that a coverage defect never reaches the CI verdicts of the other sessions.

If the two runs differ, first separate lane placement from phase B. U4 changes which files share a stack lane, and stack-lane files share PostgreSQL, Redis and the Symfony cache. Rerun the base commit with the same seed and `BAANDER_TEST_PROCESSES=3`, which places the files differently, and compare it with the reference. Lines that differ there depend on placement, not on phase B: record them and ask the user how R2 treats them. Bisect over the phase's local commits only for the remaining differences.

### U3. Coverage cache warmed once, uncovered files seeded once

- **Goal:** a coverage lane spends its time running tests rather than analysing all 3,183 source files in every fresh worker.
- **Requirements:** R2, R18, KTD2, KTD3.
- **Dependencies:** none.
- **Files:**
  - `scripts/backend-test-runner.php` (`discover`, `laneConfiguration`, `run`, `finalize`);
  - `packages/baander-dev-ci/src/Backend/Coordinator.php`, `Runtime.php` (cache into lanes, out of `collectLane`) and `Comparison.php` (if the uncovered-file seed record needs it);
  - `tests/Unit/Shared/Infrastructure/Ci/BackendTestRunnerTest.php`;
  - `packages/baander-dev-ci/tests/Backend/BackendCoordinatorTest.php` and `BackendComparisonTest.php`;
  - `tests/Support/Tooling/Fixtures/backend-docker.php`;
  - `docs-book/part-2-developer-guide/testing/backend-runners.md` (per-lane behaviour and final coverage, about lines 166-198).
- **Approach:**
  - The warm-up runs only when discovery has coverage reports.
  - The lane configuration, or ParaTest's `--cache-directory`, points at the shipped cache.
  - `finalize` adds the uncovered-file seed after merging the lanes and before rendering the reports, and persists it as KTD3 describes.
- **Patterns:** `ProcessedCodeCoverageData::merge` replaces a statically seeded file with driver data and skips a later seed for a file that has driver data (`vendor/phpunit/php-code-coverage/src/Data/ProcessedCodeCoverageData.php:371-404`). Per-lane seeding is therefore always discarded for loaded files today.
- **Test scenarios:**
  - `finalize` over lanes whose `coveredFiles()` differ but lie inside the filter merges them. The report lists every filter file, and files no lane loaded show all their executable lines uncovered. This extends the merge test at `BackendTestRunnerTest.php:215-260`.
  - `finalize` rejects a lane with a different `basePath`, or with a covered file outside the filter.
  - `finalize` rejects an uncovered-file seed whose digest does not match its record.
  - `compare-backend-runs.php` reports no difference between two runs that carry the same uncovered-file seed, and reports an executable-line difference when one run's uncovered-file seed leaves out a filter file.
  - Discovery with coverage reports writes a warmed cache; discovery without them writes none.
  - The collected lane artifacts contain no coverage cache.
- **Verification:** the focused runs of `BackendTestRunnerTest` and the coordinator tooling tests pass before the local commit. The phase B comparison passes before the unit lands.

### U4. Stack lanes balanced by weight

- **Goal:** the stack lanes of one run finish close together instead of waiting for the slowest round-robin lane.
- **Requirements:** R18, KTD4.
- **Dependencies:** U3. The weights are taken from a run with U3's cost profile.
- **Files:**
  - `packages/baander-dev-ci/src/Backend/Coordinator.php` (`partition`, about lines 68-81, and `main`, where the weights are read);
  - a new weight file next to `scripts/backend-native-tests.json`, and a generator script under `scripts/`;
  - `packages/baander-dev-ci/tests/Backend/BackendCoordinatorTest.php` (round-robin assertions at 69-76);
  - `packages/baander-dev-ci/src/Architecture/SourceExceptions.php` (it anchors the text of the `Coordinator::partition(` call at lines 346-351);
  - `backend-runners.md` (lane kinds and scheduling, about lines 146-164).
- **Approach:** `partition` stays a pure static function. Weights only order the stack lanes; ordinary and native lanes keep their rules.
- **Test scenarios:**
  - The heaviest files are spread first, and equal weights fall back to path order and then to the lowest lane index.
  - The same input always gives the same partition.
  - A file without an entry gets the median weight.
  - An entry for a missing file fails the manifest test.
  - The generator turns a JUnit fixture into weights that include the per-file constant.
  - Every file still lands in exactly one lane (`CONCEPTS.md`, "Test lane").
- **Verification:** the coordinator tooling tests pass. Phase B's candidate run, repeated with a second seed, passes.

### U5. Lane selection and merge

- **Goal:** one discovery's lanes can run as several shards and merge into a run that is indistinguishable from a single run.
- **Requirements:** R1, R2, R4, KTD5.
- **Dependencies:** U4.
- **Files:**
  - `packages/baander-dev-ci/src/Backend/Coordinator.php` (lane selection, pinned run id, `finalize` skipped for a selection);
  - `scripts/backend-test-runner.php` (pinned run id in `discover`; `finalize` over a merged run directory);
  - a merge entry point under `scripts/`, run in the CI image;
  - `Comparison.php` (the merged directory's `timing.json`);
  - `packages/baander-configuration/` (any new budget or environment names);
  - `Makefile` (`ci` refuses a lane selection);
  - the coordinator and runner tests;
  - `backend-runners.md` (environment table and Make targets);
  - `CONCEPTS.md` (the "Backend shard" entry, kept accurate to the code);
  - `docs/solutions/developer-experience/coverage-runs-push-the-stack-lanes-past-the-backend-budget.md`, whose paths and lines are stale; it also gets the shard and weight changes.
- **Approach:**
  - The new environment variables, for example `BAANDER_TEST_LANES` and `BAANDER_TEST_RUN_ID`, are documented in the coordinator interface table.
  - A selected run still writes every manifest, so the merge can compare them.
  - The merged `timing.json` records the shards' statuses. Its elapsed time is the slowest shard's, so `Comparison` keeps reading it.
  - Local runs accept the same selection, so a sharded run can be reproduced from a CI shard's printed selection, seed and run id.
  - The `ci` target in the `Makefile` refuses to start while a lane selection is set in the environment.
- **Test scenarios:**
  - A selection starts only the selected lanes, writes every manifest, skips `finalize`, and exits non-zero when a selected lane fails.
  - An unknown lane name in the selection is a usage error before any Docker call.
  - Merging two shards that cover all lanes gives the same reports as a single run over the same fixture.
  - The merge rejects each of these: a missing lane, a lane present twice, differing discovery, differing manifests, a shard whose `timing.json` shows status 124, and a digest mismatch.
  - Shards started with different `BAANDER_TEST_PROCESSES` produce differing manifests, and the merge rejects them.
  - Shards that report different image IDs are rejected.
  - A lane that no shard claimed is named in the merge's error.
  - A real discover, run and merge over two run directories runs in `BackendTestRunnerTest`, not only against the fake Docker fixture.
- **Verification:** locally, the suite runs as two or three shards with the phase B seed and is merged. `compare-backend-runs.php` then compares the merged run with phase B's single candidate run and reports no difference.

### U6. Slow test files and Xdebug-free children

- **Goal:** the slowest test files do less repeated work, with every assertion kept.
- **Requirements:** R1, R2, R18, KTD14.
- **Dependencies:** U3, because both change `Runtime.php`.
- **Files:**
  - `tests/Integration/OpenApiSpecTest.php`;
  - `tests/Integration/OAuthProductionConfigurationTest.php`;
  - `tests/Integration/RefreshTokenGraceTest.php`;
  - `packages/baander-dev-ci/src/Backend/Runtime.php` (lane setup commands, about lines 385-392).
- **Approach:**
  - `OpenApiSpecTest` keeps the rendered JSON in a static per class. Every test still boots its kernel, because `test_every_api_route_operation_is_documented` reads the container. `test_json_route_uses_the_same_native_exporter_as_the_command` keeps its two renders, and the separate-process test keeps rendering.
  - `OAuthProductionConfigurationTest` generates its RSA key pair once per class.
  - `RefreshTokenGraceTest::startChild` passes an environment with `XDEBUG_MODE=off`; the precedents are `tests/Fixtures/Swoole/CoroutineProbe.php:17` and `tests/Integration/LiveUpdates/LiveRuntimeProbeTest.php:18,30`.
  - The lane setup commands run with `XDEBUG_MODE=off`.
  - The production compiles and the argon2id production cost in `OAuthKeyRotationAcceptanceTest`, `ProductNameConfigurationTest` and `DoctrineSystemCacheConfigurationTest` stay as they are, because they are what those tests prove.
- **Test scenarios:** test expectation: none beyond the existing assertions, which stay unchanged. Phase B's comparison proves that the identities and covered lines are unchanged.
- **Verification:**
  - The focused runs of the three files pass with coverage.
  - `make phpstan` passes on the changed tests.
  - The phase B comparison passes.

### Phase C: tooling, duplicates and local runs

### U7. Tooling suite under ParaTest

- **Goal:** both tooling runs finish in about five minutes each instead of about 45.
- **Requirements:** R5, KTD9.
- **Dependencies:** U1, so that the suite is green before its runtime changes.
- **Files:**
  - `packages/baander-process/src/Execution/RunningProcess.php`;
  - `packages/baander-process/tests/ProcessRunnerTest.php`;
  - `packages/baander-dev-qualification/tests/Fixtures/messaging-docker.php` (line 42);
  - `composer.json` (`test:tooling` and `test:registry-subjects`, if they move to ParaTest);
  - `.github/workflows/ci.yaml` ("PHP tooling regressions" and "Python-free workflow contracts");
  - `docker/runner/tooling-test.Dockerfile`;
  - `PublicationWorkflowTest.php` (`qualificationCommands()` rows for the two steps);
  - `docs-book/part-2-developer-guide/testing/backend-runners.md` (30-60).
- **Approach:**
  - The empty-group check follows KTD9. The 250 ms grace still applies while a live descendant remains.
  - `messaging-docker.php` guards its candidate with `is_array()`. Without the guard, once the faster finish puts the 0.5 s deadline inside `network create`, the fixture warns, and cleanup keeps `resources.json`. The investigator saw that test fail 10 times out of 10 with the process fix alone.
  - Both CI runs pass `-p 4` to ParaTest. The registry-python-subject group keeps its own run in the CI image.
  - `tooling-test.Dockerfile` keeps its checks that Python, `pcntl` and `posix` are absent, and drops the test run from the build.
  - The investigator inferred, without running it there, that ParaTest needs only the dom, simplexml and pcre extensions, which the Python-free image has. A first run of the suite in that image confirms it.
- **Patterns:** the existing process-group handling in `RunningProcess`; the `docker run --rm --network none -e XDEBUG_MODE=off` shape of today's tooling step.
- **Test scenarios:**
  - A process whose group empties when its leader exits returns without the grace wait.
  - A process that leaves a live descendant is still waited for up to the grace, and is killed after it.
  - A zombie member does not hold the wait open.
  - `MessagingWorkflowTest::testReadinessTimeoutStillRemovesOnlyRunOwnedResources` passes ten times in a row with the fix.
  - The existing tests in `packages/baander-process/tests` pass.
- **Verification:**
  - The full tooling suite passes under ParaTest at 4 processes in the CI image, and again in the Python-free image.
  - Each run's wall time is recorded, together with the host window it ran in.
  - Tooling PHPStan and the format check pass for `packages/baander-process`.

### U8. Tooling duplicates removed

- **Goal:** the Development rerun and "Backend runner regressions" no longer run, and their assertions keep running in the tooling suite.
- **Requirements:** R11, R12, R15.
- **Dependencies:** U1, which brings the tooling suite back, and U7.
- **Files:**
  - `scripts/test-dev-environment-container.php` (the rerun at 51-64, its imports and the PASS text at 82);
  - `.github/workflows/ci.yaml` (the step at about lines 314-320);
  - `PublicationWorkflowTest.php` (the `backend runner` row in `qualificationCommands()` at about line 923, and its fork and failure providers);
  - `docs-book/part-2-developer-guide/testing/workers-and-messaging.md` (74-86);
  - `docs-book/part-2-developer-guide/getting-started/development-environment.md` (390, 409-411).
- **Approach:**
  - The step keeps target resolution, the database drill, the source-bind drill and its PASS line.
  - Removed imports must leave `composer check:imports` clean.
  - `scripts/test-worker-operator-cleanup.sh` stays as the local entry point.
- **Test scenarios:**
  - `PublicationWorkflowTest` passes without the row.
  - The development-safety script in `--components-only` mode runs both drills and prints its PASS line.
  - The full mode's PASS text names what it ran.
- **Verification:**
  - The tooling suite still contains every class the `--filter Development` run selected; list the `Development` filter against the suite. The tooling investigator counted 436 of the suite's 2,193 tests locally and 432 on GitHub, in the same configuration and image. The only difference is the `--entrypoint php` that loads Xdebug in debug and develop mode, and no tooling test depends on that mode.
  - `PublicationWorkflowTest` passes.
  - The development-safety step passes locally with `--components-only`.

### U9. Production probe receipt

- **Goal:** the five production image probes run once per worker image in each job, not before every operator drill.
- **Requirements:** R13, KTD11.
- **Dependencies:** none.
- **Files:**
  - `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php`;
  - `packages/baander-dev-qualification/tests/WorkerDrillTest.php`;
  - `.github/workflows/ci.yaml` (the environment of the four steps at about lines 250-282);
  - `docs-book/part-2-developer-guide/testing/worker-lifecycle-qualification.md` (61-80).
- **Approach:**
  - The receipt lives in the job workspace under `var/test-runs/`, so it is per job on both forges and lands in the uploaded artifact.
  - The cryptographic inventory's statement that CI runs the outbound key-exchange check on every pushed worker image stays true (`docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`, about 330-347).
- **Test scenarios:**
  - A receipt with the same image ID skips the probes and starts the drill.
  - A receipt with another image ID runs the probes and rewrites the receipt.
  - A failing probe leaves no receipt.
  - With the variable unset, every call probes.
  - The receipt is written atomically.
- **Verification:** `WorkerDrillTest` passes, and so do tooling PHPStan and the format check. "Production worker lifecycle and dependencies" passes locally with the receipt variable set.

### U10. One frontend check job

- **Goal:** the frontend checks run once per push, in `frontend-quality`, with every check that `frontend.yaml` has today.
- **Requirements:** R7, R14, KTD12.
- **Dependencies:** none.
- **Files:**
  - `.github/workflows/ci.yaml` (`frontend-quality`);
  - `.github/workflows/frontend.yaml` (deleted);
  - `PublicationWorkflowTest.php` (`GATE_WORKFLOWS`, the fork workflow list, the `storeProvider` rows, the Yarn cache test and the per-job permission rules);
  - `README.md` (the badge at line 230);
  - `docs-book/part-2-developer-guide/contributing/continuous-integration.md`;
  - `docs/solutions/developer-experience/one-workflow-tree-for-forgejo-and-github.md` (it cites `frontend.yaml:136`).
- **Approach:**
  - `frontend-quality` gains these steps from `frontend.yaml`:
    - `yarn test:coverage` in place of `yarn test`;
    - the coverage extract, baseline twins and pull-request comment;
    - the design-token check;
    - the desktop checks, which catch a stale `yarn.lock` after `packages/baander-audio-core` changes;
    - typography;
    - the Yarn cache twins;
    - the standalone-tooling step before the Forgejo restore.
  - Job permissions follow the store and comment rules.
  - On backend-only pushes the desktop and typography checks now run too; the job is off the critical path.
  - Before landing, check that no Forgejo branch protection requires a "Frontend CI" check. On GitHub, `master` has no protection; the research agent got a 404.
- **Test scenarios:**
  - The contract tests pass against the merged job: store twins per forge, `packages: write` only on a job that writes the store, `pull-requests: write` only on a job that comments, `HOME: /root` for Playwright, and the Yarn cache restored into the job user's cache.
  - A failing command in "Web checks" stops before `yarn build`.
  - No test or document refers to `frontend.yaml` any more.
- **Verification:** `PublicationWorkflowTest` passes. The roadmap records the first run of each forge with the merged job.

### U11. `make ci` with one image and one container

- **Goal:** `make ci` builds its check image once, provisions one container for all static checks, and leaves no stray tags.
- **Requirements:** R16, KTD10, KTD15.
- **Dependencies:** none.
- **Files:**
  - `Makefile` (`ci`, `phpunit`, `phpstan`);
  - `packages/baander-dev-ci/src/Backend/StaticCheck.php`;
  - `scripts/check-backend-container.php`;
  - `packages/baander-dev-ci/src/Backend/Runtime.php` and `StackIsolation.php` (umask);
  - `packages/baander-dev-ci/tests/Backend/BackendStaticCheckTest.php` and `StaticCheckStagingStatusTest.php`;
  - `tests/Tooling/ToolingInitializationCleanupTest.php`;
  - `docs-book/part-2-developer-guide/testing/README.md` (41-43) and `backend-runners.md` (311-316, 335-353);
  - `docs-book/part-2-developer-guide/contributing/contributing.md` (8, 50);
  - the umask solution document and its `ROADMAP.md` open item.
- **Approach:**
  - `make phpstan` stays a single command, so `PHPSTAN_OPTIONS` keeps working.
  - A bare `--` cannot separate several commands that carry their own `--`. The command list needs an unambiguous form, such as a repeated option.
  - Owned images go through `ImageLedger`.
- **Test scenarios:**
  - Several commands run in order in one provisioned container, and the first failure stops the list and returns its status.
  - A second call on an unchanged snapshot reuses the image tag without building a new one.
  - The tags a run created are gone after it ends, including after a failed check.
  - A file a check creates has mode 0644, and a directory 0755.
  - The existing archive, lock, prerequisite, layout and cleanup-status tests still pass.
- **Verification:**
  - The tooling tests pass, and so do tooling PHPStan, the format check and the architecture check.
  - Run `make ci` end to end on this worktree. Record its elapsed time against a `make ci` of the base commit, and confirm that `docker images 'baander-check'` lists nothing new afterwards.

### Phase D: image build

### U12. Toolchain stage in the Dockerfile

- **Goal:** an FFmpeg pin or libbluray change rebuilds only the stages that use them.
- **Requirements:** R17, KTD13.
- **Dependencies:** U1, which adds `php-base`.
- **Files:**
  - `Dockerfile` (stage graph and header comment);
  - `packages/baander-images/tests/ApplicationBuildContractTest.php`;
  - `docs-book/part-2-developer-guide/architecture/worker-runtime.md` (it names `builder-swoole`).
- **Approach:**
  - The two apt RUNs move unchanged into `toolchain`.
  - `base` keeps the `FFMPEG_IMAGE` guard, the FFmpeg copy, the runtime packages and the libbluray install. `ApplicationBuildContractTest.php:76-103` requires the libbluray lines in `base`.
  - The unused `ARG TARGETPLATFORM` (line 122) stays; it is out of scope.
- **Test scenarios:**
  - The stage parents are `toolchain` for `builder-php`, `builder-swoole` and `builder-tsduck`, and `toolchain` for `base`.
  - `base` still installs one `libbluray2_*.deb` after the runtime packages.
  - There is exactly one `FROM php:` line.
- **Verification:** build the CI image. Then build it again after changing only the `FFMPEG_IMAGE` build argument, as a local experiment that is not committed, and confirm from the BuildKit log that `builder-tsduck`, `builder-swoole` and `builder-php` are `CACHED`. `check:php-dependencies:local` and `BuildInputsTest` pass.

### Phase E: CI graph

### U13. `quality-gate` split into parallel jobs

- **Goal:** the non-backend checks run in parallel jobs that share one image build, on both forges, and `build-and-push` waits for all of them.
- **Requirements:** R5, R6, R7, R8, R9, R10, KTD6, KTD7, KTD8, KTD16, KTD17, Key Decision on any Forgejo layout (governs R8).
- **Dependencies:** U2, U7, U8, U9, U10, U15.
- **Files:**
  - `.github/workflows/ci.yaml`;
  - `.github/actions/forgejo-upload-artifact` and a new `.github/actions/forgejo-download-artifact` around `code.forgejo.org/forgejo/download-artifact`;
  - `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`;
  - `docker/runner/tooling-test.Dockerfile` (if U7 changes how it is built);
  - `docs-book/part-2-developer-guide/contributing/continuous-integration.md` and `packaged-inventory.md`;
  - `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`;
  - `docs-book/part-2-developer-guide/getting-started/workflow-tooling.md`;
  - `docs/solutions/developer-experience/one-workflow-tree-for-forgejo-and-github.md`.
- **Approach:**
  - The first landing is the handoff check. A `build` job builds the images, resolves the PostgreSQL digest, publishes the image tag as an output and uploads the archive, and `quality-gate` consumes all of that with its checks unchanged. Once each forge has run it, the roadmap records the archive size, the upload and load times and the job each forge's consumer ran on. A `gh run rerun --job` of the consumer then answers Q2, and a "re-run all jobs" of a run whose artifacts still exist shows that the fixed-name uploads overwrite (KTD16).
  - The second landing moves the non-backend checks into the jobs of KTD6 and adds the `production-image` job. Until U14, the backend coverage run and its artifact and comment steps stay in `quality-gate`. The baseline store moves into `build-and-push` now and reads the metrics from `quality-gate`'s coverage artifact; U14 points it at the merge job's metrics. Each job copies the existing `runs-on` routing, checkout with `safe.directory`, `HOME: /root` for Playwright, `shell: bash` where `emsdk_env.sh` is sourced, its own permissions and a `timeout-minutes`.
  - Within a job, every step after the image receive carries `if: ${{ !cancelled() }}` and depends on the receive having succeeded (KTD7).
  - Browser and drill jobs run `corepack yarn install` in `ui/web`, because the harnesses read `ui/web/node_modules`.
  - `build-and-push` receives the production image from `production-image` and builds nothing; its `:latest` push follows KTD17.
  - The archive holds the `ci` and `worker` images, which are built from the public checkout. Confirm that neither image contains a credential, because the artifacts of a public repository can be downloaded by any signed-in user.
- **Test scenarios:** the contract tests change for the split:
  - `build-and-push.needs` lists every qualification job, and every `qualificationCommands()` row names its new job;
  - every job has the three-way `runs-on` expression, its checkout contract, its permissions and a numeric `timeout-minutes`;
  - `CI_IMAGE` carries no `run_attempt`; builder names carry the job and the attempt;
  - every consumer receives the image tag and the PostgreSQL digest from `build` outputs, and pulls nothing by `:latest`;
  - the cleanup job runs only on Forgejo, needs every consumer, runs with `always()` and removes every run-scoped image tag the workflow creates;
  - every Forgejo job starts by removing the workflow's run-scoped images older than one day on its own daemon, and selects nothing else;
  - no step that builds the `production` target imports a BuildKit cache, and `build-and-push` needs `production-image`;
  - the fixed-name uploads set `overwrite: true`;
  - each storage step's job matches `storeProvider`, and the three `master`-only writes carry the head-of-`master` guard;
  - every evidence upload has its forge twin under a job-specific name;
  - no label or `if:` reads a repository variable;
  - a failing command in any job fails that job, and `build-and-push` does not run.
- **Verification:**
  - `PublicationWorkflowTest` and `PythonBoundaryTest` pass.
  - The roadmap records one completed `master` run per forge, with its id and duration, together with the handoff measurements and the Q2 answer.

### U14. Backend shards in CI

- **Goal:** the backend lanes run as parallel shard jobs, and one merge job publishes the coverage report and the pull-request comment.
- **Requirements:** R1, R2, R4, R6, R9, R10, KTD1, KTD5, KTD6, KTD16, KTD17.
- **Dependencies:** U5, U13.
- **Files:**
  - `.github/workflows/ci.yaml` (the shard matrix, the merge job, the coverage-artifact and comment steps that leave `quality-gate`, and the baseline step's source of metrics);
  - `PublicationWorkflowTest.php`;
  - `packages/baander-dev-ci/tests/Backend/BackendCoverageTest.php` (only if the report format changes);
  - `continuous-integration.md` (the `backend-verification` artifact and the coverage sections) and `backend-runners.md`.
- **Approach:**
  - The matrix assigns lanes so that no shard's predicted time exceeds the longest stack lane. The starting point is ordinary plus native in one shard and two stack lanes in each other shard. The first measured run tunes the assignment, and the job count stays inside KTD6's cap.
  - The matrix sets `fail-fast: false`.
  - Every shard uses the same `BAANDER_TEST_PROCESSES`, the `build` job's seed, run id and PostgreSQL digest, `BAANDER_TEST_TIMEOUT=5400` and `timeout-minutes`.
  - Shard evidence leaves out the per-lane copies of `run/` that `collectLane` brings back. Today's artifact is about 590 MB per run.
  - The merge job runs with `if: ${{ !cancelled() }}` and fails unless every shard succeeded (R4). It computes the metrics and posts the comment.
  - `build-and-push` stores the baseline from the merge job's metrics (KTD17).
- **Test scenarios:**
  - A contract test checks that the matrix's lane lists are disjoint and together equal the coordinator's lane names for the configured process count.
  - The merge job needs every shard and downloads only the success-only merge inputs.
  - The baseline steps sit in `build-and-push` behind the head-of-`master` guard, and the comment and baseline steps keep their forge twins.
- **Verification:**
  - Run the full suite with a second seed under the shard assignment.
  - Check that the merged coverage of a GitHub run equals the local merged run of the same commit in line totals. A difference is investigated before the unit is declared done.
  - The roadmap records the run that meets R6, and `build-and-push` ran in that run.

---

## Verification Contract

| Check | Command | Applies to |
|---|---|---|
| Tooling suite, CI runtime | In the CI image, as CI runs it: `docker run --rm --network none -e XDEBUG_MODE=off <image> sh -c 'umask 022 && exec vendor/bin/phpunit -c phpunit-tooling.xml.dist --exclude-group registry-python-subject'`, and the same with `--group registry-python-subject` and `REGISTRY_SUBJECT_PYTHON=/usr/bin/python3`; under ParaTest once U7 lands | U1, U3-U5, U7-U9, U11, U12 |
| Focused backend tests | `BAANDER_TEST_IMAGE=<image> bash scripts/test-backend-container.sh <paths>` | every unit that changes `tests/` or the runner |
| Full backend coverage | `BAANDER_TEST_IMAGE=<image> BAANDER_TEST_PROCESSES=4 make phpunit PHPUNIT_OPTIONS='--random-seed <seed>'`, then `php scripts/compare-backend-runs.php <reference> <candidate>` | phase B, U5, U14 |
| Application static checks | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`; `composer check:imports` in the check container | changed `src/` or `tests/` |
| Tooling static checks | `composer analyse:tooling`, `composer check:tooling-format`, `composer check:tooling-architecture` in the check container; `.php-cs-fixer.tooling.php` on touched workflow packages and `scripts/` | changed `packages/` or `scripts/` |
| Dependency inventories | `composer run-script --timeout=720 check:php-dependencies:local`, `composer check:js-dependencies:local` | U1, U12 |
| Workflow contracts | `PublicationWorkflowTest.php`, `PythonBoundaryTest.php` through the focused backend runner | every workflow change |
| CI image | `php scripts/build-application.php --target ci --revision "$(git rev-parse HEAD)" --tag <tag>`, streamed to a log | U1, U12, the phase B runs |
| Documentation | `prose-fix` audit on changed prose; `git diff --check` | every unit with doc changes |
| CI runs | named GitHub and Forgejo run ids, read at the next checkpoint | U1, U2, U10, U13, U14, U15 |

Exit thresholds: R6 is at most 70 minutes on a warm GitHub run, R18 is at least 25% less elapsed time, and R2 is zero differences.

Before every reference and candidate run, check the hard-linked dependencies against the worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`). Timings measured before 19:08 CET on 2026-12-12 are not comparable with later ones.

## Deferred / Open Questions

These entries are review items left for the author. They do not block implementation.

### From 2026-12-12 review

- **R9 cannot hold when a failed backend shard is re-run** — Requirements, R9 (re-run reuse) (P2, coherence, confidence 75)

  When one shard fails and only the failed jobs are re-run, the merge reads the passed shards' inputs from the first attempt and the re-run shard's input from the second. R9's first clause promises that re-run, and its last clause, "a backend merge never mixes results from different attempts", forbids that merge. The shard design (KTD16) is safe: every input comes from the same images, seed, run id and database digest, and a failed or partial attempt uploads no merge input. Only R9's wording overstates the rule.

  Change: R9's last clause reads "a backend merge reads only successful shard outputs of the same run (the same image ID, seed, run id and database image digest), and never the output of a failed or incomplete shard attempt."

---

## Definition of Done

**Global**

- Every unit's verification passed, and each landing is recorded in `ROADMAP.md` under "Test-suite running time, 2026-12-12" with its checks and results. Research-agent figures are attributed, and what was not verified is named.
- `compare-backend-runs.php` showed no difference for phase B and for the shard merge.
- A GitHub `master` run met R6, or the roadmap records the measured gap and its cause.
- A Forgejo run of the split workflow completed.
- The `CONCEPTS.md` entry for "Backend shard" matches the code. The coordinator solution document matches the code.
- No abandoned experiment code remains in the diff, including the uncommitted FFmpeg-argument build of U12.
- The session entry is updated at each landing and deleted when the work ends. Peers were messaged before each landing and after each push.

**Per unit**

- The unit's test scenarios exist and pass. The changed area's static gates pass.
- The commit message states only checks this session ran, following the verified-commit-claims skill.
- The unit landed on `master` and was pushed to both remotes.
