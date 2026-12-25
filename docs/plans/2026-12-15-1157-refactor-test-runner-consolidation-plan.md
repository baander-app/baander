---
title: Test Runner Consolidation and Targeted CI Runs - Plan
type: refactor
date: 2026-12-15
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Test Runner Consolidation and Targeted CI Runs - Plan

## Goal Capsule

- **Objective:** A developer or agent finds and runs any Baander test suite through one documented command that says what each suite needs. A push to `master` or a pull request runs only the CI checks its changes can affect, and a scheduled run still runs every check.
- **Means:** `scripts/test.php` over a suite catalog that composes the existing `baander-dev-*` entry points (KTD1 to KTD7), then diff selection in a `select` job against the last green `master` (KTD8 to KTD12).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A suite cannot move behind the command without rewriting its orchestration: keep its current body, run it through a catalog entry, and record the case in ROADMAP.md.
  - A change would touch a file under `docker/prod/`: stop; the user must name that file and the change.
  - A selection rule would let `build-and-push` publish after a check failed, was cancelled, or was skipped without being deselected: stop and keep the whole run (R13).
  - The runner image's PHP cannot run `scripts/test.php`: stop U1 and record the finding.
  - U9's replay shows selection would have saved less than a tenth of the check jobs' minutes: finish U9 and U10, record the figure in ROADMAP.md, and ask the owner before U11.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit and is pushed to `origin` and `baander-github` (AGENTS.md). Until U8, every moved entry point leaves a delegating file at its old path, so every intermediate `master` stays green (KTD14). Selection goes live (U11) only after the scheduled full run (U10) has passed once on GitHub.
- **Who finishes:** `ce-work` implements and verifies; `ce-code-review` runs over each phase before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Replace the 78 `scripts/test-*` entry points with `php scripts/test.php`, which lists, describes and runs every suite from one catalog. Make, the workflows, package code, the Playwright fixtures, the release skill and the developer guide then call only that command. CI then runs only the check jobs that the changes since the last green `master` can affect, runs everything on a schedule and on demand, and publishes images only when every check either passed or was deselected.

### Problem Frame

Running a Baander test suite means knowing which of 78 files in `scripts/` to call. Most of the 41 shell files are three-line wrappers around the PHP file of the same name, so the 78 files hold about 45 suites. Seven of those wrap another suite, and several double as hooks or child processes that package code starts by path. Each suite resolves its own time budget, artifact directory and argument syntax, with five artifact-directory conventions between them. The developer guide names the files on 25 pages, and the release skill keeps its own copy of path lists that has already drifted from the workflow it mirrors (`docs/solutions` learning on release site paths, see Sources). Nothing tells a contributor which suites exist, what each needs from the host, or how long it may take.

CI has the opposite problem: it runs everything. Every push to `master` and every pull request runs the whole `ci.yaml` graph, about 30 jobs taking 27 to 33 minutes from the first job's start on GitHub (runs 49084019310, 49337546368 and 49520506280). A change to `ui/web` alone still runs six backend shards, the registry jobs and the DSP checks. Since `3f2d1d3ba` a newer push cancels the run in progress, so a burst of pushes leaves several cancelled runs and one full one. The owner asked on 2026-12-14 for runs that select their suites from the diff.

### Key Decisions

- KD1. **One command over the existing dev packages, not a new test runner.** (session-settled: user-directed — chosen over writing a new test runner: the `baander-dev-*` packages already hold the orchestration, and the problem is the entry points, not the runner.) Governs R1, R2, R3, R4.
- KD2. **The `test-*` files are removed, not kept as aliases.** AGENTS.md's pre-release policy removes obsolete paths and adds no compatibility layers. The delegating files of KTD14 exist only between a unit and U8. Governs R6.
- KD3. **Targeted runs select from the diff against the last green `master`, and every check runs on shared inputs, on a schedule and when the diff cannot be trusted.** From the owner's question of 2026-12-14 (ROADMAP.md, "Test runner consolidation"). Governs R9, R10, R11, R12.

### Requirements

**One command**

- R1. `php scripts/test.php list` prints every runnable suite with its purpose, host requirements, image roles, time budget and artifact location, and `php scripts/test.php --help` documents every subcommand.
- R2. `php scripts/test.php run <suite> [arguments]` reaches every behaviour of the current `test-*` files: each mode, variant and environment switch, with arguments after the suite id passed through unchanged.
- R3. A suite run keeps the exit codes callers depend on today: 0, 1, 2 for usage, 64 for an unsupported browser engine, 78 for a missing host prerequisite, a `CommandFailure`'s own code, and the drivers' 128 plus the signal number after SIGINT or SIGTERM. The command's own failures (catalog error, launch failure) exit 70.
- R4. Each catalog entry names its time budget, `list` shows the value resolved for the current environment, and the suite's own driver enforces it. The CI steps that bound a suite with `timeout` today keep that bound.
- R5. Package code, hooks, child entry points, in-container re-entries and Playwright fixtures reach their entry points through the command, never by a path under `scripts/test-*`.

**Removal**

- R6. `scripts/` holds no `test-*` file. Make, every workflow, the release skill, `php-dependencies.json`, package tests, `relay/README.md`, the developer guide and the public website's documented claim name the command instead.
- R7. The commit-claims hook recognises a suite run through the command as a test run, and as a browser check when the suite drives a browser.
- R8. `make test SUITE=<id> ARGS=<arguments>` and `make test-list` run and list suites; the existing `make phpunit` and `make paratest` targets keep their behaviour through the command.

**Targeted runs**

- R9. A push to `master` or a pull request runs every check job whose catalog paths match a file changed between the last green `master` run and the commit under test, and skips the others.
- R10. Every check runs when a changed path is a shared input, when a changed path is claimed by no catalog entry, when no green base is found, or when selection itself fails.
- R11. A daily scheduled run and a manual dispatch run every check, a newer push cancels neither, and neither publishes an image.
- R12. Each run states in its log which checks it selected and why: the base run and commit, the changed paths that selected each check, or the reason it ran everything.
- R13. `build-and-push` publishes only when the selection job succeeded, `build` and `production-image` succeeded, and every other check either succeeded or was skipped because selection deselected it. A check skipped for any other reason blocks publication. Coverage baseline steps run only when `quality-gate` succeeded.
- R14. `php scripts/test.php select --base <ref>` gives the same selection locally, and the release skill's gates use it.

### Success Criteria

- A push to `master` that changes only `ui/web/src/**` finishes on GitHub without starting the backend shards, the registry jobs or the DSP checks, and `build-and-push` succeeds.
- `rg -n 'scripts/test-'` over tracked files finds matches only in `ROADMAP.md`, `docs/plans/`, `docs/solutions/` and `docs/model-behavior/`.
- The first scheduled full run after U10 passes on GitHub.
- ROADMAP.md records the job-minutes selection would have saved over recent `master` runs (U9's replay). Run duration does not shrink with selection while `production-image` (30.9 min in run 49520506280) is the critical path; that job's time is a separate roadmap item.

### Scope Boundaries

- The orchestration inside the `baander-dev-*` packages stays as it is (KD1). Suites move behind the command; their drills are not rewritten.
- `website.yaml`, `audio-core.yml`, `dependency-advisories.yaml` and the image workflows (`ffmpeg`, `runner`, `nginx`, `postgres`) keep their own triggers.
- `ui/rn` and Essentia stay out of scope (AGENTS.md).
- Considered and not built:
  - A supervising parent process that bounds every suite with a limit, a grace and exit 124. Every driver already bounds its run through `ExecutionContext::bounded`, and the CI steps that need an outer bound already carry `timeout`. A hang therefore ends as a timed-out step within minutes, and adding supervision later touches no stored data or shared interface. Evidence that would change this: containers leaked by hung suites.
  - Selecting individual PHPUnit files inside the backend suite. The backend runs whole or not at all, because `quality-gate` merges all six shards and compares coverage against the full baseline (learnings, see Sources). Evidence that would change this: a coverage merge that tolerates missing lanes.
  - Remembering suite results across runs (a result cache). The green-run base already gives that effect at job level.
  - Narrowing the jobs that run the CI image below its whole build context. They start the whole image, so any file in it can reach them (KTD8). Selection data from a few weeks of runs would show which exclusions are safe.
  - Audits that list unclaimed files or scan tests for files their job does not claim. Rule 4 of KTD8 already runs everything for an unclaimed path, and the daily full run catches a missed reader within a day. Evidence that would change this: a check skipped wrongly more than once.
  - Forcing full selection after a failed scheduled run until a full run passes. A failed scheduled run is already a red run on `master`, and the rule would make every push run everything for up to a day. Evidence that would change this: a red scheduled run hidden behind green targeted runs for more than a day.
  - Verifying units on pull-request runs before landing. AGENTS.md lands work on `master` without waiting for hours-long CI; KTD14 keeps each landing safe instead.

#### Deferred to Follow-Up Work

- Unifying the five artifact-directory conventions; the catalog records each suite's convention.
- Porting the raw-Docker shell drills (transcode adaptive and publication browser drills) to `Client` and `ResourceLedger`.
- Deriving `website.yaml`'s path list and the release skill's `SITE_PATHS_RE` from the catalog.
- Retiring `dsp-analysis.yaml`, which duplicates `ci.yaml`'s `dsp-quality`.
- U7 of the test-suite running time plan (ParaTest for the tooling suite).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The entry point is `scripts/test.php`, a composition file in the CLI layer.** Deptrac lets only `scripts/*.php` reach the qualification, registry and environment packages and the relay's `Baander\Registry\` helpers (`deptrac-tooling.yaml`, CLI ruleset), so the file that maps suite ids to package entry callables must live there. An extensionless `scripts/test` would escape SourcePolicy, Deptrac, PHPStan and php-cs-fixer, which all scan `*.php`; Make targets give the short form instead (R8). A dispatcher class in `baander-dev-ci` would need a widened RelayHelpers rule, which is a policy change. `scripts/test.php` loads `relay/vendor/autoload.php` only inside the registry compositions, because most CI jobs and the proxy image have no relay vendor. Each entry's `Requirements::check()` call stays in its composition, because neither the Acceptance nor the Fixtures layer may use the Runtime layer.
- KTD2. **The catalog is data beside the tooling defaults, read in two layers.** `packages/baander-configuration/resources/test-suites.json` holds the suite entries and the CI job records. `Baander\Configuration` reads it and owns the entry-point lookup (id, kind, PHP ini settings, argv prefix), because `ToolingConfiguration` and the `Fixtures\Worker` drills must resolve hook ids and may depend on Configuration but not on `baander-dev-ci`. `Baander\DevCi\Suites\SuiteCatalog`, in a new Deptrac layer that may use Core, Configuration, Filesystem and Process, builds on that reader for the remaining fields. An entry names its id, summary, kind (`suite`, `preset`, `hook` or `child`), driver key, image roles by `ImageCatalog` role, its time budget by `tooling-defaults.json` budget name and the variable or flag that overrides it, PHP ini settings, host requirements, browser engines, artifact location and CI job. A job record names the job, its own path claims with their exclusions, and the suites it runs. Image references and `/var/www/html` never appear as literals (SourcePolicy `default-image` and `application-root`). JSON follows the `tooling-defaults.json` precedent and lets the `select` job read the catalog before any image exists. The file joins AGENTS.md's shared hot spots.
- KTD3. **Arguments are parsed by hand, following `DevEnvironment\Cli`, not by Symfony Console.** This answers the roadmap's proposal of a Console command. Console is absent from `scripts/vendor`, would add about nine packages to `scripts/composer.lock` and to every disposable container that copies `scripts/vendor`, and has not been run on the runner image's PHP, which lacks iconv, intl, pcntl and posix. The command's surface is six subcommands (`list`, `run`, `hook`, `child`, `select`, `gate`), and `docs-book/part-2-developer-guide/getting-started/workflow-tooling.md` already states that entry points expose their own documented arguments.
- KTD4. **`run` calls the composed entry in-process and adds no supervision.** It resolves the entry, calls it with the remaining arguments, and returns its exit code; a `shell` entry runs as a child process with inherited standard streams. The drivers keep their own budgets (`ExecutionContext::bounded`) and signal handling, so exit codes and cleanup are unchanged (R3, R4). `list` shows each budget as `ToolingConfiguration::forRepository` resolves it, so local `tooling.budgets` settings, environment overrides such as `BAANDER_TEST_TIMEOUT=5400`, and flags such as `StackIsolation --timeout` are reflected. The CI steps that wrap a suite in `timeout` today keep it; the movie endpoint browser suite's `timeout 300s` moves from its wrapper to the step that runs the preset. After the entry returns, `run` prints one summary line on stderr with the suite, its exit code and its duration, so a suite's stdout stays byte-identical.
- KTD5. **Hooks and children are catalog ids behind a minimal argv prefix.** `BAANDER_TEST_TWO_COMMAND_CHECKPOINT`, `BAANDER_TEST_CONTROL_CAPACITY_CHECKPOINT` and `BAANDER_TEST_AUTOSCALING_CHECKPOINT` carry a hook id, and the lookup in `Baander\Configuration` turns an id into `[PHP_BINARY, <the entry's ini settings as -d flags>, <root>/scripts/test.php, hook|child, <id>]`, to which the callers append the positional arguments they pass today. An unknown id fails when the configuration is built. `ToolingConfiguration` keeps its saved `checkpoint` key and its `name` and `path` fields, because previews and the persistent instance persist that shape; only how the value resolves changes. The `hook` and `child` subcommands print no summary and run no preflight: the Playwright capacity bridge speaks JSON lines over stdout, and the proxy's `--inside` mode runs in `nginx:alpine` with Alpine PHP, `sockets` and Swoole only. Hooks and children never appear in `list` and are never selected.
- KTD6. **Logic that lives in `scripts/` moves into the package that owns its domain, and shell drills move out with only their root resolution changed.** The PHP bodies become package classes, their global functions methods, as SourcePolicy's `composition-helper` rule requires. The dev database drill, the Xdebug drill and the host check go to `packages/baander-dev-qualification/src/Acceptance/`: they use `Acceptance\Support` and `Images\Inventory\SafeTar`, which the Development layer may not use, and `baander/dev-qualification` already requires `baander/dev-environment` and `baander/images`, so moving them into `baander-dev-environment` would create a package cycle. The Acceptance layer gains Inventory in `deptrac-tooling.yaml`. The four shell drills move next to what they test and run through a catalog driver of kind `shell`, which starts them in the repository root and passes `BAANDER_ROOT`. Their first line, which today derives the root from `dirname "$0"`, reads that variable instead.
- KTD7. **Wrappers become presets, and chains run in-process.** A preset names a base suite, extra arguments, environment, and its browser engine. Work a wrapper did beyond setting variables moves into a package entry: writing the movie recovery profile, resolving the Docker target once for the dev-environment chain, and refusing an unsupported browser engine with 64. A chain's parts run in order inside one `run` and stop at the first failure.
- KTD8. **Selection is a pure function inside the command.** Given the catalog, the changed paths and the base finder's verdict, it returns `run` or `skip` for each selectable check job with a reason. The rules are ordered:
  1. A scheduled or manual run, or no usable base, selects everything.
  2. Any changed path that matches the catalog's shared-input globs selects everything.
  3. Paths in the catalog's ignore list, pinned equal to `ci.yaml`'s `paths-ignore`, are dropped.
  4. Any remaining path that no job claims selects everything, naming the path.
  5. Otherwise a job runs when its claims match a changed path.

  Shared inputs include the selection's own code: `packages/baander-dev-ci/**`, `scripts/test.php` and the catalog. Every job that needs `build` runs the CI image or its worker target, so each claims the image's whole build context, minus exclusions that a test backs. The first exclusion is `ui/web/src/**` for the backend group, backed by a test that no file under `src/` or `tests/` reads it. The browser jobs and the two runtime drill jobs, which serve or build the web client, keep `ui/web/src` claimed. The backend checks (`backend-runtime`, the six `backend-shard` legs, `quality-gate`) share one decision. `build` and `production-image` are not selectable and always run. Changed paths come from `git diff --no-renames -z --name-only <base> <head>`, so a rename selects the owners of both names and a deletion selects the deleted file's owner. Locally, `select` without `--head` diffs the working tree, untracked files included.
- KTD9. **The base is the newest successful `ci.yaml` run on `master` whose commit is an ancestor of the commit under test, read from the forge's runs API.** On GitHub that is `GET /repos/{owner}/{repo}/actions/workflows/ci.yaml/runs` with `branch=master` and `status=success`, filtered client-side to push, schedule and dispatch runs from this repository (`head_repository.full_name`), with `actions: read`. On Forgejo 15 it is `GET /repos/{owner}/{repo}/actions/runs` with `workflow_id=ci.yaml`, whose SHA field is `commit_sha`; a scheduled run there may record its ref as `master`, so the finder accepts both forms. The current run is never its own base. A candidate whose commit is not an ancestor (`git merge-base --is-ancestor` exit 1, or 128 for an object the checkout lacks) is passed over for the next older one. The search stops after a fixed number of pages. A base equal to HEAD gives an empty diff, which the log states. The check-out step already fetches HEAD's full history, so the ancestry test and the diff need no extra fetch. The request follows `PackageStore`'s pattern: curl through `EngineExecutor`, with the token on standard input. A diff against `github.event.before` was rejected: of the ten GitHub `master` push runs from `b1d2d8b34` to `f78b05e76` (2026-12-14 and 15), four were cancelled and three failed, so a diff from the previous push would leave changes untested.
- KTD10. **Check jobs stay static and read one output each, and selection never fails the run.** The `select` job declares one output per selectable check job, set to `run` or `skip`. Each such job adds `select` to its `needs` and runs `if: needs.select.outputs.<job> != 'skip'`; both forges add an implicit `success()` to that condition. So `select` catches every error after checkout, logs it, sets no output and exits 0, which runs everything. `build` and `production-image` do not wait for `select`, so selection adds nothing to the critical path. No dynamic matrix is used: Forgejo expands a matrix before it evaluates `if:`, an empty matrix may block its dependents, and Forgejo drops outputs over 1 MiB.
- KTD11. **`build-and-push` lists `select`, `build` and every check job directly, and its first step is `php scripts/test.php gate`.** The job runs on `!cancelled() && !contains(needs.*.result, 'failure') && !contains(needs.*.result, 'cancelled') && needs.select.result == 'success'`. The gate step reads `toJSON(needs)` and accepts the run only when `build` and `production-image` succeeded and every other job succeeded or was skipped while `select`'s output for it says `skip`. That closes the case where a failed `build` skips its consumers, which the result-only condition would count as covered. Forgejo's `success()` and `failure()` see only direct needs, and a Forgejo matrix job reports `cancelled` ahead of `failure`, which is why every job is listed directly. The four coverage-metrics steps (the two downloads and the two stores) also require `needs.quality-gate.result == 'success'`; unguarded, the downloads fail every run that skipped the backend, and a red run never becomes a base. `PublicationWorkflowTest`'s pins on `build-and-push` change on purpose, and its expression evaluator learns `needs.*.result`, `toJSON`, `contains`, `cancelled()` and the implicit `success()`.
- KTD12. **A full run has a concurrency group of its own and never publishes an image.** Scheduled and manual runs use `ci-full-${{ github.run_id }}`, so no push and no other full run cancels them. Image publication requires `github.event_name == 'push'`. A full run may save the BuildKit and yarn caches and the coverage baseline.
- KTD13. **The commit-claims hook reads the command's summary line.** The hook (`.agents/hooks/commit-claims-guard.py`) treats a passing `scripts/test.php run` summary line as a test run, and as a browser check when the catalog lists browser engines for that suite; it reads `test-suites.json` to decide. A run with no summary line, as after a `timeout` kill, counts as not run. The hook accepts both the old script names and the summary line until U8.
- KTD14. **Each unit that moves an entry point leaves a delegating file at its old path until U8.** U3, U4 and U5 change what callers in `ci.yaml`, two wrapper scripts and package tests start by path. A thin `scripts/test-*` file that hands over to `php scripts/test.php run|hook <id>` keeps those callers working until U6 switches them, so each landing is green on its own. U8 removes these files with the rest (KD2). Each landing is then verified by the next GitHub run before a unit that depends on it lands: U8 waits for a green run of U6, and U11 for a green scheduled run.

### High-Level Technical Design

How a suite runs (KTD1, KTD4, KTD5, KTD7):

```mermaid
flowchart TB
  caller[Make, workflow step, package code, Playwright fixture] -->|php scripts/test.php run id args| cmd[scripts/test.php]
  cmd --> catalog[catalog: Configuration reader, DevCi SuiteCatalog]
  cmd -->|in-process call, chain parts in order| entry[package entry: DevQualification, DevRegistry, DevEnvironment, DevCi Backend]
  cmd -->|kind shell, BAANDER_ROOT| drill[moved shell drill]
  entry -->|hook or child by id| prefix[php -d ini scripts/test.php hook id args]
  cmd -->|entry's exit code, summary line on stderr| caller
```

How a run selects its checks (KTD8, KTD9, KTD10):

```mermaid
flowchart TB
  start[select job] --> ev{schedule or manual?}
  ev -->|yes| all[run every check]
  ev -->|no| base{green ancestor run found?}
  base -->|no, or any error| all
  base -->|yes| diff[git diff --no-renames base head]
  diff --> shared{shared input changed?}
  shared -->|yes| all
  shared -->|no| claimed{every remaining path claimed?}
  claimed -->|no| all
  claimed -->|yes| pick[run jobs whose claims matched, skip the rest]
  all --> out[one output per selectable job, reasons in the log, exit 0]
  pick --> out
```

The job graph after U11 (KTD10, KTD11):

```mermaid
flowchart TB
  build --> consumers[image consumers, each with if output is not skip]
  select --> consumers
  select --> others[other check jobs, each with if output is not skip]
  prod[production-image] --> publish
  consumers --> publish[build-and-push: gate step checks each job against select's outputs]
  others --> publish
  build --> publish
  select --> publish
```

### Assumptions

The user's standing instruction (2026-12-12, repeated 2026-12-15) is to work autonomously and take the recommended option, so these scope bets were not confirmed:

- Targeted selection applies to pushes to `master` as well as pull requests, because the owner's question was about `master` pushes.
- `build`, `production-image` and `build-and-push` run on every push, so every `master` commit still gets its revision tag.
- The scheduled full run is daily, at an off-peak minute, on both forges.
- Hooks are referenced only by catalog id; no environment variable accepts a path any more.
- The shell drills keep their bash bodies apart from their root resolution.
- The public website's documented claim changes with the testing guide, and the next website deploy carries it; this work does not deploy the site.
- Forgejo results cannot be read from this host (no API token), so Forgejo verification is the owner's or a later session's; GitHub runs are the evidence.

### Risks & Dependencies

| Risk | Mitigation |
| --- | --- |
| A job reads a file it does not claim, so selection skips it when that file changes | Image consumers claim the whole build context (KTD8); the backend group's one exclusion is backed by a test; the daily full run catches the rest |
| A landing of U3, U4 or U5 breaks a CI job that still calls the old path | Delegating files until U8 (KTD14) |
| Hook id contract breaks a drill only CI runs (two-command browser checkpoint, capacity checkpoints) | U5 tests the lookup and the bridge; the next GitHub run of `worker-chromium`, `worker-firefox`, `worker-runtime-drills` and `web-runtime-drills` is checked before U8 |
| Forgejo's workflow token may not read `/actions/runs`, so every Forgejo run quietly selects everything | Selection logs the reason; ROADMAP.md records Forgejo as not verified, and the owner checks one Forgejo `select` log after U11 |
| Selection saves little, because `production-image` bounds run duration and a lagging green base widens diffs | U9's replay measures it before U11, with a stop condition in the Goal Capsule |
| Shared hot spots (`ci.yaml`, `Makefile`, `deptrac-tooling.yaml`, `PublicationWorkflowTest`, `AGENTS.md`, `CONCEPTS.md`, `ROADMAP.md`, the new catalog) collide with parallel sessions | The lead owns them and announces landings (AGENTS.md, Parallel sessions) |

### Sequencing

| Group | Units | Owner | Starts after |
| --- | --- | --- | --- |
| Command core | U1 | lead | now |
| Presets | U2 | worker | U1 |
| Package moves | U3 | worker | U1 |
| Shell drills | U4 | worker | U1 |
| Hooks | U5 | worker | U1 |
| Callers and hook recognition | U6 | lead | U2 to U5 |
| Docs and website claim | U7 | worker | U6 |
| Removal | U8 | lead | U7, and a green GitHub run of U6 |
| Selection | U9, then U12 | worker | U1 |
| Scheduled run | U10 | lead | now |
| Workflow selection | U11 | lead | U9, U10, and one passing scheduled run |

U2 to U5 touch disjoint files except the catalog and `scripts/test.php`, which each extends, and `ci.yaml`, which U5 edits for the checkpoint steps. U9 adds job records to the same catalog, and U11 edits `ci.yaml` after U6 or before it. The lead merges those edits in landing order.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
| --- | --- | --- | --- |
| U1 | Suite catalog and the command | `scripts/test.php`, `packages/baander-dev-ci/src/Suites/`, `packages/baander-configuration/`, catalog | none |
| U2 | Presets for wrapper suites | catalog, `packages/baander-dev-qualification/src/Fixtures/Worker/`, `packages/baander-dev-environment/src/` | U1 |
| U3 | Script logic into packages | `packages/baander-dev-qualification/src/Acceptance/`, `packages/baander-dev-qualification/src/Fixtures/Media/` | U1 |
| U4 | Shell drills leave `scripts/` | `packages/baander-dev-qualification/drills/`, `packages/dsp/`, `tests/Fixtures/DiscMenus/native/` | U1 |
| U5 | Hook and child contract | `ToolingConfiguration.php`, `Fixtures/Worker/*`, `ProxyQualification.php`, `capacity-fixtures.ts` | U1 |
| U6 | Callers switch to the command | `.github/workflows/*.yaml`, `Makefile`, package tests, `PublicationWorkflowTest.php`, `php-dependencies.json`, release skill, `.agents/hooks/` | U2, U3, U4, U5 |
| U7 | Docs and website claim | `docs-book/`, `relay/README.md`, `ui/site/features/developers.php` | U6 |
| U8 | Remove the `test-*` files | `scripts/test-*` | U6, U7 |
| U9 | Job records and `select` | catalog, `packages/baander-dev-ci/src/Suites/` | U1 |
| U10 | Scheduled and manual full runs | `.github/workflows/ci.yaml`, `PublicationWorkflowTest.php` | none |
| U11 | Selection in the workflow | `.github/workflows/ci.yaml`, `PublicationWorkflowTest.php` | U9, U10 |
| U12 | Release gates use the selection | `.agents/skills/release/` | U9 |

### U1. Suite catalog and the command

**Goal:** `php scripts/test.php list`, `run`, `hook`, `child` and `--help` work over a typed catalog, and the suites that call one package entry directly (families F1, F2, F3 and F8 in the repository dossier) run through it.

**Requirements:** R1, R2, R3, R4; KD1.

**Dependencies:** none.

**Files:**
- Create `packages/baander-configuration/resources/test-suites.json` and its reader and entry-point lookup in `packages/baander-configuration/src/`.
- Create `packages/baander-dev-ci/src/Suites/` (catalog, entry value, argument parser).
- Create `scripts/test.php`.
- Modify `deptrac-tooling.yaml` (new Suites layer; the CLI ruleset may use it) and `AGENTS.md` (the catalog joins the shared hot spots).
- Create `packages/baander-dev-ci/tests/Suites/SuiteCatalogTest.php`, `CommandTest.php`, a configuration-package test for the lookup, and a launcher test that starts `scripts/test.php` with a fake `docker` on `PATH`. These run in `tooling-regressions` and in the pcntl-free `tooling-runner-image` job.

**Approach:**
- Catalog shape per KTD2; `run` per KTD4; arguments per KTD3.
- Compose the direct entries in `scripts/test.php`: the worker drills (`X::main($args, $root)`), the web, messaging and startup drills (`X::main($root)`), the registry qualifications (with the `StorageValidator` composition `scripts/test-registry.php` does today), registry static, backend coordinator, stack isolation, and the operator cleanup PHPUnit alias.
- Keep each family's exit-code map (`Runtime::status`, the registry's 1..255 rule, the backend's 2-or-1 rule).
- The old `test-*` files stay and keep working.

**Patterns to follow:** `packages/baander-dev-environment/src/Cli.php` (hand parsing, usage exit 2), `packages/baander-dev-qualification/src/Fixtures/Runtime.php` (exit-code map), `packages/baander-dev-ci/tests/Backend/BackendCoordinatorTest.php` (launcher tests with a fake `docker`).

**Test scenarios:**
- `list` prints every entry of kind `suite` or `preset` with summary, requirements, image roles, resolved budget and artifact location, and no `hook` or `child` entry.
- `list` with `BAANDER_TEST_TIMEOUT=5400`, or with a local `tooling.budgets` setting, shows the raised backend budget.
- `run nosuch` exits 2 and names `list`.
- A catalog entry naming an unknown budget, image role or driver key fails `SuiteCatalogTest` with the entry id; two entries with one id fail it too.
- `run <suite> --flag value` passes `--flag value` unchanged to the entry.
- A composed entry returning 78 makes `run` exit 78; one throwing `InvalidArgumentException` exits 2; an unreadable catalog exits 70.
- The summary line appears on stderr only, after the entry returns; a suite's stdout is unchanged.
- `hook <id>` runs a hook entry with no summary; `run <hook id>` exits 2.
- The launcher test passes on the runner image's PHP (no pcntl, posix, iconv or intl).

**Verification:** every directly composed suite runs through `run` with the same result as its `test-*` file; the catalog test, launcher test, PHPStan, Deptrac and the source policy pass.

### U2. Presets for wrapper suites

**Goal:** The suites that today wrap another suite run as catalog presets, and chains run in-process (KTD7).

**Requirements:** R2, R3.

**Dependencies:** U1.

**Files:**
- Modify `packages/baander-configuration/resources/test-suites.json` (presets `unit`, `functional`, `dev-worker-source`, `two-command-deployment`, `movie-endpoint-browser`, `movie-recovery-browser`, `dev-environment`).
- Modify `packages/baander-dev-qualification/src/Fixtures/Worker/` (movie recovery profile, browser engine refusal) and `packages/baander-dev-environment/src/` (the dev-environment chain with one resolved Docker target and `--components-only`).
- Modify `scripts/test.php` for the new compositions.
- Test: `packages/baander-dev-ci/tests/Suites/PresetTest.php`, plus tests beside the moved package code.

**Approach:** A preset resolves to its base suite with merged arguments and environment. The dev-environment chain runs its database, worker-source and acceptance parts in order and stops at the first failure.

**Patterns to follow:** `scripts/test-two-command-deployment-container.php` and `scripts/test-dev-environment-container.php` for current behaviour.

**Test scenarios:**
- `run unit` starts the backend suite with `--testsuite Unit,StaticAnalysisRules`; extra arguments follow.
- `run functional` with no arguments runs `tests/Functional`; with a path, only that path.
- A preset's environment reaches the entry and does not leak into the caller's environment.
- `run two-command-deployment` with an unsupported `BAANDER_TEST_BROWSER_ENGINE` exits 64 before starting containers.
- `run dev-environment --components-only` stops after the database and worker-source parts; a failing database part stops the chain with its code.

**Verification:** each preset reproduces its wrapper's behaviour; the development-safety and worker jobs pass on GitHub once U6 points them at the presets.

### U3. Script logic into packages

**Goal:** No suite logic remains in `scripts/` (KTD6).

**Requirements:** R2, R6.

**Dependencies:** U1. Runs beside U2, U4 and U5.

**Files:**
- Move `scripts/test-dev-database-container.php` (functions and the two drill classes), `test-dev-xdebug-container.php` and `test-dev-environment-host.php` into `packages/baander-dev-qualification/src/Acceptance/`.
- Modify `deptrac-tooling.yaml` (the Acceptance layer may use Inventory).
- Move `test-bluray-title-input.php` into `packages/baander-dev-qualification/src/Fixtures/Media/`.
- Move the browser checkpoint entry into `packages/baander-dev-qualification/src/Acceptance/`.
- Replace each moved file with a delegating file (KTD14); add their catalog entries and compositions.
- Tests beside each moved class in the package's `tests/`.

**Approach:** Global functions become methods, because package code may not call `scripts/` functions (SourcePolicy `composition-helper`). `Requirements::check()` calls stay in the compositions (KTD1). The Blu-ray check today loads the root autoloader; keep that requirement visible as a catalog host requirement if the moved code still needs application classes.

**Execution note:** Move without behaviour change; characterise the pure helpers (SQL checks, drill assertions) with unit tests before moving them.

**Test scenarios:**
- The dev database drill's check helpers give the same verdicts on recorded inputs before and after the move.
- `run dev-environment-host` exits 78 when a host prerequisite is missing, as the script does today.
- `run bluray-title-input --ffmpeg=<path> --hdmv_folder=<dir>` parses its options as before; a missing option exits 2.
- The delegating `scripts/test-dev-xdebug-container.sh` still runs the drill that `static-checks` calls.

**Verification:** `development-safety` and `static-checks` pass on GitHub with the delegating files; Deptrac and the source policy pass.

### U4. Shell drills leave `scripts/`

**Goal:** The four shell drills run through the command from new locations (KTD6).

**Requirements:** R2, R3, R6.

**Dependencies:** U1.

**Files:**
- Move `scripts/test-transcode-adaptive-browser.sh` and `scripts/test-transcode-publication-browser.sh` to `packages/baander-dev-qualification/drills/`.
- Move `scripts/test-dsp-analysis.sh` into `packages/dsp/`.
- Move `scripts/test-disc-menu-runtime.sh` to `tests/Fixtures/DiscMenus/native/`, whose README documents it.
- Replace each with a delegating file (KTD14); add catalog entries of kind `shell` with their environment switches (audio profile, video scenario, AAC implementation).
- Test: `packages/baander-dev-ci/tests/Suites/ShellDrillTest.php` with a fixture drill.

**Approach:** The `shell` driver runs `bash <path>` in the repository root with `BAANDER_ROOT` and the catalog environment, and passes the exit code through. Each drill's root line reads `BAANDER_ROOT`. The drills' own INT and TERM traps keep their 130 and 143.

**Test scenarios:**
- A fixture drill's exit code 3 comes back as 3.
- A fixture drill started from another working directory sees `BAANDER_ROOT` as the repository root.
- Catalog environment for a scenario reaches the drill.

**Verification:** `browser-playback`, `dsp-quality` and `dsp-analysis.yaml` pass on GitHub with the delegating files.

### U5. Hook and child contract

**Goal:** Package code and fixtures start hooks and children through the command by id (KTD5).

**Requirements:** R5.

**Dependencies:** U1.

**Files:**
- Modify `packages/baander-configuration/src/ToolingConfiguration.php` (checkpoint resolution through the lookup; the saved shape stays).
- Modify `packages/baander-dev-qualification/src/Fixtures/Worker/`: `OperatorConfiguration.php`, `OperatorScenario.php`, `OperatorQualification.php`, `OperatorCleanup.php`, `MediaControl.php`, `ControlCapacity.php`, `Autoscaling.php`, `Checkpoint.php`, `Lifecycle.php`, `Production.php`.
- Modify `packages/baander-dev-qualification/src/Fixtures/Http/ProxyQualification.php`.
- Modify `ui/web/tests/e2e/live-updates/capacity-fixtures.ts`.
- Modify the four callers that pass a checkpoint path today: `ci.yaml` (`worker-chromium`, `worker-firefox`), `scripts/test-movie-endpoint-browser.sh`, `scripts/test-movie-recovery-browser.php`, in the same commit.
- Catalog entries of kind `hook` and `child`, with the autoscaling re-entry's `memory_limit=512M`.
- Tests: `packages/baander-dev-qualification/tests/DevelopmentBrowserCleanupTest.php`, `WorkerOperatorNetworkTest.php`, `WorkerCleanupTest.php`, `HttpFixtureTest.php`, and the configuration package's tests.

**Approach:** The capacity re-entry drills (`ControlCapacity`, `MediaControl`, `Autoscaling`) pass their own hook id instead of their script path. `ProxyQualification` adds `scripts/test.php` to what it already copies (`scripts/vendor` and `packages`, which hold the catalog) in place of `scripts/test-websocket-proxy-logs.php`, and runs `hook websocket-proxy --inside`. The code that `hook` reaches loads no extension beyond what the proxy test image's PHP has.

**Test scenarios:**
- `BAANDER_TEST_TWO_COMMAND_CHECKPOINT=two-command-browser` resolves to the prefix plus `[phase, artifacts, origin, run id, web:9501]` at each checkpoint and `[cleanup, artifacts, base]` at cleanup.
- An unknown hook id fails when the configuration is built, before any container starts.
- A saved tooling configuration with `checkpoint: null`, and one with the old name and path, both load.
- The autoscaling hook's argv carries `-d memory_limit=512M`.
- The operator child starts through `scripts/test.php` and its exit code reaches the parent drill.
- The proxy `--echo` mode answers on the host through the hook; the `--inside` mode starts inside a container that holds only what `ProxyQualification` copies.
- The Playwright capacity fixture spawns the bridge hook and reads only JSON lines from its stdout.

**Verification:** the package tests pass; `worker-chromium`, `worker-firefox`, `worker-runtime-drills` and `web-runtime-drills` pass on GitHub after the landing.

### U6. Callers switch to the command

**Goal:** Every workflow, Make target, package test and tool calls the command, and the commit-claims hook credits its results.

**Requirements:** R2, R4, R6, R7, R8.

**Dependencies:** U2, U3, U4, U5.

**Files:**
- Modify `.github/workflows/ci.yaml`: 27 entries, keeping each step's `timeout`; the movie endpoint step gains the `timeout 300` its wrapper held; add the scripts Composer install to `dsp-quality`.
- Modify `.github/workflows/dsp-analysis.yaml` (step, path filter, scripts Composer install) and `.github/workflows/registry-nightly.yaml`.
- Modify `Makefile` (`test`, `test-list`; `phpunit` and `paratest` through the command).
- Modify package tests that start scripts by path: `BackendCoordinatorTest.php`, `WorkerLegacyRuntimeTest.php`, `WebWorkflowTest.php`, `StartupWorkflowTest.php`, `WebRuntimeWorkflowTest.php`, `RegistryStaticTest.php`.
- Modify `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`: `qualificationCommands()`, the nightly pin, the coverage-step finder, the `registryRecipe` launcher test.
- Modify `packages/baander-dev-dependencies/resources/php-dependencies.json` (proofs name the package workflow classes).
- Modify `.agents/skills/release/scripts/gates.sh` and `SKILL.md` (`run` only; selection is U12).
- Modify `.agents/hooks/commit-claims-guard.py` and `.agents/hooks/tests/test_commit_claims_guard.py` (KTD13).
- Modify the usage strings in `QualificationRunner.php` and `StackIsolation.php`.

**Approach:** Each step calls `php scripts/test.php run <suite>` with the environment it sets today. A new workflow test ties the two together: every `run <id>` in a workflow names a catalog suite whose CI job is that job, and every catalog suite with a CI job is run by it.

**Test scenarios:**
- `PublicationWorkflowTest`'s qualification commands name `php scripts/test.php run <suite>` for each pinned step and still forbid `continue-on-error`.
- A workflow step naming a suite id missing from the catalog fails the new workflow test.
- A catalog suite whose CI job never runs it fails the new workflow test.
- `WorkerLegacyRuntimeTest` still sees 143 from the runtime drill through the command.
- `check:php-dependencies:local` finds every proof file.
- A commit claiming "run backend passed" is accepted after a session run whose stderr carries the command's passing summary line for `backend`.
- A browser-check claim is accepted after a summary line for a suite whose catalog entry lists browser engines, and refused after one for a suite that lists none.
- A claim after a run that printed no summary line is refused as not run; a claim after an old `test-backend-container.sh` run is still accepted.

**Verification:** a full GitHub run of the landing commit passes; `static-checks` passes the dependency check; the hook's tests pass.

### U7. Docs and website claim

**Goal:** People and agents learn the command from the guide.

**Requirements:** R6.

**Dependencies:** U6.

**Files:**
- Modify the 25 developer-guide pages that name `scripts/test-*`, led by `docs-book/part-2-developer-guide/testing/README.md`, which gets a section on listing, running and selecting suites.
- Modify `relay/README.md`, `compose.test.yaml`, `tests/Fixtures/WebShutdown/shutdown-order-probe.php` and `tests/Unit/Shared/Infrastructure/Swoole/Drain/DrainCoordinatorTest.php` (comments).
- Modify `ui/site/features/developers.php` (the `contains` claim on the testing guide).
- Modify `AGENTS.md` only if a line there names a `test-*` file.

**Approach:** Run `prose-fix` on the changed guide prose. The website's claim and the guide change in one commit so the site's claim check stays green; the deploy waits for the next website release.

**Test scenarios:**
- The website's claim check passes against the new guide text.
- `OperatorGuideBuildTest` and the `baander-dev-website` tests pass with the changed pages.

**Verification:** the website workflow's claim check passes on GitHub.

### U8. Remove the `test-*` files

**Goal:** `scripts/` holds no `test-*` file (KD2).

**Requirements:** R6.

**Dependencies:** U7, and a green GitHub run of U6.

**Files:**
- Delete every remaining `scripts/test-*` file, the delegating files of KTD14 included.
- Remove the old-name patterns from the commit-claims hook.
- Create `packages/baander-dev-ci/tests/Suites/EntryPointsTest.php`.

**Test scenarios:**
- No tracked file under `scripts/` is named `test-*`.
- No tracked file outside `ROADMAP.md`, `docs/plans/`, `docs/solutions/` and `docs/model-behavior/` contains `scripts/test-`.
- The commit-claims hook no longer credits an old script name.

**Verification:** a full GitHub run of the landing commit passes.

### U9. Job records and `select`

**Goal:** `php scripts/test.php select` computes the selection of KTD8 from a base found as KTD9 describes, locally and in CI, and a replay measures what it would have saved.

**Requirements:** R9, R10, R12, R14.

**Dependencies:** U1.

**Files:**
- Modify `packages/baander-configuration/resources/test-suites.json`: a job record for every selectable check job (its claims, exclusions and suites), the shared-input globs and the ignored paths.
- Create the selection and base-finder classes in `packages/baander-dev-ci/src/Suites/`.
- Modify `scripts/test.php` (`select [--base <ref>] [--head <ref>] [--format text|github] [--replay <count>]`).
- Modify `.github/workflows/ci.yaml` `paths-ignore` together with the catalog's ignore list.
- Tests: `packages/baander-dev-ci/tests/Suites/SelectionTest.php`, `GreenBaseTest.php`, and the backend group's exclusion test.

**Approach:**
- Shared inputs start from the CI-wide list: `config/`, Composer and npm manifests and locks, Dockerfiles, `docker/`, `migrations/`, `.github/workflows/`, `.github/actions/`, `.env.example`, `.env.test`, `compose.test.yaml`, PHPUnit, PHPStan and Deptrac configuration, `Makefile`, the catalog, `scripts/test.php`, `packages/baander-dev-ci/**`, and the tooling packages every suite uses (`baander-configuration`, `baander-process`, `baander-containers`, `baander-images`, `baander-filesystem`, `baander-core`).
- The registry jobs and `tooling-regressions` claim `relay/**`, because the tooling Deptrac, PHPStan and source-policy checks analyse `relay/tools` and `relay/tests`.
- Tracked paths outside the image's build context that no job reads (most of `.agents/`, `.idea/`, `.codex/`, `.claude/`, `.compound-engineering/`, and the `docs/` folders other than those already ignored) join both `paths-ignore` and the ignore list, listed so that any file a job does read, such as `.agents/skills/prose-fix/scripts/`, stays claimed. Otherwise rule 4 would run everything on every such edit.
- `--format github` writes one `<job>=run|skip` line per selectable job to `$GITHUB_OUTPUT` and prints the reasons. Any exception after argument parsing is logged, no output is written, and the command exits 0 (KTD10).
- `--replay <count>` applies the rules to the last `<count>` GitHub `master` push runs, each against the green base it would have found then, and prints per run the jobs it would have skipped and their minutes from that run's own job timings, then the total share saved.
- Without `--base`, the base is found per KTD9 from the environment the forge provides.

**Test scenarios:**
- A diff touching only `ui/web/src/**` selects the frontend job and every image consumer, and skips the backend, registry and DSP jobs.
- A diff touching only `ui/web/tests/**` also selects the backend, whose `PoolSafeSqlConventionTest` scans it.
- A diff touching only `relay/**` selects the registry jobs and `tooling-regressions`.
- A diff touching only `src/**` selects the backend group and every image consumer.
- A diff touching `composer.lock`, or any file under `packages/baander-dev-ci/`, selects everything with that reason.
- A diff touching a file no entry claims selects everything and names the file.
- A diff touching only `.agents/hooks/` selects nothing.
- A deleted `relay/` file selects the registry jobs; a rename from `relay/` to `src/` selects both owners.
- A change to one backend test file selects all backend jobs together.
- No base, or an API error, selects everything with that reason.
- The base finder passes over newer successful runs whose commit is not an ancestor, or is missing from the checkout, and returns the newest one that is.
- The base finder never returns the current run, gives up after its page limit, and accepts a Forgejo scheduled run whose ref is `master`.
- A base equal to HEAD selects nothing and says so.
- `--format github` after an internal error writes no output and exits 0.
- The backend group's exclusion test fails when a file under `src/` or `tests/` reads a path under `ui/web/src`.

**Verification:** `select --replay 50` on this host prints the saved share, which goes into ROADMAP.md and the commit message; `select --base <older master commit>` lists the expected jobs for a few real commit ranges.

### U10. Scheduled and manual full runs

**Goal:** CI runs every check daily and on demand, without being cancelled by pushes or by each other, and without publishing an image (KTD12).

**Requirements:** R11.

**Dependencies:** none. Lands before U11.

**Files:**
- Modify `.github/workflows/ci.yaml` (`schedule`, `workflow_dispatch`, concurrency, publication step conditions).
- Modify `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`.

**Test scenarios:**
- A scheduled run's concurrency group differs from a push's and from every other full run's.
- On a scheduled run, the image publication steps evaluate false on both forges' contexts, and the cache and coverage baseline steps may run.
- A push to `master` still publishes.

**Verification:** the first scheduled run on GitHub passes and publishes no image.

### U11. Selection in the workflow

**Goal:** CI runs only the selected checks and publishes per R13 (KTD10, KTD11).

**Requirements:** R9, R10, R12, R13.

**Dependencies:** U9, U10, and one passing scheduled run; not before U9's replay clears the Goal Capsule's stop condition.

**Files:**
- Modify `.github/workflows/ci.yaml`: a `select` job (runner container, scripts vendor, the existing check-out step, `actions: read`); `needs` and `if` on every selectable check job; `build-and-push`'s `needs`, condition and gate step; the four coverage-metrics steps.
- Modify `packages/baander-dev-ci/src/Suites/` and `scripts/test.php` (the `gate` subcommand).
- Modify `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php` (evaluator support and new pins).
- Modify `docs-book/part-2-developer-guide/contributing/continuous-integration.md`.

**Approach:** Per-job outputs and conditions per KTD10; the job condition and gate step per KTD11. `build` and `production-image` keep their current `needs`. The Forgejo `cleanup` job keeps running after every consumer whatever their result.

**Test scenarios:**
- With `build` and `production-image` `success`, every other check `success` or deselected-and-`skipped`, and `select` `success`, `build-and-push`'s condition is true on both forges' contexts and `gate` accepts.
- With one check `failure`, or one matrix leg `cancelled`, the condition is false.
- With `build` `failure` and its consumers `skipped` while `select` selected them, `gate` exits non-zero.
- With a consumer `skipped` while `select`'s output for it is empty, `gate` exits non-zero.
- With `select` writing no outputs, every selectable check's condition is true, with the implicit `success()` modelled.
- With `quality-gate` skipped, all four coverage-metrics steps evaluate false.
- Every selectable check job lists `select` in `needs` and has exactly the `if` of KTD10; `build` and `production-image` do not need `select`; `build-and-push` lists `select`, `build` and every check job directly.

**Verification:** a GitHub run of a `ui/web/src`-only commit skips the backend, registry and DSP jobs, publishes, and ends green; the next scheduled run passes.

### U12. Release gates use the selection

**Goal:** The release skill picks its suites from the catalog instead of its own diff rules (R14).

**Requirements:** R14.

**Dependencies:** U9.

**Files:** Modify `.agents/skills/release/scripts/gates.sh` and `.agents/skills/release/SKILL.md`.

**Approach:** `gates.sh` calls `select --base <base> --format text` and runs only the suites of the selected jobs whose catalog host requirements and image roles this host meets without a CI image build; changed PHPUnit files still run through `run backend <files>`. It prints the other selected suites as left to CI. The website path check (`SITE_PATHS_RE`) stays (Deferred to Follow-Up Work).

**Test expectation:** none -- the release skill has no test harness; verify by one real gates run against a recorded commit range.

**Verification:** the gates run against a recorded range of `master` runs the host-runnable suites `select` names and lists the rest as left to CI.

---

## Verification Contract

| Check | When | Command or evidence |
| --- | --- | --- |
| Package tests for changed tooling | every unit | `php vendor/bin/phpunit -c phpunit-tooling.xml.dist <test paths>` on the host; the whole suite runs in CI's `tooling-regressions` and `tooling-runner-image` |
| Workflow contract tests | U5, U6, U9, U10, U11 | `tests/Unit/Shared/Infrastructure/Ci` in the CI image through the backend suite (`bash scripts/test-backend-container.sh <path>` before U8, `php scripts/test.php run backend <path>` after) |
| Static gates | every PHP change | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`, `composer check:imports`, `composer check:tooling-architecture`, `.php-cs-fixer.tooling.php` on touched files under the workflow packages and `scripts` |
| Hook tests | U6, U8 | `python3 -m pytest .agents/hooks/tests/test_commit_claims_guard.py` |
| Suite parity | U1 to U5 | each moved suite run once through `run` on this host where its prerequisites hold; the others' first run is the GitHub run of the landing, checked before the next dependent unit lands |
| Selection replay | U9 | `php scripts/test.php select --replay 50`, its saved share recorded in ROADMAP.md |
| Full CI | every unit that changes a workflow or an entry point | the GitHub run of the landing commit; Forgejo runs cannot be read from this host and are recorded as not verified |
| Selection in practice | U11 | one GitHub run each for a `ui/web/src`-only, a `relay`-only and a shared-input commit, with the selected jobs read from the `select` log |

---

## Definition of Done

- Every requirement R1 to R14 holds, each traced to a passing test or a recorded GitHub run.
- `scripts/` holds no `test-*` file, and the U8 guard test passes.
- The developer guide's testing section documents `list`, `run`, `select` and the Make targets.
- A scheduled full run and a targeted run have each passed on GitHub after U11.
- `ROADMAP.md`'s "Test runner consolidation" entry records what landed, the replay's saved share, the runs that verified it, and what was not verified (Forgejo); `CONCEPTS.md` defines the suite catalog, targeted run and green base.
- No abandoned experiment, delegating file, compatibility alias or unused catalog field remains in the diff.

---

## Sources

- Repository research dossier (2026-12-15): delegation families, Deptrac and SourcePolicy constraints, path-launched hooks, the pins in `PublicationWorkflowTest` and `php-dependencies.json`, the job-to-entry map of `ci.yaml`.
- Edge-case analysis (2026-12-15): the `build` skip that a result-only gate misses, the unguarded coverage downloads, the callers that pass checkpoint paths, the drills' `dirname "$0"` root, the cross-read files, the persisted `checkpoint` shape, and the hook constraints of the Playwright bridge and the Alpine proxy image. The `build-and-push` needs, the coverage steps, the saved `checkpoint` shape, the check-out fetch, the drills' root lines, the `ui/web/tests` scan, the tooling analysis of `relay/` and the autoscaling `memory_limit` were checked against the files; the other findings rest on the analysis's file citations.
- Document review (2026-12-15): coherence, feasibility, scope and adversarial reviewers. Checked against the files: the Development and Acceptance Deptrac rules and the three scripts' imports, the drill jobs' own `yarn build` steps, `ProxyQualification`'s copied paths, and the movie endpoint wrapper's `timeout 300s`. Checked with `gh run list`: of the 200 most recent GitHub `master` push runs of `ci.yaml` (2026-12-02 to 2026-12-15), 12 succeeded, 47 failed and 140 were cancelled.
- `docs/solutions/` learnings, as summarised by the learnings research: CI stayed green while a runner image change broke a build, so a scheduled full run must exist before selection; `build-and-push` needs every check and `quality-gate` needs every shard; the release skill's `SITE_PATHS_RE` has drifted from `website.yaml`; the commit-claims hook recognises test runs by name; images resolve through catalog roles so per-run overrides keep working.
- External research (2026-12-15): GitHub Actions and Forgejo 15.0.13 behaviour for skipped needs, `needs.*.result`, dynamic matrices, output size, concurrency on scheduled runs, and the runs APIs (Forgejo PR 7699, v12; GitHub workflow runs API).
- ROADMAP.md, "Test runner consolidation" and "Test-suite running time, 2026-12-12".
- `git show 122be7e48:docs/plans/2026-12-12-1939-perf-test-suite-running-time-plan.md`, which split the backend into six shards and left U7 open.
