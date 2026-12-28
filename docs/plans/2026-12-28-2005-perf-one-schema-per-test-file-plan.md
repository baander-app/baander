---
title: One Application Schema per Test File - Plan
type: perf
date: 2026-12-28
topic: one-schema-per-test-file
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# One Application Schema per Test File - Plan

## Goal Capsule

- **Objective:** A complete backend run gets shorter, about 11 minutes instead of 13 on the owner's machine, with every test kept and each test still starting on a schema like a newly built one.
- **Means:** A shared helper builds the application schema for the first test of a file and empties it before each later test (KTD1 to KTD4). The native lane starts first, so that it does not become the longest one (KTD6).
- **Product authority:** The owner, who asked for this work on 2026-12-28 and approved its outline the same evening.
- **Execution profile:** Units land as local commits on `one-schema-per-file`, cut from `master` at `911a1ce01`. `master` fast-forwards to the verified result and is pushed to `origin` and `baander-github`.
- **Stop conditions:** A test passes only because an earlier test of its file left something behind, and the helper cannot be made to notice it: that test gets a schema of its own, and the report names it.
- **Open blockers:** None.

---

## Product Contract

### Summary

59 places in `tests/` replay all migrations into an empty schema (`FinalSchemaBootstrap::bootstrap`), most of them for each test. 70 test files with 852 tests depend on them. The tests reuse one schema per file instead.

### Problem Frame

In the complete run of 2026-12-28 with six database lanes, these 852 tests took 1,333 s of the 3,275 s of tests in those lanes. On an idle machine a build takes 0.51 to 0.58 s and a drop 0.2 s, spread over 151 tables, some 300 indexes and 200 triggers; `fsync=off` changes neither. 782 of the tests are not the first of their file and would not need a build.

A probe on 2026-12-28 in the test database's image: emptying the used tables with `DELETE` while triggers are off, and seeding again, took 5.6 ms with five used tables. The same with `TRUNCATE ... CASCADE` took 140 ms, because the tables that refer to `users` are truncated too. Comparing the structure with its state after the build took 7 to 58 ms, depending on the plan PostgreSQL chose.

### Requirements

- R1. Every test of today runs, with its assertions unchanged.
- R2. A test starts on a schema whose tables, rows, sequences, structure and planner statistics are those of a new build. The times in seeded rows are as fresh as after a new build.
- R3. A schema that a test left in any other state, or that another session still holds locked, is not used again; the next test gets a new one.
- R4. Test files share no schema, and the schema of a file is gone when its process ends.
- R5. A new test cannot go back to a build for each test unnoticed.
- R6. A complete run without settings is shorter than the 801 s of 2026-12-28 on the same machine.

### Scope Boundaries

- `InitialSchemaMigrationTest` tests the migrations and the guard of the build itself, and keeps building.
- Fixture programs that run in a process of their own and build one schema for themselves keep doing so: `tests/Fixtures/outbox-runtime.php`, `messaging-runtime.php`, `producer-runtime.php`, `Session/playback-snapshot-cost.php`, `Worker/create-deployment.php`.
- The application, its migrations and the schema do not change.
- Tests that copy a few tables with `FixtureTables` are not part of this.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One helper hands out the schema: `tests/Support/FixtureSchema.php`, `FixtureSchema::take(string $prefix): string`.** The first call in a process builds a schema under a random name with that prefix. A later call prepares the same schema and returns the same name. The preparation happens on taking, not on giving back, so the last test of a file pays nothing. Tests keep their own connections and set the search path as they do today; they no longer create or drop the schema. (session-settled: user-approved — chosen over a copy of a prepared database for each test, which changes every connection of 70 files, and over a rollback, which hides a test's writes from its second connection.)
- KTD2. **The helper works over a connection of its own**, opened from `OUTBOX_TEST_DATABASE_URL`. Eight files build inside the kernel's connection, whose transaction DAMA rolls back after the test, so a schema created there would vanish. Its own connection also keeps the helper out of the lock orders that `RecordedConnection` records.
- KTD3. **Emptying is `DELETE` with triggers off.** In one transaction with a `lock_timeout` of 2 s: lock all tables in `ACCESS EXCLUSIVE` mode, set `session_replication_role` to `replica`, delete the rows of the tables that have pages, set the used sequences back with `setval`, which writes no catalog row, and run the migrations' seeding statements again. A session that a test left in a transaction holds one of the locks, so the wait for it times out (R3). PostgreSQL lets only a superuser set `session_replication_role`, so the test stack grants the application role `SET` on it.
- KTD4. **The seeding statements come from the build.** `FinalSchemaBootstrap` reports each data statement that left rows, and whether the tables with rows had triggers at that point. After a build `scheduled_jobs` holds 15 rows and `query_change_inbox` two: the seeds of the first migration ran before the capture triggers existed, the two later ones after. A statement runs again with triggers off or on accordingly. Statements that touched no row, such as the conversions of columns that later migrations drop, are not repeated.
- KTD5. **In doubt, the helper builds a new schema.** Before it empties, it compares a digest of the catalog with the one taken after the build: relations by OID, name, kind, options and privileges; the pages and row estimate of tables, which `ANALYZE` and `VACUUM` set; columns, constraints, triggers, functions and types by OID and `xmin`. `ALTER`, `CREATE OR REPLACE`, `ANALYZE` and an autovacuum change it; rows and sequence values do not. A table that grew past ten pages counts as a difference too: up to there the planner takes a table it has no statistics for as ten pages large. The query takes about 6 ms, 60 ms on a new connection's first call. Any difference and any database error, a lock timeout or a missing privilege among them, drops the schema if it can and builds another. At the end of the process a shutdown function drops the schema.
- KTD6. **With four or more workers the native lane starts before the database lanes.** It needs no database, took 515 s in the last run and started about two minutes in; the shorter database lanes would otherwise end before it.

### Assumptions

- One test takes one schema at a time. A test that needs two at once would get the same one twice; the search for `CREATE SCHEMA` in U2 to U4 checks for it.
- Rows deleted from a table leave dead rows behind. Up to ten pages they change neither the order of a scan nor an estimate; a larger table and an autovacuum are caught by KTD5.

### Sequencing

U1, then U2 to U4 one after the other, each verified by a run of its files. U5 and U6 close the work.

---

## Implementation Units

### U1. The helper and its proof

- **Goal:** `FixtureSchema::take()` gives a schema that equals a new build.
- **Requirements:** R2, R3, R4; KTD1 to KTD5.
- **Files:** `tests/Support/FixtureSchema.php` (new), `tests/Support/FinalSchemaBootstrap.php`, `tests/Integration/FixtureSchemaTest.php` (new), `compose.test.yaml`.
- **Approach:** `FinalSchemaBootstrap::bootstrap()` returns the seeding statements it met; its other callers ignore them. The digest is one query. The grant stands beside the role's other test-only privileges in `compose.test.yaml`, with its reason.
- **Test Scenarios:**
  - After rows in several tables, referring ones and a used sequence among them, the next schema has the same name, and each table, sequence and the digest equal those of a schema built beside it, apart from generated IDs and times.
  - The schema is taken four times in a row with rows and a used sequence before each: the name and the digest stay the same.
  - The times of the seeded jobs are later than the first test's.
  - A row, a trigger and a column that a test added; a replaced function; a dropped table; an `ANALYZE`; rows past ten pages: only the single row leads to the same schema, every other one to a new one.
  - A second session with an uncommitted row holds the schema: the next one is new and lacks the row after the session commits.
  - The build's own refusal of a schema that is not empty stays.
- **Verification:** `FixtureSchemaTest`, `InitialSchemaMigrationTest`, `PoolerRoleLayoutTest`.

### U2. Playback, sessions and transcoding

- **Goal:** The files with the most time in them take their schema from the helper.
- **Requirements:** R1, R2.
- **Files:** `tests/Fixtures/Session/PlaybackPersistenceScenarios.php`, `tests/Integration/MediaRuntimePersistenceHarness.php`, `tests/Integration/Transcode/DiscMenuSessionHarness.php`, and the test files under `tests/Integration` for playback, sessions, parties and transcoding that call the build themselves.
- **Approach:** Replace name, `CREATE SCHEMA` and build with `take()`; keep each `SET search_path`; remove the `DROP SCHEMA` from the teardown and keep the closing of every connection.
- **Test Scenarios:** none new; the converted tests are the scenarios.
- **Verification:** a run of the converted files, all passing, and their time beside that of the last complete run.

### U3. Scheduler, worker deployments, outbox and live updates

- **Goal and approach:** as U2, for `tests/Integration/Scheduler*`, `Worker*`, `RegisteredDeployment*`, `DockerDeploymentCreateTest`, `Outbox*`, `LiveUpdates/*`, `tests/Functional/Scheduler/ManualTriggerTest.php`.
- **Requirements:** R1, R2.
- **Verification:** as U2. The tests here that count or delete seeded jobs show whether KTD4 holds.

### U4. Library, catalog, sign-in and the kernel's connection

- **Goal and approach:** as U2 for the remaining files, among them the eight whose `isolateSchema()` runs on the kernel's connection (KTD2) and `tests/Fixtures/Catalog/TvIdentityRace.php`.
- **Requirements:** R1, R2.
- **Verification:** as U2.

### U5. The guard and the native lane

- **Goal:** R5 and KTD6.
- **Files:** `tests/Unit/Shared/Infrastructure/Doctrine/FixtureSchemaConventionTest.php` (new), `packages/baander-dev-ci/src/Backend/Coordinator.php`, `packages/baander-dev-ci/tests/Backend/BackendCoordinatorTest.php`.
- **Approach:** The guard lists the files that may call `FinalSchemaBootstrap::bootstrap` with a reason each, as `PgroongaCleanupConventionTest` does for cleanups, and fails for any other and for a listed one that no longer calls it.
- **Test Scenarios:** a file outside the list fails with a message that names the helper; the native lane is started before a database lane with four workers.
- **Verification:** both tests, the tooling tests.

### U6. Weights, documents, landing

- **Goal:** R6, and documents that match.
- **Files:** `scripts/backend-test-weights.json`, `docs-book/part-2-developer-guide/testing/conventions.md`, `docs-book/part-2-developer-guide/testing/backend-runners.md`, `docs/solutions/developer-experience/pgroonga-4-0-cleanup-deletes-indexes-of-uncommitted-transactions.md` where it says how tests build their schema, `ROADMAP.md`; this plan is removed.
- **Verification:** three complete runs with different orders, one of them on the final commit; no problem in the lock orders; PHPStan, Deptrac, the import and format checks and the tooling tests.

---

## Verification Contract

- A run of the converted files after each of U2 to U4.
- Three complete backend runs without settings, each with another random seed, all lanes passing, one after the other. Their times stand in the commit message.
- The static checks that GitHub runs, before the push.

## Definition of Done

- R1 to R6 hold, with the evidence named above.
- `master` carries the work on both remotes, the roadmap entry "Slow backend runs" names what is left, and baander.test runs the revision.

## Risks

- **A test that relied on a new schema in a way the digest does not see,** such as the physical order of rows. Three runs in different orders and the per-file runs look for it; the stop condition says what happens then.
- **`session_replication_role` for the test role.** Only the disposable test stack grants it. No application code sets it, and the guard on role layouts compares the extension statements only; the comment in `compose.test.yaml` says why the grant is there.
