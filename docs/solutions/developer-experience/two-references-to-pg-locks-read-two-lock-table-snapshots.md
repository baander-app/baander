---
title: Two references to pg_locks in one query read two lock-table snapshots, so a lock observer can pair a wait with no tuple lock
date: 2026-12-15
category: developer-experience
module: Lock-race tests that observe a child's wait through pg_locks (tests/Integration, tests/Fixtures/*Race.php)
problem_type: test_failure
component: testing_framework
symptoms:
  - "A race test that asks which row a child connection waits on intermittently reads the wait as `transactionid` with no row, and fails an assertion that expected a table and ID such as `party_sessions <id>`"
  - "The same test passes alone and fails now and then in combined runs with other race tests"
root_cause: wrong_api
resolution_type: test_fix
severity: medium
tags: [postgresql, pg-locks, pg-lock-status, lock-observer, race-tests, flaky-test, tuple-lock, multixact]
---

# Two references to pg_locks in one query read two lock-table snapshots, so a lock observer can pair a wait with no tuple lock

## Problem

`pg_locks` is a view over the function `pg_lock_status()`, and every reference to the view in a
query calls the function again. A lock-observation query that joins `pg_locks` twice, once for
the child's ungranted lock and once for the tuple lock it holds on the row version it waits for,
therefore compares two different moments of the lock table. A waiter caught between taking its
tuple lock and starting its `transactionid` wait (or the reverse) appears in one read and not in
the other.

Batch two's Party U8 (commit `d4cf992a6`) hit this in the new
`tests/Integration/PartyDeletionLockOrderTest.php`. Its first observer used this shape:

```sql
SELECT waiting.locktype, relation.relname AS row_table, format('(%s,%s)', tuple.page, tuple.tuple) AS row_version
FROM pg_stat_activity activity
JOIN pg_locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
LEFT JOIN pg_locks tuple ON tuple.pid = activity.pid AND tuple.locktype = 'tuple'
LEFT JOIN pg_class relation ON relation.oid = tuple.relation
WHERE activity.application_name = ?
LIMIT 1
```

In combined runs with `PartyJoinRaceTest`, `PartyMembershipSerializationTest` and
`SuperAdminRemovalRaceTest`, two of its tests each failed once: the deletion was read as waiting
on `transactionid` instead of on the party row. A diagnostic variant that also selected
`left(activity.query, 60)` and the application names of `pg_blocking_pids(activity.pid)` caught
one such poll: the child was in `DELETE FROM users WHERE id = $1`, blocked by the test's gate
connection, and the same result had no tuple-lock row for it. These are the worker's runs; their
receipts were not kept.

## Solution

Read the lock table once and join that one read twice. The first landed observer
(`PartyDeletionLockOrderTest::awaitWaitOrExit()`, since moved into
`tests/Fixtures/Shared/BlockedLockWait::read()`) did this:

```sql
WITH locks AS MATERIALIZED (SELECT * FROM pg_locks)
SELECT waiting.locktype, relation.relname AS row_table, format('(%s,%s)', tuple.page, tuple.tuple) AS row_version
FROM pg_stat_activity activity
JOIN locks waiting ON waiting.pid = activity.pid AND NOT waiting.granted
LEFT JOIN locks tuple ON tuple.pid = activity.pid AND tuple.locktype = 'tuple'
LEFT JOIN pg_class relation ON relation.oid = tuple.relation
WHERE activity.application_name = ?
LIMIT 1
```

It runs `SELECT pg_stat_clear_snapshot()` before each poll, so `pg_stat_activity` is current, and
resolves the row version to an ID with `SELECT id FROM <row_table> WHERE ctid = CAST(? AS tid)`.
`MATERIALIZED` keeps the planner from inlining the CTE back into two scans.

`BlockedLockWait` also asks `pg_blocking_pids()` who holds the lock. That function reads the
lock table separately from the CTE, so one poll can pair a wait that just ended with the
blockers of the next one; the observer accepts a wait only when two consecutive polls show it
on the same lock.

After the change the worker reported three combined runs of the four race files, each OK
(10 tests, 85 assertions) and (11 tests, 111 assertions). The lead's run of
`PartyDeletionLockOrderTest` with `PartyAccountDepartureTest`, `PartyJoinRaceTest`,
`PartyMembershipSerializationTest`, `SuperAdminRemovalRaceTest`, `PartyOwnershipPersistenceTest`,
`PartyRecapTest` and `PartyHistoryTest` in disposable stacks passed (48 and 30 tests OK), and so
did the file alone (4 tests OK).

## Why This Works

One materialized read is one call of `pg_lock_status()`, so the child's ungranted lock and its
tuple lock come from the same moment of the lock table. A pair that looks mismatched in that read
is a real state of the waiter, not an artefact of two reads.

A waiter can still hold no tuple lock while it waits, and the observer keeps that case: it
answers the bare `locktype` when no tuple row joins. The worker's reading of PostgreSQL's
`heap_delete()` (heapam.c) gives one such case. When the deleting transaction is itself a member
of the row's multixact, for example its own `FOR NO KEY UPDATE` beside another transaction's
`FOR KEY SHARE`, it skips `heap_acquire_tuplock()` and waits in `MultiXactIdWait()` on the other
members' transaction IDs. This was observed only with the racy two-reference query, which may also
have contributed, and the reasoning comes from reading the source, not from a test; treat it as a
lead, not a fact.

## Prevention

- In a query that correlates locks, reference `pg_locks` once, through
  `WITH locks AS MATERIALIZED (SELECT * FROM pg_locks)`, and join `locks` as often as needed.
- Do not treat a wait without a tuple-lock row as impossible: answer the lock type and let the
  assertion decide.
- `tests/Fixtures/Catalog/DiscJudgingRace.php` joins `pg_locks` twice with inner joins inside a
  polling loop, so a mismatched pair returns no row and the loop polls again; it is not wrong
  today, but it is the shape a new race test should not copy with a `LEFT JOIN`.
- Recommended check, not written: a convention test over `tests/` that fails on a SQL string
  referencing `pg_locks` more than once, naming the materialized form as the fix. It would need
  `DiscJudgingRace` moved to the single-read form or listed as an exception.

## Related Issues

- `docs/solutions/best-practices/a-session-advisory-lock-through-the-transaction-pooler-stays-on-an-idle-backend.md`
  also observes locks through `pg_locks`.
