---
title: xxh3 for Non-Security Digests - Plan
type: perf
date: 2026-12-11
topic: xxh3-non-security-digests
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# xxh3 for Non-Security Digests - Plan

## Goal Capsule

- **Objective** — Baander's own PHP code hashes with xxh3 wherever no attacker or protocol requires a cryptographic hash, so a SHA-256 call always marks a security or protocol use that readers and reviewers can rely on.
- **Product authority** — On 2026-12-11 the user asked to prefer xxh3 over SHA-256 wherever it is usable and makes sense. The user chose to convert every non-security digest, short inputs included, chose a written rule without a CI gate, approved changing the public API format of the playlist revision, the subtitle track keys and the live authorization fingerprint, and chose to reset the development instances instead of keeping the development tooling's state on SHA-256.
- **Means** — A two-way hash rule in the cryptographic inventory and the coding conventions page, applied to every PHP call site (Key Decisions; KTD1–KTD8).
- **Execution profile** — Units land as local commits on a short-lived branch from a freshly fetched `master`. The site survey ran on a worktree 16 commits behind `master`, so the executor repeats the SHA-256 search after branching and classifies any new call before assigning units. The work reaches `master` in one verified checkpoint, after U10 steps 1–4, because the in-place migration edits (KTD6) and the state scope change (U11) stop any instance that still holds the old digests. That checkpoint fast-forwards `master` and pushes it to `origin` and `baander-github`, per `AGENTS.md`. No pull request.
- **Who finishes** — The `ce-work` executor builds and verifies U1–U9 and U11. U10 needs the owner's confirmation before baander.test is torn down and again before its old volumes are deleted.
- **Stop conditions** — Stop and ask before any action on the persistent instance. Stop on a SHA-256 call that no unit classifies and that R1–R3 do not settle, and on a converted value that a reader outside the R9 list consumes. Do not land while a runtime qualification leg is running on `master`. Stop if a preview or a gateway under the old scope appears after U10 step 2.
- **Open blockers** — None.

---

## Product Contract

Product Contract preservation — changed: R9, R11 — on 2026-12-11 the owner added the live authorization fingerprint to the API change and chose a one-time reset of the development instances over recomputation; R1, R2, R7, R8 and R10 were clarified to cover what the planning survey found (code in other languages, secret-bearing records, the container recipe fingerprint, PHP outside the four listed directories, webhook retries that cross a release). R3 was clarified from the plan review, with the owner's approval on 2026-12-11, to separate shared caches whose keys bind values no outside party controls.

### Summary

Baander adopts one rule for choosing a hash. SHA-256 stays where something outside the PHP code fixes the algorithm, where the input is or contains a secret or a token, and where an outside party can shape the input and a collision would matter. Every other digest in PHP moves to xxh3, including keys and revisions the public API and the live protocol expose. Development instances start fresh once instead of carrying old digests.

### Problem Frame

Baander already hashes large media files with xxh3: the music and movie scanners, the transcode copy-source check and audio renditions. Elsewhere the PHP code defaults to SHA-256, in about 480 direct calls: 77 in `src`, 194 in `packages`, 22 in `scripts` and 186 in `tests`. Some must stay SHA-256, such as PKCE, DPoP thumbprints, OCI image digests, build-input pins and stored token digests. Most only detect a change or name a cache entry, a revision, a file or a container.

The [cryptographic inventory](../../docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests), written on 2026-12-02, states the current rule: unkeyed change checks, cache keys and revisions stay SHA-256. SHA-256 therefore has two meanings in the code, and neither a reader nor a reviewer can tell a security digest from a cache key by looking at the call.

The cost is large on whole files and small on short inputs. Measured on 2026-12-11 with PHP 8.5.13 on an AMD Ryzen 7 5800X3D, which has SHA instructions, one run each:

| Input | SHA-256 | xxh3 | xxh128 |
|---|---|---|---|
| 64 bytes | 227 ns | 99 ns | 102 ns |
| 1 KiB | 860 ns | 155 ns | 152 ns |
| 64 KiB in memory | 1.5 GB/s | 23.8 GB/s | 23.9 GB/s |
| 512 MiB file from the page cache | 0.50 s | 0.14 s | 0.15 s |

No run has been observed to be slow because of SHA-256. The change is a standing preference: use the fast hash wherever it is safe.

### Key Decisions

- **Convert every non-security digest, short inputs included.** A short-input call saves under 1 µs; converting those sites too leaves SHA-256 with a single meaning. Governs R4, R7. (session-settled: user-directed — chosen over converting only whole-file hashing, and over converting whole files now with a rule for new code: the user wants xxh3 wherever it is usable and makes sense.)
- **A written rule, without a gate.** Governs R6. (session-settled: user-directed — chosen over a `make ci` check with an exception list of the remaining SHA-256 sites, and over a shared fingerprint helper: a pattern check cannot catch the harmful case, xxh3 where security needs SHA-256, so review against the written rule does that work either way.)
- **The API format of the playlist revision, the subtitle track keys and the live authorization fingerprint changes.** Governs R9. (session-settled: user-directed — chosen over keeping SHA-256 where the API or the live protocol fixes a 64-hex format: there are no production deployments or external clients, and native apps are not built yet.)
- **128 bits for identities, 64 bits for self-comparison.** Across a large set of values a 64-bit digest can collide by chance, while a digest compared only with its own earlier value cannot mix up two items. Governs R5.
- **Development instances start fresh once; old digests are not migrated.** Governs R11. (session-settled: user-directed — chosen over keeping the development tooling's state digests on SHA-256 and over a one-time step that clears and re-captures them: the owner wants the full conversion and approved resetting the persistent instance.)

### Requirements

**The rule**

- R1. SHA-256 stays where something outside Baander's PHP code fixes the algorithm: a protocol or an outside format, such as PKCE, DPoP and JWK thumbprints, OCI image digests, checksum pins of downloaded build inputs, lock-file and patch digests, and the Redis ACL format; code in another language or a shell tool that writes or checks the same value; or a committed record whose inputs cannot be recomputed.
- R2. SHA-256 stays where its input is or contains a secret or a token, such as stored token digests, the refresh limiter subject, the TVDB API key inside a cache key, the container recipe fingerprint over the worker environment, and rendered configuration that embeds credentials.
- R3. SHA-256 stays where an outside party can shape the input and a collision would let one item stand in for another or mix up two parties' data, including digests checked against committed values for content fetched from outside. The rule applies when that party can also know or choose every other input the digest binds; a digest that also binds a value no outside party can know or choose, such as a file's inode and change time or a server-assigned id, falls outside it.
- R4. Every other digest in PHP uses xxh3: change checks, fingerprints, cache keys, revisions, identities and generated names.
- R5. A digest that names or keys an item among others uses xxh128; a digest compared only with the same item's earlier digest may use 64-bit xxh3.
- R6. The cryptographic inventory and the coding conventions page state R1–R5 as the rule for new code, and the inventory's lists of kept and converted hashes match the code.

**Conversion**

- R7. Every SHA-256 call in Baander's own PHP that R1–R3 do not cover moves to xxh3, as does the non-security SHA-1 that names result files in `CpuProcessPool`. This covers `src`, `packages`, `scripts`, `tests`, `bin` and the PHP fixtures under `ui/web/tests`, not the registry relay or the `swoole-bundle` fork.
- R8. Database checks and validators that fix a converted value at 64 hex characters change with it: intro and outro window keys, disc title source revisions, the outro evidence hash, and the deployment profile and operator manifest fingerprints.
- R9. The playlist revision, the subtitle track keys and the live authorization fingerprint move to the new format, and every reader accepts it: the OpenAPI schema, request validators, route requirements, the firewall patterns, the generated API client, the web player's subtitle label parsing and the web live-protocol frame check.
- R10. Within one release, the webhook `Idempotency-Key` stays constant for each notification and webhook pair, so receivers keep deduplicating retries.
- R11. Development instances start fresh once instead of carrying old digests: a preview is removed before its worktree takes the change, and the persistent development instance is reset once with the owner's approval. Mounted media libraries are never touched.

### Success Criteria

- The change lists every SHA-256 call left in PHP with the requirement that keeps it (R1, R2 or R3), so a reviewer can check the split site by site.
- After the switch, the persistent development instance and a fresh preview reach readiness on the converted code, and the web player plays a video with a sidecar subtitle on the preview.

### Scope Boundaries

- A `make ci` check that refuses new SHA-256 calls, and a shared fingerprint helper. Both were declined (see Key Decisions).
- HMAC-SHA-256 MACs, Argon2id password hashing and key derivation.
- The `X-Baander-Client-Fingerprint` header keeps its 64-hex format: clients choose the value and the server only checks it.
- Random values that are not digests, such as webhook secrets and WebSocket tickets.
- The `packages/swoole-bundle` fork keeps its hashes, so its reviewed diff from upstream does not grow.
- TypeScript, C++, Python, shell scripts and Dockerfiles keep their hashes, since none has xxh3 built in and the rule adds no dependency. TypeScript changes only where R9 needs it.
- The registry relay, whose digests are credentials and protocol values.
- MD5 inside PostgreSQL queries of the qualification tooling, since PostgreSQL has no built-in xxh3.
- Widening the existing 64-bit xxh3 sites to xxh128.

Considered and not built:

- A forward migration that rewrites or clears old-format rows. Every instance starts fresh (R11), so it would serve no database; a production installation existing before this lands would change the call.
- Validators that accept both the old and the new length. That is the compatibility path the pre-release policy rules out.
- A removal command for the persistent instance. The reset happens once, with existing commands and Docker (U10); a second planned reset would justify one.

### Deferred to Follow-Up Work

- The library file identity hash. `MusicScanner` and `MovieScanner` name every video and track with a 64-bit xxh3 file digest that is unique across libraries, over files that anyone who can write to a library controls. Under R3 and R5 that value needs a stronger digest, but it is the identity key of every catalog item, so changing it needs its own design for deduplication and rescans. This plan keeps those sites as they are (Scope Boundaries).

### Dependencies / Assumptions

- Every image runs PHP 8.5.13, whose `ext/hash` provides xxh3 and xxh128 ([`Dockerfile`](../../Dockerfile), [`docker/runner/Dockerfile`](../../docker/runner/Dockerfile)).
- The measurements above come from the development host, which has SHA instructions. The application image and CPUs without SHA instructions were not measured.
- The pre-release policy in `AGENTS.md` holds: no production deployment needs the old digests.

### Outstanding Questions

**Resolve Before Planning**

- None.

**Deferred to Implementation**

- Whether the subtitle fixture media under `tests/Fixtures/Transcode/Subtitles/media/` are committed or generated in the CI image, which decides how U9 recomputes `inventory.json`.
- Whether the pre-change `down` in U10 step 3 retires the persistent instance's worker boots through their recorded operator image, or the image is gone and their containers need removing by name.

### Sources / Research

- Current rule: [cryptographic inventory, Integrity digests](../../docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests) and its stored-token rule on line 59; its origin is [the post-quantum secret safety plan](2026-12-02-1854-feat-post-quantum-secret-safety-plan.md).
- Existing xxh3 sites: [`MusicScanner`](../../src/Library/Application/MusicScanner.php#L84), [`MovieScanner`](../../src/Library/Application/MovieScanner.php#L112), [`SourceFileDigest`](../../src/Transcode/Infrastructure/Swoole/SourceFileDigest.php#L56), [`AudioRenditionExecutor`](../../src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php#L197); [the transcode context page](../../docs-book/part-2-developer-guide/contexts/transcode.md) times a 3.09 GB source digest at 0.53–0.65 s.
- Whole-file SHA-256 sites that convert: [`Collector`](../../src/Shared/Infrastructure/LogViewer/Agent/Collector.php#L62), [qualification fixture copy](../../packages/baander-dev-qualification/src/Fixtures/Qualification/Qualification.php#L414), [database dump checkpoint](../../packages/baander-dev-environment/src/Runtime/Database.php#L379). [`DiscMenuPresentationEncoder`](../../src/Transcode/Infrastructure/DiscMenu/DiscMenuPresentationEncoder.php#L133) keeps SHA-256 (KTD2).
- 64-hex checks on converted values: [intro windows](../../migrations/Version20261128220000.php#L39), [outro windows](../../migrations/Version20261128231000.php#L40), [disc title source revision](../../migrations/Version20261201200000.php#L28), [deployment profile](../../migrations/Version20261104120000.php#L31), [operator manifest](../../migrations/Version20261018130000.php#L65), [`OutroDecision`](../../src/Catalog/Application/Model/OutroDecision.php#L21). The [container recipe check](../../migrations/Version20261017000000.php#L1151) stays: [`DeploymentContainerRecipe`](../../src/Shared/Infrastructure/Worker/DeploymentContainerRecipe.php#L123) hashes the worker environment, which holds `APP_SECRET`, `REDIS_PASSWORD` and other credentials (R2).
- API-visible formats: [`ReorderSongsRequest`](../../src/Playlist/Interface/Request/ReorderSongsRequest.php#L22), [`PlaylistController`](../../src/Playlist/Interface/Controller/PlaylistController.php#L321), [subtitle label parsing](../../ui/web/src/features/catalog/hooks/subtitle-selection.ts#L19), [subtitle track key](../../src/Catalog/Infrastructure/VideoSubtitleInventory.php#L125), [live authorization fingerprint](../../src/Shared/Infrastructure/LiveUpdates/DoctrineLiveSnapshotReader.php#L74) with its [frame check](../../src/Shared/Application/LiveUpdates/LiveMessage.php#L28) and [web check](../../ui/web/src/shared/live/protocol.ts#L61).
- Webhook idempotency: [`WebhookDeliveryService`](../../src/Notification/Infrastructure/Webhook/WebhookDeliveryService.php#L160); [the notifications page](../../docs-book/part-1-operator-guide/administration/notifications.md) asks receivers to deduplicate the header and promises no format.
- Client fingerprint: [`OAuth2Authenticator`](../../src/Auth/Infrastructure/Security/OAuth/OAuth2Authenticator.php#L265) compares the header; [`ClientFingerprint`](../../src/Auth/Domain/Model/OAuth/ValueObject/ClientFingerprint.php#L20) checks its 64-hex format.
- Development state that fails closed on changed digests: [`Database`](../../packages/baander-dev-environment/src/Runtime/Database.php#L152) refuses a changed migration hash, [`ReleaseContract`](../../packages/baander-dev-environment/src/State/ReleaseContract.php#L190) refuses changed release inputs, and [`InstanceStateStore`](../../packages/baander-dev-environment/src/State/InstanceStateStore.php#L27) derives the Compose project, volume, systemd unit and gateway names of every instance from a digest of its state root. An instance's project name is written once and then read from its saved state, so a new scope alone does not give the persistent instance a fresh database; and new code refuses to remove an instance whose saved project differs from the recomputed one ([`Updater`](../../packages/baander-dev-environment/src/Release/Updater.php#L541)). The shared gateway's project is recomputed on every instance write, so the first command on new code starts a second gateway on `127.0.0.1:443` while the old one holds it ([`Gateway`](../../packages/baander-dev-environment/src/Host/Gateway.php#L90)).
- Site survey, 2026-12-11: 100 SHA-256 sites in `src` and `scripts`, 194 lines in `packages` and 186 lines in `tests`, each classified against R1–R5. The units below carry the result file by file.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **A record that mixes secret-bearing and plain inputs keeps SHA-256 for every entry (R2).** This covers the generated-input map that `ComposeRuntime` writes and `ReleaseContract` checks, the prepared release inputs that `ReleaseContract` writes and checks (they include `env.json`), the worker preparation map that `Lifecycle` writes and checks, and the deployment preset's `composeHash` in `Preset`. Splitting one record across two algorithms saves under a microsecond per file, and a per-path rule that writer and checker apply differently would refuse every `up` and `down`.
- KTD2. **The disc menu encode cache key keeps SHA-256 (R3).** One encode cache serves every library, and its cell inputs come from disc backups, which the [application threat model](../../docs-book/part-2-developer-guide/architecture/application-threat-model.md) treats as placed by whoever can write to a library; a crafted collision would serve one library's menu for another library's disc. The key binds only the encode arguments, the FFmpeg binary's size and modification time, and the cell contents, which every copy of a commercial disc and every installation of one image share. `DiscMenuEncodeCache` keeps its 64-hex check. The timeline preview and subtitle asset caches also serve every library but convert: their keys also bind the source file's inode and change time, and for subtitles the server-assigned video id, which no outside party can know or choose.
- KTD3. **Keys over metadata-provider data convert to xxh128 (R4, R5); managed artwork names keep SHA-256 (R3).** A crafted collision in `PersonCreditRepository` or `PersonIdentityRepository` grants nothing beyond what editing the provider's data already grants: a credit key is unique only within one work's credits from one record, and a conflict key binds server-assigned person ids. `ManagedVideoArtworkImporter` was first converted on the same argument; the code review of 2026-12-12 showed that poster bytes come from releases and media managers rather than from someone who edits the library, that a crafted image can collide with a known poster under xxh3 whatever library id precedes it, and that the importer reuses a stored image for any video in the library, so it keeps SHA-256.
- KTD4. **Benchmark evidence keeps SHA-256.** The intro and outro benchmarks compare `manifestSha256` and `detectorSourceSha256` with committed records, some over private manifests that cannot be recomputed (R1). Their `fileHash` checks, and the generators that write those values, cover downloaded media (R3).
- KTD5. **The packaged inventory and build evidence keep SHA-256 (R3).** `ApplicationInventory::fileHash` and `scripts/retain-build-evidence.php` hash binaries built from downloaded sources, committed review digests pin the result across builds, and `fileHash` also serves an R1 download-pin check.
- KTD6. **Migration checks change in place.** The CHECK constraints in the migrations that R8 lists are edited where they are defined, with no forward migration and no row rewrite, because no database carries old rows past the switch (R11). `tests/Integration/InitialSchemaMigrationTest.php` inserts only the container recipe hash, which keeps its check. (session-settled: user-directed — inherited from the fresh-instance decision that governs R11.)
- KTD7. **Names that spell the algorithm follow it.** JSON keys and fields named after SHA-256 for a converted value are renamed after the new algorithm: `archive_sha256`, `journalSha256`, `dockerfileTemplateSha256`, `dockerfileSha256`, `frontendManifestSha256`, `fixtureSha256`, `backendSourceSha256`, the `sha256` result key of `MediaClient` and `MediaProbe`, and the subtitle fixture inventory's `sha256` key. A reader of an old file then fails on a missing key instead of comparing digests of two algorithms.
- KTD8. **Lengths are exact.** Validators, CHECKs, OpenAPI patterns and route requirements pin 32 hex characters for xxh128 and 16 for xxh3. Names that truncate a digest keep their current length: 32 hex in `RegisteredDeploymentStart` and `OperatorConfiguration`, 12 hex in `InstanceStateStore`. Where a unit goal says xxh3 without a width, it names the family; the unit's file list names the variant for each site, xxh128 or 64-bit xxh3.

### High-Level Technical Design

The rule as a decision order, which U1 writes into the inventory and every unit applies per site:

```mermaid
flowchart TD
    A[A PHP call computes a digest] --> B{Does a protocol, code in another language or an unrecomputable committed record fix the algorithm?}
    B -- yes --> R1[SHA-256, cite R1]
    B -- no --> C{Is the input, or part of it, a secret or a token?}
    C -- yes --> R2[SHA-256, cite R2]
    C -- no --> D{Can an outside party shape the input, does the digest bind no other per-item value it cannot know or choose, and would a collision let one item stand in for another?}
    D -- yes --> R3[SHA-256, cite R3]
    D -- no --> E{Does the value name or key an item among others?}
    E -- yes --> X128[xxh128, 32 hex]
    E -- no --> X64[xxh3, 16 hex]
```

The instance switch, U10 around U11. New code can neither remove the old instance nor share the old gateway, so the teardown runs on pre-change code before any new-code instance command. The old volumes survive until the owner has seen the fresh instance work:

```mermaid
sequenceDiagram
    participant E as Executor
    participant O as Owner
    participant L as Pre-change code (published launcher)
    participant M as master
    E->>E: Browser checks on the branch preview (old scope), then make preview-remove
    E->>O: Ask to tear down baander.test
    E->>L: down for the persistent instance (old timer off, boots retired)
    E->>E: Record media mounts, move persistent/ aside, stop the old gateway and units
    E->>E: U11 converts the scope and preview id; final checks
    E->>M: Fast-forward and push
    E->>E: make dev-up from up-to-date master with the recorded mounts
    E->>O: Fresh instance ready; ask to delete the old volumes
    E->>E: Delete old-scope volumes, networks, release tags and the moved-aside state
```

### Assumptions

- The qualification metadata transport receives only qualification fixture keys (`MetadataTransport` answers only `qualification-tvdb-key`), so its query digest converts.
- A webhook delivery that Messenger retries or the `failed` transport carries across the switch gets a new `Idempotency-Key` once; no receiver exists yet that would process it twice.
- Clients that cross the switch need no handling. A request with an old playlist revision gets a validation error. A tab on the old bundle drops live frames until it is reloaded. Playback that started before the switch loses its subtitles, because the old track keys match no route. The reset removes stored sessions, playback rows and party members with old subtitle keys.
- Redis keys and cache files written under old digests are deleted with the reset volumes; the persistent instance has no bind-mounted state, so no cleanup code is needed.
- Qualification seeds retained before the change are refused by `--from` afterwards and are regenerated.
- The subtitle fixture inventory checks locally generated files and converts (R4). The intro fixture manifest keeps SHA-256, because the benchmark's `fileHash` check that reads it also covers real media (R3).
- The existing xxh3 and xxh64 sites (`MusicScanner`, `MovieScanner`, `SourceFileDigest`, `AudioRenditionExecutor`, `AudioRenditionFormat`) stay as they are.

### Sequencing

- U1 comes first, so workers classify against the written rule.
- U2, U3, U4, U5, U7 and U8 own disjoint files and may run as parallel workers under the `AGENTS.md` delegation rules. The lead regenerates the OpenAPI document and the web client (U5, then U6) and owns the authoritative checks and the commits.
- U6 follows U5, because both regenerate `openapi.json`.
- The migration edits in U2 and U3 finish before the first branch preview, because a preview created earlier stops on the changed migration hashes.
- U9 follows U1–U8. The U5 browser check runs on a branch preview after U9.
- U10 steps 1–4 follow the browser check. U11 follows them, so no new-code instance command runs while the old gateway or the old persistent instance exists.
- The U9 audit (step 4) runs after U11, on the branch rebased onto current `master`, just before the checkpoint.
- The checkpoint lands after the audit; U10 steps 5–7 follow it.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | State the hash rule in the developer guide | `cryptographic-inventory.md`, `coding-conventions.md` | — |
| U2 | Worker deployment fingerprints | `src/Shared/Infrastructure/Worker/`, two migrations | U1 |
| U3 | Catalog analysis and identity digests | `src/Catalog/`, `ManagedVideoArtworkImporter`, three migrations | U1 |
| U4 | Transcode, playback and process-pool digests | `src/Transcode/`, `src/Session/`, `CpuProcessPool`, `bin/worker-media-job.php` | U1 |
| U5 | API-visible formats | playlist, subtitle and live classes, `openapi.json`, `ui/web` | U1 |
| U6 | Log viewer, webhook, OAuth key set and rate limiter storage | `LogViewer`, `WebhookDeliveryService`, `baander-redis-rate-limiter` | U5 |
| U7 | Development environment state digests | `baander-dev-environment`, `baander-containers`, `baander-deployment` | U1 |
| U8 | Qualification, CI, image, preset and website tooling | `baander-dev-qualification`, `baander-dev-ci`, `baander-images`, `baander-dev-website` | U1 |
| U9 | Test-only digests and the remaining-SHA-256 audit | tests across the repository, the inventory | U1–U8; the audit U11 |
| U10 | Persistent instance reset | none (operational), `ROADMAP.md` | U1–U9 |
| U11 | State scope and preview id | `InstanceStateStore`, `ProcessEnvironment` | U10 steps 1–4 |

### U1. State the hash rule in the developer guide

**Goal:** The inventory and the conventions page carry R1–R5 as the rule, and the inventory lists what keeps SHA-256 and what uses xxh3.

**Requirements:** R1–R6.

**Dependencies:** None.

**Files:**
- `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`
- `docs-book/part-2-developer-guide/development/coding-conventions.md`

**Approach:**
1. Rewrite `### Integrity digests` to state R1–R5 once, in the decision order of the High-Level Technical Design, replacing the 2026-12-02 rule.
2. List the production files that keep SHA-256 under R1, R2 and R3, covering `src`, `packages/*/src` and `scripts`, with KTD1, KTD2, KTD4 and KTD5 as the borderline cases. Correct the entry that calls `composeHash` a non-secret change check (KTD1). Record the library file identity hash of `MusicScanner` and `MovieScanner` as Open under R3, since it is a 64-bit xxh3 over bytes a library writer controls that identifies a video across libraries. Remove the scanners from the list of uses that are not security primitives, and name the deferred follow-up.
3. List the converted digest families with their algorithm. For the timeline preview and subtitle asset caches, name the inputs that keep them outside R3 (KTD2). Change the reverse-search paragraph to search for `xxh3` and `xxh128` calls.
4. Add a short Hashing section to `coding-conventions.md` between Database Conventions and Pipe Operator that states the choice for new code and links the inventory as the rule's owner.

**Test expectation:** none — documentation. Links and the prose-fix audit check it; U9 checks the lists against the code.

**Verification:** A reader can classify a new digest from the conventions page and the inventory alone, and the inventory no longer says that change checks, cache keys and revisions stay SHA-256.

### U2. Worker deployment fingerprints

**Goal:** The deployment profile, operator manifest, admission ledger, readiness and supervisor digests and the worker container name use xxh3; the container recipe fingerprint keeps SHA-256.

**Requirements:** R4, R5, R7, R8; R2 for the recipe.

**Dependencies:** U1.

**Files:**
- `src/Shared/Application/DTO/DeploymentProfile.php` (xxh3)
- `src/Shared/Infrastructure/Worker/DeploymentOperatorManifest.php` (xxh3)
- `src/Shared/Infrastructure/Worker/Autoscaling/AdmissionLedger.php` (xxh3)
- `src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php` (xxh3)
- `src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php`, `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php` (xxh128)
- `src/Shared/Infrastructure/Worker/RegisteredDeploymentStart.php` and its mirror `packages/baander-dev-qualification/src/Fixtures/Worker/OperatorConfiguration.php` (xxh128, 32 hex)
- `src/Shared/Infrastructure/Worker/DoctrineDeploymentInventory.php`
- `migrations/Version20261104120000.php`, `migrations/Version20261018130000.php`
- `docs-book/part-2-developer-guide/architecture/worker-runtime.md`
- Tests: `tests/Integration/WorkerDeploymentInventoryTest.php`, `tests/Integration/WorkerDeploymentRetirementTest.php`, `tests/Support/DeploymentJournalFixture.php`, `tests/Fixtures/Worker/worker-command-check.php`, `tests/Unit/Shared/Infrastructure/Worker/DeploymentOperatorManifestTest.php`, `tests/Unit/Shared/Infrastructure/Worker/Autoscaling/AdmissionLedgerTest.php`, `tests/Unit/Shared/Infrastructure/Worker/WorkerReadinessObservationTest.php`, `tests/Functional/Shared/WorkerProfileHealthTest.php`, `tests/Integration/RegisteredDeploymentStartTest.php`, `tests/Integration/DockerDeploymentCreateTest.php`, `tests/Integration/MediaWorkerAuthorityTest.php`
- Unchanged: `src/Shared/Infrastructure/Worker/DeploymentContainerRecipe.php` and its copy in `packages/baander-dev-environment/tests/Support/DeploymentContainerRecipe.php` (R2).

**Approach:**
1. Convert each site per R5 and KTD8.
2. Edit the profile fingerprint and manifest hash CHECKs in place (KTD6); the recipe hash keeps its 64-hex check.
3. Replace the shared 64-hex check in `DoctrineDeploymentInventory` with per-field checks whose messages name the field instead of SHA-256.
4. In fixtures, change only the stand-ins for converted fields. `WorkerDeploymentInventoryTest`, `WorkerDeploymentRetirementTest` and `DeploymentJournalFixture` mix them with Docker IDs and recipe hashes, which stay 64 hex.
5. Correct the 64-hex statement in `worker-runtime.md`.

**Patterns to follow:** `src/Transcode/Infrastructure/Swoole/SourceFileDigest.php` for xxh3 use.

**Test scenarios:**
- Two equal deployment profiles give the same 16-hex fingerprint; changing one numeric setting changes it.
- A boot row with a 64-hex profile fingerprint violates `chk_worker_deployment_boots_deployment_profile_fingerprint`; a 16-hex one is accepted.
- The inventory refuses a manifest hash of the wrong length with a message that names the field, still accepts a 64-hex recipe hash and refuses a 32-hex one.
- `WorkerProfileHealth` reports a mismatch when the active boot's fingerprint differs from the running profile and healthy when they match.
- `RegisteredDeploymentStart` and `OperatorConfiguration` produce the same 32-hex name segment for one namespace.
- A worker's readiness confirms when `WorkerSupervisorRunner` and `WorkerReadinessObservation` compute the digest of one readiness record; if they disagree, readiness never confirms.
- The admission ledger's `profileHash` changes when either the autoscaling or the deployment profile changes.

**Verification:** The listed tests pass, and `DeploymentContainerRecipe` still calls SHA-256.

### U3. Catalog analysis and identity digests

**Goal:** Intro and outro window keys, outro evidence, disc title source revisions and bindings, video match review cursors, person credit and identity keys, managed artwork names and the TVDB non-secret cache key use xxh3.

**Requirements:** R4, R5, R7, R8.

**Dependencies:** U1.

**Files:**
- `src/Catalog/Application/Intro/IntroDetector.php`, `src/Catalog/Application/Outro/OutroDetector.php` (xxh128)
- `src/Catalog/Application/Outro/OutroEvidence.php` (xxh3) and the validator in `src/Catalog/Application/Model/OutroDecision.php`
- `src/Catalog/Domain/ValueObject/DiscSourceRevision.php` (xxh3) and `src/Catalog/Domain/Model/DiscTitleBinding.php` (xxh128, with its validator)
- `src/Catalog/Infrastructure/Doctrine/Query/VideoMatchReviewReadQuery.php` (xxh128)
- `src/Catalog/Infrastructure/Doctrine/Repository/PersonCreditRepository.php`, `src/Catalog/Infrastructure/Doctrine/Repository/PersonIdentityRepository.php` (xxh128, KTD3)
- `src/Media/Infrastructure/ManagedVideoArtworkImporter.php` (xxh128, KTD3)
- `src/Metadata/Infrastructure/Api/Tvdb/TvdbAdapter.php` (the cache key without the API key; the API-key digest stays, R2)
- `migrations/Version20261128220000.php`, `migrations/Version20261128231000.php`, `migrations/Version20261201200000.php`
- Tests: `tests/Integration/IntroAnalysisRunsTest.php`, `tests/Unit/Catalog/Application/Intro/FingerprintMatcherTest.php`, `tests/Unit/Catalog/Application/Service/DiscTitleAvailabilityTest.php`, `tests/Integration/VideoMatchReviewReadTest.php`, `tests/Unit/Media/Infrastructure/ManagedVideoArtworkImporterTest.php`, and the person credit and identity integration tests the survey found

**Approach:**
1. Convert each site per R5 and KTD8.
2. Edit the window key, evidence hash and source revision CHECKs in place (KTD6).
3. Change the `OutroDecision` and `DiscTitleBinding` validators to the new lengths.
4. A review cursor issued before the switch is refused like any malformed cursor; no translation.

**Test scenarios:**
- Two identical analysis windows give the same 32-hex key, and windows that differ give different keys.
- An outro decision with a 64-hex evidence hash fails validation on load; a 16-hex one loads.
- A disc title source revision changes when the disc backup's title structure changes, and the CHECK refuses a 64-hex revision.
- A review cursor issued for one filter set is refused under another filter set.
- Two credits that differ only by character name get different credit keys, and re-importing the same credit updates the same row.
- Importing the same artwork file twice into one library reuses one storage prefix.

**Verification:** The listed tests pass, and the TVDB API-key cache key still uses SHA-256.

### U4. Transcode, playback and process-pool digests

**Goal:** Transcode storage names, presentation and encode identities, timeline previews, audio rendition keys, playback request identities and relay keys, the CPU process pool's result names and EQ device profile keys use xxh3; the disc menu encode cache keeps SHA-256.

**Requirements:** R4, R5, R7.

**Dependencies:** U1.

**Files:**
- `src/Transcode/Application/DTO/AudioRenditionInput.php` (its key; the 16-hex source hash pin stays) and the key check in `bin/worker-media-job.php`, which refuses any other format
- `src/Transcode/Domain/ValueObject/PresentationSelection.php`, `src/Transcode/Infrastructure/FFmpeg/EncodePresentationIdentity.php`
- `src/Transcode/Infrastructure/Preview/VideoTimelinePreview.php`, with its validator
- `src/Transcode/Infrastructure/Storage/TranscodeFileStorage.php`
- `src/Session/Application/Service/PlaybackCoordinator.php`, `src/Session/Application/Service/PlaybackRequestIdentity.php`, `src/Session/Infrastructure/Swoole/PlaybackCommandRelay.php`
- `src/Shared/Infrastructure/Swoole/ProcessPool/CpuProcessPool.php` (SHA-1 to xxh128)
- `src/UserPreference/Infrastructure/EqDeviceProfileAdapter.php`
- Tests: `tests/Unit/Transcode/Infrastructure/Storage/TranscodeFileStorageDeletionTest.php`, `tests/Unit/Transcode/Infrastructure/Transcode/AdaptiveDeliveryTest.php`, `tests/Integration/AudioRenditionWorkerHandoffTest.php`, `tests/Unit/Session/Application/PlaybackRejectionTest.php`, `tests/Fixtures/WebRuntime/HeldRendition.php`
- Unchanged: `src/Transcode/Infrastructure/DiscMenu/DiscMenuPresentationEncoder.php` and `DiscMenuEncodeCache.php` (KTD2), and the token digests in `src/Session/Infrastructure/Doctrine/PlaybackStore.php` (R2).

**Approach:**
1. Convert each site per R5 and KTD8.
2. Change the `VideoTimelinePreview` validator and the `bin/worker-media-job.php` key check to the new lengths, in the same commit as their writers.

**Test scenarios:**
- The same presentation selection gives the same 32-hex identity, and choosing another audio track changes it.
- The timeline preview validator refuses a name of the old length, and removing a cached source deletes its preview files under the new name. A length mismatch between writer and validator would make the removal return without deleting anything.
- The media job accepts the key that `AudioRenditionInput` produces and refuses a malformed one.
- Two sources get different transcode storage names, and deleting one source's output leaves the other's.
- The CPU process pool writes a job's result under its digest and reads it back by the same name.
- Two playback requests with identical parameters map to one request identity.

**Verification:** The listed tests pass, and `DiscMenuPresentationEncoder` still uses SHA-256.

### U5. API-visible formats

**Goal:** The playlist revision and the live authorization fingerprint use 64-bit xxh3, the subtitle track keys use xxh128, and every reader R9 lists accepts the new format in the same commit.

**Requirements:** R9; R4, R5 and R7 for the subtitle preparation and streaming sites.

**Dependencies:** U1.

**Files:**
- `src/Playlist/Domain/Model/PlaylistPersistenceSnapshot.php` (xxh3), `src/Playlist/Interface/Request/ReorderSongsRequest.php`, `src/Playlist/Interface/Controller/PlaylistController.php`
- `src/Catalog/Infrastructure/VideoSubtitleInventory.php` (track key `x` plus 32 hex; its other four sites per R5), `src/Session/Domain/Model/Playback/PlaybackMedia.php`, `src/Session/Interface/Validator/PlaybackMediaSelection.php`
- `src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php`, whose sidecar digest must match the inventory's, and `src/Transcode/Infrastructure/Transcode/TranscodeStreamingService.php`, whose subtitle revision check reads the track key, with `tests/Fixtures/TwoCommand/deployment.php`, which mirrors that check
- Route requirements in `src/Transcode/Interface/Controller/StreamManifestController.php`, `src/Transcode/Interface/Controller/StreamSegmentController.php`, `src/Transcode/Interface/Controller/SubtitleAssetController.php`, and the patterns in `config/packages/security.yaml`
- `src/Shared/Infrastructure/LiveUpdates/DoctrineLiveSnapshotReader.php` (xxh3), `src/Shared/Application/LiveUpdates/LiveMessage.php`, `src/Shared/Interface/Resource/LiveRecoveryResource.php`
- `openapi.json` and the generated web client, regenerated
- `ui/web/src/features/catalog/hooks/subtitle-selection.ts`, `ui/web/src/shared/live/protocol.ts`
- `docs-book/part-2-developer-guide/contexts/playlist.md`
- Tests: `tests/Integration/OpenApiSpecTest.php`, `tests/Fixtures/LiveUpdates/protocol.json`, `tests/Integration/LiveUpdates/LiveRecoveryTest.php`, `tests/Unit/Shared/LiveUpdates/LiveRecoveryTest.php`, `tests/Unit/Catalog/Infrastructure/VideoSubtitleInventoryTest.php`, `tests/Unit/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparationTest.php`, the playlist reorder tests, `ui/web/src/features/catalog/hooks/__tests__/subtitle-selection.test.ts`, the web live-protocol tests, `ui/web/tests/e2e/playback-destinations/subtitle-sidecars.spec.ts`

**Approach:**
1. Convert the three values with the lengths of KTD8: revision 16 hex, subtitle key `x` plus 32 hex, fingerprint 16 hex.
2. Change every reader R9 lists in the same commit as the writer, so no commit leaves the web client refusing a server value.
3. Regenerate the OpenAPI document with `composer openapi` and the client with `yarn --cwd ui/web generate`.
4. Correct the `expectedRevision` length in `playlist.md`.

**Test scenarios:**
- A reorder with the current 16-hex revision succeeds, a stale revision gets the existing conflict response, and a 64-hex value gets a validation error.
- A subtitle key of `x` plus 32 hex reaches the manifest, segment and asset routes with the same access rules as before; `x` plus 64 hex matches no route.
- A signed subtitle request with a new-format key authenticates through its signature. If the `security.yaml` patterns kept 64 hex, the request would fall through to token authentication.
- A prepared sidecar whose source has not changed reads as unchanged, and the subtitle revision check returns the track's revision instead of null.
- The web subtitle label parser extracts the track from a new-format label and ignores an old-format one.
- A live recovery frame with a 16-hex fingerprint passes the web frame check and one with 64 hex is dropped.
- Changing a member's roles changes the fingerprint and sends `live.reset` on the open connection.
- `OpenApiSpecTest` asserts the new revision pattern.

**Verification:** The OpenAPI export check and `yarn --cwd ui/web generate:check` report no drift, the web tests pass, and the subtitle sidecars spec passes against a fresh preview.

### U6. Log viewer, webhook, OAuth key set and rate limiter storage

**Goal:** Log index and agent digests, the webhook `Idempotency-Key`, the OAuth client key set cache key and the rate limiter's storage keys use xxh3; the limiter subject digest keeps SHA-256.

**Requirements:** R4, R5, R7, R10; R3 for the limiter subject.

**Dependencies:** U5, because both regenerate `openapi.json`.

**Files:**
- `src/Shared/Application/LogViewer/LogQuery.php`, `src/Shared/Infrastructure/LogViewer/Agent/Collector.php`, `src/Shared/Infrastructure/LogViewer/LogIndex.php`, `src/Shared/Infrastructure/LogViewer/FileRecordReader.php`
- `src/Notification/Infrastructure/Webhook/WebhookDeliveryService.php` (xxh128)
- `src/Auth/Infrastructure/Security/OAuth/ClientKeySetProvider.php`
- `packages/baander-redis-rate-limiter/src/Storage/RedisRateLimiterStore.php` (xxh128), `packages/baander-redis-rate-limiter/src/Storage/RateLimiterStateCodec.php` (xxh3)
- The key example in `src/Shared/Interface/Controller/RateLimiterMonitorController.php`, `openapi.json`, and `docs-book/part-1-operator-guide/commands/app-rate-limiter-list.md`
- Tests: `tests/Integration/LogAgentTest.php`, `tests/Unit/Notification/Infrastructure/Webhook/WebhookPayloadFormatTest.php`, `tests/Unit/Notification/Infrastructure/Webhook/WebhookFailurePropagationTest.php`, `tests/Unit/Notification/Infrastructure/Webhook/WebhookSigningVersionTest.php`, the codec test in `packages/baander-redis-rate-limiter/tests`, `tests/Fixtures/RateLimiter/RateLimiterFixture.php`, `tests/Integration/RateLimiterConcurrencyTest.php`
- Unchanged: `packages/baander-redis-rate-limiter/src/Limiter/RedisRateLimiterFactory.php` (R3).

**Approach:**
1. Convert each site per R5; the `Collector` whole-file digest is this unit's main speed gain.
2. Keep the `Idempotency-Key` inputs as they are and change only the algorithm.
3. Leave `LoginFailureReservationRaceTest`, `LrclibRateLimitTest` and `MusicBrainzRateLimitTest` unchanged: they build their cleanup keys from the store's namespace function, which converts with the store, and from the limiter's subject digest, which stays SHA-256.

**Test scenarios:**
- Covers R10. Two deliveries of one notification to one webhook carry the same `Idempotency-Key`, and the same notification sent to two webhooks carries two different keys.
- The log index finds a record by its digest after the collector restarts.
- A limiter state round-trips through the codec, and a corrupted state fails its check.

**Verification:** The listed tests pass, and `RedisRateLimiterFactory` still hashes the subject with SHA-256.

### U7. Development environment state digests

**Goal:** Migration hashes, the database checkpoint, the release source digest, Compose project receipts and worker lifecycle digests use xxh3; secret-bearing records keep SHA-256. The state scope and preview id wait for U11.

**Requirements:** R4, R5, R7, R11.

**Dependencies:** U1. U10 steps 1–4 must run before this reaches `master`.

**Files:**
- `packages/baander-dev-environment/src/Runtime/Database.php` (migration hashes and the checkpoint digest, with `archive_sha256` renamed per KTD7)
- `packages/baander-dev-environment/src/State/ReleaseContract.php` (`sourceDigest` and the per-file and link digests of `sourceIdentity` to xxh128, with the `sourceIdentity` digest validator at 32 hex; `sourceDigest` stays checked by recomputation, and the `inputs` and generated-input maps keep their 64-hex digests and validators, KTD1)
- `packages/baander-dev-environment/src/Runtime/ComposeRuntime.php` (the proxy configuration label to xxh3 and the media-probe receipt name to xxh128; the generated-input loop stays per KTD1 and the in-container `sha256sum` probe per R1)
- `packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php` (one xxh128 site; the digests of `APP_SECRET`, `STREAM_URL_HMAC_SECRET` and the VAPID keys stay, R2)
- `packages/baander-containers/src/Resources/ComposeProject.php`
- `packages/baander-deployment/src/Workers/Lifecycle.php` (the operator receipt and log names to xxh128; the preparation map's writer, which digests the manifest and the credentials, and its checker stay SHA-256, KTD1 and R2)
- `scripts/test-dev-database-container.php` (the checkpoint check; its secret digests stay)
- `tests/Support/Tooling/DevelopmentCommandExecutor.php`, which mirrors `ReleaseContract`
- Package tests in `packages/baander-dev-environment/tests`: `DevelopmentDatabaseTest`, `DevelopmentStateTest`, `DevelopmentReleaseInputIntegrityTest`, `DevelopmentRuntimeTest`, `DevelopmentWorkersTest` and `Fixtures/development-database-docker.php`. Their 64-hex Docker ID stand-ins stay.

**Approach:**
1. Convert each site per R5, KTD7 and KTD8.
2. Leave stand-ins for Docker IDs at 64 hex (R1).
3. Run `.php-cs-fixer.tooling.php` on the touched files.

**Test scenarios:**
- A migration file changed after it was applied is refused with "An applied migration changed"; an unchanged file passes.
- A checkpoint written with the renamed key verifies, a changed dump fails "Database archive changed after checkpoint creation", and a checkpoint without the key is refused.
- The generated-input check still refuses a changed `compose.json`, and a release saved with 32-hex source identity digests and 64-hex input digests loads (KTD1).
- The worker preparation map that `Lifecycle` writes passes its own check on the next `down`.
- `scripts/test-dev-database-container.php` verifies a checkpoint that `Database` wrote.

**Verification:** `composer test:tooling` passes for the touched packages, and the tooling CS fixer reports no changes.

### U8. Qualification, CI, image, preset and website tooling

**Goal:** The remaining non-security digests in the qualification, CI, image, deployment and website packages use xxh3.

**Requirements:** R4, R5, R7.

**Dependencies:** U1.

**Files:**
- `packages/baander-dev-qualification/src/Fixtures/Qualification/`: `Dataset.php`, `Images.php`, `MetadataTransport.php`, `Qualification.php`, `RunContract.php`, `NativeAudit.php`
- `packages/baander-dev-qualification/src/Acceptance/`: `MediaProbe.php`, `Qualification.php` (its R2 site stays); `MediaClient.php`, which master moved to `src/Fixtures/` on 2026-12-12
- `packages/baander-dev-qualification/src/Fixtures/Web/CapacityWorkflow.php`
- `packages/baander-dev-ci/src/Backend/Comparison.php`, `packages/baander-dev-ci/src/Backend/Runtime.php`, with `scripts/backend-test-runner.php` and `tests/Unit/Shared/Infrastructure/Ci/BackendTestRunnerTest.php`
- `packages/baander-images/src/Build/Source.php`
- `packages/baander-deployment/src/Presets/Renderer.php`, `packages/baander-deployment/src/Profiles/ImageProfile.php`
- `packages/baander-dev-website/src/Assets/AssetPublication.php`, `packages/baander-dev-website/src/WebsiteBuilder.php`
- `docs-book/part-2-developer-guide/testing/backend-runners.md`
- The package tests the survey named, including `packages/baander-dev-ci/tests/Artifacts/CiPackageStoreTest.php`
- Unchanged: `packages/baander-deployment/src/Preset.php` (KTD1), `packages/baander-dev-website/src/Content/FeaturePages.php` (R1, because `captures.json` is written by JavaScript), `packages/baander-images/src/Inventory/ApplicationInventory.php` (KTD5), and the R1 and R3 sites in `packages/baander-dev-dependencies`.

**Approach:**
1. Convert each site per R5 and KTD8, renaming algorithm-named keys per KTD7.
2. Change each writer and checker pair in one commit: `Comparison` with `scripts/backend-test-runner.php`, and `Images` with the two checks in the fixture `Qualification`. `CapacityWorkflow` both writes its digests and checks their length.
3. Correct the SHA-256 statement in `backend-runners.md`.
4. Run `.php-cs-fixer.tooling.php` on the touched files.
5. `WebsiteBuilder`'s block id seeds the Mermaid renderer, so the next baander.app deploy needs the `AGENTS.md` screenshot check for diagrams.
6. Found by `make ci` on 2026-12-12: tooling tests may not depend on the CLI layer, so `BackendComparisonTest` writes its fixture digests with `hash_file('xxh3', …)` rather than calling the runner.

**Test scenarios:**
- The backend comparison and the test runner compute the same digest for one source tree.
- The qualification image ledger records an image under the renamed Dockerfile keys and refuses a changed Dockerfile template, and the fixture qualification accepts the image digests that `Images` wrote.
- The capacity workflow accepts its own fixture and frontend manifest digests at the new length.
- Rendering one preset twice gives the same digest, and a changed input changes it.
- Publishing identical asset content twice reuses one name.

**Verification:** `composer test:tooling` passes for the touched packages, `BackendTestRunnerTest` passes, and the tooling CS fixer reports no changes.

### U9. Test-only digests and the remaining-SHA-256 audit

**Goal:** Tests use SHA-256 only where they mirror a kept site or fake a protocol value, and the inventory's lists match the code.

**Requirements:** R6, R7; the first success criterion.

**Dependencies:** U1–U8. Step 4 runs after U11, on the branch rebased onto current `master`.

**Files:**
- The tests that use SHA-256 only to make up a test value, such as the media-hash stand-ins in the catalog and video integration tests and the digests in `packages/baander-media-metadata/tests/Reader/AsfReaderTest.php`, `packages/baander-process/tests/ProcessRunnerTest.php`, `packages/baander-process/tests/Fixtures/process-child.php`, `packages/baander-dev-dependencies/tests/PhpDependencyCommandTest.php` and the e2e fixture `ui/web/tests/e2e/movies/movies-fixture.php`
- `tests/Fixtures/Transcode/Subtitles/generate.php`, `tests/Fixtures/Transcode/Subtitles/verify.php` and the committed `media/inventory.json` (KTD7)
- `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`

**Approach:**
1. Convert the remaining test calls that stand in for values now made with xxh3 or that hash arbitrary test data.
2. Keep test calls that must match a kept site: token digests, PKCE, Docker IDs, the limiter subject.
3. Recompute the subtitle fixture inventory under its renamed key.
4. List every SHA-256 and SHA-1 call left in Baander's own PHP, the scope R7 names. Match each production call to a file the inventory lists under R1, R2 or R3, and each test call to the site it mirrors or the protocol value it fakes. Fix the inventory or the code where they disagree, and put the per-file list in the unit's commit message.

**Test expectation:** none beyond the tests this unit changes; the audit is a search reconciled against the inventory.

**Verification:** The audit leaves no unmatched call, and the full backend suites pass.

### U10. Persistent instance reset

**Goal:** baander.test runs fresh on the converted code, the teardown runs on code that can still read the old state, and the old volumes are deleted only after the owner confirms the fresh instance.

**Requirements:** R11.

**Dependencies:** U1–U9 verified and the U5 browser check passed. Steps 5–7 follow U11 and the checkpoint.

**Files:** none; the reset is operational. `ROADMAP.md` records it.

**Approach:**
1. Ask the owner before touching baander.test. On 2026-12-11 at 20:22 CET it was `blocked` with no running revision, so also ask whether anyone is recovering it, because the reset discards what a recovery would keep. Confirm that no runtime qualification leg is running.
2. Run `make preview-remove` for the branch preview, and confirm that no other preview exists under the default state root.
3. With pre-change code, through the published controller launcher and before any new-code instance command, run `down` for the persistent instance. This disables the old timer and retires its worker boots.
4. Record the persistent instance's media mounts and libraries from its saved state, then move `persistent/` aside. Stop the old gateway project and remove its network, and disable the old systemd units. Keep `gateway/tls`, `host-setup` and `controller/`. Check that `systemctl --user list-timers 'baander-development-*'` lists no timer and `docker ps` shows no gateway.
5. After U11 lands, repeat the checks of steps 2 and 4 immediately before `make dev-up`. Confirm that no preview exists under the default state root, that no gateway container or old-scope gateway network exists, and that `gateway/state.json` is unchanged since step 4. A worktree on pre-change code can recreate the old gateway with `make preview-up` at any point in between. Then run `make dev-up` from an up-to-date `master` checkout with the recorded media mounts. The mounts stay read-only, and the libraries rescan into an empty database.
6. After the owner confirms the fresh instance, delete the old scope's volumes and networks (prefix `baander-persistent-<old scope>`, `f6182cb8db6c` on 2026-12-11), its release image tags, its unit files and the moved-aside directory, which holds the old `env.json` secrets.
7. List the worktrees whose `HEAD` predates the checkpoint. In the report and the `ROADMAP.md` entry, tell the owner that each must rebase onto `master` before its next `make preview-up`, because pre-change code rewrites the shared gateway record to the old scope and competes for `127.0.0.1:443`.

**Test expectation:** none — operational; readiness checks verify it.

**Verification:** `make dev-status` reports the fresh instance ready at the pushed revision, the gateway project in `gateway/state.json` carries the new scope, and after step 6 `docker volume ls --filter name=baander-persistent-` lists only the new scope's volumes.

### U11. State scope and preview id

**Goal:** The state scope and the preview id use xxh128, after the old persistent instance and gateway are gone.

**Requirements:** R4, R5, R7, R11.

**Dependencies:** U10 steps 1–4.

**Files:**
- `packages/baander-dev-environment/src/State/InstanceStateStore.php` (scope, xxh128 cut to 12 hex)
- `packages/baander-dev-environment/src/Host/ProcessEnvironment.php` (preview id)
- `docs-book/part-2-developer-guide/getting-started/development-environment.md`, which names the current timer
- Tests: `packages/baander-dev-environment/tests/DevelopmentStateTest.php` and the dev-environment tests that assert a scope or preview id

**Approach:**
1. Convert both in one commit, so no worktree computes the new scope with the old preview id or the reverse.
2. Run no instance command on this code until U10 step 4 has stopped the old gateway, because the first command starts a gateway under the new scope on the same port.
3. Run `.php-cs-fixer.tooling.php` on the touched files.

**Test scenarios:**
- A state root maps to a 12-hex scope, two state roots map to different scopes, and the Compose project, systemd unit and gateway names derive from that scope.
- One worktree path gives the same preview id on every call, and two paths give different ids.

**Verification:** `composer test:tooling` passes for dev-environment, and the first `make dev-up` in U10 step 5 starts exactly one gateway.

---

## System-Wide Impact

- **Redis:** rate limiter, OAuth key set and playback relay keys written under old digests are orphaned until their TTL ends or the reset deletes the volume.
- **On-disk caches:** transcode outputs, timeline previews, subtitle assets, managed artwork prefixes and CPU pool results under old names are orphaned; the reset deletes their volumes.
- **API clients:** the web client changes in the same commits as the server. No other client exists, and the native apps are not built yet.
- **Webhook receivers:** a retry that straddles the switch carries a new `Idempotency-Key` once.
- **Development instances:** the persistent instance starts fresh (U10). A worktree still on pre-change code that runs `make preview-up`, before or after the checkpoint, rewrites the shared gateway record to the old scope and competes for `127.0.0.1:443`. Such worktrees rebase onto `master` before their next preview (U10 step 7).
- **The public website:** the next baander.app deploy re-seeds Mermaid rendering (U8) and needs the screenshot check.

## Risks

- **A security digest converted by mistake.** The written rule, KTD1–KTD5, `ce-code-review` against R1–R3 and the U9 audit each check the classification.
- **Fixtures that mix Docker IDs with converted values.** A blanket replacement breaks the Docker ID checks; U2 names the three files where this happens.
- **Previews in other sessions.** Eight other worktrees could start a preview on pre-change code, and new code cannot remove such a preview. U10 steps 2 and 5 check that none exists, the stop condition holds the work if one appears, and step 7 names the worktrees that must rebase first.
- **Runtime qualification on `master`.** The change refuses qualification seeds retained before it; the stop condition keeps the landing out of a running leg, and the seeds are regenerated afterwards.

---

## Verification Contract

- After each unit: `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports` on changed PHP; `.php-cs-fixer.tooling.php` on touched tooling packages and `scripts`.
- Backend: `bash scripts/test-backend-container.sh --testsuite Unit,StaticAnalysisRules` after every application unit, and the Integration and Functional suites after U2–U6 and U9.
- Tooling: `composer test:tooling` after U7, U8, U9 and U11.
- API: the OpenAPI export check (`app:export-openapi-spec --check`) and `yarn --cwd ui/web generate:check` after U5 and U6; `yarn --cwd ui/web test` after U5.
- Browser: after U9, the subtitle sidecars spec with `yarn --cwd ui/web e2e:headless`, with `E2E_BASE_URL` from `make preview-url` on a fresh branch preview that runs the old scope.
- Documentation: `git diff --check`, the link check and the prose-fix audit on every changed page.
- Before the checkpoint: `make ci`.

## Definition of Done

- R1–R11 hold, and the U9 audit leaves no SHA-256 or SHA-1 call that the inventory or a mirrored site does not account for.
- Every gate in the Verification Contract passed, with its suite counts recorded in a `ROADMAP.md` entry. That entry lists the library file identity hash follow-up as an open item.
- `ce-simplify-code` ran at phase boundaries and `ce-code-review` ran on the whole feature, with its justified findings applied.
- U10 and U11 are complete with both owner confirmations, and `master` is pushed to `origin` and `baander-github`.
- Qualification seeds retained before the change are regenerated or deleted.
- No abandoned-attempt code remains, and no source, test or comment cites a plan id.
