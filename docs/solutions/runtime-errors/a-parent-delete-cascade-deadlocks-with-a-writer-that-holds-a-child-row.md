---
title: A parent row's DELETE deadlocks with a writer that holds a child row and then locks the parent
date: 2026-12-15
last_updated: 2026-12-17
category: runtime-errors
module: Account deletion (PartyAccountDeparture, TranscodeAccountDeletionLock) against Transcode writers and against catalog merges that move loves (LoveStore)
problem_type: runtime_error
component: database
related_components: [background_job]
symptoms:
  - "An account deletion fails with SQLSTATE[40P01] deadlock detected while a media worker persists under its ownership of one of the user's transcodes"
  - "The deadlock CONTEXT names a cascade statement, such as DELETE FROM ONLY transcode_runtime_state WHERE $1 OPERATOR(pg_catalog.=) session_id, not a statement the deletion code wrote"
  - "An account deletion fails with 40P01 while the same user opens a disc menu that replaces an open one"
  - "In a worker's red run, AlbumMergeRaceTest failed with 'The merge holds no lock on the member's row. Failed asserting that true is false.' when the merge moved loves with an INSERT ... ON CONFLICT DO NOTHING"
root_cause: concurrency
resolution_type: code_fix
severity: high
framework_version: postgresql 18
tags: [postgresql, deadlock, 40p01, on-delete-cascade, referential-actions, lock-order, row-locks, account-deletion, transcode, disc-menu, catalog-merge, love, for-key-share, ri-fkey-fk-upd-check-required, insert-on-conflict, savepoint, unique-violation, read-committed]
---

# A parent row's DELETE deadlocks with a writer that holds a child row and then locks the parent

## Problem

Deleting a user's row cascades into the Transcode tables: the user's sessions, jobs and disc menu
sessions, and from the sessions and jobs their runtime rows and control receipts. Two writers lock
in the opposite direction, child before parent. A media worker holds a runtime row `FOR UPDATE`
and then updates its job or session. The user's own disc menu open holds the menu it replaces and
then inserts a new menu, whose foreign key takes `FOR KEY SHARE` on the user's row. Each forms a
lock cycle with the deletion, and in every reproduction PostgreSQL aborted the deletion with 40P01.

A catalog merge meets the same deletion through the love tables. Each of `song_loves`,
`album_loves`, `artist_loves` and `movie_loves` has the primary key (item, `user_id`) and foreign
keys to the item and to `users`, both `ON DELETE CASCADE`. An album merge, its fold of a duplicate
song and an artist merge move the source item's loves to the target inside the merge's
transaction. A move that deletes the source's loves and inserts them for the target holds the
deleted rows and then takes `FOR KEY SHARE` on each moved member's row: the child-then-parent order
above. The merge moves them with an update instead, which takes no lock on the member's row.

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

An insert in the love move showed up as a held lock, not a deadlock.
`tests/Integration/AlbumMergeRaceTest.php` lets the merge move a member's loves and, before the
merge commits, has another session try to lock the member's `users` row `FOR UPDATE NOWAIT`. The
worker who wrote the love tables reported a red run of that test, before commit `a2ff81057`
landed, with the move rewritten as one insert:

```sql
WITH moved AS (DELETE ... RETURNING ...) INSERT ... SELECT ... ON CONFLICT DO NOTHING
```

The probe found the row locked:

```text
The merge holds no lock on the member's row.
Failed asserting that true is false.
```

The test makes that assertion before it starts the account deletion, so the run never reached a
deadlock.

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
- **Moving a merge's loves with one insert.** The insert shown under Symptoms moves the loves in
  one statement, and `ON CONFLICT` keeps the target's love of a member who loves both items. Its
  foreign-key check takes `FOR KEY SHARE` on each moved member's `users` row, in a transaction that
  holds the member's deleted love rows, which the deletion's cascade has to delete. The worker
  judged that this sets up a deadlock with an account deletion that cascades through other tables
  first. The red run showed the lock, not the deadlock. When this was written, the Favorites
  context's `AlbumFavoriteMerge` still moved favorites this way, and the ROADMAP's "Artist merges"
  item recorded its lock order as the one that deadlocks with account deletion.

## Solution

The cycle can be broken at either end. For the Transcode writers, the deletion locks their rows
first; for the love tables, the merge never locks the member's row.

### The deletion locks the Transcode rows in the writers' order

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

### The merge moves loves without locking the member

`LoveStore::move()` (`src/Activity/Infrastructure/Doctrine/LoveStore.php`) runs in the merge's
transaction. `AlbumActivityMerge` calls it from `merge()` for the album and from `foldSong()` for a
duplicate song, and `ArtistActivityMerge` from `merge()` for the artist. It runs two statements in
a savepoint and inserts nothing:

```php
$connection->executeStatement(
    "DELETE FROM {$table} moved WHERE moved.{$column} = :source"
    . " AND EXISTS (SELECT 1 FROM {$table} kept WHERE kept.{$column} = :target AND kept.user_id = moved.user_id)",
    $ids,
);
$connection->executeStatement("UPDATE {$table} SET {$column} = :target WHERE {$column} = :source", $ids);
```

The delete removes the source's love of each member who also loves the target, so that member
keeps the target's love and its time. The update points the remaining loves at the target.

The savepoint is for a member who loves the target while the merge runs. Under READ COMMITTED the
delete's snapshot misses a love of the target that another session has stored and not committed.
The update then waits for that session's transaction at the primary key and, once it commits, fails
with 23505 on `<table>_pkey`. `move()` rolls back to the savepoint and runs both statements again;
the delete now sees the committed love, and the member ends with one love of the target, at the
other session's time. `move()` makes at most three attempts (`MOVE_ATTEMPTS`), and each retry needs
another love of the target committed while the move waited. In the worker's red run with a single
attempt, the merge failed with 23505.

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

The merge relies on a third behavior: which foreign-key checks an `UPDATE` queues. PostgreSQL's
`RI_FKey_fk_upd_check_required` (`ri_triggers.c`) skips the check of a key whose columns the update
leaves unchanged, unless the current transaction created the old row. An `INSERT` has no such
exemption. The move's update changes the item column, so the item's key is still checked, against a
target row the merge has already locked. It leaves `user_id` as it is, so nothing locks the
member's row. A row this transaction changed before, as the docblock of `LoveStore::move()` puts
the exception, is checked again.

The worker's race tests showed what that leaves the deletion. After both statements, inside the
merge's transaction, another session's `SELECT ... FOR UPDATE NOWAIT` on the member's `users` row
succeeds. A `DELETE` of that row then waits on the merge's transaction ID, at the love rows its
cascade deletes, and completes after the merge commits, with no 40P01. The deletion holds the
member's row, and the merge never asks for it.

## Prevention

- `AccountDeletionTranscodeLockTest` holds the race cases, a `NOWAIT` coverage test of which rows
  the lock takes and leaves, and a catalog guard. The guard lists every cascade path from `users`
  into the Transcode and disc menu tables and every foreign key into them from another table, so a
  new path fails the test until the lock and this list cover it.
- When adding an `ON DELETE CASCADE` key below `users`, or a writer that holds a cascaded row and
  then updates its parent or inserts a row that refers to the user, extend the deleter's lock in
  that writer's order, or change the writer so that it never locks the user's row. An `UPDATE`
  that leaves the user column as it is, on a row this transaction has not written, takes no lock
  on the user's row; an `INSERT` takes `FOR KEY SHARE`, with or without `ON CONFLICT`.
- To move child rows to another parent, delete the source rows that would collide with the
  target's on the key, then update the parent column, in a savepoint retried on the primary key's
  23505, as `LoveStore::move()` does. In `AlbumMergeRaceTest`,
  `testAnAccountDeletionWaitsForAMergeThatMovedTheMembersLovesAndBothComplete` asserts that the
  merge holds no lock on the member's row, and
  `testAMemberWhoLovesTheTargetWhileTheMergeMovesTheirLoveOfTheSourceEndsWithOneAndTheMergeCompletes`
  covers the retry; `ArtistMergeRaceTest` has the same love race for the artist merge.
  `LoveSetRaceTest` shows the insert side: a love's `INSERT` waits for a deletion that holds the
  member's row, and the store then reports the member gone. These tests wait for the blocked
  session through `tests/Fixtures/Shared/BlockedLockWait.php`, which counts a wait only when
  `pg_blocking_pids()` names the session that holds the lock.
- When writers lock two tables in one interleaved order, lock them one row at a time from one
  ordered read. PostgreSQL refuses `FOR UPDATE` on a `UNION`, so no single statement can.

## Related Issues

- [Two references to pg_locks read two lock-table snapshots](../developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md):
  how these race tests observe which row a child connection waits on.
- [Doctrine refuses a flush after the database cascaded a delete](doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md):
  a different problem with the same cascades, in Doctrine's unit of work.
- [Concurrent imports find or create catalog identities under sorted advisory locks](../architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md):
  why a READ COMMITTED statement after a wait sees what the other session committed, and why
  `FOR NO KEY UPDATE` on a parent row leaves its children's inserts alone.
- The Account Departure section of `docs-book/part-2-developer-guide/contexts/party.md` states
  the deletion's full lock order.
