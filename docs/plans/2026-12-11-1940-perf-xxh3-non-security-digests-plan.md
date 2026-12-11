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
- **Product authority** — On 2026-12-11 the user asked to prefer xxh3 over SHA-256 wherever it is usable and makes sense. The user chose to convert every non-security digest, short inputs included, chose a written rule without a CI gate, and approved changing the public API format of the playlist revision and subtitle track keys.
- **Means** — A two-way hash rule in the cryptographic inventory and the coding conventions page, applied to every PHP call site. See Key Decisions.
- **Open blockers** — None.

---

## Product Contract

### Summary

Baander adopts one rule for choosing a hash. SHA-256 stays where a protocol fixes the algorithm, where the input is a secret or a token, and where an outside party can shape the input and a collision would matter. Every other digest in PHP moves to xxh3, including keys and revisions the public API exposes.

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
- **The public API format of the playlist revision and subtitle track keys changes.** Governs R9. (session-settled: user-directed — chosen over keeping SHA-256 where the API fixes a 64-hex format: there are no production deployments or external clients, and native apps are not built yet.)
- **128 bits for identities, 64 bits for self-comparison.** Across a large set of values a 64-bit digest can collide by chance, while a digest compared only with its own earlier value cannot mix up two items. Governs R5.
- **No compatibility path for old digests.** The pre-release policy applies: persisted keys and revisions are recomputed, not migrated. Governs R11.

### Requirements

**The rule**

- R1. SHA-256 stays where a protocol or an outside format fixes the algorithm, such as PKCE, DPoP and JWK thumbprints, OCI image digests, checksum pins of downloaded build inputs, lock-file and patch digests, and the Redis ACL format.
- R2. SHA-256 stays where its input is a secret or a token, such as stored token digests, the refresh limiter subject and the TVDB API key inside a cache key.
- R3. SHA-256 stays where an outside party can shape the input and a collision would let one item stand in for another or mix up two parties' data, including digests checked against committed values for content fetched from outside.
- R4. Every other digest in PHP uses xxh3: change checks, fingerprints, cache keys, revisions, identities and generated names.
- R5. A digest that names or keys an item among others uses xxh128; a digest compared only with the same item's earlier digest may use 64-bit xxh3.
- R6. The cryptographic inventory and the coding conventions page state R1–R5 as the rule for new code, and the inventory's list of non-security hashes matches the code.

**Conversion**

- R7. Every PHP SHA-256 call in `src`, `packages`, `scripts` and `tests` that R1–R3 do not cover moves to xxh3, as does the non-security SHA-1 that names result files in `CpuProcessPool`.
- R8. Database checks and validators that fix a converted value at 64 hex characters change with it, including intro and outro window keys, disc title source revisions, the outro evidence hash and the deployment fingerprints.
- R9. The playlist revision and subtitle track keys move to the new format, and the OpenAPI schema, the reorder request validator, the generated API client and the web player's subtitle label parsing accept it.
- R10. The webhook `Idempotency-Key` stays constant for each notification and webhook pair, so receivers keep deduplicating retries.
- R11. Existing instances, including the persistent development instance, recompute converted keys and revisions on next use without losing library or user data.

### Success Criteria

- The change lists every SHA-256 call left in PHP with the requirement that keeps it (R1, R2 or R3), so a reviewer can check the split site by site.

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

### Dependencies / Assumptions

- Every image runs PHP 8.5.13, whose `ext/hash` provides xxh3 and xxh128 ([`Dockerfile`](../../Dockerfile), [`docker/runner/Dockerfile`](../../docker/runner/Dockerfile)).
- The measurements above come from the development host, which has SHA instructions. The application image and CPUs without SHA instructions were not measured.
- The pre-release policy in `AGENTS.md` holds: no production deployment needs the old digests.

### Outstanding Questions

**Resolve Before Planning**

- None.

**Deferred to Planning**

- Which side of R3 each borderline site falls on, for example keys over metadata-provider data in `PersonIdentityRepository` and `PersonCreditRepository`, managed video artwork naming, and the video match review cursor binding over request filters.
- Whether the values `InstanceBootstrap` hashes at setup are secrets under R2.
- How committed digest manifests that tooling produces, such as fixture inventories, release contracts and site capture records, split between R3 and R4.
- Whether migrations with 64-hex checks are rewritten in place or replaced by new migrations.

### Sources / Research

- Current rule: [cryptographic inventory, Integrity digests](../../docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests) and its stored-token rule on line 59; its origin is [the post-quantum secret safety plan](2026-12-02-1854-feat-post-quantum-secret-safety-plan.md).
- Existing xxh3 sites: [`MusicScanner`](../../src/Library/Application/MusicScanner.php#L84), [`MovieScanner`](../../src/Library/Application/MovieScanner.php#L112), [`SourceFileDigest`](../../src/Transcode/Infrastructure/Swoole/SourceFileDigest.php#L56), [`AudioRenditionExecutor`](../../src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php#L197); [the transcode context page](../../docs-book/part-2-developer-guide/contexts/transcode.md) times a 3.09 GB source digest at 0.53–0.65 s.
- Whole-file SHA-256 sites: [`DiscMenuPresentationEncoder`](../../src/Transcode/Infrastructure/DiscMenu/DiscMenuPresentationEncoder.php#L133), [`Collector`](../../src/Shared/Infrastructure/LogViewer/Agent/Collector.php#L62), [qualification fixture copy](../../packages/baander-dev-qualification/src/Fixtures/Qualification/Qualification.php#L414), [database dump checkpoint](../../packages/baander-dev-environment/src/Runtime/Database.php#L379), [`ReleaseContract`](../../packages/baander-dev-environment/src/State/ReleaseContract.php#L144).
- 64-hex checks on converted values: [intro windows](../../migrations/Version20261128220000.php#L39), [outro windows](../../migrations/Version20261128231000.php#L40), [disc title source revision](../../migrations/Version20261201200000.php#L28), [deployment profile](../../migrations/Version20261104120000.php#L31), [container recipe](../../migrations/Version20261017000000.php#L1151), [operator manifest](../../migrations/Version20261018130000.php#L65), [`OutroDecision`](../../src/Catalog/Application/Model/OutroDecision.php#L21).
- API-visible formats: [`ReorderSongsRequest`](../../src/Playlist/Interface/Request/ReorderSongsRequest.php#L22), [`PlaylistController`](../../src/Playlist/Interface/Controller/PlaylistController.php#L321), [subtitle label parsing](../../ui/web/src/features/catalog/hooks/subtitle-selection.ts#L19), [subtitle track key](../../src/Catalog/Infrastructure/VideoSubtitleInventory.php#L125).
- Webhook idempotency: [`WebhookDeliveryService`](../../src/Notification/Infrastructure/Webhook/WebhookDeliveryService.php#L160); [the notifications page](../../docs-book/part-1-operator-guide/administration/notifications.md) asks receivers to deduplicate the header and promises no format.
- Client fingerprint: [`OAuth2Authenticator`](../../src/Auth/Infrastructure/Security/OAuth/OAuth2Authenticator.php#L265) compares the header; [`ClientFingerprint`](../../src/Auth/Domain/Model/OAuth/ValueObject/ClientFingerprint.php#L20) checks its 64-hex format.
