---
title: Source Installation Without Host PHP - Plan
type: feat
date: 2026-12-25
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Source Installation Without Host PHP - Plan

## Goal Capsule

- **Objective:** An operator can build, install, run and upgrade Bånder from a source checkout on a Linux host that has Docker, Git and a shell, and no PHP, Swoole or Composer.
- **Means:** One shell script that runs the existing deployment and build tools inside the operator image (KTD1, KTD5).
- **Authority:** The owner's decision of 2026-12-23 (KTD1) and the `ROADMAP.md` item "Source installation" under "Deployment and host sizes". `AGENTS.md` governs workflow, tests and prose.
- **Stop conditions:** Stop and report if the deployment tool turns out to need a host resource that a container cannot be given without root on the host, or if a change would alter the preset's configuration format or saved state format.
- **Execution profile:** One landing on `master` in local commits per unit. The lead implements, verifies and ships.

## Product Contract

### Summary

`deploy/preset/deploy.sh` becomes the operator's command for a source installation. It builds the images from the checkout and runs every preset action, needing only Docker and a shell on the host. The operator guide names this command instead of `php scripts/…`, and a test keeps it that way. The PHP entry points stay for development and CI.

### Problem Frame

The installation guide asks for host PHP 8.5 with Swoole and Composer before an operator can build an image or start the preset. Few distributions package that combination, and the owner stated on 2026-12-23 that deployment hosts cannot be expected to have PHP. The turnkey installation already avoids it: its controller runs the same preset code in the operator image.

### Key Decisions

- **The deployment tool runs from the operator image on the deployment host.** Governs R1, R2, R3. (session-settled: user-directed — chosen over requiring host PHP: deployment hosts cannot be expected to have PHP)
- **The PHP entry points stay for development and CI.** Governs R9. They run in the drills and in the development tooling, where PHP is present.

### Requirements

**Running the preset**

- R1. `render`, `start`, `stop`, `status`, `pull` and `generate` run through `deploy/preset/deploy.sh` with the options they have today, on a host without PHP.
- R2. The files an action writes belong to the user who ran it, with the modes the preset sets today.
- R3. The report stays on standard output, notices and errors on standard error, and the exit status is the tool's own.
- R4. The script runs the tool of the operator image that the given configuration names, or, without a configuration, the one the saved deployment names.
- R5. When that image is not on the daemon, the script stops before any change and says how to get it.
- R6. A hardware encoder device whose group the configuration leaves out is resolved from the host's device node, as it is today.

**Building the images**

- R7. One command builds the web frontend, the application, worker, operator and database images from the checkout at one revision, and fetches the gateway and Redis images the example presets name.
- R8. A failed build leaves its log in the checkout's ignored `var/` directory and names it.

**Boundaries and documentation**

- R9. `scripts/deploy-preset.php` and `scripts/build-application.php` keep their behaviour.
- R10. Operator pages name no command that needs PHP or Composer on the host.
- R11. The guide states how many of PostgreSQL's direct connections the documented operator procedures use at once, from a measurement on a running preset.

### Acceptance Examples

- AE1. **Covers R1, R7.** **Given** a fresh clone and a `PATH` without `php` and `composer`, **when** the operator follows the installation guide, **then** the images build and `status` reports `"phase": "running"` and `"workersRunning": true`.
- AE2. **Covers R2.** **Given** an unprivileged user in the Docker socket's group, **when** `start` returns, **then** every file in the state directory belongs to that user.
- AE3. **Covers R4.** **Given** a running deployment and a configuration that names a newer operator image, **when** the operator runs `start`, **then** the newer image's tool stops the old release and starts the new one.
- AE4. **Covers R5.** **Given** a configuration that names an operator image the daemon does not have, **when** the operator runs `start`, **then** the script exits non-zero, names the image, and starts no container.
- AE5. **Covers R3.** **Given** an action the tool refuses, **when** it runs through the script, **then** standard output is empty, standard error carries the tool's message, and the exit status is non-zero.

### Scope Boundaries

- The turnkey installation and `deploy/compose/install.sh` are unchanged.
- The development tooling, the drills and `make` targets keep running on host PHP.
- A daemon reached over TCP, SSH or TLS stays unsupported; the worker lifecycle already requires a local Unix socket.

## Planning Contract

### Key Technical Decisions

- KTD1. **One script, `deploy/preset/deploy.sh`, runs the tool in the operator image.** It starts one `docker run --rm` per action with the entry point `php "$APP_HOME/scripts/deploy-preset.php"`. The image already holds the script, its dependencies, the Docker CLI, Compose and Buildx, and the turnkey controller runs the same `Preset::execute` there. (session-settled: user-directed — chosen over host PHP: deployment hosts cannot be expected to have it)
- KTD2. **The container runs as the calling user, plus the socket's group.** `PrivateDirectory` refuses a directory of another user, so root in the container would reject an operator's state directory or leave root's files in it. A root caller stays root. Every such container gets `HOME=/tmp`: Docker gives a user the image does not know the home `/`, where Buildx and Composer cannot write.
- KTD3. **The socket, the state directory and the configuration are mounted at their own absolute paths.** The saved record and the rendered Compose document hold paths that the daemon resolves on the host, such as the log credentials' bind source and the socket the worker operator mounts. Identical paths need no translation and no `BAANDER_STATE_VOLUME`.
- KTD4. **The image comes from the files the action works on.** The order is `BAANDER_OPERATOR_IMAGE`, then the configuration's `images.operator`, then the saved configuration's `images.operator`, then `baander-operator:local`, the name the generated presets use. The script extracts the reference with `sed`: both schemas admit the key `operator` with a string value only there. Only `pull` fetches the image; every other action checks that the daemon has it. The container does not get the host's registry login, because a configured credential helper would be missing there and fail public pulls too; the guide says to fetch private images with `docker pull`.
- KTD5. **`deploy.sh build` runs the checkout's own build tool, with a prebuilt operator image as its PHP runtime.** The checkout's `scripts/build-application.php` and `scripts/vendor` build the checkout's Dockerfile, so the tool and its image catalog always match the source. The runtime is the published `ghcr.io/baander-app/baander-operator:latest`, or the image `BAANDER_BUILD_IMAGE` names, such as the operator image of the current installation on a host without registry access.
- KTD6. **The tool's container has no network, except for `composer install`.** Every daemon request goes through the socket. `--security-opt label=disable` exempts the container from SELinux labelling instead of relabelling the operator's directories, as the turnkey controller does.
- KTD7. **`/dev/dri` is mounted read-only when it exists.** `Workers\Configuration::deviceGroup` reads the owner group of the device node with `stat`; the mount grants no device access, because the container's device cgroup still refuses to open it.
- KTD8. **`--init` forwards signals.** An interrupted `start` must reach the tool, which stops its helper containers and leaves receipts that the next action recovers.

### Assumptions

- The published operator image stays available for `linux/amd64` and `linux/arm64`; both exist today.
- `bash` is on the host, as `deploy/compose/install.sh` already assumes.

### Risks & Dependencies

- The published image's PHP can lag behind a checkout that raises the PHP requirement. `Requirements::check` then stops the build with the version it needs, and `BAANDER_BUILD_IMAGE` names another runtime.
- A saved state written by host PHP names the host's Docker executable, which the container lacks. There are no production deployments, so no translation is added; the guide says to use one entry point for one installation.

## Implementation Units

### U1. Preset actions through the operator image

- **Goal:** `deploy.sh` runs every preset action on a host without PHP.
- **Requirements:** R1, R2, R3, R4, R5, R6, R9; KTD1, KTD2, KTD3, KTD4, KTD6, KTD7, KTD8
- **Dependencies:** none
- **Files:** `deploy/preset/deploy.sh`, `packages/baander-deployment/tests/PresetScriptTest.php`, `packages/baander-deployment/src/Preset.php` (usage text only)
- **Approach:** Read `--config`, `--state` and `--output` from the arguments only to mount them and pass every argument through unchanged, so the tool stays the one judge of its options. Make a relative `--config` absolute, create a missing state directory with mode `0700`, and mount the parent directory of `--output`. Take the socket from `docker context inspect`, which already applies `DOCKER_HOST` and the selected context.
- **Patterns to follow:** `deploy/compose/install.sh` for `fail`, option parsing and quoting; `packages/baander-deployment/tests/TurnkeyInstallScriptTest.php` for the recorded `docker` stand-in.
- **Test Scenarios:**
  - `start --config C --state S` passes the arguments unchanged, mounts the socket, `C` read-only and `S` writable at their own paths, and runs as the calling uid, gid and the socket's gid, with `HOME=/tmp`.
  - The configuration's operator reference is used; without `--config`, the saved state's reference; with `BAANDER_OPERATOR_IMAGE`, that one; `generate` without any falls back to `baander-operator:local`.
  - An image missing from the daemon exits non-zero with its name and runs no container; `pull` fetches it first.
  - A `tcp://` endpoint is refused before any container runs.
  - A relative configuration path and a path with spaces reach the container as one absolute argument.
  - The tool's exit status and its two output streams come through unchanged.
  - The state directory is created with mode `0700`; an existing one keeps its contents.
- **Verification:** The new test and the package's tests pass; `bash -n` and ShellCheck report nothing.

### U2. Image builds from the checkout

- **Goal:** `deploy.sh build` produces the four images of a source installation.
- **Requirements:** R7, R8; KTD5, KTD6
- **Dependencies:** U1
- **Files:** `deploy/preset/deploy.sh`, `packages/baander-deployment/tests/PresetScriptTest.php`, `packages/baander-dev-dependencies/tests/BuildInputsTest.php` or its scanner when it should cover the script's Node image
- **Approach:** Find the checkout from the script's own location and refuse to build without one. Run the frontend build in the Node image the Dockerfile pins, `composer --working-dir=scripts install` in the runtime container, the three `build-application.php` targets with `--log var/image-builds/<target>.log`, the database image, and the two pulls whose references the example preset holds. `--revision` defaults to `git rev-parse HEAD` and is required in a checkout without Git; `--tag` defaults to `local`.
- **Test Scenarios:**
  - The recorded commands name the five images with one tag and give the three application builds the same revision.
  - The Node image reference is the Dockerfile's, digest included.
  - A failing frontend build stops the command before any image build; a failing image build names its log.
  - Outside a checkout, `build` exits non-zero and says it needs one.
- **Verification:** The new tests pass; the live build in U3 succeeds.

### U3. A source installation without host PHP, run end to end

- **Goal:** The procedure works on a real daemon, and the direct connection question has a measured answer.
- **Requirements:** R1, R2, R7, R11; AE1, AE2, AE3, AE4, AE5
- **Dependencies:** U1, U2
- **Files:** none planned; defects found here are fixed in the units that own them
- **Approach:** Clone the commit into a scratch directory and follow the guide with a `PATH` that holds no `php` and no `composer`, under a disposable deployment name, port and subnet. Interrupt one `start` and repeat it. Count PostgreSQL's connections by client while the documented direct procedures run together: a migration's session, `pg_dump`, an operator's `psql` and the preset's settings check.
- **Test Scenarios:** Test expectation: none -- this unit runs the acceptance examples on a live daemon and records their output.
- **Verification:** `status` reports the running phase and workers; a console health check passes; a scanned track is listed; `stop` leaves only the named volumes, which are then removed.

### U4. Operator documentation and its guard

- **Goal:** The operator guide describes one PHP-free procedure.
- **Requirements:** R10, R11; AE1
- **Dependencies:** U3
- **Files:** `docs-book/part-1-operator-guide/getting-started/{installation,system-requirements,deployment-topology,understanding-baander}.md`, `docs-book/part-1-operator-guide/maintenance/{upgrading,backup-and-recovery,credential-rotation,security}.md`, `docs-book/part-1-operator-guide/operations/troubleshooting.md`, `docs-book/part-1-operator-guide/workers/{background-work,worker-deployment}.md`, `docs-book/part-1-operator-guide/administration/notifications.md`, `docs-book/part-1-operator-guide/configuration/{README,deployment-profiles}.md`, `docs-book/part-1-operator-guide/commands/README.md`, `deploy/preset/README.md`, `ui/site/reference/deploy.php`, `packages/baander-images/tests/OperatorGuideBuildTest.php`, `ROADMAP.md`
- **Approach:** Collapse the installation's three build steps into the one command and keep the section anchors that other pages link to, or move the links with them. Give the direct worker controller's page the operator image form that `Lifecycle` uses, checked against the live deployment. Extend the page test with the host PHP rule, and replace the `php -r` secret generators in `maintenance/credential-rotation.md`, `maintenance/security.md` and `configuration/README.md` with the `/dev/urandom` form that `deploy/compose/install.sh` uses. Remove the roadmap item.
- **Test Scenarios:**
  - A page that runs `php scripts/…`, `php bin/worker-deployment.php`, `php -r` or `composer --working-dir` on the host is reported by name.
  - `dc exec web php bin/console …` and `docker run … php` forms are not reported.
- **Verification:** `OperatorGuideBuildTest` and the website's page tests pass; every relative link and anchor in the changed pages resolves.

## Verification Contract

| Gate | Command | Applies to |
|---|---|---|
| Script tests | `php -d memory_limit=1G vendor/bin/phpunit packages/baander-deployment/tests packages/baander-images/tests` | U1, U2, U4 |
| Shell checks | `bash -n deploy/preset/deploy.sh` and ShellCheck | U1, U2 |
| Static gates | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`, `composer check:imports` | changed PHP |
| Tooling suite | `composer run-script --timeout=7200 test:tooling` | before landing |
| Website pages | the website package's tests | U4 |
| Live run | U3's procedure | AE1 to AE5 |

## Definition of Done

- AE1 to AE5 hold on a live daemon with a `PATH` that has no PHP.
- Operator pages pass the host PHP rule, and `docs-book/part-1-operator-guide/getting-started/installation.md` records the run under "Verified".
- `ROADMAP.md` no longer lists "Source installation", and this plan is removed by the commit that lands U4.
- The disposable deployment, its volumes and its clone are removed, and no abandoned code remains in the diff.
