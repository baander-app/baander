---
title: A session advisory lock taken through the transaction pooler stays on an idle backend
date: "2026-12-13"
category: best-practices
module: Browser-test fixtures that run SQL inside a worktree preview (tests/Fixtures/LiveUpdates/capacity-fixture.php and the other fixtures the web tests start)
problem_type: test_failure
component: testing_framework
related_components: [database, infrastructure]
symptoms:
  - "Fixture cleanup answers complete false in browser specs that never paused the live projector"
  - "query_change_inbox keeps growing while the projector's pg_try_advisory_xact_lock returns false"
  - "pg_locks shows the projector's advisory key granted to an idle backend whose client is the pooler"
root_cause: wrong_api
resolution_type: test_fix
severity: high
tags: [pgbouncer, transaction-pooling, advisory-lock, session-state, browser-fixture, live-projector, pool-safe-sql, preview]
---

# A session advisory lock taken through the transaction pooler stays on an idle backend

## Problem

The capacity browser fixture paused the live projector by taking a session-level
advisory lock on its ordinary connection, and resumed it with `pg_advisory_unlock`.
In a worktree preview that connection goes through PgBouncer in transaction mode,
so the lock and the unlock ran on different PostgreSQL backends. The lock stayed on an idle pooled backend, the projector stopped, and
fixture cleanup failed in browser specs that had nothing to do with it.

## Symptoms

The browser-test worker observed these on the preview on 2026-12-13:

- From 10:28:57 CET `query_change_inbox` kept growing, to 8797 rows.
- `pg_locks` showed the key `hashtextextended('baander.query-change-projector', 0)`
  granted to backend pid 7096, which was idle and whose client was the pooler.
- From then on, every fixture `cleanup` answered `complete: false`, which failed
  many browser specs that never paused the projector.
- After the old fixture code ran again, the leaked lock turned up on four other
  idle pooled backends (pids 13029, 15810, 12395 and 14870).

## What Didn't Work

- The release looked correct. `projector(false)` and `close()` called
  `pg_advisory_unlock(...)`, but the pooler ran that call on whichever backend it
  lent for the transaction. PostgreSQL returns `false` and logs a warning when the
  calling session does not hold the lock. The fixture freed the result without
  reading it (`executeQuery(...)->free()`), so the failed unlock went unnoticed.
- The existing guard did not cover the fixture. `PoolSafeSqlConventionTest`
  already rejected `pg_advisory_lock` and other session-scoped SQL, but it scanned
  only `src`, `migrations` and `bin`. The session lock is older than the pooler.
  It entered the fixture on 2026-10-30 (`1fc309976`). Deployments moved behind
  PgBouncer on 2026-11-03 (`d13b4ba77`), and the guard arrived the same day
  (`336d60ff4`).

## Solution

`LiveCapacityFixture::projector()` now holds the projector's lock as a
transaction lock on a separate connection, whose transaction stays open until the
release. `releaseProjector()` rolls it back and closes it, and `close()` calls
`releaseProjector()`:

```php
// projector(true)
$pause = DriverManager::getConnection($this->connection->getParams());
$pause->beginTransaction();
$pause->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('baander.query-change-projector', 0))")->free();
$this->projectorPause = $pause;

// releaseProjector()
if ($pause->isTransactionActive()) {
    $pause->rollBack();
}
$pause->close();
```

The browser-test worker verified the fix with the stalled-projection test in
`ui/web/tests/e2e/live-updates/recovery.spec.ts`. It passed twice in a row, and
afterwards no advisory lock was held on the key and `query_change_inbox` was
empty.

`PoolSafeSqlConventionTest` now scans the browser fixtures together with the
application code. `BROWSER_FIXTURES` lists the PHP fixtures the web tests start
and the fixture files they load that share the connection. Another test fails when
a TypeScript file under `ui/web/tests` names, in a string literal, a PHP fixture
path that is missing from that list. Four fixtures run the same connect-time
`SET TIME ZONE 'UTC'` as `BaanderDriverMiddleware`, and each has a `SESSION_STATE`
entry under the same comment as that entry. In a scratch copy of the tree, the
widened test failed on the pre-fix fixture at the lock and unlock lines, and also
at its reviewed `SET TIME ZONE` line, because an allowance counts every session
construct in the file together. The completeness test failed on an extra fixture
reference, and the unwidened test passed on the pre-fix fixture.

## Why This Works

In transaction mode the pooler lends a server backend to a client for one
transaction. A session advisory lock belongs to the backend, not to the client, and
lasts until that backend unlocks it or ends. The pooler keeps the backend open and
lends it to other clients, so the lock outlives the fixture process.
`DoctrineLiveChangeProjector::project()` takes `pg_try_advisory_xact_lock` on the
same key and returns 0 when that fails, so the inbox stops draining. A session that
already holds an advisory lock gets it again at once, so only a projector
transaction that lands on the backend holding the leaked lock can project.

A transaction lock ends with its transaction. While the pause's transaction is
open, the pooler keeps that backend assigned to the pause's connection, so the lock
and its release run on the same backend. The pause needs its own connection
because the fixture keeps writing setup data on its main connection. An open
transaction there would leave those writes uncommitted and invisible to the
application under test. The cost is one server connection from the application
pool for as long as the pause lasts.

## Prevention

- Find out which database URL code runs with before it takes session state:
  session advisory locks, `SET` without `LOCAL`, `set_config(…, false)`, `LISTEN`,
  `PREPARE`, `WITH HOLD` cursors or temporary tables that outlive their
  transaction. A preview runs with `Pooler::urls()` when its release has a pooler
  image (`ComposeRuntime::databaseUrls()`), and `.env` names the pooler. PHPUnit
  connects directly, through `.env.test` and `compose.test.yaml`. The same session
  lock is safe in a PHPUnit race fixture and leaks in a browser fixture.
- To hold a lock across several fixture requests behind the pooler, open a separate
  connection, begin a transaction, take `pg_advisory_xact_lock`, and release it by
  rolling back and closing. The concurrent-imports learning below uses the same
  lock form for application code.
- When you add a browser fixture, add it to `BROWSER_FIXTURES` in
  `tests/Unit/Shared/Infrastructure/Doctrine/PoolSafeSqlConventionTest.php`,
  together with the fixture files it loads. The completeness test sees only the
  fixture paths a TypeScript test names in a string literal, not what those files
  include and not a path built at runtime.
- Some fixtures hold session locks on a direct connection on purpose. The
  `hold-*` modes of `tests/Fixtures/Worker/worker-command-check.php` run in the
  worker command drill, which gives the container a direct `DATABASE_URL`
  (`packages/baander-dev-qualification/src/Fixtures/Worker/Command.php`). The
  observer connection in `tests/Integration/Library/LibraryDiscoveryObservationTest.php`
  comes from `OUTBOX_TEST_DATABASE_URL`, which is direct too. Both would leak in
  the same way if they ran through the pooler.
- To find a leaked lock, list advisory locks with their backends and look for
  idle ones whose client is the pooler:

  ```sql
  SELECT l.pid, a.state, a.client_addr, a.state_change
  FROM pg_locks l JOIN pg_stat_activity a USING (pid)
  WHERE l.locktype = 'advisory' AND l.granted;
  ```

  A session lock lasts until its backend ends, so `pg_terminate_backend(pid)` on
  that backend releases it.

## Related Issues

- `docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`:
  the house pattern of transaction-scoped advisory locks inside an explicit
  transaction.
- `docs/solutions/best-practices/a-browser-check-closed-without-leaving-its-page-stays-the-playback-runner.md`:
  another case where state one browser check leaves behind fails later checks on
  the same instance.
- `CONCEPTS.md`, **Connection pooler**.
