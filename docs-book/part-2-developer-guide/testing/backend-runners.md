# Backend Runners and Coverage

Bånder uses PHPUnit 13 with four test suites in the tracked `phpunit.xml.dist`.
Disposable container runners exercise the application's PHP runtime without using
the development database or Redis instance. The Makefile test targets use the same
disposable coordinator.

## Test Suites

| Suite | Directory | Scope |
|-------|-----------|-------|
| **Unit** | `tests/Unit/`, `packages/baander-http-client/tests/`, `packages/baander-image-processing/tests/`, `packages/baander-media-metadata/tests/`, `packages/baander-redis-rate-limiter/tests/` | Domain behavior, package mechanisms and application/infrastructure contracts; no Symfony kernel boot |
| **StaticAnalysisRules** | `packages/baander-phpstan-rules/tests/` | Custom PHPStan rules, including parsed-source request-payload fixtures |
| **Functional** | `tests/Functional/` | With Symfony kernel container, database, and services |
| **Integration** | `tests/Integration/` | Database, transport, and other integration contracts against configured test services |


## Running Tests

The orchestration scripts run on the host and need PHP 8.5+ with Swoole, Composer,
Bash and GNU coreutils; process groups also need `setsid`. Generate their standalone
loaders with `composer tooling:autoload`, which installs the Composer projects under
`scripts/` and `relay/` without booting the application kernel. Production worker
images install only the standalone scripts project's loader, without development
dependencies, next to the application's separate production loader. Worker and
HTTP fixtures select the matching Composer boundary, and host-source archives carry
the standalone loader required by tooling entrypoints.

With the root development dependencies installed, run the workflow checks from the
repository root:

```bash
composer run-script --timeout=7200 test:tooling
composer test:registry-subjects
composer analyse:tooling
composer check:tooling-format
composer check:tooling-architecture
```

The tooling suite uses `phpunit-tooling.xml.dist` and stays separate from the
four application suites. `composer run-script --timeout=7200 test:tooling` runs it with
ParaTest, whose worker processes each take one test file at a time, and starts one
process per logical CPU; append `-- --processes=4` to choose another number. It excludes
the `registry-python-subject` group, and `composer test:registry-subjects` runs that group
against the unchanged registry backup service and enrollment issuer. Those programs
under test need Python 3; set `REGISTRY_SUBJECT_PYTHON` to select their interpreter.
Both suites are mandatory CI gates. The test and analysis commands install the
standalone loaders before running. Use `composer format:tooling` to apply the scoped
PER-CS3 formatting rules before checking them.

`composer check:tooling-architecture` combines `composer deptrac:tooling` with
`composer check:tooling-source-policy`. Together they reject reverse CLI
dependencies, raw process/Docker bypasses, manual implementation loaders and
duplicated image/layout defaults. These commands describe the required gates;
passing results and live qualification limits belong in the roadmap.

CI also runs the harness suite in the `tooling` runtime from
`docker/runner/Dockerfile`, without Python, pcntl or posix. The
`docker/runner/tooling-test.Dockerfile` copies source and Composer dependencies
from the application CI image, so this check needs no host bind mount. Its build fails
if the image has Python, pcntl or posix, and the suite then runs in a container of the
image without a network. Both CI runs use four ParaTest processes. The CI
image's build context keeps `.github/workflows` and `.github/actions` and excludes
the rest of `.github`, so the workflow contract tests read the shared workflow
tree inside the image.

Use an application image that satisfies the current Composer lockfile. To build
one locally and select it for the disposable runners:

```bash
php scripts/build-application.php --buildx --target ci --tag baander-ci:local
export BAANDER_TEST_IMAGE=baander-ci:local
```

The build entrypoint supplies the canonical `APP_HOME` and image layout metadata
from the selected source and verifies the resulting image. Direct runtime-image
builds without that contract fail. The
[tooling package reference](../getting-started/workflow-tooling.md#configuration-and-image-roles)
lists role image overrides, Docker selector precedence and finite budgets. Supported
configuration is captured once per invocation; nested hooks use the same resolved
target and image selections.

The default image reference in the runners may require registry access. The same
variable selects an existing, locally qualified image instead; check its PHP
extensions and locked Swoole version first. Host PHP is not a substitute unless
it meets those requirements. The unit and messaging runners stream the current
checkout and installed Composer dependencies into an isolated container, so the
image does not supply an older copy of the application source and a code change
needs no rebuild. Rebuild the image with the command above when its own content
changes (PHP extensions, the locked Swoole version, system packages, FFmpeg) or
when `docker images` no longer lists the tag.

The shared backend coordinator runs all four suites when no selection is given:

```bash
php scripts/test.php run backend
php scripts/test.php run unit
php scripts/test.php run backend tests/Integration/RefreshTokenGraceTest.php --filter test
php scripts/test.php run backend --coverage-text=coverage/report.txt --coverage-clover=coverage/clover.xml
```

It requires the host tooling baseline above, Docker and the Docker Compose plugin.
The coordinator reads these environment settings:

| Setting | Default | Effect |
|---------|---------|--------|
| `BAANDER_TEST_PROCESSES` | from the machine | Workers, `1` through `8`. The value sets the ordinary lane's ParaTest processes and the number of stack lanes. `1` is the diagnostic setting and runs one lane at a time. Without it, a run takes three workers for every eight processors of the Docker host and no more than one for every 4 GiB of its memory, at least two; its files get a stack lane for every 45 seconds that their [weights](../../../scripts/backend-test-weights.json) add up to. A run with a lane selection or a run id takes two, because all shards need the same count. |
| `BAANDER_TEST_TIMEOUT` | `3600` | Seconds for the complete run, including setup. `make phpunit`, the coverage run that `make ci` uses, defaults it to `5400`, and CI's "PHPUnit with coverage" step sets the same value: with coverage the database lanes need longer than an hour. |
| `BAANDER_TEST_HOST_DIRECTORY` | `/tmp/baander-host-` and the user's number | Holds the lock that lets one complete run at a time onto a machine. |
| `BAANDER_CLEANUP_TIMEOUT` | `300` | Seconds that all cleanup shares. Six database stacks take 70 to 85 of them on an idle machine. |
| `BAANDER_TEST_ARTIFACTS` | `var/test-runs` | The parent directory of the run's artifact directory. |
| `BAANDER_TEST_IMAGE` | the catalog's application image | The application runtime. |
| `BAANDER_TEST_POSTGRES_IMAGE` | a build from the checkout | The extension-capable database image. |
| `BAANDER_TEST_CHECKOUT_IN_IMAGE` | unset | `1` runs the source in the image. CI sets it for its freshly built image; local runs copy the current source and installed dependencies into each container. |
| `BAANDER_TEST_DISABLE_SWOOLE` | `0` | `1` removes the dedicated Swoole loader in each disposable app container, as [Messenger without Swoole](workers-and-messaging.md#messenger-without-swoole) describes. |
| `BAANDER_TEST_LANES` | unset | A comma-separated lane selection: `ordinary`, `native` and `stack-1` up to one stack lane per worker. A selection makes the run a backend shard. Any other name is a usage error before the first Docker call. |
| `BAANDER_TEST_RUN_ID` | random | The run id that discovery records, 32 lowercase hexadecimal digits. All shards of one run set the same id. |

A complete run, one whose arguments leave out no test, waits until no other complete run
of the same user is on the machine, and says which process and checkout it waits for. Two
at once take longer than one after the other, and tests with a time limit fail under the
load. A run of selected files or lanes does not wait. The time spent waiting does not count
against `BAANDER_TEST_TIMEOUT`.

Ownership receipts that cleanup could not resolve stay in the run artifacts; keep
them and their saved transport material to clean up against the recorded daemon. A
cleanup failure fails an otherwise successful run. Messaging has a finite
`600`-second catalog budget, overridable through `tooling.budgets.messaging`.

Unless `BAANDER_TEST_POSTGRES_IMAGE` or the `tooling` object in `dev.local.json` selects
a database image, the backend coordinator (`make phpunit`, `make ci`) and the stack
isolation probe build the database image from the checkout's
`docker/postgres/Dockerfile` before the first service stack starts. The stacks use that
build's image ID. Compose resolves only tagged images, so the runner tags the build
`baander-database:build-` followed by 12 hex digits of an xxh128 digest over
`docker/postgres/`. Checkouts with different database sources get different tags, and
the default tag, which the other runners read, stays where it was. When those sources
have not changed, the build comes from Docker's cache in a few seconds and keeps its
image ID. A cold build downloads packages, so it needs network access, and its time
counts against `BAANDER_TEST_TIMEOUT`.

The other runners use the local tag `baander-database:latest`, the default in
`compose.test.yaml` and `packages/baander-configuration/resources/tooling-defaults.json`.
Nothing rebuilds that tag for them: only a manual build refreshes it, so it keeps
whatever `docker/postgres/Dockerfile` described when it was last built, and a host may
not have it at all. On the development host it was a Debian 12 build with PGroonga 4.0.5
until 2026-11-16, although the Dockerfile had moved to Debian 13 on 2026-11-03, and on
2026-12-02 the tag was missing. After the Dockerfile changes, rebuild the tag, or name a
current build with `BAANDER_TEST_POSTGRES_IMAGE`:

```bash
docker build --file docker/postgres/Dockerfile --tag baander-database:latest docker/
```

An image with PGroonga older than 4.1.0 fails `PgroongaSearchCompatibilityTest` with a
message that names 4.1.0. CI does not use the local tag; it pulls
`baander-postgres:latest`, which the "Build PostgreSQL Image" workflow publishes on a
`master` push that changes `docker/postgres/`.

The coordinator discovers the selection once and splits it into three kinds of lane:

1. Ordinary unit and rule tests run in ParaTest workers that are recycled after 25 files.
2. The native manifest, `scripts/backend-native-tests.json`, lists Swoole, fork,
   signal and fixed-resource tests. They run on one worker in a privileged
   container with networking disabled, and that worker starts afresh for every
   file. Add new native tests to this manifest.
3. Functional and integration files are spread over at most the requested number
   of independent app/PostgreSQL/Redis stacks declared in `compose.test.yaml`.
   Each stack uses a unique disposable Compose project and runs one worker with a
   fresh process for every file.

The stack lanes are balanced by weight, longest first: the coordinator takes the
files from the heaviest to the lightest and gives each one to the stack lane with
the least weight so far. Files of equal weight go in path order, and lanes of equal
weight are filled lowest number first. The same files and weights always give the
same lanes. The weights, in seconds per file, come from
`scripts/backend-test-weights.json`; a file without an entry counts the median
weight. A coordinator test fails when an entry names a file that does not exist.
Regenerate the weights from a complete run's artifact directory:

```bash
php scripts/generate-backend-test-weights.php --per-file-seconds=0.3 var/test-runs/<run> > scripts/backend-test-weights.json
```

A file's weight is the sum of its test case times in the stack lanes' JUnit reports
plus `--per-file-seconds`, the fixed cost each file pays for its fresh worker. To
measure that cost, subtract a stack lane's JUnit total from the `Time:` line that
ParaTest prints at the end of its lane log, and divide by the lane's file count.

With two or more workers, the database lanes run beside the others, and each prepares
its own database while the next one starts. With four or more workers, the native lane
starts before them, because its tests run one after the other and take as long as a
database lane, and the ordinary lane starts last. With two or three, the native lane
waits for the ordinary one. With one worker, the lanes run one at a time in the order
listed above.

Scheduling stays at class/file level; the coordinator does not use ParaTest's
method-level `--functional` mode.

When coverage reports are requested, discovery does two more things. With Xdebug
off, it warms PHPUnit's static-analysis cache for the coverage filter into
`phpunit-cache/` in the run directory, and it records the filter's files in
`discovery.json`. The run directory travels into every lane, so each lane finds the
analysis already cached instead of analysing the source tree in a fresh container.
Lanes run with `includeUncoveredFiles="false"`, so a lane's serialized coverage
holds only the files its tests loaded. When a lane ends, the coordinator copies back
its JUnit report, serialized coverage and result record; the cache stays in the
container.


Each stack owns its cache, temporary files, sockets, database and Redis server, and
an RSA key pair when `BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`; the default `hmac` mode
reads the committed test secret. It uses no writable host mounts or published ports. The runner exports
the database and Redis DSNs so nested PHP processes reach the same stack. Each
database runs migrations twice. Setup runs as root inside the disposable container,
and tests run as `www-data`, so permission checks still apply. Test worker PHP
processes get an explicit 512 MiB memory limit. Coordinator and reporting PHP
processes get 2 GiB, because full-suite serialized coverage needs more memory
than individual test files.

JUnit validation requires every discovered class, method and dataset label
exactly once. Crashes, missing reports, unexpected identities and configured
strict failures fail the run. Skipped or incomplete cases remain observed
identities without suppressing PHPUnit's failure policy. A test with both `#[Repeat]`
and a data provider fails this check even when every repetition passes: discovery names
a repetition `<method>#<dataset> (repetition N of M)`, while the JUnit report names it
`<method> with data set "<dataset>" (repetition N of M)`. Repeat such a test by running
PHPUnit in the container directly rather than through the runner. The coordinator pins
one random seed across lanes; use `--random-seed` to reproduce it. Custom
configurations preserve relative paths and source filters, but suite-specific
bootstraps are rejected.

Logs, manifests, JUnit and serialized coverage remain under the printed
`var/test-runs/<run>/` directory, including failed runs. Set
`BAANDER_TEST_ARTIFACTS` to choose a different parent directory. ParaTest adds
its progress marks to the lane log (`<lane>.log`) as each test file finishes: a
slow lane's log keeps growing, while a stalled lane's log stops. The lane's JUnit
report appears only when the lane completes. For a lane that crashed or ran out of
time, the coordinator also keeps `<lane>/started/`, one log per test process, and
`<lane>/processes.log`, the container's processes with their state and the kernel
function each waits in. The last line of a process's log is the last test it started,
or `finished` when it ran all its tests but did not exit. Containers, networks and volumes are
removed on completion, timeout or interruption, and
cleanup failure fails the run. Service stacks use bounded
`docker compose down --volumes --remove-orphans` after collecting diagnostics.
Finalization starts by writing the uncovered-file seed, `run/uncovered.cov`. It
holds every filter file that no lane loaded, with all of that file's executable
lines uncovered, classified by the same static analysis the lanes use. It carries
the lanes' build information, which the coverage merger compares, and its result
record, `run/uncovered.result.json`, holds its digest and no test identities. Final
coverage is published only after identity and artifact checks: each lane's coverage
must lie inside the coverage filter, every coverage file that holds data must share
one base path, and every coverage file, the uncovered-file seed included, must match
the digest in its record. Merging retains uncovered executable lines and exclusions.
Validate the standard reports with `php scripts/validate-backend-coverage.php coverage`
before using `coverage/metrics.json`.

One run's lanes can also run as backend shards: separate coordinator runs, each of
which starts only the lanes that `BAANDER_TEST_LANES` selects. All shards of a run
need the same arguments, `BAANDER_TEST_PROCESSES`, random seed and
`BAANDER_TEST_RUN_ID`, so they discover the same files and write the same lane
manifests. A shard prints its selection, seed and run id after discovery, writes
every lane's manifest and runs only its own lanes. It fails when one of them fails,
and it neither finalizes nor publishes reports. `make ci` refuses to start while
`BAANDER_TEST_LANES` is set. A merge then joins the shards:

```bash
export BAANDER_TEST_PROCESSES=4 BAANDER_TEST_RUN_ID="$(openssl rand -hex 16)"
BAANDER_TEST_LANES=ordinary,native,stack-1 make phpunit PHPUNIT_OPTIONS='--random-seed 1'
BAANDER_TEST_LANES=stack-2,stack-3,stack-4 make phpunit PHPUNIT_OPTIONS='--random-seed 1'
php scripts/merge-backend-shards.php var/test-runs/<first shard> var/test-runs/<second shard>
```

The merge takes the shards' artifact directories. It accepts them only when every
shard's `timing.json` shows status `0` and the same image ID, and that ID must also
be the image the merge resolves from `BAANDER_TEST_IMAGE`. In a fresh container of
that image, the backend runner checks that the shards' `discovery.json` and lane
manifests are byte-identical and that every lane ran in exactly one shard. The error
names any lane that no shard ran. The runner then joins the shards' lane reports
into one run directory, and finalization checks every lane's status, run id,
identities and digests as it does for a single run, and publishes the coverage
reports. The merged artifact directory has a single run's layout, so
`compare-backend-runs.php` reads it. Its `timing.json` lists each shard's artifact
directory, status, elapsed time and lanes, and gives the slowest shard's elapsed time
as the run's.

CI runs the backend suite this way. The `build` job of `ci.yaml` draws the seed and
the run id once and publishes them as job outputs, so a re-run of a failed shard
discovers the same order. The `backend-shard` matrix runs six shards with
`BAANDER_TEST_PROCESSES=8`: `ordinary`, `native`, `stack-1,stack-2`,
`stack-3,stack-4`, `stack-5,stack-6` and `stack-7,stack-8`. A stack lane is one
process, so the eight workers split the database-backed files into eight lanes, and
each stack shard runs two of them on its own runner. The native lane runs alone, so
its process and timing tests do not share a runner with the ordinary lane's eight
processes. A passing shard uploads its `timing.json` and the files of its
`run/` directory as `backend-shard-input-<shard>`. `quality-gate` fails unless every
shard passed, downloads those inputs and merges them, and publishes the coverage
report.

Runner regressions use `composer run-script --timeout=7200 test:tooling` and the
`BackendTestRunnerTest` PHPUnit file. The destructive isolation probe,
`php scripts/test.php run backend-stack-isolation`, creates two disposable stacks
to check database outages, Redis pause/flush, cache/socket separation and
inherited DSNs. Runtime security drills remain separate serial commands.

For qualification, `php scripts/compare-backend-runs.php <reference> <candidate>` compares
selected and completed identities, seed, timings, coverage denominators and
exact executable/covered line sets. It merges every serialized coverage file under
`run/`, the uncovered-file seed included. Coverage validation and comparison require the
PHP DOM extension. Coverage comparison also uses the root Composer dependencies
to read serialized artifacts.

Full coverage qualification matched 9,098 selected/completed test identities,
44,191 executable lines and 35,385 covered lines between the sequential reference
and ParaTest. Use the run comparison command above to inspect timings and
identity or coverage differences in retained artifacts.


`WorkerDeploymentLeaseSchemaTest`, run through the functional runner, uses the fully
migrated application kernel to check that ORM introspection preserves the DBAL-owned
lease table (see [Messaging and Worker Qualification](workers-and-messaging.md)). The
PGroonga search tests exercise production Doctrine filtering and scored SQL against
mapped PGroonga indexes; they require the project's extension-capable database image.
The functional and messaging runners both fail on PHPUnit notices and skipped tests,
and neither reads an ignored local `phpunit.xml`.

The Makefile's `phpunit`, `paratest`, and `ci` test steps use the same coordinator
and tracked configuration. `PHPUNIT_OPTIONS` and `PARATEST_OPTIONS` forward test
selections; use `BAANDER_TEST_PROCESSES` to choose the worker count. Direct
`make exec` commands select this worktree's preview and require a separately
configured development test environment. They do not provision a test database or
select the persistent instance, so prefer the disposable coordinator for
database-backed tests:

```bash
# Run all tests
make phpunit

# Run a single test file
make exec cmd="./vendor/bin/phpunit -c phpunit.xml.dist tests/Unit/Catalog/Domain/Model/AlbumTest.php"

# Run a specific suite
make exec cmd="./vendor/bin/phpunit -c phpunit.xml.dist --testsuite Unit"

# Run the custom PHPStan rule tests
make exec cmd="./vendor/bin/phpunit -c phpunit.xml.dist --testsuite StaticAnalysisRules"

# Run a specific controller's functional tests
make exec cmd="./vendor/bin/phpunit -c phpunit.xml.dist --filter NotificationControllerTest"

# Run a single test method
make exec cmd="./vendor/bin/phpunit -c phpunit.xml.dist --filter testCreateWithRequiredFields"

# Keep Xdebug off in a container where debug-on switched it on
make exec-bash cmd="XDEBUG_MODE=off ./vendor/bin/phpunit -c phpunit.xml.dist"
```

The `functional` preset (`php scripts/test.php run functional`) passes its arguments
to the backend coordinator. Functional and integration files in the selection
therefore run on isolated PostgreSQL/Redis stacks with a fresh copy of the checkout,
and Doctrine migrations run twice on each stack before PHPUnit starts. With no arguments the preset selects `tests/Functional`.
A fresh database executes `Version20261223210000`, which creates the whole schema, and any
migration after it; the second run checks that recorded migrations leave no pending
work.
Integration tests that commit take a schema of their own from
`tests/Support/FixtureSchema.php`, as
[Tests That Commit](conventions.md#tests-that-commit) describes. It and the runtime
fixtures use `tests/Support/FinalSchemaBootstrap.php`, which applies the migration files
in timestamp order to an empty schema and reuses the extensions already provisioned in
the database. A test that
needs only a few tables copies them from the migrated `public` schema with
`tests/Support/FixtureTables.php`: their checks, their indexes except PGroonga's and
the foreign keys between them, and on request their triggers.

To check playlist persistence conflicts, run:

```bash
php scripts/test.php run functional tests/Integration/PlaylistConcurrencyTest.php tests/Integration/PlaylistMutationFirewallTest.php tests/Integration/InitialSchemaMigrationTest.php
```

The concurrency test opens independent PostgreSQL sessions to check competing
playlist writes, collaborator additions, reorders and cascaded membership removal,
and verifies that a losing save rolls back without replacing the winner. The
firewall test checks revision validation and stale-reorder responses alongside
the existing permission matrix. The migration test covers fresh initialization, the
refusal of a database that already holds objects, and a repeat run with no pending
work.


The functional runner also supplies the isolated PostgreSQL/Redis environment
aliases that integration tests need for the full migrated schema and kernel.
`CoverExtractionPersistenceTest` disables DAMA rollback with its supported attribute
and observes commits through a second connection. It injects a real flush failure,
then verifies that the worker's Swoole pool release and Symfony reset let the
same handler retry successfully. The test asserts the exact expected pool-reset
diagnostic, and the unexpected-output checks stay enabled.

These selections use the shared coordinator's PHP memory limits (512 MiB for test
workers, 2 GiB for reporting processes) and its default 3600-second overall timeout.
Each disposable Compose project supplies its own database and Redis DSNs, overriding
the tracked PHPUnit defaults, and removes its containers, network and volumes after
diagnostics are collected. The test firewall uses the test authenticator, so these
runs do not verify production bearer-token or DPoP authentication. The full-suite
qualification checkpoint above records the verified selection.

New migrations use `VersionYYYYMMDDHHMMSS` and normal timestamp ordering after
`Version20261223210000`. The initial migration is irreversible. Its empty-target
guard rejects existing user objects while initialization is pending, and the
unknown-history guard rejects records of the migrations it replaced. Neither ordinary
confirmation nor `--no-interaction` bypasses these checks. See the
[manual reset procedure](../../part-1-operator-guide/maintenance/upgrading.md#manual-reset-of-an-existing-database)
for an existing database; a reset needs explicit owner approval for that target.

## Coverage

`make phpunit` runs the disposable coordinator with coverage and writes
`coverage/report.txt` and `coverage/clover.xml`. Per-lane JUnit and serialized
coverage remain under the printed `var/test-runs/<run>/` artifact directory.
`make paratest` runs the same suites without coverage unless report options are
supplied. `make ci` runs the same backend step as `make phpunit`, with
`BAANDER_TEST_IMAGE` set to the image its static checks used.

## Static Analysis

PHPStan runs alongside tests:

```bash
# Run PHPStan
make phpstan

# Check architectural dependencies
make exec cmd="vendor/bin/deptrac analyse --no-cache --no-progress"
```

Run these in the application PHP runtime with the current Composer dependencies.
Existing baselines record debt; do not regenerate or expand them to hide a failing
check. Fix runtime defects before cleaning up annotations. The application
publisher requires both analyses to pass, in addition to its test gates.

`make phpstan` and the static steps of `make ci` run through
`scripts/check-backend-container.php`. The script copies a snapshot of the
worktree, uncommitted changes included, and the installed `vendor`,
`scripts/vendor` and `relay/vendor` directories into a fresh application root in a
disposable container without network access. It then runs the given commands there
as `www-data` with `APP_ENV=test` and umask 022, the umask of CI's `docker run`. The
installed dependencies must match `composer.lock`.

The script takes one command after `--`, or several as repeated `--command` options,
each a shell command line. It runs them in order in the same container and stops at
the first failure, returning that command's status. `make ci` passes its static
checks this way, so they share one container and one image.

`--image` selects the image, and the Make targets pass `BAANDER_TEST_IMAGE` as
`--image`. Without it, the script builds a CI image from the snapshot, tagged
`baander-check:<snapshot digest>-<owner token>` and recorded in an ownership receipt,
and removes it when the commands finish, whether they pass or fail. `--keep-image
DIRECTORY` keeps the image and its receipt in that directory and writes the image name
to `DIRECTORY/image`; a later call with the same directory reuses the image while the
snapshot is unchanged. `--remove-image DIRECTORY` then removes the image, the files
the script created in the directory and the directory itself. `make ci` keeps its
image this way for the backend suite and removes it at the end, also after a failed
check.

The same script runs the other static gates for the current tree, which are
Deptrac, the container lint and the OpenAPI drift check:

```bash
export BAANDER_TEST_IMAGE=baander-ci:local
make phpstan
php scripts/check-backend-container.php --image "$BAANDER_TEST_IMAGE" -- vendor/bin/deptrac analyse --no-cache --no-progress
php scripts/check-backend-container.php --image "$BAANDER_TEST_IMAGE" -- php bin/console lint:container --env=test --no-debug
php scripts/check-backend-container.php --image "$BAANDER_TEST_IMAGE" -- php bin/console app:export-openapi-spec --env=test --no-debug --check
```

CI runs PHPStan, Deptrac and the OpenAPI check with a plain `docker run` on the
image it has just built, so each analyses the source copied in at build time. To
point such a container at the current tree instead, bind-mount the changed paths
read-only over the application root, `/var/www/html`, and mount `packages` whenever
you mount `vendor`. The workflow packages under `vendor/baander/`, `vendor/baander/phpstan-rules`,
`vendor/swoole-bundle/swoole-bundle` and `vendor/tsduck/php` are symlinks into
`packages/`. Without that mount they resolve to the image's older package sources,
and class loading against the current `src/` fails with incompatible-declaration
errors. On an SELinux host, a bind mount from a directory that host setup has not
labelled, such as a scratch file outside the worktree, needs the `:z` option;
otherwise the container reports "Permission denied".

## Application publication gates

The application publisher in `.github/workflows/ci.yaml` requires backend quality,
frontend quality, DSP qualification and every Registry qualification job (release
and sanitize builds, containers, threads, fuzzing and static analysis). Frontend
qualification runs the design-token checks, the `ui/shared` and `ui/book-view` checks, the desktop and
embedded player checks, web checks that run the unit tests with coverage,
`yarn test:browser-auth` (Chromium and WebKit), `yarn test:audio-graph` (Chromium,
Firefox and WebKit), `yarn test:store-debug` (Chromium), and `yarn test:audiobooks`,
`yarn test:push` and `yarn test:typography` (Chromium, Firefox and WebKit). The suites of the magazine reader, the books and the book
view need the three browsers for longer, so the `reader-browsers` job has a runner for the
book view and one for each browser of the other two. Forgejo and GitHub both run this workflow; see
[Continuous Integration](../contributing/continuous-integration.md). Checkout steps in the gate
workflows fetch and verify the pull request's head commit, or the event SHA for
other events, so a later branch update cannot replace the source under
qualification, and both forges qualify the same commit.

`PublicationWorkflowTest` checks the actual YAML dependency graph, executes gate shell
commands with failing local tools, and exercises checkouts against a local Git remote
whose branch advances. It rejects unavailable or mismatched event commits. It
evaluates each workflow condition once for GitHub and once for Forgejo, covering the
runner label, registry, cache and baseline store, artifact action, trusted-run
guards and the GitHub-only steps, and it enforces the shared tree's rules. These are
local contracts and shell regressions; they do not certify either forge's live
scheduler. Standalone CLI and base-image publication policies need their own review.

