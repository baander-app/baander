---
title: Post-Quantum Safety for Passwords and Secrets - Plan
type: feat
date: 2026-12-02
topic: post-quantum-secret-safety
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Post-Quantum Safety for Passwords and Secrets - Plan

## Goal Capsule

- **Objective:** Nothing Baander stores, signs or sends where it controls the cryptography can be read or forged later by someone with a quantum computer, and for every place it does not control, an operator can see what is exposed and what would close it. The hops Baander leaves unencrypted today are outside this objective (Scope Boundaries).
- **Means:** A recorded verdict for every cryptographic site (KTD1), access tokens moved from a public-key signature to a keyed hash (KTD3), a production secret floor that measures strength (KTD7), and hybrid key exchange and post-quantum backup keys on the registry (KTD11, KTD13).
- **Product authority:** The Product Contract below. Its Key Decisions record what the user chose on 2026-12-02. Planning Contract KTDs decide mechanism within those constraints.
- **Execution profile:** Built with `ce-work` as local commits, landed in four checkpoints under the rule in `AGENTS.md`: inventory and secrets (U1 to U3), access tokens (U4 to U6), registry (U7, U8, U12, U13), agility and guidance (U9 to U11). `ui/rn` is not touched, and this plan changes nothing under `ui/shared`.
- **Stop conditions:**
  - Stop and ask if a worker process turns out to verify or issue access tokens, because it would then need the token secret (R10).
  - Stop and ask if the developer's persistent instance holds a secret below the new floor, before the floor is enforced on it (R6).
  - Stop and ask before removing or narrowing any accepted algorithm, TLS version, key size or endpoint beyond what the Key Decisions name.
  - Stop and ask if a settled decision proves infeasible in code.
- **Open blockers:** None.

---

## Product Contract

### Summary

Baander gets a tracked inventory of every place it hashes, encrypts, signs or exchanges keys, each with a verdict. The sites a quantum computer breaks and Baander controls are changed: access tokens carry an HMAC-SHA-256 tag by default, the production secret floor requires 256 bits and a new install generates its secrets, and the registry offers hybrid key exchange first and encrypts backups to post-quantum keys. Sites that browsers, authenticators, push services and certificate authorities control are made ready for a new algorithm and recorded with the event that reopens them.

### Problem Frame

The request named passwords. A quantum computer does not break what protects them: Baander hashes passwords with Argon2id, and its stored secrets rest on 256-bit symmetric keys, HMAC-SHA-256 and SHA-256, which a quantum computer weakens without breaking. What it breaks is public-key cryptography, in two different ways:

- **Key exchange and public-key encryption.** Traffic or files recorded today can be decrypted once a quantum computer exists. Whatever the recording carried is then exposed: passwords, TOTP codes, refresh tokens.
- **Signatures.** A forgery needs the quantum computer at the time of the attack. Nothing recorded today is exposed later.

Research on 2026-12-02 found where each applies in this repository:

- **Baander terminates no TLS in production.** The preset gateway listens on port 80, Swoole runs without TLS, and the database and Redis connections are unencrypted on the container network. Browser TLS belongs to the operator's reverse proxy. The registry is the one service where Baander terminates TLS itself.
- **The Auth context has only signatures.** It has no key exchange and no public-key encryption. Access tokens are the one signature where Baander holds both ends: it issues them and nothing else verifies them.
- **The symmetric audit found one kind of shortfall, in two places.** `Secrets::secretProblem` accepts any 32-character string, so a 32-character hexadecimal `APP_SECRET` of 128 bits boots in production, and a 16-character service password does too. The registry accepts any enrollment key file of 32 to 4096 bytes (`relay/cpp/server.cpp`), and that key mints the capabilities that authorize a first claim of a public identity. Every MAC, token digest and encryption key in the code is at 256 bits.
- **Registry backups are encrypted to classical keys** by the runbook, and stored with a third-party storage provider.

### Key Decisions

- **Audit symmetric and hash sites; change only shortfalls.** Governs R3, R4. (session-settled: user-directed — chosen over re-keying everything and over leaving these sites out: sites that already meet the margin stay untouched.)
- **Where a third party controls the algorithm, add agility and record the risk.** Governs R1, R15, R16, R17. (session-settled: user-directed — chosen over Baander-specific post-quantum signatures in its own clients: no non-standard cryptography.)
- **Cover everything except `ui/rn`.** Governs R1. (session-settled: user-directed — chosen over server and web only: the relay, registry, backups, deployment and dev tooling are in.)
- **Access tokens use HMAC-SHA-256 by default, with RSA behind a setting and no ML-DSA now.** Governs R7 to R11. (session-settled: user-directed — chosen over ML-DSA by default, ML-DSA beside RSA, and staying public-key: the user asked for the safest option with no performance penalty, and an ML-DSA-65 signature adds about 4 KB to every request. The user accepted that the JWKS endpoint no longer lets a third party verify a token in this mode.)
- **The registry prefers hybrid key exchange everywhere and refuses nothing it accepts today.** Governs R12. (session-settled: user-directed — chosen over requiring TLS 1.3 with the hybrid group internally or everywhere: no capability is narrowed.)
- **Registry backups require post-quantum age keys.** Governs R13. (session-settled: user-directed — chosen over defaulting to them with a warning: there are no production backups to keep readable.)
- **The production secret floor rises to 256 bits and a new install generates its secrets.** Governs R4, R5, R6. (session-settled: user-directed — chosen over generating only and over leaving the floor: the margin becomes a guarantee, not a default.)
- **The registry's enrollment key floor rises to 256 bits.** Governs R20. (session-settled: user-directed — chosen over recording the gap and changing nothing: no registry is deployed, so no key file in use is refused.)

### Requirements

**Inventory**

- R1. A tracked inventory lists every site where Baander hashes, encrypts, signs or exchanges keys. Each row names the primitive and its parameters, what it protects, how long that must hold, and one verdict: safe as it is, changed by this plan, or blocked on a named party with the event that reopens it.

**The margin**

- R3. The inventory judges symmetric and hash sites against this margin, and only sites below it change:
  - encryption keys and MAC keys hold 256 bits;
  - MAC tags and digests of stored tokens are 256 bits or longer;
  - secrets a machine presents hold at least 128 bits, and newly introduced ones 256 bits;
  - codes a person types are exempt and rely on expiry and rate limits;
  - password hashing stays Argon2id at its current costs.

**Secrets**

- R4. Production refuses to start, and the preset refuses to deploy, when `APP_SECRET` or `STREAM_URL_HMAC_SECRET` holds less than 256 bits of content, or a database or Redis password is shorter than 32 characters. The web process refuses to start when the access-token secret holds less than 256 bits.
- R5. A new preset install needs no hand-made secrets: the preset generates each missing operator secret at the floor, keeps it in its private state, and never replaces one. Once the deployment has a database volume, it generates only the stream-URL secret and the Redis password, and refuses by name when `APP_SECRET`, the TOTP key or the database password is missing.
- R6. No existing instance loses data to the floor: the refusal names each variable, and the operator documentation gives the rotation order and consequence for each secret, including a drilled procedure for the preset's database password.

**Access tokens**

- R7. By default Baander tags access tokens with HMAC-SHA-256 under a dedicated 256-bit secret and verifies them with the same secret. An existing instance takes this default at its next start.
- R8. An operator can select RSA signing. Tokens are then RS256 under today's key rules, and `/.well-known/jwks.json` publishes the public key as today.
- R9. In the default mode `/.well-known/jwks.json` returns an empty key set, and the server metadata keeps its `jwks_uri`.
- R10. A verifier takes its algorithm from configuration and never from the token, and only the web process holds the token secret.
- R11. Changing the mode or the secret is a configuration change that invalidates outstanding access tokens only. Refresh tokens, sessions and the credential epoch are unaffected, and clients recover by refreshing.

**Registry**

- R12. Both registry TLS contexts offer `X25519MLKEM768` first and still accept the classical groups and TLS versions they accept today. Tests assert the negotiated group with a peer that offers the hybrid, the listener's choice of the hybrid when a client lists a classical group first, and the fallback with a peer that lacks it. Such a test fails, and is not skipped, where the test environment cannot offer the hybrid.
- R13. The backup worker writes no backup unless every recipient is a native post-quantum age recipient. It checks before each attempt and records a refusal in its status file. The runbook creates such a key, and a restore from such a backup is tested.
- R14. The backup worker's connection to the database can negotiate the hybrid group.
- R20. The registry refuses to start when its enrollment key file holds less than 256 bits by the rule of R4, and its documentation gives a command that generates one.

**Agility and blocked sites**

- R15. The algorithms accepted for DPoP proofs and for client assertions each come from one source that the verifier, the server metadata and the documentation follow.
- R16. A configured passkey algorithm that has no verifier fails the container build with an error naming it, and registration offers only algorithms Baander can verify.
- R17. A client key of a key type Baander cannot verify is refused when it is registered.

**Operator guidance**

- R18. The operator documentation states that Baander terminates no TLS in production, that the reverse proxy must offer `X25519MLKEM768`, and how to verify it. The development gateway logs the negotiated group.
- R19. The application image is checked to offer `X25519MLKEM768` for outbound TLS, so a base-image change cannot drop it unnoticed.

### Verdicts

The inventory in U1 holds one row per site. By family:

| Family | Today | Verdict |
|---|---|---|
| Password hashing | Argon2id, 64 MiB, 4 iterations | Safe as it is |
| TOTP secret encryption | XSalsa20-Poly1305, key of exactly 32 bytes | Safe as it is |
| Webhook secret encryption | AES-256 with HMAC-SHA-256 | Safe once R4 holds |
| Stream URLs, cache tags, webhook signatures, signed envelopes | HMAC-SHA-256, full tag | Safe once R4 holds |
| Stored token digests | SHA-256 of 32 random bytes | Safe as it is |
| Codes a person types | Device user code, pairing code, TOTP code | Exempt (R3) |
| Production secret floor | String length only | Changed (U2, U3) |
| Access-token signature | RS256, RSA-2048 | Changed (U4 to U6) |
| DPoP proofs | ES256 from a non-extractable browser key | Blocked on browsers adding a post-quantum signature to WebCrypto |
| Client assertions | Classical algorithms the client chooses | Blocked on clients; agility in U9 |
| Passkeys | Classical COSE algorithms | Blocked on authenticators and `web-auth/cose-lib` |
| Web Push | P-256 key agreement and ES256, fixed by RFC 8291 and RFC 8292 | Blocked on the IETF and push services |
| Browser to Baander | The operator's reverse proxy | Operator-controlled; guidance in U10 |
| Outbound HTTPS | OpenSSL 3.5 offers the hybrid group by default | Safe as it is; gate in U10 |
| Registry API and database TLS | TLS 1.2 and 1.3, library-default groups | Changed (U7) |
| Registry node-to-node TLS | Go 1.27.1 defaults, which include the hybrid | Safe as it is; rqlite has no setting, and U7 asserts what it negotiates |
| Registry backup encryption | age, classical keys by the runbook | Changed (U8) |
| Registry backup transport | curl linked to OpenSSL 3.0 | Changed (U12) |
| Registry tokens and digests | SHA-256, HMAC-SHA-256 | Safe as it is |
| Registry enrollment key | Any file of 32 to 4096 bytes | Changed (U13) |
| Certificates | RSA and ECDSA | Blocked on certificate authorities |
| Developer and CI tooling | RSA-2048 key snippets | Follows production (U6) |

### Acceptance Examples

- AE1. **Covers R4.** Given `APP_SECRET` of 44 hexadecimal characters, when a production kernel boots, then it refuses and names `APP_SECRET`, although the same string decodes as base64 to 33 bytes.
- AE2. **Covers R5.** Given a preset configuration without `APP_SECRET` and a deployment whose database volume already exists, when the operator starts it, then the preset refuses, names `APP_SECRET`, and generates nothing.
- AE3. **Covers R10.** Given RSA mode, when a request presents a token tagged with HMAC under the RSA public key's text, then it is refused.
- AE4. **Covers R7, R11.** Given a signed-in browser on an instance that still has RSA key files, when the instance restarts on this version, then the browser's next API call is refused, its refresh succeeds, and the session continues.
- AE5. **Covers R13.** Given a recipients file edited after start to add a classical age recipient, when the next backup attempt runs, then no backup is written and the status file names the recipient type.
- AE6. **Covers R12.** Given a client that offers only `X25519`, when it connects to the registry API, then the handshake succeeds with `X25519`.
- AE7. **Covers R16.** Given `auth.passkey.algorithms` with an identifier that has no verifier, when the container is built, then the build fails and names the identifier.

### Scope Boundaries

Considered and not built:

- **ML-DSA for access tokens.** RFC 9964 defines it and PHP can sign it through OpenSSL 3.5, and each token would grow by about 4 KB. Add it when a deployment needs third parties to verify tokens and wants that quantum-safe.
- **A post-quantum DPoP key in Baander's own clients.** WebCrypto ships no post-quantum signature, and the session key must stay non-extractable. A proof with two signatures would be a Baander-specific format.
- **TLS between Baander's own containers, or in the preset gateway.** Those hops are unencrypted by design today, which a quantum computer does not change. Adding TLS there is a new capability with its own plan.
- **Requiring TLS 1.3 or the hybrid group on any registry connection.** The user chose preference over refusal.
- **An offline cutover when the token mode changes.** `app:auth:rotate-secrets` with invalidation stays the path for a suspected compromise. A mode change is not one, so it keeps every session.
- **Raising Argon2id costs, enlarging RSA keys, or replacing AES, XSalsa20 or SHA-256.** No guidance asks for it on quantum grounds, and a larger RSA key does not resist a quantum computer.
- **A source check that fails on a cryptographic call the inventory does not list.** A stale inventory row harms nobody at once, and the check costs the same to add later. Add it if the inventory is seen to drift.
- **A second crypto library or hand-optimised implementations.** OpenSSL 3.5 and libsodium in the image provide every primitive this plan uses.
- **`ui/rn`.** Out of scope by standing decision. `ui/shared/dpop` and `ui/shared/crypto` feed it, and this plan leaves both unchanged.

#### Deferred to Follow-Up Work

- **Findings that are not quantum findings.** Research reported these beside the inventory; each needs verifying and goes on the roadmap: the pushed-authorization request identifier is stored unhashed, Web Push subscriptions without an explicit encoding use the legacy `aesgcm` form, `RedisClientFactory` refuses the `rediss://` scheme that worker validation accepts, CI signs and attests no image, and the registry's rclone build enables SHA-1 in TLS.
- **ML-DSA certificates for the registry's private mutual TLS.** OpenSSL 3.5 and Go 1.27 both list support. It waits on an end-to-end test with rqlite.
- **Pinning the Redis image.** `redis/redis-stack-server:edge` is a floating tag.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The inventory is a developer-guide page linked from both threat models.** It lives at `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`. The threat models keep their control descriptions and cite it for algorithms. Governs R1.
- KTD3. **Access tokens stay JWTs with the RFC 9068 claims; only the algorithm changes to HS256.** Claims, lifetime, `cnf.jkt` binding and the per-request revocation lookup are unchanged, so clients and the DPoP layer see no difference. Baander is issuer and audience of its own tokens (`JwtGenerator`), it issues no ID tokens, and it has no introspection endpoint. HMAC tokens carry no `kid`: a key identifier derived from a symmetric key is a digest of the secret. Governs R7. (Inherits the token decision.)
- KTD4. **Baander validates access tokens itself in both modes.** `ResourceServerFactory` hands the public key path to League's `ResourceServer`, which accepts only RSA or EC keys and pins RS256 in a private method, so that class cannot exist in HMAC mode. `OAuth2Authenticator` depends on Baander's validator instead. The validator keeps every check made today. From the League class: validity with the configured leeway, signature, revocation by `jti`, the four request attributes (token id, client id, user id, scopes), and `OAuthServerException::accessDenied` for every refusal, so the authenticator still answers 401 `AUTH_INVALID_TOKEN`. From `DpopAwareBearerTokenValidator`: the issuer equals the server's identifier, the audience contains it, the client id comes from the `client_id` claim, and `cnf.jkt` is exposed. Governs R7, R8, R10.
- KTD5. **One signing-key port with an HMAC and an RSA implementation serves every issuer.** `JwtGenerator`, `AccessTokenSigningKey` and the League adapter path in `AccessTokenEntity` all sign through it. The adapter path also emits `JwtGenerator`'s claims and header, including the issuer claim and the `at+jwt` type; today its `toString()` sets no `iss`, so the validator would refuse its tokens. The port validates its key when it is built, because lcobucci's HMAC signer checks key length only at use and `AccessTokenSigningKey::tokenIdOf` swallows that failure. Governs R7, R8.
- KTD6. **The mode is one setting, `hmac` by default, and the token secret is a file only the web process mounts.** The secret lives in the `secrets` volume beside the RSA key pair, which only web mounts today. It is not an environment variable, so it stays out of the worker allowlists and out of the boot check that every production process runs. The file holds the secret in KTD7's encoding and is measured by KTD7's rule. Web mounts the volume read-only, so only the preset's secret initialisation and the development bootstrap write it: each creates what the configured mode needs and the volume lacks. With the setting unset, an instance that has RSA files and no secret therefore gets a secret at its next preset start and signs with HMAC; `app:config:validate` reports the unused RSA files. Governs R7, R10, R11.
- KTD7. **The floor is one rule in `Baander\Core\Secrets`, used by the boot check, the preset and the generator.** A value made only of hexadecimal digits needs 64 characters. Any other value must decode as base64 or base64url to 32 or more bytes. Anything else is refused. The order matters: every hexadecimal string is also valid base64, and a 44-character one decodes to 33 bytes. The rule bounds the alphabet and length, not the randomness. Service passwords need 32 characters from a URL-safe alphabet, because they travel in connection URLs, the Redis ACL file and the pooler credentials helper. Governs R4.
- KTD8. **The generator belongs to the preset tooling and boots no kernel.** A production kernel refuses to boot without the secrets, so a console command cannot create them. The generator is create-only. `STREAM_URL_HMAC_SECRET` and `REDIS_PASSWORD` may be generated for an install that has data. `APP_SECRET` and the TOTP key may not, because a fresh one makes stored webhook secrets and TOTP secrets unreadable, and neither may `DB_PASSWORD`, because the database already holds another. Governs R5.
- KTD9. **The committed test values are replaced with values that meet the floor and stay listed as committed.** Production kernels boot on them in tests, and the preset keeps refusing them through `Secrets::COMMITTED_TEST_VALUES`. Governs R4.
- KTD10. **`app:auth:rotate-secrets` learns both modes.** Today the staged bundle holds exactly an RSA pair and an `oauth.env` with two path lines. The bundle gains an HMAC form and names the mode in `oauth.env`, under a new manifest version. Older bundles are not read: a staged bundle is transient, and no production install exists. Governs R8, R11.
- KTD11. **Both registry TLS contexts set an explicit group list with the hybrid in its own first tuple.** `restrict_tls` in `relay/cpp/transport.cpp` sets protocol options and a TLS 1.2 cipher list and leaves groups to the OpenSSL 3.5.9 default. An explicit list makes the preference Baander's policy, makes the listener choose the hybrid whenever a client offers it, and fails at start when the library lacks the group. Governs R12.
- KTD12. **The registry tests use the pinned OpenSSL command-line tool as client and as peer.** The PHP harness can neither report nor restrict a group, and the native fixture has no access to the TLS stream. The native qualification already builds OpenSSL 3.5.9; its path is passed to the contracts, where `s_client` and `s_server` with a `-groups` list prove acceptance, preference and fallback. Governs R12.
- KTD13. **The backup worker checks recipients before every attempt and accepts only native post-quantum recipients.** age re-reads the recipients file at each run, so a check at start alone can be bypassed by an edit. The check accepts the native post-quantum recipient types the pinned age encrypts to without a plugin, which U8 confirms by command (`age1pq1`, and `age1tagpq1` for hardware-held keys). It requires at least one and writes a specific refusal to the status file. Governs R13.
- KTD14. **The backup image moves from Debian bookworm to trixie.** Bookworm's curl links OpenSSL 3.0, which has no ML-KEM. Trixie's curl 8.14 links OpenSSL 3.5.9 and offers the hybrid group by default. Governs R14.
- KTD15. **Algorithm lists get one owner each, and the passkey list is validated when the container is built.** The metadata controller reads the verifier's list where it holds a copy today. A compiler pass or configuration validation refuses a passkey identifier with no verifier, because a constructor check would fail at the first request, not at deploy. `ClientKeySource` refuses a key type outside the verifier's set. Governs R15, R16, R17.
- KTD16. **Size limits stay as they are.** `DpopProofValidator::MAX_PROOF_BYTES` is 4096 and nginx's header buffers are at their defaults. No algorithm this plan enables needs more, and the inventory records the limits a post-quantum signature would hit.
- KTD17. **The outbound check lists the image's TLS groups.** A step in the production qualification asks the image's OpenSSL for its TLS 1.3 groups and fails without `X25519MLKEM768`. Governs R19.
- KTD18. **The registry measures its enrollment key by KTD7's rule.** `relay/cpp/server.cpp` reads the key file and checks only its length. The same two encodings and the same 256-bit floor apply there, restated in C++ because the registry shares no code with the application. Governs R20.

### High-Level Technical Design

Token signing and verification by mode:

```mermaid
flowchart TB
  setting{token signing setting}
  setting -->|hmac, default| hsecret[secret file in the secrets volume, web only]
  setting -->|rsa| rkey[RSA key pair]
  hsecret --> port[signing-key port, key validated when built]
  rkey --> port
  port --> issue[JwtGenerator and the League adapter path issue the token]
  port --> verify[Baander's validator]
  verify --> alg{token alg equals the configured mode's alg?}
  alg -->|no| refuse[401 AUTH_INVALID_TOKEN]
  alg -->|yes| sig[signature or tag, validity, revocation by jti]
  port --> jwks["/.well-known/jwks.json"]
  jwks -->|hmac| empty[empty key set]
  jwks -->|rsa| pub[public key]
```

Token mode by what an instance holds at start:

| Setting | Secret file | RSA files | Result |
|---|---|---|---|
| unset or `hmac` | present | any | HMAC; unused RSA files reported by `app:config:validate` |
| unset or `hmac` | absent | any | The preset's secret initialisation or the development bootstrap creates the secret, then HMAC; without either, web refuses to start |
| `rsa` | any | both present | RS256 |
| `rsa` | any | none | The preset's secret initialisation creates the pair, then RS256 |
| `rsa` | any | one of the two | Refused as an incomplete pair, as today |

Where each kind of exposure sits and who can close it:

| Hop or site | Exposure | Who closes it | This plan |
|---|---|---|---|
| Browser to reverse proxy | Recorded now, decrypted later | Operator | Guidance and a verification command (U10) |
| Registry API, registry to database | Recorded now, decrypted later | Baander | Hybrid group first (U7) |
| Backup file at the storage provider | Recorded now, decrypted later | Baander | Post-quantum recipients (U8) |
| Access token | Forged later | Baander | HMAC (U4 to U6) |
| DPoP proof, passkey, Web Push | Forged later | Browsers, authenticators, push services | Recorded as blocked (U1), agility (U9) |

### Sequencing

U1 first: its page is the record the other units update. U2 before U3. U4, then U5, then U6. U7, U8, U12 and U13 are independent of the application units and of each other. U9 and U10 are independent of each other. U11 last.

### Risks and Dependencies

| Risk | Mitigation |
|---|---|
| The token secret reaches a process that never needed the signing key. | KTD6 keeps it a web-only file; U6 asserts the worker containers do not mount it. |
| The replacement validator drops a check the League class made. | KTD4 lists the parity contract; U4's tests cover each item in both modes. |
| An algorithm-confusion token is accepted. | R10 and AE3: the algorithm comes from configuration, tested with the RSA-public-key-as-HMAC-secret token and `alg: none` in both modes. |
| An existing instance changes signer at its next start. | Sessions survive (R11, AE4). The roadmap entry and the upgrade note say so. |
| The preset generates a fresh `APP_SECRET` or TOTP key over existing data after its state directory is lost. | KTD8 and AE2: those two are generated only while no database volume exists. |
| The new floor stops an existing instance. | R6, the stop condition, and a refusal that names each variable. Development instances generate 64 hexadecimal characters already (`InstanceBootstrap`). U2 drills the one rotation the runbook calls unsupported. |
| The explicit group list drops a group a registry client needs. | The list keeps every group OpenSSL's default offers, and AE6 tests a classical-only peer. |
| The hybrid ClientHello is larger and some middleboxes mishandle it. | Preference only (R12): a peer that cannot complete the hybrid falls back. The operator guidance names the symptom. |
| The backup image's move to trixie changes other tools in it. | U12 reruns the backup contracts and updates the relay's third-party inventory. |
| Research claims about third-party runtimes were read from documentation, not run. | Each unit that depends on one verifies it first; U11 records what was verified. |

### Assumptions

- The standards statuses in the inventory are as read on 2026-12-02: RFC 10024 (hybrid key exchange for TLS 1.3, August 2026), RFC 9964 (ML-DSA for JOSE and COSE, May 2026) and RFC 9881 (ML-DSA in X.509, October 2025) are published; WebCrypto, WebAuthn authenticators and Web Push have no shipped post-quantum signature.
- age 1.3.2, OpenSSL 3.5.9 tuple syntax, trixie's curl and Go's TLS defaults behave as their documentation says. U7 settles OpenSSL's and Go's by command, U8 age's, and U12 curl's, before relying on them.

---

## Implementation Units

| Unit | Title | Main files | Depends on |
|---|---|---|---|
| U1 | Cryptographic inventory | `docs-book/part-2-developer-guide/architecture/` | None |
| U2 | Secret floor | `packages/baander-core/src/Secrets.php`, `src/Shared/Infrastructure/Security/ProductionSecrets.php` | U1 |
| U3 | Secret generation in the preset | `packages/baander-deployment/` | U2 |
| U4 | Baander's token validator and HMAC tokens | `src/Auth/Infrastructure/Security/OAuth/` | U2 |
| U5 | RSA mode, rotation and health in both modes | `src/Auth/`, `src/Command/`, `src/Shared/Infrastructure/Health/` | U4 |
| U6 | Token mode in deployment, tooling and documentation | `packages/baander-deployment/`, `packages/baander-dev-*`, `docs-book/` | U3, U5 |
| U7 | Registry key-exchange groups | `relay/cpp/transport.cpp`, `relay/tests/`, `packages/baander-dev-registry/` | None |
| U8 | Post-quantum backup recipients | `relay/backup/` | None |
| U9 | One owner per algorithm list | `src/Auth/` | U1 |
| U10 | Operator guidance and the outbound check | `docs-book/part-1-operator-guide/`, `docker/dev/`, `packages/baander-dev-qualification/` | U1 |
| U11 | Records | `ROADMAP.md`, threat models, `CONCEPTS.md` | All |
| U12 | Backup image base | `relay/docker/` | None |
| U13 | Registry enrollment key floor | `relay/cpp/server.cpp`, `relay/README.md` | None |

### U1. Cryptographic inventory

- **Goal:** One tracked page holds the verdict for every cryptographic site.
- **Requirements:** R1, R3.
- **Dependencies:** None.
- **Files:**
  - `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md` (new)
  - `docs-book/part-2-developer-guide/architecture/application-threat-model.md`
  - `docs-book/part-2-developer-guide/architecture/registry-threat-model.md`
- **Approach:**
  1. Write the page from the code, one row per site, grouped as the Verdicts table groups them: the Auth context, the rest of the server, deployment, the registry, the clients, developer tooling.
  2. State the margin (R3) at the top and the guidance it rests on, with each document's date.
  3. For each blocked row, name the party and the event that reopens it, such as a WebCrypto post-quantum signature shipping in stable browsers.
  4. Read `ui/` to fill the client rows and write nothing there.
- **Patterns to follow:** The threat models' "Threats and evidence" tables.
- **Test scenarios:** Test expectation: none -- documentation only.
- **Verification:** Every site in the Verdicts table has rows on the page with a file reference, each checked against the code it names.

### U2. Secret floor

- **Goal:** Production and the preset refuse secrets below 256 bits and service passwords below 32 characters.
- **Requirements:** R4, R6.
- **Dependencies:** U1.
- **Files:**
  - `packages/baander-core/src/Secrets.php`
  - `src/Shared/Infrastructure/Security/ProductionSecrets.php`
  - `packages/baander-deployment/src/Presets/Configuration.php`
  - `.env.test`, `.env.example`, `compose.test.yaml`
  - `tests/Unit/Shared/Infrastructure/Security/ProductionSecretsTest.php`
  - `packages/baander-deployment/tests/PresetDeploymentTest.php`
  - `packages/baander-core/tests/` (new test for `Secrets`)
  - `docs-book/part-1-operator-guide/maintenance/security.md`, `docs-book/part-1-operator-guide/maintenance/credential-rotation.md`
- **Approach:**
  1. Before changing the rule, read the lengths of the persistent instance's saved secrets without printing a value; stop if one is below the floor.
  2. Implement KTD7's rule once in `Secrets` and call it from the boot check and the preset, keeping the placeholder and committed-value refusals.
  3. Raise the password floor in `Secrets` and for the passwords inside `REDIS_URL`, `DATABASE_URL` and `DATABASE_CONTROL_URL`.
  4. Replace the committed test values (KTD9) wherever a production kernel or the test stack reads them, and keep `Secrets::COMMITTED_DEFAULTS` and `COMMITTED_TEST_VALUES` in step.
  5. Drill a preset start with a changed database password. The runbook calls that rotation unsupported and the pooler credentials helper reads as if it works; document the procedure the drill proves, and stop and ask if none works.
  6. Document, per secret, what rotation invalidates: `APP_SECRET` drops queued signed envelopes and cached entries and makes stored webhook secrets unreadable; the stream-URL secret ends outstanding delivery URLs; the TOTP key is not rotated by this plan and its rule is unchanged.
- **Patterns to follow:** The existing `secretProblem` and `passwordProblem` messages, which name the variable and never the value.
- **Test scenarios:**
  - Covers AE1. A 44-character hexadecimal `APP_SECRET` is refused; a 64-character one passes.
  - A 43-character base64url value of 32 bytes passes; a base64 value of 31 bytes is refused.
  - A 64-character value that is neither hexadecimal nor base64 is refused, with a message that names the accepted encodings.
  - A 31-character database password inside `DATABASE_URL` is refused; 32 URL-safe characters pass.
  - The TOTP key still requires exactly 32 decoded bytes.
  - The new committed test values pass the boot check, and the preset still refuses them.
- **Verification:** The unit tests pass, the stack lanes boot production kernels on the new values, the database-password drill is recorded with its result, and the documentation lists the rotation consequence of each secret.

### U3. Secret generation in the preset

- **Goal:** A new preset install starts without hand-made secrets, and no existing install has a secret replaced.
- **Requirements:** R5.
- **Dependencies:** U2.
- **Files:**
  - `packages/baander-deployment/src/Preset.php`
  - `packages/baander-deployment/src/Presets/Configuration.php`
  - `packages/baander-deployment/src/Presets/` (new generator class)
  - `packages/baander-deployment/tests/PresetDeploymentTest.php` and a new generator test
  - `deploy/preset/README.md`, `docs-book/part-1-operator-guide/getting-started/installation.md`
- **Approach:**
  1. Per KTD8. Let a configuration omit an operator secret; resolve it from the preset's private state, and generate it there with mode 0600 when the rules allow.
  2. Decide "new install" by the deployment's database volume, not by the state directory: a lost state directory over a live volume must refuse.
  3. Generate passwords from a URL-safe alphabet (KTD7).
  4. Print which secrets were generated and where they are kept, never a value, and tell the operator to back up that state with the database.
- **Patterns to follow:** How `Preset.php` keeps the rendered configuration in state; `LogCollection`'s generated log tokens for a create-only secret with a format check.
- **Test scenarios:**
  - A first start with no secrets in the configuration generates all of them, and the result passes U2's rule.
  - Covers AE2. With a database volume present and `APP_SECRET` missing, start refuses and generates nothing.
  - With a database volume present and only `STREAM_URL_HMAC_SECRET` missing, start generates that one.
  - A second start changes no generated secret.
  - A secret the operator supplies in the configuration is used and never overwritten.
  - `DB_PASSWORD` missing on an install with data refuses and names it.
- **Verification:** The tests pass, and the installation guide's secret step for the preset is gone.

### U4. Baander's token validator and HMAC tokens

- **Goal:** Access tokens are issued and verified with HMAC-SHA-256 by default, through Baander's own validator.
- **Requirements:** R7, R9, R10, R11.
- **Dependencies:** U2.
- **Files:**
  - `src/Auth/Application/Port/AccessTokenSigningKeyInterface.php`, `src/Auth/Application/Port/JwtGeneratorInterface.php`
  - `src/Auth/Infrastructure/Security/OAuth/JwtGenerator.php`, `AccessTokenSigningKey.php`
  - `src/Auth/Infrastructure/Security/OAuth/DpopAwareBearerTokenValidator.php`, `ResourceServerFactory.php`, `OAuth2Authenticator.php`
  - `src/Auth/Infrastructure/Doctrine/Entity/OAuth/AccessTokenEntity.php`
  - `src/Auth/Application/CommandHandler/OAuth/RevokeTokenHandler.php`
  - `src/Auth/Interface/Controller/OAuth/JwksController.php`
  - `config/packages/auth.yaml`, `config/services.yaml`
  - `tests/Unit/Auth/`, `tests/Functional/Auth/`, `tests/Fixtures/Auth/OAuthAccessTokenJwt.php`
- **Approach:**
  1. Confirm that only the web process issues or verifies access tokens; apply the stop condition otherwise.
  2. Write the validator's parity tests first, against today's behaviour (KTD4).
  3. Add the port with its HMAC implementation and route every issuer through it, giving the League adapter path `JwtGenerator`'s claims and header (KTD5).
  4. Replace the League resource server with Baander's validator, which takes its algorithm from the mode.
  5. Add the mode setting and the secret file path (KTD6), and fail web start on a missing or short secret.
  6. Return an empty key set from the JWKS controller in HMAC mode, and never pass the secret to `publicJwk()`.
- **Execution note:** Start with characterization tests of the current validator, then a failing functional test: sign in, call an API route, refresh, revoke, in HMAC mode.
- **Patterns to follow:** The ports aliased in `config/services.yaml`; `.agents/rules/architecture-rules.md` and the relevant `ddd-*.md` for the Auth context; the PS256 branch in `JwkPublicKeyConverter` as the shape for an algorithm chosen outside a library default.
- **Test scenarios:**
  - A token issued in HMAC mode authenticates an API request; its header names HS256 and carries no `kid`.
  - Each parity item holds in HMAC mode: an expired token, a token before its validity with leeway, a revoked `jti`, a missing or foreign `iss`, an audience without the server's identifier, the four request attributes, the exposed `cnf.jkt`, and 401 `AUTH_INVALID_TOKEN` for each refusal.
  - A token whose tag was made with another secret is refused.
  - An HMAC-mode server refuses an RS256 token made with a valid RSA key.
  - A token with algorithm `none` is refused.
  - A DPoP-bound HMAC token is refused without a matching proof, as an RS256 one is today.
  - Covers AE4. After the mode or the secret changes, an old access token is refused, the refresh token still yields a new one, and presenting the old token for revocation changes nothing.
  - The JWKS endpoint returns an empty key set, and the server metadata still validates against its schema.
  - A token minted through the League adapter path verifies like a `JwtGenerator` token.
  - A secret file holding 32 hexadecimal characters stops web start with a message naming the file; one holding 64 starts.
- **Verification:** The Auth unit and functional suites pass in HMAC mode, PHPStan and the import check pass on the changed files, and no file under `src/Auth` names RS256 outside the RSA implementation.

### U5. RSA mode, rotation and health in both modes

- **Goal:** An operator can keep public-key tokens, and rotation and health checks work in either mode.
- **Requirements:** R8, R10, R11.
- **Dependencies:** U4.
- **Files:**
  - `src/Auth/Infrastructure/Security/OAuth/AccessTokenSigningKey.php` (RSA implementation of the port)
  - `src/Command/OAuth/GenerateKeysCommand.php`
  - `src/Auth/Infrastructure/Security/OAuth/StagedOAuthSecretBundle.php`, `src/Command/` (the rotate-secrets command)
  - `src/Shared/Infrastructure/Health/HealthCheckService.php`, the configuration validation command and `ConfigBootCheckListener`
  - `tests/Unit/Auth/`, `tests/Functional/Auth/`, `tests/Unit/Command/`
- **Approach:**
  1. Move today's RS256 code behind the port as the `rsa` implementation.
  2. Give the staged bundle its HMAC form and its mode line under the new manifest version (KTD10).
  3. Make the health check, `app:config:validate` and the boot check listener judge the configured mode: HMAC needs the secret file and no key files.
- **Patterns to follow:** The staged bundle's manifest and its sign-and-verify self-test.
- **Test scenarios:**
  - Covers AE3. In RSA mode a token tagged with HMAC under the public key's text is refused, and so are `alg: none` and a token with a missing or foreign `iss`.
  - In RSA mode the JWKS endpoint publishes the key with its `kid`, as today.
  - `app:oauth:generate-keys` creates the key pair in RSA mode and the secret file in HMAC mode, and replaces neither when it exists.
  - An existing RSA key pair still signs and verifies.
  - The health check and `app:config:validate` report healthy in HMAC mode with no key files, and report unused RSA files without failing.
  - A staged rotation replaces the HMAC secret and leaves refresh tokens valid.
  - A bundle of the old manifest version is refused with a message naming the version.
- **Verification:** The Auth suites pass in both modes.

### U6. Token mode in deployment, tooling and documentation

- **Goal:** Deployment, developer tooling and documentation follow the token mode.
- **Requirements:** R7, R8, R10.
- **Dependencies:** U3, U5.
- **Files:**
  - `packages/baander-deployment/src/Preset.php`, `packages/baander-deployment/src/Presets/Renderer.php`, `packages/baander-deployment/src/Presets/Configuration.php`
  - `Dockerfile` (the `ci` stage's key generation)
  - `packages/baander-dev-ci/src/Backend/Runtime.php`, `packages/baander-dev-ci/src/Backend/StaticCheck.php`
  - `packages/baander-dev-qualification/src/Fixtures/Web/ShutdownWorkflow.php`, `RuntimeWorkflow.php`, `packages/baander-dev-qualification/src/Fixtures/Worker/OperatorProvisioning.php`
  - `packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php`, `src/Command/Dev/SetupCommand.php`
  - `tests/Fixtures/web-runtime.php`, `websocket-runtime.php`, `request-identity-runtime.php`, `tests/Fixtures/WebRuntime/StreamClient.php`, `tests/Fixtures/WebShutdown/drain-client.php`, `tests/Fixtures/TwoCommand/deployment.php`, `media-cost.php`, and the `tests/Fixtures/Auth/` scripts that read `config/secrets/oauth/private.key`
  - `docs-book/part-1-operator-guide/commands/app-oauth-generate-keys.md`, `app-auth-rotate-secrets.md`, `docs-book/part-1-operator-guide/configuration/authentication-and-limits.md`, `docs-book/part-1-operator-guide/configuration/README.md`, `docs-book/part-2-developer-guide/contexts/`
- **Approach:**
  1. The preset's secret initialisation creates what the configured mode needs and the `secrets` volume lacks (KTD6): the token secret in HMAC mode even when RSA key files are present, and the RSA pair in RSA mode even when a token secret is present. It keeps refusing an incomplete pair, and the documentation says which configuration key selects the mode.
  2. Replace the eight `openssl genrsa` sites in seven files with the default mode, keeping RSA where a fixture tests RSA on purpose.
  3. The development bootstrap backfills the token secret as it backfills the TOTP key, and its adoption check and `SetupCommand` judge the mode instead of requiring a key pair.
  4. Make the fixture scripts that mint tokens from the RSA private key mint with the configured mode's key material.
  5. Run the firewall and rotation acceptance tests in RSA mode as well as the default.
  6. Document the two modes, what JWKS returns in each, that an upgraded instance changes signer at its next start, and that switching ends outstanding access tokens only.
- **Patterns to follow:** How the preset declares and validates a setting; `InstanceBootstrap::configure`'s TOTP key backfill.
- **Test scenarios:**
  - A preset install starts with no RSA key files and issues working tokens.
  - A worker container mounts neither the token secret nor the key pair.
  - The CI backend runtime boots without the removed snippets.
  - A development instance created from scratch signs in, and an existing one with RSA files signs in after the bootstrap backfills the secret.
  - A `secrets` volume that holds RSA files gains the token secret and the instance starts in HMAC mode.
  - An install created in HMAC mode and switched to RSA gains the pair.
  - The web-runtime, web-shutdown and worker-operator container scripts pass with their fixtures minting HMAC tokens.
- **Verification:** `make ci` passes, a preview instance comes up and signs in, and no tooling file holds `openssl genrsa` outside an RSA-mode fixture.

### U7. Registry key-exchange groups

- **Goal:** The registry offers the hybrid group first on both TLS contexts, and tests prove what was negotiated.
- **Requirements:** R12.
- **Dependencies:** None.
- **Files:**
  - `relay/cpp/transport.cpp`, `relay/include/registry/transport.hpp`
  - `packages/baander-dev-registry/src/QualificationRunner.php`
  - `relay/tests/Support/TransportContract.php`, `relay/tests/Support/HttpContract.php`, `relay/tests/Support/ClusterContract.php`
  - `relay/README.md`
  - `docs-book/part-2-developer-guide/architecture/registry-threat-model.md`
- **Approach:**
  1. Settle by command, with the pinned OpenSSL, how the chosen group string behaves: tuple order, key shares, and which group a server picks when the client lists a classical group first.
  2. Set the group list in `restrict_tls` per KTD11, followed by the classical groups the default offers.
  3. Pass the pinned tool's path from the qualification runner to the contracts (KTD12).
  4. Assert acceptance, the listener's preference and the classical fallback, for the listener with the tool as client and for the database client with the tool as peer.
  5. In the container contract, which starts nodes from the built rqlite image, connect the tool to one node's API listener and to its node-to-node listener and assert the negotiated group. This is the evidence for the node-to-node verdict and for R14's server side.
  6. Leave the TLS 1.2 cipher list and protocol options unchanged.
- **Patterns to follow:** The existing contracts' idiom: a positive control proves the peer is reachable with the property, then the subject is tested; `restrict_tls` throwing when a policy string is unavailable.
- **Test scenarios:**
  - The database client negotiates `X25519MLKEM768` with a peer that offers it.
  - The listener negotiates `X25519MLKEM768` with a client that lists `X25519` first and the hybrid second.
  - A built rqlite node negotiates `X25519MLKEM768` on its API listener and on its node-to-node listener.
  - Covers AE6. The listener completes a handshake with a client that offers only `X25519`.
  - A TLS 1.2 peer with an accepted suite still connects.
  - The existing legacy-TLS and static-RSA refusals still pass.
  - Without the pinned tool's path, the group contracts fail and do not skip.
- **Verification:** The relay's native qualification passes with the new assertions, and the README's TLS paragraph names the group policy.

### U8. Post-quantum backup recipients

- **Goal:** Backups are encrypted only to post-quantum keys.
- **Requirements:** R13.
- **Dependencies:** None.
- **Files:**
  - `relay/backup/registry_backup.py`
  - `relay/backup/README.md`, `relay/backup/recipients.example.txt`
  - `relay/tests/Support/EncryptedBackupContract.php`, `relay/tests/Support/BackupContract.php`
  - `docs-book/part-2-developer-guide/architecture/registry-threat-model.md`
- **Approach:**
  1. Settle by command, with the pinned age 1.3.2, the post-quantum key flag, the recipient prefix, and what age does with a mixed file.
  2. Check the recipients file before each attempt per KTD13, and record a refusal in the status file with the reason.
  3. Change the runbook and the contract to create post-quantum keys.
  4. Extend the encrypted-backup contract to restore from a backup written to a post-quantum recipient.
- **Patterns to follow:** `load_config`'s `BackupError` messages; how the worker records a failed upload in its status file.
- **Test scenarios:**
  - Covers AE5. A classical recipient added after start stops the next attempt; no backup is written and the status names the recipient type.
  - An empty or unreadable recipients file is refused with a distinct reason.
  - A plugin recipient and an `age1tag1` recipient are refused.
  - An `age1tagpq1` recipient is accepted, if the pinned age encrypts to it without a plugin.
  - A file with two post-quantum recipients is accepted and each identity decrypts.
  - A backup written to a post-quantum recipient restores through the documented procedure.
- **Verification:** The backup contracts pass, and the runbook's first command creates a post-quantum key.

### U9. One owner per algorithm list

- **Goal:** Adding an algorithm later is one change, and a misconfigured or unverifiable algorithm fails early.
- **Requirements:** R15, R16, R17.
- **Dependencies:** U1.
- **Files:**
  - `src/Auth/Interface/Controller/OAuth/AuthorizationServerMetadataController.php`
  - `src/Auth/Infrastructure/Security/OAuth/DpopProofValidator.php`, `ClientAssertionVerifier.php`, `JwkPublicKeyConverter.php`
  - `src/Auth/Infrastructure/Security/Passkey/PasskeyService.php`, the Auth container configuration
  - `src/Auth/Domain/Model/OAuth/ValueObject/ClientKeySource.php`
  - `tests/Unit/Auth/`, `tests/Functional/Auth/`
  - `docs-book/part-2-developer-guide/contexts/auth-client-authentication.md`
- **Approach:**
  1. Confirm each reported defect in a test before changing code: an unmapped passkey identifier is advertised, and an unknown key type registers.
  2. Per KTD15. The accepted sets do not change: DPoP keeps EdDSA, ES256, ES384 and ES512, and still refuses RSA proofs by owner decision. No shipped passkey configuration fails the new validation.
  3. Keep the single source inside the layer rules: Interface reads it through an Application port, not from Infrastructure.
  4. Record in the inventory what a post-quantum algorithm would need here: a verifier branch, a thumbprint member set, and the size limits in KTD16.
- **Patterns to follow:** `AuthorizationServerMetadataTest`, which pins the advertised lists; the domain value object's existing refusals in `ClientKeySource`.
- **Test scenarios:**
  - The metadata's DPoP and client-assertion lists equal the verifiers' lists by construction, not by a pinned copy.
  - Covers AE7. A container built with a passkey identifier that has no verifier fails and names it; the default list builds.
  - Registration options list only identifiers the algorithm manager holds.
  - A client JWK Set with key type `AKP` is refused at registration with a message naming the accepted types.
  - RSA, EC and Ed25519 client keys register as today.
  - A DPoP proof signed with RS256 is still refused.
- **Verification:** The Auth suites pass, and the two confirmed defects each have a test that failed before the change.

### U10. Operator guidance and the outbound check

- **Goal:** An operator knows what their reverse proxy must offer and can check it, and the image's outbound TLS cannot lose the hybrid group unnoticed.
- **Requirements:** R18, R19.
- **Dependencies:** U1.
- **Files:**
  - `docs-book/part-1-operator-guide/getting-started/deployment-topology.md`
  - `docs-book/part-1-operator-guide/maintenance/security.md`
  - `docker/dev/gateway.conf.template`, `docker/dev/nginx.conf.template`
  - `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php` or the web equivalent
  - `scripts/` (a gate script, if the probe cannot hold the check)
- **Approach:**
  1. State in the topology page that production TLS is the operator's proxy, and give one proxy-neutral requirement: TLS 1.3 with `X25519MLKEM768` offered.
  2. Give the verification command and the expected output line, and name the symptom of a middlebox that mishandles the larger handshake.
  3. Add the negotiated protocol and group to the development gateway's access log.
  4. Add the outbound check per KTD17 to the production image qualification.
- **Patterns to follow:** The operator guide's existing proxy sections; `scripts/ffmpeg-capability-gate.sh` for a capability gate; the source-policy rule that a tooling probe tests files and runs no commands, which decides between the probe and a gate script.
- **Test scenarios:**
  - The qualification fails on an image whose OpenSSL lacks the hybrid group and passes on the current image.
  - A request through the development gateway logs `TLSv1.3` and `X25519MLKEM768` from a current browser.
  - Test expectation for the documentation: none -- prose only.
- **Verification:** The qualification passes with the new check, and a browser check against a preview instance shows the group in the gateway log.

### U11. Records

- **Goal:** The roadmap, threat models and vocabulary say what changed, what was verified and what stays open.
- **Requirements:** R1.
- **Dependencies:** U1 to U10, U12, U13.
- **Files:**
  - `ROADMAP.md`
  - `docs-book/part-2-developer-guide/architecture/application-threat-model.md`, `registry-threat-model.md`
  - `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`
  - `CONCEPTS.md`
- **Approach:** Record each checkpoint in the roadmap's form with the checks run and their counts. Move the blocked rows and the follow-up items into the roadmap's residual risks. Add `CONCEPTS.md` entries for the token signing mode and the secret floor. Update the inventory's verdicts from "changed by this plan" to their final state.
- **Test scenarios:** Test expectation: none -- records only.
- **Verification:** Every "changed" verdict on the inventory page points at the code that changed it, the roadmap lists what was not verified, and `prose-fix` has run on the changed prose.

### U12. Backup image base

- **Goal:** The backup worker's connection to the database can use the hybrid group.
- **Requirements:** R14.
- **Dependencies:** None.
- **Files:**
  - `relay/docker/backup.Dockerfile`, `relay/docker/qualification.Dockerfile`
  - `relay/third_party/inventory/`, `relay/tools/inventory/`
  - `relay/README.md`
- **Approach:** Per KTD14. Move the backup and qualification images to trixie, rerun the backup contracts in them, and update the third-party inventory for every changed package.
- **Patterns to follow:** The relay's inventory tooling for a changed pin; the digest pins on the existing base images.
- **Test scenarios:**
  - The backup image's curl lists `X25519MLKEM768` among its TLS groups.
  - The backup contracts pass in the rebuilt images.
  - The inventory check passes with the new package set.
- **Verification:** The backup qualification passes in the rebuilt image, and the inventory matches it.

### U13. Registry enrollment key floor

- **Goal:** The registry refuses an enrollment key below 256 bits.
- **Requirements:** R20.
- **Dependencies:** None.
- **Files:**
  - `relay/cpp/server.cpp`
  - `relay/tests/` (the start-up contract that covers the key file)
  - `relay/README.md`
  - `docs-book/part-2-developer-guide/architecture/registry-threat-model.md`
- **Approach:** Per KTD18. Replace the length check on the enrollment key file with the two encodings of KTD7, keep the upper bound, and give the README the command that generates a key. Regenerate the key the relay's own fixtures use.
- **Patterns to follow:** The existing `Invalid enrollment key file.` refusal in `server.cpp`; the relay's contract idiom of a positive control before the refusal.
- **Test scenarios:**
  - A key file of 64 hexadecimal characters starts the registry, and so does base64 of 32 bytes.
  - A key file of 32 hexadecimal characters is refused at start.
  - A 64-character file that is neither hexadecimal nor base64 is refused.
  - A capability minted under an accepted key still authorizes a first claim.
- **Verification:** The relay's native qualification passes with the new refusals, and the README's key step is one command.

---

## Verification Contract

| Check | Proves | Applies to |
|---|---|---|
| Tooling PHPUnit suite (`phpunit-tooling.xml.dist`), `composer check:tooling-architecture`, `composer check:tooling-format` | The preset and changed tooling | U3, U6, U10 |
| PHPUnit on `tests/Unit/Shared/Infrastructure/Security`, `packages/baander-core/tests`, `packages/baander-deployment/tests` | The floor and secret generation | U2, U3 |
| PHPUnit on `tests/Unit/Auth` and `tests/Functional/Auth`, run once per token mode | Token issue, verify, refresh, revoke; algorithm lists | U4, U5, U9 |
| `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports` | Changed application PHP | U2 to U6, U9 |
| The relay's native qualification and contracts named in `relay/README.md` | Negotiated groups, refusals, backups, the enrollment key floor | U7, U8, U12, U13 |
| `scripts/test-web-runtime-container.sh`, `scripts/test-web-shutdown-container.sh`, `scripts/test-worker-operator-container.sh` | Production kernels and token-minting fixtures in containers, before checkpoints 1 and 2 land | U2, U4 to U6 |
| `bash scripts/test-worker-production-container.sh` and the web image's production qualification | The outbound TLS group check | U10 |
| `make preview-up`, then a browser sign-in against the preview URL | Tokens work end to end in a running instance | U4 to U6 |
| `make ci` | Static and unit gates before each checkpoint lands | All |

Both token modes must pass the Auth suites. The registry checks run in the relay's own images, not the application's.

---

## Definition of Done

- Every requirement holds, each with its check recorded in `ROADMAP.md`.
- The inventory page lists every site in the Verdicts table, and no verdict reads "changed by this plan" without a pointer to the change.
- A new preset install has no RSA key files, issues HMAC-tagged access tokens and starts without hand-made secrets.
- The registry's qualification passes with a negotiated-group assertion, and a backup written to a post-quantum key has been restored.
- No file under `ui/rn`, `ui/shared/dpop` or `ui/shared/crypto` changed.
- `ce-code-review` has run on each checkpoint and its justified findings are applied.
- No experiment, alternative signer or unused setting remains in the diff.

---

## Sources

- RFC 10024, "Post-Quantum Traditional (PQ/T) Hybrid Key Agreement Mechanisms for TLS 1.3" (August 2026). RFC 9964, "ML-DSA for JOSE and COSE" (May 2026). RFC 9881, ML-DSA in X.509 (October 2025). Each read at `rfc-editor.org` on 2026-12-02.
- OpenSSL 3.5 `CHANGES.md`: the default TLS 1.3 group list begins with `X25519MLKEM768`.
- age v1.3.0 release notes and the v1.3.2 manual: `age-keygen -pq`, `age1pq1` recipients, no mixing with classical recipients.
- `packages/baander-core/src/Secrets.php`: the length-only floor and the committed values. `src/Kernel.php`: the boot check runs in every production process.
- `src/Auth/Infrastructure/Security/OAuth/JwtGenerator.php`, `AccessTokenSigningKey.php`, `DpopAwareBearerTokenValidator.php`, `ResourceServerFactory.php`, `src/Auth/Infrastructure/Doctrine/Entity/OAuth/AccessTokenEntity.php`: the RS256 sites and the per-request validation path.
- `vendor/league/oauth2-server/src/ResourceServer.php`, `CryptKey.php`, `AuthorizationValidators/BearerTokenValidator.php`: RSA or EC keys only, RS256 in a private method.
- `src/Auth/Infrastructure/Security/OAuth/StagedOAuthSecretBundle.php`: the RSA-shaped rotation bundle.
- `src/Auth/Infrastructure/Security/OAuth/DpopProofValidator.php`, `ClientAssertionVerifier.php`, `src/Auth/Interface/Controller/OAuth/AuthorizationServerMetadataController.php`: the duplicated algorithm lists.
- `src/Auth/Infrastructure/Security/Passkey/PasskeyService.php` (`createAlgorithmManager`) and `config/packages/auth.yaml` (`auth.passkey.algorithms`).
- `packages/baander-deployment/src/Preset.php`, `Presets/Configuration.php`, `Presets/Renderer.php`: the preset's refusal order, its secret initialisation, and which containers mount the key volume.
- `relay/cpp/transport.cpp` (`restrict_tls`), `relay/cpp/server.cpp` (the enrollment key file check), `relay/backup/registry_backup.py` (`load_config`), `relay/backup/README.md`, `relay/docker/backup.Dockerfile`, `packages/baander-dev-registry/src/QualificationRunner.php`.
- `packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php`: development instances generate 256-bit secrets and backfill the TOTP key.
- `ROADMAP.md`, "Security audit and review, November 2026": owner decisions that stay in force, including that DPoP refuses RSA proofs.
