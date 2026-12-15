---
title: A parent row's DELETE deadlocks with a writer that holds a child row and then locks the parent
date: 2026-12-15
category: runtime-errors
module: Account deletion (PartyAccountDeparture, TranscodeAccountDeletionLock) against Transcode writers
problem_type: runtime_error
component: database
related_components: [background_job]
symptoms:
  - "An account deletion fails with SQLSTATE[40P01] deadlock detected while a media worker persists under its ownership of one of the user's transcodes"
  - "The deadlock CONTEXT names a cascade statement, such as DELETE FROM ONLY transcode_runtime_state WHERE $1 OPERATOR(pg_catalog.=) session_id, not a statement the deletion code wrote"
  - "An account deletion fails with 40P01 while the same user opens a disc menu that replaces an open one"
root_cause: concurrency
resolution_type: code_fix
severity: high
framework_version: postgresql 18
tags: [postgresql, deadlock, 40p01, on-delete-cascade, referential-actions, lock-order, row-locks, account-deletion, transcode, disc-menu]
---

# A parent row's DELETE deadlocks with a writer that holds a child row and then locks the parent

## Problem

Deleting a user's row cascades into the Transcode tables: the user's sessions, jobs and disc menu
sessions, and from the sessions and jobs their runtime rows and control receipts. Two writers lock
in the opposite direction, child before parent. A media worker holds a runtime row `FOR UPDATE`
and then updates its job or session. The user's own disc menu open holds the menu it replaces and
then inserts a new menu, whose foreign key takes `FOR KEY SHARE` on the user's row. Each forms a
lock cycle with the deletion, and in every reproduction PostgreSQL aborted the deletion with 40P01.

## Symptoms

`tests/Integration/AccountDeletionTranscodeLockTest.php` reproduces both. Before the first fix, on
`4c635f7fe`, both worker writes (a job update and a session update) failed, 2 of 2, with:

```text
SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected
DETAIL:  Process A waits for ShareLock on transaction X; blocked by process B.
Process B waits for ShareLock on transaction Y; blocked by process A.
CONTEXT:  while deleting tuple (0,2) in relation "transcode_runtime_state"
SQL statement "DELETE FROM ONLY "<schema>"."transcode_runtime_state" WHERE $1 OPERATOR(pg_catalog.=) "session_id""
```

On `9effe284c`, which locks the runtime rows, sessions and jobs but not the menus, both disc menu
shapes failed, 2 of 2, with 40P01 and `CONTEXT: while deleting tuple (0,1) in relation
"disc_menu_sessions"`, in `DELETE FROM ONLY ... "disc_menu_sessions" WHERE $1
OPERATOR(pg_catalog.=) "owner_user_id"`.

## What Didn't Work

- **Reading the cascade as depth first.** In a depth-first reading the DELETE removes a job and
  then the job's runtime row before it moves on, and locking the jobs first looks safe. The job
  update case disproves it: the worker waited on the job row, which the deletion had already
  deleted, while the deletion waited in the runtime cascade keyed by `session_id`, two levels down.
- **Locking the runtime rows through the user's jobs only.** The user's session can hold another
  user's job, and the cascade reaches that job's runtime row through
  `transcode_runtime_state.session_id`. With either branch of the runtime lock removed, the lock coverage test failed on exactly the rows that branch
  reaches.
- **Locking each table in its own statement in ID order (all runtime rows, then all menus).** The
  shape where the user's menu sorts before a session that gives way still failed, 1 of 6 tests,
  with 40P01 `while locking tuple (0,1) in relation "disc_menu_sessions"`. A start or menu open
  (`TranscodeSessionShare::lockInSessionOrder`) locks the user's sessions and menus that give way in
  one session ID order across both kinds, so the deletion has to interleave the two tables the same
  way.

## Solution

`PartyAccountDeparture::deleteAccount` calls Shared's `AccountDeletionCascadeLockInterface`, which
`TranscodeAccountDeletionLock` implements. The call comes after `lockPartiesOf`, because a
transcode start locks its party first, and before any write, because deleting the rooms' ended
parties sets the party columns of transcode sessions and jobs to null. It locks, `FOR UPDATE`:

1. the user's runtime rows and disc menus, one row at a time, from one read ordered by session ID
   (a runtime row at the ID of its session);
2. the user's sessions and the sessions on the user's jobs, in one statement in ID order;
3. the user's jobs, in one statement in ID order.

```php
private const string HELD_IN_SESSION_ORDER = 'SELECT runtime.session_id AS position, runtime.job_id FROM transcode_runtime_state runtime'
    . ' WHERE runtime.job_id IN (' . self::USER_JOBS . ')'
    . ' OR runtime.session_id IN (SELECT session.id FROM transcode_sessions session WHERE session.user_id = :user)'
    . ' UNION ALL SELECT menu.id, NULL FROM disc_menu_sessions menu WHERE menu.owner_user_id = :user'
    . ' ORDER BY position';
```

The runtime, session and job part landed as `9effe284c`. The disc menus and the merged session ID
order are a follow-up change, pending review when this was written. With it, the test file passes,
6 tests and 62 assertions: the worker writes, both menu shapes, the coverage test and the catalog
guard.

## Why This Works

Two PostgreSQL behaviors make the cascade lock parents before their descendants:

- The `DELETE` of the user's row locks that row before any referential action runs. A concurrent
  `INSERT` into any table with a foreign key to `users` takes `FOR KEY SHARE` on that row, so it
  waits for the deletion.
- The referential actions on `users` are `AFTER` triggers. Each runs its cascade statement through
  SPI with `fire_triggers` false, which, per PostgreSQL's `spi.c`, postpones the `AFTER` triggers
  that statement queues to the end of the outer query. So every direct cascade of `users` runs
  first, in trigger name order, and each takes its rows' locks; only then do the grandchild
  cascades run, such as runtime rows by `session_id` and by `job_id`.

A writer that holds a child row and then needs its parent, or any row the cascade reaches earlier,
waits on the deletion, while the deletion's later cascade waits on the writer's child row. When the
deletion locks the child rows first, in the writers' order, it waits for the first row a writer
holds and holds nothing that writer needs. The writer commits, and the deletion goes on.

## Prevention

- `AccountDeletionTranscodeLockTest` holds the race cases, a `NOWAIT` coverage test of which rows
  the lock takes and leaves, and a catalog guard. The guard lists every cascade path from `users`
  into the Transcode and disc menu tables and every foreign key into them from another table, so a
  new path fails the test until the lock and this list cover it.
- When adding an `ON DELETE CASCADE` key below `users`, or a writer that holds a cascaded row and
  then updates its parent or inserts a row that refers to the user, extend the deleter's lock in
  that writer's order.
- When writers lock two tables in one interleaved order, lock them one row at a time from one
  ordered read. PostgreSQL refuses `FOR UPDATE` on a `UNION`, so no single statement can.

## Related Issues

- [Two references to pg_locks read two lock-table snapshots](../developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md):
  how these race tests observe which row a child connection waits on.
- [Doctrine refuses a flush after the database cascaded a delete](doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md):
  a different problem with the same cascades, in Doctrine's unit of work.
- The Account Departure section of `docs-book/part-2-developer-guide/contexts/party.md` states
  the deletion's full lock order.
