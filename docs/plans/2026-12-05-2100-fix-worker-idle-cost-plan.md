---
title: Worker Idle Cost - Plan
type: fix
date: 2026-12-05
topic: worker-idle-cost
artifact_contract: ce-unified-plan/v1
product_contract_source: measured-idle-profile
execution: code
---

# Worker Idle Cost - Plan

## Goal Capsule

- **Objective:** A worker deployment whose queues are empty spends almost
  nothing: its supervisors stop rewriting the peer heartbeat file on every
  10 ms tick and prove liveness on a one-second heartbeat instead, the
  native execution manager blocks on its sockets instead of spinning at one
  kilohertz, the media worker asks PostgreSQL about work a quarter-second
  cadence instead of eighty times a second, and the shared IPC store moves
  to RAM so the churn that remains never reaches the SSD.
- **Means:** Five units. Heartbeat publishing becomes change-or-cadence
  (U0); the native daemon waits on `stream_select` at idle (U1); the media
  worker gates its database trio and authority check (U2); the supervisor
  loop drops to a 50 ms tick (U3, its planned peer-read gate cancelled as
  unnecessary after U0's measurement); the deployment lifecycle creates
  the IPC volume tmpfs-backed (U4).
- **Product authority:** The owner reviewed the measured idle profile and
  its two contract-touching decisions on 2026-12-05: the tmpfs-backed IPC
  volume was approved, and the preview instance's worker pair was stopped
  at the owner's request until this work lands (done the same evening).
- **Execution profile:** Local commits on `master`, each unit one commit,
  gates after each: the touched worker unit suites
  (`WorkerSupervisorRunnerTest`, `NativeExecutionDaemonTest`,
  `MediaWorkerRunnerTest`, `MediaWorkerRunnerDiscMenuTest`,
  `packages/baander-deployment`'s `WorkerLifecycleTest`), PHPStan on the
  changed paths, `composer check:imports`, and the tooling fixer for
  package files. Live re-measurement through the persistent instance's
  updater after each landing; the CI-image run of the touched integration
  suites after the last unit.
- **Stop conditions:**
  - Stop and ask if a unit would weaken a pinned guarantee: the peer-loss
    verdict must not fire before a five-second supervisor stall (the
    six-second staleness bound less one heartbeat interval), the 35 s
    drain deadline paths, the authority-loss detection the media worker's
    `assertActive` provides, or the tmpfs cap must never fail a write the
    old volume would have accepted.
  - Stop and ask if the qualification fixtures pin the created volume's
    options in a way that turns U4 into a protocol bump.
- **Open blockers:** None.

---

## Product Contract

### Summary

The idle profile measured on 2026-12-05, on the live persistent instance's
worker pair and on the preview instance's seven-hour pair: one worker pair
holds roughly five percent of a core at idle — each supervisor burns about
2.5 to 2.8 percent waking every 10 ms, the native execution manager spins
at one kilohertz for about 1.2 percent, the media worker polls for about
0.7 percent — and writes about 20 KB/s to the SSD, which is 1.7 GB per day
per pair, essentially all of it the peer heartbeat files being rewritten on
every supervisor tick into a Docker volume backed by the host disk. The
media worker's polling also keeps the database side busy: about eighty
PostgreSQL roundtrips per second at idle, and the preview project's pooler
measured at 6.14 percent CPU with its postgres at 2.24 percent on a quiet
host. The scheduler child, which the idle cost was first guessed to be,
measured at 0.2 percent with read-only claims at idle and stays as it is.

### Problem Frame

The worker stack re-derives its world on a fixed fast clock regardless of
quiet: the supervisor proves it is alive by rewriting a heartbeat file a
hundred times a second, the native manager proves it is listening by
waking a thousand times a second, and the media worker proves work exists
by asking three tables and an authority view twenty times a second. None
of these rates is a product promise — the promises are the six-second peer
staleness bound, the lease windows, slot-fair job pickup and bounded
drains — and each rate can fall one to two orders of magnitude below its
current value while keeping every promise. The one storage decision the
churn exposes is the IPC store's medium: the heartbeat, sample and ledger
files are per-boot ephemeral by design and never need the disk.

### Decisions

1. **Heartbeat cadence, U0.** `WorkerPeerHandshake::publish` publishes
   when the payload changes (epoch, ready, draining) or when the last
   publish is older than one second — one sixth of the six-second
   staleness bound, so a peer-loss verdict still requires a supervisor
   stall beyond five seconds, as before within the bound's own rounding.
   The drain flag is a payload change, so a draining unit is seen within
   one tick, exactly as now.
2. **Native idle wait, U1.** The native daemon keeps its one-millisecond
   cadence only while commands run (their output streaming is the product
   path); with no attempt running it blocks in `stream_select` over the
   listen socket, its peers' read and write interests, bounded by the
   nearest peer deadline. A signal interrupts the select; the loop
   re-checks its stop flag, as `usleep` allowed.
3. **Media poll gating, U2.** The 50 ms loop keeps reaping children,
   reading slot channels and granting slots every iteration; the three
   `pending` queries run on a 250 ms cadence while a slot is free (reset
   to immediate when a child exits or a slot returns), and the authority
   check runs on a one-second cadence. Job pickup latency moves from at
   most 50 ms to at most about 300 ms; jobs run for minutes and the
   enqueue path already spans a request, so the owner-facing latency does
   not change measurably.
4. **Supervisor tick trim, U3.** The supervisor loop moves from 10 ms to
   50 ms; nothing the tick owns has a deadline inside a quarter-second.
   The peer `ready` check keeps reading every tick: after U0 removed the
   publish-side churn the read is four page-cache syscalls per tick, and
   the read-gate the plan first carried would have weakened the
   observer-stall freshness probe, so it is cancelled as unnecessary and
   the tick trim carries the unit.
5. **RAM-backed IPC store, U4, the owner's decision.** The deployment
   lifecycle creates the shared IPC volume with the local driver's tmpfs
   options (`--opt type=tmpfs --opt device=tmpfs --opt o=size=16m`). The
   volume keeps its name, its sharing between both units, its per-boot
   lifecycle and its ledger cleanup; the existing `ipc-initialize`
   container still sets the owner and mode (tmpfs mounts start root-owned)
   and keeps its role as the operator measurement step. Contents are
   bounded well below the cap (heartbeats, one socket, a ledger, samples),
   and a cap breach fails a supervisor write exactly as a full volume
   would today — through the same drain path.
6. **Kept, measured not changed.** The scheduler's one-second recovery and
   relay passes (dispatch latency of a due minute is the product's
   promise, and the claims commit nothing at idle); the lease renewal
   cadence with its per-renewal short-lived agent process (the six-second
   renew-ahead margin is the authority's survival bound; loosening it
   narrows a protocol contract); the messenger and outbox consumers'
   one-second polls; the one-second resource sample stream, which costs
   only RAM after U4.

### Guarantees

- **Peer-loss convergence.** A unit declares its peer lost from the
  heartbeat's timestamp, never from a missing re-read; U3's read gate
  validates cached content against the live clock, and U0's cadence keeps
  the loss verdict behind a stall of more than five seconds.
- **Drain bounds.** Nothing in this plan touches the 35 s drain deadline,
  the drain flag's immediate publication (a payload change), or the
  containment acknowledgments.
- **Media fairness.** The interleave of video, disc-menu and audio claims,
  the slot generation handshake and the parked-menu protocol are
  untouched; only the frequency of asking for work changes.
- **Native command semantics.** The request-reply protocol, its deadline
  and output-byte bounds, the poison conditions and the client generation
  rules are untouched; U1 changes only how the daemon waits for the next
  thing to do.

### Non-Goals

- No change to lease TTLs, renew-ahead margins, or the lease agent's
  process isolation.
- No change to the scheduler's dispatch cadence or the messenger
  transports.
- No redesign of the worker admission protocol, the peer handshake's
  identity checks, or the autoscaling contracts.
- No worker behavior change under load: cadences gate only idle asking,
  and every event that creates work (child exit, slot return, epoch
  change, drain) resets its gate to immediate.

---

## Units

### U0 - Heartbeat change-or-cadence publishing

`WorkerPeerHandshake` tracks the last published payload (everything but
`time`) and the last publish time; `publish` writes when the payload
differs or the last write is at least `HEARTBEAT_INTERVAL_SECONDS = 1.0`
old, derived from `STALE_AFTER_SECONDS` at one sixth. The first publish
always goes out. The payload comparison treats the profile JSON, epoch,
ready and draining as the payload; `time` refreshes only through the
cadence. Result at idle: about 200 heartbeat writes per second per pair
become about two, plus the state transitions that must be immediate.
Supervisor syscall churn falls by the same factor.

### U1 - Native execution manager blocks at idle

`NativeExecutionDaemon::run` computes its wait from its own state: running
attempts keep the 1 ms `usleep` (the command streaming path); with none,
it builds the select sets — the server socket, peers awaiting input,
peers with output to send — and blocks up to the nearest peer deadline,
capped at 500 ms. `stream_select` returning false (a signal) re-enters the
loop, which checks the stop flag and continues; poison conditions and the
drain path are unchanged. A blocked peer that stops reading now waits for
writability instead of retrying a nonblocking write a thousand times per
second.

### U2 - Media worker poll gating

`MediaWorkerRunner::run` keeps its 50 ms reap/channel/grant iterations.
The three `pending` queries and `assertActive` move behind cadence gates —
`pending` every 250 ms while the relevant slot is free, `assertActive`
every 1 s — with the `pending` gate reset to immediate whenever a child
exit or a slot return makes work admissible. Both intervals are constructor
parameters so tests can shrink them. protocols are untouched. Idle database roundtrips fall from about eighty
per second to about twelve, plus the one-per-second authority check; the
claim, launch and slot protocols are untouched.

### U3 - Supervisor tick trim

`WorkerSupervisorRunner`'s loop sleeps 50 ms per iteration instead of
10 ms; nothing the tick owns has a deadline inside a quarter-second
(restart policies are 30 s, lease renew-ahead margins are seconds, the
drain deadline is 35 s). The peer `ready` check keeps reading every tick:
after U0 removed the publish-side churn, the read is four page-cache
syscalls per tick, and a measured replay of the cached-read design showed
the one behavior it would weaken - the observer-stall freshness probe,
which republishes within the read window to pin that a stale observation
rejects a fresher heartbeat - is exactly the byte-level race the cache
would swallow. The read gate is cancelled as unnecessary; the tick trim
carries the unit. The admission gate, failure sweep and drain checks run
at the new tick rate unchanged.

### U4 - The IPC store moves to RAM (owner's decision)

`Workers\Lifecycle::prepare` passes the local driver's tmpfs options into
the ledgered `volume create` for the IPC store; the mount line, the
containment expectations, the manifest fields and the per-boot naming are
unchanged. The `ipc-initialize` container keeps setting owner, group and
mode (tmpfs mounts start root-owned) and keeps its measurement role. The
cap is 16 MB against contents measured in kilobytes; a breach surfaces
through the same write-failure drain as a full volume today. The tooling
fixer runs on the package change, and `WorkerLifecycleTest`'s pins move
with the new arguments.

---

## Measurement and Falsification

The profile above is reproducible: per-process CPU from two
`/proc/<pid>/stat` samples ten seconds apart inside each unit container,
heartbeat churn from the `control.json`/`execution.json` mtimes in the IPC
store, and sustained writes from the pair's `docker stats` block counters
(two containers six minutes old held 6.15 and 5.57 MB; the seven-hour pair
held 155 and 137 MB). After each unit lands, the persistent instance's
updater picks it up and the same probes re-measure. The plan is falsified
— the unit did not deliver its mechanism — if a landed unit leaves its
probe above a quarter of its baseline value. The units are independent;
each keeps its own before-and-after pair.

## Deliverables

- One commit per unit on `master`, pushed to both remotes.
- `ROADMAP.md` checkpoint with the per-unit before-and-after probes.
- The preview instance's worker pair stays stopped until its worktree
  updates; the persistent instance's pair keeps running and is the live
  measurement target.
