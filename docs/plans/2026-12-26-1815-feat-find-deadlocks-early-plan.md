---
title: Find deadlocks early - Plan
type: feat
date: 2026-12-26
topic: find-deadlocks-early
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Find deadlocks early - Plan

## Goal Capsule

- **Objective:** Saving what a member watched no longer deadlocks with the deletion of their account, the backend suite reports lock orders that can deadlock before two transactions meet, and administrators see how many deadlocks the database has counted.
- **Means:** One account lock before every viewing write (KTD1), a recorder in the test kernel whose results the runner's merge step checks (KTD4 to KTD8), and a database section in the server diagnostics (KTD9).
- **Authority:** The owner asked for all three on 26 December 2026. Requirements govern behavior, KTDs govern the mechanism, units override neither.
- **Execution profile:** Two landings on `master`: U1, then U2 to U4. The implementing agent runs the checks, the code review and the landings.
- **Stop conditions:** Stop and report if a viewing or playback write needs a row that an account deletion locks before it deletes the account (KTD1). Stop and report if the recorder makes a stack lane more than 5 % slower after its obvious costs are removed. If more than 60 conflicts remain after the small fixes of U3, land the check for the conflicts that have an account deletion on one side, and put the count of the others on the roadmap.

## Product Contract

### Summary

Viewing writes lock the member's account first.
The backend suite records in which order each transaction locks rows of which tables and fails when two transactions can wait for each other, unless a tracked list gives the reason.
The server diagnostics show the database's own count of deadlocks.

### Problem Frame

An account deletion locks the account, then rows it collects early, such as parties, transcodes, plays, loves, ratings and downloads, then deletes the account, which cascades into every other row of the member.
A transaction that holds such a row and then waits for the account deadlocks with it.
A race test on 26 December 2026 showed this for `WatchedMarkMove`: the deletion ended with 40P01.
Deadlocks of this kind were found one pair at a time, by a review or by a race test written for that pair.
`baander.test` has counted none in 10.5 million commits, so they are rare, and nothing would show an administrator the first one.

### Requirements

**Viewing writes**

- R1. An account deletion and a transaction that writes the member's watched marks, resume positions, series progress or playback session both complete, whichever starts first.
- R2. A write for a member whose account is gone is refused as it is today for a member that does not exist. A party's history leaves that member out and records the others.

**The check**

- R3. A run of the backend suite fails when two recorded transactions lock rows of two tables in opposite orders with modes that conflict, and names both transactions, the tables and the modes.
- R4. A tracked list accepts a conflict between two named transactions on two tables, with a reason. Another transaction with the same order still fails. An entry that a complete run no longer needs fails that run.
- R5. The check finds the watched-mark deadlock when U1 is taken out.
- R6. The check runs in the existing backend run, locally and in CI, and needs no second run.

**The counter**

- R7. Administrators see the number of deadlocks and of transactions the database has counted, and since when, in the server diagnostics and with `app:server:stats`.

### Acceptance Examples

- AE1. **Covers R1.** Given a member who marks an episode as watched, when their account is deleted between the write of the mark and of the position, then the mark is stored, the deletion waits, and afterwards both are gone.
- AE2. **Covers R3, R4.** Given a transaction that locks a play and then an album and another that locks an album and then a play, when the suite runs, then it fails and names both. When the list accepts these two with a reason, then it passes, and a third transaction with the first one's order fails it again.

### Scope Boundaries

- The item and album deletion orders that the roadmap names beside this one. The check decides whether they are real, and the roadmap keeps what it finds open.
- Advisory locks, locks on whole tables, and waits for a unique key.
- Alerts, history and charts of the counter.
- Automatic retries of a transaction that a deadlock ended.

## Planning Contract

### Key Technical Decisions

- KTD1. **Viewing and playback writes lock the account first, `FOR KEY SHARE`.** The account deletion first takes `FOR NO KEY UPDATE` on the account, which passes that mode, then collects rooms, parties, downloads, transcodes, plays, loves and ratings, and then waits at its `DELETE` until the writer ends. That is safe for a writer that needs none of the collected rows, and none of these writers does. It is the mode `ViewingMemberLock` has. `FOR SHARE` would also hold back the `FOR NO KEY UPDATE` of a sign-in and a token refresh, which give up after three seconds, while an import that moves marks holds the accounts for its whole transaction. A writer that needs a collected row takes `FOR SHARE` or `FOR NO KEY UPDATE`, as party joins and administrators' setting changes do. The rule in `AGENTS.md` says which mode is for which case.
- KTD2. **The title keeps two writers of one member apart.** `WatchableTitleLookup` locks the series or movie `FOR UPDATE` before a viewing write, so two writers that share a mark take turns, whatever order they write marks and positions in. Their orders stay as they are. The deletion takes no title, which is why the account lock is needed.
- KTD3. **Where the accounts are locked.** `SetWatchedHandler` and `RecordVideoProgressHandler` lock the account as their first statement. `RecordPartyHistoryHandler` locks each member before that member's marks. `WatchedMarkMove` locks the members of the rows it moves in ID order, after the series lock and before the first of these rows. `PlaybackStore::lockSession()` locks the account after its advisory lock and before the session row.
- KTD4. **Receiver grants follow the session.** `ReceiverPlaybackGrantCoordinator::issue()` locks a destination before the session, so the account would come after a row the cascade reaches; it calls `lockSession()` first instead. Both renewals lock the grant and then the session without the account. They lock the account first, the renewal by token after reading the grant's owner without a lock.
- KTD5. **The recorder is a DBAL middleware.** In the test kernel it sits outside the test bundle's transaction wrapper, so it sees the application's own transactions. The fixture factories that build connections without the kernel get it too, because about 113 integration test files use them and some writers are tested nowhere else. Tables are resolved by name in the migrated schema. A transaction that no frame in `src/` opened is left out.
- KTD6. **What a statement locks.** `SELECT … FOR` locks the tables it names in its mode. `UPDATE` and `ON CONFLICT DO UPDATE` take `FOR NO KEY UPDATE`, or `FOR UPDATE` when they set a column of a plain unique index, and `FOR KEY SHARE` on the parent of a foreign key column they set. An insert takes `FOR KEY SHARE` on its parents. `DELETE` takes `FOR UPDATE` and what its cascades and `SET NULL` actions reach. The tables one `DELETE` reaches count as locked in any order, because that order follows trigger names that differ between installations. A map names the tables each trigger function locks, and a trigger function it does not name fails the run. A new row is not counted as locked, because no other transaction can wait for it except through a unique key.
- KTD7. **When two orders conflict.** Transaction X holds A and wants B, transaction Y holds B and wants A, and PostgreSQL's row lock modes conflict on both tables. A table that both locked before in conflicting modes keeps the pair apart only when A and B both belong to its rows, that is, when a cascade from it reaches them. An account does so for viewing rows, and not for a party that several accounts share. Rows of different owners in such tables remain a blind spot. The check compares tables, not rows, so it can report two transactions that never touch the same rows; the tracked list is for those.
- KTD8. **The runner's merge step checks.** Each lane writes its distinct orders beside its other reports, and `finalize`, which already joins the lanes locally and the shards in CI, compares them with `tests/Fixtures/LockOrder/accepted.json`. An entry names both tables, both openers by class and method, and the reason. A run of selected files checks what it recorded and skips the rule on unneeded entries.
- KTD9. **The counter goes into the server diagnostics.** They already have a Redis section, an admin page and `app:server:stats` as counterpart. A `database` section reads one row of `pg_stat_database`.

### Assumptions

- The first complete run reports pairs that exist today. A pair that can deadlock and has a small fix is fixed in U3. One that needs its own design goes to the roadmap and into the list with that reason. The list starts with every conflict judged, so new ones fail from the first day.

### Risks

- **One more statement in each progress report.** It reads the account by its primary key. The preview measures the report before and after.
- **A list that only grows.** R4 removes entries nobody needs, and each has to give a reason that a reviewer can check.
- **Blind spots.** Advisory locks, unique keys and rows of different owners (KTD7) are not seen. Statements the reader cannot parse are counted and named in the artifact.

## Implementation Units

### U1. Lock the account before viewing and playback rows

- **Goal:** R1 and R2 hold.
- **Requirements:** R1, R2; KTD1, KTD2, KTD3, KTD4
- **Dependencies:** none
- **Files:** modify `SetWatchedHandler.php`, `RecordVideoProgressHandler.php` and `RecordPartyHistoryHandler.php` in `src/Activity/Application/CommandHandler/`, `src/Activity/Infrastructure/Doctrine/WatchedMarkMove.php`, `src/Session/Infrastructure/Doctrine/PlaybackStore.php`, `src/Session/Application/Service/ReceiverPlaybackGrantCoordinator.php` with its grant store and port, `AGENTS.md`, `ROADMAP.md`; test `tests/Integration/AccountDeletionViewingLockTest.php`, a race test of the playback session beside it, and the unit tests of the handlers
- **Patterns to follow:** `ReportEpisodeCreditsHandler`, `EpisodeCreditsRace`, `RacesAccountDeletion`.
- **Test scenarios:**
  - Covers AE1. The deletion starts between the first and the second write of `SetWatchedHandler`, waits at the account, and both complete.
  - The same for `RecordVideoProgressHandler`, `RecordPartyHistoryHandler` with a video, `WatchedMarkMove` with two members of whom one is deleted, a playback session operation, the issue of a receiver grant and both renewals.
  - A write that waited for the deletion is refused with the error a missing member gets.
  - A party's history with a member who is gone records the others.
- **Verification:** Each race fails with 40P01 without the lock of its writer.

### U2. Record the lock orders

- **Goal:** A backend run writes the orders its transactions took.
- **Requirements:** R3, R6; KTD5, KTD6
- **Dependencies:** U1
- **Files:** create the middleware, the statement reader and the catalog reader in `tests/Support/LockOrder/` with the map of trigger functions; modify the test section of `config/services.yaml`, the fixture factories that build connections, `packages/baander-dev-ci/src/Backend/Runtime.php` for the lane report; test `tests/Unit/Support/LockOrder/` and `tests/Integration/LockOrderRecorderTest.php`
- **Approach:** The reader keeps what a statement text locks, so each distinct text is read once. A transaction with a known sequence of texts adds nothing. The opener's class and method are looked up only for a new sequence.
- **Test scenarios:**
  - Each statement form of KTD6 yields its tables and modes, among them an ORM lock with an alias, a common table expression that deletes, and `FOR UPDATE OF`.
  - An update of a foreign key column yields its parent, and one of `users.email` the stronger mode.
  - A delete of an account yields the tables its cascades reach in the migrated schema.
  - A write to an episode yields what its triggers lock, and a trigger function without an entry fails.
  - A rolled-back transaction is recorded, a savepoint keeps its locks, and a statement outside a transaction is not recorded.
  - A lock taken again in a stronger mode counts as a new lock.
- **Verification:** The time of one stack lane with and without the recorder, on a quiet machine.

### U3. Check the orders

- **Goal:** Conflicting orders fail the run.
- **Requirements:** R3, R4, R5, R6; KTD7, KTD8
- **Dependencies:** U2
- **Files:** create the check in `packages/baander-dev-ci/src/Backend/LockOrders.php` and `tests/Fixtures/LockOrder/accepted.json`; modify `scripts/backend-test-runner.php`, the [testing guide](../../docs-book/part-2-developer-guide/testing/README.md), `ROADMAP.md`; test in `packages/baander-dev-ci/tests/`
- **Test scenarios:**
  - Covers AE2. Two transactions with opposite orders are reported with their openers, tables and modes, and an accepted pair is not.
  - Modes that pass each other are not reported, among them `FOR KEY SHARE` against `FOR NO KEY UPDATE`.
  - An account locked before by both keeps two viewing tables apart, and does not keep a party join and the deletion of its host apart.
  - Two tables that one delete reaches conflict with a transaction that takes them one after the other.
  - An accepted conflict does not cover a third transaction with the same order.
  - Orders recorded in different lanes are compared.
  - An entry that a complete run does not need fails; a run of selected files ignores it.
- **Verification:** With U1 reverted, a run of the viewing and account tests reports the watched marks. The complete suite passes with the list.

### U4. Show the counter

- **Goal:** Administrators see the database's deadlocks.
- **Requirements:** R7; KTD9
- **Dependencies:** none
- **Files:** modify `src/Shared/Infrastructure/Swoole/ServerDiagnostics.php`, `src/Shared/Interface/Console/ServerStatsCommand.php`, `src/Shared/Interface/Controller/ServerStatsControllerWithCoroutines.php`, `openapi.json`, `ui/web/src/features/admin/api/server-stats-api.ts`, `ui/web/src/features/admin/pages/ServerDiagnosticsPage.tsx`; create `ui/web/src/features/admin/components/diagnostics/DatabaseCard.tsx`; docs `docs-book/part-1-operator-guide/operations/health-and-metrics.md` and the page of `app:server:stats`
- **Patterns to follow:** the Redis section and `RedisCard`.
- **Test scenarios:**
  - The route and the command give the count of deadlocks, of transactions and the time of the last reset, which can be missing.
  - A database that does not answer gives the section with its error, and the other sections stay.
  - The card shows zero as zero and says since when it counts.
- **Verification:** On the preview, a provoked deadlock raises the number on the page.

## Verification Contract

| Check | Applies to |
|---|---|
| `php scripts/test.php run backend` with the test files of the unit | U1 to U4 |
| The whole backend suite before each landing, the whole web suite before the second | all |
| `make phpstan`, `composer check:imports`, Deptrac, the OpenAPI export, the tooling suite | all |
| The progress report's time on the preview before and after | U1 |
| The recorder's cost on one stack lane | U2 |
| Chromium and Firefox against the preview: the diagnostics page | U4 |

## Definition of Done

- Every requirement has a passing test that names its behavior, and every race fails without its lock.
- The check has run over the complete suite in CI once and passed there.
- The plan file is removed and the roadmap narrowed by the commit that lands the last unit.
- No code of an abandoned attempt stays in the diff.
