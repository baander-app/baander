# baander/dev-registry

Development qualification and inventory helpers for the registry. Development only.

`src/StaticAnalysis/` holds registry static checks. The `registry`, `registry-static`, `registry-container` and `registry-backup` suites of `php scripts/test.php` exercise the registry; its service remains a separate project.

Direct Baander package dependencies: `baander/configuration`, `baander/containers`, `baander/images`, `baander/filesystem`, `baander/process`. See [composer.json](composer.json) for all requirements.

Package-owned tests live in `tests/` and run through the shared root tooling runner. See the [workflow reference](../../docs-book/part-2-developer-guide/getting-started/workflow-tooling.md#checks) for commands and the separate registry subject gate.
