---
title: Roadmap Open Items, December 2026 - Plan
type: fix
date: 2026-12-14
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Open Items, December 2026 - Plan

## Goal Capsule

- **Objective:** GitHub CI on `master` and the daily Dependency advisories run pass again; an expired guest can no longer sign in, refresh or call the API from the moment of expiry; a disc menu session whose owner lost library access fails within one renewal; and each of the 23 items below leaves the roadmap's open lists or carries a recorded finding.
- **Means:** fix 23 open items from ROADMAP.md (as of `36737e44d`), each with a failing-first test where behaviour changes, or close it with a recorded finding (KTD1).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A fix would remove or narrow a capability not named in Key Decisions, or change an API or socket contract: record it in ROADMAP.md and skip the change.
  - A change would touch a file under `docker/prod/`: stop; the user must name that file and the change.
  - U5's FFmpeg build fails or changes the component inventory: record the finding and leave the catalog untouched.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit and is pushed to `origin` and `baander-github` (AGENTS.md). Workers in their own worktrees take the groups in Sequencing; the lead integrates, runs the authoritative checks, commits, and owns `ROADMAP.md`, the lock files and the workflow files. The Disc worker writes the batch's one migration (U18); no other unit adds one.
- **Who finishes:** `ce-work` implements and verifies; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied.

---

## Product Contract

### Summary

Close a batch of open ROADMAP.md items that this host can fix and verify: the three checks failing on `master`, three party and guest defects, four disc menu session findings from the December security review, three measured security-layer latency wins, and a set of test, tooling and copy repairs.

### Problem Frame

GitHub CI on `af78d8652` failed `frontend-quality` on an audio-graph timing read, the website job on the `/features/console/` fallback-wrapping check, and the daily advisories run on four drifted image pins, so `master` has had no green run since the party work landed. The party code review and the disc security review left defects with a known fix: an expired guest keeps access until the minute sweep runs, a failed room listener strands party members outside their room, and a viewer whose library access is removed keeps navigating an open disc menu. The security layer latency measurement found an authenticated request spends about 2.6 ms of 4.3 ms in security work and listed changes that keep every check. Smaller items (a stale admin spec, PHPStan errors in an entry point, a floating test image, stale docs and copy) each cost little and stay open only because nobody picked them up.

### Key Decisions

- **An expired guest is refused at sign-in, refresh, setup links and every token-authenticated request from the moment of expiry, not only after the sweep.** The sweep stays the revoker: sockets, streams and disc menu sessions already open end when the minute sweep disables the account. Governs R7.
- **Removing library access ends an open disc menu session.** Governs R13.
- **Removing the inert subtitle readiness gate keeps `TranscodeProcessPool::extractSubtitles()`.** Its last production caller goes away, and AGENTS.md asks before removing a capability. Governs R18.

### Requirements

**Master CI**

- R1. `tests/e2e/audio-graph/playback.spec.ts` "promoted native media owns seek, pause, time updates and volume/mute" passes without depending on when `seeked` fires.
- R2. `/features/console/` passes the 390 px fallback-wrapping check, and its command and family counts match the documented command index.
- R3. `ui/web` and its player package resolve no tar 7, and no tar advisory exception names either project.
- R4. The image drift check reports none of `docker:cli`, `nginx:alpine`, `nginx:alpine3.24` and `buildpack-deps:trixie`, each moved to a reviewed digest.

**Party and guests**

- R5. A room listener failure after a committed leave or end leaves the change's success answer intact, and the remaining members stay in, or get repaired back into, a correct room.
- R7. An expired guest (`guest_expires_at` passed) gets the answer a disabled account gets at sign-in, passkey sign-in, token refresh, every authenticated API request, OAuth code exchanges and guest setup links, from the moment of expiry.
- R8. A guest without an email address sees a readable TOTP label.

**Disc menu sessions**

- R12. Final disc menu sessions older than a day are deleted by the scheduled cache sweep.
- R13. A disc menu session whose owner can no longer read the video's library fails within one renewal.
- R14. Draining a disc menu runtime's error and discarded output reads at most a fixed byte budget per call.
- R15. A navigation that produces more than 64 presentations fails the session with its own message.

**Security layer latency**

- R16. The web server sends small responses without Nagle's delay (`open_tcp_nodelay`).
- R17. The revocation lookup is one scalar read, and the RSA access-token key is parsed once per worker; every check still runs on every request.

**Tests, tooling and docs**

- R18. The inert subtitle readiness gate is removed without changing transcode behaviour.
- R19. The admin browser spec tests the current admin tabs and the old paths' redirects.
- R20. `bin/worker-media-job.php` passes PHPStan without a baseline entry.
- R21. The log collector names the exception of a failed cycle, and a refused file or archive does not stay `gap` once reads succeed again.
- R22. `compose.test.yaml` defaults to the catalog's pinned Redis image.
- R23. The PHP dependency guide's stable-release blockers table matches the lock.
- R24. The five flagged English error strings follow the Writing rule in `ui/DESIGN.md`, `translation.json` uses one apostrophe form, and `ui/ICON-GUIDE.md` reads in the house style.

### Success Criteria

- The first GitHub CI run and Dependency advisories run on `master` after the batch pass every job, or each failure is traced to a recorded cause unrelated to these units.
- The ROADMAP.md entries for every unit are removed or rewritten to what stays open.

### Scope Boundaries

- Owner-gated items stay as recorded: the socket error contract, Web Push `aesgcm`, the `ImageConverter` removal, the DVD caption SEI, the port methods without a caller.
- Hardware, live-deployment and multi-host qualification stay open.
- `ui/rn` and Essentia are out of scope (AGENTS.md).

#### Deferred to Follow-Up Work

- Adopting the FFmpeg image built from the moved `buildpack-deps` pin: the catalog digest, `ImageCatalogTest`, its `SourceExceptions` anchor and the Forgejo tag move together after a component diff and the capability gate.
- The other open roadmap items: web passkey sign-in, the remaining disc findings (S4, S7, S11, S12, N6-N12), the security-latency Redis and token-row-merge items, the development gateway subnet, the hard-linked dependency guard, U7 of the test-suite plan (ParaTest), the party sync calibration.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Fix or record.** Each unit ends in a fix verified by its test where behaviour changes, or by the check its unit names where it declares no test, or in a ROADMAP.md finding that says why it stopped. The roadmap entry for an item changes in the commit that fixes it.
- KTD2. **U1 is a test race.** The fixture's seek runs through the asynchronous session request, and the music adapter updates the clock only after `seeked` (`music-playback-adapter.ts`), as `use-audio-playback.test.ts` pins. The spec polls the clock to 1.25 before taking its one-shot snapshot; the product does not change and the tolerance does not widen (`docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md`).
- KTD3. **U2 rewords, never restyles.** `ui/site/README.md` says to reword the text, not change the CSS. The limits sentence names `app:server:drain:watch` instead of `app:serve`, which is not a documented command. The counts are recounted with the method in `e9b5c7a8b`'s message (research found 183 in 17 families).
- KTD4. **U3 is a lock-only update.** `corepack yarn up -R node-gyp` in both projects resolves tar 8.1.7 under the age gate. The 22 tar exceptions lose the two `ui/web` projects and get reasons that name only the remaining blockers; the checker never flags a stale exception, so the `--advisories-only` report is checked for the absence of `ui/web` evidence.
- KTD5. **U4 and U5 move pins after review.** Each new image's version and creation date are recorded in the commit, as `abe861859` did. `Dockerfile.test`'s Alpine package pins are rechecked by building the proxy test image. U5 moves the FFmpeg build base and lets the image workflow build; adopting that image is deferred.
- KTD6. **Room listeners log after a commit.** `onMemberLeft` logs a failed read and leaves the room to `PartyRoomReconciler`, which removes departed members' sockets; it closes the room without throwing only when the party is gone. `onSessionEnded` closes the room only after the end notices went out, and otherwise logs and leaves notices and emptying to the reconciler. `PartyTimelines::take` therefore dispatches the turn's later events too.
- KTD7. **One access predicate on `User`.** `isAccessEndedAt($at)` is true for a disabled account or an expired guest and replaces the `isDisabled()` access gates listed in Sources. `isDisabled()` keeps its stored meaning, so the sweep still disables, revokes and departs an expired guest. A guest extended before the sweep runs keeps its sessions. Password sign-in still reports the refusal only after the password matches.
- KTD8. **TOTP label falls back to the display name.** The label is the confirmed email address or, without one, the display name, with characters the otpauth format refuses replaced; `StartTotpSetupHandler` returns it, since the controller may not read a repository.
- KTD9. **Scalar revocation read in DQL.** Follows `isSessionCurrent`'s style (`.agents/rules/ddd-repositories.md` allows raw SQL only where DQL has no form). The method joins the cached decorator and the test fakes.
- KTD10. **An RS256 signer that keeps the parsed key.** A small signer, memoized on the key's contents and used only by `RsaAccessTokenSigningKey`, keeps the 2048-bit and key-pair checks. The key object lives for the worker and rotation restarts it, so keeping the parsed key adds no staleness.
- KTD11. **Disc purge in batches with a partial index.** The sweep deletes final sessions older than a day in batches, as `PurgeEndedPartiesHandler` does, backed by a partial index on `(created_at, id)` over the final statuses, named per the database naming page, with its predicate written as PostgreSQL reports it. The index keys on `created_at`, which never changes, so the lease renewals that write `updated_at` every two seconds stay HOT updates; the delete still filters on `updated_at` older than a day and bounds `created_at` at the same cutoff.
- KTD12. **Library access is re-checked in the session loop.** `DiscMenuSessionRun::pump()` checks `LibraryReadScopeProviderInterface::forUser($owner)->allows($libraryId)` after each renewal. It does not reuse `resolve()`, which walks the backup tree.
- KTD13. **Drain budgets through one helper.** `drainErrors()` and `discardOutput()` share a bounded drain helper with `drainOutput()`'s budget shape.
- KTD14. **The presentation cap counts messages per navigation.** The count resets where a new list starts; timed stills and BD-J events still reset it, so the cap bounds one navigation.
- KTD15. **A refused log file or archive is not sticky.** It reports `catching_up` with an issue that the next successful read replaces. A container reconnect stays `gap`, because a refusal clears its connected sources and its history is uncertain.
- KTD16. **PHPStan sees the guard's real type.** The re-entrancy guard in `bin/worker-media-job.php` stays; a holder object or typed property lets PHPStan see a `bool`. `bin/` is not added to the configured paths.
- KTD17. **Curly apostrophes.** `translation.json` uses `’` throughout, matching the hard-coded UI strings; the three tests that match straight apostrophes change with it.
- KTD18. **Compose default from the catalog.** The test compares the compose default with `fixtureRedis` from the catalog, so no literal image reference trips the tooling source policy.

### Assumptions

- The user's standing instruction (2026-12-12, repeated 2026-12-14) to work autonomously and take the recommended option covers the choices in KTD5 to KTD18; each is the option the research recommended.
- Docker Hub may answer 429 to the drift rerun; a run that cannot reach the registry is recorded as not run, and the daily workflow is the evidence.
- Local runs may not reproduce U1's race; the change is judged by the trace in KTD2 and the next GitHub run.

### Risks & Dependencies

- U4 and U5 start long image workflows on push (runner, nginx, about 1.5 h for FFmpeg); push them early and check the runs at later checkpoints.
- U7 and U16 both edit `src/Auth/Infrastructure/Adapter/OAuth/AccessTokenRepository.php`; U16 starts after U7 lands.
- U19 and U21 edit the disc menu session run and the executor tests, and U20 edits the runtime process; one worker takes U18 to U21 in order.
- U18 adds a migration, which `tests/Integration/InitialSchemaMigrationTest.php` must list; timestamps stay after `Version20261213060000`.
- Updating `ui/web/yarn.lock` makes the hard-linked `node_modules` of worker worktrees stale (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`); U3 lands after the web workers finish, or they reinstall.

### Sequencing

| Group | Units | Owner |
|---|---|---|
| Lead | U3, U4, U5, every ROADMAP.md edit | lead, in the main checkout |
| Web | U1, U9, U22 | worker |
| Site | U2, U23 | worker |
| Party and auth | U6, U7, U8, then U16 | worker |
| Security layer latency | U15, U17 | worker |
| Disc | U18, then U19, U20, U21 | worker |
| Tooling and cleanup | U10, U11, U12, U13, U14 | worker |

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Audio-graph seek read | `ui/web/tests/e2e/audio-graph/playback.spec.ts` | none |
| U2 | Console page limits and counts | `ui/site/features/console.php` | none |
| U3 | node-gyp and tar exceptions | `ui/web/yarn.lock`, player `yarn.lock`, `javascript-dependencies.json` | web workers done |
| U4 | Runner and nginx pins | `.github/workflows/runner.yaml`, `docker/nginx/Dockerfile`, `Dockerfile.test` | none |
| U5 | FFmpeg build base pin | `docker/ffmpeg/Dockerfile` | none |
| U6 | Room listeners after commit | `LivePartyRoomListener.php` | none |
| U7 | Expired guests refused | `User.php`, Auth gates | none |
| U8 | Guest TOTP label | `StartTotpSetupHandler.php`, TOTP controller | none |
| U9 | Admin spec | `ui/web/tests/e2e/admin/admin.spec.ts` | none |
| U10 | Media job entry point PHPStan | `bin/worker-media-job.php` | none |
| U11 | Log collector failures and refusals | `bin/log-agent.php`, LogViewer agent | none |
| U12 | Test Redis pin | `compose.test.yaml` | none |
| U13 | Subtitle readiness gate | `TranscodeSessionSubscriber.php` | none |
| U14 | Stable-release blockers table | `php-dependencies.md` | none |
| U15 | TCP_NODELAY | `config/packages/swoole.yaml` | none |
| U16 | Scalar revocation read | Auth access token repositories | U7 |
| U17 | Parsed RSA key | `RsaAccessTokenSigningKey`, new signer | none |
| U18 | Disc session purge | `DiscMenuSessionStore.php`, sweep, migration | none |
| U19 | Disc access re-check | `DiscMenuSessionRun.php` | U18 |
| U20 | Drain budgets | `DiscMenuRuntimeProcess.php` | U19 |
| U21 | Presentation cap | `DiscMenuSessionRun.php` | U20 |
| U22 | English strings | `translation.json` and its tests | none |
| U23 | Icon guide prose | `ui/ICON-GUIDE.md`, site design-system | none |

### U1. Audio-graph seek read

- **Goal:** the spec reads the paused position after the clock has followed the seek (KTD2).
- **Requirements:** R1.
- **Files:** `ui/web/tests/e2e/audio-graph/playback.spec.ts`.
- **Approach:** poll `snapshot().time` to 1.25 before taking `paused`; keep the other assertions on that snapshot.
- **Execution note:** optionally prove the race first by delaying `seeked` in the fixture page locally; do not commit the delay.
- **Test scenarios:**
  - With the change, the case passes 20 repeats in Chromium (`--repeat-each=20`).
  - The full audio-graph suite passes.
- **Verification:** the next GitHub `frontend-quality` run passes the case.

### U2. Console page limits and counts

- **Goal:** the console feature page passes the fallback check and states the current counts (KTD3).
- **Requirements:** R2.
- **Files:** `ui/site/features/console.php`.
- **Approach:**
  1. Recount commands and families from `docs-book/part-1-operator-guide/commands/README.md` and cross-check the `#[AsCommand]` names under `src/`.
  2. Update the description, lead and limit 4; keep the description within 155 characters.
  3. Reword limit 4 until it wraps the same in both faces at 390 px.
- **Patterns to follow:** `7c2f7d62d` and `673b023da` (rewording fixes, commit message lists the claims and their sources).
- **Test scenarios:**
  - `tests/stability.spec.ts` passes for `/features/console/` at 390 and 1440 px.
  - `tests/features.spec.ts` passes for the page.
- **Verification:** `make website-build` passes, the full site browser suite passes, and screenshots in both faces show no changed wrapping.

### U3. node-gyp and tar exceptions

- **Goal:** both web projects lock node-gyp 13.2 and tar 8 and lose their tar exceptions (KTD4).
- **Requirements:** R3.
- **Dependencies:** the Web group has finished, or its workers reinstall.
- **Files:** `ui/web/yarn.lock`, `ui/web/packages/baander-player/yarn.lock`, `packages/baander-dev-dependencies/resources/javascript-dependencies.json`.
- **Approach:** dry run first, then the update in each project, `yarn why tar` showing only 8.x, the 22 exceptions edited, and the advisory check.
- **Test expectation:** none -- lock and policy data; the dependency checks are the proof.
- **Verification:** `--local-only` and `--advisories-only` exit 0, and the advisories report shows no evidence for either `ui/web` project; the web typecheck and test suite pass.

### U4. Runner and nginx pins

- **Goal:** the runner's `docker:cli` and the nginx images sit on reviewed current digests (KTD5).
- **Requirements:** R4.
- **Files:** `.github/workflows/runner.yaml`, `docker/nginx/Dockerfile`, `docker/nginx/Dockerfile.test`.
- **Approach:** re-read each index digest at implementation time, compare the amd64 child with its versioned tag, and move the pins; leave `docker/prod/nginx.conf` untouched.
- **Test expectation:** none -- pin moves; the build and drift checks are the proof.
- **Verification:** the proxy test image builds and reports PHP 8.5.13, `--image-drift` no longer lists the three pins (or is recorded as not run), and `PublicationWorkflowTest` passes.

### U5. FFmpeg build base pin

- **Goal:** the FFmpeg build base sits on the reviewed current `buildpack-deps:trixie` digest (KTD5).
- **Requirements:** R4.
- **Files:** `docker/ffmpeg/Dockerfile`.
- **Approach:** review the new image's Debian point release, move the pin, and push alone so the FFmpeg workflow builds it.
- **Test expectation:** none -- the FFmpeg image workflow is the proof.
- **Verification:** the FFmpeg workflow run on the push succeeds; its result is recorded in ROADMAP.md with adoption deferred.

### U6. Room listeners after commit

- **Goal:** a listener failure after a committed leave or end no longer closes a live room or fails the request (KTD6).
- **Requirements:** R5.
- **Files:** `src/Party/Infrastructure/.../LivePartyRoomListener.php` (exact path at implementation), `tests/Unit/Party/.../LivePartyRoomListenerTest.php`, `tests/Functional/Party/PartyLiveRoomWiringTest.php`.
- **Approach:** replace the close-and-rethrow paths per KTD6; the three tests that pin close-and-rethrow change to the new behaviour.
- **Patterns to follow:** how timeline changes and notices log their failures and leave delivery to `PartyRoomReconciler`.
- **Execution note:** write the new expectations first; they fail against today's listener.
- **Test scenarios:**
  - A leave whose member read fails logs an error, keeps the room open and does not throw.
  - A leave for a party that no longer exists closes the room without throwing.
  - An end whose member read fails logs, does not throw, and the next reconciler tick sends the end notices and empties the room.
  - An end whose notices went out closes the room as today.
  - Integration: a leave over HTTP whose listener fails answers success, and the reconciler then removes the departed member's sockets while the others stay in the room.
- **Verification:** the party unit and functional files pass.

### U7. Expired guests refused

- **Goal:** an expired guest is refused at every access gate from the moment of expiry (KTD7).
- **Requirements:** R7.
- **Files:** `src/Auth/Domain/Model/User.php`, the gates listed in Sources (`PasswordAuthenticator`, `PasskeyAuthenticator`, `PasskeyController`, `OAuth2Authenticator`, `RefreshTokenHandler`, `GuestSetupLinks`, the code-exchange handlers, `AuthorizationRequestValidator`, `Adapter/OAuth/AccessTokenRepository`), their unit tests, `tests/Integration/GuestSetupRedemptionTest.php`, `tests/Functional/Auth/GuestSetupLinkTest.php`, and the docs in Sources.
- **Approach:**
  1. Add the predicate and its unit test.
  2. Replace each `isDisabled()` access gate with it, using the clock each path already holds.
  3. Leave the SQL gates checking `disabled`: the socket ticket, the live chains, and `DoctrineCurrentUserAuthorityReader`, which also backs `LibraryReadScopeProvider::forUser`. Open sockets, signed media fetches, party media and disc menu sessions therefore end when the minute sweep disables the guest and runs the departure; the docs state that window next to the sign-in refusal.
- **Execution note:** start with the integration test that skips the sweep; it fails today with `me` answering 200.
- **Test scenarios:**
  - An expired guest's sign-in gets the disabled account's body, and a wrong password still gets "Invalid credentials".
  - An expired guest's passkey sign-in is refused like a disabled account's.
  - An expired guest's access token no longer authenticates (`me` answers 401) before the sweep runs.
  - An expired guest's refresh is refused (first-party 401, token endpoint `invalid_grant`).
  - An expired guest's setup link inspect answers 410 `invalid`.
  - A guest whose expiry is extended before the sweep signs in again.
  - A non-guest with no expiry is unaffected.
- **Verification:** the Auth unit suites, `GuestSetupRedemptionTest`, `GuestSetupLinkTest` and `OAuthFirewallAcceptanceTest` pass.

### U8. Guest TOTP label

- **Goal:** TOTP setup for a guest without an email shows a readable label (KTD8).
- **Requirements:** R8.
- **Files:** `src/Auth/Application/CommandHandler/.../StartTotpSetupHandler.php`, its DTO, the TOTP controller, their tests.
- **Test scenarios:**
  - A user with an email gets the email as label.
  - A guest with a pending, unconfirmed address gets the display name.
  - A display name containing `:` yields a valid provisioning URI.
- **Verification:** the Auth unit and TOTP functional tests pass; `openapi.json` is unchanged or regenerated with its check.

### U9. Admin spec

- **Goal:** the admin browser spec tests today's tabs and the redirects of the old paths.
- **Requirements:** R19.
- **Files:** `ui/web/tests/e2e/admin/admin.spec.ts`.
- **Approach:** navigate to `/admin?tab=…` for each tab and assert its content; test each old path's redirect with `page.goto` and `toHaveURL`; drop the vacuous conditional assertions.
- **Patterns to follow:** `tests/e2e/admin/spans.spec.ts`, `tests/e2e/styling/forms-admin.spec.ts`.
- **Test scenarios:**
  - The Jobs tab shows the status overview and the jobs table or its empty state.
  - Each of `/admin/monitor`, `/admin/rate-limiters`, `/admin/diagnostics` and `/admin/configuration` lands on its target URL.
- **Verification:** the spec passes in Chromium against this worktree's preview.

### U10. Media job entry point PHPStan

- **Goal:** `bin/worker-media-job.php` reports no PHPStan error (KTD16).
- **Requirements:** R20.
- **Files:** `bin/worker-media-job.php`.
- **Approach:** drop the redundant `is_string` check and give the re-entrancy guard a type PHPStan follows.
- **Test expectation:** none -- the existing worker drills cover the entry point; PHPStan is the proof.
- **Verification:** `make phpstan` on the file reports no error, `php -l` passes, and the media worker unit tests pass.

### U11. Log collector failures and refusals

- **Goal:** a failed collector cycle names its exception, and a refused file or archive recovers from `gap` (KTD15).
- **Requirements:** R21.
- **Files:** `bin/log-agent.php`, `src/Shared/Infrastructure/LogViewer/Agent/Collector.php`, `tests/Integration/LogAgentTest.php`, `tests/Unit/Shared/Infrastructure/LogViewer/`.
- **Approach:** a successful archive read clears the refusal: each member's final source write passes an empty issue list, because the source merge keeps fields a write leaves out, and the archive path's file-level source that the refusal wrote is rewritten as archived without issues.
- **Test scenarios:**
  - An archive refused by a full tier reports `catching_up` with an issue; after a spill and a successful read the archive and its members report `archived` with no issue.
  - A cycle that throws logs a line naming the exception class and message.
  - A file refused by a full tier reports `catching_up` with an issue, and after a spill and a successful read reports current with no issue.
  - A container whose reads are refused reconnects as `gap`.
  - A collector-level test drives the per-file and per-container refusal with `maxStorageBytes: 1`.
  - The SIGTERM test still exits 0 within 2 s.
- **Verification:** the LogViewer unit tests and `LogAgentTest` pass in the CI image.

### U12. Test Redis pin

- **Goal:** `compose.test.yaml` defaults to the catalog's pinned `fixtureRedis` image (KTD18).
- **Requirements:** R22.
- **Files:** `compose.test.yaml`, a tooling test beside `packages/baander-configuration/tests/ImageCatalogTest.php`.
- **Test scenarios:**
  - The compose default equals the catalog's `fixtureRedis` reference; it fails against today's floating default.
- **Verification:** the tooling test, `check:tooling-architecture`, `check:tooling-format` and tooling PHPStan pass.

### U13. Subtitle readiness gate

- **Goal:** the gate that always passes is gone, with no behaviour change (Key Decisions).
- **Requirements:** R18.
- **Files:** `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`, its test file.
- **Approach:** remove the queue, the gate and `testExpiredSubtitleBatchRetiresHelpersAndClearsQueuedTracks`, which reaches the gate by reflection; drop the import that becomes unused; keep `TranscodeProcessPool::extractSubtitles()` and record its lost caller in ROADMAP.md.
- **Test expectation:** none -- a removal of dead code; the existing subscriber and worker tests are the proof.
- **Verification:** the Transcode unit tests pass, PHPStan and the import check report nothing.

### U14. Stable-release blockers table

- **Goal:** the guide's blockers table and the paragraph after it match the lock.
- **Requirements:** R23.
- **Files:** `docs-book/part-2-developer-guide/getting-started/php-dependencies.md`.
- **Approach:** a dated `composer outdated --locked` and `why-not` run in the application image decides the rows; run `prose-fix` on the changed prose.
- **Test expectation:** none -- documentation.
- **Verification:** `make website-build` passes and the `#remaining-stable-release-blockers` anchor resolves.

### U15. TCP_NODELAY

- **Goal:** the web server sets `open_tcp_nodelay`.
- **Requirements:** R16.
- **Files:** `config/packages/swoole.yaml`, `WebExecutionOwnershipTest` (the test that boots the production container and reads the server settings).
- **Test scenarios:**
  - The production container's server settings carry `open_tcp_nodelay` true; it fails today.
- **Verification:** the test passes; the web runtime drill passes.

### U16. Scalar revocation read

- **Goal:** the revocation lookup costs one statement (KTD9).
- **Requirements:** R17.
- **Dependencies:** U7.
- **Files:** `src/Auth/Infrastructure/Adapter/OAuth/AccessTokenRepository.php`, the access token repository interface and its cached decorator, the `TickRepository` test fake, `tests/Integration/OAuthFirewallAcceptanceTest.php`.
- **Test scenarios:**
  - A revoked token is refused although the entity manager holds a stale, unrevoked copy; this follows the "despite stale managed entities" pattern and must be confirmed failing first.
  - A live token is accepted, an unknown token id is treated as revoked as today.
- **Verification:** the Auth unit suites and `OAuthFirewallAcceptanceTest` pass.

### U17. Parsed RSA key

- **Goal:** RSA access-token verification parses the public key once per worker (KTD10).
- **Requirements:** R17.
- **Files:** `RsaAccessTokenSigningKey` and a new signer class beside it, with a unit test.
- **Test scenarios:**
  - The signer verifies a token signed by the key and refuses one signed by another key.
  - A key under 2048 bits is refused as today.
  - Verifying twice with the same key parses it once.
- **Verification:** the Auth unit suites pass, including with `BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`.

### U18. Disc session purge

- **Goal:** the cache sweep deletes final disc menu sessions older than a day (KTD11).
- **Requirements:** R12.
- **Files:** `src/Transcode/Infrastructure/Doctrine/DiscMenuSessionStore.php`, `src/Transcode/Application/CommandHandler/SweepTranscodeCacheHandler.php`, a new migration, `tests/Integration/InitialSchemaMigrationTest.php`, the store and sweep tests, `docs-book/part-2-developer-guide/contexts/transcode.md`.
- **Approach:** follow the postgres-remediation skill and the database naming page for the index; fix the docblocks that say no session is deleted.
- **Patterns to follow:** `SyncedPartySessionRepository::purgeEnded`, `PurgeEndedPartiesHandler`.
- **Test scenarios:**
  - A final session updated two days ago is deleted; one updated an hour ago stays.
  - A live `menu` or `content` session of any age stays.
  - More rows than one batch are deleted over several batches.
  - The migration's `down()` drops the index.
- **Verification:** the store, sweep and schema integration tests pass; the query plan uses the index.

### U19. Disc access re-check

- **Goal:** a session fails within one renewal once its owner loses library access (KTD12).
- **Requirements:** R13.
- **Dependencies:** U18 (same worker).
- **Files:** `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`, `DiscMenuExecutor.php` wiring, `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`.
- **Test scenarios:**
  - A session whose owner loses access to the library fails with an access message at the next renewal.
  - A disabled owner's session fails the same way.
  - A session whose owner keeps access continues.
- **Verification:** the DiscMenu unit tests pass.

### U20. Drain budgets

- **Goal:** each drain call reads at most its byte budget (KTD13).
- **Requirements:** R14.
- **Dependencies:** U19 (same worker).
- **Files:** `src/Transcode/Infrastructure/DiscMenu/DiscMenuRuntimeProcess.php`, its unit test, `fake-disc-menu-runtime.php`.
- **Test scenarios:**
  - A runtime that writes 60 KB to stderr and exits yields at most the budget from one error read; today it yields 60,000 bytes.
  - Discarded output is bounded through the same helper.
- **Verification:** the DiscMenu unit tests pass.

### U21. Presentation cap

- **Goal:** a navigation past 64 presentations fails the session with its own message (KTD14).
- **Requirements:** R15.
- **Dependencies:** U20 (same worker).
- **Files:** `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`, `DiscMenuExecutorTest.php`, `docs-book/part-2-developer-guide/architecture/application-threat-model.md`.
- **Test scenarios:**
  - 65 presentations in one navigation fail the session with the new message, not "A disc menu video could not be prepared."
  - 64 presentations pass.
  - A new list resets the count.
- **Verification:** the DiscMenu unit tests pass.

### U22. English strings

- **Goal:** the five flagged strings say what happened and what to do next, and the file uses curly apostrophes (KTD17).
- **Requirements:** R24.
- **Approach:** `common.error` is the fallback of several auth forms, so its next step fits all of them (try again, and contact the server's administrator if it keeps failing); each of the other four names its own next step.
- **Files:** `ui/web/src/shared/i18n/locales/en/translation.json` and the tests that match the changed text (`PasskeyManagement.test.tsx`, `AccountManagement.test.tsx`, `ResetPasswordPage.test.tsx`, `GuestSetupPage.test.tsx`, `OAuthConsentPage.test.tsx`, `party-menu-entries.test.tsx`, `PartyRoomPage.test.tsx`).
- **Test scenarios:**
  - Each test that matched an old string matches its new text.
- **Verification:** the web typecheck, ESLint and full web suite pass.

### U23. Icon guide prose

- **Goal:** `ui/ICON-GUIDE.md` reads in the house style, and the website still borrows its sections.
- **Requirements:** R24.
- **Files:** `ui/ICON-GUIDE.md`, `ui/site/design-system/index.php`, `ui/site/tests/design-system-iconography.spec.ts`, `ui/site/README.md`.
- **Approach:** run `prose-fix`; heading renames change the borrowed names in the site files together; table edits keep their column counts.
- **Test scenarios:**
  - The iconography spec passes with the renamed headings.
  - The stability spec passes for `/design-system/iconography/`.
- **Verification:** `make website-build` passes.

---

## Verification Contract

| Gate | Command or channel | Applies to |
|---|---|---|
| Application PHPStan | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` | every PHP unit |
| Imports | `composer check:imports` | every PHP unit |
| Tooling gates | `check:tooling-architecture`, `check:tooling-format`, tooling PHPStan | U12 |
| Unit tests | `bash scripts/test-backend-container.sh <files>` | PHP units |
| Stack tests | `bash scripts/test-functional-container.sh <files>` | U6, U7, U16, U18 |
| Log agent | `LogAgentTest` through the backend runner in the CI image | U11 |
| Dependency checks | `php scripts/check-js-dependencies.php --local-only` and `--advisories-only`; `php scripts/check-php-dependencies.php --image-drift` | U3, U4, U5 |
| Web | `yarn --cwd ui/web typecheck`, `lint`, `vitest run` | U1, U3, U9, U22 |
| Audio graph | `corepack yarn test:audio-graph` in `ui/web` | U1 |
| Browser | `E2E_BASE_URL=$(make preview-url) corepack yarn e2e:headless <spec>` | U9 |
| Website | `make website-build`; `corepack yarn test:browser <spec>` in `ui/site` | U2, U14, U23 |
| CI | GitHub CI, Public website and Dependency advisories runs on `master` | all; final evidence for U1, U2, U3, U4 |

Run expensive suites one at a time; the backend runners tar the checkout when they start.

---

## Definition of Done

- Every unit's verification holds, and each unit landed as its own commit naming only its files and the checks run on it.
- ROADMAP.md loses or rewrites the entry of every unit in that unit's commit (KTD1), and records U5's FFmpeg run.
- No code, test or comment cites a plan id; tests use `baander.app`.
- Abandoned attempts are removed from the diff.
- `ce-code-review` ran over the batch and its justified findings are applied.

---

## Sources

- Access gates for U7, with each one's refusal today: `PasswordAuthenticator.php:245`, `PasskeyAuthenticator.php:143`, `PasskeyController.php:510`, `OAuth2Authenticator.php:176`, `RefreshTokenHandler.php:153`, `GuestSetupLinks.php:124`, `ExchangeAuthorizationCodeHandler.php:66`, `ExchangeDeviceCodeHandler.php:76`, `AuthorizationRequestValidator.php:154`, `Adapter/OAuth/AccessTokenRepository.php:61`.
- Docs for U7: `docs-book/part-1-operator-guide/media/watch-parties.md`, `commands/app-user-guest-expire.md`, `docs-book/part-2-developer-guide/contexts/auth-account-security.md`, `auth-oauth-server.md`.
- `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md` (U7: a gate, not a revocation).
- `docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md` (U1).
- `docs/solutions/performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md` (U11).
- `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md` (U5's deferred adoption).
- `docs/verification/security-layer-latency.md` (U15 to U17).
