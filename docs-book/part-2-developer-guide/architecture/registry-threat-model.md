# Registry threat model

The registry publishes server metadata and accepts updates from the credential
that owns each public identity. It is the standalone C++ service in `relay/`,
backed by rqlite. PHP Discovery registration and pairing use local application
persistence and do not call this service; their boundaries belong to the
[application threat model](application-threat-model.md).

This model describes source controls and the cases exercised by the local native
contracts. Operators should start with the [Registry chapter](../../part-1-operator-guide/administration/registry.md)
for applicability, health, credentials and recovery boundaries. The
[service reference](../../../relay/README.md) describes the runners,
artifact locations and release acceptance limits. Execution results apply to the
checkout and toolchain recorded by each run; test descriptions below do not claim
a current passing run. Container startup qualification is prior evidence unless
that container gate is explicitly rerun; local native tests do not renew it or qualify
a regional deployment.

## Assets and actors

| Asset | Authority and exposure |
| --- | --- |
| Registration `apiKey` | A client-generated secret encoding 32 random bytes as 64 lowercase hex characters. Possession authorizes updates to every identity owned by its SHA-256 digest. |
| Enrollment capability and HMAC key | A capability binds one identity, credential digest and expiry. The shared key lets an operator or API process mint capabilities; it is not a public verification key. |
| Stored ownership, metadata and revision | rqlite stores the credential digest and the public URL, name, version and heartbeat timestamps. Public lookup intentionally discloses current metadata, revision and heartbeat/update timestamps. |
| Database and TLS credentials | Basic authentication credentials, client keys and trusted CAs grant database or peer access. The API certificate authenticates the public listener. |
| Voter state and backups | Persisted membership, schema checksum, SQLite data and backup files carry ownership and metadata across restarts and recovery. A backup contains credential digests. |
| Availability and logs | API sessions, database slots and quorum are bounded resources. Logs must not become a second credential store. |

Actors include anonymous lookup clients, enrolled owners, a different owner
attempting takeover, holders of leaked credentials or enrollment capabilities,
network attackers, and operators controlling configuration, keys or voter storage.
There is no application tenant model here. A credential can own several public
identities, and lookup is public. Cross-identity checks enforce credential
ownership, not user, organization or library authorization.

Operators with database access and API processes holding query/execute credentials
can alter registry state outside the registration ownership checks. Compromise of
those actors or trusted voters crosses the database trust boundary; this protocol
provides no per-owner database isolation.

## Data flows and trust boundaries

```mermaid
flowchart LR
    accTitle: Registry enrollment, storage and recovery
    accDescr: Owners and anonymous readers reach the registry TLS API. Operator-issued enrollment capabilities use a shared HMAC key. Authenticated connections reach rqlite voters, and backups are encrypted for offline recovery.
    Owner[Owner with apiKey] --> API[Registry TLS API]
    Reader[Anonymous reader] --> API
    Issuer[Operator enrollment issuer] --> Owner
    Key[Shared enrollment HMAC key] --> Issuer
    Key --> API
    API -->|Authenticated HTTPS and mTLS| DB[(rqlite HTTP API)]
    DB <-->|Raft mTLS| Peers[(Other voters)]
    DB --> Backup[Backup worker with public recipient]
    Backup -->|Encrypted historical objects| Store[S3-compatible storage]
    Store --> Recovery[Offline recovery with private identity]
```

The public API exposes registration, lookup, `/health` and `/ready`. It does not
proxy rqlite query, execute, load, backup or join routes. The API's outbound
database connections use operator-configured endpoints. Voter HTTP and Raft
listeners need private network access rules even though their transports also
require certificates and authentication.

Voters trust two certificate authorities. The client CA issues the certificates of
the API's database client and the backup worker, and voters accept it only on their
HTTP listener. The node CA issues voter certificates, and voters accept it only as
Raft peers. Before the split, one CA served both, so any client certificate also
passed the Raft listener's certificate check. The [voter startup wrapper](../../../relay/docker/rqlite-entrypoint.sh)
refuses identical CA files. `relay/tests/run_cluster_contract.php` connects a
client-CA certificate to a voter's own Raft listener and requires an alert or a
close, with a node certificate as the positive control; the same check fails
against the former one-CA layout. Issuing a node certificate still grants cluster
trust.

The source boundaries are [registration and SQL](../../../relay/cpp/core.cpp),
[TLS HTTP handling](../../../relay/cpp/server.cpp),
[database transport and JSON parsing](../../../relay/cpp/transport.cpp), and
[voter startup](../../../relay/docker/rqlite-entrypoint.sh). The
[registry README](../../../relay/README.md) documents configuration and reproduction
commands. The [cryptographic inventory](cryptographic-inventory.md#the-registry)
records the algorithm and parameters behind each control below.

## Threats and evidence

### Credential disclosure

Registration hashes the submitted credential with SHA-256; SQL persists the digest,
not the raw credential. Response builders select public fields explicitly.
Database errors become fixed public failures rather than upstream response bodies.
Transport exceptions do not log request bodies, credentials or authentication
headers. The API logs only its state changes: startup, shutdown, lost readiness
with the incompatibility it read, and restored readiness. A line marks a state
change, not a request, so traffic cannot grow the log and no line carries request
data. Responses carry `Cache-Control: no-store`.

`relay/tests/security_test.cpp` checks response field selection and malformed
database results containing secret markers. `relay/tests/run_http_contract.php`
checks response bodies, headers and captured API/rqlite logs for the actual raw
credential, its digest, enrollment capability, enrollment key and database password
markers. Those checks cover their fixture values and paths; they are not exhaustive
analysis of process memory, crash dumps, proxy logs or external observability.
Private key, password, enrollment-key and backup access remains an operator duty.

### Cross-identity mutation and enrollment abuse

The registration transaction updates a row only when both `public_id` and
`credential_digest` match. First insertion requires valid enrollment and cannot
replace an existing row. The transaction selects the resulting revision for the
same owner before success is reported. Going offline does not free an identity.

Enrollment uses HMAC-SHA-256 over a versioned message containing the public
identity, credential digest and expiry. The verifier requires an expiry within
five minutes and compares the MAC with `CRYPTO_memcmp`. A capability cannot be
moved to another identity or credential. It is not consumed on use; an owner
already needs no enrollment for a heartbeat. The inventory lists the capability and
its key under [Registry tokens and digests](cryptographic-inventory.md#registry-tokens-and-digests)
and [Registry enrollment key](cryptographic-inventory.md#registry-enrollment-key).

The API refuses to start unless the enrollment key file holds at least 256 bits by its
encoding: 64 or more hexadecimal digits, or base64 or base64url that decodes to 32 or
more bytes. Hexadecimal is measured first, so 44 hexadecimal digits do not pass as
base64 of 33 bytes. The file stays bounded at 4096 bytes, and every byte of it is the
HMAC key. The rule bounds the alphabet and the length; it cannot show that the key is
random. `relay/tests/run_http_contract.php` starts the API with a key in each accepted
encoding and claims an identity under each, then requires a refused start for 32 and
44 hexadecimal digits, base64 of 31 bytes, 64 characters outside both alphabets and a
file of 4097 bytes. The issuer, `relay/tools/issue_enrollment.py`, still accepts any
key file of 32 to 4096 bytes.

`relay/tests/run_cluster_contract.php` exercises distinct owners through different
API instances: a claimant with valid enrollment for a different credential still
gets `403`, stored ownership and metadata/revision remain unchanged, a capability
cannot claim a different identity, and the owner can retry through the other API.
`relay/tests/security_test.cpp` checks identity, digest, key and expiry binding.
These controls cannot establish that a client generated its credential randomly
or that an enrolled owner controls the domain named by its URL.

### Replay and stale metadata

The owner credential is reusable and the protocol has no signed client sequence,
nonce or metadata version precondition. An old authorized registration can be
submitted again: it restores its old URL, name and version while advancing the
server revision and heartbeat. Monotonic timestamps and revisions record accepted
writes; they do not order client intent or prevent replay.

`relay/tests/run_http_contract.php` updates owner metadata, then replays the exact
earlier body with the original enrollment capability and checks that the old
metadata returns with a new revision. A separate heartbeat checks that the owner
can register without enrollment. This is an accepted limitation of the current
protocol. Someone who steals the raw owner credential can keep identities online
or change their public metadata. There is no credential rotation, revocation, ownership transfer or
lost-credential recovery endpoint. Enrollment expiry does not revoke an existing
owner credential. A future freshness or recovery protocol needs its own design.

### Malformed HTTP, JSON and field types

Boost.Beast bounds request headers and bodies to 8 KiB. Those limits do not cover a
chunk-size line: the parser leaves the line in the read buffer until its CRLF arrives,
so a chunk extension that never ends grew an unbounded buffer for as long as the
peer kept sending. A native test in `relay/tests/http_limits_test.cpp` reproduces
that growth to 1 MiB on an unbounded buffer. The API's request buffer and the database
client's response buffer are therefore capped at 16 KiB, which still holds a complete
8 KiB header block or one chunk-size line; past the cap the read fails and the request
gets `400`, or the database request gets `503`. An unterminated trailer block was
never unbounded: the parser charges trailer fields to the remaining header limit.

Each TLS connection serves one request and closes, and its deadline covers
handshake, reads, database work and response writes. JSON parsing bounds nesting to
eight levels; field validation checks object/string types, lengths, control
characters, public identity syntax, credential syntax and the HTTPS URL shape. SQL
binds registration values as parameters.

The HTTP contract exercises conflicting framing, oversized fixed/chunked bodies,
unterminated chunk extensions and trailers on an instance with a 10-second session
deadline, the largest valid registration sent chunked, pipelined requests, malformed
JSON bytes and wrong field types. The transport contract sends a database response
whose chunk extension never ends, and the release load smoke holds 32 such 4 MiB
requests against one API while it samples RSS. For malformed JSON, wrong field types
and the pipelined request, the HTTP contract's rejection checks compare the public
metadata/revision snapshot and require a fresh health request to succeed.
The framing and oversized-body cases check only the status and the error body.
None of the checks inspects the private owner row for every case.
Native security tests exercise malformed database envelopes, row types and values.
The fuzz target in `relay/tests/parser_fuzz.cpp` covers bounded JSON parsing,
registration validation and enrollment parsing; its corpus includes duplicate
keys. It does not fuzz the live HTTP parser.

A focused reproduction found that pinned nlohmann/json 3.12.0 accepts a valid
object followed by a raw NUL, even when another JSON value follows that byte: its
lexer treats NUL as end-of-input. The shared bounded parser rejects raw NUL bytes
before DOM parsing, after the size check, while preserving valid escaped Unicode
such as `\u0000`. Native regressions in `relay/tests/transport_test.cpp` cover
trailing and interior NULs, hidden suffix bytes, an escaped-NUL positive control
and size-limit precedence. The malformed-owner HTTP case checks wire rejection;
execution status comes from the corresponding native and HTTP contract runs.
The same parser reads database responses, so malformed upstream bytes must fail closed
rather than becoming a successful authoritative result.

JSON object duplicate keys are not rejected explicitly. The current nlohmann
parser retains the last occurrence, and validation operates on that resulting
object. A duplicate-key corpus seed does not establish a rejection policy or
equivalence with a proxy using a different parser. Duplicate enrollment HTTP
headers are a separate case: a first claim requires exactly one such header.

### Rate abuse and resource exhaustion

The API uses one token bucket per instance, fixed session capacity and deadlines.
The database pool has fixed connections and a queue with a limit. Rate exhaustion
answers `429`, a full queue `503`; both statuses include `Retry-After: 1`.
`/health` bypasses the request token bucket but still needs a session and TLS work.
The HTTP and transport contracts exercise rate exhaustion, pool saturation, waiting
requests, deadlines, slow requests and shutdown behavior.

The queue holds no session that was not already counted: a waiting request keeps the
session it came with, its parsed body of at most 8 KiB and a timer. With
`maximumSessions` at twice `connections` or more, connections and waiting requests
together take at most half of the sessions, so a slow or unreachable database cannot
fill the listener and close `/health` off. The API also starts with fewer sessions. Then
there is no queue, and the requests with the database can take more than half of the
sessions, up to all of them.

First come, first served bounds what one client can do to another: with 8 connections
and 24 places in the queue, the last in line waits for about three exchanges. A flood
that fills the queue has everybody else refused at once; the queue gives no fairness
between clients. A client that disconnects loses its place, unless it sent more bytes
behind its request in a TLS record of their own: the API reads the first of them and then
no longer watches the connection. A client can therefore leave requests behind that keep
their places. Each keeps its place until its turn comes, for half of its time at most.

A wait must not turn refusals into uncertain writes. It never takes more than half of
the request's time, and a request whose turn comes with less time left than an exchange
is estimated to take is refused. The estimate is the time that the last answer took.
After an exchange that had the estimated time and still timed out, no request that has
waited is sent until the database answers again, unless another connection got an answer
in the second half of that exchange. So one connection that hangs does not empty the
queue, and after a timeout without such an answer the database gets only writes that
have not waited. Requests refused in the queue never reach the database, and neither do
those that wait when the schema becomes incompatible or the registry stops.

The bucket is global to an API instance, not per owner or source address and not
coordinated across instances. One client can consume another client's allowance;
adding instances changes the aggregate allowance. Session admission saturation,
sustained hostile load, whole-host CPU/RSS and the constrained 24-hour soak remain
separate qualification work. Bounded state alone does not establish fair access
or denial-of-service resistance.

### Readiness and lost lookups

A readiness request waits for a connection like any other. One that fails on pool
capacity, its time budget, the database deadline or the transport answers `503` and
changes nothing else. Only an answer in which rqlite reports a migration record or
registry columns that differ from what the API serves closes registration and lookup,
also for the requests that wait for a connection at that moment. While they are
closed, one timer re-reads readiness once a second and reopens them after the first
compatible answer, and a generation counter keeps an answer read before a later
incompatible one from reopening them. Earlier, any failed `/ready` closed lookups
until another `/ready` succeeded: a client that finished its request just before the
session deadline, or eight concurrent lookups plus one `/ready`, took the registry out
of service.

`relay/tests/run_http_contract.php` checks that a readiness transport failure leaves
lookups open, that lookups and readiness wait while every connection is taken, that an
incompatible schema refuses the lookup in the queue too, and that lookups reopen
without a readiness request. `relay/tests/run_cluster_contract.php` checks lookups
after a minority heals. Stopping cancels the timer and any probe in flight; no test
checks that a stop during the startup schema loop or a probe wait ends the readiness
coroutine.

### Binary hardening

Release builds without sanitizers compile with `-fstack-protector-strong`,
`-fstack-clash-protection`, `-fcf-protection=full`, `_FORTIFY_SOURCE=3` and
`_GLIBCXX_ASSERTIONS`, and link with full RELRO. The inventory tool refuses an API
build that lacks one of them, at image capture and at verification
(`packages/baander-dev-registry/tests/RegistryInventoryTest.php`). OpenSSL is 3.5.9,
checked against its release SHA-256. The static OpenSSL build does not use
`-fcf-protection`, so Intel CET is not enforced when the binary runs.

### Stored URLs and actual outbound connections

A registration URL must be absolute HTTPS with a hostname, without user information
or a fragment. The registry stores and returns it; this path does not resolve the
hostname or fetch the resource. An attacker-supplied registration URL is therefore
not, by itself, a demonstrated registry SSRF path. HTTPS syntax also does not prove
that the destination is public or safe for a consumer to fetch. Consumers need
their own destination and rendering policy.

The API's database egress goes to configured rqlite origins. The transport requires
HTTPS, explicit CA trust, hostname verification, SNI, a client certificate/key and
Basic authentication. Optional `connectAddress` changes the connected IP while
retaining the configured TLS identity. Redirects are rejected, not followed.
Configuration and its DNS remain privileged inputs; this is not a public-address
allowlist. `relay/tests/run_transport_contract.php` checks certificates, hostname
binding, redirects, deadlines and reconnection with disposable TLS peers.

The API refuses to start unless the Basic password holds at least 256 bits by the
enrollment key's rule, measured on the bytes it sends: the password file of at most
256 bytes without one line ending. The inventory states the rule under
[Registry database login](cryptographic-inventory.md#registry-database-login), and
`relay/tests/run_http_contract.php` serves a lookup under a password of 64
hexadecimal digits and under base64 of 32 bytes, and requires a refused start below
the floor.

### TLS or quorum downgrade

Both API and database TLS contexts disable SSLv2/3 and TLS 1.0/1.1, and one cipher
list limits TLS 1.2 to ECDHE key exchange with AES-GCM or ChaCha20-Poly1305. Neither
side negotiates static-RSA key exchange, which has no forward secrecy, or a CBC
suite. The transport contract probes upstream legacy TLS rejection, a database peer
that offers only static-RSA suites, untrusted/expired certificates and hostname
mismatch. The HTTP contract refuses a TLS 1.2 client that offers only static-RSA
suites after the same client with an ECDHE suite connects. Neither contract
qualifies inbound legacy TLS negotiation; that listener setting has source evidence
until a dedicated probe is run. The inventory lists the suites and the source of the
key-exchange groups under
[Registry API and database TLS](cryptographic-inventory.md#registry-api-and-database-tls).

Both contexts set one key-exchange group list: the OpenSSL 3.5.9 default with the
hybrid group `X25519MLKEM768` made mandatory, first and in a tuple of its own. The
listener chooses the hybrid group whenever a client offers it, and the database client
offers it first with a key share. The list is a preference: a peer that lacks the
hybrid group negotiates `X25519` or another classical group from the default list. The
HTTP contract asserts the negotiated group with the pinned OpenSSL tool as client: the
hybrid group when offered, also behind `X25519`, each classical group alone under
TLS 1.3 and each curve under TLS 1.2. The transport contract runs the tool as the
database peer and asserts the hybrid group with a peer that offers it, `X25519` with a
peer that lacks it, and a completed request with a TLS 1.2 ECDHE peer. The cluster
contract asserts `X25519MLKEM768` on a voter's HTTP and Raft listeners with the tool as
client. That voter is the rqlite 10.5.1 release binary; the voter image is not probed
by a test.

Lookup and readiness request `level=linearizable`. Registration uses a transaction
on the unified endpoint with the same consistency level; it does not queue writes
or fall back to stale reads. Invalid results, lost quorum and uncertain upstream
outcomes produce `503`; the transport evicts the connection and does not replay
the uncertain write. A confirmed absent or offline identity gets `404`, which is
distinct from inability to obtain an authoritative answer.

`relay/tests/run_cluster_contract.php` checks partitions, minority refusal, majority
progress, loss of a quorum and recovery with persisted identities/revisions.
Local TLS forwarders emulate partitions; they do not establish regional network
or physical-failure behavior. The startup wrapper requires explicit new-node modes,
preserves persisted membership on restart and refuses manual peer recovery files.
Its container contracts are separate prior evidence unless rerun in the current
checkpoint. Quorum loss does not authorize reducing the configured voter set.

### Backup disclosure and recovery

The opt-in [backup worker](../../../relay/backup/registry_backup.py) streams snapshots
into age and spools only ciphertext. It holds public recipients, database backup
credentials and S3 upload credentials. Before every attempt it reads the recipients
file and accepts only post-quantum recipients: `age1pq1` (ML-KEM-768 with X25519) and
`age1tagpq1` (ML-KEM-768 with P-256, for hardware-held keys). Any other recipient, an
unreadable file or a file without recipients fails the attempt before a snapshot is
requested, and the status records the reason without quoting the file. age encrypts
to the checked lines, not to a second reading of the file. The private recovery
identity stays outside the worker. Snapshot transport verifies TLS and rejects nonbinary responses,
incomplete transfers and rqlite stream-error trailers before upload. The image's curl
offers the hybrid group `X25519MLKEM768` by default.

Every completed capture uses a distinct historical object key. The worker does not
delete objects or enable bucket-native versioning. A failed attempt preserves the
last successful capture time; a separate health invocation detects failed or stale
backups. Operators must also monitor a stopped or missing worker.

The disposable backup contract uses real age and rclone against authenticated TLS
object storage, encrypts to two post-quantum recipients and a hardware-type recipient,
requires a classical recipient added afterwards to stop the next attempt, then
decrypts separately with each identity and reuses the existing fresh-cluster
restore assertions. Wrong identities and altered ciphertext must fail before load.
Encryption protects confidentiality and ciphertext integrity, but anyone holding
the public recipient can create ciphertext; it does not authenticate the uploader.
Destination write permissions, trusted object selection and independently retained
recovery material remain operator responsibilities. The
[backup runbook](../../../relay/backup/README.md) documents these boundaries, and the
inventory lists the encryption and both transports under
[Registry backups](cryptographic-inventory.md#registry-backups).

## Remaining qualification and operational work

The shared enrollment key gives every verifier minting authority. A compromised
verifier can issue capabilities for unclaimed identities; existing ownership still
requires its credential unless database authority is also compromised. The current
configuration loads one key at startup and has no key identifier, overlapping-key
window or live rotation mechanism. Operators need a separately designed rotation
procedure; no such procedure is qualified here.

Live HTTP fuzzing, parser differentials, session admission saturation and inbound
legacy TLS probes remain open. Regional deployment, physical failure, constrained
resource soak, actual S3 destination qualification and measured recovery objectives
also remain open. Local binary and encrypted-object restore contracts do not
establish those operational guarantees. Use the
[release acceptance requirements](../../../relay/README.md#release-acceptance) for
deployment decisions and the corresponding run artifacts for execution evidence.
