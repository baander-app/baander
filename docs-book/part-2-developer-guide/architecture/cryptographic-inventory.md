# Cryptographic inventory

This page lists every place where Bånder hashes, encrypts, signs or exchanges keys,
with the algorithm, what it protects and a verdict against an attacker who has a
quantum computer. It covers the server, the web, desktop and native clients, the
registry and its backups, deployment and the developer tooling.

A quantum computer breaks public-key cryptography, in two ways that need different
answers:

- **Key exchange and public-key encryption.** Traffic or a file recorded today can
  be decrypted once the computer exists. Whatever the recording carried is then
  exposed, so these sites matter now.
- **Signatures.** A forgery needs the computer at the time of the attack. Nothing
  recorded today is exposed later.

A quantum computer weakens symmetric ciphers, keyed hashes and hash functions without
breaking them. [The margin](#the-margin) states the sizes this page accepts for those.

The [application threat model](application-threat-model.md) and the
[registry threat model](registry-threat-model.md) describe the controls these
algorithms serve. This page records the algorithms, so the two models cite it
instead of repeating them.

## How to read a row

Each row names one site: the primitive with its parameters, what it protects and for
how long that must hold, a verdict, and the files that fix the choice. A file
reference names the class, constant or setting to look for. Library code is cited by
package and locked version, because `vendor/` is not tracked.

A row describes the code at the commit that last changed the row. A statement about
a built image or a published document carries its own date and the way it was
checked. A statement marked "as researched on 2026-12-02" comes from the research
notes made when this inventory was planned: the text behind it was not opened again
when the page was written.

A verdict is one of these:

| Verdict | Meaning |
| --- | --- |
| Safe as it is | The site meets the margin, or a quantum computer gains nothing at it. |
| Safe once a named floor holds | The primitive meets the margin. Its key or password is an operator secret whose strength no check measures yet. The row names the floor that will: the [production secret floor](#production-secret-floor) or the [registry enrollment key](#registry-enrollment-key). |
| Open | The site is below the margin or cannot be judged, and no change is decided. The row says what is missing. |
| Exempt | A code a person types. It relies on expiry and rate limits, not on its length. |
| Being changed | Work in progress changes the site. The row describes today's code and names the target. |
| Blocked on a named party | Another party chooses the algorithm. The row names the party and the event that reopens it. |
| Operator-controlled | The operator's own infrastructure decides, and Bånder documents what it needs. |
| Selected against the default | The site runs only when an operator sets a setting away from a default that is safe as it is. The row names the setting and what the choice exposes. |
| Follows another row | The site makes no choice of its own. Its verdict is that of the row it names. |

## The margin

Symmetric and hash sites are judged against this margin, and only a site below it
changes:

1. Encryption keys and MAC keys hold 256 bits.
2. MAC tags and digests of stored tokens are 256 bits or longer.
3. A secret that a machine presents holds at least 128 bits, and a newly introduced
   one 256 bits.
4. A code a person types is exempt. It relies on expiry and rate limits.
5. Password hashing stays Argon2id at its current costs.

The margin rests on these documents. The last column says how each was read; every
read was on 2026-12-02.

| Document | Date | What the margin takes from it | How it was read |
| --- | --- | --- | --- |
| NIST IR 8547, "Transition to Post-Quantum Cryptography Standards" | Final, October 2026 | Symmetric primitives with at least 128 bits of classical strength need no transition. Key establishment is the urgent migration because of recorded traffic, and signatures may move later. | Status and date at `csrc.nist.gov`; content as researched on 2026-12-02 |
| RFC 9106, "Argon2 Memory-Hard Function for Password Hashing and Proof-of-Work Applications" | September 2021 | Its second recommended option is Argon2id with 64 MiB of memory. | Title, date and section 4 at `rfc-editor.org` |
| BSI TR-02102-1, "Cryptographic Mechanisms: Recommendations and Key Lengths" | Version 2026-01 | For long-term protection it advises 256-bit keys for symmetric encryption and MACs. The 256-bit rules come from here. | Version at `bsi.bund.de`; content as researched on 2026-12-02 |
| ANSSI, follow-up position paper on post-quantum cryptography | December 2023 | Encourages symmetric sizes equivalent to AES-256. | As researched on 2026-12-02 |
| NCSC (UK), "Next steps in preparing for post-quantum cryptography" | August 2024 | Symmetric algorithms with at least 128-bit keys and hash functions such as SHA-256 can stay. | As researched on 2026-12-02 |
| RFC 10024, hybrid key agreement for TLS 1.3 | August 2026 | Defines the `X25519MLKEM768` group, which this page calls the hybrid group. | Publication confirmed at `rfc-editor.org` |
| RFC 9964, ML-DSA for JOSE and COSE | May 2026 | Names the post-quantum signature algorithms a JWT, a DPoP proof or a passkey would use. | Publication confirmed at `rfc-editor.org` |
| RFC 9881, ML-DSA in X.509 | October 2025 | Defines post-quantum signatures in certificates. | Publication confirmed at `rfc-editor.org` |

The agencies disagree on one point. NIST and the NCSC accept 128-bit symmetric keys
and SHA-256, while the BSI and ANSSI prefer 256-bit keys for long-lived data. The
margin takes the stricter reading for keys and tags, which costs nothing here because
the code already uses 256-bit keys, and keeps SHA-256 where a digest only has to
resist preimages of a random token.

None of these documents asks for higher Argon2id costs, a larger RSA key or a
replacement for AES, XSalsa20 or SHA-256 on quantum grounds (as researched on
2026-12-02). A larger RSA key does not resist a quantum computer.

## Auth context

The Auth context has signatures and no key exchange or public-key encryption. Its one
cipher is symmetric.

### Passwords

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Password hash | Argon2id through libsodium: 65,536 KiB of memory, time cost 4. A hash made with these settings in the CI image on 2026-12-02 begins `$argon2id$v=19$m=65536,t=4,p=1$`. | The stored password of every account, for as long as the password is in use | Safe as it is | [`security.yaml`](../../../config/packages/security.yaml) (`password_hashers`), [`PasswordHasher`](../../../src/Auth/Infrastructure/Security/User/PasswordHasher.php); `symfony/password-hasher` 8.1.0 maps `argon2id` to its libsodium hasher when `ext-sodium` is loaded |
| Rehash at sign-in | `needsRehash` against the configured costs | Moves a stored hash to new costs at the next password sign-in | Safe as it is | [`PasswordAuthenticator`](../../../src/Auth/Infrastructure/Security/User/PasswordAuthenticator.php) |
| Decoy hash for unknown accounts | Argon2id of 16 random bytes, made once per worker | Equal sign-in timing for known and unknown addresses; no account | Safe as it is | [`PasswordAuthenticator`](../../../src/Auth/Infrastructure/Security/User/PasswordAuthenticator.php) (`dummyHash`) |
| Password length rule | 8 to 255 characters | Bounds the input of the hash | Safe as it is | [`PasswordPolicy`](../../../src/Auth/Application/Service/PasswordPolicy.php) |

### Second factor

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| TOTP shared secret | 32 random bytes, 52 characters in base32, which a person can type | The second factor, for the life of the enrolment | Safe as it is | [`TotpService`](../../../src/Auth/Infrastructure/Security/Totp/TotpService.php) (`SECRET_BYTES`) |
| TOTP secret at rest | XSalsa20-Poly1305 (libsodium secretbox): a key of exactly 32 bytes from `AUTH_TOTP_ENCRYPTION_KEY`, a random 24-byte nonce stored before the box, a 16-byte tag | The shared secret against a copy of the database, for the life of the enrolment. Replacing the key makes every stored secret unreadable. | Safe as it is | [`SodiumTotpSecretCipher`](../../../src/Auth/Infrastructure/Security/Totp/SodiumTotpSecretCipher.php), [`ProductionSecrets`](../../../src/Shared/Infrastructure/Security/ProductionSecrets.php) (the key is measured after base64 decoding) |
| App key | 125 random bits, 25 characters in base32, which a person can type, stored as SHA-256 | One music app's access to the member's libraries through the Subsonic-compatible API, until it is revoked | Safe as it is | [`AppKeySecret`](../../../src/Auth/Domain/Model/AppKeySecret.php) |
| Subsonic password and app key at rest | XSalsa20-Poly1305 (libsodium secretbox) under `AUTH_TOTP_ENCRYPTION_KEY`, as for the TOTP secret | The credential against a copy of the database. The protocol's token mode needs the plain text on the server. | Safe as it is | [`SodiumSubsonicCredentialCipher`](../../../src/Auth/Infrastructure/Security/Subsonic/SodiumSubsonicCredentialCipher.php) |
| Subsonic token | MD5 over the credential and a salt that the client chooses, sent with each request | The credential against whoever reads a request. The Subsonic protocol fixes the algorithm; an app key has too many bits to be found from its token. | Blocked on a named party | The Subsonic API; the `apiKey` mode of OpenSubsonic replaces it as clients take it up. [`AppKeyVerifier`](../../../src/Auth/Infrastructure/Security/Subsonic/AppKeyVerifier.php) (`isToken()`) |
| Pending TOTP secret | The same cipher, in the application cache | The secret between setup and confirmation, 600 seconds | Safe as it is | [`PendingTotpSecrets`](../../../src/Auth/Application/Service/PendingTotpSecrets.php) |

The six-digit code itself is in [Codes a person types](#codes-a-person-types).

### One-time tokens and stored digests

Every token below is random. Where a row says a token is stored as SHA-256, the
digest is unsalted: a salt would add nothing, because the input is not guessable.

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Token identifier | 80 characters from a 66-symbol alphabet, about 480 bits, from `random_bytes` | The value of refresh tokens, authorization codes, device codes and pushed request identifiers, and the `jti` of access tokens | Safe as it is | [`TokenId`](../../../src/Auth/Domain/Model/OAuth/TokenId.php); `hidehalo/nanoid-php` 2.0 |
| Refresh token | A token identifier, stored as SHA-256 | A session: 30 days per token, 90 days per chain | Safe as it is | [`RefreshTokenRepository`](../../../src/Auth/Infrastructure/Repository/OAuth/RefreshTokenRepository.php), [`auth.yaml`](../../../config/packages/auth.yaml) |
| Authorization code | A token identifier, stored as SHA-256 | The code grant, 60 seconds | Safe as it is | [`AuthCodeRepository`](../../../src/Auth/Infrastructure/Repository/OAuth/AuthCodeRepository.php) |
| Device code | A token identifier, stored as SHA-256 | Device grant polling, 900 seconds | Safe as it is | [`DeviceCodeRepository`](../../../src/Auth/Infrastructure/Repository/OAuth/DeviceCodeRepository.php) |
| Pushed request identifier | A token identifier, stored as it is and looked up by value | A reference to a pushed authorization request, 300 seconds | Safe as it is | [`PushedAuthorizationRequestRepository`](../../../src/Auth/Infrastructure/Repository/OAuth/PushedAuthorizationRequestRepository.php) |
| Password reset token | 32 random bytes, stored as SHA-256 | Account recovery, 60 minutes by default | Safe as it is | [`RequestPasswordResetHandler`](../../../src/Auth/Application/CommandHandler/User/RequestPasswordResetHandler.php), [`PasswordResetTokenRepository`](../../../src/Auth/Infrastructure/Repository/PasswordResetTokenRepository.php) |
| Email verification token | 32 random bytes, stored as SHA-256 | Ownership of an address, 24 hours | Safe as it is | [`EmailVerificationIssuer`](../../../src/Auth/Application/Service/EmailVerificationIssuer.php), [`EmailVerificationTokenRepository`](../../../src/Auth/Infrastructure/Repository/EmailVerificationTokenRepository.php) |
| Client secret | 32 random bytes, stored as SHA-256 and compared with `hash_equals` | A confidential client's identity, until rotated | Safe as it is | [`ClientSecret`](../../../src/Auth/Domain/Model/OAuth/ValueObject/ClientSecret.php) |
| PKCE | `S256` only: SHA-256 of the client's verifier | An authorization code against interception, 60 seconds | Safe as it is | [`AuthCode`](../../../src/Auth/Domain/Model/OAuth/AuthCode.php) (`CODE_CHALLENGE_METHOD`) |
| WebSocket ticket | 32 random bytes; the Redis key is its SHA-256 | One WebSocket handshake, at most 30 seconds | Safe as it is | [`WebSocketTickets`](../../../src/Auth/Application/Service/WebSocketTickets.php), [`RedisWebSocketTicketStore`](../../../src/Auth/Infrastructure/Cache/RedisWebSocketTicketStore.php) |
| DPoP nonce | 32 random bytes, single use | Freshness of a proof at the token endpoints, 300 seconds | Safe as it is | [`DpopNonceManager`](../../../src/Auth/Infrastructure/Security/OAuth/DpopNonceManager.php) |
| Passkey challenge | 32 random bytes, single use. The client names the ceremony by a random UUID of 122 bits, which only selects the stored options: the authenticator must still sign the challenge inside them. | Freshness of one ceremony, 300 seconds | Safe as it is | [`PasskeyService`](../../../src/Auth/Infrastructure/Security/Passkey/PasskeyService.php) (`CHALLENGE_TTL_SECONDS`), [`RedisPasskeyChallengeStore`](../../../src/Auth/Infrastructure/Cache/RedisPasskeyChallengeStore.php) |
| Replay keys | SHA-256 of a proof's or an assertion's `jti` as the Redis key | Refusal of a replayed proof or assertion while it is valid | Safe as it is | [`RedisDpopJtiCache`](../../../src/Auth/Infrastructure/Cache/RedisDpopJtiCache.php), [`RedisClientAssertionJtiStore`](../../../src/Auth/Infrastructure/Cache/RedisClientAssertionJtiStore.php) |
| Key thumbprint and token hash | SHA-256, fixed by RFC 7638 and RFC 9449: the `jkt` that binds a token to a key, and the `ath` that binds a proof to a token | The binding between a token and the key that may present it | Safe as it is | [`DpopJwkThumbprint`](../../../src/Auth/Infrastructure/Security/OAuth/DpopJwkThumbprint.php), [`DpopProofValidator`](../../../src/Auth/Infrastructure/Security/OAuth/DpopProofValidator.php) |

### Other digests and identifiers in Auth

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Client fingerprint | A SHA-256 the client computes and sends, 64 hexadecimal characters, compared with `hash_equals` | Detection of a token used from another client; the client chooses the value, so it authenticates nothing | Safe as it is | [`ClientFingerprint`](../../../src/Auth/Domain/Model/OAuth/ValueObject/ClientFingerprint.php), [`OAuth2Authenticator`](../../../src/Auth/Infrastructure/Security/OAuth/OAuth2Authenticator.php) |
| Refresh limiter key | SHA-256 of the presented refresh token as the rate-limit subject | Keeps a usable token out of the limiter's store | Safe as it is | [`RateLimitListener`](../../../src/Auth/Infrastructure/Security/RateLimitListener.php) |
| Rotation bundle digests | SHA-256 of each staged file in a manifest, compared with `hash_equals`; a check against partial writes, not a MAC | Completeness of a staged key rotation, until cutover | Safe as it is | [`StagedOAuthSecretBundle`](../../../src/Auth/Infrastructure/Security/OAuth/StagedOAuthSecretBundle.php) |
| League adapter identifiers | 40 random bytes | Token identifiers on the path a League grant would use | Safe as it is | [`AccessTokenRepository`](../../../src/Auth/Infrastructure/Adapter/OAuth/AccessTokenRepository.php), [`RefreshTokenRepository`](../../../src/Auth/Infrastructure/Adapter/OAuth/RefreshTokenRepository.php) |
| Fetched client key sets | HTTPS on port 443 to the host of a client's `jwks_uri`; the cache key is an xxh128 of the client's identifier and update time, both of which the server assigns | The freshness of a client's public keys; trust rests on that host's certificate | Follows [Outbound HTTPS](#outbound-https) | [`ClientJwksFetcher`](../../../src/Auth/Infrastructure/Security/OAuth/ClientJwksFetcher.php), [`ClientKeySetProvider`](../../../src/Auth/Infrastructure/Security/OAuth/ClientKeySetProvider.php) |

### Access tokens

Access tokens are the one signature where Bånder holds both ends: it issues them and
nothing else verifies them. They can therefore carry a keyed hash, which a quantum
computer does not break, where a third party would need a public-key signature.
`auth.access_token.signing` (`OAUTH_ACCESS_TOKEN_SIGNING`) selects the mode, and an
instance that sets none runs in `hmac`.

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Access-token tag, `hmac` mode (the default) | HS256: HMAC-SHA-256 over a JWT of type `at+jwt`, with a 256-bit tag. The key is the text of the secret file: hexadecimal of 64 characters or more, or base64 or base64url of 32 bytes or more. The web server measures it when it starts and does not start on less. In the prod environment it also refuses a secret the repository commits. | The authority of every API request. A token lives 3600 seconds; the secret lives until an operator replaces it. | Safe as it is | [`HmacAccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/HmacAccessTokenSigningKey.php), [`AccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/AccessTokenSigningKey.php) (`sign`, `configured`), [`AccessTokenSigningKeyStartupCheck`](../../../src/Auth/Infrastructure/Swoole/AccessTokenSigningKeyStartupCheck.php), [`auth.yaml`](../../../config/packages/auth.yaml) (`auth.access_token.signing`, `auth.access_token.secret_path`); issuers: [`JwtGenerator`](../../../src/Auth/Infrastructure/Security/OAuth/JwtGenerator.php), [`AccessTokenEntity`](../../../src/Auth/Infrastructure/Doctrine/Entity/OAuth/AccessTokenEntity.php) (`toString`, the path a League grant would use) |
| Access-token signature, `rsa` mode | RS256: RSA with SHA-256 over the same JWT, with the key's RFC 7638 thumbprint as `kid`. The key is RSA-2048 from the generator, or 2048 or 4096 bits from a rotation. When the key is built, one signature and its verification refuse a key below 2048 bits and a private key from another pair. Verification keeps the parsed public key and parses again only when the key text changes; each parse refuses a key that is not RSA or has under 2048 bits. | The same, on an instance whose operator selects the mode so that a third party can verify a token | Selected against the default with `OAUTH_ACCESS_TOKEN_SIGNING=rsa`. The key set publishes the public key, so a quantum computer that recovers the private key from it can sign access tokens that pass the signature check, until the key is replaced. | [`RsaAccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/RsaAccessTokenSigningKey.php), [`ParsedKeyRs256Signer`](../../../src/Auth/Infrastructure/Security/OAuth/ParsedKeyRs256Signer.php), [`AccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/AccessTokenSigningKey.php) (the check when the key is built) |
| Verification on API requests | The algorithm of the configured mode, never the one a token names: the token's `alg` header must equal it before the tag or signature is checked. Then validity without leeway, issuer, audience and the stored row by `jti`. | The same | Follows the row of the configured mode | [`DpopAwareBearerTokenValidator`](../../../src/Auth/Infrastructure/Security/OAuth/DpopAwareBearerTokenValidator.php), [`AccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/AccessTokenSigningKey.php) (`verified`) |
| Verification at revocation | The same algorithm check and tag or signature, validity ignored | That a token handed to the revocation endpoint is Bånder's own | Follows the row of the configured mode | [`AccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/AccessTokenSigningKey.php) (`tokenIdOf`) |
| Key generation and rotation | `app:oauth:generate-keys` creates the key of the configured mode: a secret of 256 bits from `random_bytes`, written as 64 hexadecimal characters, or an RSA-2048 pair. `app:auth:rotate-secrets` stages either mode in a bundle: the same kind of secret, or an RSA pair of 2048 or 4096 bits with a SHA-256 sign-and-verify round trip; the bundle's secret must pass the web server's own key. The preset's start and `app:dev:setup` run the generator when the key of the configured mode is missing, so an instance that holds only an RSA pair gains the secret; each development start writes the same kind of secret with `openssl rand -hex 32` when the instance's secrets volume has none. | The signing key | Safe as it is | [`GenerateKeysCommand`](../../../src/Command/OAuth/GenerateKeysCommand.php), [`StagedOAuthSecretBundle`](../../../src/Auth/Infrastructure/Security/OAuth/StagedOAuthSecretBundle.php), [`RotateSecretsCommand`](../../../src/Auth/Interface/Console/RotateSecretsCommand.php), [`Preset`](../../../packages/baander-deployment/src/Preset.php) (`initializeSecrets`), [`SetupCommand`](../../../src/Command/Dev/SetupCommand.php), [`ComposeRuntime`](../../../packages/baander-dev-environment/src/Runtime/ComposeRuntime.php) (`prepare`) |
| Published key | `/.well-known/jwks.json` holds no key in the `hmac` mode, because the secret has no public half. In the `rsa` mode it holds the one RSA key with `alg` `RS256`. | Lets a third party verify a token, in the `rsa` mode only | Follows the row of the configured mode | [`JwksController`](../../../src/Auth/Interface/Controller/OAuth/JwksController.php), [`RsaAccessTokenSigningKey`](../../../src/Auth/Infrastructure/Security/OAuth/RsaAccessTokenSigningKey.php) (`publicJwks`) |

The `rsa` mode serves a verifier outside Bånder, and that verifier decides which
signatures it can check. Its row reopens when a verifier an operator needs accepts
ML-DSA under the names RFC 9964 registers. Bånder builds its tokens with
`lcobucci/jwt` 5.7.0, which has no ML-DSA signer. The locked `web-token/jwt-library`
4.3.1 has ML-DSA-44, ML-DSA-65 and ML-DSA-87 signers (as read on 2026-12-15), but no
code in `src/` uses it. A post-quantum mode would need a signer, a published key of
type `AKP`, and generation and rotation of that key.

### DPoP proofs

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Proof verification | A JWS signed by the key in its own header. Accepted algorithms: EdDSA (Ed25519), ES256, ES384 and ES512. RSA is not accepted. A proof over 4096 bytes is refused before it is parsed. Each web worker keeps up to 256 parsed ES256 keys, found by their whole key text; the signature is still checked on every proof. | The binding of every token to its holder's key. A proof is accepted within 60 seconds of clock skew; the key lives as long as the token chain, up to 90 days. | Blocked on browser vendors | [`DpopProofValidator`](../../../src/Auth/Infrastructure/Security/OAuth/DpopProofValidator.php) (`SUPPORTED_ALGORITHMS`, `MAX_PROOF_BYTES`), [`JwkPublicKeyConverter`](../../../src/Auth/Infrastructure/Security/OAuth/JwkPublicKeyConverter.php), [`ParsedKeyEs256Signer`](../../../src/Auth/Infrastructure/Security/OAuth/ParsedKeyEs256Signer.php) |
| Advertised algorithms | The verifier's own list, read through a port. No second copy exists. | Client discovery | Follows the verifier | [`AuthorizationServerMetadataController`](../../../src/Auth/Interface/Controller/OAuth/AuthorizationServerMetadataController.php), [`AcceptedSigningAlgorithms`](../../../src/Auth/Infrastructure/Security/OAuth/AcceptedSigningAlgorithms.php) |

The web client signs with ES256 from a key the browser will not export (see
[Web client](#web-client)). WebCrypto is the only place a browser key can be
non-extractable, and no stable browser ships a post-quantum signature there (as
researched on 2026-12-02). The row reopens when a post-quantum signature
with non-extractable keys ships in WebCrypto in the stable releases of the browsers
Bånder supports. A proof with two signatures would be a format of Bånder's own, so
it is not built.

Two limits would refuse such a proof today. `MAX_PROOF_BYTES` is 4096, and an
ML-DSA-65 public key and signature are 1,952 and 3,309 bytes before encoding (RFC 9964,
as researched on 2026-12-02). The proof also travels in one request header. No
nginx configuration in the repository sets `large_client_header_buffers` or
`client_header_buffer_size`, so nginx's default applies, which its documentation gives
as 8 KB for one header line (as researched on 2026-12-02). Both limits stay as they
are until the row reopens.

Accepting a post-quantum proof would then take these changes, and no others:

- the algorithm's name in `DpopProofValidator::SUPPORTED_ALGORITHMS`, which is the one
  list of accepted proof algorithms;
- a verification branch in `JwkPublicKeyConverter::verify`;
- a case for the key type RFC 9964 registers, `AKP`, in
  [`JwkKeyType`](../../../src/Auth/Domain/Model/OAuth/ValueObject/JwkKeyType.php) with its conversion. The
  conversion is a `match` without a default arm, so static analysis reports a case
  that lacks one;
- the key type's member set in `DpopJwkThumbprint::CANONICAL_MEMBERS`, and its private
  member among `JwkPublicKeyConverter::PRIVATE_KEY_MEMBERS`;
- a larger `MAX_PROOF_BYTES`, and header buffers to match.

OpenSSL 3.5.9 in the CI image, asked on 2026-12-02, makes an ML-DSA-44, ML-DSA-65 and
ML-DSA-87 public key of 1,334, 1,974 and 2,614 bytes in its DER encoding, and a
signature of 2,420, 3,309 and 4,627 bytes. A proof carries both in base64url, so even
the smallest set exceeds 4096 bytes.

### Client authentication

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| `private_key_jwt` assertion | A JWS under a key the client registered or publishes. Accepted algorithms: EdDSA, ES256, ES384, ES512, PS256, RS256, RS384 and RS512. | A confidential client's identity. An assertion lives at most 300 seconds; the key is the client's. | Blocked on client software | [`ClientAssertionVerifier`](../../../src/Auth/Infrastructure/Security/OAuth/ClientAssertionVerifier.php) (`SUPPORTED_ALGORITHMS`) |
| Signature verification | Ed25519 through libsodium; ECDSA on P-256, P-384 and P-521 and RSA with PKCS #1 v1.5 or PSS padding through OpenSSL. An RSA modulus has 2048 to 4096 bits and the exponent 65537. | Shared by assertions and DPoP proofs | Follows the two rows that use it | [`JwkPublicKeyConverter`](../../../src/Auth/Infrastructure/Security/OAuth/JwkPublicKeyConverter.php) |
| Registered client keys | At most 10 public keys in 64 KB; no symmetric key and no private member; an OKP key must be Ed25519; an RSA key has at most 4096 bits and the exponent 65537. A key set an administrator gives holds only `EC`, `OKP` or `RSA` keys; another type is refused at registration and at key replacement. A set the client publishes at its `jwks_uri` may hold a key of another type, which verifies nothing and is passed over. | What an administrator may register for a client | Follows the assertion row | [`ClientKeySource`](../../../src/Auth/Domain/Model/OAuth/ValueObject/ClientKeySource.php), [`JwkKeyType`](../../../src/Auth/Domain/Model/OAuth/ValueObject/JwkKeyType.php) |
| Advertised algorithms | The verifier's own list, read through the same port | Client discovery | Follows the verifier | [`AuthorizationServerMetadataController`](../../../src/Auth/Interface/Controller/OAuth/AuthorizationServerMetadataController.php), [`AcceptedSigningAlgorithms`](../../../src/Auth/Infrastructure/Security/OAuth/AcceptedSigningAlgorithms.php) |

The client chooses its key, so Bånder can only accept more. The row reopens when a
client Bånder must admit signs assertions with ML-DSA under the names RFC 9964
registers. The verifier would then gain a branch beside PS256, which already goes to
OpenSSL directly because `lcobucci/jwt` 5.7.0 has no signer for it. The algorithm's
name joins `ClientAssertionVerifier::SUPPORTED_ALGORITHMS`, the key type joins
`JwkKeyType` as for a proof, and its private member joins the members
`ClientKeySource` refuses in a registered key. An assertion travels in the request
body, so the proof's size limits do not apply to it.

### Passkeys

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Accepted credential algorithms | The COSE identifiers -7, -35, -36, -257, -258, -259, -37 and -8: ES256, ES384, ES512, RS256, RS384, RS512, PS256 and EdDSA. Registration offers the identifiers the algorithm manager holds, in the configured order. A configured identifier without a verifier stops the container build with an error that names it. | Passkey sign-in and step-up. An assertion lives for one ceremony; the credential key lives in the authenticator for years. | Blocked on authenticator vendors and `web-auth/cose-lib` | [`auth.yaml`](../../../config/packages/auth.yaml) (`auth.passkey.algorithms`), [`PasskeyAlgorithms`](../../../src/Auth/Infrastructure/Security/Passkey/PasskeyAlgorithms.php) (`VERIFIERS`), [`PasskeyAlgorithmsPass`](../../../src/Auth/Infrastructure/Security/Passkey/PasskeyAlgorithmsPass.php), [`PasskeyService`](../../../src/Auth/Infrastructure/Security/Passkey/PasskeyService.php) |
| Attestation formats | `none` and `packed` always; `fido-u2f`, `android-key`, `apple` and `tpm` when attestation is requested | Authenticator provenance, at registration | Follows the row above | [`PasskeyService`](../../../src/Auth/Infrastructure/Security/Passkey/PasskeyService.php) |

The authenticator creates the key and picks from the algorithms the server offers. The
locked `web-auth/cose-lib` 4.8.2 has no ML-DSA verifier: its signature algorithms are
ECDSA, EdDSA and RSA. No certified authenticator creates an ML-DSA credential (as
researched on 2026-12-02). The row reopens when a `web-auth/cose-lib` release verifies
the ML-DSA identifiers of RFC 9964 (-48, -49 and -50, as researched on 2026-12-02) and
platform authenticators create credentials with them. An entry in
`PasskeyAlgorithms::VERIFIERS` and the identifier in `auth.passkey.algorithms` then add
the algorithm.

### Codes a person types

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| TOTP code | RFC 6238 with HMAC-SHA-1, six digits, 30-second steps, one step of skew either side; each step is accepted once | One sign-in or step-up | Exempt | [`TotpService`](../../../src/Auth/Infrastructure/Security/Totp/TotpService.php); `spomky-labs/otphp` 11.5.1 defaults |
| Device user code | 8 letters from a 20-letter alphabet, about 34.6 bits, stored as it is | The device grant, 900 seconds, behind a limit of 30 lookups per 5 minutes per address | Exempt | [`DeviceCode`](../../../src/Auth/Domain/Model/OAuth/DeviceCode.php) (`USER_CODE_ALPHABET`), [`auth.yaml`](../../../config/packages/auth.yaml) (`auth.rate_limit.oauth_device_verify`) |
| Pairing code | 8 letters from the same alphabet in two groups of four | One local pairing session of the Discovery context, 5 minutes, behind the discovery rate limit | Exempt | [`PairingCode`](../../../src/Discovery/Domain/ValueObject/PairingCode.php), [`PairingSession`](../../../src/Discovery/Domain/Model/PairingSession.php) |

## The rest of the server

### Production secret floor

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Floor for `APP_SECRET` and `STREAM_URL_HMAC_SECRET` | 256 bits of content, not a placeholder or a committed value. A value of only hexadecimal digits needs 64 characters; any other value must be base64 or base64url, padded or not, of 32 bytes or more. Hexadecimal is tested first, because 44 hexadecimal characters hold 176 bits and also decode as base64 to 33 bytes. The value is measured as written, so whitespace around it is refused. The rule bounds the alphabet and the length, not the randomness. | The key of every site keyed by one of the two secrets, for the life of the deployment | Safe as it is | [`Secrets`](../../../packages/baander-core/src/Secrets.php) (`secretProblem`, `MINIMUM_SECRET_BYTES`, `MINIMUM_SECRET_HEX_CHARACTERS`) |
| Floor for `AUTH_TOTP_ENCRYPTION_KEY` | Base64 that decodes to exactly 32 bytes, the key length the cipher takes | The TOTP cipher's key | Safe as it is | [`Secrets`](../../../packages/baander-core/src/Secrets.php) (`base64KeyProblem`), [`ProductionSecrets`](../../../src/Shared/Infrastructure/Security/ProductionSecrets.php) |
| Floor for database and Redis passwords | At least 32 characters that are not a committed value or a placeholder, in `REDIS_PASSWORD`, in the preset's `DB_PASSWORD` and, percent-decoded, in each connection URL. Any character counts, so the rule bounds the length alone: 32 random hexadecimal characters hold 128 bits. | The service logins, for the life of the deployment | Safe as it is | [`Secrets`](../../../packages/baander-core/src/Secrets.php) (`passwordProblem`, `MINIMUM_PASSWORD_CHARACTERS`), [`ProductionSecrets`](../../../src/Shared/Infrastructure/Security/ProductionSecrets.php) |
| Committed Web Push key | The boot check refuses a VAPID private key whose SHA-256 is that of a key the repository once committed | Push signatures against a key that is public in history | Safe as it is | [`ProductionSecrets`](../../../src/Shared/Infrastructure/Security/ProductionSecrets.php) (`COMMITTED_VAPID_KEY_DIGESTS`) |
| Retired test values | The secrets that `.env.test` and the fixture workflows committed before the floor rose. Each still passes the secret rule as unpadded base64url, and git history keeps them. The preset refuses them, as it refuses every committed test value. The boot check refuses them too, as `APP_SECRET`, `STREAM_URL_HMAC_SECRET` or the TOTP key, because no test boots on them. It accepts the current test values, which the tests boot production kernels on. | A deployment against a secret that is public in the repository's history | Safe as it is | [`Secrets`](../../../packages/baander-core/src/Secrets.php) (`RETIRED_TEST_VALUES`, `COMMITTED_TEST_VALUES`, `committed`), [`ProductionSecrets`](../../../src/Shared/Infrastructure/Security/ProductionSecrets.php) (`problems`) |
| Where the floor runs | Every production process checks it at boot, and the preset checks it before it renders or starts a deployment and before it stops a running one. On 2026-12-02 a `start` with a 44-character hexadecimal `APP_SECRET` and a 31-character `DB_PASSWORD` was refused on a disposable deployment, and its seven service containers kept running. The preset generates each secret and password a configuration leaves out, from 32 random bytes: the TOTP key as base64, the other four as 64 hexadecimal characters. It keeps each in a file of mode 0600 in its state directory and never writes a kept one again. Once the deployment's database volume exists, it generates only `STREAM_URL_HMAC_SECRET` and `REDIS_PASSWORD`, and refuses by name when `APP_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY` or `DB_PASSWORD` is neither supplied nor kept. | The same | Safe as it is | [`Kernel`](../../../src/Kernel.php), [`Configuration`](../../../packages/baander-deployment/src/Presets/Configuration.php) (`assertDeployable`, `assertSuppliedSecretsDeployable`), [`Preset`](../../../packages/baander-deployment/src/Preset.php) (`start`, `resolveSecrets`), [`GeneratedSecrets`](../../../packages/baander-deployment/src/Presets/GeneratedSecrets.php) |

### Keyed hashes

Every MAC in this table is HMAC-SHA-256 with its full 256-bit tag, compared with
`hash_equals`.

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Signed delivery URL and book cookie | HMAC-SHA-256 over the path and expiry, keyed by `STREAM_URL_HMAC_SECRET` used directly; 64 hexadecimal characters in the URL, or behind the expiry in the cookie `baander_book` for the prepared files of one book | Bearer access to manifests, segments, original media and subtitle files, and to the prepared files of a book. Both are valid for at most 24 hours; the key for the life of the deployment. | Safe as it is | [`HmacStreamAuthAdapter`](../../../src/Transcode/Infrastructure/Auth/HmacStreamAuthAdapter.php), [`BookFiles`](../../../src/Books/Application/Service/BookFiles.php) |
| Cache value tag | HMAC-SHA-256, a 32-byte tag before each value. The key is HMAC-SHA-256 of a fixed label under `APP_SECRET`. | Cached values against a forged serialized object, for the life of the entry | Safe as it is | [`AuthenticatedMarshaller`](../../../src/Shared/Infrastructure/Cache/AuthenticatedMarshaller.php) |
| Signed worker message | HMAC-SHA-256 over the body and headers, under a key derived from `APP_SECRET` | Queued messages against a writer to Redis, while a message is queued or kept as failed | Safe as it is | [`AsyncWorkloadCompilerPass`](../../../src/Shared/Infrastructure/Messaging/AsyncWorkloadCompilerPass.php) (fails the container build for a transport that does not sign); `symfony/messenger` 8.1.12, `SigningSerializer` |
| Webhook delivery signature | `sha256=` and HMAC-SHA-256 over the timestamp and payload, keyed by the webhook's own secret of 32 random bytes | Authenticity of a delivery to the receiver, until the secret is rotated | Safe as it is | [`HmacSigner`](../../../src/Notification/Infrastructure/Webhook/HmacSigner.php), [`CreateWebhookHandler`](../../../src/Notification/Application/Handler/CreateWebhookHandler.php), [`RotateWebhookSecretHandler`](../../../src/Notification/Application/Handler/RotateWebhookSecretHandler.php) |

### Encryption at rest

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Webhook secret | AES-256 in counter mode with an HMAC-SHA-256 tag of 32 bytes and a 32-byte salt. The keys come from `APP_SECRET` through PBKDF2-SHA-256 with 100,000 iterations and HKDF. | Webhook secrets against a copy of the database, for as long as the copy and the same `APP_SECRET` exist | Safe as it is | [`WebhookSecretCodec`](../../../src/Notification/Infrastructure/Webhook/WebhookSecretCodec.php); `defuse/php-encryption` 2.4.0, `Core` and `KeyOrPassword` |

The TOTP cipher is under [Second factor](#second-factor). Three stored values have no
cipher: the server API key of local Discovery registration, the access and refresh
tokens of third-party credentials, which no code path writes yet, and a push
subscription's keys, which are the browser's. See
[`ServerInstanceEntity`](../../../src/Discovery/Infrastructure/Doctrine/Entity/ServerInstanceEntity.php),
[`ThirdPartyCredentialEntity`](../../../src/Auth/Infrastructure/Doctrine/Entity/ThirdPartyCredentialEntity.php)
and
[`PushSubscriptionEntity`](../../../src/Notification/Infrastructure/Doctrine/Entity/PushSubscriptionEntity.php).
A quantum computer changes nothing for them.

### Other random credentials

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Playback capability and recovery credential | 32 random bytes each, stored as SHA-256 | Control of one playback endpoint; the recovery credential lives 30 days | Safe as it is | [`PlaybackStore`](../../../src/Session/Infrastructure/Doctrine/PlaybackStore.php) |
| Log agent tokens | 32 random bytes each, generated by the preset, compared as a bearer token | Queries and checkpoints of the log agent, for the life of the deployment | Safe as it is | [`LogCollection`](../../../packages/baander-deployment/src/Observability/LogCollection.php), [`AgentProtocol`](../../../src/Shared/Infrastructure/LogViewer/Agent/AgentProtocol.php), [`bin/log-agent.php`](../../../bin/log-agent.php) |
| Preset-generated secrets | 32 bytes from `random_bytes` for each of `APP_SECRET`, `STREAM_URL_HMAC_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY`, `DB_PASSWORD` and `REDIS_PASSWORD` that a preset configuration leaves out: the TOTP key as base64, the other four as 64 hexadecimal characters. The hexadecimal form is the generator's choice; the password floor sets no character rule. Each is kept in a file of mode 0600 in the state directory, which the preset writes once. The preset refuses to go back to a kept file after a render or start used another value, and refuses a kept file that holds a control character. | The five secrets of a preset deployment, for its life | Safe as it is | [`GeneratedSecrets`](../../../packages/baander-deployment/src/Presets/GeneratedSecrets.php) (`generate`, `resolve`), [`Preset`](../../../packages/baander-deployment/src/Preset.php) (`resolveSecrets`) |
| Log snapshot handle | 24 random bytes as the name of a stored snapshot. A 12-byte identifier inside the snapshot is a label: the store loads only the 48-character handle. | Continuation of a log query by the client that started it, 15 minutes | Safe as it is | [`FileLogSnapshotStore`](../../../src/Shared/Infrastructure/LogViewer/Http/FileLogSnapshotStore.php), [`FederatedLogViewer`](../../../src/Shared/Application/LogViewer/Service/FederatedLogViewer.php) |
| Lease tokens | 32 random bytes per claim of an outbox row, a notification delivery, a transcode or an audio rendition; 16 for a subtitle asset | Fencing between workers that already hold the database login; no client presents them | Safe as it is | [`OutboxRepository`](../../../src/Shared/Domain/Event/Outbox/OutboxRepository.php), [`TranscodeRuntimeState`](../../../src/Transcode/Infrastructure/Doctrine/TranscodeRuntimeState.php), [`SubtitleAssetPreparation`](../../../src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php) |
| Session identifier | 63 hexadecimal characters cut from 32 random bytes, in the web server bundle's session storage | A framework session; the API firewall is stateless | Safe as it is | [`SwooleSessionStorage`](../../../packages/swoole-bundle/src/Bridge/Symfony/HttpFoundation/Session/SwooleSessionStorage.php) (`generateId`), [`security.yaml`](../../../config/packages/security.yaml) |
| Native execution token | 32 random bytes per attempt, behind a socket readable only by the process user | Control of one encoder process | Safe as it is | [`NativeExecutionDaemon`](../../../src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php) |
| Script nonce | 18 random bytes per page view | The page's content security policy, for one response | Safe as it is | [`SecurityHeadersListener`](../../../src/Shared/Infrastructure/EventListener/SecurityHeadersListener.php) |

### Web Push

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Payload encryption | Ephemeral ECDH on P-256, HKDF-SHA-256 and AES-128-GCM, as RFC 8291 fixes them. The route accepts the `aes128gcm` encoding and the older `aesgcm`, and requires the client to name one. | A notification's title, body and link on its way through the push service. A recording can be decrypted later. | Blocked on the IETF and the push services | [`PushSubscriptionController`](../../../src/Notification/Interface/Controller/PushSubscriptionController.php), [`SendPushToSubscriptionHandler`](../../../src/Notification/Application/Handler/SendPushToSubscriptionHandler.php); `minishlink/web-push` 11.0.0, `Encryption` |
| Server identity (VAPID) | ES256 on P-256, as RFC 8292 fixes it; the library caps a token at 12 hours. A pair that the server made itself is stored with its private key sealed by the cipher of [webhook secrets](#encryption-at-rest). | Bånder's identity toward a push service, until the key is replaced | Blocked on the IETF and the push services | [`GenerateVapidKeysCommand`](../../../src/Notification/Interface/Console/GenerateVapidKeysCommand.php), [`StoredPushServerKeys`](../../../src/Notification/Infrastructure/Push/StoredPushServerKeys.php); `minishlink/web-push` 11.0.0, `VAPID` |

The browser and its push service fix both algorithms, and the 128-bit content key is
below the margin for the same reason. The rows reopen when a successor to RFC 8291 and
RFC 8292 with a post-quantum key agreement is published and one of the push services
in `notification.push.allowed_domains` accepts it. Until then, a later decryption
discloses what the notification said.

### Outbound HTTPS

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Requests to metadata providers, push services, webhook receivers, mail and tracing endpoints | TLS from the image's OpenSSL through curl or PHP streams. The provider and push clients verify the certificate and host name. No code sets a group list. | Provider credentials and request content in transit. A recording can be decrypted later when the handshake used a classical group. | Safe as it is: the client offers the hybrid group first. A destination that lacks it still negotiates a classical group. | [`PublicHttpClient`](../../../packages/baander-http-client/src/PublicHttpClient.php), [`PushTransport`](../../../src/Notification/Infrastructure/Push/PushTransport.php), [`Dockerfile`](../../../Dockerfile) (the base image), [`Production`](../../../packages/baander-dev-qualification/src/Fixtures/Worker/Production.php) (`validateOutboundKeyExchange`, the check that curl offers the hybrid group) |

Checked on 2026-12-02 in the CI image built from commit `d97f1e6bb`, which shares
its runtime stage with the production image: OpenSSL is 3.5.9, and with no settings
`openssl s_client`, curl 8.14.1, PHP's curl extension and PHP's stream client each
list `X25519MLKEM768` first among their groups. The first two report it as the
negotiated group against a default OpenSSL server. Checked again the same day in the
web and worker images built from that commit: with no settings, curl, PHP's curl
extension and PHP's stream client each negotiated `X25519MLKEM768` with nginx 1.30.8
on its default groups, and each completed a handshake with a listener that accepts
only that group.

The image does not pin OpenSSL; it takes Debian's package and upgrades it at build.
The production worker qualification guards the offer instead.
[`Production`](../../../packages/baander-dev-qualification/src/Fixtures/Worker/Production.php)
(`validateOutboundKeyExchange`) starts `openssl s_server` on loopback in the worker
image, under `--network none`, with a throwaway certificate, accepting TLS 1.3 with
`X25519MLKEM768` as its only group. PHP's curl extension, with its default groups, must complete a
request to that server, and the same request restricted to `X25519` must fail its
handshake; otherwise the server accepted a classical group and the first request
proved nothing. A change to the image's OpenSSL or to its configuration that drops the
hybrid group from the default offer therefore fails the check. On 2026-12-03, in the
worker image built from commit `d97f1e6bb`, the check passed as built. Under an
OpenSSL configuration whose default groups were `X25519:secp256r1`, the default request
failed its handshake, while `openssl list -tls1_3 -tls-groups` still named
`X25519MLKEM768`. CI's `worker-chromium` job runs the check through
`php scripts/test.php run worker-production` on the worker image CI builds for every
push to `master` and every pull request
([`ci.yaml`](../../../.github/workflows/ci.yaml)). The check has three limits. It
proves that curl offers the group, not that it offers it first. It does not exercise
PHP's stream client. It also asks the worker image only: that image is built from the
web image's stage, and no qualification asks the web image itself.

A webhook receiver may be plain `http`
([`WebhookDestinationPolicy`](../../../src/Notification/Infrastructure/Webhook/WebhookDestinationPolicy.php)),
and a mail server's TLS depends on the operator's `MAILER_DSN`: PHP's default certificate
and host name checks apply, and `require_tls=true` refuses a server without STARTTLS.

The FFmpeg image's build pins OpenSSL 3.6.1 as one of its sources
([`sources.txt`](../../../docker/ffmpeg/build-script/sources.txt)); how FFmpeg links it
was not read for this page. Transcode inputs are limited to the `file` protocol
([`FFmpegArguments`](../../../src/Transcode/Infrastructure/FFmpeg/FFmpegArguments.php)),
so FFmpeg opens no TLS connection there.

## Deployment

### Browser to Bånder

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| TLS between the browser and the deployment | Bånder terminates no TLS in production. The preset gateway and the standalone production nginx listen on port 80, and the web server runs without TLS. The operator's reverse proxy holds the certificate and chooses the groups. | Everything a session carries: passwords, TOTP codes, refresh tokens. A recording can be decrypted later when the handshake used a classical group. | Operator-controlled: the exposure closes when the operator's proxy offers `X25519MLKEM768`. The operator manual states the requirement and the command that checks it, under [TLS at the reverse proxy](../../part-1-operator-guide/maintenance/security.md#tls-at-the-reverse-proxy). | [`Renderer`](../../../packages/baander-deployment/src/Presets/Renderer.php) (`listen 80`), [`docker/prod/nginx.conf`](../../../docker/prod/nginx.conf), [`swoole.yaml`](../../../config/packages/swoole.yaml) (`ssl_enabled: false`) |
| Deployment tooling to the Docker daemon | TLS when the operator's Docker context uses it. The tooling passes that context's verification flag, authority, certificate and key, and fixes no TLS parameter. | Control of the Docker host | Operator-controlled | [`TargetResolver`](../../../packages/baander-containers/src/Docker/TargetResolver.php), [`Target`](../../../packages/baander-containers/src/Docker/Target.php) |
| Development gateway | TLS 1.2 and 1.3 from nginx, no cipher setting, with a certificate from `mkcert` or a self-signed RSA-2048 certificate. The standalone development nginx and the shared gateway set OpenSSL 3.5's default group list with `X25519MLKEM768` required and alone in the first tuple, so neither starts on a library without the hybrid group, and each picks it whenever a client offers it. The gateway sets the list at http level, so its default server and every routed server share it. The standalone development nginx ends each access-log line with the negotiated TLS version and group. The shared gateway's JSON lines carry them as `"tls"` and `"group"`. | A developer's own machine | Safe as it is: development only | [`gateway.conf.template`](../../../docker/dev/gateway.conf.template), [`nginx.conf.template`](../../../docker/dev/nginx.conf.template) (`ssl_ecdh_curve`, `log_format path`), [`NginxTemplateTest`](../../../tests/Integration/Docker/NginxTemplateTest.php), [`Gateway`](../../../packages/baander-dev-environment/src/Host/Gateway.php) (`KEY_EXCHANGE_GROUPS`, `baander_json`), [`DevelopmentHostTest`](../../../packages/baander-dev-environment/tests/DevelopmentHostTest.php), [`docker/nginx/Dockerfile`](../../../docker/nginx/Dockerfile), [`HostSetup`](../../../packages/baander-dev-environment/src/Host/HostSetup.php) |

Checked on 2026-12-02 with the standalone template served by nginx 1.31.10 and by
nginx 1.30.8, both built with OpenSSL 3.5.9: a line ends in `TLSv1.3 X25519MLKEM768`
for a client with default groups and in `TLSv1.3 X25519` for a client limited to
`X25519`. Checked on 2026-12-03 with the configuration `Gateway::render()` writes,
served by nginx 1.30.8: the same two clients are logged with
`"tls":"TLSv1.3","group":"X25519MLKEM768"` and `"tls":"TLSv1.3","group":"X25519"`.

Checked on 2026-12-15: the image that `docker/nginx/Dockerfile` pins runs nginx 1.31.11
with OpenSSL 3.5.10, and the shared gateway's image runs nginx 1.30.9 with the same
OpenSSL. The first, serving the standalone template with its group list, negotiated
`X25519MLKEM768` with an OpenSSL 3.5.10 client on its default groups and with one that
lists `X25519` first, and `X25519` with a client limited to `X25519`.
[`NginxTemplateTest`](../../../tests/Integration/Docker/NginxTemplateTest.php) repeats
those three handshakes and one over TLS 1.2 against the CI image's nginx, which was
1.26.3 with OpenSSL 3.5.10 in the run of 2026-12-15, and checks that the hybrid group
stays first and required. The configuration `Gateway::render()` writes, served by the
shared gateway's image, gave the same three results with and without SNI, and its log
lines carried `"group":"X25519MLKEM768"` and `"group":"X25519"` to match.
[`DevelopmentHostTest`](../../../packages/baander-dev-environment/tests/DevelopmentHostTest.php)
checks that the rendered configuration sets the list once, at http level, with the
hybrid group first and required.

### Hops without encryption

These hops carry no TLS by design, so they have no key exchange for a quantum computer
to break. Their protection is the container network, and they are listed so that the
absence is a recorded fact.

| Hop | What it carries | Where |
| --- | --- | --- |
| Gateway to the web server | Plain HTTP on the edge network | [`Renderer`](../../../packages/baander-deployment/src/Presets/Renderer.php) (`proxy_pass http://web`) |
| Web and workers to PgBouncer and PostgreSQL | Plain TCP with SCRAM-SHA-256 login; the connection URL has no `sslmode` and the pooler has no TLS setting | [`Pooler`](../../../packages/baander-deployment/src/Database/Pooler.php), [`pgbouncer.ini`](../../../docker/postgres/pooler/pgbouncer.ini) |
| Web and workers to Redis | Plain TCP with an ACL user and password in the preset. A `rediss://` address uses TLS and PHP's default certificate and host name checks | [`RedisCredentials`](../../../packages/baander-deployment/src/Presets/RedisCredentials.php), [`RedisClientFactory`](../../../src/Shared/Infrastructure/Redis/RedisClientFactory.php) |
| Web to the local log agent | Plain HTTP with a bearer token; any other node must be `https` | [`ConfiguredLogNodeClient`](../../../src/Shared/Infrastructure/LogViewer/Http/ConfiguredLogNodeClient.php) |

### Service logins

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| PostgreSQL role verifier | SCRAM-SHA-256: PBKDF2-HMAC-SHA-256 with 4096 iterations and a 16-byte salt, computed from the database password by a helper outside the server | The application's database roles, for the life of the deployment | Safe as it is | [`baander-pooler-credentials`](../../../docker/postgres/pooler/baander-pooler-credentials), [`pgbouncer.ini`](../../../docker/postgres/pooler/pgbouncer.ini) (`auth_type`) |
| Redis login | An ACL file with the user `baander` and the unsalted SHA-256 of `REDIS_PASSWORD`, which is Redis's own format | Cache, queues, rate limits and replay state | Safe as it is | [`RedisCredentials`](../../../packages/baander-deployment/src/Presets/RedisCredentials.php) |
| Bootstrap superuser password | 32 random bytes, new at each render | The PostgreSQL superuser until the credentials helper has run | Safe as it is | [`Renderer`](../../../packages/baander-deployment/src/Presets/Renderer.php) |

### Certificates

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| The deployment's public certificate | The operator's, from the operator's certificate authority; RSA or ECDSA in practice | The server's identity to browsers. A forgery needs a quantum computer at the time of the attack. | Blocked on certificate authorities | Not in the repository; see [Browser to Bånder](#browser-to-bånder) |
| Registry certificates | The operator issues the API certificate and, from two private authorities, the voter and client certificates. The code loads PEM files and names no key type. | The registry's listener and its mutual TLS, for each certificate's validity | Blocked on certificate authorities for the public API certificate. The private ones wait on the test named below. | [`server.cpp`](../../../relay/cpp/server.cpp), [`transport.cpp`](../../../relay/cpp/transport.cpp), [`rqlite-entrypoint.sh`](../../../relay/docker/rqlite-entrypoint.sh) |

No publicly trusted authority issues a post-quantum TLS certificate (as researched on
2026-12-02). The public rows reopen when one that browsers trust does, with ML-DSA
under RFC 9881 or in another form. The registry's private authorities are the
operator's own, so the wait there is for a test: the row reopens when ML-DSA
certificates are shown to work end to end between the registry's OpenSSL and rqlite's
Go TLS.

### Integrity digests

An unkeyed digest compares a file or a document with a value kept beside it, or names
content by what it holds. Bånder's PHP picks the algorithm for one by four questions,
asked in this order. The first question answered yes decides.

1. **Does something outside Bånder's PHP fix the algorithm?** A protocol or an
   outside format does: PKCE, DPoP and JWK thumbprints, OCI image digests, the
   checksum pins of downloaded build inputs ([`Dockerfile`](../../../Dockerfile),
   `sha256sum -c`), lock-file and patch digests, and the Redis ACL format. So does
   code in another language or a shell tool that writes or checks the same value,
   such as the website's `captures.json`, which the JavaScript capture script writes
   and [`FeaturePages`](../../../packages/baander-dev-website/src/Content/FeaturePages.php)
   checks, and a committed record whose inputs cannot be recomputed. The digest stays
   SHA-256, or whatever the protocol names.
2. **Is the input, or part of it, a secret or a token?** xxh3 has no preimage
   resistance, so its digest of a secret can give the secret away. Stored token
   digests, the refresh limiter subject
   ([`RateLimitListener`](../../../src/Auth/Infrastructure/Security/RateLimitListener.php)),
   the TVDB API key inside a cache key
   ([`TvdbAdapter`](../../../src/Metadata/Infrastructure/Api/Tvdb/TvdbAdapter.php)),
   the container recipe fingerprint over the worker environment
   ([`DeploymentContainerRecipe`](../../../src/Shared/Infrastructure/Worker/DeploymentContainerRecipe.php))
   and rendered configuration that embeds credentials stay SHA-256.
3. **Can an outside party shape the input, and would a collision let one item stand
   in for another or mix up two parties' data?** xxh3 has no collision resistance
   against a chosen input, so such a digest stays SHA-256. This includes digests
   checked against committed values for content fetched from outside, and the rate
   limiter's bucket name
   ([`RedisRateLimiterFactory`](../../../packages/baander-redis-rate-limiter/src/Limiter/RedisRateLimiterFactory.php)),
   whose key a client supplies: a colliding key would spend another client's limit.
   The question
   does not apply when the digest also binds a value that differs between the two
   items and that no outside party can know or choose, such as the source file's inode
   and change time or the item's server-assigned id. A value both items share does not
   count, even one the outside party cannot see, such as a library id: XXH3 sums the
   contributions of the 8-byte lanes within a 1,024-byte block, so two lane changes
   that cancel give a pair that collides whatever bytes of known length come before
   it. On 2026-12-12, two 1,024-byte inputs that differ in 2 bytes, built from the
   default secret in PHP's bundled `xxhash.h`, had equal `xxh3` and `xxh128` digests
   in PHP 8.5.13, also behind a shared random 37-byte prefix; their SHA-256 digests
   differed.
4. **Otherwise the digest uses xxh3**: change checks, fingerprints, cache keys,
   revisions, identities and generated names. A digest that names or keys an item
   among others uses xxh128, 32 hex characters. A digest compared only with the same
   item's earlier digest may use 64-bit xxh3, 16 hex characters. Validators, database
   checks, OpenAPI patterns and route requirements pin the exact length.

The fourth answer buys speed. On 2026-12-11, PHP 8.5.13 on a Ryzen 7 5800X3D with the
SHA extensions hashed 64 KiB in memory at 1.5 GB/s with SHA-256 and at 23.8 GB/s with
xxh3, and a 512 MiB file in 0.50 s against 0.14 s, one run each.
[`SourceFileDigest`](../../../src/Transcode/Infrastructure/Swoole/SourceFileDigest.php)
shows an xxh3 call.

Six cases sit on a boundary:

- **A record that mixes secret-bearing and plain inputs keeps SHA-256 for every
  entry.** A writer and a checker that split one record by a per-path rule would
  refuse every start and stop the moment they disagreed. This covers the
  generated-input map that
  [`ComposeRuntime`](../../../packages/baander-dev-environment/src/Runtime/ComposeRuntime.php)
  writes and
  [`ReleaseContract`](../../../packages/baander-dev-environment/src/State/ReleaseContract.php)
  checks, the prepared release inputs, which include `env.json`, the worker
  preparation map that
  [`Lifecycle`](../../../packages/baander-deployment/src/Workers/Lifecycle.php) writes
  and checks, and the deployment preset's `composeHash` in
  [`Preset`](../../../packages/baander-deployment/src/Preset.php). The rendered Compose
  file behind `composeHash` embeds credentials, so that digest falls under the second
  question, not the fourth.
- **The disc menu encode cache keeps SHA-256 under the third question.** One cache
  serves every library, and the key
  ([`DiscMenuPresentationEncoder`](../../../src/Transcode/Infrastructure/DiscMenu/DiscMenuPresentationEncoder.php))
  binds only the encode arguments, the FFmpeg binary's size and modification time, and
  the cell contents. Every copy of a commercial disc and every installation of one
  image share those, so a crafted disc backup could make one library's menu serve
  another library's disc. The timeline preview cache
  ([`VideoTimelinePreview`](../../../src/Transcode/Infrastructure/Preview/VideoTimelinePreview.php))
  and the subtitle asset cache
  ([`SubtitleAssetPreparation`](../../../src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php))
  also serve every library but use xxh3: their keys also bind the source file's inode
  and change time, and the subtitle key binds the server-assigned video id.
- **Managed artwork names keep SHA-256 under the third question.**
  [`ManagedVideoArtworkImporter`](../../../src/Media/Infrastructure/ManagedVideoArtworkImporter.php)
  names a stored image by the digest of its bytes within its library and reuses a
  stored image of that name for any video there without comparing bytes. Posters
  arrive with releases and from media managers, so outside parties write those bytes,
  and the library id, the only other input, is shared by every image in the library:
  an image crafted to collide with a known poster would replace that poster on another
  video. Subtitle track keys
  ([`VideoSubtitleInventory`](../../../src/Catalog/Infrastructure/VideoSubtitleInventory.php))
  also bind only the library id and a path, but they keep xxh128: a sidecar belongs to
  a video only when it sits in the video's directory under a name that begins with the
  video's, so whoever names a colliding sidecar also supplies the video it plays with.
- **The names of page pictures use SHA-256 under the third question.**
  [`IssuePages`](../../../src/Reading/Application/Service/IssuePages.php) names the
  pictures of a PDF by 16 hex characters of a SHA-256 over the library id and the file's
  xxh3. One cache serves every library, and whoever writes to one library can give a file
  the xxh3 of a file in another; the library id keeps their pictures apart. Two files with
  one xxh3 in the same library share their pictures, as the open item on the library file
  identity below describes.
- **Books use SHA-256 under the third question.**
  [`BookText`](../../../src/Books/Domain/Service/BookText.php) hashes the text of a book
  twice: once without spaces and pictures, which says that two files are one book, and once
  as it is, which says that the numbers of a stored place count in it. Whoever adds a file
  to a library could otherwise craft one that takes the place of another, together with the
  members' places and marks.
  [`ResolvedBookFile`](../../../src/Books/Application/Port/ResolvedBookFile.php) names the
  prepared files of a book by 16 hex characters of a SHA-256 over the library id, the
  file's xxh3 and the version of the rules, for the reason that holds for page pictures.
- **The digest of the audio of audiobooks and podcast episodes is MurmurHash3.** FFmpeg computes it over the packets
  that it copies out of the container
  ([`AudioDigestAdapter`](../../../src/Transcode/Infrastructure/Sound/AudioDigestAdapter.php)),
  and it offers no xxh3. The value recognizes a file of one library after its tags changed. Two
  files with one digest are taken for one that moved, but only when the first one is gone from its
  path, as with the xxh3 of the whole file.
- **Benchmark evidence keeps SHA-256.** The intro and outro benchmarks
  ([`scripts/intro/benchmark.php`](../../../scripts/intro/benchmark.php),
  [`scripts/outro/benchmark.php`](../../../scripts/outro/benchmark.php)) compare
  `manifestSha256` and `detectorSourceSha256` with committed records, some over private
  manifests that cannot be recomputed. Their `fileHash` checks, and the generators that
  write those values, cover downloaded media.
- **The packaged inventory and the build evidence keep SHA-256 under the third
  question.** `fileHash` in
  [`ApplicationInventory`](../../../packages/baander-images/src/Inventory/ApplicationInventory.php)
  and [`retain-build-evidence.php`](../../../scripts/retain-build-evidence.php) hash
  binaries built from downloaded sources, committed review digests pin the result
  across builds, and `fileHash` also serves a download pin check.

Everything else uses xxh3. In the server, values that name or key an item among others
use xxh128: intro and outro analysis windows, disc title bindings, video match review
cursors, person credit and identity keys, the TVDB cache key without its API key,
transcode storage names, presentation and encode identities,
timeline preview names, audio rendition keys, playback request identities and relay
keys, the CPU process pool's result names, subtitle track keys (`x` and 32 hex
characters), subtitle asset and segment names, the webhook `Idempotency-Key`, the OAuth
client key set cache key, the rate limiter's storage keys, log index digests, the log
agent's archive generations and replay fingerprints, worker readiness and supervisor
digests, and worker container names. Values compared only with the same item's earlier
digest use 64-bit xxh3: deployment profile fingerprints, operator manifest hashes, the
admission ledger's profile hash, the native execution submit fingerprint, outro
evidence, disc title source revisions, subtitle revisions and sidecar content digests,
the playlist revision, the live authorization fingerprint, the playback relay's
snapshot digest, the EQ device profile fingerprint, the log query fingerprint, the log
reader's file prefix check, and the rate limiter's state check.

The development and test tooling follows the same split. It uses xxh128 for the
development environment's release source identity, receipt and log names, the worker
lifecycle's operator receipt and log names, the CI database image tag, the image
build's source identity, preset configuration volume names, published website asset
names and block ids, and the qualification fixture's image manifest, dataset, metadata
query and container names. It uses 64-bit xxh3 for migration hashes and the database
checkpoint, the Docker proxy configuration label, Compose project receipts, the backend
test runner's artifact and runtime configuration digests, image profile fingerprints,
and the qualification fixture's wrapper, journal, run contract, capacity identity and
acceptance media digests.

Three uses are not security primitives. The WebSocket handshake answers with the SHA-1
that RFC 6455 fixes
([`WithWebSocketHandler`](../../../packages/swoole-bundle/src/Server/Configurator/WithWebSocketHandler.php),
and the qualification
[`EchoServer`](../../../packages/baander-dev-qualification/src/Fixtures/Http/EchoServer.php)),
an MD5 of a backtrace groups repeated watchdog reports
([`CoroutineWatchdog`](../../../packages/swoole-bundle/src/Coroutine/Watchdog/CoroutineWatchdog.php)),
and the key that restores a scrambled font of an EPUB book is the SHA-1 of the book's own
identifier, as EPUB's font obfuscation fixes it
([`Protection`](../../../src/Transcode/Infrastructure/Book/Reader/Protection.php)).
Whoever has the book has that key.

The library file identity is **Open**.
[`LibraryFileScan`](../../../src/Library/Application/Service/LibraryFileScan.php) names
every track and video with a 64-bit xxh3 of the file, a value unique across libraries, over bytes
that anyone who can write to a library controls. By the third question and the width
rule that value needs a stronger digest. It is also the identity key of every catalog
item, so changing it needs its own design for deduplication and rescans; no change is
decided, and the roadmap lists the follow-up as an open item.

Identifiers such as correlation IDs, boot IDs, request IDs and temporary names use
`random_bytes` or `randomUUID` and grant nothing.

A reverse search on 2026-12-02 listed every file outside tests that calls a hash, MAC,
random-value, OpenSSL, libsodium or WebCrypto function. In the server and the packages
it ships, each call in a file this page does not link was read and belongs to one of
the classes in this section. In the tooling packages, the scripts and the clients, the
unlinked files were classed by the function they call and were not read one by one. A
search that checks this section looks for `hash`, `hash_file` and `hash_init` calls
with `sha256`, `sha1`, `xxh3` and `xxh128` as well.

## The registry

The registry is the one service where Bånder terminates TLS itself. Its own
primitives are symmetric: SHA-256 and HMAC-SHA-256 through its statically linked
OpenSSL 3.5.9 ([`CMakeLists.txt`](../../../relay/CMakeLists.txt)).

### Registry API and database TLS

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| API listener | TLS 1.2 and 1.3. TLS 1.2 is limited to six ECDHE suites with AES-GCM or ChaCha20-Poly1305. The key-exchange groups are `*X25519MLKEM768/?*X25519:?secp256r1/?X448:?secp384r1:?secp521r1/?ffdhe2048:?ffdhe3072`: OpenSSL 3.5.9's default list with the hybrid group made mandatory, first and in a tuple of its own, so the listener chooses it whenever a client offers it, also behind `X25519`, and the registry does not start on a library without it. Every classical group of the default stays, so a client without the hybrid group still connects. No signature algorithm list or TLS 1.3 suite list is set. | The owner credential in every registration and heartbeat, which never rotates, and the enrollment capability. A recording of a handshake with a classical group can be decrypted later. | Safe as it is for a client that offers the hybrid group | [`transport.cpp`](../../../relay/cpp/transport.cpp) (`restrict_tls`), [`server.cpp`](../../../relay/cpp/server.cpp) |
| Database client | The same policy, with mutual TLS, an explicit authority, host name verification and SNI. The client offers the hybrid group first, with key shares for it and `X25519`. | The database password, SQL and credential digests in transit | Safe as it is: the voters negotiate the hybrid group (see [Registry node-to-node TLS](#registry-node-to-node-tls)) | [`transport.cpp`](../../../relay/cpp/transport.cpp) (`restrict_tls`, the `DatabasePool` constructor) |

### Registry node-to-node TLS

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Voter HTTP and Raft listeners | rqlite 10.5.1 built with Go 1.27.1. The startup wrapper passes certificates, authorities and verification flags, and no flag that names a TLS version, suite or group. | The replicated rows and the database accounts' credentials between voters | Safe as it is | [`rqlite.Dockerfile`](../../../relay/docker/rqlite.Dockerfile), [`rqlite-entrypoint.sh`](../../../relay/docker/rqlite-entrypoint.sh) |

Go's `crypto/tls` has enabled `X25519MLKEM768` by default since Go 1.24 whenever a
program sets no curve preferences (Go 1.24 release notes, read at `go.dev` on
2026-12-02). rqlite at the pinned commit sets none and has no setting for them (as
researched on 2026-12-02). The cluster contract asserts that a voter's HTTP and Raft
listeners negotiate `X25519MLKEM768` with the pinned OpenSSL tool as client
(`ClusterContract::verifyKeyExchange`), against the rqlite 10.5.1 release binary. The
voter image's own binary gave the same result in a one-off probe on 2026-12-02; no test
probes the image.

### Registry backups

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Snapshot encryption | age 1.3.2 to native post-quantum recipients only: `age1pq1` (ML-KEM-768 with X25519) and `age1tagpq1` (ML-KEM-768 with P-256, for hardware-held keys). Before every attempt the worker reads the recipients file and refuses the attempt on any other recipient, an unreadable file or a file without recipients, and age encrypts to the checked lines. The runbook creates the key with `age-keygen -pq`. | The database snapshot at a storage provider, with every credential digest, for as long as the bucket keeps it | Safe as it is | [`registry_backup.py`](../../../relay/backup/registry_backup.py), [`relay/backup/README.md`](../../../relay/backup/README.md), [`backup.Dockerfile`](../../../relay/docker/backup.Dockerfile) |
| Snapshot download | Debian trixie's curl, linked to Debian's OpenSSL 3.5 series, over HTTPS with a client certificate. The `debian:trixie-slim` base is pinned by digest, but the build installs the current curl and OpenSSL packages, so their patch versions depend on when the package layer was built. The image's [packaged inventory](../../../relay/README.md#packaged-dependency-inventory), `/usr/share/registry-inventory/inventory.json`, records the exact versions it carries. It offers `X25519MLKEM768` by default; the backup qualification requires a handshake with a server that accepts only that group. | The whole snapshot and the backup account's password in transit | Safe as it is | [`registry_backup.py`](../../../relay/backup/registry_backup.py), [`backup.Dockerfile`](../../../relay/docker/backup.Dockerfile) |
| Upload | rclone 1.71.2 built with Go 1.25.3, over HTTPS with certificate checking | Ciphertext that age already encrypted, so the snapshot's confidentiality does not rest on this hop | Safe as it is: the object is encrypted before it leaves. rclone sets no curve preferences (as researched on 2026-12-02), so Go's default groups apply. | [`registry_backup.py`](../../../relay/backup/registry_backup.py), [`backup.Dockerfile`](../../../relay/docker/backup.Dockerfile) |
| Ciphertext digest | SHA-256 of the encrypted object in the status file | Detection of a changed object; not an authenticator | Safe as it is | [`registry_backup.py`](../../../relay/backup/registry_backup.py) |

The backup image moved from Debian bookworm, whose curl 7.88.1 links OpenSSL 3.0 with
no ML-KEM, to trixie on 2026-12-02; the API and voter images followed on 2026-12-10. age
itself refuses a recipients file that mixes post-quantum and classical recipients but
encrypts to a file of classical recipients only, so the worker's check is what enforces
the rule (age 1.3.2, by command on 2026-12-02).

### Registry tokens and digests

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Owner credential digest | SHA-256 of a credential that must be 64 lowercase hexadecimal characters, which the protocol defines as 32 random bytes from the client | Ownership of every identity the credential holds, with no end: the protocol has no rotation | Safe as it is | [`core.cpp`](../../../relay/cpp/core.cpp) (`digest`, `hex_credential`), [`relay/README.md`](../../../relay/README.md) |
| Enrollment capability | HMAC-SHA-256 with its full tag over a versioned message that names the identity, the credential digest and the expiry; compared with `CRYPTO_memcmp` | The first claim of a public identity, at most 5 minutes | Safe as it is | [`core.cpp`](../../../relay/cpp/core.cpp) (`validate_enrollment`), [`issue_enrollment.py`](../../../relay/tools/issue_enrollment.py) |

### Registry enrollment key

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Enrollment key file | At least 256 bits by its encoding: text of only hexadecimal digits needs 64 of them, and any other text must be base64 or base64url, padded or not, that decodes to 32 bytes or more. One trailing line feed is left out of the measurement and stays key material, because the issuer signs with every byte of the file; the file holds at most 4096 bytes. The registry refuses to start below the floor. The issuer script still accepts any key file of 32 to 4096 bytes. | Every enrollment capability, until the operator replaces the key | Safe as it is | [`server.cpp`](../../../relay/cpp/server.cpp) (`enrollmentKeyFile`), [`core.cpp`](../../../relay/cpp/core.cpp) (`holds_256_bits`) |

### Registry database login

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Database password | HTTP Basic authentication inside the mutual TLS connection. The password must hold 256 bits by its encoding, by the rule the [registry enrollment key](#registry-enrollment-key) follows: text of only hexadecimal digits needs 64 of them, and any other text must be base64 or base64url, padded or not, that decodes to 32 bytes or more. Hexadecimal is tested first, because 44 hexadecimal digits also decode as base64 to 33 bytes. The registry measures the bytes it sends, which are the password file of at most 256 bytes without one line ending, and refuses to start below the floor. The rule bounds the alphabet and the length, not the randomness. | Query and execute authority on the voters, beside the client certificate the same listener requires, until the operator replaces it | Safe as it is | [`transport.cpp`](../../../relay/cpp/transport.cpp) (`authorization`), [`core.cpp`](../../../relay/cpp/core.cpp) (`holds_256_bits`), [`registry.example.json`](../../../relay/docker/registry.example.json) (`passwordFile`) |

## The clients

The clients sign and hash. They never encrypt or exchange keys of their own, so the
confidentiality of a password or token in transit rests on TLS alone.

### Web client

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| DPoP key | ECDSA on P-256 from WebCrypto. The private key is imported again as non-extractable and kept in IndexedDB as a `CryptoKey`. | The session's proofs, for the life of the token chain | Blocked on browser vendors; see [DPoP proofs](#dpop-proofs) | [`key-pair.ts`](../../../ui/shared/dpop/key-pair.ts), [`platform-web.ts`](../../../ui/shared/crypto/platform-web.ts) (the WebCrypto backend), [`auth-db.ts`](../../../ui/shared/crypto/auth-db.ts) |
| Proof signature | ES256 with the public key in the header; the `ath` claim and the key thumbprint are SHA-256 | One request | Blocked with the key | [`proof.ts`](../../../ui/shared/dpop/proof.ts) |
| Stored tokens | The access and refresh tokens sit beside the key as plain strings; the client encrypts nothing | The session, protected by the browser profile | Safe as it is: no primitive of the client's own | [`auth-db.ts`](../../../ui/shared/crypto/auth-db.ts) |
| Passkey registration | The client passes the server's algorithm list to `navigator.credentials.create` unchanged | Follows [Passkeys](#passkeys) | Blocked with the server row | [`use-passkey-registration.ts`](../../../ui/web/src/features/settings/hooks/use-passkey-registration.ts) |
| Passkey sign-in and confirmation | The client passes the server's options to `navigator.credentials.get` and posts the assertion | Follows [Passkeys](#passkeys) | Blocked with the server row | [`webauthn-utils.ts`](../../../ui/web/src/features/settings/utils/webauthn-utils.ts), [`use-passkey-login.ts`](../../../ui/web/src/features/auth/hooks/use-passkey-login.ts) |

### Native client

The Qt client and the [Android app](#android-app) sign with keys of their own. The
[client core](../development/client-core.md) builds the proofs and decides what is stored.
The app supplies the keys, the random bytes, Argon2id and the network. The rows here are the
Qt client's, except where a row names the core alone.

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| DPoP key | On Linux with a usable TPM 2.0, ECDSA on P-256 from a key that the chip creates and does not release. Otherwise Ed25519 through OpenSSL, kept as PKCS #8 in the macOS keychain, the Windows Credential Manager or a file with mode `0600`. | The proofs of one member's or the desktop's session, for the life of the token chain | Follows [DPoP proofs](#dpop-proofs) | [`tpm_key_store.cpp`](../../../ui/qt/src/core/tpm_key_store.cpp), [`ed25519_key.cpp`](../../../ui/qt/src/core/ed25519_key.cpp), [`key_storage.cpp`](../../../ui/qt/src/core/key_storage.cpp) |
| Wrapping of a new TPM key | The chip encrypts the private part under a P-256 storage key with AES-128 in CFB mode. The client loads the result back at once and lets the chip keep the key; its own file holds only the key's handle. | The DPoP key on its way out of the chip and back | Safe as it is: the wrapped key passes through the client's memory once and is not stored | [`tpm_key_store.cpp`](../../../ui/qt/src/core/tpm_key_store.cpp) (`eccTemplate`) |
| Proof signature | ES256 or EdDSA with the public key in the header; the `ath` claim is SHA-256 | One request | Follows [DPoP proofs](#dpop-proofs) | [`dpop_proof.cpp`](../../../packages/baander-client-core/src/auth/dpop_proof.cpp) |
| Stored tokens | The access and refresh tokens are plain JSON in files with mode `0600`, and a file with another owner or mode is refused. A file's name is the SHA-256 of the member's ID. | The session, protected by the user's account on the computer | Safe as it is: no primitive of the client's own | [`member_store.cpp`](../../../packages/baander-client-core/src/auth/member_store.cpp), [`secure_file.cpp`](../../../ui/qt/src/core/secure_file.cpp) |
| Member PIN on a shared device | Argon2id with 19 MiB, 2 iterations and 1 lane, a 16-byte random salt and a 32-byte hash. Five wrong attempts lock the PIN for 60 seconds. | The choice between the members signed in on one device, not a session | Exempt | [`pin_store.cpp`](../../../packages/baander-client-core/src/members/pin_store.cpp), [`pin_hasher.h`](../../../packages/baander-client-core/include/baander/client/platform/pin_hasher.h) |
| Download integrity | SHA-256 of the file, compared with the digest that the server names | A stored download | Safe as it is | [`transfers.cpp`](../../../packages/baander-client-core/src/downloads/transfers.cpp) |
| Transport | Qt Network carries the API, and the OpenSSL built into the FFmpeg libraries carries the media that libmpv opens. Both check the server's certificate and name against the system's roots. Neither sets a suite or a key-exchange group. | Passwords, tokens and signed media addresses in transit | Operator-controlled, as [Browser to Bånder](#browser-to-bånder) | [`mpv_player.cpp`](../../../ui/qt/src/playback/mpv_player.cpp), [`trusted_roots.cpp`](../../../ui/qt/src/playback/trusted_roots.cpp) |
| Server address | A typed address may be `http` or `https`; a discovered server may be `http` only on the local network | Passwords and tokens in transit | Operator-controlled, as [Browser to Bånder](#browser-to-bånder) | [`server_address.cpp`](../../../packages/baander-client-core/src/auth/server_address.cpp), [`server_announcements.cpp`](../../../packages/baander-client-core/src/live/server_announcements.cpp) |

### Android app

The app signs in one person on a phone or tablet and the members of a household on a TV. It is in
development and has no release yet.

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| DPoP key | ECDSA on P-256 from a key that Android's key storage creates and does not release. The app does not ask for StrongBox. There is no second store: on a device where a first key does not sign and verify, nobody can sign in. | The proofs of a member's or a person's session, for the life of the token chain | Follows [DPoP proofs](#dpop-proofs) | [`AndroidKeys.kt`](../../../ui/android/app/src/main/kotlin/app/baander/platform/AndroidKeys.kt) |
| Proof signature | ES256 with the public key in the header. The app turns Android's DER signature into the 64 bytes of r and s. | One request | Follows [DPoP proofs](#dpop-proofs) | [`P256.kt`](../../../ui/android/app/src/main/kotlin/app/baander/platform/P256.kt), [`dpop_proof.cpp`](../../../packages/baander-client-core/src/auth/dpop_proof.cpp) |
| Stored tokens | The access and refresh tokens are plain JSON in files of the app's private folder. Backups and the transfer to a new device leave the folder out. | The session, protected by Android's separation of the apps | Safe as it is: no primitive of the client's own | [`FileStorage.kt`](../../../ui/android/app/src/main/kotlin/app/baander/platform/FileStorage.kt), [`data_extraction_rules.xml`](../../../ui/android/app/src/main/res/xml/data_extraction_rules.xml) |
| Member PIN on a shared device | Argon2id with the parameters of the [native client](#native-client), from the reference implementation of its authors | The choice between the members signed in on one device, not a session | Exempt | [`Argon2.kt`](../../../packages/baander-client-core/kotlin/src/main/kotlin/app/baander/client/Argon2.kt), [`argon2id.cpp`](../../../packages/baander-client-core/kotlin/src/main/cpp/argon2id.cpp) |
| Transport | OkHttp on Android's TLS carries the API, the live connection and the media. It checks the server's certificate and name against the system's roots and the authorities that the owner of the device has installed. The app keeps OkHttp's default suites and sets no key-exchange group. | Passwords, tokens and signed media addresses in transit | Operator-controlled, as [Browser to Bånder](#browser-to-bånder) | [`HttpClient.kt`](../../../ui/android/app/src/main/kotlin/app/baander/platform/HttpClient.kt), [`network_security_config.xml`](../../../ui/android/app/src/main/res/xml/network_security_config.xml) |
| Server address | As in the Qt client. Android would refuse `http`, and the app allows it for every address. | Passwords and tokens in transit | Operator-controlled, as [Browser to Bånder](#browser-to-bånder) | [`network_security_config.xml`](../../../ui/android/app/src/main/res/xml/network_security_config.xml), [`server_address.cpp`](../../../packages/baander-client-core/src/auth/server_address.cpp) |

## Developer tooling

Tooling counts where a tool creates an artifact the server consumes or speaks the
production protocol.

### Signing-key fixtures

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Access-token keys for CI and qualification | The default mode's secret: 256 bits from `openssl rand -hex 32`, written where the application reads it. The test environment reads the committed secret `tests/Fixtures/Auth/access-token.secret`. A run with `OAUTH_ACCESS_TOKEN_SIGNING=rsa` gets an RSA-2048 pair from `app:oauth:generate-keys`. The CI image and the static check create no key. | Tokens inside one disposable test stack | Follows [Access tokens](#access-tokens) | [`Runtime`](../../../packages/baander-dev-ci/src/Backend/Runtime.php), [`RuntimeWorkflow`](../../../packages/baander-dev-qualification/src/Fixtures/Web/RuntimeWorkflow.php), [`ShutdownWorkflow`](../../../packages/baander-dev-qualification/src/Fixtures/Web/ShutdownWorkflow.php), [`OperatorProvisioning`](../../../packages/baander-dev-qualification/src/Fixtures/Worker/OperatorProvisioning.php), [`DatabaseDrill`](../../../packages/baander-dev-qualification/src/Acceptance/DatabaseDrill.php) |
| Key-pair checks | In the `rsa` mode, a SHA-256 sign-and-verify round trip over the pair a development instance holds; in the default mode, only that the secret path is a regular file when it exists | Nothing: a consistency check | Safe as it is | [`SetupCommand`](../../../src/Command/Dev/SetupCommand.php), [`InstanceBootstrap`](../../../packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php) (adoption) |
| Tokens the tests and drills make | HS256 under the secret, or RS256 under the private key, in the mode the server under test is configured with. The production-kernel integration tests follow `OAUTH_ACCESS_TOKEN_SIGNING`; the firewall and key rotation acceptance tests run in both modes. | Tokens inside one disposable test stack | Follows [Access tokens](#access-tokens) | [`AccessTokenTestKey`](../../../tests/Fixtures/Auth/AccessTokenTestKey.php), [`OAuthAccessTokenJwt`](../../../tests/Fixtures/Auth/OAuthAccessTokenJwt.php), [`ProductionOAuthKernel`](../../../tests/Fixtures/Auth/ProductionOAuthKernel.php) |

### Development secrets and certificates

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Instance secrets | 32 random bytes each for `APP_SECRET`, `STREAM_URL_HMAC_SECRET`, the database password and the Redis password, written as 64 hexadecimal characters; 32 random bytes in base64 for the TOTP key | A development instance, for its life | Safe as it is | [`InstanceBootstrap`](../../../packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php) |
| Instance VAPID key | EC P-256 from the `openssl` command | Follows [Web Push](#web-push) | Blocked with the server row | [`InstanceBootstrap`](../../../packages/baander-dev-environment/src/Runtime/InstanceBootstrap.php) |
| Test certificates | RSA-2048 keys, valid for one day: self-signed in the application's fixtures, and an authority with the leaves it signs in the registry's | Disposable TLS peers | Safe as it is: test only | [`ProxyQualification`](../../../packages/baander-dev-qualification/src/Fixtures/Http/ProxyQualification.php), [`Tls`](../../../relay/tests/Support/Tls.php) |

### Test clients

| Site | Primitive and parameters | Protects, and for how long | Verdict | Where |
| --- | --- | --- | --- | --- |
| Acceptance and outage-probe DPoP clients | ES256 on P-256, a second implementation of the client protocol | One test run's own session | Follows [DPoP proofs](#dpop-proofs) | [`MediaClient`](../../../packages/baander-dev-qualification/src/Fixtures/MediaClient.php), [`redis-outage.php`](../../../scripts/web-runtime/redis-outage.php) |
| Registry backup contract | Creates its age keys with `age-keygen -pq` and encrypts a second capture to a hardware-type `age1tagpq1` recipient | The contract's own backup | Follows [Registry backups](#registry-backups) | [`EncryptedBackupContract`](../../../relay/tests/Support/EncryptedBackupContract.php) |

No workflow or tooling package signs an image. CI's integrity checks are the digests
under [Integrity digests](#integrity-digests).

## Keeping the page true

1. A change that adds, removes or re-parameterizes a hash, cipher, signature or key
   exchange updates its row in the same commit, and a new site gets a row with a
   verdict.
2. A row marked "Being changed" is rewritten when its change lands. No row keeps that
   verdict without a target.
3. A blocked row names an event. When the event happens, the row reopens as ordinary
   work; until then the verdict stands.
4. A file reference is a link, so the website build fails when a cited file moves.
   The build does not notice a changed constant or setting; that check belongs to the
   review of the change.
