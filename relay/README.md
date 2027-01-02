# Baander registry

Operators can start with the book's [Registry chapter](../docs-book/part-1-operator-guide/administration/registry.md)
for component roles, readiness, maintenance and recovery. This page retains the
service contract, deployment inventory and qualification evidence.

The registry is a C++26 service backed exclusively by rqlite's HTTP API. Its
container deployment path replaces the obsolete PHP service. Existing SQLite
data and legacy volumes are left untouched; they are never opened or migrated.

The local implementation includes validation, parameterized rqlite requests, a
bounded asynchronous mTLS connection pool, and a TLS HTTP server. Regional
infrastructure and deployment remain separate acceptance gates. The opt-in
[encrypted backup worker](backup/README.md) stores historical snapshots in
S3-compatible storage; real-destination recovery qualification remains open.

The [registry threat model](../docs-book/part-2-developer-guide/architecture/registry-threat-model.md)
describes credential ownership, replay limits, parser and transport boundaries, and
the distinction between local contract evidence and deployment qualification.

## Contract

Registration retains the `publicId`, `url`, `name`, `version`, and `apiKey` fields.
No new request identity field is required. `publicId` is 1–128 ASCII letters,
digits, underscores or hyphens; `name` is 1–128 Unicode code points, `url` at most
2048 bytes, and `version` at most 64 bytes (default `0.0.0` when omitted). The URL must be an
absolute HTTPS URL with a hostname and without user information or a fragment.
Credentials must encode 32 client-generated random bytes as 64 lowercase hex
characters. Validation cannot prove the client's randomness: clients must use a
cryptographic random generator. Only the SHA-256 digest produced by OpenSSL is
persisted, and neither the credential nor digest appears in public responses.
The first claim of a public identity additionally requires an operator-issued
`X-Baander-Enrollment` capability. It is bound to that identity and credential
digest and expires within five minutes. A matching owner can send later heartbeats
without the capability. Registration JSON fields remain unchanged.

The initial schema has `schema_migrations` (version and SHA-256 checksum) and
`registries` tables. The schema-result validator requires the supported version
and matching checksum before the server becomes ready. A transaction claims the public identity
exclusively, updates only a registration owned by the submitted credential, and
selects its committed revision before responding. A credential may own several
public identities. Identity reservations remain after the server goes offline.
Every successful heartbeat, including a retry, advances the revision; `updated_ms`
and `last_seen_ms` never move backwards. Retries with the same credential never
duplicate a public identity or change its owner. The
protocol has no client sequence number, so it does not order concurrent stale
metadata updates or deduplicate heartbeat revisions. That needs a separately
specified future protocol, not an undocumented required request field.

Lookup explicitly uses `level=linearizable`. Registration uses the transactional
unified endpoint with the same consistency parameter, never queued writes. Every
HTTP status, result count, statement error and selected-column type is checked.
Quorum failures and malformed results produce 503, not a stale result or 404.
The HTTP layer adds `Retry-After: 1` to 503 and 429 responses. A confirmed
empty or offline lookup produces 404 without disclosing a stale URL. A wrong-owner
registration or first claim without valid enrollment produces 403. Lookup considers
a server offline after ten minutes.
Public response envelopes remain `data`, with registration status and lookup
metadata; revision, update and heartbeat milliseconds make the new lifecycle explicit.

## Local checks

The qualification drivers require PHP 8.5 or newer with Swoole, OpenSSL and
sockets. They refuse to start while an Xdebug mode is active, because a PHP process
that has run Swoole coroutines then segfaults in Xdebug as it exits; in an image
that loads Xdebug, set `XDEBUG_MODE=off`. Restore contracts also require PDO
SQLite; full static analysis requires ext-yaml. The `--pins-notices-only` check does not run the YAML-based analysis.
Install the standalone workflow and registry autoloaders from the repository root
before running the commands below:

```sh
composer --working-dir=scripts install --no-dev
composer --working-dir=relay install --no-dev
```

These installs do not load the application kernel or require application services.
Tests of the enrollment issuer and the backup worker still need their Python
subject runtime. `REGISTRY_SUBJECT_PYTHON` selects the enrollment subject's Python
executable; it defaults to `python3`. The qualification drivers themselves run in PHP.

The CI entrypoint builds pinned dependencies in a disposable directory. Both
`release` and `sanitize` require `REGISTRY_FULL_DISK_ROOT` to name a dedicated,
initially empty tmpfs mount of at most 128 MiB. Missing or unsafe storage fails the
recipe before qualification; the full-disk contract cannot be skipped. CI mounts
`/run/baander-registry-full-disk` with
`rw,noexec,nosuid,nodev,size=128m,mode=0700` and sets the variable to that path.

Run these modes in a disposable Linux amd64 container using the native CI runner
image available to your environment. Set `RUNNER_IMAGE` to that existing image's
reference; the CI job uses its configured registry and owner with
`baander-runner` at the commit tag the workflows name. The example installs the same
additional native tools as CI and runs the release recipe:

```sh
docker run --rm --init --platform linux/amd64 --user 0 \
  --mount "type=bind,src=$PWD,dst=/workspace,readonly" \
  --workdir /workspace \
  --tmpfs /run/baander-registry-full-disk:rw,noexec,nosuid,nodev,size=128m,mode=0700 \
  --env REGISTRY_FULL_DISK_ROOT=/run/baander-registry-full-disk \
  "${RUNNER_IMAGE:?Set RUNNER_IMAGE to the native CI runner image}" \
  bash -c 'apt-get update && apt-get install -y --no-install-recommends ninja-build openssl && php scripts/test.php run registry "$1"' bash release
```

Repeat with the final `release` argument changed to `sanitize`. Each container gets
a new empty mount; run only one storage contract per mount at a time. Keep `/tmp`,
logs, evidence, binaries and build outputs on a different filesystem from the
bounded mount. Do not mount the bounded filesystem at `/tmp`, and do not attach
existing registry data or operator volumes to these containers. The contract fills
the filesystem with real writes and owns only its disposable child directory.

Inside an equivalently provisioned runner, the entrypoints are:

```sh
REGISTRY_FULL_DISK_ROOT=/run/baander-registry-full-disk php scripts/test.php run registry release
REGISTRY_FULL_DISK_ROOT=/run/baander-registry-full-disk php scripts/test.php run registry sanitize
php scripts/test.php run registry thread
php scripts/test.php run registry fuzz
```

The `thread` and `fuzz` recipes do not require the bounded mount or run the full-disk
contract.

The entrypoint compiles OpenSSL 3.5.9 into an isolated prefix and checks its source archive
against the official release SHA-256
`603f5602e2eef00d77fbd429d34dcd5822bb301757a1bc9cdb24c670f1eb859a`.
The `release` mode builds the configuration that ships: `Release` without
sanitizers, with stack protection (`-fstack-protector-strong`), stack-clash
protection, control-flow protection (`-fcf-protection=full`),
`_FORTIFY_SOURCE=3`, `_GLIBCXX_ASSERTIONS` and full RELRO (`-z relro -z now`).
`relay/CMakeLists.txt` sets these flags, so the release contracts test the binary
the image ships, and the image build refuses a link command that lacks one of
them. The `-O0` and sanitizer builds omit them: `_FORTIFY_SOURCE` needs
optimization, and sanitizers replace these checks. GCC 16 reports a false
`-Warray-bounds` in Asio's resolver under `_FORTIFY_SOURCE=3`, so on GCC 16 and
later the build keeps that one diagnostic a warning; `-Werror` still covers every
other warning.
The `sanitize` mode instruments first-party targets with ASan/LSan and UBSan.
The separate `thread` mode uses Clang, `RelWithDebInfo` and ThreadSanitizer with
`TSAN_OPTIONS=halt_on_error=1:exitcode=66`. CI installs `clang-19` and its matching
`libclang-rt-19-dev` runtime. It runs the units, SQL, TLS transport,
HTTP, three-voter and local binary restore contracts, including a positive control
that must report an actual data race and exit 66. The probe repeats volatile writes
so its conflicting accesses are retained and a tiny race window does not make
detection intermittent.
Runtime initialization failures do not pass that control. Neither mode establishes complete third-party instrumentation.
The `fuzz` mode uses Clang libFuzzer with ASan/UBSan to exercise bounded JSON
parsing and registration validation against committed seeds and mutations. It
runs the native contracts first and checks that a known use-after-free is detected.
It does not fuzz the HTTP protocol or instrument external rqlite binaries.

For a manual TSan build, add `-DREGISTRY_THREAD_SANITIZER=ON`,
`-DCMAKE_CXX_COMPILER=clang++` and `-DCMAKE_BUILD_TYPE=RelWithDebInfo` to CMake. This
option is mutually exclusive with `REGISTRY_SANITIZERS`. A runner must allow the TSan
runtime to reserve its address space; failures fail qualification and must be resolved
in the runner environment without suppressions. The pool and its queue of waiting
requests are confined to one event-loop thread. The concurrent transport fixture uses
producer threads to post work to that loop; it does not qualify calls directly from
multiple threads or multiple concurrent event-loop runners. The manual commands below
also work with an appropriately pinned environment. Dependencies are fetched from
versioned archives and verified with SHA-256 in CMake. OpenSSL 3.5.9 must be supplied
by the build environment; CMake verifies its exact reported version. Build outputs
belong outside the checkout.

```sh
cmake -S relay -B /tmp/baander-registry-build -G Ninja -DCMAKE_BUILD_TYPE=Debug
cmake --build /tmp/baander-registry-build --parallel 2
ctest --test-dir /tmp/baander-registry-build --output-on-failure
```

The loopback rqlite contract test uses a disposable data directory and never
connects to configured registry hosts. Supply a verified rqlited 10.5.1 binary.
It starts one local node, exercises the actual SQL and C++ response decoder, and
always terminates the process and removes its temporary data.

```sh
php relay/tests/run_rqlite_contract.php \
  --rqlited /path/to/verified/rqlited \
  --fixture /tmp/baander-registry-build/registry_contract_fixture
```

The transport test uses a disposable CA, authenticated TLS upstream and client
certificate. It checks SNI and hostname verification, untrusted and expired
certificates, legacy TLS rejection, deadlines, pool saturation, the order, limit and
end of the queue of waiting requests, reconnection within the same pool, connection
reuse, redirects, invalid JSON and a response chunk-size line that never ends. The API
test uses native rqlite with authentication and mTLS, and verifies the public
contract, concurrent claims, readiness, limits, outage and shutdown.

The transport, API and cluster tests assert which key-exchange group a handshake
negotiated. PHP's TLS streams do not report the group, so these tests run the
`openssl` command-line tool from the OpenSSL 3.5.9 build as the client or as the
peer. `--openssl` names that tool, and the CI entrypoint passes the one it compiled.
A test started without `--openssl` fails before it starts anything; the group
checks are never skipped. The system `openssl` still issues the disposable
certificates.

```sh
php relay/tests/run_transport_contract.php \
  --fixture /tmp/baander-registry-build/registry_transport_fixture \
  --openssl /path/to/openssl-3.5.9/bin/openssl
php relay/tests/run_http_contract.php \
  --rqlited /path/to/verified/rqlited \
  --server /tmp/baander-registry-build/baander-registry \
  --openssl /path/to/openssl-3.5.9/bin/openssl
```

These checks establish local behavior and TLS interoperability. They do not
qualify whole-host capacity, regional latency, physical failure, operational backup
recovery, HTTP fuzzing or the 24-hour soak. Those remain release gates
in the root roadmap; regional inventory and real S3 access are not available yet.

The cluster harness starts three or five native voters with HTTPS authentication
and Raft mTLS. A loopback TLS forwarder verifies each peer certificate, retains
its identity when forwarding, and partitions the Raft links without pausing
processes or changing host networking. Three-voter runs close cross-group links;
five-voter runs stall established cross-group links and reject new ones. Healing
closes stalled links before unblocking, so buffered RPCs are not replayed.

```sh
php relay/tests/run_cluster_contract.php \
  --nodes 3 --rqlited /path/to/verified/rqlited \
  --server /tmp/baander-registry-build/baander-registry \
  --openssl /path/to/openssl-3.5.9/bin/openssl
php relay/tests/run_cluster_contract.php \
  --nodes 5 --rqlited /path/to/verified/rqlited \
  --server /tmp/baander-registry-build/baander-registry \
  --openssl /path/to/openssl-3.5.9/bin/openssl
```

Before the first partition, the tests connect that tool to one voter's HTTP
listener and to its Raft listener. Each must negotiate `X25519MLKEM768` with a
client that offers it. A client that offers only `X25519` is the control and
negotiates `X25519`.

The tests check minority 503 responses, majority progress, leader recovery within
30 seconds, retained acknowledged metadata/revisions, rejoin, abrupt voter crashes
(one of three or two of five), and durable catch-up after process restart.
During each partition, the majority updates an existing registration and creates
another. Authenticated local diagnostic queries with `level=none` prove that every
minority voter retains the old row and lacks the new identity. Both public lookups
and readiness must return 503 with `Retry-After: 1` and a fixed error envelope.
Majority-capable APIs return the saved current public results. After healing, every
voter's rows must match the saved metadata, revisions, timestamps and credential
digests. The formerly isolated API must then answer a lookup with the current
results without any readiness request in between: its readiness 503 during the
partition must not have closed its lookups. These local diagnostic reads are
confined to the test harness; public lookup remains linearizable.

The tests then stop a majority including the leader (two of three or three of five)
while the API stays running. Existing and absent lookups, registration and readiness
must return 503 with `Retry-After: 1` and fixed public errors without credentials or
metadata; health stays 200. Restarting the persisted voters must restore quorum and
API readiness within 30 seconds, preserve acknowledged identities and revisions,
and allow a new registration.
Uncertain writes are submitted once and are not retried. The actual lease-loss
response can be either HTTP 200 with an error or HTTP 503; a deterministic TLS
pool test replays the observed 200 error to verify next-request rotation without
relying on that timing window. These are local emulations with TLS termination at
the fixture forwarders, rather than certification of regional network behavior,
physical disk/power loss or capacity.

The full-disk contract places three native voters' data directories and its filler
on the bounded tmpfs. After seeding registrations, it fills that filesystem until
an actual write reports `ENOSPC`, then submits valid public registrations. Every
HTTP 200 registration enters an acknowledgement ledger. Qualification requires
both a new voter storage-capacity diagnostic and public HTTP 503 with
`Retry-After: 1`; filler exhaustion alone is insufficient. The pressure phase fails
if it cannot establish this evidence within 120 seconds or 2048 requests.

The contract removes its filler and restarts the voters using their original data
directories. Within 30 seconds of starting reclamation, readiness and public reads
must recover and every voter's rows must match all acknowledged metadata,
revisions, timestamps and credential digests. It then retries the uncertain request
with its original credential, checks ownership whether that request committed or
not, and verifies a fresh registration and convergence. The API stays running,
and its liveness endpoint must return HTTP 200 during pressure and recovery.
Readiness measures authoritative read availability; it is not a free-space oracle and may remain successful while writes fail. Logs and the
ledger remain outside the exhausted filesystem.

The local development trial observed a voter `ENOSPC` storage error. This establishes
local filesystem-capacity failure and recovery; it does not establish SQLite's
`SQLITE_FULL` path, physical disk or power-loss durability, or whole-host capacity.

The binary restore contract writes registrations and an updated revision through
the public API, downloads an authenticated leader SQLite backup, and checks its
header, integrity, schema checksum, credential digests and rows. It then commits
another revision and a sentinel registration, stops the source cluster, and loads
the backup into a separate fresh cluster with a new CA and storage. The default
three-voter run is included in CI; `--nodes 5` checks five-voter backup and restore.
The registry API starts only after the load. Readiness, public metadata and saved
revisions must match the backup; the later sentinel must be absent. A wrong owner
must receive 403, the original owner must advance its revision, and every voter's
local database must converge within 30 seconds.

```sh
php relay/tests/run_restore_contract.php \
  --rqlited /path/to/verified/rqlited \
  --server /tmp/baander-registry-build/baander-registry
php relay/tests/run_restore_contract.php \
  --nodes 5 --rqlited /path/to/verified/rqlited \
  --server /tmp/baander-registry-build/baander-registry
```

This checks the local binary [backup/load API](https://rqlite.io/docs/guides/backup/)
of the pinned rqlite 10.5.1 build. It does not qualify scheduled backups, S3 upload
or download, regional disaster recovery, or RPO/RTO. Those operational gates remain
pending; the disposable fixture has no production credentials or remote destination.

The encrypted backup gate builds the backup, API and voter images and runs the
packaged backup entry point against disposable authenticated TLS S3 storage. It first
requires the backup image's curl, with its default groups, to complete a handshake
with a server that accepts only `X25519MLKEM768`, and the same request restricted to
`X25519` to fail. It
encrypts to two post-quantum age recipients, adds a hardware-type `age1tagpq1`
recipient for the second capture, and requires a classical recipient added after that
to stop the next attempt with its type in the status. It preserves two historical
objects, verifies their hashes and recipient stanzas, decrypts them offline with each
identity and rejects a wrong identity and altered ciphertext. The recovered snapshot
enters the same fresh-cluster restore assertions described above. The original binary
restore scenario also runs because both paths share that helper. The cadence gate also
runs a second worker, adds a classical recipient after its first backup and requires
the attempt at its next 300-second tick to refuse it.

```sh
php scripts/test.php run registry-backup
php scripts/test.php run registry-static --pins-notices-only
```

The contract container has no external network and uses temporary storage. Its
small S3 fixture disables multipart uploads because of the fixture server's
limitation; actual destination compatibility and recovery objectives remain open.
The [backup runbook](backup/README.md) covers activation, key custody, health and
manual recovery. This worker adds resource limits beyond the API/voter budget.

### Nightly qualification and retained diagnostics

The [nightly workflow](../.github/workflows/registry-nightly.yaml) runs at 02:17 UTC
(`17 2 * * *`) and supports manual dispatch through the same job. Forgejo and GitHub
both run it from the shared workflow tree described in
[Continuous Integration](../docs-book/part-2-developer-guide/contributing/continuous-integration.md).
It runs the existing `fuzz` recipe with five voters for both partition/failover and
isolated binary restore, then the parser fuzzer and its ASan negative control. The
job has a 45-minute timeout on both forges. Each forge activates schedules from its
default branch, and GitHub suspends a public repository's schedules after 60 days
without repository activity. GitHub's scheduled run of 2026-12-22 passed; no
scheduled run on Forgejo has been observed.

To repeat the nightly recipe inside a runner provisioned as described above,
install `clang-19` and `libclang-rt-19-dev` along with the native build tools, then
select a fresh evidence directory:

```sh
CC=clang-19 CXX=clang++-19 \
REGISTRY_CLUSTER_NODES=5 \
REGISTRY_FUZZ_RUNS=10000 REGISTRY_FUZZ_SECONDS=120 \
REGISTRY_QUALIFICATION_OUTPUT=var/test-runs/registry-nightly/manual-001 \
php scripts/test.php run registry fuzz
```

`REGISTRY_CLUSTER_NODES` accepts only `3` or `5` and defaults to `3`; it selects
both cluster and restore voter counts. The fuzzer defaults to 10,000 runs and
120 seconds through `REGISTRY_FUZZ_RUNS` and `REGISTRY_FUZZ_SECONDS`. These bounds
apply to the parser invocation; setup, native contracts and the negative control
are separate phases.

`REGISTRY_QUALIFICATION_OUTPUT` accepts an absolute path or a path relative to the
repository root. The runner creates the directory if absent and rejects a nonempty
one. Choose a new path for each rerun. With the read-only checkout mount shown
above, mount a separate writable evidence directory and set this variable to its
container path. The relative path in the example requires a writable checkout.
Without this setting, the recipe retains its existing temporary-output behavior.

The evidence directory contains `metadata.env` with the revision, mode, voter
count, fuzz limits and exit status, plus `console.log` with setup and gate output.
Available diagnostics include `openssl-build.log`, `fuzz.log`, `fuzz-negative.log`,
allowlisted process logs under `cluster/` and `restore/`, and parser reproducers
under `fuzz-artifacts/`. Generated certificates, credentials and database files
are excluded. A nonzero exit status fails qualification; use the failed-command
message and completed-gate messages in `console.log` to locate the failure. A gate
without its completion message has no passing result.

The workflow uploads available evidence after success or failure as
`registry-nightly-<run-id>-<attempt>`, retaining it for 14 days. Its source directory
is `var/test-runs/registry-nightly/<run-id>-<attempt>/`. Temporary processes and
storage are cleaned on normal exit, gate failure and handled termination. Child
contracts allocate temporary storage beneath the recipe's own temporary directory,
so its cleanup also removes storage left by interrupted contracts. The nightly
container uses `--init` to reap adopted child processes after termination;
include `--init` in local disposable-container runs as shown above. An initless
container can retain exited children as zombies even after their processes stop.
Forced runner loss can prevent final metadata writes or upload and supplies no passing
qualification result. These local gates leave the [release acceptance](#release-acceptance)
for regional deployment, actual backup destination, performance baseline and
24-hour soak open.

## Server configuration

Run `baander-registry --config /etc/baander-registry/config.json`. The config is
bounded to 64 KiB and JSON nesting to eight levels. The following paths describe
operator-provided files; the repository contains no deployment credentials.

```json
{
  "api": {
    "address": "127.0.0.1", "port": 9502,
    "certificate": "/etc/baander-registry/api.crt",
    "key": "/etc/baander-registry/api.key",
    "enrollmentKeyFile": "/etc/baander-registry/enrollment.key",
    "maximumSessions": 64, "deadlineMs": 2000, "shutdownGraceMs": 5000,
    "requestsPerSecond": 200, "burst": 200
  },
  "database": {
    "endpoints": [{"url": "https://rqlite.registry.baander.app:4001"}],
    "ca": "/etc/baander-registry/database-ca.crt",
    "certificate": "/etc/baander-registry/database-client.crt",
    "key": "/etc/baander-registry/database-client.key",
    "username": "registry",
    "passwordFile": "/etc/baander-registry/database-password",
    "connections": 8, "deadlineMs": 2000
  }
}
```

Generate the enrollment key in a private operator location with one command:

```sh
(umask 077 && openssl rand -hex 32 > /etc/baander-registry/enrollment.key)
```

Copy that file, not its text, to every API deployment. Every byte of it is key
material for the API and for the issuer, the final newline included.

The registry refuses to start when the file is missing, exceeds 4096 bytes, or
holds less than 256 bits by its encoding. A file of hexadecimal digits needs 64 or
more of them. Any other file must be base64 or base64url, padded or not, that
decodes to 32 or more bytes. Hexadecimal is measured first, so 44 hexadecimal
digits are refused although they also read as base64 of 33 bytes. One newline at
the end of the file is not counted. The check bounds the alphabet and the length;
it cannot tell whether the key is random, so generate it as shown. The API test
starts the registry with an accepted key in each encoding, claims an identity
under each, and requires a refused start for keys below the floor.

To issue a capability, compute the SHA-256 digest of the client's 64-character
ASCII `apiKey` and run:

```sh
python3 relay/tools/issue_enrollment.py \
  --key-file /etc/baander-registry/enrollment.key \
  --public-id my-server \
  --credential-digest DIGEST \
  --ttl-seconds 240
```

The command prints only the capability. Send it in `X-Baander-Enrollment` with
the first registration; keep the `apiKey` private and omit the enrollment header
from ordinary heartbeats. The issuer's key must remain restricted to operators
and the API processes. Enrollment authorizes a specific identity and credential,
so a captured capability cannot claim another identity or change its owner.
The default 240-second lifetime leaves room for network transit and modest clock
skew; the maximum is 300 seconds. Keep issuer and API clocks synchronized.

The API is TLS only. Routes are `POST /api/servers/register`,
`GET /api/servers/{publicId}`, `GET /health` and `GET /ready`. Each TLS connection
serves one request and closes. Request headers and bodies are limited to 8 KiB,
and registration JSON is limited to eight nesting levels during parsing. The read
buffer holds at most 16 KiB, so a chunk-size line that never ends fails the request
with 400 instead of growing memory; the database client's response buffer has the
same bound. The limits live in `include/registry/http_limits.hpp`.
Malformed JSON returns 400, invalid fields 422, unauthorized enrollment or
wrong ownership 403, oversized bodies 413, rate limiting 429, and authoritative
unavailability 503. Liveness never depends on rqlite. Readiness reads the schema
and registry columns with linearizable consistency. Schema initialization retries
at startup with a one-second delay; readiness itself never writes. A readiness
request that fails on pool capacity, its time budget, the database deadline or the
transport answers 503 and changes nothing else: registration and lookup keep
working. Only an answer in which rqlite reports a migration record or registry
columns that differ from what this API serves closes registration and lookup with
503. While they are closed, the API re-reads readiness once a second and reopens
them after the first compatible answer, without a client's request and without
rewriting the schema. A successful `GET /ready` reopens them too. An answer that
was read before a later incompatible answer cannot reopen them.

The server runs one Asio event-loop thread. Session capacity is fixed (default
64, configurable 1–256); excess connections close without queued tasks. Each
session has a deadline covering TLS, request reads, database work and response
writes. The per-instance token bucket has constant state, without a growing
client-IP map.

The rqlite pool has 1–16 fixed connections. A request that finds all of them taken
waits in a queue, first come, first served, and a request that arrives later never
overtakes it. The queue takes `maximumSessions / 2 - connections` requests, 24 with the
defaults, so that half of the sessions stay free for answers that need no database, such
as `/health`. With `maximumSessions` at twice `connections` or less there is no queue,
and below that the requests with rqlite can take more than half of the sessions.

The wait counts against the request's deadline and takes at most half of the time the
request has when it joins the queue; rqlite keeps the rest. A write cut off by its
deadline is uncertain, so a waiting request is sent only with enough time left for the
next exchange. The pool estimates that time from the last exchange that rqlite answered,
on any connection, and refuses a request unsent when its turn comes with less.

An exchange that times out gives no such time. Its connection is closed, and the next
exchange goes to the next endpoint. The estimate stays as it is in two cases: the exchange
had less than the estimated time to begin with, or another connection got an answer in its
second half, so that only this one hung. Otherwise rqlite may have stopped answering. The
waiting requests whose turn comes are then refused until it answers again, and the
connection goes to the next request that arrives, which still has all of its time. A pool
of one connection has no other to compare with.

A request that leaves the queue without a connection has sent nothing to rqlite and gets
a 503 with one of these errors:

| Error | Cause |
|---|---|
| `Database request capacity exhausted.` | The queue was full; the answer comes at once |
| `No database connection became free in time.` | The wait used up its share of the deadline, or rqlite was expected to need more time than was left |
| `Registry schema is not ready.` | rqlite reported an incompatible schema during the wait |
| `Registry is shutting down.` | SIGTERM arrived during the wait |
| `Request was withdrawn while it waited for the database.` | The client closed its sending side during the wait; only a client that still reads gets to see it |

A client that closes its connection, or only its sending side, leaves the queue. The
registry no longer notices this after the client has sent more bytes behind its request in
a TLS record of their own. Once the request is with rqlite, it runs to its end.

DNS, connection, TLS and response reads share a database deadline (50–10000 ms). API
calls cap that deadline at their remaining budget, reserving up to 100 ms (at most one
quarter of the API deadline) to write a known failure as 503 with `Retry-After`.
Incomplete/slow TLS or headers and disconnected clients remain transport cutoffs. An
HTTP 200 database response containing a statement/top-level error evicts the
connection for the next request; the failed write is never replayed. Shutdown stops
accepting, closes idle sessions and answers the requests that wait for a connection
with 503. Requests already with rqlite drain until `shutdownGraceMs` (default 5000,
configurable 50–10000 ms); remaining sockets and rqlite work are then cancelled. The
event loop drains before destroying their owners.

Database connections require an explicit CA, hostname verification and SNI,
client certificate/key, and Basic authentication read from a bounded password
file. Set its filesystem access for the service account only. Optional endpoint
`connectAddress` supplies a static IP without changing the verified hostname.
Redirects are rejected with 503, never followed to an unconfigured host or weaker
read level; a subsequent connection rotates through configured endpoints.

Generate the database password with one command:

```sh
(umask 077 && openssl rand -hex 32 > /etc/baander-registry/database-password)
```

The API drops one line ending from the end of the file and sends the rest as the
password, so give the `registry` account in every voter's `auth.json` the 64
digits without the newline that ends the file. The enrollment key differs: its
final newline is key material.

The registry refuses to start when the file is missing or empty, exceeds 256
bytes, or holds a password of less than 256 bits by its encoding. It measures the
password it sends by the enrollment key's rule: a password of hexadecimal digits
needs 64 or more of them, and any other password must be base64 or base64url,
padded or not, that decodes to 32 or more bytes. Hexadecimal is measured first, so
44 hexadecimal digits are refused. The 256-byte bound on the file also bounds the
`Authorization` header that every database request carries. The check bounds the
alphabet and the length; it cannot tell whether the password is random, so
generate it as shown.

The API test starts the registry under a password of 64 hexadecimal digits and
under base64 of 32 bytes, each for an rqlite account of its own, and looks up a
registered identity through each. It then requires a refused start for 32 and 44
hexadecimal digits, base64 of 31 bytes, 64 characters outside both alphabets and
a file of 257 bytes. The transport test compares the `Authorization` header a
disposable peer receives with the file's digits.

Both TLS contexts accept TLS 1.2 and 1.3 only. TLS 1.2 is limited to ECDHE key
exchange with AES-GCM or ChaCha20-Poly1305, so neither the listener nor the database
client negotiates static-RSA key exchange or CBC; rqlite's Go TLS server offers
these suites. The HTTP and transport contracts refuse a TLS 1.2 peer that offers
only static-RSA suites after a positive control connects.

Both contexts set the same key-exchange group list. It is the OpenSSL 3.5.9
default with one change: the hybrid post-quantum group `X25519MLKEM768`, which
leads the list in a tuple of its own, is required, so the API refuses to start when
its OpenSSL lacks that group. The classical groups follow in the default order and
stay optional, as in the default: `X25519`, `secp256r1`, `X448`, `secp384r1`,
`secp521r1`, `ffdhe2048` and `ffdhe3072`. A server tries the tuples in order, so
the listener chooses the hybrid group whenever a client offers it, even when the
client lists a classical group first and sends no key share for the hybrid one.
The database client offers the hybrid group first and sends key shares for it and
for `X25519`. This is a preference, not a requirement: a peer without the hybrid
group negotiates one of the classical groups, and TLS 1.2 keeps its ECDHE curves.

The HTTP contract connects the pinned `openssl` tool with the hybrid group, with
`X25519` listed before it, and with each classical group alone. The transport
contract runs the tool as the database peer: one that offers the hybrid group, one
that lacks it and one that speaks only TLS 1.2. The pinned rqlite 10.5.1 voters
choose `X25519MLKEM768` on their HTTP and Raft listeners, which the cluster
contract asserts.

The API writes one line to standard error for each state change and nothing per
request: `Registry API listening on ADDRESS:PORT.` at startup,
`Registry API stopping.` when a termination signal arrives,
`Readiness lost: REASON` when rqlite reports an incompatible schema, and
`Readiness restored.` when a later read is compatible again. The Compose files
rotate every registry service's log with the `local` driver, 10 MB per file and
three files. Neither API credentials, database auth headers nor request bodies are
logged.
The public server does not proxy rqlite administration routes. Deploy rqlite's
TLS listener and Raft ports on private interfaces with network access restricted
to registry/cluster peers; actual host exposure is a deployment acceptance check.


## Dependencies and licenses

First-party C++ sources and tests are Apache-2.0. Direct third-party notices and
reviewed transitive license resolutions are retained in `third_party/`. The table
records the existing direct dependency pins; the packaged inventory below records
the components actually shipped in each image.

| Dependency | Version | Archive SHA-256 | License |
| --- | --- | --- | --- |
| Boost (Asio, Beast, URL and headers) | 1.88.0 | `46d9d2c06637b219270877c9e16155cbd015b6dc84349af064c088e9b5b12f7b` | Boost Software License 1.0 |
| nlohmann/json | 3.12.0 | `42f6e95cad6ec532fd372391373363b62a14af6d771056dbfc86160e6dfff7aa` | MIT |
| GoogleTest (tests only) | 1.17.0 | `65fab701d9829d38cb77c14acdc431d2108bfdbf8979e40eb8ae567edf10b27c` | BSD-3-Clause |
| OpenSSL (environment library; isolated CI source build) | 3.5.9 | `603f5602e2eef00d77fbd429d34dcd5822bb301757a1bc9cdb24c670f1eb859a` | Apache-2.0 |
| rqlite (external database/test binary) | 10.5.1 | Linux amd64 release: `f0ebf593b573595022947add67cd22e6cbb02c1d2a1ed8c7da45c94093a49b0d` | MIT |
| age (backup encryption) | 1.3.2 | Linux amd64 release: `cbe24006683f8eb669266162894b9a522a1af52f2665fbc63a4bb032ed26ac10` | BSD-3-Clause |
| rclone (backup object transfer) | 1.71.2 | Linux amd64 release: `ab9fa5877cee91c64fdfd61a27028a458cf618b39259e5c371dc2ec34a12e415` | MIT |

Authoritative contracts: [rqlite HTTP API](https://rqlite.io/docs/api/api/) and
[read consistency](https://rqlite.io/docs/api/read-consistency/).

## Packaged dependency inventory

The API, voter and backup images contain `/usr/share/registry-inventory/`. Its
`inventory.json` records installed Debian packages, executable SHA-256 digests,
component identities, versions or immutable source identities, license expressions
and paths to retained notices. Debian records come from the final package database
and copyright files, including their resolved symlink targets. The bundle retains
those notices and the reviewed source resolutions used to identify them.

The API inventory includes compiler dependency observations, pinned header source
hashes and static OpenSSL linker evidence. Go executable records cover `rqlited`,
`rclone`, `age` and `age-keygen`: build information identifies the toolchain and
module graph, with separate records for embedded native and vendored components
such as SQLite. Source archive URLs, digests and collected license files accompany
the reviewed resolutions. Records marked `supplementary-source-notice` retain
source-archive notices whose incorporation depends on the compiled packages; a
component-record count is therefore not a count of distinct compiled payloads.
GoogleTest remains a test dependency; build tools and temporary source trees are
outside the runtime inventory.

The upstream rqlite and rclone release binaries report modified source trees.
Their images therefore build the same pinned versions from clean commits
`8b6cc4cb14a78b81ac725ec3c7cd281e1c646422` and
`84a85367111c84061c959e01e0c320618e492dc6`, respectively, using checksum-verified
Go SDKs. Dependencies remain unchanged. `age` and `age-keygen` still come from the
checksum-verified age release archive listed above.

Both container runners independently verify the final image filesystem against
its bundle and the repository's reviewed resolutions before removing their unique
image tags. Missing or mismatched components, source evidence and notices fail
qualification. The verifier exports the bundle with a `receipt.json` containing
the immutable local image ID, inventory digest and executable digests. A local
image ID identifies the image checked; it is not a registry publication digest.

Set `REGISTRY_INVENTORY_OUTPUT` to choose the evidence directory. The default is
`var/test-runs/registry-inventory/<run-id>/`; each image's evidence is stored under
`<kind>/<image-id>/`. CI uses `var/test-runs/registry-inventory/` and retains the
uploaded artifact for 14 days. To verify an existing local image and retain its
evidence:

```sh
php scripts/verify-registry-image.php \
  --image baander/registry:0.1.0 --kind api \
  --output var/test-runs/registry-inventory/manual
```

The command verifies the selected existing image without rebuilding it. It captures
the Docker target from the repository tooling configuration and keeps private
transport and ownership evidence under `var/test-runs/registry-image/<run-id>/`.
Verification and cleanup use that captured target. If cleanup cannot prove that
its resources are absent, the command reports the retained receipt path; retry it
with the cleanup command above and keep its transport snapshot alongside it.

Use `--kind rqlite` or `--kind backup` for the other images. This inventory records
packaged components and their license evidence; it does not make a legal approval
or redistribution-compliance determination. Actual Debian versions are recorded
per image because repository package versions can change between builds.

## Release acceptance

The five-host optimized deployment must meet the whole-host budget, including
snapshots, compaction, node catch-up and backup upload. Each whole host gets
1 CPU and 512 MiB; total used memory must stay at or below 448 MiB, API peak RSS
at or below 64 MiB, and normal busiest-host CPU at or below 70%. Run the load
generator outside these budgets. Sanitizer workers may be larger.

The acceptance workload is 100 servers with 60-second staggered heartbeats and
20 lookups/s, with fivefold bursts for five minutes. Normal p95/p99 must be
<=1s/2s; burst p99 must be <=3s. Require no swap, OOM or unbounded backlog during
the burst. Test 200ms inter-node RTT, 25ms jitter, 0.1% loss, <=30s leader-loss
recovery, and no acknowledged registration loss after any two voter failures.
Failed gates block release without weakening consistency or increasing the agreed
host budget. A five-voter cluster requires three voters for authoritative
operations; one or two surviving voters must fail closed. Emergency operation
never permits unsafe automatic quorum reduction.

The optimized release recipe already runs a bounded three-voter, three-API load
smoke: 100 registrations, 20 lookups/s and 100/60 heartbeats/s for ten seconds,
then fivefold rates for ten seconds. It then holds 32 requests open against one
API, each after 4 MiB of a chunk-size line that never ends. It fails on request
errors, backlog, missed pacing, normal p95/p99 above one/two seconds, burst p99
above three seconds, or sampled API RSS above 64 MiB. Requests that fell due while the
load generator itself was late do not count as backlog. This smoke does not
establish the five-host resource, regional-network or five-minute burst acceptance. Select a stable performance
runner and record an accepted baseline before adding fixed-runner comparison
that enforces confirmed regressions above 10%; existing smoke results do not
establish that baseline.

The 24-hour workload soak requires the intended deployment profile, a reserved
run window and a recorded profile. After warm-up, compare equivalent quiescent
windows and fail sustained RSS growth over 1 MiB/hour or 10% of baseline. Short
local runs do not complete this gate.

Regional acceptance requires the actual five-voter deployment, measured topology
and voter upgrades one at a time while preserving volumes and bootstrap guards.
Verify two-voter loss without acknowledged-data loss and leader recovery within
30 seconds. Local five-voter failure/rejoin and rolling restart are covered;
actual host access remains unavailable. Whole-host measurements require the
target hosts or an explicit equivalent measurement environment and a release
decision.

Backup acceptance requires encrypted, versioned five-minute S3-compatible backups
and an isolated restoration rehearsal with five-minute RPO and 30-minute RTO
against the actual destination. Local binary restore and encrypted upload/offline
restore through disposable TLS S3 storage are covered; actual-destination access
remains unavailable. The [backup runbook](backup/README.md) covers activation,
key custody and recovery; its [freshness check](backup/README.md#check-progress-and-failures)
does not establish the RPO. Qualify whole-host capacity with backups enabled.

## Container packaging and private inventory

The mandatory container gate builds unique image tags and runs the disposable
qualification, then removes its image tags:

```sh
php scripts/test.php run registry-container
```

The image build context allowlists native sources, qualification and inventory
tooling, Composer metadata and the generated autoloader. Local data, keys and
operator configuration are excluded. Build stages use PHP to capture evidence and
generate inventories; the final API and voter images contain no PHP runtime.
The API image builds C++26 Release code, with the hardening flags described under
[Local checks](#local-checks), against static OpenSSL 3.5.9 and the CMake dependency
checksums above. The voter image uses
a clean build of the rqlite 10.5.1 source commit. The API, voter and backup images,
and the image the backup gate runs in, use the immutable official `debian:trixie-slim`
base `sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979`; the
verified amd64 child is
`sha256:110eb7328fd5fe79e6ffe98b9049db1d444f645f6978f5b3575aefdf998d4dea`. The backup
image's curl, from Debian trixie, links Debian's OpenSSL 3.5 series and offers the
hybrid group `X25519MLKEM768` by default; Debian 12's curl links OpenSSL 3.0, which has
no ML-KEM. The API, voter and backup images record the exact package versions they
carry in their [packaged dependency inventory](#packaged-dependency-inventory).
Only Linux amd64 is qualified here. Debian security packages are installed from
its package repository; these builds do not claim byte-for-byte reproducibility
of the operating-system package set. Dependency updates require new verified pins
and qualification. First-party code is Apache-2.0; each runtime image retains its
packaged dependency inventory and license evidence.

The entrypoint saves a private Docker target file and transport snapshot in the
evidence directory. It passes `BAANDER_TOOLING_TARGET_FILE` and
`BAANDER_REGISTRY_OWNERSHIP_RECEIPT` to the relay helper. To run that helper against
prepared images, supply the saved target file and a new ownership receipt path
in an existing private directory:

```sh
php relay/tests/run_container_contract.php \
  --target-file /absolute/private/run/target.json \
  --ownership-receipt /absolute/private/run/relay-resources.json \
  --api-image baander/registry:0.1.0 --rqlite-image baander/registry-rqlite:10.5.1
```

The helper records resource intentions before creation, then saves their immutable
identities. Cleanup checks the original daemon and ownership labels, attempts
independent resources within its bounded cleanup budget, and preserves the primary
gate status when cleanup also fails. Unresolved resources keep their receipt; the
parent outcome records its path. Keep that receipt and its transport snapshot
together. Retry nested relay cleanup using the exact receipt path reported by the
failed run:

```sh
php relay/tools/qualification/cleanup.php --receipt /absolute/private/run/relay-resources.json
```

The container check creates a unique network and uniquely named disposable voter
volumes, generates fixture credentials and certificates, and removes only those
resources. Fixtures are copied into named volumes; HTTPS probes run inside the
test network. It needs no host bind mounts, published API ports or shared
runner/daemon filesystem, and is qualified against an isolated remote TLS Docker
daemon. It checks startup guard failures, five-voter formation, authenticated
TLS registration/lookup, rolling restart with retained revisions, nonroot runtime,
read-only containers, clean API SIGTERM and absence of fixture secrets in logs.
`--guards-only` runs startup rejection checks without forming the cluster.

`docker/registry.example.json` is a complete mounted API configuration;
`docker/inventory.example.env` describes one host's inventory. These are examples,
not deployment credentials. Copy and review them outside this checkout. Region
names and domains are configurable; the current inventory is `de`, `ca`, `sg`,
`au`, `fi`. Keep exactly five voter identities independent of how many hosts are
currently reachable. Additional API-only hosts do not become voters.

The base Compose file runs only the API. The five voter hosts explicitly include
`voter.compose.yml`. Database HTTP and Raft published ports require an RFC1918
host interface address, with no broad/default binding. Use private DNS and a
VPN/private network with firewall rules allowing only API hosts and voter peers.
The rqlite administration API is never proxied by the public registry. TLS is
required even on the private network. Docker bridge NAT and published-port rules
must be included in the operator's firewall review.

```sh
# Validate API-only configuration; it needs no voter variables or data volume.
docker compose --env-file /etc/baander-registry/inventory.env \
  -f relay/docker/docker-compose.yml config --quiet
# Validate one of the five voter hosts, then build the two images locally.
docker compose --env-file /etc/baander-registry/inventory.env \
  -f relay/docker/docker-compose.yml -f relay/docker/voter.compose.yml config --quiet
docker compose --env-file /etc/baander-registry/inventory.env \
  -f relay/docker/docker-compose.yml -f relay/docker/voter.compose.yml build
```

The API mounts `api.crt`, `api.key`, `api-ca.crt` (health check trust),
`database-ca.crt` (the node CA, which signed the voters' certificates),
`database-client.crt` and `database-client.key` (issued by the client CA) and
`database-password` under `/run/secrets/registry`. It binds `0.0.0.0` inside its
container and publishes only port 9502. The health check verifies the API's
configured certificate hostname and CA; it never disables verification. Monitor
`/ready` separately for authoritative database readiness; `/health` is liveness.

Each voter mounts `client-ca.crt`, `node-ca.crt`, `node.crt`, `node.key` and
`auth.json` under `/run/secrets/rqlite`. The cluster uses two certificate
authorities. The client CA issues the certificates of the voters' HTTP clients,
the API's database client and the backup worker; voters verify HTTP clients
against `client-ca.crt` only. The node CA issues voter certificates; voters verify Raft
peers against `node-ca.crt` only, so a client certificate never passes as a peer.
The entrypoint refuses to start, with exit status 64, when the two files are
identical. Voter certificates need their private HTTP hostname and
`raft.registry.baander.app` in their DNS SANs, with both server and client TLS
usage; one voter certificate serves HTTP and Raft. Raft verifies that shared
cluster hostname and the node CA; HTTP clients verify the individual endpoint
hostname against the node CA. Issuance of node certificates therefore grants
cluster trust and must remain restricted. The cluster contract connects a
client-CA certificate to a voter's Raft listener and requires the voter to refuse
it, with a node certificate as the positive control. Under the pinned rqlite
10.5.1, joins, membership queries, partition recovery and restore succeed with
voters that hold no client-CA certificate, so on those paths no voter makes a
client-authenticated HTTP call to another. The `registry` auth
account needs `query` and `execute`; `registry-cluster` needs the `join` permission
for joining and bootstrap notifications. Keep administrative accounts separate.
The API password file and rqlite auth file must agree: create the password as
[Server configuration](#server-configuration) shows and give the `registry`
account the same text without the file's final newline. The API refuses to start
with a password that holds less than 256 bits. Credentials are supplied through
mounted files, not command-line passwords. Private files must be readable by UID/GID 10001,
for example owned by that UID with mode 0600; never make operator keys world-readable.
Do not mount either CA signing key into any runtime.

Voter startup modes are explicit:

- `bootstrap`: a reviewed first creation, requiring an empty directory, an explicit
  peer inventory and exactly five expected voters. All five initial hosts use this
  mode together. It never reduces the count to match currently online hosts.
- `join-new`: an explicitly provisioned empty replacement/new voter joining an
  existing cluster, with no bootstrap option. Review membership removal and node
  identity separately; do not grow the agreed five-voter set accidentally.
- `restart`: the default, requiring existing native `raft.db` and the matching
  recorded voter identity. Empty or wrong-identity directories fail closed. This
  mode neither joins automatically nor starts a competing cluster after quorum loss.

Restart additionally passes rqlite's `-raft-non-voter` startup flag **without** any
join or discovery option. In pinned 10.5.1, `createCluster` rejects a missing peer
configuration on this path; existing persisted membership remains unchanged.
This blocks a partially initialized `raft.db` from accidentally bootstrapping one
voter after an interrupted five-voter creation. The container check reproduces
that failure and verifies all five persisted members remain voters after restart.
Do not combine this restart guard with join/discovery or CDC; dependency upgrades
must reverify these native semantics against the
[pinned rqlite startup implementation](https://github.com/rqlite/rqlite/blob/v10.5.1/cmd/rqlited/main.go).

After successful initial creation/join, set the inventory to `restart` and recreate
that container with its same persistent volume. Leaving `bootstrap`/`join-new`
configured on a populated volume intentionally fails. Any `raft/peers.json` recovery
file is rejected; quorum-loss recovery requires a separate reviewed offline procedure.
No startup path deletes state or silently repairs/reinitializes a volume. Inspect
membership after provisioning and upgrade one voter at a time while quorum remains.

API and voter limits total one CPU and 448 MiB per host (96 MiB API, 352 MiB voter).
These are containment limits, not measured [release acceptance](#release-acceptance)
evidence: whole-host RSS/CPU, regional latency, physical failure, operational
backups and disaster recovery, and soak gates remain pending.
The old `relay_data` volume and local SQLite files are deliberately unreferenced;
they are not opened, converted or reset. Never use `docker compose down -v` on an
operator inventory, and never reuse that legacy volume as native rqlite storage.
External deployment access and an actual S3 destination are not available yet.
