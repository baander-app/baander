---
title: Roadmap Batch Two, December 2026 - Plan
type: fix
date: 2026-12-15
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Two, December 2026 - Plan

## Goal Capsule

- **Objective:** a guest whose expiry has passed cannot reset a password, verify an address, open a WebSocket or join a party, even in the window before the minute sweep. A guest who chose a passkey can sign in again from the web login page. A disabled member's party encodes stop running right after the disable, when they stop counting against the party's slots. The log agent restores intake once its disk has room and loses no record across a restart. The development gateway comes back at its address after a Docker restart. Repeated playback lookups of a folder disc backup no longer walk its whole tree on every request. Each item below either leaves the roadmap's open lists or stays with a recorded finding or an owner question.
- **Means:** fix the second batch of ROADMAP.md "Resume here" item 4 (as of `cd9a589f8`) in seven parallel groups. Behaviour changes are proven by failing-first tests. Items that would change an API contract or narrow a capability are gated units that follow the recorded answers to their owner questions (KTD1, KTD17).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability, or change an API, socket or protocol contract, beyond what a gated unit's owner answer allows: record it in ROADMAP.md and skip the change.
  - A gated unit (U21 to U27) follows the answer recorded in Open Questions (the recommendations, taken 2026-12-15) and nothing beyond it.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - The gateway migration (U19) would remove a volume, run `compose down --volumes` or touch a database or media path: stop. Networks and the gateway container are the only Docker objects it may recreate.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit and is pushed to `origin` and `baander-github` (AGENTS.md); U18 and U19 reach the remotes in one push. Workers in their own linked worktrees take the groups in Sequencing and do not stage or commit. The lead integrates, runs the authoritative checks, commits, and owns the files named under Sequencing. No unit adds a migration (KTD18).
- **Who finishes:** `ce-work` implements and verifies; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Close the second roadmap batch: the remaining server gates for an expired guest, five party server defects, passkey sign-in on the web login page, the log agent's spill defects, the development gateway's address collision, and the PHP side of disc findings S4, S7, S11 and S12. Passkey step-up and the disc bounds that narrow behaviour are planned in full but wait for the owner.

### Problem Frame

The 2026-12-14 batch refused an expired guest at sign-in, refresh and every token-authenticated request, but some paths still read only `users.disabled`. A password reset redemption still accepts an expired guest and can claim the account. A WebSocket ticket issued just before the expiry still opens a socket. A socket opened earlier can still join a party. The party code review left defects with known fixes: a disabled member's encodes run on past `party.max_transcode_slots`, link previews lock the party row for any signed-in user, and a replayed add answers 404. A guest who set up a passkey has no way to sign in again on the web, because the login page has only a password form. The log agent's spill measures the wrong size. It never runs while `prune()` throws, and it moves every source's checkpoint to disk ahead of records still in memory, so a restart skips them silently. After a Docker restart the development gateway can find its pinned address taken, because its network has no reserved range. The disc security review left four PHP findings open, whose fixes mostly need owner decisions that were never answered.

### Key Decisions

- **An expired guest's already-open access still ends at the minute sweep.** Open sockets, signed media URLs and disc menu sessions keep the KTD7 boundary of the 2026-12-14 plan. The new refusals cover new tickets, joins, resets and verifications only. Governs R5.
- **Passkey sign-in is an explicit button, not browser autofill.** Conditional mediation adds an abortable pending request, a re-arm after the 300 s challenge and a request per page load against the per-IP limiter, for no gain a guest needs. Governs R11.
- **The log agent keeps refusing records while full; it never evicts.** Eviction would drop records and change the backpressure contract that `470d106b8` documented, so it needs the owner. Governs R13.
- **Link previews get no route-specific limiter.** Previews already count against the generic per-user API budget, and a dedicated limiter would add a documented 429, an API addition. Governs R8.
- **Changes that alter a contract or narrow a capability wait for the owner:** passkey step-up (six request schemas), the pop-up idle limit and the parked disc menu bounds (S4), the folder entry bound (S7), the titles-per-backup cap (S11) and the pixel-count Source tier (S12). Governs R12, R21, R22, R23, R24, R25.

### Requirements

**Guest expiry on the server**

- R1. A password reset redemption, an email verification redemption and a verification email issue refuse an account whose access ended (disabled, or a guest past its expiry) with the answer a disabled account gets today.
- R2. A WebSocket ticket is refused at issue and at redemption once its guest's expiry has passed; a guest without an expiry keeps its tickets.
- R3. Withdrawn in review: a token pair issued between the access gate and the issuing lock is refused on every request and refresh from the expiry on, so the roadmap records the race instead (Scope Boundaries).
- R4. A socket opened before a guest's expiry cannot join or create a party after it; a guest without an expiry still can.
- R5. The operator and developer docs list the new refusals next to the access that still lasts until the sweep.

**Party server**

- R6. Disabling an account, a guest's expiry included, cancels the member's party encodes that the party grant no longer covers, right after the disable commits; deleting an account leaves no transcode session or runtime state of the member.
- R7. An account deletion does not deadlock over `party_items.added_by` or `party_sessions.host_user_id` with a party turn that updates the user's item and stores a row naming the user, with another deletion or with the ended-party purge, or the roadmap records that none of these cycles reproduces.
- R8. Party and room link previews show the settled party without taking its row lock and without writing anything.
- R9. A replayed queue add answers the revision its request ID first got, even after its media became invisible or parties were switched off.
- R10. A test pins that every not-found cause on the party join path is a `PartyNotFoundException`.

**Passkey sign-in**

- R11. A user with a passkey, a passkey-only guest included, can sign in from the web login page in a browser that can run a passkey ceremony for the instance's origin. The control is absent without WebAuthn support, in Electron and under mock auth; where the origin cannot run the ceremony it shows an unavailable message, and a cancelled prompt is not an error.
- R12. (Gated, OQ1.) A signed-in account with a passkey, a passwordless account included, can confirm a step-up with a passkey instead of its password.

**Log agent**

- R13. While disk reclamation keeps failing, every sweep still runs each maintenance step, the in-memory tier admits records again once the disk has room, and memory and disk stay within their budgets.
- R14. A sweep spills once the tier's live pages pass seven eighths of its budget,
  down to three quarters; the tier refuses records only past its full budget. A
  retiring container's final collection may write up to a fixed 64 MiB headroom past
  the budget; beyond that it is refused and reported as a collection gap. (Amended
  2026-12-15 after the Log group's code review: spilling only past the budget made
  every fill refuse records until the next sweep.)
- R15. After any agent stop, every record of a source up to its on-disk checkpoint is on disk.
- R16. A retiring container's final collection is reported by its own outcome, not by the storage maintenance that follows it in the same tick.
- R17. A Docker source that reconnects inside one agent process resumes from its checkpoint without replaying its boundary window, if a test confirms that it replays today.

**Development gateway**

- R18. Docker never assigns the gateway's pinned address to another container, so the gateway starts at that address after a Docker restart.
- R19. The tooling recreates an existing gateway network that lacks the reserved range in place, with its subnet, the gateway's address and every attached container's aliases unchanged, and touches no volume, database or media.

**Disc findings, PHP side**

- R20. Repeated source lookups of one folder disc backup walk its tree at most once per short interval in each process.
- R21. (Gated, OQ2.) A disc menu session whose Blu-ray pop-up stays open without input ends after the same idle time as a menu.
- R22. (Gated, OQ2.) Parked disc menu runtimes are bounded per worker and in time.
- R23. (Gated, OQ3.) A folder backup with more entries than a disc may hold is refused at scan and at play.
- R24. (Gated, OQ3.) The titles bound per backup are capped, or S11's ingest cost is recorded as accepted.
- R25. (Gated, OQ4.) Source quality qualifies through the smallest tier whose pixel count covers the frame's.

### Success Criteria

- Every ungated unit's ROADMAP.md entry is removed or rewritten to what stays open in that unit's commit; every gated unit's entry names its owner question.
- After the lead's first real gateway migration on this host, `docker network inspect` of the gateway network shows `IPRange` and `Gateway` set, the gateway runs at its old address, and `docker volume ls -q | wc -l` is unchanged.
- The first GitHub CI run on `master` after the batch passes every job, or each failure is traced to a recorded cause unrelated to these units.

### Scope Boundaries

- Left out, with the reason recorded in ROADMAP.md:
  - The party socket error contract: an owner-gated protocol change.
  - `party.state` carrying the whole queue: any delta, cap or split changes the socket payload contract.
  - A member with no following device going away after 60 s: by design (CONCEPTS.md "Away"). Keeping such a member present would block the ready check and change the member-state semantics in the payload.
  - An invitee's decline and an invitation cap: a new route and a narrowed capability, both owner decisions.
  - Recording the acting super admin of an end or removal in the database: it needs a migration and a reader, and every admin action records its actor only in the log today. Owner question, not blocking.
  - Ending an expired guest's open sockets, signed URLs and disc menu sessions at the expiry instead of the sweep: it changes KTD7 of the 2026-12-14 plan.
- Considered and not built:
  - A fence that rechecks an expired guest's access under the issuing row lock (`TokenPairIssuer`, refresh rotation): `OAuth2Authenticator` refuses every request, and `RefreshTokenHandler` every refresh, of an account whose access ended, so a pair issued in that race grants nothing. A disable already advances the credential epoch that `TokenPairIssuer` checks. The race costs a 200 answer and a spent single-use code or setup link for an account whose access already ended.
  - Capping a WebSocket ticket's own expiry at the guest's expiry: R2's redemption check already refuses it. Revisit if a ticket's expiry is ever trusted without that check.
  - Refusing a password reset request for an ended account: the endpoint answers 200 either way and issues no access, and it skips nothing for disabled accounts today.
  - `restart: unless-stopped` on the development gateway: no instance service restarts either, so a gateway restarted alone serves only 502s, and it would hold loopback 443 against runtime qualification. The next `up` or timer run starts it.
  - A route limiter on link previews (Key Decisions).
  - Correcting the OpenAPI descriptions of the passkey options and login responses: the web code reads the envelope directly. It would touch the shared `openapi.json` and generated client for a documentation-only change.
- `ui/rn` and Essentia stay out of scope (AGENTS.md).

#### Deferred to Follow-Up Work

- A client reopen of a disc menu at the title's position after a session ends: new web work plus a real-disc qualification of a positioned `menu root` call.
- Associated-domain files for native passkeys (`apple-app-site-association`, `assetlinks.json`): groundwork for the planned native apps, with no client yet.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Fix or record; gate what needs the owner.** Each ungated unit ends in a fix verified by its tests or in a ROADMAP.md finding that says why it stopped. The roadmap entry changes in the commit that fixes it. Gated units carry the recommended design so they can start on the owner's answer.
- KTD2. **Access-ended checks read a fresh clock and treat a missing expiry as never.** PHP gates call `User::isAccessEndedAt()` with a clock read after the row lock or entity read they bound. SQL predicates use `clock_timestamp()`, never `now()`: `now()` is the transaction's start, which precedes any lock wait and, in functional tests, is the start of DAMA's wrapping transaction. They spell out `guest_expires_at IS NOT NULL`, because a guest with expiry "never" stores NULL and a bare comparison would drop its row. A predicate evaluated before a lock wait can miss an expiry that falls inside the wait; the window is bounded by the lock timeout, and the sweep follows.
- KTD3. **The expiry gets no issuance fence.** A pair issued between the access gate and the issuing lock is refused on first use, because `OAuth2Authenticator` and `RefreshTokenHandler` check `isAccessEndedAt()` with a fresh clock on every request and refresh (Scope Boundaries). The lead rewrites the roadmap's issuance entry to that finding.
- KTD4. **Account departure gets a best-effort after-commit follow-up.** A new Shared port `AccountDepartureFollowUpInterface`, auto-tagged like `AccountDepartureParticipantInterface`, is implemented in Party Infrastructure, because Deptrac lets only Party Infrastructure reach Transcode's party playback contract. Its user-keyed method `endUngrantedOf` goes on the existing `PartyPlaybackEndPortInterface`, whose name the Deptrac contract regex already covers, so `deptrac.yaml` stays untouched. `DisableUserHandler` calls the follow-up after the commit and before `closeLiveConnections`, which can throw. It also calls it on the already-disabled retry path and skips it when the expiry guard refused. A follow-up failure is logged and never fails the disable. A deletion relies on the `ON DELETE CASCADE` of `transcode_sessions.user_id`, `transcode_jobs.owner_user_id` and the runtime state. A test proves that cascade, and the plan captures party IDs before the commit only if that test shows a worker keeps its slot.
- KTD5. **A deletion takes party locks in one order: rooms, then every party it cascades into in ID order, then its leave turn, then explicit nulling.** The parties are the live party, every party with an item the user added, and every party the user hosts. That pass merges with `deleteRoomsOf`'s locking so a single order holds. After the leave turn, `UPDATE`s null `party_items.added_by` and `party_sessions.host_user_id`, so the `DELETE`'s `SET NULL` cascades find no rows. `purgeEnded` selects its batch with `FOR UPDATE SKIP LOCKED`, and a skipped party is purged on the next run. The plan adds no retry loop and no 409, following the house sorted-lock answer (`docs/solutions/architecture-patterns/concurrent-imports-find-or-create-identities-under-sorted-advisory-locks.md`). The unit starts with a reproduction of three cycles: the roadmap's deletion against a party turn that updates an item the user added and then stores a row naming the user, two crossed deletions, and a deletion against the purge. If none deadlocks on `master`, the roadmap records the reproduction and no code changes.
- KTD6. **Previews observe the party without a turn.** `PartyTimelines::observe()` reads the party, members and items at READ COMMITTED without a lock, settles a timeline in memory at the clock's now, and returns without saving, bumping the revision or dispatching events. `PartyRoomReconciler` still persists a settle that falls due. It takes no snapshot transaction, because functional tests run inside DAMA's open transaction.
- KTD7. **A replayed add checks its receipt first.** `AddPartyItemHandler` asks `PartyCommandReceiptPortInterface` for the request ID's revision before `requirePartiesOn()`, the party lookup and the visibility check. A hit runs a no-op turn with that request ID, which answers the stored revision under the lock. A first request racing its own replay can still answer 404 to the replay if the media vanishes inside that window, and the docblock says so.
- KTD8. **The join's not-found contract is pinned by a test, not by a new port.** A functional test drives every not-found condition on the join path through the bus and asserts that each cause is exactly `PartyNotFoundException`, and that each refusal is not a `NotFoundException` at all. `WebSocketController` keeps its base-class match.
- KTD9. **The web passkey sign-in reuses the existing endpoints and the store's session seam.** Request-options decoding and assertion encoding sit next to the registration helpers in `features/settings/utils/webauthn-utils.ts`, in the same hand-rolled unpadded base64url style, with no new dependency. `loginWithPasskey` claims the store's generation and starts the session through `startSession(owner, '/api/auth/login/passkey', …)`, as `completeGuestSetup` does. The hook holds its own pending state during the prompt, as `useGuestSetup.setUpPasskey` does. The button is labelled "Sign in with a passkey" and sits after the password form: many e2e specs find the submit by `/log in/i`, and one checks that Tab moves from email to password. It is hidden without `window.PublicKeyCredential`, in Electron (`window.BaanderElectron`, a `file://` origin) and under mock auth. `NotAllowedError` is a cancel. `SecurityError` maps to an "unavailable at this address" message, which a LAN or other-host origin produces.
- KTD10. **Log agent maintenance steps run independently, and the spill waits for disk room.** `Collector::tick()` runs `prune()`, `compact()` and `pruneToSize()` each in its own `try` and rethrows the first failure afterwards, so the cycle line still names it. Inside `prune()`, the tier's time retention and merge run whether or not the disk part threw. `compact()` spills only while the disk is within its budget, and runs its reclamation in a `finally`. A loose overshoot leaves its full-text merge to `compact()`, which now runs whatever `prune()` did. `pruneToSize()` gains its own merge, bounded like the urgent path's 64 pages a pass, only if the convergence test still fails with the independent steps in place. A final tick reports the collection's outcome and logs a maintenance failure separately.
- KTD11. **The spill measures live pages.** The trigger, target and average use `hotUsedBytes() - hotSchemaBytes`, the terms the insert-time refusal uses. `hotStorageBytes()` (`page_count`) stays as the memory-footprint observer.
- KTD12. **Only the last spilled record's checkpoint reaches disk.** The spill copies rows in arrival order (`seq`) and deletes exactly what it copied. A tier-only table holds each record's checkpoint. Its rows go with their records through an `AFTER DELETE` trigger, which covers the spill, the tier's prune and any later deleter, and a skipped insert writes none. For each source the disk receives the checkpoint of its highest spilled record, or the source's leading checkpoint when the tier holds none of its records. The tier's `sources` rows are seeded from disk at construction, so a restarted session's checkpoints have a row to update. A restart then re-reads every record that had not spilled, up to the tier budget, and the docs say so. The table stays out of the shared `logs` schema, so the disk index needs no rebuild.
- KTD13. **The gateway network reserves its pinned address by keeping Docker's subnet and adding a range.** `Gateway::configure()` keeps creating the network without `--subnet`, so Docker's pool and overlap handling choose the subnet. When the IPv4 IPAM entry lacks `Gateway` = host 1 or `IPRange` = the upper half from `Baander\Deployment\Presets\EdgeSubnet::of()`, the tooling recreates the network with `--subnet <same> --gateway <host 1> --ip-range <upper half>`. The gateway keeps host 2, so every frontend's `allow ${GATEWAY_ADDRESS}` and older controllers stay valid. Only the gateway network is pinned. The private instance networks that `ownedNetwork()` also creates are unchanged. A subnet above /29 is refused through `EdgeSubnet::of`.
- KTD14. **Recreating an existing network is an ownership-checked step under the gateway lock, restored best-effort on failure.** `configure()` lists every attached container, running and stopped (`ps -a --filter network=`), and refuses before any change if one is not this scope's gateway or nginx. It keeps each nginx's aliases and the gateway's running state in memory, brings the gateway project down without `--volumes`, disconnects each nginx, removes and recreates the network with the same subnet, reconnects each nginx with its aliases, and restarts the gateway only if it was running. A failure after the disconnect runs the remaining steps best-effort in a `finally` and rethrows the first failure, naming any container left detached. It writes no journal: a failed migration costs only reachability on this development host, and the developer sees it at once. It never touches a volume.
- KTD15. **The disc backup memo holds only the tree-walk verdict.** A process-local memo with an injected clock and a TTL of 60 s caches `DiscFolderMembers::firstEscape`'s verdict, refusals included. Its key is the confined real backup path, the kind and the library's real root. The library lookup, confinement and presence check still run on every call, so a library path edit or a removed backup is seen at once. A member swapped for a link inside the TTL is still refused when it is opened: FFmpeg, ffprobe and the menu runtime open disc files under Landlock beneath the input path (`abb520d90`). The memo is its own small non-readonly service with no pooled dependency, because `LibraryDiscBackups` is `final readonly` and holds the EntityManager.
- KTD16. **A pop-up idles out under the menu's rule, once the owner agrees.** `DiscMenuSessionStore::renew()` keeps its DQL query and selects an idle flag without the status term. PHP then treats a `menu` session, or a `content` session whose state's overlay is a pop-up, as idle past the menu's 600 s; it reads the overlay the way the store's input path already does. Renewal then fails the whole session, which ends the player's menu return for the rest of the title, so U21 is gated under OQ2. A `content` session without an overlay still never idles until U22.
- KTD17. **Gated units carry the recommended answers in Open Questions.** Each gated unit's Approach implements that recommendation, and an owner answer that differs rewrites the unit before it starts.
- KTD18. **No migration in this batch.** Every fix uses existing columns or the log agent's in-memory SQLite. If implementation finds that a migration is needed, the unit stops and the lead assigns it to one group, with a version after `Version20261214123000`.
- KTD19. **One owner per document.** The Auth group owns `watch-parties.md`, `app-user-guest-expire.md`, `auth-account-security.md` and `real-time-patterns.md`, and writes their end state in U5. The Party group owns `contexts/party.md` and `src/Party/README.md`. The Web group owns `account-recovery.md`. Each of the other groups owns the docs its units name. The lead owns `ROADMAP.md` and `CONCEPTS.md`. The Disc group owns `config/services.yaml` for this batch; another group that needs it asks the lead first.

### High-Level Technical Design

Account departure after commit (U6):

```mermaid
sequenceDiagram
    participant Auth as DisableUserHandler
    participant Tx as Transaction
    participant Party as Party follow-up (Infrastructure)
    participant Transcode as PartyPlaybackEndPortInterface
    participant Live as closeLiveConnections
    Auth->>Tx: lock user, disable, depart (leave turn), commit
    Auth->>Party: departed(userId) after commit
    Party->>Transcode: endUngrantedOf(userId)
    Transcode->>Transcode: cancel each party playback the grant no longer covers
    Party-->>Auth: returns; a failure is logged, never thrown
    Auth->>Live: close the user's sockets
```

Log agent checkpoints through a spill (U16):

```mermaid
flowchart LR
    A[Record read with its checkpoint] --> B[Tier: logs row and per-record checkpoint row in one transaction]
    B --> C{Sweep: live pages over budget and disk within budget?}
    C -- no --> B
    C -- yes --> D[Copy the oldest rows by seq to disk]
    D --> E[Per source: checkpoint of its highest copied seq, or its leading checkpoint if the tier holds none of its rows]
    E --> F[Commit on disk, then delete exactly the copied rows from the tier]
```

Gateway network check in `Gateway::configure()` (U18, U19):

```mermaid
flowchart TD
    S[configure under the gateway lock] --> I[Inspect or create the network]
    I --> P{IPv4 entry has Gateway host 1 and IPRange upper half?}
    P -- yes --> W[Write compose and state records as today]
    P -- no --> O{Every attached container is this scope's gateway or nginx?}
    O -- no --> X[Refuse before any change]
    O -- yes --> M[Keep aliases and running state, gateway down without volumes, disconnect nginx, rm, create with same subnet, reconnect with aliases, restart gateway if it ran]
    M -- failure --> F[finally: remaining steps best-effort, rethrow naming detached containers]
    M --> W
```

### Assumptions

- The owner's instruction of 2026-12-15 approves this batch and the recommended option for each choice, the gated units' owner questions included: the owner said to work autonomously and take the recommended option when prompted, and their standing note of 2026-12-12 names capability and contract decisions as covered. The gated units run last in their groups, so the owner can still redirect one before it starts.
- No external research was run. Each area has direct local patterns: the WebAuthn server, the credential-epoch fence, the party turn and lock order, the preset's `EdgeSubnet`, and the log tier's own tests.
- The CI image's SQLite is assumed to be Debian trixie's 3.46.1, which nobody has checked inside the image. The FTS5 negative merge was measured only on the host's 3.54.1. U14 to U16 run their tests in the CI image, and the worker records the version.
- Nobody has run Docker 29.9.2 and Compose 5.8.1 against a recreated external network. U19's reconnect approach does not depend on Compose recreating containers.
- A real disc's entry and title counts, and any BD-ROM playlist ceiling, are unverified. The gated disc units need them.

### Risks & Dependencies

- The gateway network is shared by every worktree on this host. Any `make preview-up` on code carrying U18 and U19 migrates it, briefly stopping the gateway and reconnecting the persistent instance's nginx. Workers verify U18 and U19 only against the fake daemons. The lead lands them after U13's browser run and runs the first real migration itself, after messaging every live peer. An instance `compose up` inside the rm-to-create window fails, because the gateway lock does not cover it; a rerun succeeds. A network created outside the lock inside that window can take the freed subnet from Docker's pool; the recreate then fails and names the conflict. U18 alone would try to remove the live gateway network on every `up`, so its commit is never pushed without U19.
- U6 edits `DisableUserHandler` and `DeleteUserHandler`, which belong to Auth. The Party group owns them for this batch, and the Auth group does not touch them.
- U8 adds repository methods that the anonymous repository in `tests/Unit/Party/Application/PartyTurns.php` must implement, so the Party group updates it in U8 before U9 and U10 run their unit tests.
- U16 changes what a restart re-reads: up to the tier budget (about 500 MB) instead of one sweep's worth. A container whose Docker log rotated meanwhile reports the existing "replay boundary is missing" issue.
- Functional tests run inside DAMA's open transaction (`phpunit.xml.dist`), so lock-free and second-connection proofs (U8, U9) are Integration tests with committed data through `OUTBOX_TEST_DATABASE_URL`.
- Workers' hard-linked `vendor` and `node_modules` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`); check them before trusting a gate.
- Commit messages claim only checks the lead ran in the foreground on the final tree, and attribute worker results (`.agents/skills/verified-commit-claims/SKILL.md`).

### Sequencing

| Group | Units | Owner and order |
|---|---|---|
| Lead | ROADMAP.md and CONCEPTS.md edits in each unit's commit; `openapi.json` and the generated client for U26; the first real gateway migration after U13; `ce-compound` after U16 | lead, main checkout |
| Auth | U1, U2, U4, then U5 after U7 and U12 land | worker |
| Party | U6, U7, U8, then U9, U10, U11 | worker |
| Web | U12, then U13 | worker |
| Log agent | U14, U15, U16, then U17 | worker |
| Gateway | U18, then U19; separate commits pushed together, after U19's checks and U13 | worker |
| Disc | U20; then U21 to U25 as their owner answers arrive | worker |
| Step-up (gated) | U26 by the Auth worker after U5; U27 by the Web worker after U13 and U26 | workers |

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Reset and verification gates | `ResetPasswordHandler.php`, `VerifyEmailHandler.php`, `EmailVerificationIssuer.php` | none |
| U2 | WebSocket ticket gate | `DoctrineWebSocketTokenStatus.php` | none |
| U3 | Withdrawn: issuance and refresh fences | none | none |
| U4 | Passkey guest signs in again (server proof) | `GuestSetupRedemptionTest.php` | none |
| U5 | Guest and sign-in docs | `watch-parties.md`, `auth-account-security.md` | U1, U2, U4, U7, U12 |
| U6 | Departure ends party encodes | `DisableUserHandler.php`, new Shared port, Party follow-up, `PartyTranscodeSlots.php` | none |
| U7 | Expired guest refused at party join | `PartyUserLocks.php` | none |
| U8 | Deletion lock order | `PartyAccountDeparture.php`, party repositories, `SyncedPartySessionRepository.php` | U6 |
| U9 | Previews without the row lock | `PartyTimelines.php`, `PartySessionController.php`, `PartyRoomViews.php` | U8 |
| U10 | Replayed add answers its revision | `AddPartyItemHandler.php` | U8 |
| U11 | Join not-found pin | `PartyLiveRoomWiringTest.php` | none |
| U12 | Passkey sign-in on the login page | `LoginForm.tsx`, `auth-store.ts`, `webauthn-utils.ts` | none |
| U13 | Passkey sign-in browser spec | new `ui/web/tests/e2e/auth/passkey-login.spec.ts` | U12 |
| U14 | Independent sweep steps | `Collector.php`, `LogIndex.php` | none |
| U15 | Spill by live pages | `LogIndex.php` | U14 |
| U16 | Durable spill checkpoints | `LogIndex.php` | U15 |
| U17 | Docker reconnect certainty | `Collector.php` | U16 |
| U18 | Gateway network range | `Gateway.php` | none |
| U19 | Gateway network migration | `Gateway.php` | U18 |
| U20 | Disc backup walk memo | `LibraryDiscBackups.php`, new memo | none |
| U21 | Pop-up idle (gated) | `DiscMenuSessionStore.php` | OQ2 |
| U22 | Parked disc menu bounds (gated) | `MediaWorkerRunner.php`, `DiscMenuSessionStore.php`, `MediaSlotBounds.php` | U21, OQ2 |
| U23 | Folder entry bound (gated) | `DiscFolderMembers.php` | U20, OQ3 |
| U24 | Titles per backup (gated) | `MovieDiscIngest.php` | OQ3 |
| U25 | Source tier by pixel count (gated) | `QualityTier.php` | OQ4 |
| U26 | Passkey step-up, server (gated) | `StepUpVerifier.php`, six step-up requests | U5, OQ1 |
| U27 | Passkey step-up, web (gated) | `StepUpDialog.tsx` | U13, U26 |

### U1. Reset and verification gates

- **Goal:** a password reset redemption, an email verification redemption and a verification email issue refuse an account whose access ended (KTD2).
- **Requirements:** R1.
- **Files:** `src/Auth/Application/CommandHandler/User/ResetPasswordHandler.php`, `src/Auth/Application/CommandHandler/User/VerifyEmailHandler.php`, `src/Auth/Application/Service/EmailVerificationIssuer.php`, `tests/Unit/Auth/Application/CommandHandler/User/PasswordHandlersTest.php`, `tests/Unit/Auth/Application/CommandHandler/User/VerifyEmailHandlerTest.php`, `tests/Unit/Auth/Application/CommandHandler/User/EmailVerificationHandlersTest.php`, `tests/Functional/Auth/PasswordResetEndpointTest.php`.
- **Approach:**
  1. `ResetPasswordHandler`: replace the `isDisabled()` check after `lockAndFind()` with `isAccessEndedAt()`, using a clock read after the lock returns. The token stays spent, as for a disabled account.
  2. `VerifyEmailHandler`: the same check after `findByUuid()`, which takes no lock, with the clock read after it returns.
  3. `EmailVerificationIssuer`: the same check, so an ended account is sent no link.
- **Execution note:** start with the functional reset test for an expired guest; today it sets the password.
- **Patterns to follow:** the gates `9ef033034` changed, such as `PasswordAuthenticator`.
- **Test scenarios:**
  - An expired guest with a reset token gets the generic 400, the token is spent and the password stays null.
  - A guest extended before the sweep can redeem a reset token.
  - A guest whose expiry is "never" can redeem a reset token.
  - An expired guest's verification token is refused with `EmailVerificationException::invalid()`. The guest gets a pending address through `requestEmailChange()`, since it has none.
  - The issuer sends nothing to an expired guest and still sends to an active one.
- **Verification:** the three unit test files and `PasswordResetEndpointTest` pass.

### U2. WebSocket ticket gate

- **Goal:** a ticket cannot be issued or redeemed for a guest past its expiry (KTD2).
- **Requirements:** R2.
- **Files:** `src/Auth/Infrastructure/Security/DoctrineWebSocketTokenStatus.php`, `src/Auth/Application/Port/WebSocketTokenStatusInterface.php` (docblock), `tests/Integration/OAuthFirewallAcceptanceTest.php`.
- **Approach:** add the NULL-safe guest-expiry term to the statement's `WHERE`, next to `NOT account.disabled`. The statement serves both issue and redemption.
- **Test scenarios:**
  - A `guest expired` case in the `ticketAuthorizationChanges` provider: an external `UPDATE` sets `guest = true` and `guest_expires_at = clock_timestamp() - interval '1 second'`, and redemption is refused.
  - A `guest without expiry` case with `guest = true` and a NULL expiry, whose redemption succeeds.
  - Both cases also run in `OAuthFirewallAcceptanceInRsaModeTest`, which reuses the provider.
- **Verification:** `OAuthFirewallAcceptanceTest` and its RSA twin pass.

### U3. Withdrawn: issuance and refresh fences

The review withdrew this unit (KTD3). No code changes; the lead rewrites the roadmap entry.

### U4. Passkey guest signs in again (server proof)

- **Goal:** prove that a guest set up with a passkey signs in again through the existing passkey login.
- **Requirements:** R11.
- **Files:** `tests/Integration/GuestSetupRedemptionTest.php`.
- **Approach:** reuse `SetsUpGuests` and `tests/Fixtures/Auth/WebAuthnTestCredential.php` without changing the shared fixtures.
- **Test scenarios:**
  - A guest set up with a passkey signs out. `POST /api/auth/passkey/authenticate/options` and then `POST /api/auth/login/passkey` with a DPoP proof issue a token pair whose `user` is the guest.
  - The same guest past its expiry is refused with the disabled account's answer.
- **Verification:** `GuestSetupRedemptionTest` passes.

### U5. Guest and sign-in docs

- **Goal:** the docs list the refusals of R1, R2 and R4 next to what lasts until the sweep, and say how a passkey guest signs in again (KTD19).
- **Requirements:** R5, R11.
- **Dependencies:** U1, U2, U4, U7, U12.
- **Files:** `docs-book/part-1-operator-guide/media/watch-parties.md` (Guest Accounts), `docs-book/part-1-operator-guide/commands/app-user-guest-expire.md`, `docs-book/part-2-developer-guide/contexts/auth-account-security.md`, `docs-book/part-2-developer-guide/architecture/real-time-patterns.md`.
- **Approach:** add password resets, email verification, new WebSocket connections and party joins to the refusal lists, and say that a pair issued in the race with the expiry is refused on first use. Drop "the WebSocket ticket" from the SQL gates that read only `disabled`. Say that a passkey guest signs in again with the login page's passkey button and that a lost device needs a new setup link. Run `prose-fix`.
- **Test expectation:** none -- documentation only.
- **Verification:** `prose-fix` has run, and every statement matches U1, U2, U4, U7 and U12 as landed.

### U6. Departure ends party encodes

- **Goal:** a disabled member's party encodes are cancelled right after the disable commits (KTD4).
- **Requirements:** R6.
- **Files:**
  - Create `src/Shared/Application/Port/AccountDepartureFollowUpInterface.php` and a Party Infrastructure implementation, for example `src/Party/Infrastructure/Departure/PartyDepartureFollowUp.php`.
  - Modify `src/Auth/Application/CommandHandler/User/DisableUserHandler.php`, `src/Auth/Application/CommandHandler/User/DeleteUserHandler.php` (docblock only, unless the cascade test fails), `src/Transcode/Application/Port/PartyPlaybackEndPortInterface.php`, `src/Transcode/Application/Service/PartyTranscodeSlots.php`, `src/Transcode/Infrastructure/Doctrine/PartyTranscodeSessionStore.php` and its port `src/Transcode/Application/Port/PartyTranscodeSessionPort.php`, and the docblock of `src/Party/Infrastructure/EventListener/PartyPlaybackEndListener.php`.
  - Tests: `tests/Functional/Party/PartyPlaybackGrantTest.php`, `tests/Functional/Party/PartyTranscodeSlotTest.php`, `tests/Functional/Party/PartyAccountDepartureTest.php`, `tests/Unit/Auth/Application/CommandHandler/User/DisableEnableUserHandlersTest.php`, `tests/Unit/Auth/Application/CommandHandler/User/UserAdministrationHandlersTest.php`.
  - Docs: `src/Party/README.md`, `docs-book/part-2-developer-guide/contexts/party.md`.
- **Approach:**
  1. `endUngrantedOf(userId)` finds the parties of the user's holding party transcode sessions and calls `endUngranted()` for each. The index on `transcode_sessions.user_id` serves the lookup.
  2. The follow-up runs after the commit and before `closeLiveConnections`, on the already-disabled retry too. It is skipped when the expiry guard refused, and it logs and swallows its own failures.
  3. Deletion: assert the cascade in a test, and change code only if that test shows a slot or runtime state survives.
- **Execution note:** flip `testAMemberWhoseAccountLeavesThePartyIsRefusedOnTheNextSegmentThoughNoEventEndedThePlayback` first. It pins today's gap.
- **Test scenarios:**
  - A disabled member's party playback is `cancelled` after the disable.
  - With `party.max_transcode_slots = 1`, member A encodes, A is disabled, and member B's start is admitted.
  - The expiry sweep's disable cancels the guest's playback the same way.
  - A follow-up that throws is logged, and the disable still succeeds and still closes the sockets.
  - A disable whose transaction rolls back runs no follow-up.
  - A deleted member's transcode sessions, jobs and runtime state rows are gone.
- **Verification:** the Party and Auth handler unit tests and the three functional files pass. Deptrac passes with `deptrac.yaml` unchanged.

### U7. Expired guest refused at party join

- **Goal:** a socket opened before a guest's expiry cannot join or create a party after it (KTD2).
- **Requirements:** R4.
- **Files:** `src/Party/Infrastructure/Doctrine/PartyUserLocks.php`, `tests/Integration/PartyMembershipSerializationTest.php` or a functional join test, and `docs-book/part-2-developer-guide/contexts/party.md`.
- **Approach:** add the NULL-safe guest-expiry term to `holdForJoin`'s `FOR SHARE` statement. The refusal is the disabled account's `AccessDeniedException`.
- **Test scenarios:**
  - An expired guest's join through the bus is refused like a disabled account's.
  - A guest whose expiry is "never" joins.
  - An expired guest's create is refused.
- **Verification:** the chosen test file and the Party unit suite pass.

### U8. Deletion lock order

- **Goal:** an account deletion takes party locks in one order and leaves its cascades nothing to update (KTD5).
- **Requirements:** R7.
- **Dependencies:** U6 (same group, same departure code).
- **Files:**
  - `src/Party/Application/Service/PartyAccountDeparture.php`.
  - `src/Party/Domain/Repository/PartyItemRepositoryInterface.php` and `src/Party/Domain/Repository/SyncedPartySessionRepositoryInterface.php`, with their Doctrine implementations under `src/Party/Infrastructure/Doctrine/Repository/`.
  - `src/Party/Infrastructure/Doctrine/Repository/SyncedPartySessionRepository.php` (`purgeEnded`).
  - `tests/Unit/Party/Application/PartyTurns.php` (the anonymous repository).
  - A new integration test with its fixture under `tests/Fixtures/Party/`.
  - `tests/Functional/Party/PartyAccountDepartureTest.php` and `docs-book/part-2-developer-guide/contexts/party.md`.
- **Approach:**
  1. Reproduce first, with foreign keys kept. The `PartyJoinRaceTest` harness copies tables without them, so either add the keys to the disposable schema or run against the migrated schema. Try the roadmap's cycle, a deletion against a party turn that updates an item the user added and then stores a row naming the user through `PartyGuestList::named()`; two concurrent deletions whose users added items to each other's parties; and a deletion against `purgeEnded`.
  2. If a cycle deadlocks, apply KTD5's order and the purge's `SKIP LOCKED`, then rerun the reproduction.
  3. If none deadlocks, change no code. Hand the lead a finding for ROADMAP.md that names the tests.
- **Execution note:** characterization first; the fix depends on what reproduces.
- **Test scenarios:**
  - A deletion and a party turn that updates the user's item and names the user both finish.
  - Two concurrent deletions that each added an item to the other's party both commit.
  - A deletion and the purge of a party the user hosted both finish, and a party the purge skipped goes on its next run.
  - After a deletion, the items the user added to other parties have `added_by` NULL and keep `added_by_name`.
  - A host's deletion passes the host role before `host_user_id` is nulled.
  - Lock order proof: a child process is observed through `pg_locks` waiting on the expected row, never inspected after a `lock_timeout`.
- **Verification:** the new integration test, `PartyAccountDepartureTest` and the Party unit suite pass.

### U9. Previews without the row lock

- **Goal:** both link previews show the settled party without a lock or a write (KTD6).
- **Requirements:** R8.
- **Dependencies:** U8 (`PartyTurns.php`).
- **Files:** `src/Party/Application/Service/PartyTimelines.php`, `src/Party/Interface/Controller/PartySessionController.php`, `src/Party/Application/Service/PartyRoomViews.php`, `tests/Unit/Party/Application/PartyTurns.php` or the timeline handler tests, `tests/Functional/Controller/PartySessionAccessTest.php`, `tests/Functional/Party/PartyRoomTest.php`, a new integration test for the lock proof, and `docs-book/part-2-developer-guide/contexts/party.md`.
- **Approach:** the session preview stops dispatching `SettlePartyCommand`, and the room preview stops taking a no-op turn. Both call `observe()`. Member-only reads keep their turns.
- **Test scenarios:**
  - Unit: `observe()` saves nothing, dispatches nothing and leaves the revision unchanged.
  - Functional: the preview of a party whose end fell due shows it ended, while `ended_at` and `revision` stay unchanged until a turn settles it.
  - Integration, committed data: the preview answers while a second connection holds the party row `FOR UPDATE`, and the app connection runs under a short `lock_timeout` so a locking preview would fail fast.
  - The existing preview status cases still pass.
- **Verification:** the listed tests pass.

### U10. Replayed add answers its revision

- **Goal:** a replayed add answers its stored revision (KTD7).
- **Requirements:** R9.
- **Dependencies:** U8 (`PartyTurns.php`).
- **Files:** `src/Party/Application/CommandHandler/AddPartyItemHandler.php`, `tests/Functional/Controller/PartyQueueTest.php`, and the Party unit tests if the handler test uses an in-memory receipt.
- **Test scenarios:**
  - An add, then the adder loses access to the video's library, then a replay with the same request ID answers 200 with the first revision, and the queue is unchanged.
  - The same replay after parties were switched off answers the first revision.
  - A new request ID for invisible media still answers 404.
- **Verification:** `PartyQueueTest` and the Party unit suite pass.

### U11. Join not-found pin

- **Goal:** pin that the join path's not-found causes are exactly `PartyNotFoundException` (KTD8).
- **Requirements:** R10.
- **Files:** `tests/Functional/Party/PartyLiveRoomWiringTest.php` or a new `tests/Functional/Party/PartyJoinNotFoundTest.php`.
- **Test scenarios:**
  - Each of an unknown party, a party deleted between lookup and lock, and a returning member whose participation row is gone yields a cause of exactly `PartyNotFoundException`.
  - Ended, barred, not invited, full, in another party and disabled are not `NotFoundException`.
- **Verification:** the test passes.

### U12. Passkey sign-in on the login page

- **Goal:** a passkey user signs in from `/login` (KTD9).
- **Requirements:** R11.
- **Files:**
  - Source: `ui/web/src/features/settings/utils/webauthn-utils.ts`, `ui/web/src/features/auth/stores/auth-store.ts`, a new `ui/web/src/features/auth/hooks/use-passkey-login.ts`, `ui/web/src/features/auth/components/LoginForm.tsx`, `ui/web/src/shared/i18n/locales/en/translation.json`.
  - Tests: `ui/web/src/features/settings/utils/__tests__/webauthn-utils.test.ts`, `ui/web/src/features/auth/stores/__tests__/auth-store.test.ts`, `ui/web/src/features/auth/pages/__tests__/LoginPage.test.tsx`, a hook test.
  - Docs: `docs-book/part-1-operator-guide/administration/account-recovery.md`.
- **Approach:**
  1. Add the request-options decoder and the assertion encoder. The assertion has `{id, rawId, type, response: {clientDataJSON, authenticatorData, signature, userHandle}}` in unpadded base64url, as `WebAuthnTestCredential` produces.
  2. Add the store action and the hook: options, then `navigator.credentials.get`, then `startSession`.
  3. Add the button with its error mapping: 401 is a sign-in failure, 429 is throttled, and 503 with `Retry-After` is unavailable. The button is `type="button"`, shows the busy label and is disabled while the prompt or the session start runs or the store is loading; the password submit is disabled while the ceremony is pending. Passkey failures render in the form's existing `ErrorAlert`, which gains `role="alert"`. Starting either sign-in clears the previous error, and a cancel leaves it cleared.
  4. The existing redirect to the return path covers OAuth consent and deep links.
  5. Follow `ui/DESIGN.md`: the shared `Button`, `textRole`, no literal font sizes, and the Writing rules for the strings.
  6. Correct `account-recovery.md`, which says users fall back to a password.
- **Test scenarios:**
  - The helpers round-trip request options and encode an assertion as the server expects.
  - `loginWithPasskey` signs `/api/auth/login/passkey` with a fresh DPoP key and adopts the session.
  - A store refusal leaves the store signed out.
  - The button is absent without `PublicKeyCredential`, with `window.BaanderElectron` set, and under mock auth.
  - `NotAllowedError` shows nothing, `SecurityError` shows the unavailable message, and a 401 shows the sign-in failure.
  - The password submit is still the only button named "Log in".
  - Each control is disabled while the other sign-in runs.
  - A password error is replaced by a passkey error, and the reverse.
- **Verification:** `yarn --cwd ui/web typecheck`, `lint` and the Vitest files pass.

### U13. Passkey sign-in browser spec

- **Goal:** prove the sign-in in a real browser against a preview.
- **Requirements:** R11.
- **Dependencies:** U12.
- **Files:** a new `ui/web/tests/e2e/auth/passkey-login.spec.ts`.
- **Approach:**
  1. Chromium only. Add a CDP virtual authenticator, as `party/guest-setup-to-sync.spec.ts` does.
  2. Use a disposable account, a guest from the party harness or a capacity fixture, never `admin@baander.test`: a passkey registration advances the shared admin's epoch.
  3. Leave the page (`about:blank`) before closing the context.
- **Test scenarios:**
  - A guest set up with a passkey signs out, signs in on `/login` with "Sign in with a passkey", and lands on its return path.
  - Cancelling the prompt leaves the login form usable.
- **Verification:** the spec passes on the worker's preview through `E2E_BASE_URL=$(make preview-url)`.

### U14. Independent sweep steps

- **Goal:** a failing step no longer skips the others, and intake comes back once the disk has room (KTD10).
- **Requirements:** R13, R16.
- **Files:** `src/Shared/Infrastructure/LogViewer/Agent/Collector.php`, `src/Shared/Infrastructure/LogViewer/LogIndex.php`, `src/Shared/Infrastructure/LogViewer/Agent/CheckpointExchange.php` if the final outcome needs it, `tests/Unit/Shared/Infrastructure/LogViewer/LogIndexTest.php`, `tests/Integration/LogAgentTest.php`.
- **Approach:** `LogIndex` and `Collector` are `final`, so tests build real SQLite states: a disk seeded over budget, a read-only connection holding a read transaction, or a full tier. An injectable sweep interval, like `heartbeatSeconds`, lets a test drive repeated sweeps.
- **Execution note:** write the convergence test first. Add the `pruneToSize()` merge only if it still fails once the steps run independently; otherwise record the finding.
- **Test scenarios:**
  - A sweep whose disk prune throws still merges and vacuums the disk, and still runs the tier's time retention.
  - A disk over budget mostly through full-text pages, by less than budget/16, gets under budget within a bounded number of sweeps.
  - A busy reader plus a full tier keep disk storage within the budget plus one spill batch, and the tier's `page_count` stays bounded.
  - At Collector level, the first tick with an over-budget disk and a full tier still names the exception, and the tier has room after the disk recovers.
  - A final tick whose `pruneToSize()` throws after a successful collect reports the collection complete.
- **Verification:** `LogIndexTest` and `LogAgentTest` pass in the CI image, and the worker records the image's SQLite version.

### U15. Spill by live pages

- **Goal:** the spill decides by live pages (KTD11).
- **Requirements:** R14.
- **Dependencies:** U14.
- **Files:** `src/Shared/Infrastructure/LogViewer/LogIndex.php`, `tests/Unit/Shared/Infrastructure/LogViewer/LogIndexTest.php`.
- **Test scenarios:**
  - A second `compact()` with no new records spills nothing; the disk and tier row counts are unchanged.
  - Over repeated fill and compact cycles, `hotStorageBytes()` levels off below the budget plus the schema plus a small slack.
- **Verification:** `LogIndexTest` passes in the CI image.

### U16. Durable spill checkpoints

- **Goal:** no on-disk checkpoint passes a record that is only in memory (KTD12).
- **Requirements:** R15.
- **Dependencies:** U15.
- **Files:** `src/Shared/Infrastructure/LogViewer/LogIndex.php`, `tests/Unit/Shared/Infrastructure/LogViewer/LogIndexTest.php`, `tests/Integration/LogAgentTest.php`, `docs-book/part-1-operator-guide/operations/log-viewer.md`, `docs-book/part-1-operator-guide/getting-started/system-requirements.md`.
- **Execution note:** start with the LogIndex reproduction: a partial spill, a reopen, and a checkpoint that points past what is on disk.
- **Test scenarios:**
  - One source fills the tier, a partial spill runs, and the index reopens. Every offset up to `checkpoint('a')` is on disk.
  - Source `b` has records an hour older than source `a`'s. After a partial spill the invariant holds for each source.
  - An archive member refused part-way and then partly spilled is not `complete` after a restart.
  - Collector level: a file collected into the tier, a partial spill, a new Collector, and a final tick make every distinct line queryable.
  - A restart with the tier and a known container raises no "Cannot save a checkpoint for an unknown log source." issue.
  - A tier row deleted by time retention leaves no checkpoint row behind.
- **Verification:** both test files pass in the CI image, and `prose-fix` has run on the two docs. After the unit lands, the lead runs `ce-compound` to update the tier learning, adding that a checkpoint flushed with a partial batch must be its last durable record's.

### U17. Docker reconnect certainty

- **Goal:** a Docker source that reconnects inside one process resumes without replaying its boundary window, if a test confirms that it replays today.
- **Requirements:** R17.
- **Dependencies:** U16.
- **Files:** `src/Shared/Infrastructure/LogViewer/Agent/Collector.php`, `tests/Integration/LogAgentTest.php`.
- **Approach:** Since `7cc9db781`, `Collector::$connectedSources` is only unset and read; nothing assigns it. Read that commit and its plan unit for intent before changing anything. Mark a source connected once its session yields a safe checkpoint.
- **Execution note:** write the failing test first. If it passes on today's code, record the finding instead of changing code.
- **Test scenarios:**
  - A container session drains, its stream ends, and a second session in the same Collector produces no duplicate lines (`distinctLines()` equals the line count).
  - A source whose first session never connected still replays its boundary window.
- **Verification:** `LogAgentTest` passes in the CI image.

### U18. Gateway network range

- **Goal:** the gateway network reserves the gateway's address outside Docker's dynamic range (KTD13).
- **Requirements:** R18.
- **Files:** `packages/baander-dev-environment/src/Host/Gateway.php`, `packages/baander-dev-environment/tests/DevelopmentHostTest.php`, `packages/baander-dev-environment/tests/Fixtures/host-gateway-docker.php`, `packages/baander-dev-environment/tests/Support/GatewayDockerState.php`, `packages/baander-dev-environment/tests/Support/RuntimeRecordingRunner.php`, and any other fake that answers a gateway network inspect.
- **Approach:**
  1. Read the IPv4 IPAM entry by family, not position.
  2. Compute the addresses with `EdgeSubnet::of()` instead of the hand-rolled `ip2long` arithmetic.
  3. Give the fakes `IPRange` and `Gateway`. `GatewayDockerState` gains a stateful network model of create, rm, connect, disconnect and `ps -a --filter network=`.
  4. Tests that create directories use mode `0700` (`docs/solutions/developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md`).
- **Test scenarios:**
  - A fresh network is recreated once with Docker's subnet, `--gateway` host 1 and `--ip-range` the upper half, and the gateway's `ipv4_address` is host 2.
  - A network that already has the range causes no `rm` or `create`.
  - A /30 subnet is refused with a clear error.
  - An IPAM list with an IPv6 entry first still yields the IPv4 entry.
  - The foreign owner label is still refused.
- **Verification:** the dev-environment tooling tests, `composer analyse:tooling`, `composer check:tooling-architecture`, `composer check:tooling-format` and `composer check:imports` pass.

### U19. Gateway network migration

- **Goal:** an existing network without the range is recreated in place without touching data (KTD14).
- **Requirements:** R19.
- **Dependencies:** U18.
- **Files:** `packages/baander-dev-environment/src/Host/Gateway.php`, `packages/baander-dev-environment/tests/DevelopmentHostTest.php`, `packages/baander-dev-environment/tests/Support/GatewayDockerState.php`, `docs-book/part-2-developer-guide/getting-started/development-environment.md`.
- **Approach:**
  1. Take the aliases from `docker inspect`. Docker adds the container name itself.
  2. Treat the step as a standing invariant check, not one-off legacy code.
  3. Document the reserved range and the automatic recreate, which leaves volumes untouched.
  4. The lead runs the first real migration (Risks) and checks the network's IPAM, the container set and the volume count before and after. The lead also updates the auto-memory note on the manual gateway workaround.
- **Execution note:** fake daemons only; never run `make preview-up` on this code in a worker.
- **Test scenarios:**
  - An unpinned network with a running gateway, a running nginx and a stopped nginx comes back with the same subnet. Every nginx is reconnected with its `<project>-frontend` and `nginx` aliases, and the gateway restarts at the same address.
  - The gateway is not restarted when it was stopped.
  - No `volume` command and no `--volumes` flag appear in the recorded calls.
  - A foreign container on the network: refusal before any change, and the network is untouched.
  - `create` fails once after `rm`: the `finally` still tries the reconnects and the restart, and the error names the containers left detached.
- **Verification:** the same gates as U18 pass.

### U20. Disc backup walk memo

- **Goal:** repeated lookups of a folder backup reuse its walk verdict for a short time (KTD15).
- **Requirements:** R20.
- **Files:** `src/Library/Infrastructure/LibraryDiscBackups.php`, a new memo class under `src/Library/Infrastructure/`, `config/services.yaml` if the wiring needs it, `tests/Unit/Library/Infrastructure/LibraryDiscBackupsTest.php`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`.
- **Approach:** before relying on a process-wide memo, check whether SwooleBundle pools an EntityManager-dependent service per coroutine, and record the answer in the unit's commit. Follow `.agents/skills/cached-repository/SKILL.md` for key and expiry tests.
- **Test scenarios:**
  - A second resolve inside the TTL does not walk. Make a member escape after the first resolve: it stays accepted inside the TTL and is refused after it.
  - A refusal is memoized too.
  - A different kind, path or root misses the memo.
  - A library path edit or a removed backup is seen on the next call inside the TTL.
- **Verification:** `LibraryDiscBackupsTest`, `tests/Integration/Catalog/DiscTitleBindingTest.php` and PHPStan pass. The threat model row on play-time resolution says the refusal holds within the memo's lifetime, and that Landlock refuses a later swap at open.

### U21. Pop-up idle (gated)

- **Goal:** an open pop-up idles out after the menu's time (KTD16).
- **Requirements:** R21.
- **Dependencies:** the owner's answer to OQ2.
- **Files:** `src/Transcode/Infrastructure/Doctrine/DiscMenuSessionStore.php`, `tests/Integration/Transcode/DiscMenuSessionStoreTest.php`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`.
- **Approach:** follow KTD16: keep the DQL query, select the idle flag without the status term, and decide `menu` or pop-up in PHP from `DiscMenuState::fromArray()`. The member sees the menu's idle message.
- **Test scenarios:**
  - A `content` session with an open pop-up and no input for over 600 s fails at renewal with the menu's idle message.
  - The same session with recent input survives.
  - A `content` session without an overlay still survives (`testATitleIsNeverClosedForIdleness`, until U22).
- **Verification:** `DiscMenuSessionStoreTest` passes.

### U22. Parked disc menu bounds (gated)

- **Goal:** parked disc menu runtimes are bounded per worker and in time (OQ2).
- **Requirements:** R22.
- **Dependencies:** U21 and the owner's answer to OQ2.
- **Files:** `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php`, `src/Transcode/Infrastructure/Doctrine/DiscMenuSessionStore.php`, `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`, `src/Transcode/Infrastructure/Worker/ChannelDiscMenuSlot.php` for an `end` line, and `src/Shared/Application/DTO/MediaSlotBounds.php`. Tests: `MediaWorkerRunnerDiscMenuTest.php` (native lane), `DiscMenuSessionStoreTest.php`, `DiscMenuExecutorTest.php`, `ChannelDiscMenuSlotTest.php` and the `MediaSlotBounds` tests. Docs: the threat model, `docs-book/part-1-operator-guide/media/transcoding.md` and `docs-book/part-2-developer-guide/architecture/worker-runtime.md`.
- **Approach:**
  1. Under the recommended answer, a `content` session with no input for the content limit fails at renewal with its own message.
  2. A `park` beyond the per-worker cap ends the longest-parked child with its own message through a runner-to-child `end` line.
  3. `MediaSlotBounds` counts the cap's pooled connections.
  4. The lead updates CONCEPTS.md "Disc menu session".
- **Test scenarios:**
  - A park beyond the cap ends the longest-parked child and no other.
  - An exited or resumed child leaves the count.
  - A title session past the content limit fails with its message, and one inside it survives.
  - An evicted session's directories are removed.
- **Verification:** the listed tests pass, the native lane included.

### U23. Folder entry bound (gated)

- **Goal:** a folder backup with more entries than the bound is refused at scan and at play (OQ3).
- **Requirements:** R23.
- **Dependencies:** U20 and the owner's answer to OQ3.
- **Files:** `src/Library/Infrastructure/Scanner/DiscFolderMembers.php`, `src/Library/Infrastructure/LibraryDiscBackups.php`, `tests/Unit/Library/Infrastructure/LibraryDiscBackupsTest.php`, `tests/Unit/Library/Infrastructure/Scanner/DirectoryScannerTest.php`, `docs-book/part-1-operator-guide/media/transcoding.md`.
- **Approach:** the walk counts entries and stops past the bound. `firstEscape()` then treats the tree as refused, and the scan's existing warning path skips the folder. The lead updates CONCEPTS.md "Disc backup".
- **Test scenarios:**
  - A tree one entry over the bound is refused with its own message.
  - A tree at the bound resolves.
  - The scan skips an oversize folder with a warning.
- **Verification:** the listed tests pass.

### U24. Titles per backup (gated)

- **Goal:** the titles bound per backup are capped as the owner decides (OQ3).
- **Requirements:** R24.
- **Dependencies:** the owner's answer to OQ3.
- **Files:** `src/Catalog/Application/Service/MovieDiscIngest.php`, `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php` (the unbound-title message), `tests/Integration/Catalog/DiscTitleBindingTest.php`, `tests/Unit/Catalog/Application/Service/MovieDiscIngestFeatureTest.php`, `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`, `src/Catalog/README.md`, `docs-book/part-1-operator-guide/media/transcoding.md`.
- **Approach:** under the recommended answer, no code changes: the lead records S11's cost as accepted. The steps below apply if the owner chooses a cap.
  1. One pure static selection beside `featureKey()` picks the bound titles: longest first, ties to the lowest number, the feature always included.
  2. Binding, probing and extras all use that selection.
  3. The lead updates CONCEPTS.md "Disc title binding".
- **Test scenarios:**
  - A backup over the cap binds the selection, probes only those titles and lists extras from them.
  - A rescan keeps the same set.
  - A menu start of an unbound title fails with its own message.
- **Verification:** the listed tests pass.

### U25. Source tier by pixel count (gated)

- **Goal:** Source quality qualifies by pixel count (OQ4).
- **Requirements:** R25.
- **Dependencies:** the owner's answer to OQ4.
- **Files:** `src/Transcode/Domain/ValueObject/QualityTier.php`, docblocks in `src/Transcode/Infrastructure/VideoQualityChoices.php` and `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php`. Tests: `tests/Unit/Transcode/Domain/ValueObject/QualityTierTest.php`, `tests/Unit/Transcode/Infrastructure/VideoQualityChoicesTest.php`, `tests/Unit/Transcode/Infrastructure/Auth/AuthorizedPlaybackTest.php`, `tests/Unit/Media/DeliveryDecisionServiceTest.php`, `tests/Unit/Transcode/Infrastructure/FFmpeg/EncodePresentationIdentityTest.php`. Docs: `docs-book/part-2-developer-guide/development/video-playback-controls.md` and `docs-book/part-1-operator-guide/media/video-transcoding.md`.
- **Approach:** under the recommended answer, the reference tier is the smallest tier whose pixel count, scaled by the `COMMON_FRAME` tolerance, covers the frame's. Qualification, bitrate and the declared codec level all follow it. `VideoProcessingRules::codecRfc6381` keeps its height-only form through a 16:9 frame. The lead updates CONCEPTS.md "Source quality".
- **Test scenarios:**
  - 5120x1440 and 8192x360 qualify through 4K and 1440p.
  - 1920x1080, 1920x800, 3840x2160 and DCI 4096x2160 keep their tiers.
  - Portrait 1080x1920 qualifies through 1080p.
  - 8192x360 under a `[360p, 480p, 720p]` policy is refused at signing with 422 and reports `sourceQualityAvailable` false.
  - The 1920x1080 presentation identity is unchanged.
- **Verification:** the listed tests pass.

### U26. Passkey step-up, server (gated)

- **Goal:** a passkey assertion is an alternative step-up proof (OQ1).
- **Requirements:** R12.
- **Dependencies:** U5 and the owner's answer to OQ1.
- **Files:**
  - Source: `src/Auth/Application/Service/StepUpVerifier.php`, a step-up options route in `src/Auth/Interface/Controller/Passkey/PasskeyController.php`, `src/Auth/Infrastructure/Security/Passkey/PasskeyService.php` (a user-bound `step-up:<publicId>` ceremony), the six request DTOs under `src/Auth/Interface/Request/`, and `ScopeRouteMap`.
  - Tests: `tests/Functional/Auth/StepUpTest.php` and the route inventory tests (`MutationRouteInventoryTest`, `LimitedRouteInventoryTest`, `OpenApiSpecTest`).
  - Docs: `docs-book/part-2-developer-guide/development/api-authentication.md` and `contexts/auth-account-security.md`.
- **Approach:**
  1. Under the recommended answer, each step-up request accepts either `{currentPassword, totpCode?}` or `{passkey: {challengeKey, response}}`.
  2. The options list the user's credentials, require user verification and expire after 300 s, single-use. The assertion is verified with UV required, behind the same per-account throttle and the same `step_up_failed` answer.
  3. The lead regenerates `openapi.json` and the generated client, and updates CONCEPTS.md "Step-up re-authentication".
- **Test scenarios:**
  - A passkey-only guest changes its email with a passkey step-up.
  - An assertion without UV is refused.
  - Another user's credential is refused.
  - A reused challenge is refused.
  - The throttle counts passkey failures.
  - Password step-up is unchanged.
- **Verification:** the listed tests pass.

### U27. Passkey step-up, web (gated)

- **Goal:** the step-up dialog offers a passkey when the account has one (OQ1).
- **Requirements:** R12.
- **Dependencies:** U13 and U26.
- **Files:** `ui/web/src/features/settings/components/StepUpDialog.tsx` and its tests, and the U12 helpers.
- **Approach:** under the recommended answer, the password form stays first, and a secondary "Use a passkey instead" button, like the guest setup form's, appears when the account has a passkey. A passkey-only account sees only the passkey proof. The options are fetched on click, `StepUpCredentials` becomes a union, and a failed or cancelled assertion keeps the dialog open with its state cleared.
- **Test scenarios:**
  - A passkey-only account sees the passkey proof and no password field.
  - An account with both proofs sees the password form and can switch to the passkey.
  - A cancelled prompt leaves the dialog open.
  - A `step_up_failed` answer shows the existing message.
- **Verification:** the web typecheck, lint and Vitest pass.

---

## Open Questions

These blocked only the gated units. Each recommended answer is what the unit's Approach builds (KTD17). Resolved 2026-12-15: the owner's standing instruction of that day (work through the roadmap autonomously and take the recommended option when prompted) answers OQ1 to OQ4 with their recommendations, so U21 to U27 are no longer gated.

- OQ1 (U26, U27). Passkey step-up changes six request schemas, because `currentPassword` stops being always required, and adds a route. Recommended: a user-bound passkey assertion as an alternative proof in each change request, keeping the owner's earlier rule of one proof per change. The step-up dialog keeps the password form first and offers the passkey when the account has one (U27). The alternative is to leave passkey-only guests unable to change their account and say so in the docs.
- OQ2 (U21, U22). An idle limit on an open pop-up and bounds for parked disc menu runtimes narrow "return to the menu at my position". Recommended:
  - An open pop-up idles out after the menu's 600 s. Renewal fails the whole session, so the player loses its menu return for the rest of the title, and reopening the menu starts the disc over.
  - A `content` session fails after 6 hours without input.
  - A fixed cap of 4 parked children per media worker; a park beyond it ends the longest-parked child with its own message.
  - The cap's pooled connections are counted in `MediaSlotBounds`.
- OQ3 (U23, U24). Recommended for S7: refuse a folder backup with more than 100,000 entries, far above a real disc's tree, which nobody has counted. Recommended for S11: no cap, and the roadmap records S11's cost as accepted. Blu-ray playlists are numbered 00000 to 99999 (`DiscTitle::MAX_NUMBER`), so a cap at the format's ceiling changes nothing, and a crafted backup still costs thousands of probes and Video rows per ingest. A lower longest-first cap would drop menu-reachable titles on discs that ship many decoy playlists.
- OQ4 (U25). Recommended: qualify Source by pixel count with the `COMMON_FRAME` tolerance. It closes both crafted examples, keeps 16:9, 2.39:1 and DCI sources on their tiers, and fixes declared HEVC levels that cannot hold some ultrawide frames. Source bitrates of moved frames change.

---

## Verification Contract

| Gate | Command or channel | Applies to |
|---|---|---|
| Application PHPStan | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` | every PHP unit |
| Imports | `composer check:imports` | every PHP unit |
| Deptrac | inside `make ci` | U6 |
| Unit tests | `bash scripts/test-backend-container.sh <files>` | PHP units |
| Native lane | `bash scripts/test-backend-container.sh tests/Unit/Transcode/Infrastructure/Worker/MediaWorkerRunnerDiscMenuTest.php` | U22 |
| Stack tests | `bash scripts/test-functional-container.sh <files>` | U1, U2, U4 to U11, U14 to U17, U20, U21, U26 |
| Tooling | the dev-environment tests through `phpunit-tooling.xml.dist`, `composer analyse:tooling`, `composer check:tooling-architecture`, `composer check:tooling-format` | U18, U19 |
| Web | `yarn --cwd ui/web typecheck`, `lint`, `vitest run` | U12, U27 |
| Browser | `E2E_BASE_URL=$(make preview-url) corepack yarn e2e:headless <spec>` in `ui/web` | U13 |
| Real host | `docker network inspect` IPAM, `docker ps -a --filter network=`, `docker volume ls -q \| wc -l` before and after, by the lead | U19 |
| Docs | `prose-fix` on changed prose | U5, U6 to U9, U12, U16, U19 to U26 |
| CI | GitHub CI and Forgejo runs on `master` | all |

Run expensive suites one at a time; the backend runners tar the checkout when they start.

---

## Definition of Done

- Every ungated unit's verification holds, and each unit landed as its own commit naming only its files and the checks run on it.
- ROADMAP.md loses or rewrites the entry of each unit in that unit's commit (KTD1). The items in Scope Boundaries' left-out list carry their reasons. Each gated unit not started names its owner question.
- The lead ran the first real gateway migration and recorded the before and after network, container and volume evidence in ROADMAP.md.
- `ce-compound` has run for the log tier learning (after U16).
- No code, test or comment cites a plan id; tests use `baander.app`.
- Abandoned attempts are removed from the diff.
- `ce-code-review` ran over the batch and its justified findings are applied.

---

## Sources

- Gates: `ResetPasswordHandler.php` (the `isDisabled()` check after `lockAndFind`), `VerifyEmailHandler.php:88`, `EmailVerificationIssuer.php:49`, `DoctrineWebSocketTokenStatus.php` (`NOT account.disabled`), `TokenPairIssuer.php:143`, `OAuth2Authenticator.php:177` and `RefreshTokenHandler.php:157` (the withdrawn fence), `PartyUserLocks::holdForJoin`, `User::isGuestExpiredAt` (`User.php:231-234`).
- Departure: `PartyAccountDeparture.php`, `PartyTimelines::takeWithinTransaction`, `PartyTranscodeSlots::endUngranted`, `deptrac.yaml` (Party Application may not reach Transcode's party playback contract), `migrations/Version20261017000000.php` (`transcode_sessions.user_id` cascade).
- Lock order: `migrations/Version20261212140000.php:79` (`fk_party_items_added_by`), `PartyGuestList::named()`, `SyncedPartySessionRepository::purgeEnded`.
- Passkey: `PasskeyController.php` (`passkey_authenticate_options`), `PasskeyLoginController.php`, `auth-store.ts` (`startSession`, `completeGuestSetup`), `use-guest-setup.ts`, `party/guest-setup-to-sync.spec.ts` (virtual authenticator), `StepUpVerifier.php:44-46`, and `docs/plans/2026-11-19-2119-fix-auth-security-hardening-plan.md` (one proof per change).
- Log agent: `LogIndex::spillHot()`, `appendHot()`, `prune()`, `pruneToSize()`, `Collector::tick()`, `bin/log-agent.php` (no spill at exit), `docs/solutions/performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md`, `docs/plans/2026-12-05-1550-fix-log-agent-idle-cost-plan.md` (U5's restart design).
- Gateway: `Gateway::ownedNetwork()`, `Gateway::configure()`, `packages/baander-deployment/src/Presets/EdgeSubnet.php`, `Renderer.php` (the preset passes `gateway` and `ip_range`), `docker/dev/frontend.conf.template` (`allow ${GATEWAY_ADDRESS}`), `785bcc760` (the 2026-12-12 collision).
- Disc: `6ff74e0d1` (failed-probe retry), `ffb7b7dc0` (Source refused when the encoder cannot take the frame), `abb520d90` (FFmpeg under Landlock), the 2026-12-14 batch's `fa0795239`, `bf7a531ef`, `08afbd801`, `b1d2d8b34`, `3592c443c` and `51444ba57`, `DiscMenuSessionStore::renew()`, `MediaWorkerRunner::readSlotChannels()`, `QualityTier::reference()`, `MovieDiscIngest`, and `git show 902812781:ROADMAP.md` (owner decisions 5, 7 and 9).
