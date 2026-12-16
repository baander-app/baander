---
title: Roadmap Batch Seven, December 2026 - Plan
type: fix
date: 2026-12-16
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Seven, December 2026 - Plan

## Goal Capsule

- **Objective:** The native backend lane and the web runtime drills stop failing at random on the drain and PostgreSQL-outage checks, and a failure that remains names its cause. Account requests that race each other (email verification, email changes, password resets and changes, reset and verification requests, account deletion) no longer end in a 500 from a deadlock, and a reset link can no longer outlive the address change that should end it. Adding a favorite twice at once, or while a catalog merge moves it, answers as a repeat add does. A guest whose access ends while its sign-in waits gets no tokens. The coverage comment reads its stored baseline as data, the deployment preset gives the web server the stop time its drain deadline needs, a PGroonga test cleanup cannot wait forever on a lock, and `make docs` and `make build` run.
- **Means:** confirm each CI flake's mechanism before any assertion or wait changes (KTD1, KTD2); the user's row before its token rows in every account writer (KTD3, KTD4); a favorite insert that defers to the unique key (KTD5); the access check under the issuance lock (KTD6); the small fixes (KTD7 to KTD10). Five worker groups and the lead (Sequencing).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A change would remove or narrow a capability, or change a documented API answer or protocol contract beyond what KD1 and KD3 allow: record it for the lead's roadmap edit and skip the change.
  - U1 finds a stop that ended at or after the stalled client's resumed read, or a watchdog kill: the reset failed or took effect late, which is a product defect. Send the lead the evidence and change neither the bound nor the product code in this batch.
  - U1 cannot reproduce a slow stop: land only the diagnostics (KTD1, step 1), keep the 5.0 s bound, and leave the drain entry open as a suspected delayed reset (U11).
  - U2 finds worker 0 blocked in anything other than a PostgreSQL connect attempt, such as a DNS lookup or a query on an open connection: land only the diagnostics, send the lead the evidence, and widen no wait.
  - Token issuance, refresh, the OAuth code grants, guest setup and pairing are groundwork for the native apps: keep every grant, endpoint and answer.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - Tests use generated fixtures; media libraries are the user's data. `ui/rn` and Essentia stay untouched.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, whose message carries the unit's checks and their results, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow).
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied; the lead lands each unit and edits ROADMAP.md (U11).

---

## Product Contract

### Summary

Close the seventh roadmap batch. Two CI flakes get diagnostics that name the phase or call that took the time, and their checks change only after a unit has shown the mechanism. Every writer of a user's token rows takes the user's row first, which removes the deadlocks between email verification, email changes, password resets and account deletion and closes a reset link's race with an address change. A favorite add inserts with `ON CONFLICT DO NOTHING` and returns the stored row, so a race answers as a repeat does. Token issuance and refresh check the account's access under the user-row lock they already take. The rest is small: the coverage comment passes its baseline through the environment, the preset derives its stop grace from `WEB_DRAIN_SECONDS`, `PgroongaLeftovers::clear()` gets a lock timeout and a narrower guard, and Make's command targets become phony.

### Problem Frame

The owner's standing instruction is to work through ROADMAP.md autonomously and take the recommended option. After batch six, the lead chose seven items (ROADMAP.md, Next).

**Drain flake.** In run 49852262924 (`backend-shard (2, native)`), `DrainCoordinatorTest::testAtTheWindowEndAStalledStreamIsReset` measured 5.46 s from SIGTERM to stop against a bound of 5.0 s, while its "reset 1 client connection(s)" regex passed. A working reset stops the server 2.1 to 3.3 s after SIGTERM. The held client reads the first chunk, then sleeps 6 s, and the scenario sends SIGTERM about 0.5 s after that first chunk, so the client resumes reading about 5.5 s after SIGTERM: the measured stop matches the client's wake. An unreset stall ends only when the resumed client hits its 2 s read timeout, or when the 8 s watchdog kills the server, which then exits 1. The failing run exited 0 and its client finished as fast as in passing runs; a reset that took effect only when the client read again would show the same. The leading hypothesis is therefore a delayed reset, a product defect; a delay from another cause that happened to end near the wake is not ruled out. The test deletes the evidence that would tell the two apart: the drain log line, `server.log` and `client.json`. The regex cannot tell a working reset from a failed one either: "reset N" counts `Server::close($fd, true)` calls that queued a close event, not sockets that were reset.

**PostgreSQL-outage drill flake.** The web runtime drill's step "The health monitor did not report PostgreSQL unhealthy while it was stopped" failed in three runs, not one: 49331686400, 49539991247 and 49852262924, three of the 44 `web-runtime-drills` jobs that completed since 2026-12-13. Each time the count was 0, not 2. HTTP worker 0 runs the monitor's 2 s timer and a 250 ms projector timer that logs every failure, yet it went silent 0.1 to 0.6 s after the stop and stayed silent for the drill's whole 15 s wait. PostgreSQL I/O in the web workers does not yield. The server's hook flags are `SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PROC`, and pdo_pgsql connects with the blocking `PQconnectdb` and a default `connect_timeout` of 30 s. Run 49331686400 logged `57P03 the database system is shutting down`, then `Connection refused` at the stopped container's address, then nothing. Which call then blocked is not known: a connect to an address that no longer answers, or a DNS lookup, which `connect_timeout` does not bound. The monitor logs one line per transition, so the drill's `=== 1` is right, but its failure message cannot tell 0 from 2.

**Account token lock order.** `VerifyEmailHandler` deletes the token row, then locks the user row. Account deletion locks the user row, and its cascade then deletes the token rows. A password reset that drops a pending address also deletes the verification token under the user's lock. Each can therefore deadlock with a verification that writes the user. Reversing only verification would deadlock with `ChangeOwnEmailHandler`, whose `UserRepository::save` deletes the token row before it updates the user. PostgreSQL ends one side with 40P01, `DoctrineTransaction` turns that into `TransactionDeadlockException`, nothing retries, and the request answers 500. Reading the statement order of every writer of `users`, `email_verification_tokens` and `password_reset_tokens` gives thirteen pairs that can cycle today. Among them is a change of one's own address against deletion, which the roadmap does not name. None has been reproduced. Two token requests have a related gap. `RequestPasswordResetHandler` and `ResendEmailVerificationHandler` issue from a read taken before any lock. An address change that commits between that read and the insert deletes the old reset token but not the new one, which goes to the previous address and can reset the account that now has the new one.

**Favorites race.** `AddFavoriteHandler` checks for a stored favorite, then saves a new one with `persist` and `flush`. A concurrent add of the same item meets `uniq_user_favorites_user_id_entity_type_entity_public_id`, and so does an add of a surviving artist or album while a merge moves the user's favorite onto it. The failed flush closes the entity manager, and the request answers 500. The developer guide calls the add idempotent ("returns existing if already favorited"), which is what a sequential repeat answers today.

**Guest expiry at issuance.** Under the user row lock, `TokenPairIssuer::issue` compares only the credential epoch, and `RefreshTokenHandler` checks the account's access before its transaction opens. Guest expiry does not advance the epoch. A guest whose expiry passes between a grant's gate and the token insert therefore receives a stored token pair, which its next request is refused with. The developer guide (`auth-account-security.md`) describes that refusal at first use as the race's answer.

**Small items.**
- The coverage comment steps of `ci.yaml` (jobs `quality-gate` and `frontend-quality`) read the stored baseline into `MASTER_JSON` and splice it into `node -e` source as `const mas = $MASTER_JSON;`. Baseline text that is not a JavaScript expression breaks the step, and text that is one runs as code in the job.
- The preset renders `stop_grace_period: 35s` for the web service and stops with `docker compose down --timeout 40`. Both fit only the default drain deadline of 30 s. With a larger `WEB_DRAIN_SECONDS`, the runtime kills the server mid-drain, as the operator guide warns.
- `PgroongaLeftovers::clear()` locks every PGroonga-indexed table with no `lock_timeout`. A session that holds a conflicting lock, such as a test's own uncommitted index build, stalls the lane until the suite budget ends it. Its guard passes a whole file once the file calls `clear()` anywhere.
- `make docs` answers "'docs' is up to date" because `docs/` exists and the target is not phony. `make build` meets the git-ignored `build/` the same way, and fourteen more command targets are missing from `.PHONY`.

### Key Decisions

- KD1. **Documented answers stay; the races' 500s become documented answers.** Verification, email changes, resets, reset and verification requests, and deletion keep their documented answers. A concurrent duplicate favorite answers what a sequential one answers today, 201 with the stored favorite (Open Question 1). A guest refused under the lock gets the answer its grant gives an ended account today. Governs R3, R4, R5, R6.
- KD2. **A flake's check changes only after its mechanism is shown.** Each flake unit first lands diagnostics and measures. An assertion or wait changes only to match the measurement, and a product defect it shows is fixed in product code, not covered by a longer wait. Governs R1, R2.
- KD3. **Two race outcomes get answers the endpoints already document.** A self-service email change whose account is deleted while it waits answers 401, the endpoint's answer for a caller that is not authenticated (Open Question 2). A favorite add whose conflicting row is gone before the re-read answers 409, the answer the repository pattern it copies gives (Open Question 3). Governs R3, R6.

### Requirements

**CI reliability**

- R1. When the stalled-stream drain case fails, its message shows the drain log, the server log, the phase times and the client's record. Once U1 has shown the mechanism, the case passes or fails on whether the reset took effect, not on runner speed.
- R2. When the drill's PostgreSQL-outage step fails, its message tells a missing alert from a repeated one and shows what worker 0 was blocked in. Its wait follows from the named bounds of the mechanism U2 confirms.

**Account and session races**

- R3. Email verification, a self-service or operator email change, a password reset or change, and account deletion lock a user's row before that user's token rows, so no two of them deadlock, and each keeps its documented answers (KD1, KD3).
- R4. A password reset request and a verification resend issue their token under the user's row lock, for the address the locked row holds, so a token never outlives a change that committed before it (KD1).
- R5. A guest or disabled account whose access has ended when a password or passkey sign-in, a refresh, an authorization or device code exchange, or a guest setup takes the user row lock receives no token pair (KD1).

**Favorites**

- R6. Two concurrent adds of the same favorite, and an add of a surviving artist or album that races a merge moving the user's favorite onto it, answer as a sequential repeat does and leave one row (KD1, KD3).

**Tooling and operations**

- R7. The coverage comment steps pass the stored baseline to Node as data, and no workflow puts a shell or Actions expansion inside `node -e` source.
- R8. The preset's web stop grace and its Compose stop timeouts follow `WEB_DRAIN_SECONDS`, and the preset refuses a value the server would refuse.
- R9. `PgroongaLeftovers::clear()` gives up on a lock it cannot get within a bounded time, and leaves the caller's own lock timeout as it found it. Its guard accepts a cleanup only after a `clear()` call in the same function, or by review.
- R10. Every Make target that names a command runs, whatever files or directories share its name.

**Record**

- R11. ROADMAP.md drops the items this batch closes and narrows those it leaves open; commit messages carry each unit's verification (AGENTS.md).

### Scope Boundaries

- Outside this batch, at the lead's request: the `SessionRequestRaces` refactor, pairing-completion caller binding, the playback 503's slot-stage rule, `PartyDeletionLockOrderTest`, U11 of the test runner consolidation, the PHP dependency update, Docker Hub, Forgejo, `docker/prod/`, `ui/rn` and Essentia.
- Considered and not built:
  - Retrying a transaction after 40P01. Verification, resets and changes redeem one-shot tokens and send mail, and a fixed order removes the cause. A cycle outside these writers would reopen it.
  - Retrying a favorite insert whose conflicting row vanished before the re-read. The house pattern answers 409 and lets the client retry (KD3); a measured rate of such answers would reopen it.
  - A truthful reset count in the drain log line. The flake does not need it, and four regexes in the test, and possibly `ShutdownWorkflow`, match the line's format. U1's diagnostics showing the count misleading in a real failure would reopen it.
  - A setting for the PostgreSQL connect bound. Nobody asked for one, and a constant far above a LAN connect suffices. A deployment that needs a slower connect would reopen it.
  - Moving the health check off worker 0's blocking path, or hooking pdo_pgsql. Either is larger than the gap the drill observed on a direct connection, which a connect bound closes. A fix for worker 0's wait behind PgBouncer in a deployment, which stays open (KTD2, U11), would reopen it.
  - An upper limit on `WEB_DRAIN_SECONDS` in the preset. The process timeouts grow with the value instead (KTD8).
  - Running `make docs` without a preview. The command boots the application kernel in the app container; the target's help text says it needs the preview.
- Deferred to Follow-Up Work:
  - Two accounts racing for one address. A pending-address confirmation and an operator change check `existsWithEmail` before they write; another account that takes the address in between makes the flush fail on `uniq_users_email`, which answers 500 instead of the documented 400 or 409. Locking one user's row cannot order writers of two accounts; it needs an address-keyed lock, a design of its own. U11 records it.
  - `MarkEmailVerifiedHandler` saves a copy read before any lock. Racing a verification, it can record a second `EmailVerified`, which nothing consumes. It takes no token row, so the lock order does not cover it; U11 records it.
  - A favorite added for a source artist or album that a merge is deleting can still commit under the deleted key (the ROADMAP "Artist merges" entry). Locking the target `FOR KEY SHARE` in the add's transaction would answer 404 instead; it changes `FavoriteTargetAccess`'s SQL and an answer, so it stays with that entry (Open Question 4).
  - The OpenAPI 201 schema of `POST /api/favorites/` wraps the resource in `data`, while the body is flat; the other twelve `->created(` call sites in `src/` may share the drift. A contract audit for the owner (Open Question 5).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The drain case first explains itself, then asserts causality.**
  1. Diagnostics, kept whatever follows. `scenario()` keeps the drain stderr, `server.log`, the event times and `client.json`, and puts them in the failure message. It records phase times: `managerStop`, each worker's `workerStop` and `workerExit`, the window's elapsed time from the log line, and the existing `shutdown_start` and `shutdown_end`. The client records when it first read, when it resumed after its sleep, and whether that read returned data, end of file or a reset.
  2. Measurement. The case runs in a loop of 50 at nominal CPU and 50 in a native-lane container limited with `docker update --cpus 0.25`, the precedent of `86bceaf59`. About ten runs of a throwaway copy whose `abortSocket` does nothing record what a failed reset looks like here; the research predicts 7.5 to 8.6 s, a timed-out client and often exit 1. Each slow stop is classified by its distance from the client's recorded resume. A stop that ends within the scheduling jitter of the nominal runs, or after the resume, counts as a delayed reset. Only a stop that ends clearly before the resume counts as a delay from another cause.
  3. The change, when every slow stop ended clearly before the client resumed. The held client waits for a marker the scenario writes after `start()` returns, capped near 10 s, above the 8 s deadline, instead of sleeping 6 s. The case asserts exit 0, a stop before the client resumed, an ended connection and no client timeout, in place of the 5.0 s bound. A failed reset then runs into the watchdog and exit 1. The comment at the assertion, which says the join "never ends", states what a failed reset leads to.
  The stop conditions cover the other outcomes.
- KTD2. **The drill names what blocked worker 0; a confirmed connect hang gets a connect bound.**
  1. Diagnostics, kept. `postgresOutage()` records the PostgreSQL container's address and the web workers' PIDs before the stop. When the wait runs out, it reports the count, with its own message for 0 and for more than 1. It then collects worker 0's `/proc/<pid>/wchan` and `syscall`, its TCP sockets to port 5432 with their states from `/proc/net/tcp`, its UDP sockets to the embedded resolver, the ARP table and a timed `getent hosts` of the PostgreSQL service name, and keeps polling to about 40 s to tell a 30 s connect timeout from a longer block. The Redis outage step shares `degradationCount()` and gets the same split message.
  2. Measurement. A local loop stops the drill's PostgreSQL and times connect attempts from the web container, and the drill runs repeatedly, recording the delay from the stop to the alert line.
  3. The change, when worker 0 waits in a PostgreSQL connect. Every DBAL connection gets a connect bound of 5 s through `PDO::ATTR_TIMEOUT`, which pdo_pgsql passes to libpq as `connect_timeout` (Open Question 6). Worker 0 can make several connect attempts in series before it logs the alert: the projector's 250 ms tick, then the health check's `SELECT 1` and `WorkerProfileHealth`'s query in the same tick. The drill's wait becomes the number of those attempts times the bound, plus two monitor intervals and a named margin; step 2's measured delay from the stop to the alert line confirms the count. `=== 1` stays.
  The bound covers direct connections: the drill's, and those of a preset's migrations, backups and deployment verification, which use PostgreSQL's own port. In a deployment the web server reaches PostgreSQL through PgBouncer, whose local connect succeeds, so worker 0's `SELECT 1` can wait in PgBouncer's queue up to its `query_wait_timeout` (two minutes by default for the application user). The bound does not shorten that wait. `health-and-metrics.md` describes the deployment case on its own and does not give the bound as the detection delay, and U11 records worker 0's wait behind PgBouncer as open.
- KTD3. **One account lock order: the user's row, then that user's token rows, then a deletion's cascades.** Account deletion, a guest's password setup, an operator's new setup link and a disable already work this way.
  - Verification takes `lockCredentialEpoch()` on the session's user as its transaction's first statement and redeems the token by hash and user, as now. A null from the lock means the account was deleted: 400. The branches then read the locked copy (`lockAndFind()`); the table under High-Level Technical Design gives each branch's checks and answers. An expired guest is refused before any branch, with the token spent. A disabled account is refused in the current-address and address-taken branches, also with the token spent. In the confirmation branch it goes to the credential revoker, whose kept-session check answers 401 with the token kept (batch six's KD2); without a kept session, the confirmation refuses and rolls back. The revoker has no separate kept-session check, and returning from its change closure would still advance the epoch, so splitting the two kinds of ended access is the only order that keeps both pinned outcomes.
  - `ChangeOwnEmailHandler` keeps step-up on the copy read before the transaction, then calls `lockAndFind()` inside it, changes and saves that copy, issues the link for it and delivers to it. A deleted account answers 401 (KD3).
  - The operator's `ChangeEmailHandler` calls `lockAndFind()` inside its transaction and takes the previous address, the no-op decision, the change and the notice from the locked copy. It returns that copy, which the admin PATCH response and `app:user:change-email` print. Its lookup of the target stays before the transaction for the documented 404.
  - `ResetPasswordHandler` reads the token's owner with a plain select, locks that user, redeems by hash and user, and only then checks access. A token deleted or replaced in between answers the generic 400, and a disabled or expired account's token is still spent.
  - `PasswordChanger::change` removes the outstanding reset token under the revoker's lock, not before it. This reverses `75159b020`, whose order matched the old reset redemption.
  - PostgreSQL work follows `.agents/skills/postgres-remediation/SKILL.md`.
- KTD4. **Token requests issue under the user's row lock.** `RequestPasswordResetHandler` keeps its throttle and its lookup by address, then in one transaction locks the user (`lockAndFind()`), issues only when the locked copy still has the requested address, and delivers to the locked copy after the commit. `ResendEmailVerificationHandler` locks the user inside its existing transaction and issues and delivers for the locked copy. A null from the lock means a deletion committed first: the reset request issues and delivers nothing and keeps its uniform answer, and the resend returns without sending, as it does for a missing account. Each unauthenticated or signed-in request then holds a user row for one short transaction, bounded by its existing per-address or per-user throttle. With KTD3, every writer of a user's token rows holds the user's row first, and the developer guide can say so without exceptions.
- KTD5. **A favorite is inserted with `ON CONFLICT DO NOTHING` and re-read in its own statement.** `UserFavoriteRepositoryInterface` gains an insert that reports whether it stored the row. `UserFavoriteRepository` runs it through DBAL as `INSERT … ON CONFLICT (user_id, entity_type, entity_public_id) DO NOTHING`. The explicit target keeps an `id` or `public_id` collision raising; the statement binds the domain object's timestamps and carries its reason in a comment where it stands (`.agents/rules/ddd-repositories.md`). `FavoritesService::addFavorite` returns the user's favorite of that item, new or stored. When the insert stored nothing, it re-reads by user and item in a new statement, so READ COMMITTED sees the row the other transaction committed. A re-read that finds nothing throws `ConflictException` (409, KD3), as `PlaybackStore` does. `RecommendationRepository::insertUnlessStored` holds the insert's shape. The handler keeps its visibility check and its fast-path read, and the merges do not change. Catching the unique violation after a flush is ruled out: the failed flush closes the entity manager. `save` loses its only caller and goes from the interface and the repository.
- KTD6. **Issuance and refresh check access under the user row lock.** `TokenPairIssuer::issue` reads the user under its lock with `lockAndFind()`, the pattern of `ResetPasswordHandler`, and compares that copy's epoch, so a deleted user (null) still answers as a changed credential. It then throws a new `AccountAccessEndedException` when `isAccessEndedAt()` holds with a fresh clock. Each caller maps the exception to the answer its own pre-check gives an ended account:
  - `LoginController` and `PasskeyLoginController`, through `IssueTokenHandler`, answer as their authenticators do for a disabled account.
  - The two code exchanges throw their existing "account unavailable" `invalid_grant`.
  - `GuestSetupSessions` refuses the link as invalid.
  `RefreshTokenHandler` makes the same check where it takes the lock, before the token is consumed, and throws `RefreshTokenRejectedException::accountDisabled()`; an ended account whose epoch is also stale answers `accountDisabled`, as the pre-check does today. Expiry stays a gate, not a credential change, and no epoch advances. The `TokenPairIssuer` docblock states the invariant the refresh of the managed entity imposes: a `persistWithTokens` closure never saves a user read before the lock. Reusing `CredentialsChangedException` was rejected: every caller already maps it, but to a different refusal, so the race would answer differently from the same request a moment later.
- KTD7. **The coverage baseline reaches Node through the environment.** Each step exports `MASTER_JSON`, and the script reads `JSON.parse(process.env.MASTER_JSON)`, as the draft in `.claude/worktrees/b7-small` does; an unreadable baseline stays `{}`. A test scans every workflow under `.github/` and fails on any `node -e`, `--eval`, `-p` or `--print` source that holds a shell expansion inside double quotes, or an Actions expression `${{` in any quoting. `PublicationWorkflowTest`'s two baseline rows keep their specific assertions.
- KTD8. **The preset derives the web stop times from `WEB_DRAIN_SECONDS`.** The configuration validates the value as a whole number of seconds of at least 8, the server's minimum (`DrainBudget::MINIMUM_DEADLINE_SECONDS`), with the draft's message. The renderer always writes `WEB_DRAIN_SECONDS` into the web environment through `ENVIRONMENT_DEFAULTS`, 30 when the configuration leaves it out, so the server never falls back to a default the preset does not know. The web service's `stop_grace_period` is that value plus 5 s. `down` passes `--timeout` of the larger of 40 s and the value plus 10 s, so the other services keep today's 40 s. The process timeouts of `down` and of the `up` that recreates `web` grow by the grace beyond their 180 s. `EnvironmentVariable::WEB_DRAIN_SECONDS` names the variable; the default stays the preset's own, as that class's docblock asks.
- KTD9. **The PGroonga helper bounds its own lock waits, and its guard works per function.** `clear()` sets `lock_timeout` to 10 s for its own statements with `set_config(…, true)`, and puts the previous value back before it returns, because inside a caller's transaction a local setting would outlive the helper's savepoint. 10 s is the existing child timeout of the test fixtures and far above `deadlock_timeout`, the time the helper waits before autovacuum is cancelled. The scanner accepts a cleanup literal only when a `clear()` call precedes it in the same function body. A data provider's cleanups that a clearing test consumes are reviewed into the list with their reason, and the review rule in the guard's docblock and in `docs/solutions/developer-experience/pgroonga-4-0-cleanup-deletes-indexes-of-uncommitted-transactions.md` says so.
- KTD10. **Every Make rule target is phony, and a test says so.** The missing command targets join `.PHONY`. A tooling test parses the Makefile's rule lines, multi-target lines included, and fails on a target outside `.PHONY`. The `docs` help text says it runs in the preview.

### High-Level Technical Design

The two flake units share one gate (KTD1, KTD2):

```mermaid
flowchart TB
  A[Land diagnostics, no check changed] --> B[Measure: loops, CPU quota, throwaway calibration]
  B --> C{What did the measurement show?}
  C -->|U1: every slow stop clearly before the client resumed| D[Replace the 5.0 s bound with the causal assertion]
  C -->|U1: a stop at or after the client resumed, or exit 1| E[Stop: product defect, evidence to the lead]
  C -->|U1: no slow stop| F[Stop: diagnostics only, bound kept, entry stays open]
  C -->|U2: worker 0 in a PostgreSQL connect| G[5 s connect bound; drill wait from named bounds]
  C -->|U2: anything else| H[Stop: diagnostics only, evidence to the lead]
```

First lock of each account writer before and after U3 and U4 (U is the user's row, E its verification token, P its reset token):

| Writer | Today | After |
|---|---|---|
| Email verification | E (redeem), then U | U, then E |
| Own email change (`ChangeOwnEmailHandler`) | E (in `save`), then U | U (`lockAndFind`), then E |
| Operator email change (`ChangeEmailHandler`) | P and E (in `save`), then U | U, then P and E |
| Password reset (`ResetPasswordHandler`) | P (redeem by hash), then U | owner read without a lock, U, then P |
| Password change (`PasswordChanger`) | P, then U (revoker) | U (revoker), then P |
| Reset request, verification resend | P or E upsert, no U lock | U, then P or E |
| Guest password setup, new setup link, disable, deletion | U first | unchanged |
| Registration | a row no other transaction sees | unchanged |

Email verification after U3, on the user row locked first (the token is redeemed by hash and user in every case):

| Locked copy and token | Answer | Token |
|---|---|---|
| user gone, or token unknown, expired or used | 400 | spent if it existed |
| another account's live token | 403 | kept |
| guest past its expiry | 400 | spent |
| current address, account disabled | 400 | spent |
| current address, already verified | 200, nothing written | spent |
| current address, unverified | 200, verified, one `EmailVerified` | spent |
| pending address taken by another account, account disabled | 400, nothing written | spent |
| pending address taken by another account | 400, pending address dropped | spent |
| pending address, requesting session ended (revoker) | 401 `credentials_changed`, rolled back | kept |
| pending address, no kept session, account disabled | 400, rolled back | kept |
| pending address, session current | 200, confirmed, epoch advanced, other sessions ended, notice to the old address | spent |

A favorite add after U5:

| Step | Outcome | Answer |
|---|---|---|
| 1. visibility check | not visible | 404, as today |
| 2. read by user and item | found | 201 with the stored favorite |
| 3. insert `ON CONFLICT DO NOTHING` | inserted | 201 with the new favorite |
| 3. insert | conflict, after waiting for the other transaction if it was open | step 4 |
| 4. re-read in a new statement | found | 201 with the stored favorite |
| 4. re-read | gone, deleted in between | 409 |

### Assumptions

- Compose's `down --timeout` replaces each container's `stop_grace_period` for that stop; `docker compose down --help` (Compose 5.8.1) says only "Specify a shutdown timeout in seconds". KTD8 sets the timeout above the grace, so either reading gives the server at least D + 5 s.
- The race outcomes in the Problem Frame, KTD3 and KTD4 are read from statement order and PostgreSQL's lock rules. U3's and U4's tests establish them. Before the change, a pair's cycle aborts one side after `deadlock_timeout`, and which side is not fixed.
- On the HTTP path, verification's confirmation branch reaches the revoker today because the controller already loaded the user into the same entity manager; KTD3 makes that order explicit instead of relying on the identity map.
- pdo_pgsql passes `PDO::ATTR_TIMEOUT` to libpq as `connect_timeout` and defaults it to 30 s, as the research read php-src's `pgsql_driver.c`. U2 confirms it on the drill before relying on it.
- No supported deployment needs more than 5 s to open a PostgreSQL connection. A preset's web server, workers and console commands connect to its PgBouncer, and its migrations, backups and deployment verification connect to PostgreSQL's own port (`Pooler`'s docblock).
- The guest setup link's expiry is checked at `$checkedAt`, before the lock, and stays that way.

### Risks & Dependencies

- U3 reverses `75159b020` and changes the password paths. `PasswordChangerTest` pins the old call order and changes with it. Batch six's `EmailVerificationDisableRaceTest` must keep passing; its pending-address case is the arbiter of the 401.
- `VerifyEmailHandlerTest`'s transaction stub does not roll back, so a token kept by a rollback looks spent there. The token state of each confirmation-branch refusal needs a bus-dispatched test in a real transaction.
- Every verification, reset request and resend now holds its user row for one short transaction, invalid tokens included. The per-IP and per-address limiters bound it, and a sign-in of the same user waits behind it under `IssuanceLockTimeout`.
- The redeem signature change breaks `tests/Functional/Auth/PasswordResetTokenRepositoryTest.php` and the `redeem` expectation in `PasswordHandlersTest`. `IssueTokenHandlerTest` stubs `lockCredentialEpoch` and changes with U7.
- U3, U4 and U7 all edit `docs-book/part-2-developer-guide/contexts/auth-account-security.md` and Auth unit tests; one worker does them in order (Sequencing).
- U5's insert bypasses the unit of work, so the identity map does not hold the new favorite; no caller reuses it in the same request. Functional tests run inside DAMA's transaction, so the race tests use their own connections.
- U2's bound applies to every process that connects through DBAL: web, workers, console and migrations. It bounds the connect to whatever the URL names, which in a deployment is PgBouncer for all but the direct helpers.
- U1 and U2 run container loops; the lead serializes their authoritative runs with other heavy suites.
- Race tests read `pg_locks` through one `MATERIALIZED` reference (`docs/solutions/developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md`), assert through DBAL, and keep any new helper in their own file, because `tests/Fixtures/` helpers are shared hot spots and `SessionRequestRaces` has an open refactor.
- `openapi.json` and the generated client are shared hot spots. The lead regenerates them (`composer openapi`) when U3 or U5 changes an OpenAPI attribute.
- Workers' hard-linked `vendor` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`).
- The draft in `.claude/worktrees/b7-small` is unverified. U6 and U8 take its mechanism and write their own tests.

### Sequencing

| Group | Units | Owner and owned files |
|---|---|---|
| Lead | U6 and U10, then U11 after the others | main checkout; `.github/workflows/ci.yaml`, `Makefile`, `ROADMAP.md`, `CONCEPTS.md`, `openapi.json`, the generated client and the other shared hot spots |
| Drain | U1 | worker; `tests/Unit/Shared/Infrastructure/Swoole/Drain/DrainCoordinatorTest.php` |
| Drill | U2 | worker; the drill and its tests in `packages/baander-dev-qualification/`, and after confirmation `config/packages/doctrine.yaml` and the docs U2 names |
| Auth | U3, then U4, then U7 | worker with the postgres specialist's profile; the `src/Auth/` files, tests and docs those units name, including `auth-account-security.md` |
| Favorites | U5 | worker with the postgres specialist's profile; the `src/Favorites/` files and tests U5 names |
| Small | U8, U9 | worker; `packages/baander-deployment/` and `packages/baander-core/src/EnvironmentVariable.php` for U8; the PGroonga helper, scanner, guard and solution doc for U9 |

The five worker groups start together and land in the order they finish. The lead lands U6 and U10 while they work.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | The drain case explains its failures and asserts the reset | `DrainCoordinatorTest.php` | none |
| U2 | The drill names what blocked the monitor | `RuntimeWorkflow.php`, `WebRuntimeWorkflowTest.php`, `doctrine.yaml` | none |
| U3 | Account writers lock the user row before its token rows | Auth email and password handlers, `PasswordChanger`, reset token repository | none |
| U4 | Token requests issue under the user's row lock | `RequestPasswordResetHandler`, `ResendEmailVerificationHandler` | U3 |
| U5 | Concurrent favorite adds answer like a repeat add | `UserFavoriteRepository`, `FavoritesService` | none |
| U6 | The coverage baseline reaches Node as data | `ci.yaml`, `PublicationWorkflowTest.php` | none |
| U7 | Issuance and refresh refuse an ended account under the lock | `TokenPairIssuer`, `RefreshTokenHandler`, five callers | U4 |
| U8 | The preset's web stop times follow the drain deadline | `Renderer.php`, `Preset.php`, `Configuration.php` | none |
| U9 | The PGroonga helper bounds its lock waits and its guard works per function | `PgroongaLeftovers.php`, `PgroongaCleanupScanner.php` | none |
| U10 | Make's command targets are phony | `Makefile`, a tooling test | none |
| U11 | Roadmap record | `ROADMAP.md`, `CONCEPTS.md` | U1 to U10 |

### U1. The drain case explains its failures and asserts the reset

**Goal:** a failure of the stalled-stream case names where the stop spent its time, and the case passes or fails on whether the reset took effect.

**Requirements:** R1.

**Dependencies:** none.

**Files:**
- `tests/Unit/Shared/Infrastructure/Swoole/Drain/DrainCoordinatorTest.php` (the scenario script, the client script, `scenario()` and the held case)

**Approach:** KTD1, in its three steps. The diagnostics serve every scenario in the file. The throwaway copy and the loop scripts stay out of the commit; their counts and phase times go to the lead for the commit message.

**Execution note:** measure before changing any assertion; step 3 starts only from step 2's numbers.

**Patterns to follow:** `86bceaf59` (a native case looped under a CPU quota); `docs/solutions/runtime-errors/swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md` (the stop sequence and its phases).

**Test scenarios:**
- A forced failure in a throwaway run prints the drain line, `server.log`, the phase times and the client's record.
- After step 3, the held case passes with the stop before the client resumes, an ended connection, no client timeout and exit 0.
- After step 3, the throwaway copy whose `abortSocket` does nothing fails the case, on exit 1 or on a stop after the client resumed.
- The file's other scenarios pass unchanged.

**Verification:** step 2's distribution is recorded (runs, slow stops, their phases). After step 3, the case passes 50 runs at nominal CPU and 50 under the quota, and the calibration copy fails it.

### U2. The drill names what blocked the monitor

**Goal:** the PostgreSQL-outage step reports what worker 0 was blocked in. When that is a PostgreSQL connect, the server bounds connect time and the drill's wait follows from the bound.

**Requirements:** R2.

**Dependencies:** none.

**Files:**
- `packages/baander-dev-qualification/src/Fixtures/Web/RuntimeWorkflow.php` (`postgresOutage()`, `redisOutage()`, `degradationCount()`, a diagnostics helper)
- `packages/baander-dev-qualification/tests/WebRuntimeWorkflowTest.php`
- `packages/baander-dev-qualification/tests/Fixtures/WebRuntimeCommand.php` (the fake `docker` answers the new calls)
- After confirmation: `config/packages/doctrine.yaml`, a kernel test that the default connection carries the bound, `docs-book/part-2-developer-guide/testing/runtime-drills.md`, and `docs-book/part-1-operator-guide/operations/health-and-metrics.md` (what the PostgreSQL check sees during an outage, on a direct connection and behind PgBouncer)

**Approach:** KTD2. The diagnostics reach the drill's output only when the step fails. The bound is one named value in the DBAL options, and the drill's wait names its parts: the serial connect attempts, the connect bound, two intervals and the margin.

**Execution note:** step 1 lands before anything else changes; the local loop runs against the drill's disposable containers only.

**Patterns to follow:** the drill's existing `app()` and `docker()` calls; `IssuanceLockTimeout` (a named bound in one place).

**Test scenarios:**
- Unit, with the fake `docker`: a count of 0 fails with the "not reported" message and the diagnostics; a count of 2 fails with a "reported more than once" message; a count of 1 passes.
- Unit: the drill's wait equals the serial connect attempts times the connect bound, plus two intervals and the margin.
- Kernel: the default connection's driver options carry the 5 s bound. This catches a lost option; it misses whether libpq applies it, which the drill shows.
- Drill: the `web-runtime` suite passes repeatedly with the bound, and in the local loop no connect attempt from the web container outlasts the bound.

**Verification:** step 2's evidence names the blocking call. With the bound, the drill passes ten consecutive local runs, and the loop's longest connect attempt stays under the bound.

### U3. Account writers lock the user row before its token rows

**Goal:** verification, email changes, resets, password changes and deletion take a user's row first, so no two of them deadlock.

**Requirements:** R3.

**Dependencies:** none.

**Files:**
- `src/Auth/Application/CommandHandler/User/VerifyEmailHandler.php`
- `src/Auth/Application/CommandHandler/User/ChangeOwnEmailHandler.php`
- `src/Auth/Application/CommandHandler/User/ChangeEmailHandler.php`
- `src/Auth/Application/CommandHandler/User/ResetPasswordHandler.php`
- `src/Auth/Application/Port/PasswordResetTokenRepositoryInterface.php`, `src/Auth/Infrastructure/Repository/PasswordResetTokenRepository.php` (the owner read; redemption by hash and user)
- `src/Auth/Application/Service/PasswordChanger.php`
- `src/Auth/Interface/Controller/User/AuthController.php` (the own-address endpoint answers a deleted account 401, KD3)
- `src/Auth/Application/CommandHandler/User/DeleteUserHandler.php` (docblock only)
- `tests/Unit/Auth/Application/CommandHandler/User/VerifyEmailHandlerTest.php`, `EmailVerificationHandlersTest.php`, `PasswordHandlersTest.php`
- `tests/Unit/Auth/Application/Service/PasswordChangerTest.php`
- `tests/Functional/Auth/PasswordResetTokenRepositoryTest.php`
- `tests/Functional/Controller/AdminUserControllerTest.php` (the email-only PATCH's response body)
- `tests/Integration/AccountTokenLockOrderTest.php` (new)
- a bus-dispatched functional test of the confirmation branch's token state
- `docs-book/part-2-developer-guide/contexts/auth-account-security.md` (one lock-order paragraph; the reset sentence that states the old order; when `save` removes the verification token)
- `docs-book/part-2-developer-guide/contexts/party.md` (Account Departure: one clause on why the token rows need no deletion lock)

**Approach:** KTD3.
1. Write the race tests for verification against deletion and against a reset, and see each deadlock.
2. Reorder verification, both email changes, the reset and the password change together. The order is global: reordering one writer alone moves the cycle, and verification alone would deadlock with the own-address change.
3. Rewrite the docblocks that state the old order (`VerifyEmailHandler`, `PasswordChanger`, `ResetPasswordHandler`, `ChangeOwnEmailHandler`, `DeleteUserHandler`) and the developer guide.

**Execution note:** test-first. Each race test fails before step 2 with 40P01 on one side, except the reversal guard, which passes before and must keep passing.

**Patterns to follow:** `tests/Integration/AccountDeletionTranscodeLockTest.php` (the row-naming wait observer, the `FOR KEY SHARE NOWAIT` probe); `tests/Integration/EmailVerificationDisableRaceTest.php` (users, tokens, outbox counts); `SessionRequestRaces` (`startSessionRequest`, `awaitWaitOnThisSession`); `ResetPasswordHandler`'s lock, then check.

**Test scenarios:** each race test holds the first writer's user-row lock in the test's transaction, starts the other side as a child request through the production kernel, waits until the child waits on the user row, runs the first writer's production command in the same transaction, commits, and asserts answers and stored state. No side may answer 500.
- A current-address verification against account deletion: the deletion commits, and the verification answers 400.
- A pending-address confirmation against a reset that drops the pending address: the reset commits, and the confirmation answers 400 with the address unconfirmed.
- The reverse: a reset against a confirmation that commits first: the confirmation's save removed the reset token, so the reset answers 400.
- Reversal guard: a verification held in the test against an own-address change in the child: the verification succeeds, the change answers 202, and a token exists for the new pending address.
- An own-address change against deletion: the deletion commits, and the change answers 401.
- A reset against deletion, and a password change against a reset: each side answers its documented refusal or success.
- While the child waits, a `FOR KEY SHARE NOWAIT` probe of its token row succeeds: the waiting side holds no token row.
- `EmailVerificationDisableRaceTest` passes unchanged; its pending case still answers 401 with the token usable.
- Bus-dispatched, in a real transaction: an expired guest's confirmation answers 400 with the token spent; a disabled account's confirmation without a kept session answers 400 with the token kept.
- Unit: verification locks the user before it redeems; each branch answers as the verification table under High-Level Technical Design says.
- Unit: the own-address change saves, issues for and delivers to the locked copy.
- Unit: the operator change returns the locked copy and notifies that copy's previous address.
- Functional: an email-only admin PATCH answers 200 with the new address in its body.
- Unit: the reset reads the owner, locks, redeems by hash and user, then checks access; a token gone after the read answers 400.
- Unit: the password change removes the reset token after the revoker's lock.

**Verification:** the deadlocking pairs fail before step 2 and pass after; the Auth unit and integration tests pass; the developer guide states the order once.

### U4. Token requests issue under the user's row lock

**Goal:** a reset request and a verification resend issue for the address the locked user row holds, so neither token outlives a change that committed first.

**Requirements:** R4.

**Dependencies:** U3 (same worker and documentation paragraph).

**Files:**
- `src/Auth/Application/CommandHandler/User/RequestPasswordResetHandler.php`
- `src/Auth/Application/CommandHandler/User/ResendEmailVerificationHandler.php`
- their unit tests under `tests/Unit/Auth/Application/CommandHandler/User/`
- `tests/Integration/AccountTokenLockOrderTest.php` (two more cases)
- `docs-book/part-2-developer-guide/contexts/auth-account-security.md` (the lock-order paragraph loses its exceptions)

**Approach:** KTD4. The reset request still answers the same for known and unknown addresses, and its throttle still charges before the lookup.

**Patterns to follow:** U3's own-address change (lock, then issue for the locked copy); `EmailVerificationIssuer::issue`.

**Test scenarios:**
- Race: an operator address change held in the test against a reset request for the old address in the child: the change commits, the request answers as for any address, and no reset token exists afterwards.
- Race: an own-address change held in the test against a resend in the child: the change commits, and the stored token is for the new pending address.
- Unit: a reset request whose locked copy no longer has the requested address issues nothing and delivers nothing.
- Unit: when the lock finds no user, the reset request and the resend issue nothing and deliver nothing, and the reset request answers as for any address.
- Unit: the resend issues and delivers for the locked copy.

**Verification:** the two race tests fail before the change (a surviving reset token, a link for the old pending address) and pass after.

### U5. Concurrent favorite adds answer like a repeat add

**Goal:** two adds of one favorite, or an add racing a merge onto the same item, answer 201 with the stored favorite and leave one row.

**Requirements:** R6.

**Dependencies:** none.

**Files:**
- `src/Favorites/Domain/Repository/UserFavoriteRepositoryInterface.php`
- `src/Favorites/Infrastructure/Doctrine/Repository/UserFavoriteRepository.php`
- `src/Favorites/Infrastructure/FavoritesService.php`
- `src/Favorites/Application/Port/FavoritesPortInterface.php` (docblock: new or stored; the 409)
- `src/Favorites/Interface/Controller/FavoritesController.php` (the 201 description says a repeat answers the stored favorite; the 409 response)
- `tests/Unit/Favorites/Application/CommandHandler/AddFavoriteHandlerTest.php`, a unit test of `FavoritesService`
- `tests/Integration/FavoriteAddRaceTest.php` (new)
- `tests/Functional/Controller/FavoritesControllerTest.php` (a sequential repeat)
- `docs-book/part-2-developer-guide/contexts/favorites.md` (a concurrent repeat answers as a sequential one)

**Approach:** KTD5. The lead regenerates `openapi.json` and the generated client after the attribute changes.

**Execution note:** write the merge race tests first and see them fail with 23505, as batch five did for the merges.

**Patterns to follow:** `RecommendationRepository::insertUnlessStored` (the insert and its comment); `PlaybackStore` (the re-read and its 409); `ArtistMergeRace::merges` and `AlbumMergeRace::merge` with its before-commit hook; `ArtistImportIdentityRace` (a disposable schema); `RetagLockRace::awaitLockWait`.

**Test scenarios:**
- Repository race on a disposable schema: the test inserts a favorite in an open transaction, a child adds the same key and waits on the test's transaction, and after the commit the child reports "not stored" with the test's public ID; the table holds one row. If the test rolls back instead, the child stores its own row.
- An add of the survivor against an artist merge in flight: the child's add waits, the merge commits, and the add returns the moved favorite's public ID. Before the change it fails with 23505.
- The same against an album merge.
- HTTP: a POST racing an uncommitted favorite of the same key answers 201 with the committed row's public ID.
- Functional: two sequential POSTs answer 201 with the same public ID and leave one row.
- Unit: a conflict whose re-read finds nothing throws `ConflictException`.
- Unit: the stored row carries the domain object's timestamps.

**Verification:** the race tests fail before the change and pass after; the Favorites unit and functional tests and the merge race tests pass.

### U6. The coverage baseline reaches Node as data

**Goal:** the coverage comment steps read the stored baseline as JSON from the environment, and no workflow can reintroduce an expansion into `node -e` source.

**Requirements:** R7.

**Dependencies:** none.

**Files:**
- `.github/workflows/ci.yaml` (the backend and frontend coverage comment steps)
- `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`

**Approach:** KTD7. The scan's matcher handles multi-line sources and both quotings, and its failure names the workflow, job and step.

**Test scenarios:**
- Both coverage comment steps export `MASTER_JSON` and parse it from `process.env`.
- The scan passes on the repository's workflows after the change and fails on `ci.yaml` before it.
- The scan fails on a fixture step whose double-quoted `node -e` source holds `$VAR`, `${VAR}` or `$(cmd)`, and on one whose single-quoted source holds `${{ github.actor }}`.
- The scan passes a step that passes a value as an argument after the source, as `ci.yaml`'s `ESCAPED=$(node -e "…" "$COMMENT")` does.

**Verification:** the test passes; the reverted steps fail it.

### U7. Issuance and refresh refuse an ended account under the lock

**Goal:** a guest or disabled account whose access has ended when issuance or refresh takes the user row lock gets no token pair, and each grant answers as it does for an ended account today.

**Requirements:** R5.

**Dependencies:** U4 (same worker and developer guide page).

**Files:**
- `src/Auth/Application/Exception/AccountAccessEndedException.php` (new)
- `src/Auth/Application/Service/TokenPairIssuer.php`
- `src/Auth/Application/CommandHandler/OAuth/RefreshTokenHandler.php`
- `src/Auth/Interface/Controller/User/LoginController.php`, `src/Auth/Interface/Controller/Passkey/PasskeyLoginController.php`
- `src/Auth/Application/CommandHandler/OAuth/ExchangeAuthorizationCodeHandler.php`, `src/Auth/Application/CommandHandler/OAuth/ExchangeDeviceCodeHandler.php`
- `src/Auth/Application/Service/GuestSetupSessions.php`
- `tests/Unit/Auth/Application/Service/TokenPairIssuerTest.php`, `tests/Unit/Auth/Application/CommandHandler/OAuth/IssuesTokenPairs.php`, `IssueTokenHandlerTest.php`, `RefreshTokenHandlerTest.php`, `RefreshTokenHandlerConcurrencyTest.php`
- `tests/Integration/GuestExpiryIssuanceRaceTest.php` (new)
- `docs-book/part-2-developer-guide/contexts/auth-account-security.md` (the sentence that describes the race's answer as a refusal at first use)

**Approach:** KTD6.

**Execution note:** start with the race test for a password sign-in and see it answer 200 with tokens.

**Patterns to follow:** `PasswordChangeSessionRevocationTest` (`startLogin`, `startRefresh`); `GuestSetupRedemptionTest` (`startSetup`, its expiry helper); the epoch check already in `TokenPairIssuer`.

**Test scenarios:** each race test holds the guest's user row in the test's transaction, sets `guest_expires_at` to `clock_timestamp() - interval '1 second'`, starts the grant as a child request, waits until the child waits on the user row, then commits.
- A password sign-in answers 401 with the account-disabled message, and no token row is stored.
- A refresh answers `invalid_grant`, and its refresh token stays unconsumed.
- A guest setup redemption answers its invalid-link refusal, and the link is not spent.
- Unit: an authorization code exchange and a device code exchange answer their "account unavailable" `invalid_grant`.
- Unit: a deleted user still answers as a changed credential, and a stale epoch on an ended account answers as a changed credential in issuance and as `accountDisabled` in refresh.
- Unit: a live guest's issuance is unchanged.

**Verification:** the race tests fail before the change and pass after; the Auth unit tests and `PasswordChangeSessionRevocationTest` pass.

### U8. The preset's web stop times follow the drain deadline

**Goal:** a preset with any accepted `WEB_DRAIN_SECONDS` gives the web server at least the drain deadline plus 5 s before the runtime kills it.

**Requirements:** R8.

**Dependencies:** none.

**Files:**
- `packages/baander-core/src/EnvironmentVariable.php`
- `packages/baander-deployment/src/Presets/Configuration.php`
- `packages/baander-deployment/src/Presets/Renderer.php`
- `packages/baander-deployment/src/Preset.php` (`stop()` and the `up` that recreates `web`)
- `packages/baander-deployment/tests/PresetDeploymentTest.php`
- `docs-book/part-1-operator-guide/maintenance/web-server-restarts.md` (the Compose bullet)
- `docs-book/part-1-operator-guide/configuration/deployment-profiles.md` (the `WEB_DRAIN_SECONDS` row, if its wording changes)

**Approach:** KTD8. Take the draft's constant and validation, then add the rendering and the timeouts.

**Test scenarios:**
- The rendered web service has `stop_grace_period: 35s` and `WEB_DRAIN_SECONDS=30` when the configuration leaves the value out.
- With `WEB_DRAIN_SECONDS=60`, the grace is 65 s, `down` passes `--timeout 70`, and both Compose process timeouts exceed their stop time.
- With `WEB_DRAIN_SECONDS=8`, the grace is 13 s, and `down` still passes `--timeout 40`.
- Values of 7, 0, -1, 8.5 and `abc` are refused with the draft's message.

**Verification:** `PresetDeploymentTest` passes, and the tooling static gates pass.

### U9. The PGroonga helper bounds its lock waits and its guard works per function

**Goal:** `clear()` fails with a lock timeout instead of stalling a lane, and the guard checks each cleanup against the function it runs in.

**Requirements:** R9.

**Dependencies:** none.

**Files:**
- `tests/Support/Doctrine/PgroongaLeftovers.php`
- `tests/Support/Doctrine/PgroongaCleanupScanner.php`
- `tests/Unit/Shared/Infrastructure/Doctrine/PgroongaCleanupConventionTest.php` (the reviewed list and its docblock; scanner cases)
- `tests/Integration/PgroongaLeftoversTest.php`
- `docs/solutions/developer-experience/pgroonga-4-0-cleanup-deletes-indexes-of-uncommitted-transactions.md` (the guard's description and the review rule)

**Approach:** KTD9. Run the narrowed guard over `tests/` and settle each new finding. A cleanup that reaches a PGroonga-indexed table gets a `clear()` call in its function, and one that never does is reviewed with its reason. The data provider of `PgroongaUncommittedIndexTest` and the `ANALYZE transcode_jobs` method of `CoveredIndexPersistenceTest` are the known cases.

**Test scenarios:**
- Integration: with another session holding a conflicting lock on a PGroonga-indexed table, `clear()` fails with SQLSTATE 55P03 within the bound instead of waiting.
- Integration: inside a caller's transaction with `lock_timeout` set to another value, the caller's value is in force again after `clear()` returns.
- Scanner: a cleanup after a `clear()` call in the same method passes; a cleanup in another method of a file that calls `clear()` fails; a reviewed provider's cleanups pass at their exact count.
- The guard passes on the repository after the settling.

**Verification:** the guard and the PGroonga integration tests pass.

### U10. Make's command targets are phony

**Goal:** `make docs`, `make build` and every other command target run, whatever files or directories share their names.

**Requirements:** R10.

**Dependencies:** none.

**Files:**
- `Makefile`
- `packages/baander-dev-environment/tests/MakefilePhonyTargetsTest.php` (new)

**Approach:** KTD10. The missing targets today are `build`, `build-dev`, `build-clean`, `build-all`, `composer-install`, `composer-install-no-dev`, `composer-update`, `info`, `config-check`, `phpstan-baseline`, `composer-normalize`, `composer-validate`, `composer-require-checker`, `composer-unused`, `source-docs` and `docs`.

**Test scenarios:**
- The test passes on the changed Makefile and fails on today's, naming the missing targets.
- From the repository root, where `docs/` and `build/` exist, `make -n docs` and `make -n build` print their commands instead of "is up to date".

**Verification:** the tooling test passes.

### U11. Roadmap record

**Goal:** ROADMAP.md lists only what stays open after the batch.

**Requirements:** R11.

**Dependencies:** U1 to U10.

**Files:**
- `ROADMAP.md`
- `CONCEPTS.md` (an account lock order entry beside "Catalog lock order", if U3 lands)

**Approach:**
1. Next: remove batch seven, or narrow it to what a stop condition left open.
2. Master CI: remove the drain and drill entries that U1 and U2 closed; narrow an entry a stop condition kept to what the diagnostics showed. A drain entry that no run reproduced stays open as a suspected delayed reset, since the slow stop matched the client's resume. Add worker 0's wait behind PgBouncer during a PostgreSQL outage (KTD2), which the connect bound does not shorten.
3. Security residuals, "Authentication races and policy": remove the lock-order sentences, and add the deferred two-account address race and `MarkEmailVerifiedHandler`'s stale copy.
4. Watch parties: remove the `TokenPairIssuer` sentence.
5. Catalog: remove "Favorites race", and make sure "Artist merges" names the favorite added for a source being deleted.
6. Preset operations, developer experience and tests: remove the stop grace sentence, the `make docs` entry, "Coverage comment" and the `PgroongaLeftovers` sentence.
7. Owner decisions: add the open questions below that the owner has not answered.

**Test expectation:** none -- documentation; the prose-fix audit runs on the edit.

**Verification:** the prose-fix audit traces every removed claim to a landed unit or a stated narrowing.

---

## Verification Contract

| Units | Commands and evidence |
|---|---|
| U1 | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Swoole/Drain/DrainCoordinatorTest.php`; the same with `--filter testAtTheWindowEndAStalledStreamIsReset --repeat 50` at nominal CPU and in a native-lane container under `--cpus 0.25`; the calibration copy's runs, with counts and phase times |
| U2 | `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist packages/baander-dev-qualification/tests/WebRuntimeWorkflowTest.php`; `php scripts/test.php run web-runtime`, repeated, with the count; the connect loop's timings; the kernel test through `php scripts/test.php run functional <file>` |
| U3, U4 | `php scripts/test.php run functional tests/Integration/AccountTokenLockOrderTest.php` (failing before the change), `tests/Integration/EmailVerificationDisableRaceTest.php`, `tests/Integration/PasswordChangeSessionRevocationTest.php` and the bus-dispatched test; `php scripts/test.php run unit tests/Unit/Auth/`; `openapi.json` regenerated |
| U5 | `php scripts/test.php run functional tests/Integration/FavoriteAddRaceTest.php` (failing before the change), `tests/Integration/ArtistMergeRaceTest.php`, `tests/Integration/AlbumMergeRaceTest.php`, `tests/Functional/Controller/FavoritesControllerTest.php`; `php scripts/test.php run unit tests/Unit/Favorites/`; `openapi.json` and the generated client regenerated |
| U6 | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`; the scan fails against the old `ci.yaml` |
| U7 | `php scripts/test.php run functional tests/Integration/GuestExpiryIssuanceRaceTest.php` (failing before the change), `tests/Integration/GuestSetupRedemptionTest.php`, `tests/Integration/PasswordChangeSessionRevocationTest.php`; `php scripts/test.php run unit tests/Unit/Auth/` |
| U8 | `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist packages/baander-deployment/tests/PresetDeploymentTest.php` |
| U9 | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Doctrine/PgroongaCleanupConventionTest.php`; `php scripts/test.php run functional` on `tests/Integration/PgroongaLeftoversTest.php`, `PgroongaUncommittedIndexTest.php` and `CoveredIndexPersistenceTest.php` |
| U10 | `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist packages/baander-dev-environment/tests/MakefilePhonyTargetsTest.php`; `make -n docs` and `make -n build` |
| PHP under `src/` and `tests/` | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports` |
| PHP under `packages/` and `scripts/` | `composer analyse:tooling`, `composer check:tooling-architecture`, `composer check:tooling-format` (`.php-cs-fixer.tooling.php`) |
| U11 | the prose-fix audit against a saved copy of ROADMAP.md |

## Definition of Done

- U1 to U11 have landed on `master` and are pushed to both remotes. Each passed its verification above on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit message names the checks and their results.
- A unit that ended at a stop condition says so in its commit message, and U11 narrows its roadmap entry to the evidence.
- Code, tests, comments and docblocks cite no plan ids; they state behaviour in plain words.
- No experiment or abandoned attempt remains in the diff: calibration copies, loop scripts and forced failures are gone.
- `ce-simplify-code` ran per group and `ce-code-review` over the batch; their justified findings are applied.
- `ce-compound` ran for each verified learning that qualifies: the account lock order, the correction of the health monitor learning's claim that the checks yield under the coroutine hooks (`docs/solutions/architecture-patterns/health-checks-run-in-a-messenger-consumer-cannot-see-outages-that-stop-it.md`), and each flake mechanism U1 or U2 confirms.

## Open Questions

None blocks a unit. The owner answered questions 1, 2, 3 and 6 on 2026-12-16, each with its recommended option (a); questions 4 and 5 stay deferred as recommended, and U11 records them in ROADMAP.md.

1. What a duplicate favorite add answers, sequential or concurrent. Options: (a) 201 with the stored favorite; (b) 200 with it; (c) 409. Recommended: (a). It is today's sequential answer and the developer guide's "idempotent", and no client changes.
2. What an own-address change answers when its account is deleted while it waits. Options: (a) 401, the endpoint's documented answer for a caller that is not authenticated; (b) today's 500. Recommended: (a). A deleted account's session is not authenticated, and every later request of it gets 401.
3. What a favorite add answers when the conflicting row is gone before the re-read. Options: (a) 409 `ConflictException`, as `PlaybackStore` answers; (b) retry the insert a bounded number of times, then answer 409; (c) let it answer 500. Recommended: (a). It is the house pattern, and the client can retry.
4. Favorites added for a source artist or album that a merge is deleting. Options: (a) keep it with the ROADMAP "Artist merges" entry; (b) lock the target `FOR KEY SHARE` in this batch and answer 404. Recommended: (a). It changes `FavoriteTargetAccess`'s SQL and adds an answer to the race, and it needs its own tests.
5. The OpenAPI 201 schema that wraps resources in `data` while bodies are flat. Options: (a) a separate contract audit of the `->created(` call sites; (b) fix favorites' schema in U5. Recommended: (a). The drift may be systemic, and native apps will read these schemas.
6. The PostgreSQL connect bound, if U2 confirms a connect hang. Options: (a) 5 s for every DBAL connection; (b) the web server only; (c) none, with the drill waiting past libpq's 30 s. Recommended: (a). A frozen worker stalls every request it holds, and one option on the connection covers the drill, development and a preset's direct connections. In a deployment the web server connects to PgBouncer, so a web-only bound would gain nothing there; (c) would hide the freeze.
7. Deferred to implementation: the names of the repository insert, the owner read and the exception mapping helpers; where the kernel test of the connect bound lives.

## Sources

- Drain: `src/Shared/Infrastructure/Swoole/Drain/DrainCoordinator.php` (`resetConnections`, `abortSocket`), `tests/Unit/Shared/Infrastructure/Swoole/Drain/DrainCoordinatorTest.php`, `scripts/backend-native-tests.json`; CI run 49852262924, artifact `backend-shard-2-49852262924-1`, `native.log`.
- Drill: `packages/baander-dev-qualification/src/Fixtures/Web/RuntimeWorkflow.php` (`attempts`, `degradationCount`, `postgresOutage`), `src/Shared/Infrastructure/Health/HealthAlertService.php`, `HealthAlertTransition.php`, `HealthMonitorSubscriber.php`, `config/packages/swoole_hooks.php`, `config/packages/doctrine.yaml`; CI runs 49331686400, 49539991247 and 49852262924.
- Account lock order: `src/Auth/Infrastructure/Doctrine/UserRepository.php` (`save`, `lockCredentialEpoch`, `lockAndFind`), `src/Auth/Infrastructure/Repository/EmailVerificationTokenRepository.php` and `PasswordResetTokenRepository.php` (`redeem`, `issue`), `src/Auth/Application/Service/CredentialChangeRevoker.php` (`revokeSessions`), `src/Shared/Infrastructure/Doctrine/DoctrineTransaction.php`, `src/Party/Application/Service/PartyAccountDeparture.php`, commit `75159b020`.
- Favorites: `src/Favorites/Application/CommandHandler/AddFavoriteHandler.php`, `src/Favorites/Infrastructure/Doctrine/ArtistFavoriteMerge.php` and `AlbumFavoriteMerge.php`, `src/Recommendation/Infrastructure/Doctrine/Repository/RecommendationRepository.php` (`insertUnlessStored`), `src/Session/Infrastructure/Doctrine/PlaybackStore.php`, `openapi.json` operation `post_favorites_add`.
- Issuance: `src/Auth/Application/Service/TokenPairIssuer.php` (`issue`), `src/Auth/Application/CommandHandler/OAuth/RefreshTokenHandler.php`, `src/Auth/Domain/Model/User.php` (`isAccessEndedAt`, `isGuestExpiredAt`).
- Small items: `.github/workflows/ci.yaml` (the two coverage comment steps), `packages/baander-deployment/src/Presets/Renderer.php`, `packages/baander-deployment/src/Preset.php`, `src/Shared/Infrastructure/Swoole/Drain/DrainBudget.php`, `config/services.yaml` (the `WEB_DRAIN_SECONDS` default), `tests/Support/Doctrine/PgroongaLeftovers.php` and `PgroongaCleanupScanner.php`, `Makefile`; the draft patch in `.claude/worktrees/b7-small`.
- Learnings: `docs/solutions/runtime-errors/swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md`, `docs/solutions/architecture-patterns/health-checks-run-in-a-messenger-consumer-cannot-see-outages-that-stop-it.md`, `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md`, `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`, `docs/solutions/runtime-errors/doctrine-cannot-update-a-loaded-entity-keyed-by-its-association-under-the-strict-uuid-type.md`, `docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`, `docs/solutions/developer-experience/pgroonga-4-0-cleanup-deletes-indexes-of-uncommitted-transactions.md`.
