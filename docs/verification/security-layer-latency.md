# Security layer latency, measured 2026-12-03

The owner asked whether Baander is safe against automated attacks and whether its security
can be made fast. This record measures what each security layer adds to an API request and to
a stream request on master `2aa4f9067`, in both access token modes, HMAC (HS256) and RSA
(RS256). The layers are the access token check, DPoP, the revocation lookup, the rate
limiters and the stream URL signature. No product code changed. The harness ran outside
the repository and was not kept, so this record keeps the numbers in full.

In short, the signature checks cost almost nothing in either mode. An authenticated API
request spends about 2.6 ms of its 4.3 ms median in security work, and about 1.9 ms of that
is seven sequential PostgreSQL reads. Every check can stay, and those reads can be merged.

## Conditions

| Item | Value |
| --- | --- |
| Image | `baander-ci-pq-u6:local`: PHP 8.5.13 ZTS, OpenSSL 3.5.9, Swoole 6.2.4. The image's own checkout is older than master, so the worktree's checkout was copied in and its autoloader optimized (`composer dump-autoload --optimize`, development packages kept). |
| PHP settings | As in the release image: `php.ini-production`, Xdebug not loaded, `zend.assertions=-1`, the image's opcache settings (JIT off), `memory_limit=512M`. |
| Server | `app:serve` with `APP_ENV=prod` and `APP_DEBUG=0`; 4 HTTP workers, 2 reactors, `dispatch_mode` 2. The environment and secrets follow the web runtime drill (`RuntimeWorkflow::startApp`, `FixtureSecrets`), and mail goes to `null://`. |
| Services | Disposable PostgreSQL (`baander-database:build-044c703b53b0`) and Redis (the drills' pinned `redis/redis-stack-server` image) on an internal Docker network. |
| Data | 200,000 seeded `oauth_access_tokens` rows (a tenth revoked, a third expired) plus the sign-ins, after `ANALYZE`. The revocation read is an index scan on `uniq_oauth_access_tokens_token_id` with 0.022 ms execution. 8 users, all admins with library access, and one generated 5-second FLAC track of 69,949 bytes. |
| Host | 16 cores, shared with another session. Load averages of 3.4 to 7.2 during the runs; each table names its own. |
| Client | Runs inside the app container on one keep-alive connection, one request at a time, discarding 30 warm-up cycles. Each DPoP proof (ES256, fresh `jti`) is made before its request's clock starts. Every answer's status was checked: 200 for `/live` and `/api/auth/me`, 206 for streams. |

The whole harness ran twice, each time in a newly built environment. The tables give the
second run (load 3.7 to 6.3). The first run timed requests to the last byte only; those
medians agree with the second run's within 4 %. Its component medians agree within 20 % for
the computation rows, while the database and Redis rows differ by up to 40 % with load.

## Whole requests

Each mode ran four rounds, alternating HMAC and RSA. A round is 400 cycles of the four
requests interleaved, so each cell has 1,600 samples, in microseconds. The stream requests
are reported to the first byte: their last byte waits on a TCP delay that has nothing to do
with security (see below).

| Request | HMAC median | HMAC p95 | RSA median | RSA p95 |
| --- | ---: | ---: | ---: | ---: |
| `GET /live` (public floor, outside the `/api` firewall), to last byte | 1,008 | 1,452 | 1,018 | 1,549 |
| `GET /api/auth/me`, DPoP-bound token and proof, to last byte | 4,286 | 5,504 | 4,500 | 6,225 |
| `GET /api/stream/original/track` with `sig`/`exp`/`owner`, `Range: bytes=0-1`, to first byte | 3,673 | 4,534 | 3,682 | 4,672 |
| The same stream with a DPoP-bound token instead of a signature, to first byte | 6,621 | 8,415 | 6,812 | 10,013 |

RSA costs about 200 µs more per authenticated request. The RSA minus HMAC difference of
`/api/auth/me` medians was 218, 150, 105 and 385 µs in the four rounds of this run, and 200,
204, 859 and 126 µs in the first run. The 859 µs is the first run's third round, whose load
peaked. RSA round 2 of this run had a p95 of 15 ms on every request kind, `/live` included,
which points to host load. That round raises the pooled RSA p95 and p99.

## Round trips per request

A PostgreSQL statement log (`log_min_duration_statement=0`) and Redis `MONITOR` were
captured during one request of each kind, after warm-up. The counts were the same in both
modes and in both runs:

| Request | PostgreSQL statements | Redis round trips |
| --- | --- | --- |
| `/live` | 0 | 0 |
| `/api/auth/me` | 8. The revocation lookup loads the token row and, with it, its user and client (3). Then come `currentIssuance` (1), the token metadata for the fingerprint binding (1), `isFirstPartyClient` (1), the user by public id (1) and the `diagnostics.spans_enabled` setting (1). | 6. The rate limiter makes 2 `EVAL`s, each sending its whole script, and the DPoP jti check makes 1 `SET NX EX`. The pool sends a `PING` before each of these 3. |
| Signed stream | 7, all for the media access check and the track lookup | 0 |
| DPoP stream | 15: the 8 of `/api/auth/me` plus the 7 of the signed stream | 2 (`PING`, `SET NX EX`); the route is exempt from the API limiter |

## Components

Each row times the product class doing its own work: `AccessTokenSigningKey`,
`DpopAwareBearerTokenValidator`, `DpopProofValidator`, the Doctrine repositories,
`RedisClientFactory`, `RedisRateLimiterFactory` over `RedisRateLimiterStoreFactory`, and
`HmacStreamAuthAdapter`. Where a stand-in replaces a dependency, the row says so. Each row
has 5,000 iterations after 500 warm-up iterations. Figures are microseconds; the load was
4.26 to 5.46 during the HMAC set and 5.46 to 5.30 during the RSA set.

| Component | HMAC median | HMAC p95 | RSA median | RSA p95 |
| --- | ---: | ---: | ---: | ---: |
| Access token parse alone | 11 | 11 | 13 | 13 |
| Access token parse and signature (`verified`) | 13 | 14 | 144 | 161 |
| The validator call, with the revocation lookup stubbed out | 20 | 24 | 161 | 191 |
| The validator call with the real revocation lookup | 832 | 973 | 1,018 | 1,190 |
| RSA verify with the PEM parsed per call, as the signer does | | | 65 | 90 |
| RSA verify with the key parsed once | | | 22 | 23 |
| PSR-7 conversion of the request in `OAuth2Authenticator` | 15 | 26 | 16 | 17 |
| Revocation lookup `isAccessTokenRevoked` (ORM, 3 statements) | 794 | 934 | 783 | 896 |
| The same predicate as one DBAL row read | 135 | 152 | 116 | 147 |
| `currentIssuance` | 213 | 268 | 204 | 273 |
| Token metadata `findByTokenId` on a signed-in token, which has a row | 456 | 578 | 453 | 562 |
| Token metadata `findByTokenId` on a seeded token, which has none | 329 | 435 | 317 | 408 |
| `isFirstPartyClient` | 140 | 192 | 132 | 150 |
| User `findByPublicId` | 294 | 354 | 251 | 315 |
| `SELECT 1` round trip | 57 | 86 | 63 | 72 |
| DPoP ES256 proof, with the replay store stubbed out | 263 | 345 | 241 | 269 |
| DPoP ES256 proof with the Redis replay store | 362 | 471 | 366 | 470 |
| ES256 signature alone (`JwkPublicKeyConverter::verify`) | 241 | 304 | 200 | 243 |
| ES256 `openssl_verify` with the PEM parsed per call | 152 | 199 | 128 | 142 |
| ES256 `openssl_verify` with the key parsed once | 76 | 100 | 70 | 76 |
| DPoP EdDSA proof, with the replay store stubbed out | 89 | 129 | 77 | 87 |
| JWK thumbprint (computed twice per proof) | 1 | 2 | 1 | 2 |
| jti `isReplay` through the pool (`PING` and `SET NX EX`) | 86 | 138 | 61 | 104 |
| Redis `PING` on a held connection | 25 | 31 | 24 | 38 |
| `authenticated_api` consume (sliding window; 0 of 5,000 refused) | 278 | 352 | 299 | 381 |
| `anonymous_api` consume (not on these requests) | 281 | 351 | 297 | 380 |
| Stream URL signature check | 1.3 | 1.4 | 1.3 | 2.4 |

## What each layer costs per request

The layer rows below add up component medians. The two measured rows come from the
whole-request table.

| Layer | `/api/auth/me` HMAC | `/api/auth/me` RSA | DPoP stream | Signed stream |
| --- | ---: | ---: | ---: | ---: |
| Token signature, parse, claim checks, PSR-7 conversion | ~35 µs | ~175 µs | as `/api/auth/me` | 0 |
| Revocation lookup | ~790 µs | ~790 µs | ~790 µs | 0 |
| Other token-bound reads: issuance epoch, fingerprint binding, first-party client | ~800 µs | ~790 µs | ~800 µs | 0 |
| User load, which any authentication needs | ~290 µs | ~250 µs | ~270 µs | 0 |
| DPoP: ES256 proof, jti in Redis, second token parse | ~375 µs | ~375 µs | ~375 µs | 0 |
| API rate limit (`authenticated_api`) | ~280 µs | ~300 µs | 0 (route exempt) | 0 (route exempt) |
| Stream URL signature | 0 | 0 | 0 | ~1 µs |
| **Sum of the security layers** | **~2.6 ms** | **~2.7 ms** | **~2.3 ms** (HMAC) | **~0** |
| Measured: `/api/auth/me` minus `/live` | 3.3 ms | 3.5 ms | | |
| Measured: DPoP stream minus signed stream, to first byte | | | 2.9 ms (HMAC), 3.1 ms (RSA) | |

The measured differences exceed the sums by 0.6 to 0.8 ms. That remainder is work the
components do not time: the firewall's own machinery, the security token, the settings read
and the per-request INFO log lines. For `/api/auth/me` it also includes the controller.

A wall-clock sampling profile confirms the ranking. It ran reli-prof 0.12 inside the first
run's disposable app container against its four HTTP workers, 10 s per request kind. The
database and Redis waits show inside the calling frames. These are the shares of the samples
inside `HttpKernel::handle` for `/api/auth/me`:

| Frame | HMAC | RSA |
| --- | ---: | ---: |
| `OAuth2Authenticator::authenticate`, all of it | 55.4 % | 56.9 % |
| of which `isAccessTokenRevoked` | 24.2 % | 23.3 % |
| of which token metadata (fingerprint binding) | 15.7 % | 14.4 % |
| of which `currentIssuance` | 7.8 % | 7.3 % |
| of which `isFirstPartyClient` | 5.2 % | 4.7 % |
| of which `AccessTokenSigningKey::verified` | 0.7 % | 5.6 % |
| User load | 8.0 % | 7.2 % |
| DPoP binding listener | 12.9 % | 13.0 % |
| API rate limiter | 11.0 % | 10.6 % |
| Redis checkout `PING`s, inside the DPoP and rate limiter rows | 4.6 % | 4.6 % |

In the signed stream's profile the signature check holds 0.1 % of the samples and the
controller 86.6 %. The profile counts only the time inside the kernel, so its shares run
higher than the components' share of the whole request.

## Found while measuring: a 2-byte range answer waits 40 ms on a reused connection

The swoole-bundle settings leave `open_tcp_nodelay` unset, and the server reports it as
`false`. Over one reused connection, a signed `Range: bytes=0-1` answer reached curl's first
byte after 3.7 ms and its last byte after 44.0 ms (median of 60). A 64 KiB range and the
whole 69,949-byte file finished in 3.6 and 3.5 ms. A new connection per 2-byte request took
4.4 ms. In a disposable copy of `config/packages/swoole.yaml` with
`open_tcp_nodelay: true`, the 2-byte answer finished in 3.6 ms and the other two were
unchanged. The repository was not changed.

The likely mechanism is Nagle's algorithm: the server holds the small body behind the
headers until the client's delayed ACK arrives. Safari opens playback with `bytes=0-1`, so each Safari playback start
probably pays the 40 ms. The release nginx configuration keeps upstream connections alive
(`keepalive 64`, `proxy_http_version 1.1`), so the proxy hop reuses connections the same way.
The delay was measured only with curl over loopback, not through nginx.

Measured again on 2026-12-24, with `open_tcp_nodelay` on, from the host through the
nginx of a development preview over TLS, on one reused connection. The 2-byte answer's
first and last byte both arrived after 13.0 ms with HTTP/1.1, and after 14.9 and 15.0 ms
with HTTP/2 (medians of 60). A request straight to the web server gave 14.4 ms for both.
The wait is gone. The preview runs in debug mode on a busy host, so only the difference
between the first and the last byte compares with the figures above.

## Recommendations, by latency saved, keeping every check

1. **Read the token's state in one query.** The authenticator makes seven sequential reads
   of rows keyed by the same `jti` and user, about 1.9 ms per request. The revocation lookup
   alone makes three, because the ORM's `findOneBy` also loads the token's user and client.
   One indexed read can return everything those checks use: revoked, expiry, credential
   epoch and grant, the fingerprint, the first-party flag, and the user's disabled and
   verified state. Every check would then run as today against one row. This would save an
   estimated 1.5 ms per authenticated request, a third of `/api/auth/me`; the estimate is
   from the components, not measured. The smallest first step is a scalar read in
   `isAccessTokenRevoked`. In the component bench that took 794 µs down to 135 µs, so it
   would save about 0.65 ms with nothing else changed.
2. **Trim the Redis work around the rate limiter and the jti check.** Three of the API
   request's six Redis round trips are `PING`s. `RedisClientFactory` has sent one before
   every borrow of an idle connection since the initial commit; its docblock gives pool
   health as the reason, and `docs/solutions/` has no entry on it. Each limiter consume also
   makes two `EVAL`s that send the whole script, and it builds Symfony's limiter from
   configuration again, which comes to about 290 µs against 25 µs for one round trip. Two
   changes could save an estimated 100 to 200 µs per request: check a connection only after
   it has been idle for more than about a second, and evaluate the limiter in one script
   instead of a read and a commit. Without the `PING`, a connection that died during a
   Redis restart is found by its first failing command, which answers 503, unless the pool
   reconnects and retries. The Redis restart case of the web runtime drill has to keep
   passing. `EVALSHA` is not an option: the preset's Redis ACL grants `EVAL` but not
   `EVALSHA` (threat model, "A Redis writer").
3. **Keep parsed keys.** In RSA mode the signer parses the public key's PEM on every
   request. `verified` takes 144 µs, while `openssl_verify` with the key parsed once takes
   22 µs, so keeping the parsed key in the signing key object saves about 120 µs. For DPoP,
   `JwkPublicKeyConverter::verify` takes 200 to 241 µs for ES256, and `openssl_verify` with
   a parsed key takes 70 to 76 µs. A small per-worker cache of parsed proof keys, keyed by
   thumbprint, would save an estimated 100 µs. The signature is still checked on every
   proof. Separately, having the first-party clients make Ed25519 proofs would cut the proof
   from 241 to 263 µs down to 77 to 89 µs. Both algorithms are already accepted, so that is
   a client change.

Fixing the 2-byte range delay (`open_tcp_nodelay: true`) sits outside the security layers,
but it saves about 40 ms on each such answer on a reused connection, which is more than all
three items above combined.

Built since the measurement, on 2026-12-14: the web server sets `open_tcp_nodelay`; in RSA
mode `ParsedKeyRs256Signer` keeps the parsed public key, the RSA half of the third item; and
`isAccessTokenRevoked` reads the token's state as one scalar `COUNT`, the first step of the
first item. The savings are in the whole-request times measured on 2026-12-24, below.

Built on 2026-12-24: the rest of the first item, except the user. `standingOf` reads in one
statement what four took: whether the token is live, its issuance, its fingerprint and its
client's first-party flag. The user is still loaded as an aggregate, because the rules for a
disabled account and an expired guest belong to it. Timed in one process against the four
reads it replaces, over 3,000 interleaved rounds and 100,000 token rows, the one read had a
median of 541 µs and a p95 of 680 µs, and the four together 1,311 and 1,603 µs. That run was
in the CI image with Xdebug loaded and at a load average near 20, so its figures compare only
with each other, not with the tables above.

Built on the same day, the cheap half of the second item and the rest of the third:

- `RedisClientFactory` sends no `PING` to a connection whose last use ended without an error
  less than a second ago. Against a disposable Redis, a borrow with one `GET` took 48 µs
  without the `PING` and 98 µs with it, or 65 and 119 µs in a coroutine. When the server
  closed every client's connection between two uses, the next command succeeded both times:
  phpredis connects and signs in again by itself, so the 503 expected above did not occur.
- `ParsedKeyEs256Signer` keeps the parsed keys of ES256 proofs. The median of
  `JwkPublicKeyConverter::verify` went from 306 to 105 µs.

Both were measured in the worker image without Xdebug, at a load average near 20.
Evaluating the limiter in one script is not built: the script would have to repeat Symfony's
three window policies in Lua to save one round trip.

Small costs not worth a change on their own: `DpopBindingListener` parses the access token
a second time (11 µs), each proof's JWK thumbprint is computed twice (1 µs each), and the
stream URL signature check takes 1.3 µs.

## Whole requests measured again on 2026-12-24

The same four requests were timed in HMAC mode with everything above built, on `ffb1bb3df`,
again in four rounds of 400 interleaved cycles on one keep-alive connection, with 200,000
seeded token rows, eight signed-in users and `app:serve` with `APP_ENV=prod`. Four
conditions differ from those of 2026-12-03: the CI and database images are the current ones
(PHP 8.5.14 ZTS without Xdebug, Swoole 6.2.4), the users are not admins, the track is a
one-minute WAV, and the host was quiet. Its load average over one minute was 1.1 to 1.5
during the runs, against 3.7 to 6.3 then. The medians and p95 values are from the second of
two runs, in microseconds; the medians of the first agree with them within 1 %.

| Request | 2026-12-03 median | p95 | 2026-12-24 median | p95 |
| --- | ---: | ---: | ---: | ---: |
| `GET /live`, to last byte | 1,008 | 1,452 | 843 | 908 |
| `GET /api/auth/me`, DPoP-bound token and proof, to last byte | 4,286 | 5,504 | 2,434 | 2,614 |
| `GET /api/stream/original/track`, signed, to first byte | 3,673 | 4,534 | 3,600 | 3,909 |
| The same stream with a DPoP-bound token, to first byte | 6,621 | 8,415 | 4,988 | 5,402 |

The two differences that measure security work fell by about half. `/api/auth/me` minus
`/live` went from 3.3 to 1.6 ms, and the DPoP stream minus the signed stream from 2.9 to
1.4 ms. The quieter host accounts for part of that, and how much was not separated: `/live`
does no security work and became 16 % faster, while the signed stream became 2 % faster.
RSA mode and the components were not timed again.

## Options that would weaken a check

The owner decided on 2026-12-16 to pursue none of them. Each trades a protection named
in the
[application threat model](../../docs-book/part-2-developer-guide/architecture/application-threat-model.md)
for latency.

- **Caching the revocation verdict** per worker for a few seconds would save most of the
  lookup's 0.8 ms. A logged-out, revoked or disabled account's token would keep working for
  that window. Today logout, revocation and disabling take effect on the next request; this
  weakens "Access-token or DPoP replay" and "Sign-in racing an account disable".
- **Skipping the DPoP `jti` replay check on safe methods** would save about 60 to 85 µs. A
  captured proof could then be replayed within its 60-second window ("Access-token or DPoP
  replay").
- **Exempting more routes from `authenticated_api`** would save about 290 µs per request on
  those routes, and they would lose the per-user request budget.
- **RSA and HMAC.** HMAC is already the default. RSA adds about 200 µs per authenticated
  request and exists so that third parties can verify tokens; choosing between them changes
  no check.

## Not measured

- Throughput and latency under concurrent load; every request here ran alone on one
  connection.
- The TLS reverse proxy hop.
- The release image itself; this used the CI image with production PHP settings and the
  development Composer packages present.
- Sign-in, refresh and token issuance: Argon2id, and the live-query capture triggers on
  `oauth_access_tokens` inserts. With the triggers active, a bulk seed of 200,000 rows ran
  for over four minutes before it was stopped, so the seed skips triggers.
- HLS segment and manifest requests. They pass the same signature check, which the component
  bench timed, but were not timed as whole requests.
- An EdDSA proof inside a whole request; the clients used ES256.
- PostgreSQL or Redis on another host, where each of the 7 to 8 sequential round trips costs
  more than on one Docker bridge.
- The RSA profile of the signed stream; its stack conversion failed.

## Method kept

The harness is not in the repository. Repeating the measurement means starting a
production kernel as the web runtime drill does, under the conditions above, timing the
four requests interleaved on one keep-alive connection, and timing each component in a
loop in the same image.
