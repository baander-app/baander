---
title: PECL build scratch on tmpfs - Plan
type: fix
date: 2026-12-12
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# PECL build scratch on tmpfs - Plan

## Goal Capsule

- **Objective:** Image builds that run at the same time on one Docker host all finish, instead of failing while compiling PECL extensions or Xdebug because another build deleted their source trees.
- **Means:** give the PECL and Xdebug steps a per-build tmpfs scratch directory in place of the shared cache mount (KTD1).
- **Authority:** this plan, then `AGENTS.md`; Docker's Dockerfile reference governs mount semantics.
- **Execution profile:** one change to `Dockerfile` plus its `ROADMAP.md` checkpoint, landed on `master` from branch `fix/pecl-cache-mount-sharing` as the project lands work (no pull request).
- **Stop conditions:** stop and report if configure or compilation fails inside the tmpfs mount, if two concurrent builds of the changed step still interfere, or if a tool that reads the Dockerfile text rejects the changed mount.
- **Finishes and ships:** the session that wrote this plan implements, verifies, reviews, records the checkpoint, lands on `master`, pushes to `origin` and `baander-github`, and tells the parallel sessions that their next image build reruns everything from the PECL step down once.

---

## Product Contract

### Summary

Replace the two `RUN --mount=type=cache,target=/tmp/pecl` mounts in `Dockerfile` with `--mount=type=tmpfs,target=/tmp/pecl`: the PECL step in stage `builder-php` and the Xdebug step in stage `dev`. Each build then compiles in its own in-memory directory. In the same file, remove three comment lines that describe cache mounts their RUN steps never had, and correct the header line that says the file needs BuildKit for cache mounts.

### Problem Frame

On 2026-12-12 at 19:24 CET the persistent instance's production build and the dev-runtime build of `preview-2019142381b96f91` reached the `builder-php` PECL step at the same moment on the same Docker daemon. Every local build path pins the daemon's `default` builder (`packages/baander-containers/src/Docker/Client.php`), so both steps mounted the same cache directory. A cache mount's `id` defaults to its target, here `/tmp/pecl`, and its `sharing` defaults to `shared`, which Docker documents as usable "concurrently by multiple writers". For each of its eight archives the step deletes `/tmp/pecl/<name>`, downloads and checks the archive, re-extracts it, and later configures and compiles inside that tree, so each build deleted trees the other was compiling. The production build failed in imagick's configure with `sed: can't read confdefs.h`, then `make: *** No rule to make target '/tmp/pecl/imagick/modules/imagick.la'`. The preview build failed with `configure: error: cannot compute suffix of executables`. All eight archives had passed their SHA-256 checks first.

The step had been cached until `docker builder prune --all` ran at 18:35 that afternoon. Any change that invalidates the layers before it, or another prune or cache eviction, exposes the race again whenever two sessions build at once. Several agent sessions build images on this host in parallel as a matter of course. The Xdebug step in `dev` uses the same mount with the same delete-and-extract pattern. The cache directory buys nothing across builds: both steps delete their trees and archives before downloading again. The Forgejo `build-and-push` job shares its runner's daemon in the same way, so concurrent jobs there can hit the same race.

Comments in the same area are wrong. Above the APT step in `base` and above the PHP core extension and liburing steps in `builder-php`, a comment line claims `--mount=type=cache`, though none of those steps has had a mount since the initial commit.

### Requirements

**Concurrent builds**

- R1. Two builds that run the PECL step, or the Xdebug step, at the same time on one builder both finish, each with the result it has when run alone, and neither waits for the other.
- R2. A single build's output does not change: the same extensions are installed, the build evidence for all eight PECL extensions is collected under `/tmp/build-evidence-php`, and no image layer contains the PECL build trees.

**Dockerfile comments**

- R3. No Dockerfile comment describes a mount that the RUN step below it lacks, and the header names what BuildKit is required for.

**Dockerfile readers**

- R4. Tools that read the Dockerfile text, the dependency inventory's build-input scanner and the tests that parse Dockerfile stages, give the same results on the changed file.

### Key Decisions

- **Fix the race now rather than record it.** Concurrent agent builds hit it on 2026-12-12, and a roadmap open item would leave every cold build exposed. (session-settled: user-approved — chosen over recording a roadmap open item or leaving it: concurrent agent builds on this host already failed on it.) Governs R1.

### Scope Boundaries

Considered and not built:

- Time limits on the two `curl` downloads. A stalled download stalls only its own build, both before and after this change. Evidence that would change this: a stalled PECL download observed in a build log.
- Cache mounts for the APT, PHP core extension and liburing steps. R3 corrects their comments only; a mount there would change rebuild behaviour nobody asked for. Evidence that would change this: a measured rebuild cost on those steps worth caching.
- A check that every cache mount in `Dockerfile` declares its sharing mode. After this change the file has no cache mounts, so the check would guard nothing. Evidence that would change this: a cache mount that a RUN step writes is added.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Mount `/tmp/pecl` as tmpfs in both steps.** Docker's reference lists `tmpfs` as a RUN mount type with an optional `size`. A tmpfs mount is private to the RUN that mounts it, so concurrent builds cannot see each other's trees, none of them waits, and nothing in it is committed to the layer. The steps reuse nothing from earlier builds, so a cache mount's persistence has no value here. (session-settled: user-directed — chosen over `sharing=locked` on the cache mount, with or without time limits on `curl`: a locked mount makes concurrent cold builds wait out each other's PECL step, which took 217 s and 308 s in today's build logs, and lets one stalled download block the PECL and Xdebug steps of every build on the host, including the unattended persistent updater.)
- KTD2. **Set no `size` on the tmpfs mounts.** Without a size, the kernel's default tmpfs limit applies. A fixed cap would fail the build as soon as a version bump grew the eight build trees past it. The verification measures the trees' size, which the checkpoint records.
- KTD3. **Delete the three wrong comment lines rather than rewrite them.** The heading line above each step ("Install system dependencies.", "Install PHP core extensions.", "Compile liburing from source.") already says what the step does; only the mount claim is false.

### Assumptions

- BuildKit mounts tmpfs without `noexec`, so configure can run the test programs it compiles inside the source tree. The cold build in U1 shows whether this holds; a `cannot run C compiled programs` or `cannot compute suffix of executables` error there means it does not (stop condition).

### Risks

- The build trees now take memory instead of disk while each step runs, once per concurrent build. The measurement in U1 sizes it; this host has 62 GiB of RAM and zram swap.
- Changing the mount changes both steps' cache keys, so every consumer's next build reruns everything from the PECL step down once: the persistent updater soon after the push, each rebased preview, each worktree's next `make phpstan` image, and the first CI run. The landing message to peers says so.
- Builds from trees that predate the change still use the shared cache mount with each other until they rebase. A build from a changed tree never touches that cache directory, so it cannot collide with them.

### Sources

- Docker Dockerfile reference, `RUN --mount=type=cache` and `RUN --mount=type=tmpfs`: <https://docs.docker.com/reference/dockerfile/#run---mounttypecache>.
- Builder selection: `packages/baander-containers/src/Docker/Client.php` pins `--builder default` on every build.
- Build-input scanner: `packages/baander-dev-dependencies/src/Php/BuildInputs.php` strips leading `--` flags from RUN instructions and drops comment lines; `packages/baander-dev-dependencies/tests/BuildInputsTest.php` scans the real `Dockerfile`.

---

## Implementation Units

### U1. Give the PECL and Xdebug steps a tmpfs scratch directory

- **Goal:** both steps compile in a per-build tmpfs mount, and their comments say why.
- **Requirements:** R1, R2; KTD1, KTD2.
- **Dependencies:** none.
- **Files:** `Dockerfile` (the PECL step in stage `builder-php`, the Xdebug step in stage `dev`).
- **Approach:**
  1. Replace `--mount=type=cache,target=/tmp/pecl` with `--mount=type=tmpfs,target=/tmp/pecl` in both steps.
  2. Rewrite the mount comment above the PECL step to name the mechanism: the directory is a per-build tmpfs because the step reuses nothing between builds, and a shared cache directory let concurrent builds delete each other's trees. Keep the reason that the build tree stays out of the layer. The comment above the Xdebug step refers to it briefly.
- **Execution note:** reproduce the race on a scratch Dockerfile before editing; after editing, prove the real steps with concurrent and cold builds.
- **Test scenarios:**
  - A scratch Dockerfile whose RUN step writes a per-build holder file into `/tmp/pecl`, sleeps about 20 s, counts the holder files and fails when there is more than one. Two builds start together on `--builder default`, each with its own nonce build argument so BuildKit does not merge the steps. With a default cache mount both builds fail; with a tmpfs mount both pass and their step timestamps overlap.
  - Two concurrent `--target builder-php` builds on `--builder default` from a temporary copy of the changed `Dockerfile`, with the build arguments `scripts/build-application.php` passes, a per-build inert build argument declared just before the PECL step, and `du -sh /tmp/pecl` appended to that step: both succeed, their PECL step timestamps overlap, and the `du` output gives the trees' size.
  - A cold `scripts/build-application.php --target dev` build of the changed `Dockerfile`: the PECL and Xdebug steps both end in `DONE`, not `CACHED`, and `php -m` in the image lists imagick, igbinary, redis, mailparse, inotify, excimer, yaml, uv and xdebug.
  - A `--target builder-php` build run after the `dev` build: `/tmp/build-evidence-php` holds an entry for each of the eight PECL extensions, and `/tmp/pecl` is absent or empty in both images.
- **Verification:** the scratch reproduction fails with the cache mount and passes with tmpfs; the concurrent real-step builds overlap and both succeed; the cold `dev` build ran both steps and its image has all nine extensions; the build evidence is complete.

### U2. Correct the mount comments

- **Goal:** no comment in `Dockerfile` describes a mount that is not there.
- **Requirements:** R3; KTD3.
- **Dependencies:** U1 (the header wording depends on U1 leaving the file without cache mounts).
- **Files:** `Dockerfile`.
- **Approach:**
  1. Delete the `--mount=type=cache` comment line above the APT step in `base` and above the PHP core extension and liburing steps in `builder-php`; keep each heading line.
  2. Change the header's "Requires BuildKit for cache mounts and parallel stages" to name RUN mounts in place of cache mounts.
- **Test expectation:** none -- comment-only change; U1's builds run through both edited regions, and `git diff --check` covers whitespace.
- **Verification:** `grep -n 'mount=type=' Dockerfile` lists only the two tmpfs steps and their comments.

---

## Verification Contract

| Check | How | Covers |
|---|---|---|
| Race reproduction | Scratch Dockerfile under the job's temporary directory; two concurrent `docker buildx build --builder default --progress plain` runs per variant, cache mount then tmpfs; `DOCKER_CONTEXT=default` | R1, KTD1 |
| Concurrent real-step builds | Two concurrent `--target builder-php` builds of a temporary copy of the changed `Dockerfile`, as in U1 | R1, KTD2 |
| Cold build and outputs | `php scripts/build-application.php --target dev` with a unique tag and log, then a `--target builder-php` build; inspect `php -m`, `/tmp/build-evidence-php` and `/tmp/pecl` | R2 |
| Dockerfile readers | `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist` on `packages/baander-dev-dependencies/tests` and `packages/baander-images/tests/ApplicationBuildContractTest.php`; `composer check:php-dependencies:local` | R4 |
| Comment scan | `grep -n 'mount=type=' Dockerfile` | R3 |
| Whitespace | `git diff --check` | all |

The worktree has no `vendor`. Before the PHP checks and `build-application.php`, copy `.env` and hard-link `vendor`, `scripts/vendor` and `relay/vendor` from the main checkout, and check them against the worktree's lock files. Never run `docker builder prune --all` to clean up: it makes every session's next build cold.

---

## Definition of Done

- U1 and U2 are in `Dockerfile`, and every check in the Verification Contract ran in this session, with its result recorded.
- `ce-simplify-code` and `ce-code-review` ran on the diff, and their justified findings are applied.
- `ROADMAP.md` has a checkpoint entry that states the change, the checks that ran with their results, the measured size of the build trees, and what was not verified. It limits the claim to builds from trees that contain the change.
- Scratch Dockerfiles, temporary Dockerfile copies, and the images and tags built only for verification are removed; no reproduction code is in the diff.
- The change is on `master` and pushed to `origin` and `baander-github`. The parallel sessions were told before landing and after the push, including the one-time rebuild from the PECL step down.
