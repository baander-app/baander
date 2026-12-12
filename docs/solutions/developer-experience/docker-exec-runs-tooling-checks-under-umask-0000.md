---
title: docker exec runs local tooling checks under umask 0000
date: 2026-12-12
category: developer-experience
module: Local container checks (scripts/check-backend-container.php, the backend test runner)
problem_type: developer_experience
component: testing_framework
severity: medium
applies_when:
  - "A tooling test passes in CI but fails locally with 'The development directory permits writes by another user'"
  - A test creates a directory and hands it to AtomicFile or PrivateDirectory
  - The tooling suite runs through scripts/check-backend-container.php instead of docker run
retire_when: "`docker exec --user www-data <container> sh -c umask` prints 0022 on the gate host"
tags: [umask, docker-exec, check-backend-container, private-directory, atomic-file, tooling-tests, local-gates]
---

# docker exec runs local tooling checks under umask 0000

## Context

On the gate host (Docker 29.9.2, runc 1.5.3), a process started with `docker exec`
gets umask 0000. A process started with `docker run` in the same image gets 0022.
On 2026-12-12, in the CI image, `docker run --rm --user www-data <image> sh -c umask`
printed `0022`. `docker exec --user www-data <container> sh -c umask` in a container
started from the same image printed `0000`, and `php -r 'echo decoct(umask());'`
printed `0`.

The two ways of running the PHP tooling suite differ in exactly this respect. CI runs
`docker run --rm --network none -e XDEBUG_MODE=off "$CI_IMAGE" php vendor/bin/phpunit
--configuration phpunit-tooling.xml.dist` (`.github/workflows/ci.yaml`). Locally,
`scripts/check-backend-container.php` (`StaticCheck`) starts a container and runs the
command with `docker exec --user www-data`. The backend runner (`Runtime`,
`StackIsolation` in `packages/baander-dev-ci/src/Backend/`) also runs its commands
through `docker exec`.

`PrivateDirectory::ensure` refuses a directory whose mode has the group or other write
bit (`mode & 0022`), and `AtomicFile::write` calls it for the target's directory. A
test that creates a directory with a bare `mkdir($path)` gets mode 0777 under umask
0000, so the write fails with:

```text
RuntimeException: The development directory permits writes by another user: /tmp/baander-.../artifacts
```

The same test passes in CI, where the directory gets 0755.

## Guidance

- Create every directory a test hands to `AtomicFile`, `PrivateDirectory` or
  `FileLock` with an explicit private mode: `mkdir($path, 0700)` or
  `mkdir($path, 0700, true)`. Never rely on the process umask.
- A new `docker exec` path that runs a check or a test as `www-data` takes the
  `StaticCheck::UMASK` prefix, `sh -c 'umask 022 && exec "$@"' sh`, as the existing
  paths do (see Prevention).
- When a local tooling run fails with "permits writes by another user", check the
  umask before suspecting the change under test.

## Why This Matters

A local full tooling run on 2026-12-12 reported `Tests: 2180, Assertions: 18524,
Errors: 2, Failures: 4`. Five of the six came from this umask:
`DevelopmentBrowserCleanupTest` (three data-provider cases of
`testCleanupRequiresVerifiedRemovalAndEvidence` and
`testSelectedImageAndDaemonApplyToEveryBrowserCommand`) and a newly added
`DevelopmentBootstrapTest` case. Under `umask 022`, `DevelopmentBrowserCleanupTest`
passed (`OK (7 tests, 29 assertions)`). The sixth,
`BuildInputsTest::testEveryRepositoryBuildInputIsPinned`, was unrelated. Without
knowing about the umask, these failures look like regressions in whatever the run was
meant to verify.

The new `DevelopmentBootstrapTest` case would have passed in CI and failed on every
local run through the exec path. It was fixed with `mkdir(..., 0700)`.

## Prevention

Both paths now use one umask. Every `docker exec --user www-data` call in
`StaticCheck`, `Runtime` and `StackIsolation` starts its command through
`StaticCheck::UMASK`, `sh -c 'umask 022 && exec "$@"' sh <command...>`, so local
checks, backend lanes and the stack isolation drill run under 0022, as CI does.
`BackendStaticCheckTest::testFilesACheckCreatesGetTheModesOfUmask022` runs a check
under an emulated umask 0000 and expects a created directory at 0755 and a file at
0644. On 2026-12-12, in the CI image `baander-ci-perf:local`, a one-test probe
asserting `umask()` failed in a backend lane with `0000` before the change and passed
in an ordinary lane and in a service lane after it, and the stack isolation drill
passed its 20 checks. The explicit-mode rule above still keeps tests independent of
any other exec path.

## When to Apply

- Writing or reviewing a tooling test that creates directories under `/tmp`.
- Triaging a tooling failure that appears locally but not in CI.
- Changing how `check-backend-container.php` or the backend runner execute commands.

## Related

- `packages/baander-filesystem/src/PrivateDirectory.php` (the `mode & 0022` check)
- `tests/Support/Tooling/DevDataTestCase.php`, which creates its root with `mkdir($this->root, 0700)`
- `docs/solutions/developer-experience/local-gate-images-and-webkit-harness-runs.md`
