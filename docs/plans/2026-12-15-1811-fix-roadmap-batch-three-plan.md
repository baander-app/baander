---
title: Roadmap Batch Three, December 2026 - Plan
type: fix
date: 2026-12-15
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Three, December 2026 - Plan

## Goal Capsule

- **Objective:** an operator's terminal shows stored names, lyrics, settings and error text as plain text that cannot rewrite the screen or plant a link. A member whose recommendation collides with one the generator stores at the same moment gets the documented conflict answer, not a server error. A development instance whose shutdown failed or was killed can be shut down or started again without `recover`. Live data in the web app refreshes on time when the device's clock jumps, and the live-updates tests pass in any order. The roadmap's November list loses every item this batch fixes or finds closed, each with its evidence.
- **Means:** fix four items from ROADMAP.md "Roadmap open items, 2026-11-26" and item 3 of the disc playback checkpoint of 2026-12-02, and close two more November items on recorded evidence (KTD10), in four parallel worker groups plus the lead. Behaviour changes are proven by failing-first tests.
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability, or change an API, socket or protocol contract: record it in ROADMAP.md and skip the change. No unit changes `openapi.json` or adds a migration (KTD11).
  - The console rule (U3) reports more than 200 findings, or a finding the safe-value list of KTD4 cannot accept without a per-file exception: stop and send the lead the count and the patterns.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - U4 runs against fake daemons, apart from one down and up of the worker's own preview. It never removes a volume, never runs `compose down --volumes` and never touches the persistent instance.
  - U7 starts only after the runner consolidation has released `packages/baander-dev-ci`.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit and is pushed to `origin` and `baander-github` (AGENTS.md). Workers in their own linked worktrees take the groups in Sequencing and do not stage or commit. The lead integrates, runs the authoritative checks, commits, and owns the files named under Sequencing.
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Close the third roadmap batch. The member recommendation write lets PostgreSQL's unique index decide a race with generation. Console output escapes stored text where it is displayed, and a PHPStan rule keeps new output from skipping that. A development shutdown saves a phase of its own, so a failed one can simply be repeated. The live-query coordinator schedules on a monotonic clock, and one test suite stops leaking module state between its tests. The Python boundary test covers every package. Two items close on evidence without code.

### Problem Frame

A member's `POST /api/recommendations/` checks for a duplicate with one query and inserts through an ORM flush. A generation run for the same user can commit the same `collaborative` row in between, and the flush's unique violation answers 500. The console fix of 2026-11-26 made listings and tables literal but left `definitionList()`, `horizontalTable()`, `text()` and block messages printing stored text as the formatter reads it. A playlist name, a lyric line from LRCLIB or a stored setting can still plant an OSC 8 hyperlink or rewrite the terminal title, and nothing stops new commands from repeating the gap. The development `down()` saves the activation phase `quiescing` before it stops the containers. A failed or killed stop leaves the instance looking like an interrupted activation, so `up` refuses and even a successful second `down` ends `blocked`. The live-query coordinator times refreshes, retries and samples against `Date.now()`: a backward clock step of 60 s delays a hinted refresh by 59.6 s. Separately, `personal-state.test.tsx` fails under three shuffle seeds because a module-level variable survives from one test into the next. `bluray_fixture_check.py` sits outside the Python boundary test's hand-written list of scanned roots.

### Key Decisions

- **A racing duplicate gets the 409 `recommendation_exists` that a sequential duplicate already gets.** It is documented on the route today, so the API contract does not change. Answering the stored row instead would change it. Governs R1, R2.
- **Block messages are cleaned where they carry stored text; the static check does not require it of every block message.** The rule's job is the formatter-rendered show output the roadmap names. Requiring it of every block message adds about 110 findings, most of which echo the operator's own arguments and IDs. Governs R4, R5.
- **The hand-run Blu-ray fixture check stays Python, as a named exception the boundary test checks.** Governs R11.
- **Two items close without code:** the member-input-bound OpenAPI item, because no stored row can exceed a bound after the repair migration, and the database drill verification, which GitHub CI has passed since the fix (KTD10). Governs R12.

### Requirements

**Recommendations**

- R1. A member's `POST /api/recommendations/` whose source, target, name and user match a row the generator stores before the member's write commits answers 409 with reason `recommendation_exists`, never 500, and stores no member row.
- R2. The sequential answers keep their order and shape: 409 `recommendation_limit` at the member cap, checked before the duplicate; 409 `recommendation_exists` for a stored duplicate; 201 with the created recommendation otherwise.

**Console output**

- R3. Command output that the formatter renders prints stored or external text literally: formatter markup appears as typed, and no terminal control sequence reaches the terminal. This covers definition lists, horizontal and plain tables, text and listing lines, `writeln` and confirm prompts.
- R4. A block message (`success`, `error`, `warning`, `note`, `info`, `caution`) that carries stored text passes no terminal control sequence and shows no escaping backslashes.
- R5. A static check fails when application console code passes formatter-rendered output a value that is neither escaped nor of a type that cannot carry markup or controls, or escapes a block message with `TerminalText::literal()`.
- R6. `--json` output and other machine output are written raw and unchanged.

**Development environment**

- R7. A `down` that fails or is killed after it starts stopping leaves the instance in a phase from which another `down` ends at `stopped` and an `up` starts a release, without `recover`.
- R8. A `down` of an instance whose activation was interrupted ends `blocked`, whether it completes or fails, and `up` still demands `recover`.

**Web live updates**

- R9. The live-updates test suite passes in any order, including the shuffle seeds 4, 7 and 1234 that fail on `5a416cac7`.
- R10. Live-query refreshes, retries and samples keep their intended delays when the device's wall clock steps backward or forward.

**Python boundary**

- R11. The Python boundary test scans every directory under `packages/`, Makefiles included. Its only package exceptions are the disc fixture check and audio-core's `bench/` and `tools/`, each named with its reason.

**Roadmap**

- R12. ROADMAP.md closes the member-input-bound OpenAPI item and the database drill item with the evidence in Scope Boundaries, and each fixed item's entry leaves the list in its fix's commit.

### Success Criteria

- The live-updates suite passes unshuffled and with shuffle seeds 1, 4, 7, 42 and 1234.
- A full PHPStan run under `phpstan.dist.neon` and under `phpstan-tooling.neon`, with the new rule registered, reports nothing.
- The first GitHub CI run on `master` after the batch passes every job, or each failure is traced to a recorded cause unrelated to these units.

### Scope Boundaries

- Left out:
  - The other entries of the November list need an owner action, a live deployment or hardware: the Docker Hub token rotation, the worker load proof and the libvirt preset qualification. The registry load smoke's unknown 503 was not selected for this batch.
  - `ui/rn`, Essentia and `docker/prod/` (AGENTS.md).
  - Log records on the terminal. The `console` log handler writes each warning through the console formatter, and `config/packages/monolog.yaml` gives it Monolog's line formatter in dev and JSON formatter in prod in place of Symfony's `ConsoleFormatter`, which escapes markup and strips controls. A stored path in a warning, such as `DirectoryScanner`'s disc-folder warning during an inline `app:library:scan`, therefore reaches the formatter unescaped: `<href=…>` becomes a link, and U+0080 to U+009F pass as raw bytes. Separate work: the same JSON lines are the container log stream that log collection reads, so the fix needs its own decision on the log format. The lead records it in ROADMAP.md as an open item in U2's commit.
- Closed without code (KTD10):
  - **Member-input bound in OpenAPI.** `migrations/Version20261126212434.php` repairs every over-bound row and then runs `VALIDATE CONSTRAINT` on all 15 bounds, and its `down()` throws. Every install path migrates before serving (`Preset::migrate()`, `Updater::activate()`, `SetupCommand`). The repair (`61a1f0a37`) is an ancestor of the 409 conversion (`d2ecc26bb`), and both landed together on 2026-11-26. A validated check admits no stored row over its bound, so the state the item describes cannot exist on `master`. The 409 remains defence in depth against a validation defect and stays documented on `PATCH /api/playlists/{publicId}`.
  - **Disposable database drill after `56b1d0ab4`.** GitHub CI's `development-safety` job printed "PASS: actual checkpoint and isolated pending migration rehearsal plus idempotent second pass; … stopped Redis AOF restore …" in run 49520506280 on `f78b05e76`, which contains `56b1d0ab4`. It printed the same in run 49589465950 on `7507502f5` (job 152706824376), which contains `a34a40f03`. At `7507502f5` the step's script hands over through `scripts/test-dev-database-container.sh` to `scripts/test.php run dev-database`, so the second pass is the moved `DatabaseDrill` on a loaded GitHub runner. The runner failure the entry names was never diagnosed from its log; the two later passes show the drill working on the path CI runs, not the cause of that failure. Not run: the drill on this host. Item 7 of the post-quantum checkpoint, a worker's local drill failing with "target migration was not applied in the isolated rehearsal", stays open: the rehearsal migrates inside the selected app image (`BAANDER_DATABASE_APP_IMAGE`, else `BAANDER_TEST_IMAGE`, else `baander-development-app:qualification`) and reads the target migration from the tree's `migrations/`, and CI sets `BAANDER_TEST_IMAGE` to the image built for the commit. A local image older than the tree is a likely cause, not verified.
- Considered and not built:
  - Requiring `TerminalText::clean()` on every non-constant block message in the rule: about 110 findings, mostly operator arguments and IDs. Revisit if a stored-text block site is found unescaped after U2.
  - A `TerminalStyle` subclass of `SymfonyStyle` that cleans every message centrally: it replaces about 180 `new SymfonyStyle` calls, and tables bypass it anyway. Revisit if block-message findings recur.
  - Documenting 409 `member_input_bound` on the roughly twenty operations that write a bounded table inside the transaction port: it would describe a state no install can reach.
  - A 409 instead of 500 for a bound violation on writes outside the transaction port (`RecordPlayHandler`, the sidebar, radio session and push repositories): reachable only through a validation defect, and the 500 is logged.
  - Rewording the `PATCH /api/playlists/{publicId}` 409 description: a description-only change to the shared `openapi.json`.
  - A second-connection integration test of the race: the functional test proves that a conflicting row visible to the member's insert answers 409 `recommendation_exists`. A row another session committed, and one still in flight, both rest on PostgreSQL's documented `ON CONFLICT DO NOTHING` behaviour under READ COMMITTED, and no test runs them.
  - Porting `bluray_fixture_check.py` to PHP (KTD9).
  - A local rerun of the database drill (KTD10).
  - The artist merge's own race: `ArtistRecommendationMerge::merge` runs `DELETE … EXISTS` and then `UPDATE` without the member lock, so a member row committed between them could fail the merge with 23505. Not reproduced; the merge rolls back visibly and can be rerun. The lead records it in ROADMAP.md as an unverified open item in U1's commit. A reproduction would make it a unit.
  - The four unexplained `waitFor` failures of coverage run 45653910522: CI runs unshuffled, where the U5 leak is harmless, so U5 does not explain them. They stay open in ROADMAP.md with that finding.

---

## Planning Contract

### Key Technical Decisions

Every decision below with alternatives was taken on 2026-12-15 under the owner's standing instruction of that day to work through ROADMAP.md autonomously and take the recommended option (Assumptions).

- KTD1. **Fix or record.** Each unit ends in a fix verified by its tests or in a ROADMAP.md finding that says why it stopped. The roadmap entry changes in the commit that fixes it.
- KTD2. **The member write goes through `insertUnlessStored`.** `CreateRecommendationHandler` keeps the member advisory lock and the cap count, then calls `RecommendationRepository::insertUnlessStored()`, the `INSERT … ON CONFLICT … DO NOTHING` the generator already uses, arbitrated by `uniq_recommendations_source_target_name_user_id`. A false result throws `RecommendationConflictException::alreadyStored()`. PostgreSQL then decides both a committed and an in-flight clash, and no error leaves the transaction or the entity manager unusable. `hasDuplicateOf` loses its only caller and goes. Alternatives: catching the unique violation after the ORM flush, rejected because a failed flush closes the entity manager (`docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`); making a run take the member lock, rejected because member POSTs would queue behind whole runs and the artist merge would stay uncovered; answering the stored row, rejected as an API change.
- KTD3. **Escape once, at the sink.** Formatter-rendered sinks take `TerminalText::literal()` or `literalRows()`. Block messages take `TerminalText::clean()`, because `SymfonyStyle` already escapes their markup and `literal()` would print backslashes. Raw writes take `clean()`, `clip()`, JSON without raw C1 controls, or constants, which may carry intended terminal controls such as the log viewer's alternate-screen sequences. Stored text never goes through `OUTPUT_PLAIN`, whose `strip_tags` deletes text after an unescaped-then-reformatted `<`. A helper that calls the sink escapes inside it (`AdminCommandSupport::confirm()`, `fail()`, the empty message of `list()`). A helper that returns a string for someone else's sink returns plain text, so `MusicBrainzMatchSearchCommand::heading()` stops escaping and its caller escapes. Machine output, such as `CliManifestCommand`'s JSON, is written with `OUTPUT_RAW`.
- KTD4. **The guard is a PHPStan rule.** `Baander\PHPStan\Rules\ConsoleOutputEscapingRule` (`Rule<MethodCall>`) checks calls whose callee is typed `Symfony\Component\Console\Output\OutputInterface`, `Style\StyleInterface` or `Helper\Table` (never `Swoole\Table`), in classes under `App\` outside `App\Tests\`.
  - Formatter sinks: `text`, `writeln`, `write`, `title`, `section`, `comment`, `listing`, `table` and `horizontalTable` rows, `definitionList` item values, `confirm`, `ask` and `askHidden` questions, `choice` questions, choices and default, `tree` nodes, `block` messages with `escape: false`, `Table::setRows`, `addRow`, `addRows`, `appendRow`, `setRow`, `setHeaderTitle` and `setFooterTitle`, `ConsoleSectionOutput::overwrite` and `ProgressBar::setMessage`. None of the later additions carries stored text in `src/` today. Table headers and definition titles are code-provided labels and exempt.
  - A safe value is a constant scalar (it may carry intended markup), an `int`, `float`, `bool`, `null` or numeric string, or a union of these, which covers a backed enum's `->value`. A `literal()` or `literalRows()` result is safe, piped or not, and so is a short list of markup-free producers: `AdminCommandSupport::yesNo()`, `Helper::formatMemory()` and `formatTime()`, `DateTimeInterface::format()`, public ID and UID `toString()`, and argument-less enum methods. Composites of safe parts are safe: `sprintf` with a constant format, concatenation, interpolation, ternaries, `match`, `??`, `(string)`, `implode` with a constant separator, and array literals and `array_map` whose callback is safe.
  - Block methods (`success`, `error`, `warning`, `note`, `info`, `caution`, `block` and their `outline` variants): the rule reports `literal()` in the message. `OUTPUT_RAW`: it accepts constant strings, `clean()`, `clip()`, `AdminCommandSupport::prettyJson()` and `json_encode()` without `JSON_UNESCAPED_UNICODE`, and composites of these (concatenation, `implode` with a constant separator, `array_map` whose callback returns an accepted value); it reports `literal()` and every other value. `OUTPUT_PLAIN`: it reports any non-constant value. It reads the options from `writeln`'s second and `write`'s third argument. It reports `literal()` applied to a `literal()` result.
  - The sanitizer's class name is a constructor argument with `App\Shared\Interface\Console\TerminalText` as default, so the package imports nothing from `App`. The rule lands registered in `packages/baander-phpstan-rules/extension.neon` with every finding fixed; the project has no PHPStan baseline.
  - Alternatives: a source-scan PHPUnit test, rejected because without types it cannot accept integers or enum values; runtime tests per command, rejected as the guard because they cannot cover a new command; the `TerminalStyle` subclass (Scope Boundaries).
- KTD5. **`TerminalText::clean()` scrubs invalid UTF-8 first.** Its `/u` pattern returns null on invalid UTF-8, which `?? ''` turns into an empty string, so a non-UTF-8 file path would print blank. `mb_scrub` makes it print with replacement characters.
- KTD6. **`bringDown()` saves its own write-ahead phase.** `freeze()` takes the phase to save. `bringDown()` passes `stopping` for an instance that was not interrupted, and `blocked` for one whose phase was in `INTERRUPTED_PHASES`, the phase it ends with today. `stopping` stays out of `INTERRUPTED_PHASES`. `update()` keeps `stopping` in its two fallbacks, the disabled-during-prepare return and the preflight failure, instead of mapping it to `stopped` or `preparation_failed`. An activation's and a recovery's `freeze()` still save `quiescing`. A killed `down` is covered as well, since the phase is written before the stop. Alternatives: restoring `stopped` when the stop fails, rejected because a killed process still leaves `quiescing` and `stopped` would claim containers stopped that may run; letting `update()` retry a `quiescing` instance, rejected because it also changes what an interrupted activation means.
- KTD7. **The personal-state suite takes a fresh principal per test.** `synchronizeOwnership(crypto.randomUUID())` in `beforeEach`, as `playback-session-coordinator.test.ts` and `playback-local-recovery.test.ts` do since `f92e5c808`. The module-level `retirement` handoff between coordinators of one account is intended product behaviour and stays. Alternative: calling `synchronizeOwnership(null)` before the disposers, rejected because it reorders the teardown of every store in the file.
- KTD8. **The live-query coordinator reads an injectable monotonic clock.** An optional fourth constructor argument supplies `now`, defaulting to `performance.now()`, for `lastPass`, `lastSample`, `retryAt` and `wakeAt`; existing call sites stay valid. Each field gets its own guard against a clock that moves backward, which a test can produce by installing fake timers mid-run (fake `performance.now()` restarts at 0):
  - A `lastPass` or `lastSample` later than now counts as an infinite age.
  - A failed read stores its failure time and backoff, and a failure time later than now is due. The backoff stays in force otherwise.
  - `wakeAt` needs no guard on a monotonic clock.
  - `lastSample` defaults to `-Infinity`, since `?? 0` works today only because `Date.now()` is large.
  - The 500 ms pass spacing, the 1 s backoff base and the 30 s cap become named constants.
  Vitest 5.1.2's `useFakeTimers()` fakes `performance` by default, and `vi.setSystemTime` moves only `Date`, so tests can step the wall clock while the monotonic clock runs on. Alternatives: keep `Date.now()` and only drop future stamps, as `LiveHttpAdmission` does, rejected because a forward step still drops a requested short wake (measured: 10.3 s); read `performance.now()` without guards and move each test's fake-timer installation before the coordinator exists, rejected because about twenty live-updates test files use fake timers and `collections.test.tsx` installs them mid-test on purpose, after the real-clock wake settles, so every such file would depend on installation order.
- KTD9. **The Python boundary test discovers packages and exempts by path.** `PythonBoundaryTest` walks every directory under `packages/` instead of a hand-written list, and `isWorkflow()` accepts every package's `Makefile`. Exceptions by path:
  - `packages/baander-disc-runtime/tests/bluray_fixture_check.py`, with the package Makefile's `bluray-fixture-check` rule as its only caller. It is hand-run: `make check` calls it only when `BLURAY_FIXTURES` is set, and the fixtures need tsMuxeR, Disc Forge Studio, HD Cookbook sources and a libbluray BD-J JAR that no image or CI job has.
  - `packages/baander-audio-core/bench/` and `tools/`: hand-run benchmark and filter-design research tools. Audio-core's `tests/flac-*.sh`, which `audio-core.yml` runs, stay scanned.
  Alternatives: porting the 606-line check to PHP, rejected because the port cannot be run here (no generated fixtures exist on this host, and generating them needs the external tools above), and an unrun port is worse than the working check; leaving the package outside with a recorded reason, rejected because new Python there would go unchecked.
- KTD10. **The member-input-bound OpenAPI item and the November database drill item close on evidence.** Alternatives: documenting the 409 on every operation that writes a bounded table (Scope Boundaries); a further local drill run for the November entry, which adds nothing to two passes on loaded GitHub runners through the path CI uses. The post-quantum checkpoint's local drill failure is a different question and stays open (Scope Boundaries).
- KTD11. **One owner per file; no migration, no `openapi.json` change.** Group ownership is in Sequencing. The lead owns `ROADMAP.md`, `CONCEPTS.md` (no entry is needed) and, through the runner consolidation, `packages/baander-dev-ci`. The Console group edits `packages/baander-phpstan-rules/extension.neon`, a PHPStan configuration hot spot; the lead announces it to live peers before landing U3.

### High-Level Technical Design

The recommendation race and its arbitration (U1):

```mermaid
sequenceDiagram
    participant Post as Member POST (transaction)
    participant Run as Generation run for the same user (autocommit)
    participant Index as uniq_recommendations_source_target_name_user_id
    Post->>Post: member advisory lock, cap count
    Run->>Index: INSERT collaborative row ON CONFLICT DO NOTHING, commits
    Note over Post: today: hasDuplicateOf() saw nothing, so the ORM flush INSERT hits 23505 and answers 500
    Post->>Index: INSERT member row ON CONFLICT DO NOTHING
    Index-->>Post: 0 rows (waits first if the run's insert is in flight)
    Post-->>Post: alreadyStored(): 409 recommendation_exists, transaction rolls back
```

Instance phases through a development down (U4):

```mermaid
stateDiagram-v2
    ready --> stopping: down starts (writers stop next)
    stopped --> stopping: down again
    stopping --> stopped: stop, retire, runtime down, gateway removed
    stopping --> stopping: a step fails or the process dies
    stopping --> preparing: up
    database_mutating --> blocked: down starts (any interrupted phase)
    blocked --> blocked: down completes or fails
    blocked --> recovering: recover
    ready --> quiescing: activation freeze
    quiescing --> blocked: up after an interrupted activation
```

How the console rule judges a call (U3):

```mermaid
flowchart TD
    C[Method call on OutputInterface, StyleInterface or Helper Table in App, not App Tests] --> F{Which sink?}
    F -- block message --> B{literal in the message?}
    B -- yes --> R1[report double escape]
    B -- no --> OK[accept]
    F -- writeln or write --> O{options}
    O -- OUTPUT_RAW --> W{constant, clean, clip, JSON without raw C1, or a composite of these?}
    W -- yes --> OK
    W -- no, or literal --> R2[report]
    O -- OUTPUT_PLAIN --> P{constant?}
    P -- yes --> OK
    P -- no --> R3[report]
    O -- normal --> V
    F -- other formatter sink --> V{every value safe per KTD4?}
    V -- yes --> OK
    V -- no --> R4[report: use TerminalText literal or literalRows]
```

### Assumptions

- The owner's instruction of 2026-12-15 (work through ROADMAP.md autonomously and take the recommended option when prompted) approves this batch and each decision marked in KTD2 to KTD10. None of them removes a capability or changes an API, socket or protocol contract.
- The console rule's finding count is an estimate from a parser scan of `src/`, not a PHPStan run: about 20 sites with stored text and 60 to 100 mechanical wraps in about 45 files.
- `doctrine/orm` 3.8.0 still closes the entity manager on a failed flush (`UnitOfWork.php:486` in the vendored copy), which rules out the catch-and-continue alternative of KTD2.
- No generated Blu-ray fixtures exist on this host (`find` under `/home/martin`, `/tmp` and `/var/tmp`, depth 6, found no `bdj-probe.iso`).
- The Web group's measurements and seed runs were made by the research worker on `5a416cac7` with `ui/web/node_modules` hard-linked from the main checkout, whose `yarn.lock` matched the worktree's.

### Risks & Dependencies

- U3 touches console files in most contexts. A parallel session editing one of them causes a rebase conflict; the lead lands U3 promptly after the Console worker's checks and messages peers with the file list first.
- The rule runs under both PHPStan configurations through the shared `extension.neon`. Its `App\` scope keeps tooling packages out; U3 verifies both configurations.
- U7 edits `packages/baander-dev-ci/tests/Architecture/PythonBoundaryTest.php`, which the runner consolidation owns until its dev-ci units land. If the consolidation moves the test, U7 follows it.
- U4's real down and up runs the worker's own preview through the shared development gateway; the gateway changes of batch two are already on `master`.
- U6 changes timing in a module about 30 test files construct. `collections.test.tsx` switches to fake timers mid-test, which is the case KTD8's guards exist for.
- Workers' hard-linked `vendor` and `node_modules` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`); check them before trusting a gate. Tests that create directories use mode `0700` (`docs/solutions/developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md`).
- Commit messages claim only checks the lead ran on the final tree, and attribute worker results (`.agents/skills/verified-commit-claims/SKILL.md`).

### Sequencing

| Group | Units | Owner and order |
|---|---|---|
| Lead | U8 and U9 first; U7 after the runner consolidation's last `packages/baander-dev-ci` landing; the ROADMAP.md edit in each unit's commit; `ce-compound` after U6 | lead, main checkout |
| Recommendation | U1 | worker; owns `src/Recommendation/{Application,Domain,Infrastructure}/`, its tests and `contexts/recommendation.md` |
| Console | U2, then U3 | worker; owns `src/**/Interface/Console/`, `src/Command/`, `src/Filesystem/Command/`, `src/Shared/Interface/Console/TerminalText.php`, `packages/baander-phpstan-rules/`, the console tests, `coding-conventions.md` and `.agents/rules/admin-cli-parity.md` |
| Dev environment | U4 | worker; owns `packages/baander-dev-environment/` and `development-environment.md` |
| Web | U5, then U6 | worker; owns `ui/web/src/shared/live/query-coordinator.ts`, the two live-updates test files and `architecture/live-updates.md` |

The groups share no file. The Console group may edit `src/Recommendation/Interface/Console/`, which the Recommendation group does not touch. The lead's account-deletion locking in `src/Party`, `src/Auth` and `src/Transcode` stays in handlers and repositories, outside `Interface/Console/`.

---

## Implementation Units

### U1. Member write arbitrated by the unique index

- **Goal:** a member POST that collides with a generated row answers 409 `recommendation_exists` (KTD2).
- **Requirements:** R1, R2.
- **Dependencies:** none.
- **Files:**
  - `src/Recommendation/Application/CommandHandler/CreateRecommendationHandler.php` (write and docblock).
  - `src/Recommendation/Domain/Repository/RecommendationRepositoryInterface.php` and `src/Recommendation/Infrastructure/Doctrine/Repository/RecommendationRepository.php` (remove `hasDuplicateOf`; the `insertUnlessStored` comment names both writers).
  - `tests/Functional/Controller/RecommendationControllerTest.php`.
  - `docs-book/part-2-developer-guide/contexts/recommendation.md` (the member write and its 409s).
- **Approach:**
  1. Replace the duplicate check and `save()` with `insertUnlessStored()` after the cap count; the check order stays cap first.
  2. Remove `hasDuplicateOf` from the interface and the repository; keep `save()` and `saveMany()`.
  3. Move `testCreationAnswersTheRowAsAddressedWhenItsTargetTurnsInvisibleBeforeTheAnswer` off its `postPersist` hook, which no longer fires, onto the same decorator the race test uses.
  4. Audit the statement under `.agents/skills/postgres-remediation/SKILL.md`: a named arbiter index, no session state.
- **Execution note:** start with the race test; on `master` it answers 500.
- **Patterns to follow:** `tests/Functional/Activity/WatchedControllerTest.php` (replacing a handler in the test container before the first request); `tests/Integration/RecommendationScheduleTest.php` (a decorating bus that interleaves a second writer).
- **Test scenarios:**
  - Race: the test container's `CreateRecommendationHandler` uses a repository decorator that dispatches the generator's `SaveRecommendationCommand` (song S to song T, user U, name `collaborative`) just before the member write. A POST of that key as U answers 409 with `details.reason` `recommendation_exists`, the key has no `member` row, and U's member count is unchanged. The generator row rolls back with the handler's transaction, so the test does not assert it.
  - A POST repeating a stored member row answers 409 `recommendation_exists` (`testARepeatedRecommendationIsAConflict`).
  - At 1,000 member rows a POST answers 409 `recommendation_limit` and inserts nothing, also when its key duplicates a stored row.
  - A new key answers 201 with the created recommendation; the stored row has origin `member` and the timestamps the answer reports.
  - The moved invisible-target case still answers the row as addressed and leaves it out of the listings.
- **Test seam:** the functional lane runs on DAMA's single connection, so the race test proves that a conflicting row visible to the member's insert answers 409. A row another session committed and one still in flight rest on PostgreSQL's documented `ON CONFLICT DO NOTHING` behaviour (Scope Boundaries); commit messages and the roadmap entry claim only what the test proves.
- **Verification:** `RecommendationControllerTest`, `tests/Functional/Recommendation` and `RecommendationScheduleTest` pass; PHPStan and the import check are clean on the changed paths; `prose-fix` has run on the context page. The lead adds the artist-merge item to ROADMAP.md in this unit's commit (Scope Boundaries).

### U2. Escape stored text in console output

- **Goal:** every console site that prints stored or external text escapes it per KTD3 and KTD5.
- **Requirements:** R3, R4, R6.
- **Dependencies:** none.
- **Files:**
  - Formatter sinks: `src/Catalog/Interface/Console/SongDeleteCommand.php`, `AlbumDeleteCommand.php`, `GenreListCommand.php` (the `--tree` lines leave `OUTPUT_PLAIN`), `AlbumMergeCommand.php` (prompt), `MusicBrainzMatchSearchCommand.php` (`heading()`); `src/Auth/Interface/Console/UserSettingCommand.php`, `OAuthClientMessageDispatcher.php`; `src/Lyrics/Interface/Console/LyricsOutput.php`; `src/Library/Interface/Console/LibraryTable.php`, `ScanLibraryCommand.php`; `src/Scheduler/Interface/Console/ScheduledJobConsole.php`, `SchedulerDeleteCommand.php`; `src/Shared/Interface/Console/SettingsGetCommand.php`, `AdminCommandSupport.php`, `CliManifestCommand.php` (`OUTPUT_RAW`); `src/Radio/Interface/Console/SyncSubscribedCountriesCommand.php`; `src/Recommendation/Interface/Console/RecommendationJobShowCommand.php`; `src/Filesystem/Command/WatchFilesCommand.php`.
  - Block messages with stored names (`clean()`): `AlbumMergeCommand.php`, `AlbumUpdateCommand.php`, `ArtistCreateCommand.php`, `ArtistUpdateCommand.php`, `GenreCreateCommand.php`, `GenreUpdateCommand.php`, `MovieUpdateCommand.php`, `SongUpdateCommand.php`, `OAuthClientRevokeCommand.php`, `GuestCreateCommand.php`, `UserRenameCommand.php`, `ScheduledJobConsole.php`, `SchedulerCreateCommand.php`, `SchedulerDeleteCommand.php`, `SchedulerUpdateCommand.php`, `RadioSourceCreateCommand.php`, `WebhookCreateCommand.php`, `WebhookUpdateCommand.php`, `ScanLibraryCommand.php`, and each `error($e->getMessage())` site.
  - `src/Shared/Interface/Console/TerminalText.php` (KTD5).
  - Tests: `tests/Unit/Catalog/Interface/Console/CatalogDeleteCommandsTest.php`, `GenreCommandsTest.php`, `AlbumDuplicateCommandsTest.php`, `MusicBrainzMatchCommandsTest.php`; `tests/Unit/Auth/Interface/Console/UserSettingCommandTest.php`, `OAuthClientCommandsTest.php`; `tests/Unit/Lyrics/Interface/Console/SongLyricsCommandsTest.php`; `tests/Unit/Scheduler/Interface/Console/SchedulerAdministrationCommandsTest.php`; `tests/Unit/Library/Interface/Console/ScanLibraryCommandTest.php`; `tests/Unit/Shared/Interface/Console/SystemSettingsCommandsTest.php`, `AdminCommandSupportTest.php`, `TerminalTextTest.php`; `tests/Unit/Radio/Interface/Console/SyncSubscribedCountriesCommandTest.php`; `tests/Functional/Library/LibraryAdministrationTest.php`.
- **Approach:**
  1. Wrap each formatter-sink value in `literal()` or its rows in `literalRows()`.
  2. Clean each block message that carries stored text.
  3. Escape inside `AdminCommandSupport::confirm()`, `fail()` (`error(clean())`, `listing` of `literal()` lines) and `list()`'s empty message, after checking that no caller passes intended markup.
  4. `AdminCommandSupport::prettyJson()` writes U+0080 to U+009F as `\u00XX` escapes. `JSON_UNESCAPED_UNICODE` leaves them as raw bytes today (`json_encode("\u{9d}", JSON_UNESCAPED_UNICODE)` yields `C2 9D`), and they can occur only inside JSON strings, so every decoded value stays the same (R6).
  5. `app:metadata:match:apply` prints only IDs, field names and counts; its stored titles go through `MatchComparisonOutput`, which is already literal. It needs no fix here, and U3's rule covers it. The lead records that in the roadmap entry.
- **Execution note:** one failing-first `CommandTester` case per command family before its fix.
- **Patterns to follow:** `testTheTablePrintsStoredTextLiterallyWithoutTerminalControls` in `AdminCommandSupportTest`; `PartyShowCommand` (`|> TerminalText::literal(...)`).
- **Test scenarios:** each case stores `<href=https://baander.app>x</>` plus an OSC payload (`"\033]0;owned\007"` or `"\033]52;c;ZXZpbA==\007"`), runs with `decorated` on, asserts the markup appears literally and that `"\033]"` does not:
  - `app:song:delete --dry-run` and `app:album:delete --dry-run`: a title, a file path and a member's playlist name.
  - `app:user:setting get`: a stored string value.
  - `app:song:lyrics:fetch` and `app:lyrics:apply`: LRCLIB plain lyrics and source.
  - `app:library:show`: library name and path (functional).
  - The OAuth client details: client name and redirect URI.
  - `app:scheduler:show`: description and last error.
  - `app:genre:list --tree`: a genre named `<3 Rock` prints as `<3 Rock`.
  - `app:settings:get`: a string setting value.
  - `app:library:scan` and `app:radio:sync` dry run: the library and source names.
  - `app:album:merge` and `app:scheduler:delete` prompts: titles and names.
  - `fail()`: an exception message with an OSC payload prints without it and without backslashes; a validation line with markup prints literally.
  - A block message: an album update whose stored title holds markup and an OSC payload prints the markup once, no `\<` and no `"\033]"`.
  - `TerminalText::clean()` on invalid UTF-8 returns the text with replacement characters, not an empty string.
  - The MusicBrainz search heading prints the stored title literally, escaped once.
  - The CLI manifest still parses as JSON.
  - `--json` output of a stored name holding U+009D `0;owned` U+009C contains `\u009d`, has no raw C1 byte, and decodes to the stored name.
- **Verification:** the listed tests pass through the `unit` preset and the functional lane; PHPStan and the import check are clean on the changed paths.

### U3. Console output escaping rule

- **Goal:** a PHPStan rule fails the build when console output skips escaping (KTD4).
- **Requirements:** R5.
- **Dependencies:** U2.
- **Files:**
  - Create `packages/baander-phpstan-rules/src/Rules/ConsoleOutputEscapingRule.php`, `packages/baander-phpstan-rules/tests/Rules/ConsoleOutputEscapingRuleTest.php` and fixtures `packages/baander-phpstan-rules/tests/Rules/data/console-output-*.php`.
  - Modify `packages/baander-phpstan-rules/extension.neon`, `packages/baander-phpstan-rules/tests/Rules/rules-test.neon` if fixtures declare classes, and every `src/` file the rule reports.
  - Docs: `docs-book/part-2-developer-guide/development/coding-conventions.md` (a console output section after "Pipe Operator") and `.agents/rules/admin-cli-parity.md` (widen the table sentence to all show output and state KTD3's convention).
- **Approach:**
  1. Write the rule and its fixtures, then run the full PHPStan with the rule registered to get the authoritative finding list.
  2. Fix each finding at its sink per KTD3. Integers, dates and IDs typed `string` get `literal()`, which is harmless.
  3. Land the rule registered, with no finding left.
- **Execution note:** prove the rule fails before trusting it. A fixture holding U2's unfixed song delete preview call must be reported.
- **Patterns to follow:** `NestedCallPipeOperatorRule` and its `RuleTestCase`; `ConfigurationTest` checks the registration.
- **Test scenarios:**
  - `text($name)` with a `string` from a method call is reported; `text(TerminalText::literal($name))` and `text($name |> TerminalText::literal(...))` are accepted; `$name |> $io->text(...)` is reported.
  - An `int`, a `float`, a constant string with markup, a backed enum's `->value` and `sprintf` with a constant format over safe arguments are accepted; `sprintf` with one unsafe argument is reported.
  - `definitionList`: string items (titles) are accepted, an unescaped array item value is reported.
  - `table` and `horizontalTable`: headers are exempt, unescaped rows are reported, `literalRows($rows)` is accepted; `Helper\Table::setRows` the same.
  - `success(TerminalText::literal($x))` is reported as a double escape; `success(TerminalText::clean($x))` and `success($x)` are accepted.
  - `writeln($x, OUTPUT_RAW)` accepts `clean()`, `prettyJson()` and `json_encode()` without `JSON_UNESCAPED_UNICODE`, and reports `literal()`, a stored string and `json_encode()` with `JSON_UNESCAPED_UNICODE`; `write($x, false, OUTPUT_RAW)` reads its third argument.
  - `LogTerminalViewer`'s three raw writes are accepted: the two constant control sequences and the constant joined with `implode` over `array_map` of `TerminalText::clip()`.
  - A `choice` with unescaped choices, a `tree` of unescaped nodes and `block($x, escape: false)` are reported; `outlineSuccess(TerminalText::literal($x))` is reported as a double escape.
  - `writeln($x, OUTPUT_PLAIN)` with a non-constant value is reported.
  - A `confirm` question and a `listing` of unescaped values are reported.
  - `TerminalText::literal(TerminalText::literal($x))` is reported.
  - A class under `App\Tests\` and a `Swoole\Table` call are ignored.
- **Verification:** the `StaticAnalysisRules` suite passes; full PHPStan under `phpstan.dist.neon` and `phpstan-tooling.neon` reports nothing; the import check is clean; the U2 tests still pass; `prose-fix` has run on both docs.

### U4. Down leaves a retryable phase

- **Goal:** a failed or killed `down` can be repeated or followed by `up`, and an interrupted activation still blocks (KTD6).
- **Requirements:** R7, R8.
- **Dependencies:** none.
- **Files:** `packages/baander-dev-environment/src/Release/Updater.php`; `packages/baander-dev-environment/tests/DevelopmentRemovalTest.php` and `tests/Fixtures/removal-docker.php` (a `fail-stop` toggle in the compose branch); `packages/baander-dev-environment/tests/DevelopmentActivationTest.php` and `tests/Support/GatewayDockerState.php` (a failing `compose stop`); `docs-book/part-2-developer-guide/getting-started/development-environment.md`.
- **Approach:**
  1. `freeze()` takes the phase; `bringDown()` passes `stopping` or `blocked` as KTD6 says.
  2. `update()`'s disabled-during-prepare and preflight-failure fallbacks keep `stopping`.
  3. The guide says that a failed `down` leaves `stopping`, that `down` or `up` continues from it, and that `recover` is only for an interrupted activation.
- **Execution note:** start with the `fail-stop` case; on `master` the failed down saves `quiescing` and the retried down ends `blocked`.
- **Test scenarios:**
  - A ready preview whose `compose stop` fails: `down` throws, the saved phase is `stopping`, and the running revision and readiness are cleared.
  - The same preview after the toggle is removed: a second `down` ends `stopped`.
  - After a failed `down`, `update` on the persistent fake activates to `ready` without the "explicit recovery" refusal.
  - A saved `stopping` phase with no process, as a killed `down` leaves it, followed by `update`, activates.
  - A failed `compose down` after a good stop (the existing `fail-down` toggle) leaves `stopping`; `testAFailingDownStepDeletesNothing` asserts the phase.
  - For each phase in `INTERRUPTED_PHASES`: a failing stop leaves `blocked`, a retried `down` ends `blocked`, and `update` still demands recovery (extends `testDownRetainsInterruptedEvidenceAndBlocksFutureUpdate`).
  - From `stopping`, a preflight failure and the disabled-during-prepare return both keep `stopping`.
- **Verification:** the dev-environment tooling tests, `composer analyse:tooling`, `composer check:tooling-architecture`, `composer check:tooling-format` and `composer check:imports` pass in the CI image. One real `make preview-down` and then `make preview-up` on the worker's own preview reaches `ready`, run in the background without a `timeout` wrapper. `prose-fix` has run on the guide.

### U5. Per-test principal in the personal-state suite

- **Goal:** the live-updates suite passes in any order (KTD7).
- **Requirements:** R9.
- **Dependencies:** none.
- **Files:** `ui/web/tests/live-updates/personal-state.test.tsx`.
- **Approach:** take a fresh principal in `beforeEach`; the two tests that switch to `personal-b` keep a distinct second principal.
- **Test scenarios:** the change is test-only, so the reproduction is the test:
  - The filtered, unshuffled pair "protects current playback from a late control response after failed write" then "represents an idle initial session without issuing a playback command" passes (it fails on `master`).
  - The suite passes unshuffled and with shuffle seeds 1, 4, 7, 42 and 1234 (4, 7 and 1234 fail on `master`).
- **Verification:** the runs above pass, and `yarn --cwd ui/web typecheck` and `lint` are clean.

### U6. Monotonic live-query clock

- **Goal:** live-query timing survives wall-clock steps (KTD8).
- **Requirements:** R10.
- **Dependencies:** U5 (same group; the suite must be order-stable before its timing tests count).
- **Files:** `ui/web/src/shared/live/query-coordinator.ts`, `ui/web/tests/live-updates/query-coordinator.test.ts`, `docs-book/part-2-developer-guide/architecture/live-updates.md` (one sentence on the monotonic clock).
- **Execution note:** write the clock-step tests first; on `master` they fail with the delays in the scenarios.
- **Patterns to follow:** `PartyClockOptions.now` in `ui/web/src/features/party/services/party-clock.ts`; the clock-step test in `ui/web/tests/live-updates/http-admission.test.ts`.
- **Test scenarios:**
  - The wall clock steps back 60 s (`vi.setSystemTime`), then a hint arrives: the refresh runs within 600 ms (59.6 s on `master`).
  - A read fails, then the wall clock steps back 60 s: the retry runs about 1 s after the failure (61 s on `master`).
  - A read fails with no clock step: the retry still waits its 1 s backoff.
  - Five failures arm a 16 s backoff wake, the wall clock steps forward 60 s, and another family gets a hint: its refresh runs within about 100 ms (10.3 s on `master`).
  - Sampling continues on schedule across a 60 s backward step.
  - An injected `now` that steps backward holds back no pass, retry or sample.
  - `collections.test.tsx` (fake timers installed mid-test), `admin-sampling.test.tsx` and the coordinator's sampling test still pass with the `-Infinity` default.
- **Verification:** `yarn --cwd ui/web typecheck` and `lint` are clean; `vitest run tests/live-updates` passes unshuffled and with seeds 1, 4, 7, 42 and 1234; `vitest run src/features/session` passes; the full `yarn --cwd ui/web test` passes before landing; `prose-fix` has run on the doc. The lead's commit rewrites the November entry and keeps the four coverage `waitFor` failures open with the finding that CI runs unshuffled, so U5's leak does not explain them. Afterwards the lead runs `ce-compound` for the learning that Vitest's fake `performance.now()` restarts at 0 and `vi.setSystemTime` moves only `Date`.

### U7. Python boundary covers every package

- **Goal:** the boundary test scans every package and names its two hand-run exceptions (KTD9).
- **Requirements:** R11.
- **Dependencies:** the runner consolidation's last `packages/baander-dev-ci` landing.
- **Files:** `packages/baander-dev-ci/tests/Architecture/PythonBoundaryTest.php`; `packages/baander-disc-runtime/README.md` (one sentence: the fixture check stays Python as a named exception of the boundary test).
- **Approach:**
  1. Replace the listed `packages/` roots with every directory under `packages/`, skipping `vendor` and `node_modules` as now.
  2. Widen `isWorkflow()`'s `packages/baander-` prefix to `packages/`, so `dsp`, `swoole-bundle` and `tsduck-php-ffi` are checked too, and accept each package's `Makefile`. On the current tree `tsduck-php-ffi` mentions Python only in PHP comments, which `violation()` ignores.
  3. Add the path exceptions with their reasons, and list the disc-runtime `Makefile` as the fixture check's caller.
- **Test scenarios:**
  - A `.py` path in a new package directory whose name does not start with `baander-` is a violation without any list edit.
  - The disc-runtime `Makefile` with an inline `python3 -c` is a violation; its `python3 tests/bluray_fixture_check.py` line is not.
  - Another `.py` under `packages/baander-disc-runtime` is a violation; the fixture check is not.
  - Files under audio-core's `bench/` and `tools/` pass; a `.py` elsewhere in audio-core is a violation; `tests/flac-*.sh` are scanned.
  - The real tree passes.
- **Verification:** the dev-ci tests pass under `phpunit-tooling.xml.dist`; the tooling PHPStan, format, architecture and import checks are clean.

### U8. Close the member-input-bound OpenAPI item

- **Goal:** ROADMAP.md closes the item with its evidence (KTD10).
- **Requirements:** R12.
- **Dependencies:** none.
- **Files:** `ROADMAP.md`.
- **Approach:** the lead rewrites the entry to the evidence in Scope Boundaries and records the 500 for bound violations outside the transaction port as considered and not built.
- **Test expectation:** none -- roadmap record only.
- **Verification:** the entry cites `Version20261126212434`, the commit order and the defence-in-depth 409 on `PATCH /api/playlists/{publicId}`.

### U9. Close the database drill verification

- **Goal:** ROADMAP.md closes the November drill item with the CI evidence and records what is known about the local drill failure (KTD10).
- **Requirements:** R12.
- **Dependencies:** none.
- **Files:** `ROADMAP.md` (the November entry, and item 7 of the post-quantum checkpoint, which reports a local drill failure from a worker run on 2026-12-03).
- **Approach:** close the November entry citing runs 49520506280 and 49589465950 with their PASS line, and say that no local run was made. Keep post-quantum item 7 open and add the facts in Scope Boundaries: the rehearsal's app image and the tree's migrations can differ locally, both CI passes used the image built for the commit, and no local run with a tree-built image was made. At the next checkpoint the lead adds the `development-safety` result of run 49592203522 on `5a416cac7`, where `ci.yaml` calls `scripts/test.php` directly.
- **Test expectation:** none -- roadmap record only.
- **Verification:** the November entry is closed with the runs and the commits they ran on; post-quantum item 7 is open with the image finding.

---

## Verification Contract

| Gate | Command or channel | Applies to |
|---|---|---|
| Application PHPStan | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`; a full run for U3 | U1, U2, U3 |
| Tooling PHPStan | `composer analyse:tooling` in the CI image | U3, U4, U7 |
| Imports | `composer check:imports` | every PHP unit |
| Unit and rule suites | `make test SUITE=unit ARGS='<files>'` (Unit and StaticAnalysisRules) | U2, U3 |
| Functional | `make test SUITE=functional ARGS='<files>'` | U1, U2 |
| Backend stack | `make test SUITE=backend ARGS='tests/Integration/RecommendationScheduleTest.php'` | U1 |
| Tooling | `composer test:tooling` (or the package's test files through `phpunit-tooling.xml.dist`), `composer check:tooling-architecture`, `composer check:tooling-format` in the CI image | U4, U7 |
| Web | `yarn --cwd ui/web typecheck`, `lint`; in `ui/web`, `corepack yarn vitest run tests/live-updates` unshuffled and with `--sequence.shuffle --sequence.seed=` 1, 4, 7, 42, 1234; `vitest run src/features/session`; `yarn --cwd ui/web test` before landing | U5, U6 |
| Real preview | `make preview-down`, then `make preview-up` on the worker's own preview, in the background | U4 |
| Docs | `prose-fix` on changed prose | U1, U3, U4, U6, U7, ROADMAP.md edits |
| CI | GitHub CI and Forgejo runs on `master` | all |

Run expensive suites one at a time; the backend runners tar the checkout when they start, so commit locally before a runner-based check counts.

---

## Definition of Done

- Every unit's verification holds, and each unit landed as its own commit naming only its files and the checks run on it.
- ROADMAP.md loses or rewrites each item's entry in its unit's commit (KTD1); the member-input-bound OpenAPI item and the November drill item are closed with their evidence (U8, U9); the artist-merge race, the four coverage `waitFor` failures, the console log handler gap and post-quantum item 7 are recorded as open with their findings.
- The console rule is registered and a full PHPStan run under both configurations is clean.
- `ce-compound` has run for the Vitest clock learning (after U6).
- No code, test or comment cites a plan id; tests use `baander.app`.
- Abandoned attempts are removed from the diff.
- `ce-code-review` ran over the batch and its justified findings are applied.

---

## Sources

- Recommendations: `CreateRecommendationHandler.php:47-57`, `RecommendationRepository.php` (`insertUnlessStored`, `hasDuplicateOf`, `lockMemberRecommendations`), `GenerateRecommendationsHandler.php` (collaborative rows for one user), `migrations/Version20261017000000.php:1732` (the unique index, `NULLS NOT DISTINCT`), `DoctrineTransaction.php:32-57`, `ExceptionSubscriber.php`, `b68d74326`, `c3ba4acd5`, `docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md` (KTD8, U14).
- Console: `TerminalText.php`, `AdminCommandSupport.php:171-233`, `44ef7d005`, `04263e23c`, `vendor/symfony/console` 8.1.14 (`SymfonyStyle::createBlock` escapes, `Output::write` plain mode runs `strip_tags`), `packages/baander-phpstan-rules/extension.neon`, `ConfigurationTest.php`, `LogTerminalViewer.php:55`, `:78`, `:223` (raw control writes), `config/packages/monolog.yaml` (console handler formatters), `vendor/symfony/monolog-bridge/Formatter/ConsoleFormatter.php:204-206` (its escape), `docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md` (KTD14, U18).
- Member-input bound: `MemberInputBoundException.php`, `src/Shared/Infrastructure/Doctrine/MemberInputBoundViolation.php:20-50`, `migrations/Version20261125141000.php`, `migrations/Version20261126212434.php:175-202`, `PlaylistController.php:521-527`, `tests/Integration/OpenApiSpecTest.php:449-489`.
- Development environment: `Updater.php:30` (`INTERRUPTED_PHASES`), `:129-134`, `:182-188`, `:219`, `:228`, `:294-311` (`freeze`), `:497-506` (`down`), `:557-569` (`bringDown`), `:571-619` (`recover`), `4abe50b4d` (a persistent instance left at `quiescing` after a reboot).
- Live updates: `query-coordinator.ts:128`, `:333-366`, `:377-452`; `playback-session-coordinator.ts:59`, `:400`, `:482-492`, `:1293-1306`; `personal-state.test.tsx:50-64`, `:200-233`; `http-admission.ts:89-92` and `db3abcdaa`; `docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md`.
- Python boundary: `PythonBoundaryTest.php` (`workflowFiles`, `isWorkflow`, `violation`), `packages/baander-disc-runtime/Makefile:42-59`, `tests/Fixtures/DiscMenus/bluray/README.md` (prerequisites), `docs/plans/2026-12-03-0921-fix-disc-security-review-findings-plan.md` (KTD6: the check stays Python and hand-run), `.github/workflows/audio-core.yml`.
- Database drill: `56b1d0ab4`, `a34a40f03`, GitHub runs 49520506280 and 49589465950 (`development-safety` job logs), `scripts/test-dev-database-container.sh` at `7507502f5`, `DatabaseDrill.php:165` (app image selection), `:200` (target migration from the tree), `:269` (rehearsal inside the app image), `.github/workflows/ci.yaml` (`BAANDER_TEST_IMAGE="$CI_IMAGE"`).
