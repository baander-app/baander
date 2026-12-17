# baander/dev-ci

CI architecture checks, backend orchestration and artifact storage. Development only.

`src/Architecture/` owns source-policy checks; `src/Backend/` coordinates backend checks and tests; `src/Artifacts/` manages the CI package store; `src/Images/` copies the drills' Docker Hub images to GHCR and selects the copies; `src/Suites/` validates the test suite catalog and implements the `scripts/test.php` command line. Entrypoints include `scripts/test.php`, `scripts/check-tooling-source-policy.php`, `scripts/backend-test-runner.php`, `scripts/ci-package-store.php` and `scripts/ci-image-mirror.php`.

Direct Baander package dependencies: `baander/configuration`, `baander/containers`, `baander/images`, `baander/filesystem`, `baander/process`. See [composer.json](composer.json) for all requirements.

Package-owned tests live in `tests/` and run through the shared root tooling runner. See the [workflow reference](../../docs-book/part-2-developer-guide/getting-started/workflow-tooling.md#checks) for commands and the separate registry subject gate.
