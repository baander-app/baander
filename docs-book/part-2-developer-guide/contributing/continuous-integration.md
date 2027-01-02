# Continuous Integration

A commit on `master` reaches two forges. A forge is a host for the repository that
runs its CI: the self-hosted Forgejo instance (the `origin` remote) and the public
GitHub repository `baander-app/baander` (the `baander-github` remote). Both forges
run the same workflow files from `.github/workflows`, so a commit pushed to both
passes the same gates on each, and the public repository shows the same verdict
that Forgejo gives.

Each forge supplies its own runner, registry, cache store and coverage-baseline
store. The workflows select them at run time; nothing is edited per forge.

## Workflows

| File | Name | Trigger | Does |
| --- | --- | --- | --- |
| `ci.yaml` | CI | Pushes to `master`, pull requests, `17 3 * * *` (03:17 UTC) and manual dispatch | Backend, frontend, native client, DSP and Registry gates, then builds the production application, worker and operator images, which a push to `master` publishes; see [Full runs](#full-runs) |
| `website.yaml` | Public website | Pushes to `master` and pull requests that touch the website paths | Builds, validates and browser-checks the static website, then keeps the archive |
| `dsp-analysis.yaml` | DSP analysis qualification | Pushes to `master` and pull requests that touch the DSP paths | Builds and qualifies the analysis modules with the pinned Emscripten |
| `registry-nightly.yaml` | Registry nightly qualification | `17 2 * * *` (02:17 UTC) and manual dispatch | Five-voter Registry qualification and parser fuzzing |
| `dependency-advisories.yaml` | Dependency advisories | `41 4 * * *` (04:41 UTC) and manual dispatch | Audits every owned Composer, Yarn and npm lock for security advisories and reports image digest drift, see below |
| `runner.yaml` | Build Runner Image | Pushes to `master` that touch `docker/runner/**`, and dispatch | Publishes `baander-runner` |
| `postgres.yaml` | Build PostgreSQL Image | Pushes to `master` that touch `docker/postgres/**`, and dispatch | Publishes `baander-postgres` (amd64, with a multi-architecture index on GitHub) |
| `nginx.yaml` | Build Nginx Image | Pushes to `master` that touch `docker/nginx/**`, and dispatch | Publishes `baander-nginx` |
| `ffmpeg.yaml` | Build FFmpeg Image | Pushes to `master` that touch `packages/baander-audio-core/**`, `docker/ffmpeg/**` or the capability gate script, and dispatch | Publishes `ffmpeg-baander-static` (amd64, with a multi-architecture index on GitHub) |
| `audio-core.yml` | Audio Core | Pushes to `master` and pull requests that touch `packages/baander-audio-core/**`, and dispatch | GitHub only; tests the codec, see below |
| `android-emulator.yml` | Android emulator | Pushes to `master` and pull requests that touch `ui/android/**`, `ui/design-tokens/**`, `packages/baander-client-core/**` or `packages/baander-audio-core/**`, and dispatch | GitHub only; runs the instrumented tests of the [Android client](../../../ui/android/README.md) on a phone and a TV emulator |
| `prune-caches.yaml` | Prune caches | The end of a run on `master` of a workflow that saves caches | GitHub only; deletes all but the newest entry of each cache, see [Keeping within 10 GB](#keeping-within-10-gb) |
| `android-release.yml` | Android client release | A tag `android-v*` | GitHub only; builds the Android client without the signing key, signs it in a second job and publishes it as a GitHub release, see [Release](../../../ui/android/README.md#release) |

A workflow with path filters lists its own file among them, so editing the
workflow runs it. The README's badges show GitHub's status for CI, Public website,
DSP analysis qualification and Registry nightly qualification. The image workflows
run rarely or only on dispatch, so they have no badge.

### Full runs

Besides pushes and pull requests, CI starts a full run once a day at 03:17 UTC and
whenever it is dispatched by hand. A full run covers every check. Its concurrency
group, `ci-full-<run id>`, is its own, so neither a push nor another full run cancels
it.
Pushes and pull requests keep the group `ci-<ref>`, in which a newer push cancels the
run in progress. A full run publishes no image: in `build-and-push` the registry
login, the revision tag push and the `latest` move run only for a `push` event. A full
run on `master` still saves the caches and the coverage baselines, as a push does.
GitHub starts the schedule only from the default branch.

### Dependency advisories

CI checks dependency manifests and locks without network access, so it cannot learn
that an advisory was published against a package that is already locked. The
Dependency advisories workflow asks once a day. In the runner image it runs
`php scripts/check-php-dependencies.php --advisories-only`, which asks Packagist
about each owned Composer lock through `composer audit --locked`, and then
`php scripts/check-js-dependencies.php --advisories-only`, which asks the npm
registry about each owned Yarn and npm lock through `yarn npm audit` and `npm audit`.

Each command exits `1` when a lock has an advisory and `2` when a lock could not be
audited. A run therefore fails when Packagist or the npm registry is unreachable.
The JavaScript step carries `if: always()`, so it runs after a failed PHP step as
well and an open PHP advisory does not keep a new JavaScript advisory from being
reported.

The last step, `php scripts/check-php-dependencies.php --image-drift`, also carries
`if: always()`. It asks each registry which digest the tag of every pinned image
now names, and exits `1` when a tag has moved past its pin and `2` when a registry
could not be read. A moved tag usually carries a rebuilt base with security fixes:
review the new image, then move the digest in the Dockerfile, the image catalog or
the workflow that pins it. The
[PHP dependency page](../getting-started/php-dependencies.md#repeatable-checks)
describes the build-input check that keeps every image pinned.

Docker Hub limits how many manifests one address may read without an account, and
hosted runners share addresses. When Docker Hub answers `429 Too Many Requests`, the
drift step reads that tag again after 5, 10 and 20 seconds. A tag still refused on the
fourth read is a gap, so the step exits `2`. Any other refusal, such as `401`, `403`
or an unknown manifest, is a gap at once. The whole command runs within one
600-second budget, so the pauses cannot hold the job past its 30-minute timeout.

The Docker Hub login step runs before the drift step when the repository defines the
optional secret `DOCKERHUB_TOKEN` and a `DOCKERHUB_USERNAME`, as a repository variable
or a secret. It signs in as that user with the token, and the drift step then reads
under that account's limit. Without both, the step is skipped and the drift step reads
anonymously. A step condition cannot read secrets, so the job sets `HAS_DOCKERHUB`
from the token and the username, and the login step checks that variable instead.

The job publishes nothing and keeps no artifact; the report is the step
log. The
[PHP](../getting-started/php-dependencies.md#repeatable-checks) and
[JavaScript](contributing.md#javascript-dependency-maintenance) dependency pages
describe the two commands and the policy entry that excepts a JavaScript advisory.

GitHub runs a schedule only from the default branch and offers manual dispatch only
for a workflow that exists there, so both start working once the workflow file is on
`master`.

## One tree on two forges

The shared tree lives in `.github/workflows` because neither forge reads more than
one directory. GitHub reads only `.github/workflows`. Forgejo reads the first
directory that exists among `.forgejo/workflows`, `.gitea/workflows` and
`.github/workflows`, and never merges them. Do not create either of the first two:
Forgejo would then run that directory and ignore every shared workflow.

The Audio Core workflow is the one exception. It needs GitHub's hosted macOS
and Windows runners, so its jobs carry `if: github.server_url == 'https://github.com'`.
On Forgejo the same jobs resolve `runs-on` to `docker-cli` and skip there. Forgejo
evaluates a job's `if:` only after a matching runner picks the job up, so a macOS or
Windows label would leave the skipped job queued.

That workflow tests the codec. The Linux runner builds the package with CMake and runs
every CTest suite with `BAC_REQUIRE_ORACLES` set. The lossless suites compare
against three oracles: the reference `flac` 1.4.3, FFmpeg and the FLAC decoder
testbench. With the variable set, a suite fails when its oracle is missing; without
it the suite skips that comparison, prints a line that begins with `SKIP:` and
passes. The job also fails when the test log holds such a line. Two scripts under
`packages/baander-audio-core/tests` provide the oracles: `flac-reference.sh` builds `flac`
at its pinned commit, and `flac-testbench.sh` fetches the testbench at its pinned
commit and checks it against the committed manifest. Each sits behind an
`actions/cache` entry keyed on its pin, so a run builds or fetches only after a pin
has moved, and the scripts leave a restored copy alone once they have checked it.
The runner's `flac` package is not used.

The two macOS runners build the kernel suite `test_dsp` and the lossless suites
`test_flac_format`, `test_flac_dsp`, `test_flac_encoder` and `test_flac_decoder`
for their own architecture and run them. The AAC transforms and the lossless mode
pick their kernels for the processor they run on, so the arm64 runner is the only
place where the NEON kernels execute: `test_dsp` compares those of the AAC table, the
encoder's noise sum among them, with the scalar ones, and `test_flac_dsp` those of
the lossless mode. `BAC_REQUIRE_KERNELS`
names the kernel levels a runner has to exercise (`neon` on arm64, `sse2,avx2` on
Linux, `sse2` on the Intel Mac): `test_flac_dsp` fails when a named level did not
run or installed no kernel of its own. The step then checks the suite output for the
line that says the level ran and how many of its kernels were compared with the
scalar ones: on macOS in both suites, on Linux in `test_flac_dsp`. The CTest suites
are POSIX programs, so the Windows runner builds the library with Visual C++ and runs
none of them.

### Forge detection

Every per-forge value switches on one expression:

```yaml
github.server_url == 'https://github.com'
```

When it is true, the job takes GitHub's value; otherwise it takes Forgejo's. Shell
steps make the same test on `$GITHUB_SERVER_URL`.
Forgejo fills the `github.*` context with the same names as its own `forgejo.*`
context, so the workflows read `github.*` on both forges. `github.server_url` also
exists in the context from which Forgejo resolves job-level keys such as `runs-on`
when it creates a run, which is why the runner label can depend on it.
`github.forgejo_server_version` is missing from that context, so the workflows do
not use it.

The runner label never depends on a repository variable. A missing variable would
otherwise produce a label that no runner serves, and the job would wait in the queue
indefinitely. A fork pull request, which may not receive variables, therefore still
resolves its runner label. Every job resolves it with the same expression:

```yaml
runs-on: ${{ github.server_url == 'https://github.com' && 'ubuntu-latest' || (github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name != github.repository) && 'fork-pull-request' || 'docker-cli' }}
```

On Forgejo a pull request from a fork resolves to `fork-pull-request`, and every
other run to `docker-cli`; the
[next section](#trusted-runs-and-fork-pull-requests) explains why. The routing has to
sit in `runs-on`: Forgejo evaluates a job's `if:` only after a runner has taken the
job.

### What differs per forge

| Concern | Forgejo | GitHub |
| --- | --- | --- |
| Runner label | `docker-cli` (self-hosted); `fork-pull-request`, which no runner serves, for a pull request from a fork | `ubuntu-latest` (hosted); `ubuntu-24.04` for the registry thread job, whose ThreadSanitizer cannot disable address randomization on the 26.04 runner |
| Job container | `<REGISTRY_URL>/<REGISTRY_OWNER>/baander-runner:<commit>` | `ghcr.io/baander-app/baander-runner:<commit>` |
| Registry and image owner | The `REGISTRY_URL` and `REGISTRY_OWNER` variables | `ghcr.io` and `baander-app` |
| Registry login | The `REGISTRY_TOKEN` secret | The workflow token (`github.token`) |
| Checkout credentials | `Authorization: token <workflow token>` | Basic authentication as `x-access-token` with the workflow token |
| Caches and coverage baselines | Forgejo generic packages through `scripts/ci-package-store.php` | `actions/cache` |
| Artifacts | `.github/actions/forgejo-upload-artifact` and `.github/actions/forgejo-download-artifact` | `actions/upload-artifact` v7.0.2 and `actions/download-artifact` v8.0.2 |
| Host disk cleanup | None | Before the CI image build, every CI check job, the application build, the static FFmpeg build and the build of a missing media prefix |
| Drill images from Docker Hub | Pulled from Docker Hub | Pulled from their GHCR copies, which the `build` job makes (see [Drill images from Docker Hub](#drill-images-from-docker-hub)) |

Registry login passes `secrets.REGISTRY_TOKEN || github.token` as the password, with
`github.actor` as the user. Job timeouts are the same on both forges.

The CI image build, the CI check jobs and the production build in `ci.yaml` and
the static FFmpeg build in `ffmpeg.yaml` need the disk that a
hosted runner's preinstalled toolchains occupy. On GitHub they first run a
short-lived `Free host disk on GitHub` container through the mounted Docker socket. It bind-mounts the host's
preinstalled .NET, Android, GHC and hosted-toolcache directories and reports the
host's free space. A plain `run:` step would only reach the job container. The step is
GitHub-only, because on the self-hosted Forgejo host it would delete real directories.

In `ci.yaml` the container deletes those directories' contents only when the host has
less than 40 GiB available, and then reports the free space again. The deletion is a
`find -delete` over the toolchain trees. In GitHub run 49063154645 it took between
1.4 and 3.4 minutes per job, and afterwards `quality-gate`'s 145 GB runner disk had
110 GB available. A job on a runner with 40 GiB or more available skips that time.
If `df` prints no number, the container deletes as before. The static FFmpeg build
in `ffmpeg.yaml` and the build of a missing [media prefix](#the-media-prefix-of-the-qt-client)
delete unconditionally.

### Checkout

Every job in the shared workflows checks out with a shell script instead of
`actions/checkout`; only the GitHub-only Audio Core workflow uses the action.
The script first marks the workspace as a safe directory in the container's global
Git configuration, as `actions/checkout` does. On GitHub the job container runs as
root while the hosted runner's user owns the workspace, and Git refuses a repository
owned by another user. Gate jobs fetch `github.event.pull_request.head.sha || github.sha`, check it out detached and
fail unless `HEAD` is that commit. On a GitHub pull request `github.sha` is a
temporary merge commit, while Forgejo's is the head commit; fetching the head commit
on both makes both forges qualify the same code. A branch that advances during the
run cannot replace the commit under qualification. The image workflows fetch
`github.ref` instead.

### Rules for editing workflows

`PublicationWorkflowTest` parses the shared tree and evaluates each condition once
for GitHub and once for Forgejo. It enforces the following rules, except two checks
that you make by hand: the `data.forgejo.org` listing in the second rule, and that a
concurrency group is keyed per workflow and ref (the test checks only that a group
exists):

- Use `github.*` only. `forgejo.*` and `github.forgejo_server_version` do not exist
  on GitHub.
- Write every `uses:` in short form and pin it to a commit SHA. GitHub rejects
  full-URL `uses:` at job setup. Forgejo resolves short-form actions through
  `data.forgejo.org`, which mirrors the upstream SHAs; before pinning a new SHA,
  check that `git ls-remote https://data.forgejo.org/actions/<name>` lists it.
- Put a Forgejo-only action in a composite action under `.github/actions/forgejo-*`
  and call it only from a Forgejo-guarded step, so GitHub never resolves it.
- Give a step that differs by forge a twin, named `… on GitHub` and `… on Forgejo`,
  each guarded by the forge expression. The test checks the artifact, cache and
  baseline twins.
- Make `runs-on` resolve to a hosted label on GitHub and to `docker-cli` on Forgejo,
  except a Forgejo pull request from a fork, which resolves to `fork-pull-request`.
  Copy the expression under [Forge detection](#forge-detection).
- Pin every job container by digest, or name the runner image by the commit tag the
  other jobs use. A mutable tag such as `latest` or `cli` can change what a job runs
  between two runs of the same commit.
- Run `git config --global --add safe.directory "$PWD"` before a checkout script
  initialises the workspace.
- Give a step that sources `emsdk_env.sh` `shell: bash`. GitHub runs steps in a job
  container under `sh` by default, where the script cannot find its own directory
  and `emcc` never reaches `PATH`.
- Set `HOME: /root` on a container job that installs Playwright browsers. GitHub
  mounts a home directory owned by the runner's user into the root container, and
  Firefox refuses to start there.
- Set `HOME: /root` as well on a container job that caches a folder under `~`. Gradle and
  other Java programs write to root's own home directory whatever `HOME` says, and the
  cache action then finds nothing to save.
- Make `timeout-minutes` resolve to a number of minutes on both forges. Both forges
  use the same timeouts; give a job a per-forge expression only after a GitHub run
  shows that it needs more time.
- Declare `concurrency` per workflow and ref, cancelling in progress only for
  `pull_request`. Forgejo cancels superseded runs by default and GitHub does not;
  with this setting neither forge cancels a `master` run once it has started.
  GitHub still holds one pending run per group, so a newer `master` push cancels
  an older `master` run that has not started yet. The newest `master` commit
  publishes; a commit whose run was cancelled before it started gets no image.
  `ci.yaml` instead cancels its run in progress on a newer push to the same ref, and
  gives each [full run](#full-runs) a group of its own.
- Keep top-level `permissions` read-only. Only jobs that publish an image or save to
  the Forgejo package store request `packages: write`, because Forgejo may limit its
  workflow token to the job's `permissions`. Only commenting jobs request
  `pull-requests: write`, and only `prune-caches.yaml` requests `actions: write`.
- Name a large cache after its contents, save it only when the restored entry was no
  exact match, and add its name to `prune-caches.yaml`; see
  [Keeping within 10 GB](#keeping-within-10-gb).
- Guard every write step with the trusted-run condition below.
- Mount host paths only in GitHub-guarded steps.

## Trusted runs and fork pull requests

On GitHub, pull requests from forks run every gate on hosted runners. On Forgejo
they run no job, because the `docker-cli` runner holds the Docker socket, which
gives a job control of the host. Every job of a fork pull request resolves its label to
`fork-pull-request`, no runner serves that label, and the jobs wait in the queue,
so the pull request shows no passing gate. To qualify a fork's commits on Forgejo,
review them and push them to a branch of this repository; the pull request from
that branch runs every gate.

For a `pull_request` event both forges take the workflow files from the pull
request's own commit, so a fork that edits `.github/workflows` can name
`docker-cli` itself. The label routing covers forks that leave the workflow tree
alone. Forgejo can hold a fork's workflow runs until a maintainer approves them;
approve none.

Fork runs receive no secrets and, on GitHub, a read-only workflow token, so every
step that writes, publishes or comments carries the trusted-run condition:

```yaml
github.event_name != 'pull_request' || github.event.pull_request.head.repo.full_name == github.repository
```

The run is trusted when it is not a pull request, or when the pull request's head
branch lives in this repository. The condition guards registry login, cache and
baseline saves, the pull-request baseline restore, coverage comments, the drill
image copy and the application image push. The image workflows never run for pull
requests. In a fork
pull request those steps are skipped without failing the run, so the verdict comes
from the gates alone and no coverage comment appears.

A fork pull request on GitHub therefore pulls the runner, PostgreSQL and FFmpeg
images without logging in. Those three packages must be public: the runner image
for its jobs to start, the other two for the CI check jobs and the image builds.
The fork's check jobs also read the drill image copies without a login, so they
select only the copies that are public and pull the rest from Docker Hub.

## Caches and coverage baselines

For the data below, only runs on `master` save, whether a push or a
[full run](#full-runs) started them, and pull requests restore what `master` saved.
Each forge keeps its own copy:

| Data | Workflow | Forgejo package and file | GitHub cache key |
| --- | --- | --- | --- |
| BuildKit cache for the CI image | `ci.yaml` | `buildkit-cache-backend`, `buildkit-cache.tar.zst` | `buildkit-cache-backend-<hash>` |
| Yarn cache | `ci.yaml` | `yarn-cache-frontend`, `yarn-cache.tar.zst` | `yarn-cache-frontend-<hash>` |
| FFmpeg and libmpv prefix of the Linux Qt client | `ci.yaml`, `ffmpeg.yaml` | `qt-media-ffmpeg`, `qt-media-ffmpeg.tar.zst`, which only `ffmpeg.yaml` saves | `qt-media-ffmpeg-<hash>` |
| Backend coverage baseline | `ci.yaml` | `coverage-backend`, `metrics.json` | `coverage-backend-<sha>` |
| Frontend coverage baseline | `ci.yaml` | `coverage-frontend`, `metrics.json` | `coverage-frontend-<sha>` |

On GitHub `<hash>` covers what the entry is built from, so a push that changes none of
it finds an exact match and saves nothing:

- **The BuildKit cache** hashes the files that the `Dockerfile` copies before the
  application's source, and the image catalog, which names the FFmpeg image. Every layer
  from the source on is built anew for each commit, whichever entry was restored. In run
  53293559248 those layers took 34 seconds, and all other layers came from the cache.
- **The Yarn cache** hashes the four `yarn.lock` files whose packages the web jobs install.
- **The media prefix** hashes the sources of the `qt-media-dist` stage.

A restore asks for that exact key with the key prefix (`buildkit-cache-backend-` and so
on) as its fallback, so after a change it starts from the newest entry. The media prefix
has no fallback, because a prefix of other sources is the wrong one. The coverage
baselines hold a few hundred bytes each and end in the commit. A pull request has no
entry for its own commit, so it receives the newest baseline that `master` saved. An
evicted baseline makes the coverage comment show `—` in the baseline column, the same
result as a repository whose `master` has not stored one yet.

On Forgejo `scripts/ci-package-store.php` keeps each archive or baseline as one file
in version `latest` of a generic package owned by the repository's owner. The job
passes its workflow token as `FORGEJO_TOKEN`. A missing or unreadable package
restores an empty directory or fetches nothing, so a cold cache never fails a job.
A save replaces the previous file and fails the step when the upload fails; the
backend baseline store is allowed to fail without failing the job. Jobs that call
the script first install the standalone tooling with
`composer --working-dir=scripts install --no-dev --no-interaction --no-scripts --no-plugins`.

The coverage comment posts to `$GITHUB_API_URL/repos/$GITHUB_REPOSITORY/issues/<number>/comments`,
which both forges serve.

The CI image build reads the restored BuildKit layer cache from `/tmp/buildkit-cache`
and exports a new one to `/tmp/buildkit-cache-new`, which then replaces the restored
directory. The local cache exporter does not remove old blobs from its destination,
so exporting over the restored cache would grow it on every save; with the swap,
each save holds only what the latest build used. On `master` the `build` job saves
the cache right after the swap, before any check runs, when the run's commit is still
the head of `master` (see [Publication](#publication)). A failed build saves nothing;
a check that fails later cannot prevent the save, so later runs restore this build's
layers even when this run fails. The build uses a named `docker-container`
builder on the job's own daemon so it can export that cache; the default `docker`
driver may refuse `--cache-to type=local`. The builder's BuildKit image is pinned by
version and digest.

An exact match on GitHub already holds every layer that the next run can use, so that
build exports no cache, and the restored directory stays. Forgejo's store cannot tell
whether its one file matches, so a run there exports and saves each time.

`registry-backup-quality` builds the API, voter, backup and contract images from nothing
in every run on GitHub, where each job gets a fresh runner and Docker daemon. A cache of
them would take 3.6 GB. Forgejo's runners keep their Docker daemons between runs.

`qt-client-quality` compiles the Qt client through ccache. On GitHub it restores the
newest cache `master` saved under `qt-compiler-cache-`, and a run on `master` saves its
own under `qt-compiler-cache-<sha>` between the build and the tests, so a failing test
does not prevent the save. Before that the build drops the entries it did not use.
The name ends in the commit because no hash of files covers what the build reads: the
packages of the rolling distribution change without a commit.
Forgejo restores and saves no compiler cache.

### The media prefix of the Qt client

The Qt client links an FFmpeg and a libmpv that `docker/ffmpeg/Dockerfile` builds in its
`qt-media-dist` stage. GitHub may evict the finished prefix at any time, so the job
`qt-media-prefix` puts it in place before `qt-client-quality` starts. Its steps are in the
composite action `.github/actions/qt-media-prefix`, which `ffmpeg.yaml` and the Linux job
of `qt-packages.yaml` use as well:

1. Restore the prefix. On Forgejo the job has fetched the package before this step.
2. When it is missing, build the stage. On a hosted runner that takes 52 to 82 minutes:
   the steps it needs took this long in `ffmpeg.yaml`'s runs of 28, 29 and 31 December
   2026.
3. On GitHub, save a prefix that was built on `master`.

A release skips the first and the third step: what it offers comes from its own sources.

The job then hands the prefix on as the artifact `qt-media-prefix`, so an eviction between
the two jobs does no harm either. A pull request that changes the FFmpeg sources builds
its own prefix and saves nothing.

A push to `master` that changes those sources starts two builds of the prefix, one in
`ci.yaml` and one in `ffmpeg.yaml`; the first to finish saves it. Both are needed: a newer
push cancels the run of `ci.yaml`, and no push cancels `ffmpeg.yaml`.

### Keeping within 10 GB

GitHub keeps 10 GB of caches for the whole repository. Above that it evicts the entries
that were used longest ago, and an entry that no run used for seven days goes as well.
An entry never changes, so each save under a new key leaves the older one in place.

`prune-caches.yaml` therefore runs when a workflow that saves caches has ended on
`master`. Cancelled runs count, because they may have saved before they were cancelled.
For each name in its `CACHE_NAMES` it keeps the newest entry of `master` and deletes the
others. Entries of pull requests and other branches stay until GitHub evicts them.
Deleting caches needs the permission `actions: write`, which GitHub grants to a whole job.
This job alone has it, and it checks out nothing and runs no action.

Sizes from runs between 29 December 2026 and 2 January 2027:

| Name | Saved by | One entry |
| --- | --- | --- |
| `buildkit-cache-backend-` | `ci.yaml` | 1.48 GB |
| `gradle-checks-` | `ci.yaml` | about 0.6 GB (estimated) |
| `msys2-pkgs-` | The MSYS2 action in `qt-media-cross.yaml` | 0.42 GB |
| `install-qt-action-` | The Qt action in `qt-media-cross.yaml` | 0.39 GB |
| `yarn-cache-frontend-` | `ci.yaml` | 0.34 GB |
| `gradle-emulator-` | `android-emulator.yml` | 0.24 GB |
| `bac-flac-testbench-` | `audio-core.yml` | 0.20 GB |
| `qt-compiler-cache-` | `ci.yaml` | 0.13 GB |
| `qt-media-ffmpeg-` | `ci.yaml`, `ffmpeg.yaml` | 0.06 GB |
| `qt-windows-compiler-cache-` | `qt-packages.yaml` | 0.12 GB |
| `qt-macos-arm64-compiler-cache-` | `qt-packages.yaml` | 0.12 GB |
| `qt-macos-x86_64-compiler-cache-` | `qt-packages.yaml` | about 0.12 GB (estimated) |
| `qt-media-windows-x86_64-` | `qt-packages.yaml` | 0.03 GB |
| `qt-media-macos-arm64-`, `qt-media-macos-x86_64-` | `qt-packages.yaml` | 0.02 GB each |
| `bac-flac-reference-` | `audio-core.yml` | 0.003 GB |
| `coverage-backend-`, `coverage-frontend-` | `ci.yaml` | Under 1 KB |
| **Total** | | **About 4.3 GB** |

After a change of the `Dockerfile`, the old and the new BuildKit entry lie beside each
other until the clean-up, which makes 5.8 GB. If every entry had a second copy at the same
time, it would be 8.6 GB.

Two rules keep the clean-up correct, and `PublicationWorkflowTest` checks both. Every name
that a workflow saves is in `CACHE_NAMES`, those of third-party actions included. No name
begins with another one, because GitHub looks entries up by the beginning of their key: a
restore or the clean-up under the shorter name would also take the longer one's entries.

### Logs of the image builds

The image builds of the `build` and `production-image` jobs write their BuildKit logs to
`var/test-runs/image-builds/` through `build-application.php --log`, and each job uploads
that directory whether the build passes or fails. When a build fails, `build-application.php`
prints the last 100 lines of its log before its error message; those lines hold
BuildKit's summary of the failed step. Without `--log`, the tool keeps the log only
after a failure, in a temporary directory that the error message names.

## The check jobs

After the `build` job, the checks of the CI and worker images run in parallel jobs.
Each needs only `build`, so a failing job stops no other. `quality-gate` also needs
the backend shards; it runs whatever their result and fails unless every shard
passed:

| Job | Checks |
| --- | --- |
| `backend-runtime` | Backend stack isolation, Messenger without Swoole |
| `backend-shard` | The backend suite with coverage, as six shards of its lanes |
| `quality-gate` | The shard merge, the coverage metrics, the baseline and the pull-request comment |
| `static-checks` | Xdebug runtime contract, Composer platform requirements, PHPStan, OpenAPI drift, Deptrac, imports, Docker Compose availability, dependency checks |
| `tooling-regressions` | The PHP tooling suite and its static checks in the CI image |
| `tooling-runner-image` | The tooling suite in the runner's tooling image (Python-free workflow contracts) |
| `development-safety` | Development instance safety and source admission |
| `browser-playback` | The full-stack browser playback checks |
| `worker-chromium` | The worker inventory, the production worker lifecycle, and the Chromium worker drills |
| `worker-firefox` | The Firefox worker drill |
| `worker-runtime-drills` | Container startup, transport redelivery, worker command and operator lifecycles, dependency outages |
| `web-runtime-drills` | Outbox replay, producer rollback, web server mail and streaming, security boundaries, WebSocket proxy logging, drain on stop |

Every check job starts with the same steps: checkout, the standalone tooling, the
registry login, the database and fixture image pulls, the movie player build and the
image receive below. `quality-gate` runs no fixture or browser and leaves out the
fixture pulls and the movie player build. Each check job keeps its evidence
(`var/test-runs/` and `var/test-isolation/`) as `<job>-<run-id>-<attempt>`, a shard
as `backend-shard-<shard>-<run-id>-<attempt>` without its coverage data, and the
merge as `backend-verification`. The [backend runner guide](../testing/backend-runners.md)
describes the shards and the merge.

## Publication

The `production-image` job has no `needs`, so it runs while the checks do. It builds
the web frontend and the amd64 production, worker and operator images cold, without
importing the BuildKit cache: code that runs in a check job cannot reach the published
image through a shared cache. The images carry `baander-ci:<run-id>-<attempt>` tags
with the `-production`, `-worker-production` and `-operator` suffixes. The job collects
and verifies the packaged inventory from the production tag, records each image's ID,
then uploads all three images for one day, on GitHub as `production-image.tar.zst` and
on Forgejo as `production-image`, the way `build` hands on the CI images. Its outputs
carry each tag and ID.

`production-image-arm64` builds the same three images natively on GitHub's arm64
runner, building the frontend in a Node container and calling Docker with the tooling's
build arguments. Its steps are skipped on Forgejo, whose registry keeps the amd64
images only. It uploads `production-images-arm64.tar.zst` for one day and records the
tags and the archive's SHA-256 as outputs. An image ID would not do: it depends on the
image store of the runner's Docker, and the arm64 and amd64 runners may differ there.

`build-and-push` needs every check job, the frontend, DSP and registry jobs,
`production-image` and `production-image-arm64`. It receives both image sets the same
way a check job receives the CI images and builds nothing. It uses an amd64 image already
on its daemon only when that image has the recorded ID, and its confirmation step fails
the job unless each of them has that ID. It loads the arm64 archive only when the archive
has the recorded SHA-256. So no other image that carries a tag can be published. On GitHub a push to `master` pushes each verified amd64 and arm64
image under staging tags, combines them into a multi-architecture index with
`docker buildx imagetools create`, pushes the revision tags, then moves `latest` the
same way. On Forgejo it pushes the amd64 revision tags directly and moves `latest`;
the registry there holds no arm64 images. In every run on `master`, full runs
included, it stores the backend coverage baseline from the metrics that `quality-gate`
handed on as `backend-coverage-metrics`. A commit therefore becomes the baseline only
when every job passed.

These `master` writes can roll state back when an older run is re-run: the BuildKit
cache, the two coverage baselines, the web job's Yarn cache and `latest`. Before them,
the step `Check that this run's commit is the head of master` of their job asks the forge
for the head of `master` with `git ls-remote`. When a newer commit is there, it prints a
notice and the job skips them. The revision tag names one commit, so it is pushed either
way.
On Forgejo the job then removes the registry tags it gave the image on its daemon;
the registry keeps them.

## The image handoff

The `build` job of `ci.yaml` builds the CI and worker images once, and the jobs that
test them receive them as an artifact:

1. `build` pulls `baander-postgres:latest`, resolves it to its digest and publishes
   that reference as the job output `postgres-image`. Every consumer tests against
   this digest, so a `:latest` that moves during the run or before a re-run cannot
   split one run across two database images.
2. `build` writes both images with `docker save | zstd` into one archive and uploads
   it for one day: on GitHub as the unzipped file `ci-images.tar.zst`
   (`archive: false`), on Forgejo as `ci-images` through the composite, stored
   without zip compression. Both uploads set `overwrite`, because "re-run all jobs"
   uploads into the same run again. The job output `image` carries the tag.
3. A consumer first looks for the images on its own daemon. A Forgejo job that runs
   on the daemon `build` used finds them there and downloads nothing. Otherwise it
   downloads the archive and streams it through `zstd -d | docker load`.
4. The `Confirm the CI images` step inspects both images. Every later check depends
   on it, including the checks that run after an earlier check failed, so a missing
   image stops the job instead of failing each check separately. When the download
   fails, because the archive expired or a re-run of single jobs may not see it, the
   job says to re-run all jobs.

The tag `baander-ci:<run-id>-<attempt>` names the attempt that built the images, so
an attempt never finds an earlier attempt's images under its own tag. A job re-run
on its own reads the tag from the `build` output of the attempt whose archive it
loads. The builder name carries the attempt and the job, so one job's removal never
takes another job's builder on a shared daemon.

On Forgejo the images stay on the daemons that built or loaded them. The final
`cleanup` job runs after every consumer and after publication, whatever their
result, and removes on its own daemon every `baander-ci` and `baander-tooling`
image whose tag starts with the run id, from every attempt. On a layout with several daemons it cannot reach the others, so every Forgejo
job that handles these images first removes, on its own daemon, the `baander-ci` and
`baander-tooling` images built more than a day ago. No CI run lasts that long, and the
repository names select no other image. GitHub discards its runners, so neither step
runs there.

## Artifacts

Both forges keep the same artifacts. Evidence stays for 14 days:

| Artifact | Workflow | Kept |
| --- | --- | --- |
| `ci-images.tar.zst` (GitHub), `ci-images` (Forgejo) | `ci.yaml` | One day; the CI and worker images for the jobs of the run |
| `image-builds-<run-id>-<attempt>` | `ci.yaml` | Always; the BuildKit logs of the CI and worker image builds |
| `production-image-builds-<run-id>-<attempt>` | `ci.yaml` | Always; the BuildKit logs of the production, worker and operator image builds |
| `qt-media-prefix` | `ci.yaml` | One day; the FFmpeg and libmpv prefix for `qt-client-quality` |
| `backend-shard-input-<shard>` | `ci.yaml` | One day; a passing shard's `timing.json` and `run/` files for the merge |
| `backend-verification` | `ci.yaml` | Always; the shard merge's artifact directory without coverage data, and `coverage/` |
| `<job>-<run-id>-<attempt>` | `ci.yaml` | Always; each other check job's `var/test-runs/` and `var/test-isolation/` |
| `registry-packaged-inventory` | `ci.yaml` | Always; the container contract job's image inventories; fails when they are missing |
| `registry-backup-inventory` | `ci.yaml` | Always; the encrypted backup job's image inventories; fails when they are missing |
| `production-image.tar.zst` (GitHub), `production-image` (Forgejo) | `ci.yaml` | One day; the production, worker and operator amd64 images for `build-and-push` |
| `production-images-arm64.tar.zst` | `ci.yaml`, GitHub only | One day; the production, worker and operator arm64 images for `build-and-push` |
| `backend-coverage-metrics` | `ci.yaml` | One day, on `master`; the backend coverage metrics for the baseline store |
| `application-packaged-inventory-production` | `ci.yaml` | Always |
| `application-publication-production-<run-id>-<attempt>` | `ci.yaml` | Always; the registry receipts of a `master` push |
| `public-website-<sha>` | `website.yaml` | After a successful build; the archive and its SHA-256 sum |
| `registry-nightly-<run-id>-<attempt>` | `registry-nightly.yaml` | Always; the nightly evidence directory |

GitHub uploads with `actions/upload-artifact` and downloads with
`actions/download-artifact`. Forgejo uploads through the
`.github/actions/forgejo-upload-artifact` composite action and downloads through
`.github/actions/forgejo-download-artifact`, which wrap Forgejo's forks of the two
actions. The forks exist because upstream releases from v4 on refuse any server other
than github.com.

## Images and their visibility

| Image | Workflow | Forgejo | GitHub |
| --- | --- | --- | --- |
| `baander-runner` | `runner.yaml` | Private registry | Public on GHCR |
| `baander-postgres` | `postgres.yaml` | Private registry | Public on GHCR |
| `baander-nginx` | `nginx.yaml` | Private registry | Public on GHCR |
| `ffmpeg-baander-static` | `ffmpeg.yaml` | Private registry | Public on GHCR |
| `baander` | `ci.yaml`, `build-and-push` job | Private registry | Public on GHCR |
| `baander-worker`, `baander-operator` | `ci.yaml`, `build-and-push` job | Private registry | Public on GHCR after the owner makes each package public |
| `mirror-docker`, `mirror-redis-redis-stack-server`, `mirror-axllent-mailpit`, `mirror-nginx`, `mirror-php` | `ci.yaml`, `build` job | Not used | Public on GHCR |

Each push tags the published image `latest` and with the commit SHA. On GitHub the
command and database images can carry an amd64 and an arm64 platform under one index;
Forgejo publishes amd64 images. On GitHub the images are `ghcr.io/baander-app/<name>`.
The `mirror-*` packages are not tagged that way: each is a copy of a Docker Hub image
and carries its source's tag (see [Drill images from Docker Hub](#drill-images-from-docker-hub)).

Every job names `baander-runner` by the commit tag of one runner build, never by
`latest`, and `PublicationWorkflowTest` refuses a second tag or a mutable one. A
change under `docker/runner/` therefore lands in two steps. Push the change on its
own; `runner.yaml` publishes the image tagged with that push's commit on each forge,
while the gate jobs of that push still run on the previous image. Once both forges
have published the image for the same commit, replace the tag in every workflow in
one commit.

The application image copies `ffmpeg` and `ffprobe` from `ffmpeg-baander-static`
through the `ffmpeg` role of the tooling image catalog
(`packages/baander-configuration/resources/tooling-defaults.json`), passed to the build as
`FFMPEG_IMAGE`. The role names the GHCR image by digest, so a new FFmpeg build reaches
the application image only when that digest is updated. On Forgejo, `ci.yaml` sets
`BAANDER_FFMPEG_IMAGE` to the copy in the Forgejo registry, which `ffmpeg.yaml`
publishes there, by the commit tag of the build the digest names. Move the tag
together with the digest. A developer host sets the same variable to a local build. The
FFmpeg image carries Bånder Audio Core from `packages/baander-audio-core`, fdk-aac and FFmpeg's built-in
AAC codec, libvmaf with its built-in models and libplacebo, and enables VAAPI, NVENC
and QSV explicitly. Beside the binaries it carries the Vulkan loader, Mesa's Vulkan
drivers and two Dolby Vision clips, profile 5 and profile 8.1, which the builder makes
with dovi_tool from one generated PQ BT.2020 picture. The image proves itself at
build time. A smoke encodes and decodes with Bånder Audio Core and scores a test
pattern with each VMAF model the capability list names. On lavapipe, Mesa's CPU
Vulkan driver, it tone-maps the picture to BT.709 with libplacebo and reshapes the
profile 5 clip, which must match the picture above 40 dB PSNR.
`scripts/ffmpeg-capability-gate.sh` checks that the binary lists every accelerator,
hardware encoder, AAC implementation, filter and container the application can select,
that each listed VMAF model scores, that each listed encoder writes 10-bit video and
offers each listed option, that each listed Vulkan device opens, and that its shared
objects resolve. The same gate runs
on the pinned image when the application image is built, so an entry the pinned
image lacks lands in the same commit as the digest of a build that has it.

A cold FFmpeg build takes about an hour and a half on GitHub, and every push to
`master` that changes one of the workflow's paths starts one. When such a change
needs no new image, push that commit alone with `[skip ci]` in its message. GitHub
starts no workflow for that push, CI included, and Forgejo's default configuration
does the same. Push the commits that follow, such as a digest update in
`tooling-defaults.json`, separately. The path filter covers every commit in a
push, so a follow-up pushed together with the FFmpeg change would start the build.

Every image is public on GHCR. GHCR creates each new package as private, so an
operator makes a package public by hand in its package settings after its first
push. A public image is not a qualified release: the [application release
acceptance](../../../ROADMAP.md#application-release-acceptance) still lists the
notice, provenance and embedded-dependency gaps to close before a release image is
qualified.

The runner workflow builds inside the public `docker:cli` image, pinned by digest. Every other job
runs inside `baander-runner`, except the GitHub-only Audio Core jobs, which
run directly on the hosted runners. The CI image build resolves `baander-postgres`,
and the CI and production image builds copy from `ffmpeg-baander-static`, so all
three images must exist in a forge's registry before that forge's first CI run.

`production-image` and `build-and-push` run on pull requests too: the production
image is built and its packaged inventory verified, but only `master` pushes it.

### Drill images from Docker Hub

The drills pull five Docker Hub images: the `operatorHelper`, `fixtureRedis` and
`mailpit` roles of the tooling image catalog, and the two base images of
`docker/nginx/Dockerfile.test`, which the WebSocket proxy drill builds. Hosted runners
share addresses, so anonymous pulls of these images on GitHub meet Docker Hub's rate
limit. On GitHub, CI therefore pulls them from copies on GHCR, by the same digests.
`scripts/ci-image-mirror.php`, a thin command over
`Baander\DevCi\Images\DrillImageMirror`, makes the copies and selects them:

| Operation | Where | Effect |
| --- | --- | --- |
| `copy` | `build`, step "Mirror the drills' Docker Hub images" | Copies each image that has no copy at its digest with `docker buildx imagetools create`, then reads the copy's digest back through its tag |
| `select` | Every CI check job except `quality-gate`, step "Select mirrored drill images" | Writes to `$GITHUB_ENV` the role's override variable for each copy that holds its source's digest, and a build context for each of the proxy drill's bases: `BAANDER_CI_PROXY_PHP_CONTEXT` for the `php` stage and `BAANDER_CI_PROXY_BASE_CONTEXT` for the final `proxy` stage |

A copy keeps its source's tag and digest under a flat name:
`ghcr.io/baander-app/mirror-<source path, slashes as dashes>:<tag>@<digest>`, such as
`mirror-redis-redis-stack-server:edge@sha256:4225f5c0…` for
`redis/redis-stack-server:edge@sha256:4225f5c0…`. Only a copy at the source's digest
holds the content the catalog pins, so the copy step reads each new copy's digest back
through its tag and compares the two; a copy that holds another digest is reported and
never selected. The proxy drill passes both proxy variables to `docker build` as
`--build-context` options. Each is keyed by its base's whole image reference in `FROM`,
digest included, because BuildKit replaces a `FROM` only with a context keyed that way.
`DrillImageMirror` assigns each variable to a named stage of the Dockerfile, so a new
external base fails its tests until the base has a variable of its own, which the
drill's step must then pass.

The copy step runs only in a trusted run on GitHub whose repository defines the
`DOCKERHUB_TOKEN` secret and `DOCKERHUB_USERNAME` as a variable or secret. A step
condition cannot read secrets, so the job sets `HAS_DOCKERHUB` as the dependency
advisories job does. The step copies the job's Docker configuration, which holds the
GHCR login, into a temporary directory and logs in to Docker Hub there. It removes the
directory when it ends, so no later step of `build` can read the token. Every check job
needs `build`, so a trusted pull request that moves a catalog digest copies the new
image before any drill pulls it.

A refused login, a failed copy, a copy that holds another digest, or a copy that a job
cannot read leaves the image on Docker Hub without failing the job; the step prints a
GitHub warning with the reason. A call that runs out of time counts as failed: the Docker
Hub login has 60 seconds, and each registry call of `ci-image-mirror.php`, the copy
included, has the tooling configuration's `process` budget of 120 seconds. Forgejo skips
both steps and keeps pulling from Docker Hub. The catalog in
`packages/baander-configuration/resources/tooling-defaults.json` keeps the Docker Hub
references, so local runs need no GHCR login and the
[image digest drift](#dependency-advisories) check keeps comparing the upstream tags.

## Staged rollout

GitHub runs `workflow_dispatch` only for workflows on the default branch, and every
GitHub gate job runs inside the GHCR runner image. GitHub therefore comes up in two
stages: the image workflows reach `master` first and publish the runner,
PostgreSQL and FFmpeg images, which an operator makes public; then the gate
workflows follow, and their first runs find those images. The GitHub runbook below lists the steps.

Forgejo's registry already holds every image, so Forgejo needs no staging.

## Operator runbook

### Forgejo

- Confirm the repository variables `REGISTRY_URL` (the registry host) and
  `REGISTRY_OWNER` (the image owner), and the secret `REGISTRY_TOKEN` (a token that
  can push to that registry). The shared workflows read the same variables and
  secrets as the earlier Forgejo-only workflows, so none needs removing.
- `BAANDER_TEST_DOCKER_SOCKET_PATH` is optional. The CI check jobs default it to
  `/var/run/docker.sock`; set it for a runner whose daemon socket lives elsewhere.
- The secret `DOCKERHUB_TOKEN` and the variable or secret `DOCKERHUB_USERNAME` are
  optional. With them, the image-drift check reads Docker Hub under that account's rate
  limit (see [Dependency advisories](#dependency-advisories)). A token with the "Public
  Repo Read-only" scope is enough.
- Keep a runner registered with the `docker-cli` label.
- Register no runner with the `fork-pull-request` label. Jobs of pull requests from
  forks resolve to it and wait in the queue, so they never reach the runner that
  holds the Docker socket.
- Do not approve the workflow runs of a pull request from a fork; push its reviewed
  commits to a branch of this repository instead.

### GitHub settings

Keep these settings in place:

- **Package creation.** The organization's package-creation setting allows public
  packages. GHCR still creates every new package as private.
- **Workflow token.** The repository's default workflow token permissions stay
  read-only. Publishing jobs request `packages: write` in their own `permissions`
  block, and commenting jobs request `pull-requests: write`.
- **No registry secret.** The repository defines no `REGISTRY_TOKEN` secret. Login
  uses `secrets.REGISTRY_TOKEN || github.token`, so such a secret would replace the
  workflow token.
- **Optional Docker Hub login.** The `DOCKERHUB_USERNAME` variable and the
  `DOCKERHUB_TOKEN` secret let the image-drift check read Docker Hub under that
  account's rate limit, as on Forgejo. On GitHub the `build` job's drill image copy
  reads Docker Hub with them too; without them it copies nothing, and the drills pull
  from Docker Hub as before. Both uses only read public images, so a token with the
  "Public Repo Read-only" scope is enough.

### First bring-up on GitHub

1. **Publish the runner image.** Push the image workflows to `master`; adding
   `runner.yaml` starts it. Otherwise dispatch it with
   `gh workflow run runner.yaml --repo baander-app/baander`.
2. **Make the runner image public.** Open the `baander-runner` package under the
   `baander-app` organization, change its visibility to public and connect it to
   the `baander-app/baander` repository if it is not connected yet.
3. **Publish the PostgreSQL image.** The PostgreSQL workflow runs inside the runner
   image. If its first run started before `baander-runner` was published and public,
   the job could not start its container; dispatch it again with
   `gh workflow run postgres.yaml --repo baander-app/baander`.
4. **Make the PostgreSQL image public.** Change `baander-postgres` the same way as
   the runner image in step 2.
5. **Publish the Nginx image.** The Nginx workflow also runs inside the runner image.
   If its first run failed for the same reason, dispatch `nginx.yaml` again. Make
   `baander-nginx` public the same way as the runner image in step 2.
6. **Publish the FFmpeg image.** A push to `master` that touches the codec, the FFmpeg
   image or its gate starts the FFmpeg workflow; otherwise dispatch it with
   `gh workflow run ffmpeg.yaml --repo baander-app/baander` to create its package.
   Make `ffmpeg-baander-static` public the same way.
7. **Push the gate workflows.** Their first runs pull the public images. The first
   push of `master` that passes every CI gate job publishes the application image;
   make `baander` public the same way.
8. **Make the drill image copies public.** The first trusted CI run with the Docker
   Hub login creates `mirror-docker`, `mirror-redis-redis-stack-server`,
   `mirror-axllent-mailpit`, `mirror-nginx` and `mirror-php`. Make each public the
   same way as the runner image in step 2. Until then, trusted runs read the copies with the workflow
   token, and fork pull requests pull those images from Docker Hub.

### When GitHub needs attention

- **Suspended schedules.** GitHub disables scheduled workflows in a public repository
  after 60 days without repository activity. Re-enable Registry nightly
  qualification and Dependency advisories on the repository's Actions page, or run
  `gh workflow enable registry-nightly.yaml --repo baander-app/baander` and
  `gh workflow enable dependency-advisories.yaml --repo baander-app/baander`. No
  advisory is reported while Dependency advisories is disabled.

## See also

- [Testing](../testing/backend-runners.md#application-publication-gates) — the gates CI runs and the
  workflow contract test.
- [Registry nightly qualification](../../../relay/README.md#nightly-qualification-and-retained-diagnostics)
  — the nightly recipe and its retained evidence.
