# Testing

Choose a runner that reaches the behavior you changed: domain logic, persistence,
background work, native encoding or a browser flow. Start with the quick commands
below, then read the subsystem guide for prerequisites and the limits of its
results. Historical qualification results describe earlier runs; they do not
replace running the checks for your change.

## When to run full CI

For each unit in a phased plan, run the tests that exercise its changes and
static analysis on the affected paths. For PHP, run
`make phpstan PHPSTAN_OPTIONS="<paths>"` in the CI image. Run the full
`make ci` at each phase boundary and on the merged release. Record the
suite counts and static gate results in the commit message that lands the change.

## Test Suites

| Suite | Directory | Scope |
|-------|-----------|-------|
| **Unit** | `tests/Unit/`, `packages/baander-http-client/tests/`, `packages/baander-image-processing/tests/`, `packages/baander-media-metadata/tests/`, `packages/baander-redis-rate-limiter/tests/` | Domain behavior, package mechanisms and application/infrastructure contracts; no Symfony kernel boot |
| **StaticAnalysisRules** | `packages/baander-phpstan-rules/tests/` | Custom PHPStan rules, including parsed-source request-payload fixtures |
| **Functional** | `tests/Functional/` | HTTP controllers, console commands, and application flows with Symfony kernel, PostgreSQL, and Redis |
| **Integration** | `tests/Integration/` | Database schema, firewall matrices, transport delivery, and concurrency contracts against disposable services |
| **Tooling** | `packages/baander-*/tests/`, `tests/Tooling/` | Standalone build, deployment, website, and test-runner orchestration contracts (`phpunit-tooling.xml.dist`) |

## Quick Start

Generate the standalone tooling autoloaders (`composer tooling:autoload`), select the application CI test image with `BAANDER_TEST_IMAGE`, and run the disposable backend coordinator from the repository root:

```bash
# List every suite with its host requirements, images, time budget and artifacts
php scripts/test.php list

# Run all four backend PHPUnit suites in disposable containers
php scripts/test.php run backend

# Run only unit and custom PHPStan rule suites
php scripts/test.php run unit

# Run a single functional or integration test file
php scripts/test.php run functional tests/Functional/Controller/MemberMusicLoveTest.php

# Run Composer validation, a normalization dry run, PHPStan, Deptrac, the import check and
# the tooling architecture, format and PHPStan checks in one container, then all backend
# suites with coverage on the same image
make ci

# Run the standalone tooling test suite and architecture gates
composer run-script --timeout=7200 test:tooling
composer analyse:tooling
composer check:tooling-architecture

# Run web unit tests and Playwright E2E browser suites
yarn --cwd ui/web test
make preview-up
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless
```

The suites run with access tokens in the default `hmac` mode, under the committed test
secret `tests/Fixtures/Auth/access-token.secret`. Set
`BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa` to run them with tokens signed by an RSA key
pair: `compose.test.yaml` passes the value to the application container as
`OAUTH_ACCESS_TOKEN_SIGNING`, and the runner then creates the pair with
`app:oauth:generate-keys`. The integration tests that boot the production kernel
follow the same setting, through the key that `AccessTokenTestKey` writes for them.
The firewall and key rotation acceptance tests run in both modes in every run.

These environment and fixture rules apply to every suite:

- **Test domains:** Always use `baander.app` or its subdomains in fixtures and email addresses (`user@baander.app`). Keep HTTP and DNS mocked or routed to disposable local services.
- **Disposable databases:** Functional and integration lanes provision isolated `compose.test.yaml` stacks (`app` → PostgreSQL 18 + PGroonga + Redis). Test worker PHP processes get a 512 MiB memory limit and reporting processes 2 GiB.
- **No production state:** Fixtures under `tests/Fixtures/` prepare and observe only disposable databases. Never point them at an installed or persistent development database.

## Listing and Running Suites

Every suite in this guide runs through one command, `php scripts/test.php`, which reads
its suites from `packages/baander-configuration/resources/test-suites.json`. The command
needs the workflow tooling, so run `composer --working-dir=scripts install` once first.
`php scripts/test.php list` shows each suite with its host requirements, image roles,
time budget and artifact location. The budget is the value resolved for the current
environment, and `list` names the variable or flag that overrides it.

```bash
# Run one integration test file through the functional preset
php scripts/test.php run functional tests/Integration/CoverlessAlbumKeysetTest.php

# The same through Make
make test-list
make test SUITE=functional ARGS="tests/Integration/CoverlessAlbumKeysetTest.php"

# Name the CI check jobs that the changes since origin/master can affect, and why
php scripts/test.php select --base origin/master
```

The arguments after the suite id reach the suite unchanged. A preset is a base suite
with fixed arguments or environment: `unit` runs
`backend --testsuite Unit,StaticAnalysisRules`, and `dev-worker-source` runs
`worker-operator` with `BAANDER_TEST_DEV_SOURCE_BIND=1` and
`BAANDER_TEST_OPERATOR_IN_CONTAINER=1`. `make phpunit` runs the `backend` suite with
coverage reports and a default budget of 5400 s, and `make paratest` runs it with
`PARATEST_OPTIONS`.

When the suite returns, the command exits with the suite's own status and prints one
line on standard error, such as `scripts/test.php run unit: passed (exit 0) in 412.3 s`.
The commit-claims hook takes that line as the record of a test run. Failures of the
command itself use two codes: 2 for a usage error, and 70 when it cannot read the
catalog or start the suite. When SIGINT or SIGTERM reaches the command and the suite
still returns 0, the command exits with 128 plus the signal number.

`hook` and `child` start the entry points that package code starts by id, such as the
browser checkpoint of the worker drills. `list` leaves them out, and they print no summary
line.

`select` answers a different question: which CI check jobs can the changes since a base
commit affect? It compares the changed files with the paths each job claims. A changed
shared input, such as a workflow, the `Makefile` or a Dockerfile, selects every check,
and so does a changed file that no check claims. Files such as `ROADMAP.md` and those
under `docs/` select none, and `build`, `production-image` and `production-image-arm64`
always run. Without `--head`, the comparison includes the working tree and untracked
files. `ci.yaml` does not use the selection yet: each of its runs still runs every check.

## Lock Orders

A backend run records in which order each transaction locks rows of which tables, and
compares them. Two transactions can wait for each other when one holds a row of table A
and wants one of table B, the other holds B and wants A, and PostgreSQL's row lock modes
conflict on both tables. The two do not have to meet in the test run. One message
with several statements, as the projector of the live updates sends it, is read statement
by statement and counts as a transaction.

The run fails on such a pair when one side is the deletion of an account: its first
transaction, `AccountDeletion::begin`, which locks rows of the member's party and of their
sign-ins, or one of the later ones, `AccountDeletion::finish`, whose cascades reach the rows of
nearly every member feature. The report names the method that opened
each transaction, the tables, the modes and the statements:

```text
Two transactions can deadlock:
  App\Activity\Application\CommandHandler\SetWatchedHandler::__invoke
    holds watched_marks FOR UPDATE: DELETE FROM watched_marks WHERE user_id = ? AND episode_id IN (?)
    wants users FOR KEY SHARE: INSERT INTO resume_positions (id, user_id, video_id, …
  App\Auth\Application\Service\AccountDeletion::finish
    holds users FOR UPDATE: DELETE FROM users WHERE id = ?
    wants watched_marks FOR UPDATE: DELETE FROM users WHERE id = ?
  Table pairs of these two: [["watched_marks","users"]]
```

It is in `finalize.log` of the run's artifacts. `run/lock-orders.json` there also counts the
conflicts between other transactions by table pair, and lists the statements that the reader
did not understand; their locks are missing from the check. The check runs when the lanes
are joined, so a backend shard alone does not run it.

When a run reports a new pair, let the writer lock the account before the member's rows, or
lock the tables in the order of the deletion. If a deadlock costs nothing or the two cannot
meet, add the table pairs to `tests/Fixtures/LockOrder/accepted.json`:

```json
{
    "openers": [
        "App\\UserPreference\\Infrastructure\\VersionedPreferencesAdapter::saveForUser",
        "App\\Auth\\Application\\Service\\AccountDeletion::finish"
    ],
    "tables": [["user_settings", "users"]],
    "reason": "Only the member's own rows: the deletion tries again, or the write of the account that goes fails."
}
```

The first opener locks the first table of each pair before the second. An entry covers
these two methods and these pairs only. A run of the whole suite also fails on a pair of
the list that no recorded transaction needs any more, and when a lane with a database or
the deletion of an account was not recorded. A run of selected files checks neither.

- **What a statement locks:** `SELECT … FOR` locks the tables it names. A write also locks
  the parents of the foreign keys it sets, a second update of a table all its parents, and
  a `DELETE` everything its cascades and `SET NULL` actions reach. The schema supplies these from the migrated database, except
  for triggers: add a new trigger function to `tests/Support/LockOrder/TriggerLocks.php`
  with the rows it locks, or the run fails. Rows that the transaction inserted itself do
  not count, because no other transaction can hold them.
- **What keeps two transactions apart:** a row of a third table that both lock before, in
  modes that conflict, when cascades from that table reach both tables of the pair. An
  advisory lock whose key is the hash of a literal keeps them apart for every table.
- **Which transactions count:** those that a method in `src/` opens. A test that builds its
  own connection for application code opens it with `RecordedConnection::open()` instead of
  `DriverManager::getConnection()`; the test kernel's connection is recorded already.
- **What the check does not see:** advisory locks of a key that varies, locks on whole
  tables, waits for a unique key, the order of rows within one table, and statements outside a transaction.
- **Tables, not rows:** the check takes rows of one table for the same row. It can
  therefore report two transactions that never meet, and it can miss a deadlock: an earlier
  lock on another account's row counts like one on the right account. A writer that locks
  its own account and then writes another member's rows passes.

## Backend & Conventions

| Guide | Coverage |
|-------|----------|
| [Testing Pyramid and E2E Layers](testing-pyramid.md) | Five-layer testing pyramid, boundaries between `Unit`, `Functional`, and `Integration` suites, and the four end-to-end browser verification layers |
| [Backend Runners and Coverage](backend-runners.md) | Host prerequisites, tooling checks, the `backend` suite's lane scheduling (`Unit`, native, functional/integration stacks), coverage validation, `phpstan` / `deptrac`, and CI publication gates |
| [Unit and Functional Conventions](conventions.md) | Manual domain construction, `App\Tests\Functional\TestCase` helpers, `X-Baander-Test-User-Id` authentication, `successResponse()` vs `created()` shapes, `jsonb` float round-trips, DAMA transaction isolation, and controller coverage |
| [Security, Firewall, and Network Suites](security-and-firewall.md) | Refresh-token reuse grace and concurrency (`RefreshTokenGraceTest`, `RefreshTokenConcurrencyTest`), DPoP Redis outage behavior (`DpopStoreOutageTest`), signed video delivery and catalog/playlist mutation firewall matrices, atomic rate-limit storage, and outbound destination / native DNS bounds |

## Workers, Runtime & Media

| Guide | Coverage |
|-------|----------|
| [Messaging and Worker Qualification](workers-and-messaging.md) | Messenger workloads and a chooser for worker setup, lifecycle, capacity, runtime and scheduler checks |
| [Media and Playback Qualification](media-and-playback.md) | Choose native encoding, playback lifecycle, adaptive playback, capacity or deployment checks |
| [Production Runtime Drills](runtime-drills.md) | Container startup probes, worker/outbox/producer runtime drills, Swoole `app:serve` runtime and drain verification (`web-shutdown`), WebSocket ticket and proxy log security drills, and manual Safari verification on macOS and iOS |

### Worker runners

| Guide | What it checks |
| --- | --- |
| [Worker Runner Setup](worker-runner-setup.md) | Prerequisites and runner selection |
| [Worker Lifecycle](worker-lifecycle-qualification.md) | Containment, retirement, recovery and lifecycle operations |
| [Worker Capacity](worker-capacity-qualification.md) | Ordinary worker scaling and capacity qualification |
| [Worker Runtime](worker-runtime-qualification.md) | Runtime and production worker image checks |
| [Scheduler Qualification](scheduler-qualification.md) | Scheduled work and occurrence persistence |

### Media and playback runners

| Guide | What it checks |
| --- | --- |
| [Native Media](native-media.md) | FFmpeg segment encoder suites and AAC implementation |
| [Spoken Audio Files](spoken-audio.md) | Real and generated audiobook and podcast files, what FFprobe and the tag readers return for each, and how far players miss a place |
| [Playback Lifecycle](playback-lifecycle.md) | Deployment-to-browser playback and client controls |
| [Subtitles](subtitles.md) | Timed visible cues, authored fonts, burn-in, native menus and physical receiver evidence |
| [Media Capacity](media-capacity.md) | Shared execution slots and load qualification |
| [Encoder Cost](media-encoder-cost.md) | Per-job and hardware encoder measurement procedures and recorded results |
| [Movie Endpoint Playback](movie-endpoint-playback.md) | Playback through the movie endpoints |
| [Adaptive Playback](adaptive-playback.md) | Quality selection, sparse or delayed output and audio scenarios |
| [Deployment Qualification](deployment-qualification.md) | Complete deployment checks and qualification VMs |
| [Playback Destinations](playback-destinations.md) | Multi-tab close, takeover and recovery behavior |

## Frontend & Client Qualification

| Guide | Coverage |
|-------|----------|
| [Frontend, Browser, and Audio Testing](frontend-and-browser.md) | Choose web and Bånder Audio Core checks |
| [Browser Harnesses](browser-harnesses.md) | Browser setup and dedicated UI verification |
| [Web Audio Testing](web-audio-testing.md) | Audio graph, spectrum and EQ checks |
| [Web Store Debugging](web-store-debugging.md) | Store isolation and debugging |
| [Live-Update Qualification](live-updates.md) | End-to-end browser verification and production-mode capacity qualification for committed change capture, revision projection, and WebSocket `live.changed` hint delivery |
