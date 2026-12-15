# baander/dev-qualification

Disposable fixtures and acceptance workloads for development and runtime qualification. Development only.

`src/Acceptance/` exercises the local environment; `src/Fixtures/` groups HTTP, messaging, startup, web, worker and other qualification workloads. Entrypoints include `scripts/qualify-deployment.php` and the suites that `php scripts/test.php` runs from the catalog.

Direct Baander package dependencies: `baander/configuration`, `baander/containers`, `baander/deployment`, `baander/dev-environment`, `baander/images`, `baander/filesystem`, `baander/process`. See [composer.json](composer.json) for all requirements.

Package-owned tests live in `tests/` and run through the shared root tooling runner. See the [workflow reference](../../docs-book/part-2-developer-guide/getting-started/workflow-tooling.md#checks) for commands and the separate registry subject gate.
