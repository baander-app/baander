---
title: Roadmap Batch Six, December 2026 - Plan
type: fix
date: 2026-12-16
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Six, December 2026 - Plan

## Goal Capsule

- **Objective:** GitHub's scheduled full CI run no longer fails on the lease renewal test, so the test runner consolidation's last gate can be met. An email verification that races an account disable never leaves the disabled account verified. Completing one pairing code twice records one completion and one event. Batch five's two untested paths have tests, and the web workflow tests pass on a host whose shell sets `DOCKER_HOST`. The roadmap states why the slot-stage gap in the playback 503 stays open.
- **Means:** three worker groups and the lead (Sequencing). The lease helper settles its reply in the tick that reaps it (KTD1); unit tests pin the merge retry limits and the checkpoint read after its wait (KTD2, KTD3); email verification and pairing completion lock before they check (KTD4, KTD5); the workflow tests scrub the Docker target variables (KTD6).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability, or change an API or protocol contract, including a documented answer of the verification or pairing endpoints, or the 503 answer's slot-stage rule (KD1): record it in ROADMAP.md and skip the change.
  - U4's current-address race test or U5's same-code race test does not fail before its change: change no handler code, and record that the race did not reproduce. U4's pending-address race test passes before the change by design (KD2).
  - U1's loop under a CPU quota still fails after the change: stop and send the lead the evidence; do not widen the test's await.
  - Device pairing is groundwork for the native apps: keep the endpoint, its answer for a completed code and its 404 refusal.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - A pre-change run of U6's test would point `BAANDER_DOCKER_EXECUTABLE` or `BAANDER_TOOLING_TARGET_FILE` at a real Docker client or a captured target: do not run it, because its child would run the web-shutdown suite against the live daemon.
  - Tests use generated fixtures; media libraries are the user's data.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, after a Greptile review of its local commits, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow).
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied; the lead lands each unit and writes the roadmap record.

---

## Product Contract

### Summary

Close the sixth roadmap batch. A lease helper that its own stop request reaps settles its reply in that tick, which removes the race behind the renewal test's three GitHub failures. Unit tests pin an artist merge's retry limit and rethrow and the checkpoint handler's last read. Email verification of the current address locks the account before it checks access, and pairing completion locks the session, so a code completes once with its event in the same transaction. The web workflow tests stop inheriting the caller's Docker target.

### Problem Frame

The owner's standing instruction of 2026-12-16 is to work through ROADMAP.md autonomously and take the recommended option. After batch five landed, the lead chose these items as the next batch.

`LeasedWorkerRuntimeTest::testUnconfirmedRenewalIsRetriedWithinTheConfirmedDeadline` failed its `database-error-once` case three times on GitHub: runs 49071018087, 49526697964 and 49819746871, the first scheduled full run. Each failure was "Runtime did not reach the expected state within five seconds" at the await after `$this->now = 4.2`. The consolidation plan builds its U11 only after a scheduled full run passes, so this test holds that gate. Reading the code points to a race rather than slowness. `LeaseAgentProcess::poll` reads its helper's status, and when the helper is past its deadline it calls `WorkerChildProcess::requestStop`, which reads the status again. A helper that exits between the two reads is reaped by the second, yet `poll` still answers "running". Its reply then settles one tick later, at the frozen 4.2, which pushes the retry to 4.7, a time the test's clock never reaches. Only the `database-error-once` helper exits on its own near its deadline, which matches every recorded failure.

Batch five's feature review named two untested paths. No test reaches an artist merge's third failed attempt or its rethrow of another constraint violation (`ArtistRecommendationMerge`, `ArtistFavoriteMerge`). No test reaches the `/checkpoint` handler's read after its wait loop (`bin/log-agent.php`).

The November security audit left two authentication races unproven. `VerifyEmailHandler` reads the user without a lock and checks `isAccessEndedAt()` before writing. When the token confirms the account's current address, a disable that commits while the verification waits on the user row leaves a disabled account with a verified address, and the request answers 200. The handler documents the opposite: an account whose access ended gets the invalid-token refusal. The pending-change path is already fenced: the credential revoker locks the user and refuses a request whose session the disable ended with 401 `credentials_changed`, and every HTTP request names its session. `CompletePairingHandler` reads the pairing session without a lock and completes it outside a transaction. Two completions of one code both pass the `isCompleted()` check, both write `completed_at`, and both dispatch `PairingCompleted`, so the outbox holds two `discovery.pairing_completed` rows for one pairing.

`WebWorkflowTest::testFailedContainerStartCleansOnlyOwnedResourcesAndRetainsFailureStatus` runs `scripts/test.php run web-shutdown` against a fake `docker`. When the calling shell sets `DOCKER_HOST`, the tooling targets that host instead of the fake context, and the test fails at its removal assertion. Its two sibling tests already blank `DOCKER_HOST` and `DOCKER_CONTEXT`.

The playback 503's missing slot stage (ROADMAP.md, Playback waiting feedback) was also examined; KD1 records why this batch does not change it.

### Key Decisions

- KD1. **The slot-stage gap in the playback 503 stays open, with its diagnosis recorded.** The waiting-feedback plan's rule, which the owner approved, names the slot wait only when every video slot is occupied. The slots the database count misses are, by reading the code, held by media worker children that no row records: children launched for a pending admission and not yet claimed, and children whose admission was refused while they ran. Fixing it needs either a slot record the media worker keeps or a change to that rule, which is a design or an owner decision. Governs R7.
- KD2. **The verification and pairing fixes keep every documented answer.** A pending-change confirmation that races a disable keeps its 401 `credentials_changed` with the token still usable, as the endpoint's OpenAPI text says; a second completion of a pairing code keeps its 200 with the server URL; an expired or deleted session keeps its 404. Only the current-address race changes, from a wrong 200 to the handler's documented refusal. Governs R4 and R5.

### Requirements

**CI reliability**

- R1. A lease helper that its own stop request reaps settles its reply in the tick that reaped it, so the renewal test's `database-error-once` case no longer depends on when the helper exits between two status reads.

**Coverage of batch five's merges and checkpoint**

- R2. Tests pin that an artist merge of recommendations and of favorites gives up after its third unique violation on the key it moves rows onto, and rethrows any other constraint violation after one attempt.
- R3. A test pins that the `/checkpoint` handler returns an answer published during its last wait instead of reporting the deadline as missed.

**Authentication races**

- R4. A verification of the account's current address that waits on an account disable is refused once the disable commits, and the address stays unverified. A pending-change confirmation that races a disable keeps today's answer (KD2), and one that names no kept session is refused once the account's access has ended.
- R5. Two concurrent completions of one pairing code complete it once: one completion time and one `discovery.pairing_completed` event, written in the completion's transaction. The second caller gets today's answer for a completed code. A completion that finds the session deleted, or expired by the time it holds the lock, gets today's 404 refusal and writes no event.

**Tooling isolation**

- R6. The web workflow tests give the same result whatever Docker target variables the calling shell sets.

**Record**

- R7. ROADMAP.md loses or corrects each item this batch fixes, with its evidence, records the slot-stage gap's diagnosis in its open item (KD1), and lists what stays open.

### Scope Boundaries

- Out of scope: the PartyDeletionLockOrderTest relation wait (its probe now names the blocker, so the next failure shows it), the third selection replay (it needs 44 more runs whose base follows the consolidation), the full PHP dependency update, the console log format decision, Docker Hub token rotation and login, Forgejo, live-deployment and libvirt proofs, `ui/rn` and Essentia, Blu-ray fixture authoring, and the owner decisions the roadmap lists (the unused duration tokens, the icon guide's reading, the library file identity digest).
- Considered and not built:
  - The issuance lock timeout on the credential-change paths. The audit lists it as its own residual; it changes how long a request waits, not whether the race is refused, and needs its own decision.
  - Reordering the verification's locks. It takes the token row, then the user row, as `ResetPasswordHandler` does. Account deletion and a password reset that discards a pending address take them in the other order, so each can deadlock with a verification that writes the user; PostgreSQL ends one side and that request answers 500. Those cycles exist today and the fix adds none, because the current-address path still locks the user only when it writes. The reverse order deadlocks with `ChangeOwnEmailHandler` instead. U7 records the residual.
  - An integration test that drives a merge to its third failure with three member sessions released in the order the update meets them. KTD2's unit tests pin the loop deterministically, and `ArtistMergeRaceTest` already proves the retry against a real duplicate.
  - A test seam in `WorkerChildProcess` for forcing an exit between two status reads. The class is final with a private constructor and is created inside `LeaseAgentProcess::start`; KTD1's change removes the dependence on that window instead.
  - A conditional `UPDATE` for pairing completion. When it matches no row it cannot tell a code another request completed (200) from one the expiry sweep deleted or one that expired (404), and the ORM flush at the end of `DoctrineTransaction::run` would write a managed entity's `completed_at` without the condition.

#### Deferred to Follow-Up Work

- A slot record kept by the media worker, or a revised slot-stage rule, for the playback 503 (KD1).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Fix the helper's poll, not the test.** `LeaseAgentProcess::poll` polls its child once more after its own `requestStop` call and completes in the same call when that poll finds the child reaped, the shape `WorkerSupervisor::stopChildren` already uses. The settled result is the failure `poll` recorded before the stop, a timeout or the output limit; the helper's own reply is not read, as the method's docblock says. The method's contract ("true until the child is reaped") is what failed; an extra tick or a longer await in the test would hide it and keep the one-tick delay in production. The test stays as it is, including the await that waits for the helper's `/proc` entry to go, and its comment that the runtime settles a reply in the tick that reaps its helper becomes true.
- KTD2. **Unit tests with a stubbed entity manager pin the merge loop.** The connection's `transactional()` throws `UniqueConstraintViolationException`: naming the moved key on every call, the merge gives up after three calls at that end and rethrows the third exception; naming another key, it rethrows after one call. The exception is built as DBAL builds it, from an anonymous subclass of the driver's `AbstractException` with SQLSTATE `23505`, the key on the message's first line and a `DETAIL:` line after it (`DoctrineTransactionTest` builds one this way), so the first-line rule meets the real message shape. `ArtistRecommendationMerge::merge` runs a DQL delete through `createQuery()` before its first move, so its double also stubs a `Query` (`PlaybackViewingStoreTest` mocks one). `ArtistFavoriteMerge` needs only the connection.
- KTD3. **The checkpoint wait moves into `CheckpointExchange`.** A method takes the request id, the timeout, a sleep callable and a clock; it computes the deadline from its own clock, waits as the handler does today, reads once more after the loop, and returns the answer or the deadline answer. `bin/log-agent.php` calls it with `Coroutine::sleep` and `microtime` and keeps its mapping of the answer to an HTTP status. A `JsonException` from `result()` still reaches the script's 422. The handler's answers and messages stay as they are.
- KTD4. **The current-address verification locks the user before it checks access.** When the token confirms the account's current address and that address is not yet verified, `VerifyEmailHandler` loads the user again with `UserRepositoryInterface::lockAndFind()`, refuses when that copy's access has ended, and verifies and saves that copy. A disable holds the same row through `CredentialChangeRevoker::lockCredentialEpoch()`, so the verification waits for it and then sees the disabled account. An already verified address writes nothing and takes no lock, as today. The pending-change path keeps its order, so the revoker's kept-session check still answers a disable race with 401 (KD2). Inside the revoker's lock, the change loads the user again with `lockAndFind()` (the row is already locked, so no lock order changes), throws the invalid-token refusal when that copy's access has ended or its pending address no longer equals the token's, and otherwise confirms and saves that copy, which the email change notice also gets. Throwing keeps the revoker from advancing the epoch for a change it did not make, and covers a caller that names no kept session. Neither path saves the copy read before the lock: `lockAndFind()` refreshes the managed entity, so saving an older copy would write every stale column, roles and guest expiry included, over the fresh row. The endpoint's OpenAPI text for 400 gains "an account whose access ended", which the handler already answers 400 for a guest past its expiry. `ResetPasswordHandler` and `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md` hold the pattern.
- KTD5. **Pairing completion locks the session, then checks.** `CompletePairingHandler` runs inside `TransactionPortInterface::run`. A new locking read on the discovery port locks the session by its code (`FOR NO KEY UPDATE`, which an expiry sweep's delete waits for and which waits for one), refreshes it, and returns the locked copy, or null when the session is gone. The handler checks that copy in today's order (missing, expired, another server, already completed), so a completion that waited past the expiry gets the 404 refusal instead of the domain's exception, which `PairingSession::complete()` throws for an expired session. Only when every check passes does it call the port's completion on that copy and dispatch `PairingCompleted` inside the transaction; the outbox subscriber writes through the same DBAL connection, so the event commits with the completion. The session stores no user, so no user row is locked and account deletion's lock order is untouched. `DiscoveryPortInterface` gains the locking read; it is an internal port, not an API. The lock query follows the postgres-remediation skill and the database naming page.
- KTD6. **One environment helper scrubs the Docker target for the web workflow tests.** The three tests in `packages/baander-dev-qualification/tests/WebWorkflowTest.php` build their children's environment through one helper that removes `DOCKER_HOST`, `DOCKER_CONTEXT`, `BAANDER_TEST_DOCKER_CONTEXT`, `BAANDER_DOCKER_EXECUTABLE` and `BAANDER_TOOLING_TARGET_FILE`, in place of `array_replace(getenv(), ...)`. The helper returns the environment only; each test still creates its own `ProcessRunner`, which keeps the three `process-runner` anchors in `packages/baander-dev-ci/src/Architecture/SourceExceptions.php` valid. The resolver's use of `DOCKER_HOST` is designed behaviour, so the product does not change.

### High-Level Technical Design

These sketches show the intended order of checks; they are directional, not code.

A lease helper's `poll` past its deadline, before and after U1:

| Step | Before | After |
|---|---|---|
| 1. status read | running | running |
| 2. deadline passed | failure = timeout | failure = timeout |
| 3. `requestStop` (polls again) | reaps the helper that exited meanwhile | reaps the helper that exited meanwhile |
| 4. answer | true: the reply settles in the next tick | poll once more, find it reaped, settle the timeout, answer false |

A verification, after U4 (the token row is redeemed first in every case):

| Token confirms | Lock taken | Access ended | Answer |
|---|---|---|---|
| current address, already verified | none | not checked again | 200, nothing written |
| current address, not verified | user row (`lockAndFind`) | yes, on the locked copy | 400, nothing written |
| current address, not verified | user row (`lockAndFind`) | no | 200, verified, `EmailVerified` |
| pending address, kept session ended | user row (revoker) | (refused first) | 401 `credentials_changed`, rolled back |
| pending address, no kept session | user row (revoker) | yes, on the locked copy | 400, rolled back, address not confirmed |
| pending address, session current | user row (revoker) | no | 200, the locked copy confirmed and saved |

A pairing completion, after U5, inside one transaction (the server check sits between expiry and completion, as today):

| Locked session | Expired (checked first) | Already completed | Answer |
|---|---|---|---|
| none (deleted or unknown) | - | - | 404, no event |
| found | yes | - | 404, no event |
| found | no | yes | 200 with the server URL, no event |
| found | no | no | 200 with the server URL, completed, one event in the transaction |

### Assumptions

- The three CI failures come from the poll race KTD1 removes. This is inferred from the code. U1's throwaway copy, which widens the window between the two status reads, tests the inference before the change; the CPU-quota loop is unlikely to hit a window of microseconds and serves as the check after it.
- The outbox subscriber writes through the connection the handler's transaction holds, as `PasskeyRegistrationOutboxTransactionTest` shows for passkey registration. U5 confirms it for the pairing event before relying on it.
- The firewall's authentication of the racing verification request does not wait on the disable's row lock. If it does, the child waits earlier and the test's shape stays the same.
- No HTTP caller sends a verification without its access token id: `OAuth2Authenticator` always sets it, so the no-kept-session case is reachable only by dispatching the command directly and is covered by a unit test.
- The busy-start symptom of the slot-stage gap comes from children still starting or refused while they ran (KD1). This is inferred from the code and was not reproduced.
- The primary checkout's `dev.local.json` sets no Docker setting today (it holds only `libraries`); a Docker setting there would still reach the web workflow tests, because the runner reads it unless `CI` is set.

### Risks & Dependencies

- `tests/Unit/Auth/Application/CommandHandler/User/VerifyEmailHandlerTest.php` mocks `findByUuid`; its doubles add `lockAndFind` for the current-address path (KTD4).
- `tests/Unit/Discovery/Application/CommandHandler/CompletePairingHandlerTest.php` mocks the port; it needs a pass-through transaction double (`RevokeTokenHandlerTest` shows one) and the port's outcome.
- The race tests follow `tests/Integration/PasswordChangeSessionRevocationTest.php` (a child request through `startSessionRequest`, `awaitWaitOnThisSession`, commit, `finish`). Their lock probe reads `pg_locks` through one `MATERIALIZED` reference (`docs/solutions/developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md`). They assert through DBAL, because the test process's identity map holds stale entities. Shared fixture helpers in `tests/Fixtures/` are hot spots; a helper the new tests need goes into their own file.
- The verification and discovery endpoints have per-IP limiters (`auth_email_verification_ip`, `discovery_endpoint_ip`); each race test uses its own address.
- `openapi.json` is a shared hot spot; the lead regenerates it (`composer openapi`, in the backend container) when it integrates U4. The generated web client does not carry this endpoint's 400 text.
- Workers' hard-linked `vendor`, `scripts/vendor` and `node_modules` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`). Check them before trusting a gate.
- Commit messages claim only checks the lead ran on the final tree, and attribute worker results (`.agents/skills/verified-commit-claims/SKILL.md`).

### Sequencing

| Group | Units | Owner and order |
|---|---|---|
| Lead | U6, then U7 after the other units have landed | lead, main checkout; owns `ROADMAP.md`, `CONCEPTS.md`, `openapi.json` and the other shared hot spots |
| Runtime | U1 | worker; owns `src/Shared/Infrastructure/Worker/LeaseAgentProcess.php` and the tests in `tests/Unit/Shared/Infrastructure/Worker/` and `tests/Integration/WorkerLeaseAgentTest.php` |
| Coverage | U2, U3 | worker; owns the new `tests/Unit/Recommendation/Infrastructure/Doctrine/ArtistRecommendationMergeTest.php` and `tests/Unit/Favorites/Infrastructure/Doctrine/ArtistFavoriteMergeTest.php`, `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php`, `bin/log-agent.php`, `tests/Unit/Shared/Infrastructure/LogViewer/Agent/CheckpointExchangeTest.php` |
| Auth | U4, then U5 | worker with the postgres specialist's profile; owns `src/Auth/Application/CommandHandler/User/VerifyEmailHandler.php`, the verify endpoint's OpenAPI attribute in `src/Auth/Interface/Controller/User/AuthController.php`, the `src/Discovery/` files U5 names, their unit tests, and the new race tests in `tests/Integration/` |

The three worker groups start together and land in the order they finish. The lead lands U6 while they work.

---

## Implementation Units

### U1. A lease helper settles in the tick that reaps it

**Goal:** the tick that reaps a lease helper always settles its reply, including a helper reaped by `poll`'s own stop request.

**Requirements:** R1.

**Dependencies:** none.

**Files:**
- `src/Shared/Infrastructure/Worker/LeaseAgentProcess.php`
- `tests/Unit/Shared/Infrastructure/Worker/LeasedWorkerRuntimeTest.php` (unchanged; it is the proof)
- `tests/Integration/WorkerLeaseAgentTest.php` (a real-helper test, if one can show the completion)

**Approach:** in `poll`, after `requestStop`, poll the child once more; when it is reaped, fall through to completion, so the call answers false with the recorded failure settled (KTD1).

**Execution note:** no test can force the window, but a throwaway copy can widen it. In a throwaway copy of `poll`, sleep about 20 ms between the child status read and `requestStop`; loop the `database-error-once` case and record its failures at the 4.2 await before KTD1, then its passes with KTD1 and the same sleep. Remove the sleep and never leave it in the tree. Then run the unmodified case in a loop with the lane's container under a CPU quota (`docker update --cpus 0.25` on the lane's `app` container after its migrations, as batches four and five did for `LogAgentTest`). Record each loop's size and counts. If the widened copy never fails before KTD1, the diagnosis is wrong: stop and send the lead the evidence.

**Patterns to follow:** `WorkerSupervisor::stopChildren` (stop, then poll); `testARenewalAnsweredBeforeTheHelperDeadlineCountsWhenTheTickThatReapsItIsLate` in the same test file; `24cd9b40c`, which moved `poll`'s status check first.

**Test scenarios:**
- The existing `database-error-once` and `hang-once` cases pass unchanged; neither asserts which failure category the abandoned renewal carries.
- A helper that exits before its deadline settles its reply in the first tick that reaps it (existing coverage).
- A helper still running at its deadline is stopped and reads as a timeout (existing coverage).
- If `WorkerLeaseAgentTest` can make a helper exit right after its deadline without forcing the window, add a test that its `poll` answers false and the reply is a timeout in the same call. Otherwise record that no deterministic test exists.

**Verification:** the renewal test passes; the widened-window loop fails before KTD1 and passes with it; the CPU-quota loop passes after the change; the native lane's worker tests pass.

### U2. Merge retry limits are pinned by unit tests

**Goal:** tests show that an artist merge gives up after its third unique violation on the moved key and rethrows any other constraint violation after one attempt.

**Requirements:** R2.

**Dependencies:** none.

**Files:**
- `tests/Unit/Recommendation/Infrastructure/Doctrine/ArtistRecommendationMergeTest.php` (new)
- `tests/Unit/Favorites/Infrastructure/Doctrine/ArtistFavoriteMergeTest.php` (new)

**Approach:** stub the entity manager as KTD2 describes, with messages whose first line names `uniq_recommendations_source_target_name_user_id` (recommendations), `uniq_user_favorites_user_id_entity_type_entity_public_id` (favorites) or another key. Count the `transactional()` calls. The production classes do not change.

**Execution note:** these tests cover existing behaviour. Show each fails when its guard is broken in a throwaway copy (the attempt bound raised, the key check removed), and never leave the break in the tree.

**Test scenarios:**
- Recommendations, source end: three violations naming the moved key; the merge rethrows the third exception after three calls, the target end never runs and nothing is detached.
- Recommendations, target end: the source end succeeds, then three violations at the target end; the merge rethrows after three calls there.
- Recommendations: one violation naming another key; the merge rethrows it after one call.
- Recommendations: two violations naming the moved key, then success; the merge goes on to the target end.
- Favorites: three violations naming the moved key; the merge rethrows the third after three calls.
- Favorites: one violation naming another key; the merge rethrows it after one call.

**Verification:** the new unit tests pass; each failed against its broken guard in a throwaway copy.

### U3. The checkpoint read after the wait is tested

**Goal:** a test shows that the `/checkpoint` handler returns an answer published during its last wait.

**Requirements:** R3.

**Dependencies:** none.

**Files:**
- `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php`
- `bin/log-agent.php`
- `tests/Unit/Shared/Infrastructure/LogViewer/Agent/CheckpointExchangeTest.php`

**Approach:**
1. Add the waiting method of KTD3 to `CheckpointExchange`.
2. In `bin/log-agent.php`, call it with `Coroutine::sleep` and `microtime`, keeping the script's status mapping and its 422 for an undecodable answer.

**Execution note:** show that removing the read after the loop fails the last-sleep test, in a throwaway copy.

**Patterns to follow:** the existing tests in `CheckpointExchangeTest` and their `collector()` helper. In the last-sleep test, the sleep callable runs `$exchange->process($collector)` and then moves the fake clock past the deadline; `process()` checks the request's own expiry, which is still in the future, so the test needs no knowledge of the spool's file names.

**Test scenarios:**
- An answer published during the last sleep, with the clock then past the deadline, is returned.
- An answer present before the first check is returned without a sleep.
- No answer by the deadline returns the deadline answer after sleeping until the deadline passes.
- An answer read once is removed, as `result()` does today.

**Verification:** `CheckpointExchangeTest` passes; `LogAgentTest`'s checkpoint tests pass unchanged.

### U4. Email verification refuses an account disabled while it waited

**Goal:** a current-address verification that waits on a disable is refused once the disable commits, and the address stays unverified; the pending path keeps its answers.

**Requirements:** R4.

**Dependencies:** none.

**Files:**
- `src/Auth/Application/CommandHandler/User/VerifyEmailHandler.php`
- `src/Auth/Interface/Controller/User/AuthController.php` (the verify endpoint's 400 description)
- `tests/Unit/Auth/Application/CommandHandler/User/VerifyEmailHandlerTest.php`
- `tests/Integration/EmailVerificationDisableRaceTest.php` (new; it may reuse `PasswordChangeSessionRevocationTest`'s kernel and helpers if they are reachable without editing shared fixtures)

**Approach:** KTD4. Keep the handler's answers and its `EmailVerified` event for a verification that succeeds.

**Execution note:** start with the current-address race test and see it fail with a 200. Use an unverified user: a verified address writes nothing, so its child never waits. Hold the disable open in the test's transaction, start the verification as a child request, wait until it waits on the test's session, then commit and finish.

**Patterns to follow:** `ResetPasswordHandler` (lock, then check); `testALoginWhosePasswordCheckPassedBeforeADisableCommitsGetsNoSession` and `testAResetRacingAnOperatorChangeKeepsTheOperatorsChange` in `PasswordChangeSessionRevocationTest`; `requestEmailChange()` there for the pending variant.

**Test scenarios:**
- A verification of an unverified current address that waits on a disable is refused with 400 after the disable commits; `email_verified_at` stays null and no `EmailVerified` outbox row exists.
- A pending-address confirmation that waits on a disable answers 401 `credentials_changed`, the pending address is not confirmed, and the token can still be redeemed (today's answer, which passes before and after the change).
- A verification with no competing disable succeeds on both paths, as today.
- Unit: an unverified current address is verified on the locked copy; a locked copy whose access has ended is refused without a save.
- Unit: an already verified current address takes no lock.
- Unit: a pending-address confirmation whose locked copy's access has ended is refused with the invalid-token refusal, without confirming the address or advancing the epoch.
- Unit: a pending-address confirmation that goes through confirms and saves the copy `lockAndFind()` returned, not the copy read before the lock.

**Verification:** the current-address race test fails before the change and passes after; `VerifyEmailHandlerTest` and `EmailVerificationHandlersTest` pass; the 400 description names an ended account.

### U5. A pairing code completes once

**Goal:** two concurrent completions of one code record one completion and one event, written in the completion's transaction.

**Requirements:** R5.

**Dependencies:** none.

**Files:**
- `src/Discovery/Application/CommandHandler/CompletePairingHandler.php`
- `src/Discovery/Application/Port/DiscoveryPortInterface.php`
- `src/Discovery/Infrastructure/DiscoveryService.php`
- `src/Discovery/Infrastructure/Doctrine/Repository/PairingSessionRepository.php`
- `tests/Unit/Discovery/Application/CommandHandler/CompletePairingHandlerTest.php`
- `tests/Integration/PairingCompletionRaceTest.php` (new)

**Approach:**
1. Confirm that the outbox writes through the connection the handler's transaction holds (Assumptions).
2. Give the handler the transaction and the port the locking read; the handler checks the locked copy, then completes it (KTD5).
3. Keep today's answers: the server URL for the completing and the repeating caller, 404 for an expired or missing session.

**Execution note:** start with the same-code race test and see it fail with two outbox rows. Hold the first completion open in the test's transaction, start the second as a child request with the same code, wait until it waits on the test's session, then commit and finish.

**Patterns to follow:** `PasswordChangeSessionRevocationTest`'s child-request race; `CompletePairingRefusalTest` for the refusal and repeat answers; `DiscoveryService::createPairingSession`, which already uses `TransactionPortInterface`.

**Test scenarios:**
- Two concurrent completions of one code leave one `discovery.pairing_completed` outbox row for that pairing (counted by event name and pairing id) and one completion time; both callers get 200 with the same server URL.
- A completion that waits while the test deletes the session, as the expiry sweep does, is refused with 404 and writes no event.
- A completion that waits while the test moves the session's expiry into the past is refused with 404, not a server error, and writes no event.
- A repeat completion after the first has committed gets today's answer and writes no event.
- Unit: the handler completes the locked copy and dispatches the event only when every check passes, checks expiry before "already completed", and never completes an expired copy.

**Verification:** the same-code race test fails before the change and passes after; the discovery unit, functional and security tests pass.

### U6. The web workflow tests ignore the caller's Docker target

**Goal:** the web workflow tests give the same result whatever Docker target variables the calling shell sets.

**Requirements:** R6.

**Dependencies:** none.

**Files:**
- `packages/baander-dev-qualification/tests/WebWorkflowTest.php`

**Approach:** KTD6.

**Execution note:** before the change, run the test with `DOCKER_HOST=unix:///nonexistent.sock` and see it fail at its removal assertion. Pointing `BAANDER_DOCKER_EXECUTABLE` or `BAANDER_TOOLING_TARGET_FILE` at a nonexistent path also fails first; never point them at a real client or a captured target. `DOCKER_CONTEXT` and `BAANDER_TEST_DOCKER_CONTEXT` cannot fail first with this fake, which answers every context with its own socket.

**Test scenarios:**
- With `DOCKER_HOST` set to a socket that does not exist, all three tests pass.
- With `BAANDER_DOCKER_EXECUTABLE` and `BAANDER_TOOLING_TARGET_FILE` set to nonexistent paths, all three tests pass.
- With none of the variables set, all three tests pass as today.

**Verification:** the tooling PHPUnit run passes with and without each variable above; `composer check:tooling-source-policy` passes.

### U7. Roadmap record

**Goal:** ROADMAP.md shows what this batch fixed, with evidence, and what stays open.

**Requirements:** R7.

**Dependencies:** U1 to U6.

**Files:**
- `ROADMAP.md`
- `CONCEPTS.md` (only if a unit changes a defined term)

**Approach:**
1. Under "Test-suite running time", move the renewal test from the timing-bound list to a closure with U1's evidence.
2. Under "Security audit and review, November 2026", correct the two authentication race residuals with U4's and U5's evidence, and record the verification's lock-order residual (Scope Boundaries).
3. Under "Playback waiting feedback", replace the slot-stage item with KD1's diagnosis: the worker-side cases marked as inferred, and the rule that forbids the simple fix marked as owner-approved.
4. Under "One-gigabyte worker footprint", close the `DOCKER_HOST` item with U6's evidence and the `dev.local.json` residual.
5. Under "Resume here", list batch six and the review's open items.

**Test expectation:** none -- documentation; the prose-fix audit runs on the edit.

**Verification:** the prose-fix audit traces every lost token to an intended change.

---

## Verification Contract

| Units | Commands and evidence |
|---|---|
| U1 | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Worker/` and `php scripts/test.php run functional tests/Integration/WorkerLeaseAgentTest.php`; the widened-window loop before and with KTD1, and the CPU-quota loop after, with their counts |
| U2 | `php scripts/test.php run unit` on the two new merge tests; each guard broken in a throwaway copy fails its test |
| U3 | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/LogViewer/Agent/CheckpointExchangeTest.php`; `php scripts/test.php run functional tests/Integration/LogAgentTest.php` |
| U4 | `php scripts/test.php run functional tests/Integration/EmailVerificationDisableRaceTest.php` (failing before the change); `php scripts/test.php run unit tests/Unit/Auth/Application/CommandHandler/User/`; `openapi.json` regenerated |
| U5 | `php scripts/test.php run functional tests/Integration/PairingCompletionRaceTest.php` (failing before the change) and `tests/Functional/Discovery/`; `php scripts/test.php run unit tests/Unit/Discovery/` |
| U6 | the tooling PHPUnit run (`phpunit-tooling.xml.dist`) on `WebWorkflowTest`, with and without the variables of U6's scenarios; `composer check:tooling-source-policy` |
| All PHP | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports`; `.php-cs-fixer.tooling.php` on changed files under the packages it lists |
| U7 | the prose-fix audit against a saved copy of ROADMAP.md |

## Definition of Done

- U1 to U7 have landed on `master` and are pushed to both remotes, each with its verification above passed on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit names the checks with their results and its Greptile review.
- If U4's current-address race test or U5's same-code race test did not fail before its change, its handler is unchanged and the roadmap says so.
- No experiment or abandoned attempt remains in the diff; throwaway copies used to break guards are gone.
- `ce-simplify-code` ran per group and `ce-code-review` over the batch; their justified findings are applied.

## Open Questions

- Deferred to implementation: whether `WorkerLeaseAgentTest` can show the completion with a real helper without forcing the window (U1).
- Deferred to implementation: the name of the port's locking read (U5).

## Sources

- `src/Shared/Infrastructure/Worker/LeaseAgentProcess.php` (`poll`), `src/Shared/Infrastructure/Worker/WorkerChildProcess.php` (`requestStop`, which polls first), `src/Shared/Infrastructure/Worker/WorkerSupervisor.php` (`stopChildren`), `tests/Unit/Shared/Infrastructure/Worker/LeasedWorkerRuntimeTest.php` (`await`, the fake clock, the `database-error-once` helper).
- `src/Recommendation/Infrastructure/Doctrine/ArtistRecommendationMerge.php` and `src/Favorites/Infrastructure/Doctrine/ArtistFavoriteMerge.php` (`merge`, `move`, `MOVE_ATTEMPTS`).
- `bin/log-agent.php` (the `/checkpoint` handler's loop), `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php`.
- `src/Auth/Application/CommandHandler/User/VerifyEmailHandler.php`, `src/Auth/Application/Service/CredentialChangeRevoker.php`, `src/Auth/Infrastructure/Doctrine/UserRepository.php` (`lockAndFind`), `ResetPasswordHandler`, `AuthController::verifyEmail` and its OpenAPI responses.
- `src/Discovery/Application/CommandHandler/CompletePairingHandler.php`, `src/Discovery/Infrastructure/DiscoveryService.php`, `src/Discovery/Domain/Model/PairingSession.php` (`complete`), `src/Shared/Infrastructure/Doctrine/DoctrineTransaction.php`, `src/Shared/Domain/Event/Outbox/OutboxRepository.php`.
- `packages/baander-dev-qualification/tests/WebWorkflowTest.php`, `packages/baander-dev-qualification/tests/Support/WebDockerState.php`, `packages/baander-configuration/src/ToolingConfiguration.php` (`environment`), `packages/baander-containers/src/Docker/TargetResolver.php`.
- Slot-stage diagnosis (KD1): `src/Transcode/Application/Service/TranscodeStartupWait.php`, `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php` (`OCCUPIES_SLOT`), `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php`, `TranscodeRuntimeState::claim` and `refuse`, and KTD2 of `docs/plans/2026-12-11-1940-feat-playback-waiting-feedback-plan.md`.
- Learnings: `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md`, `docs/solutions/developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md`, `docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md`, `docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`.
- CI runs 49071018087, 49526697964 and 49819746871 (the renewal test's failures).
