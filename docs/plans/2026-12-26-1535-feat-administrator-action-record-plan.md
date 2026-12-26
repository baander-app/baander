---
title: A record of administrator actions - Plan
type: feat
date: 2026-12-26
topic: administrator-action-record
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# A record of administrator actions - Plan

## Goal Capsule

- **Objective:** A super admin can look up which administrator ended a party, removed a member, deleted a room, cleared a rate limiter, changed a member's setting or edited a person, and when.
- **Means:** Each of these actions stores one row in PostgreSQL, which Auth keeps and shows (KTD1, KTD2).
- **Authority:** Requirements govern behavior, KTDs govern the mechanism, units override neither.
- **Execution profile:** One landing on `master`, one commit per unit, in order. The implementing agent runs the checks, the code review and the landing.
- **Stop conditions:** Stop and report if a record cannot share the transaction of a party, room, setting or person change without changing what that action does today.

## Product Contract

### Summary

Six administrator actions that were only logged are stored in the database as well.
Super admins read them on a new tab of the Security page, through an API route and with a console command.
A record is kept for one year.

### Problem Frame

Production logs errors only since 26 December 2026.
The records of who did these six actions are log entries at `notice` and `info`, so a production server keeps them nowhere by default.
On a server with several administrators, nobody can tell afterwards who ended a member's party or changed their setting.

### Requirements

**What is recorded**

- R1. A record is stored when an administrator, or a console command, ends a running party, removes a user from a party, deletes a party room, clears one or all rate limiters, changes or resets a user's setting, or changes a person of the catalog.
- R2. A record names the action, its time, the acting administrator or the console, the affected user if there is one, the public ID of the affected party, room or person, and its details. The affected user of an ended party is its host at that moment, and that of a deleted room its owner. Accounts are named only as the actor and the affected user, never in the details.
- R3. The same action through the host's, the room owner's or the user's own route stores no record. An administrator who acts through an admin route or a command is recorded, also when the party, the room or the account is their own.
- R4. A party, room, setting or person change and its record are both stored or neither is.
- R5. A cleared rate limiter stays cleared when its record cannot be stored. The failure is logged as an error with the administrator and the limiters.

**Reading**

- R6. Only super admins read the records: newest first, in pages, on the Security page and at an API route. `app:admin-action:list` shows the same on the console.
- R7. No route or command changes or deletes a record.

**Keeping**

- R8. A record is shown for one year, and a daily job deletes it after that.
- R9. Deleting an account removes that person from the records and leaves the records. An action of a deleted administrator is shown as such, and not as one of the console.

### Key Decisions

- **One year.** Long enough to answer a question about last season's change, and a bound on personal data. Governs R8.
- **Reading is for super admins.** The records name administrators, and a member's setting is visible in them. Governs R6.

### Acceptance Examples

- AE1. **Covers R1, R3.** Given a running party, when its host ends it, then no record exists. When a super admin ends another one, then one record names them and that party.
- AE2. **Covers R4.** Given a setting change whose transaction fails, when it is rolled back, then neither the new value nor a record is stored.
- AE3. **Covers R9.** Given a record of an administrator who changed a member's setting, when both accounts are deleted, then the record still shows the action, its time and the values, and names neither of them.

### Scope Boundaries

- Further administrator actions, such as disabling an account or changing a role. The table takes them later without a change of its shape.
- Export, search and filters. A year of these actions on a household server fits in a few pages.
- A live update of the open tab. The list is read again when the tab opens.
- The Qt client, which adopts the route when its admin area reaches the Security page.
- The log entries stay as they are.

## Planning Contract

### Key Technical Decisions

- KTD1. **Auth owns the table, Shared owns the port.** `administrator_actions` belongs to Auth, which has the accounts and the Security page. Party, Catalog and Shared write through a port in `src/Shared/Application/Port/`, which Auth implements, as it does `SignedInUserInterface`. Those contexts then depend on nothing new.
- KTD2. **One table with typed columns and one `jsonb` column.** The action is a text column with a check constraint on its six values. Actor and affected user are nullable foreign keys to `users` with `ON DELETE SET NULL`. A boolean says whether the console acted, so a missing actor of a deleted account is told apart (R9). The public ID of the party, room or person is a text column without a foreign key, because the row outlives them. Limiter names, setting key with old and new value, and the person operation are the details.
- KTD3. **The accounts are locked before the rows that refer to them.** An account deletion locks the user's row and then waits for the rows that its cascade reaches, so an action that holds such a row must not wait for the account. The setting change and the room deletion therefore first lock the actor and the affected user `FOR SHARE`, in one statement in ID order, through a second method of the port. `FOR KEY SHARE` is too weak there: the deletion's first lock passes it, and the two then wait for each other at the member's downloads. The end and the removal record inside the party's turn, which the deletion waits for before it deletes the account. The insert takes actor and affected user from `users` with `FOR KEY SHARE`, so an account that is gone by then leaves a record without that person instead of a failed action.
- KTD4. **A daily job deletes what is past the year.** It is a schedulable command like `PurgeEndedPartiesCommand`, scheduled by the migration, and deletes over an index on `occurred_at` with `FOR UPDATE SKIP LOCKED`. Deleting when the next record is stored, as the login blocks do, would keep names on a quiet server past the year, and the action would hold old records that an account deletion waits for. The list leaves older rows out until the job has run. Two account deletions cannot meet at these rows, because each takes the super admin continuity lock first.
- KTD5. **The writers record inside their own transaction.** The end and the removal record in the change they pass to `PartyTimelines::take()`, the room deletion and the person change in the `TransactionPortInterface::run()` they have, and `AdminUserSettings` wraps the account lock, its reads, its write and the record in one. The rate limiters live in Redis, so `RateLimiterClearer` opens a transaction for the record alone after the clear, and the catch of R5 surrounds that transaction with its commit.
- KTD6. **The web tab reads without live capture.** The table is excluded from the live-update captures like `saved_play_queues`, and the query reads again when the tab is opened.

### Assumptions

- Clearing all limiters that fails for some of them is recorded as well and names the failed ones, because the others stay cleared. `RateLimiterClearFailedException` carries them as a list for that.
- The record gives accountability among honest administrators. It is no evidence against one who deletes the account they acted with, as the threat model already says of a malicious administrator.
- A removal that finds no member is recorded with that detail, as the log entry does today.

### Risks

- **A deadlock with an account deletion.** The deletion holds the user's row and then clears the references in this table; an insert that waits for the user's row holds the locks of its action. `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md` has the pattern. KTD3 orders the locks, and U1 and U2 race the writers against a deletion.
- **Side effects of a longer settings transaction.** Participants of a setting change run inside it. U2 checks that none of them publishes before the outer commit.

## Implementation Units

### U1. Store and list the records

- **Goal:** A record can be stored in a caller's transaction and read in pages.
- **Requirements:** R2, R7, R8, R9; KTD1, KTD2, KTD3, KTD4
- **Dependencies:** none
- **Files:**
  - create a forward migration with the scheduled job, the purge command and its handler in `src/Auth/Application/`, the port and the enum of actions in `src/Shared/Application/Port/`, the store and its entity in `src/Auth/Infrastructure/Doctrine/`, the list query with its handler and page in `src/Auth/Application/`
  - modify `src/Auth/Infrastructure/Doctrine/AuthForeignKeys.php`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `tests/Integration/ReferentialIntegrityTest.php`, `tests/Integration/InitialSchemaMigrationTest.php`
  - test `tests/Integration/AdministratorActionStoreTest.php`
- **Patterns to follow:** `LoginBlockRepository`, `ListLoginBlocksQuery`, `MediaActivityRepository::insertUnlessStored()` for the locked subselect, the database naming page.
- **Test scenarios:**
  - A stored record comes back with its action, time, actor, affected user, public ID and details.
  - A record outside a transaction is refused.
  - The job deletes a record more than a year old and leaves a younger one. The list leaves the old one out before the job has run.
  - The job skips a record that an account deletion holds.
  - Pages of one join to the whole list, newest first.
  - Covers AE3. Deleting the actor and the affected user leaves the record without them, and it is not shown as the console's.
  - A record that waits for the deletion of its actor's account is stored without the actor, and both sessions complete.
  - The table refuses an unknown action.
- **Verification:** The schema comparison, foreign key and capture inventories pass with the table.

### U2. Record the six actions

- **Goal:** Each action stores its record.
- **Requirements:** R1, R2, R3, R4, R5; KTD3, KTD5
- **Dependencies:** U1
- **Files:** modify `EndPartySessionHandler.php`, `RemovePartyMemberHandler.php` and `DeletePartyRoomHandler.php` in `src/Party/Application/CommandHandler/`, `src/Shared/Application/Service/RateLimiterClearer.php`, `packages/baander-redis-rate-limiter/src/Exception/RateLimiterClearFailedException.php`, `src/Auth/Application/Service/AdminUserSettings.php`, `src/Catalog/Infrastructure/Doctrine/Repository/PersonAdministrationRepository.php`; test their unit tests, `tests/Functional/Controller/AdminPartyTest.php`, `tests/Functional/Controller/RateLimiterMonitorControllerTest.php` and the functional tests of user settings and people
- **Approach:** The log entries stay where they are. The port takes the actor as the user ID or `Actor::CLI`, as the log entries name it.
- **Test scenarios:**
  - Covers AE1. A super admin's end stores one record with the party's public ID and its host, the host's end none, and a second end of the ended party none.
  - A removal by a super admin stores one record with the removed user, a room deletion one with the room's owner. By host and owner none is stored.
  - A super admin who changes their own `download.allowed` through the admin route leaves a record.
  - The stored details of a removal and of a setting change contain no user ID.
  - Clearing one limiter names it, clearing all names each, and a clear that fails for some names those.
  - Clearing succeeds and logs an error when the record cannot be stored.
  - A set and a reset of a user's setting store the key with the old and the new value.
  - Covers AE2. A setting change that fails after the write leaves neither value nor record.
  - The set and the reset of a stored setting race the deletion of that member, and a room deletion races the deletion of an administrator who is a member of the room. Both sessions complete each time.
  - A person edit on the console stores the operation and the person, with the console as actor.
- **Verification:** Without the record's place inside the transaction the rollback tests fail, and without the account lock the races do.

### U3. Read the records

- **Goal:** Super admins read the records through the API, the console and the web.
- **Requirements:** R6, R7; KTD6
- **Dependencies:** U1, U2
- **Files:**
  - create `src/Auth/Interface/Controller/AdminActionController.php`, `src/Auth/Interface/Console/AdminActionListCommand.php`, their resource, and in `ui/web/src/features/admin/` a page, a hook and an API module
  - modify `ui/web/src/features/admin/pages/AdminSecurityPage.tsx`, `ui/web/src/features/admin/live-coverage.ts`, `openapi.json`
  - test `tests/Functional/Controller/AdminActionControllerTest.php`, a console test beside the one of `app:login-block:list`, a web test of the page
- **Approach:** `GET /api/admin/actions` with `limit` and `offset`, `ROLE_SUPER_ADMIN` and `#[CliCounterpart('app:admin-action:list')]`. A person is shown by name and public ID. The tab appears for super admins only and says each action in one plain sentence.
- **Patterns to follow:** `AdminLoginBlockController`, `LoginBlockListCommand`, `LoginBlocksPage`.
- **Test scenarios:**
  - A super admin gets the records; an administrator and a member are refused with 403.
  - Page bounds are refused as on the other lists.
  - The console prints the same data as the API with `--json`, and escapes stored names.
  - The tab shows an action of an administrator, of the console and of a deleted account.
  - The tab is absent for an administrator who is no super admin, also when its address is opened.
- **Verification:** On a preview, ending a party as super admin shows up in the tab in Chromium and Firefox.

### U4. Document the record

- **Goal:** Operators know what is recorded, who reads it and how long it stays.
- **Requirements:** R1 to R9
- **Dependencies:** U3
- **Files:** `docs-book/part-1-operator-guide/administration/user-management.md`, a page `app-admin-action-list.md` with its index row in `docs-book/part-1-operator-guide/commands/`, the pages of the six commands there, `docs-book/part-1-operator-guide/operations/health-and-metrics.md`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`, `docs-book/part-2-developer-guide/contexts/party.md`, `CONCEPTS.md`, `ROADMAP.md`
- **Approach:** Pages that say the log names the administrator say that the record does. The roadmap loses the entry.
- **Test expectation:** none -- documentation.
- **Verification:** The link check and `CommandDocsCoverageTest` pass.

## Verification Contract

| Check | Applies to |
|---|---|
| `php scripts/test.php run backend` with the test files of the unit | U1, U2, U3 |
| The whole backend suite and the whole web suite, once before landing | all, because a new table, route and command trip inventories |
| `make phpstan`, `composer check:imports`, Deptrac, the OpenAPI export and the tooling suite | U1, U2, U3 |
| The migration forward and back on the preview's database | U1 |
| Chromium and Firefox against a preview: end a party, clear a limiter, change a setting, read the tab | U3 |
| `git diff --check` and the link check | U4 |

## Definition of Done

- Every requirement has a passing test that names its behavior, and the races fail without the locks of KTD3.
- The plan file is removed and the roadmap narrowed by the commit that lands the last unit.
- No code of an abandoned attempt stays in the diff.
- `baander.test` runs the landed revision with the migration applied.
