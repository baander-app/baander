---
title: Limits for the web server's database queries - Plan
type: feat
date: 2026-12-26
topic: web-query-limits
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Limits for the web server's database queries - Plan

## Goal Capsule

- **Objective:** A database lock or a runaway query makes one request fail with an answer the clients understand, and the other people using the server keep getting answers.
- **Means:** The web server's connections ask PostgreSQL for a lock limit and a run-time limit, and the pooler keeps those per client (KTD1, KTD2).
- **Authority:** Requirements govern behavior, KTDs govern the mechanism, units override neither.
- **Execution profile:** One landing on `master`, one commit per unit, in the order U1, U6, U2, U4, U3, U5, so that no commit puts the limits on before the long requests have their time. The implementing agent runs the checks, the code review and the landing.
- **Stop conditions:** Stop and report if a limit reaches a worker's connection, or if U1 finds an ordinary reading request that needs more than 10 s.

---

## Product Contract

### Summary

Queries that the web server sends get two limits: 5 s for waiting on a lock and 20 s for running.
Requests with a good reason to run longer state their own limit, and the clients do not repeat a query that ran too long.
Background workers, console commands and migrations keep running without a general limit.

### Problem Frame

A Swoole worker does not yield while PostgreSQL works, so a query that waits on a lock stops every other request, stream and WebSocket of that worker.
An installation has a handful of web workers; a few such queries stop the server for everyone.
The pooler already ends the queries of a PostgreSQL that accepts no connection, but a lock leaves PostgreSQL answering, so nothing ends the wait.
Only some callers set a limit of their own.

### Requirements

**Limits**

- R1. A query of the web server that waits longer than 5 s for a lock ends with an error.
- R2. A query of the web server that runs longer than 20 s ends with an error.
- R3. A limit that a transaction sets for itself, shorter or longer, replaces the general one for that transaction.
- R4. Workers, console commands, migrations and backups get neither limit, also when they use a server connection that the web server used before.

**Answers**

- R5. A lock wait that reached its limit is answered with 503 and `Retry-After` at every endpoint, the sign-in, registration and passkey endpoints included.
- R6. A query that reached the run-time limit is answered with 503, no `Retry-After` and the reason `query_time_limit`, and neither the web app nor the native clients repeat such a request by themselves.

**Capabilities**

- R7. Every request that works today still works on a library of 100,000 songs, the deletion of that library included.

### Acceptance Examples

- AE1. **Covers R1, R5.** Given a transaction that holds a row, when a request needs that row, then it is answered with 503 and `Retry-After` after about 5 s, and another request on the same worker is answered afterwards.
- AE2. **Covers R4.** Given a pool with one server connection that the web server has just used, when a worker's query runs for longer than the web server's limit, then it completes.
- AE3. **Covers R7.** Given a library of 100,000 songs, when an administrator deletes it, then the deletion completes.

### Scope Boundaries

- No setting for the two values. A deployment that needs others can be served later; nothing stored depends on them.
- No limit for idle transactions. The web server holds none open across requests, and no case is known.

#### Deferred to Follow-Up Work

- **A disk that stops answering.** A PostgreSQL process in an uninterruptible wait does not act on its own limits. PgBouncer's `query_timeout` releases the client, but it is set per user, so the web server would need a role and a pool of its own and PostgreSQL more connections. The roadmap keeps this part.
- **Deleting a large library in the background.** This plan only gives the request the time it needs (R7).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The client brings its limits; the pooler tracks them.** `track_extra_parameters = statement_timeout, lock_timeout` in the pooler's configuration makes PgBouncer apply a client's start-up values before its transaction and other clients' values before theirs. A probe with PgBouncer 1.26.2 from the database image and a pool of one connection showed all three needed properties: the web client saw its values, a client without values saw `0` on the same backend afterwards, and `SET LOCAL` replaced the value for its transaction. A second alias with `connect_query` also works but splits the pool and raises `max_connections`.
- KTD2. **The limits enter where the socket bounds do.** `BaanderDriverMiddleware` already appends libpq parameters that DBAL has no key for; libpq's `options` parameter joins them, in single quotes because its value holds spaces. Every connection in `src` passes this middleware. An environment variable in `docker/general/start-web.sh` would miss deployments, because `packages/baander-deployment/src/Presets/Renderer.php` starts `app:serve` directly.
- KTD3. **The process decides, not the URL.** Web, workers and console commands share `DATABASE_URL`, and an operator runs console commands inside the web container. Only the web server turns the limits on: a `Bootable`, which the server master runs once before it forks its workers, sets a process-wide switch on the middleware. The switch is static because `DedicatedConnectionFactory` builds the middleware itself. `DatabaseTimeZoneStartupCheck` is a `Bootable` too and may open its own short connection first, which needs no limit.
- KTD4. **5 s and 20 s.** The run-time limit must stay below the 30 s after which both the web app (`RESOURCE_ATTEMPT_TIMEOUT_MS`) and the native core (`kPatience`) give up a read, or no client sees the answer. The lock limit is shorter because a waiting query does no work. Token refresh keeps its own 3 s, inside the 10 s that the web app gives one refresh attempt. U1 checks both values against real requests.
- KTD5. **A long request raises its own limit in its transaction.** One shared helper sets `statement_timeout` with `set_config(…, true)`, so R3 covers it and nothing leaks through the pool. It leaves `lock_timeout` alone, because a long deletion needs more run time, not more patience for a lock that stops its whole worker. PostgreSQL counts each lock wait separately. The helper is used only for the requests U1 lists.
- KTD6. **The clients know the reason, not the status.** Both clients treat every 503 as passing: the web app's query client repeats each failed read once, and the native core reads a shown screen again with a delay of at most 30 s, without an end. `query_time_limit` in the answer's details tells them that this one does not pass.

### Measurements

Taken on 26 December 2026 in a disposable database with 100,000 songs, 9,000 albums, 5,000 artists, 400 genres, 500,000 shared recommendations, 30 members, 100,000 notifications and 400,000 job records. Each statement ran alone and was rolled back.

| Request | Longest statement |
|---|---|
| Delete the library | not finished after 9 min 20 s; about 50 min by the time per row |
| Delete a genre with 33,000 songs | over 60 s |
| Move the songs of that genre to another one | over 60 s |
| Change the library's path | over 60 s |
| Delete the 500,000 recommendations | over 60 s |
| Prune 400,000 job records | 28 s |
| Mark 100,000 notifications read | 12 s |
| Delete the account with 100,000 plays, those notifications and a playlist of 10,000 entries | 11 s |

Most of a deletion's time is `query_capture_before`, the row trigger that records which members a change concerns. Resolving the libraries of a shared recommendation once instead of once per member (migration `Version20261226013800`) took 1,000 songs from 9.3 s to 2.5 s, 100 albums with their songs from 21.6 s to 3.9 s and 1,000 file index rows from 11.6 s to 1.8 s. The table above is unchanged by it apart from the first row, which falls to about 9 min by the time per row.

### Assumptions

- PostgreSQL reports `57014` for a run-time limit and `55P03` for a lock limit; `ExceptionSubscriber` already recognizes the second.
- A WebSocket or timer callback whose query ends this way logs the error and goes on, as with any other database error today.

### Risks

- **An unlisted long request starts to fail.** U1 measures rather than guesses, and a request that reaches the limit is logged with its exception.
- **A web server that meets an older pooler loses its database.** A PgBouncer without the tracked parameters refuses the client's start-up options. Deployments update both images together; a development instance with bind-mounted code and an old pooler image does not. U5 names the message on the troubleshooting page.
- **PgBouncer sends a `SET` when a server connection changes between clients with different values.** U2 measures the added time per transaction.

---

## Implementation Units

### U1. Find the web requests that need more time

- **Goal:** A measured list of the web server's statements that run longer than 5 s on a library of 100,000 songs. The writes are measured (see Measurements); the reads and the import transaction are open.
- **Requirements:** R2, R7
- **Dependencies:** none
- **Files:** none kept; the result goes into the commit message of U4 and decides its file list.
- **Approach:**
  1. Fill a disposable database with one library of 100,000 songs with albums, artists, genres and credits, one playlist of 10,000 entries, one member with listening history, and full job monitor and notification tables.
  2. Read the controllers for requests that write or read in bulk, starting with the deletion of a library, an account and a genre, merges, the album duplicate list, job monitor pruning and analytics, marking all notifications read, a library's path or intro analysis change, lyrics coverage and bulk fetch, metadata sync status, deleting recommendations by source, video rematching, transcode cleanup and statistics.
  3. Run each on that database and record its longest statement.
  4. Measure the longest import transaction of a scan, because deleting an album, a song or a library waits for it in `LibraryRepository::claimDelete()`. If it does not fit in 5 s, that one statement gets its own longer lock limit.
- **Test expectation:** none -- this unit measures and changes no code.
- **Verification:** The list names every request over 5 s with its time, and says which bulk requests were measured below that.

### U6. Record a bulk change once per statement

- **Goal:** The bulk requests of the measurements finish in seconds, because their triggers resolve each audience once per statement instead of once per row.
- **Requirements:** R7, and the Objective: a web worker answers nobody while such a statement runs.
- **Dependencies:** U1
- **Files:** a forward migration, `tests/Integration/LiveUpdates/CommittedCaptureTest.php`, `tests/Integration/InitialSchemaMigrationTest.php`, `docs-book/part-2-developer-guide/architecture/live-updates.md`
- **Approach:**
  1. Find the time per row that is left for each request, starting with the library's path, where one changed row takes over a minute.
  2. Give the tables of these requests the statement triggers with transition tables that playlist entries already have, `query_live_capture_statement()`.
  3. Keep a row trigger where a parent's deletion removes the rows that name the audience before a statement trigger could read them.
  4. Measure again and decide from the result whether deleting a library still needs the background.
- **Patterns to follow:** `query_live_capture_statement()` and `testPlaylistEntryStatementsCaptureEachAudienceOnce`.
- **Test scenarios:**
  - For each converted table, a statement over several rows records the same families and audiences as the same changes made one by one, and each only once.
  - Moving a row between two owners records both.
  - Deleting a parent still records the members who could see its children.
- **Verification:** The measurements are repeated and stated in the commit message.

### U2. Let the pooler keep the limits per client

- **Goal:** The pooler accepts both limits from a client and applies them to that client only.
- **Requirements:** R3, R4; KTD1
- **Dependencies:** none
- **Files:** `docker/postgres/pooler/pgbouncer.ini`, `packages/baander-deployment/tests/PresetDeploymentTest.php`, `packages/baander-dev-qualification/src/Fixtures/Database/PoolerOutage.php` or a sibling next to it
- **Approach:** Add the tracked parameters. The unit test pins the setting; the container check pins the behavior, which no unit test can.
- **Test scenarios:**
  - The configuration tracks exactly `statement_timeout` and `lock_timeout`.
  - Covers AE2. With a pool of one connection, a client with limits runs first, then a client without them runs a query for longer than the first client's limit, and it completes.
  - A client with limits that sets a longer one in its transaction completes a query between the two.
- **Verification:** The container check passes on the database image, and the added time per transaction for alternating clients is recorded.

### U3. Put the limits on the web server's connections

- **Goal:** Every connection that the web server's workers open carries both limits, and no other process's does.
- **Requirements:** R1, R2, R4; KTD2, KTD3, KTD4
- **Dependencies:** U2, U4
- **Files:** `src/Shared/Infrastructure/Doctrine/Platform/BaanderDriverMiddleware.php`, a `Bootable` beside `src/Shared/Infrastructure/Swoole/DatabaseTimeZoneStartupCheck.php`, tests beside the existing ones of the middleware
- **Approach:** The middleware reads the switch (KTD3) when it opens a connection, for DoctrineBundle's connection and for `DedicatedConnectionFactory`'s alike.
- **Test scenarios:**
  - A connection opened after the switch reports 20 s and 5 s; one opened without it reports none.
  - A connection without a host keeps its parameters unchanged, as today.
  - A caller's shorter and longer transaction limits both replace the general ones.
- **Verification:** In a preview, a web connection reports both limits, and `bin/console` in the same container reports none. Each request from U1's list passes with the limits on.

### U4. Give the long requests their time

- **Goal:** The requests from U1 complete with the general limits on.
- **Requirements:** R3, R7; KTD5
- **Dependencies:** U1, U6
- **Files:** a helper in `src/Shared/Infrastructure/Doctrine/`, the repositories U1 names, among them `src/Library/Infrastructure/Doctrine/Repository/LibraryRepository.php`, and their integration tests
- **Approach:** The helper runs inside the caller's transaction and refuses to run outside one.
- **Test scenarios:**
  - Covers AE3. Deleting a library succeeds on a connection whose general limit is shorter than the deletion takes.
  - Outside a transaction the helper throws, because the value would apply to nothing.
  - After the transaction the general limit applies again.
- **Verification:** The integration tests pass on a connection with a short general limit of its own.

### U5. Answer, document and close

- **Goal:** Clients get the right answer, and operators can recognize the case.
- **Requirements:** R5, R6
- **Dependencies:** U3
- **Files:** `src/Shared/Infrastructure/EventListener/ExceptionSubscriber.php`, `src/Auth/Interface/Controller/User/AuthController.php`, `src/Auth/Interface/Controller/Passkey/PasskeyController.php`, `src/Auth/Infrastructure/Security/Passkey/PasskeyAuthenticator.php`, `ui/web/src/shared/live/query-client.ts`, `packages/baander-client-core/include/baander/client/api/failure.h` with its two callers, the tests of each, `docs-book/part-1-operator-guide/operations/troubleshooting.md`, `docs-book/part-2-developer-guide/architecture/worker-runtime.md`, `ROADMAP.md`
- **Approach:** One function decides whether an exception is a database limit. The subscriber answers by it, and the broad catch blocks of the authentication endpoints let such an exception through, as `handleCommandException()` does for a `RetryableFault`. Look through the other controllers' broad catch blocks for the same fault.
- **Test scenarios:**
  - Covers AE1. A lock limit is answered with 503 and `Retry-After`; the existing test stays.
  - A run-time limit is answered with 503 without `Retry-After`, with the reason and the general message, and is logged.
  - A lock limit during a registration and during a passkey sign-in is answered with 503, not with 400 or 401.
  - The web app's query client repeats another failed read once and this one not at all.
  - The native core shows this failure as settled and reads again only when asked.
  - Another database error is still answered with 500.
- **Verification:** AE1 holds in a preview with a held lock. The core's tests pass, and the installed Qt client is rebuilt after the landing. The roadmap item names only the stalled disk.

---

## Verification Contract

| Check | Applies to |
|---|---|
| `make phpstan`, `composer check:imports`, Deptrac on the changed paths | U2 to U5 |
| `php scripts/test.php run backend`, the whole suite before landing | U2 to U5 |
| The container check of the pooler on the database image | U2 |
| Vitest for the web app; the client core's test build with sanitizers | U5 |
| Browser specs `live-updates/` and `playback-destinations/` against a preview with the limits on | U3 to U5 |

## Definition of Done

- R1 to R7 hold, each shown by the check its unit names.
- `docker/prod/` is unchanged.
- Measuring scripts and disposable databases are gone, and this plan is removed by the commit that lands U5.
