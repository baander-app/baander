---
title: Log Agent Idle Cost - Plan
type: fix
date: 2026-12-05
topic: log-agent-idle-cost
artifact_contract: ce-unified-plan/v1
product_contract_source: measured-idle-profile
execution: code
---

# Log Agent Idle Cost - Plan

## Goal Capsule

- **Objective:** A log agent whose host is quiet spends almost nothing: it holds one
  near-silent Docker event stream and one followed log stream per admitted
  container instead of polling the daemon about fourteen times a second, it
  re-reads a file root only when the directory tree changed, and it writes to its
  index only when something actually moved or to prove it is alive.
- **Means:** Four units. A heartbeat replaces the every-source timestamp sweep
  (U1); loop and per-source trims remove the remaining per-cycle waste (U2);
  discovery walks are gated by directory mtimes while known files keep their
  per-cycle read (U3); Docker collection becomes streamed — followed log tails
  and a followed event window with a slow authoritative container list (U4).
- **Product authority:** The owner reviewed the measured idle profile and chose
  all four units on 2026-12-05; the one-second cycle was chosen earlier the same
  day.
- **Execution profile:** Local commits on `master`, each unit one commit, gates
  after each: `tests/Integration/LogAgentTest.php` and the LogViewer unit suites,
  PHPStan on the changed paths, `composer check:imports`; the CI-image run of
  `LogAgentTest` after the last unit. The measured profile that justifies each
  unit is recorded in `ROADMAP.md` under the 2026-12-05 log agent entries.
- **Stop conditions:**
  - Stop and ask if a unit would weaken a pinned guarantee: the uncertain-replay
    marking after a broken session, the final collection's completeness proof,
    the boundary dedupe of identical timestamps, symlink defense in file roots,
    or the per-cycle impossible-budget suspension.
  - Stop and ask if the follow-stream session cannot bound a tick with a silent
    stream; do not lengthen the cycle to compensate.
- **Open blockers:** None.

---

## Product Contract

### Summary

The idle profile measured on 2026-12-05, on the live persistent instance
(197 sources, 77 of them containers from worker churn, about 120 file sources)
and on a harness mirroring it: the agent spends 1.4 to 1.6 percent of a core at
idle — roughly 9 ms per cycle re-reading unchanged file roots and 5 ms polling
Docker (fourteen requests per second, each log-tail poll making the daemon
re-open the container's json log); it writes about 34 KB/s of index pages at
idle because every source row is rewritten every 30 s to refresh liveness
timestamps; its three PHP processes hold about 152 MB, plus a transient 56 MB
process per retirement checkpoint. Memory is accepted as the Swoole and SQLite
baseline; the other three costs are removed.

### Problem Frame

The collector is a poller: every cycle it re-derives the whole world — the
container list, every container's log delta, every file root's inventory, every
source row's liveness — to discover that nothing happened. The previous round
removed the redundant work inside each poll (the whole-index channel scan, the
inspect storm, the row churn); the polls themselves remain. This plan replaces
polling with streams where Docker can push, gates the one remaining sweep that
cannot push (file discovery) on the signal a filesystem does provide (directory
mtimes), and turns the liveness rewrite into one heartbeat row.

### Decisions

- **D1 (owner, 2026-12-05):** Implement all four units.
- **D2 (owner, 2026-12-05, earlier round):** One collection cycle per second.

### Non-Goals

- No change to the read protocol (`AgentProtocol`), the query side of
  `LogIndex`, or the web viewer.
- No new configuration surface beyond what a unit's text names.
- No memory diet: the 152 MB baseline is Swoole, PHP and SQLite; nothing
  pathological was measured at idle.

---

## Units

### U0 — The cap treadmill (landed first; the owner's live observation promoted it)

`docker stats` on the two preview instances showed roughly 900 GB written
each. Measurement on the live instance: its collector wrote 95 MB/s while
ingesting 2 records per second, against a 1 GiB index pinned exactly at
its byte cap with no free pages. The cause is in `pruneToSize`: whenever
the budget is exceeded, every cycle ran four delete batches, each wrapped
in a full-text merge, an incremental vacuum and two truncating WAL
checkpoints — and threw a suspension that the loop swallowed, forever. A
local harness reproduces it (300 MB index at a 256 MB cap, one line per
second): tick median 297 ms, 25 % of a core, 59 MB/s written, 80 MB/s
read, never converging.

The fix: the budget is met by compaction first — freed pages return
before any retained record is deleted, so a file over budget from its own
backlog shrinks without discarding history; deletion then removes what
the overshoot needs (bounded to 256 rows per pass), full-text compaction
runs inside a pass only when the overshoot is a large share of the budget
(else the sweep's `compact()` owns it — a merge on a live-size index
costs more than a cycle of deleted records), and a blocked reader still
suspends ingestion through the truncating checkpoint's failure. The
retention sweep runs `compact()` once a minute: truncate, deep merge,
deep vacuum. The harness after the fix converges to the cap in about
twenty cycles and then writes 0.1 to 0.4 MB per cycle with 2 to 6 ms
ticks; a new `LogIndexTest` case pins that a file over budget from freed
pages compacts without deleting retained records.

### U1 — Heartbeat, not timestamp sweep

`source()` today rewrites every source row every 30 s because
`lastAttemptAt`/`lastCollectedAt` are stamped per call. Only the daemon
collector row needs that cadence: it is the one row whose advancing timestamp
proves the collector is alive, in the ready state and in the gap state alike.
Other rows are rewritten on material change only; their liveness is already
evidenced by their checkpoints and by the heartbeat row. The TTL becomes a
constructor parameter so a test can observe the heartbeat without a 30 s sleep.

- The daemon-ready and daemon-gap calls in `containers()` pass the heartbeat
  flag; every other `source()` call does not.
- A test pins: at a sub-second TTL the daemon row advances while an unchanged
  container or file row does not.

### U2 — Loop and per-source trims

- The checkpoint spool is polled every 250 ms instead of 100 ms; retirement
  latency stays bounded well inside the checkpoint curl budget (5 s deadline,
  6 s curl).
- The retention-time prune runs once a minute; the per-cycle byte-budget check
  stays per cycle and switches to the index's own limit
  (`LogIndex::maxStorageBytes()`), which preserves the pinned per-cycle
  suspension on an impossible budget.
- `readableOrigin` proves readability with `is_readable` after a per-path
  stat-cache clear instead of opening and reading one byte per source per
  cycle.

### U3 — Discovery walks gated by directory mtimes

`files()` splits into discovery and processing. Discovery enumerates a root
only when the root or any directory under it changed mtime since the last
walk — create, unlink and rename all change a parent directory's mtime, so
availability flips and new files are still observed on the next cycle.
Processing runs every cycle over the remembered inventory: each plain file is
read from its checkpoint and each archive's signature is checked, unchanged
from today, so grace flushes, archive re-imports and member removal stay
immediate. The remembered set of directory mtimes is the gate; a changed tree
rebuilds the inventory. A missing root follows the existing missing-root path
on the next cycle.

### U4 — Streamed Docker collection (resequenced behind U5)

- Each admitted container holds one `/logs?follow=1&since=<cursor>` stream
  across cycles. A cycle drains what arrived within a short read window and
  processes it through the existing record, boundary and checkpoint machinery;
  a silent stream costs one short-timed read, not a request. The stream ends
  only when the daemon closes it — the container stopped or the daemon went
  away — and the existing reconnect path (checkpoint cursor, uncertain replay
  marking) takes over on the next cycle.
- The event window becomes one followed `/events?since=<cursor>` stream; the
  per-cycle `until`-bounded request disappears. Lifecycle events keep
  invalidating cached inspects and maintaining the id set.
- The container list runs once a minute as the authoritative reconciliation;
  events maintain the id set between lists.
- The final collection drains the followed stream until the daemon closes it
  or the deadline expires; completeness keeps today's meaning.
- The integration fixtures grow a streaming daemon mode so the pinned
  behaviors (replay after reconnect, boundary dedupe, backlog budget, final
  completeness, generation change on start events) are re-proven against
  streams, not just bounded windows.

Landed 2026-12-05. Each admitted container holds one followed
`/logs?follow=1&since=<cursor>` stream whose silent window costs one
short-timed read (a 50 ms read timeout turns an expired window into an
empty chunk that keeps the connection open); the event window became one
followed `/events` stream whose cursor advances per event; the container
list runs once a minute as the authoritative reconciliation, with the
event stream maintaining the id set between lists. The steady-cycle test
pins the count: three cycles issue one list, one event stream, one log
stream and one inspect — and a record appended behind the stream arrives
without a new request. A followed stream's drain uncovered a real gap the
bounded window had hidden: DockerRecords held every stream's newest line
back for a possible exception continuation, and only an EOF flushed it,
so a follower's last record would wait forever — the drain now settles
that line at each window's end, exactly as the bounded EOF once did, and
a continuation in a later drain stands alone as the old cycle boundary
already made it. The fixture daemon answers /logs without follow as a
bounded body and closes it when the stop file exists, so the backlog
budget and final-collection pins still run against bounded answers; the
boundary verification moved to the drain that settles after an
uncertain reconnect, since a continuing stream never re-delivers the
checkpoint window on its own.

### U5 — RAM-first retention with spill (the owner's SSD direction, 2026-12-05)

The owner set the policy: be much friendlier to SSDs, which wear on
writes; deployments with 8 GB or more reserve 500 MB of in-memory logging,
smaller ones turn it off. Two facts make the tier safe. The agent sees the
host's real memory (`/proc/meminfo` is not namespaced; this host reports
65.7 GB inside the container). And the index is a derived cache, not the
source of truth: dockerd's logging preset keeps 250 MB per container
(`local`, 50 MB x 5), boot-dir files are durable, and a restart already
re-collects from persisted cursors with uncertain/gap marking — so RAM
loss on restart costs the same honesty the collector writes today.

The owner chose the spill-only durability model (2026-12-05):

- Records append into a hot in-memory index — rows, payloads and the
  trigram full-text index in RAM, the class's existing `:memory:` mode —
  and the SSD sees nothing for a record while it fits the tier.
- When the hot tier approaches its budget, the retention sweep moves the
  oldest hot records to the disk index in one bounded transaction and
  flushes the hot checkpoints in the same pass; a restart re-reads up to
  one sweep's worth of logs from the sources, well inside dockerd's
  rotation window.
- Source rows stay on disk, written as today: material changes, the
  heartbeat row, event-sourced cursors. The hot tier mirrors them for the
  per-record checkpoint updates, which stay in RAM until the spill.
- Queries merge hot and cold the way the federated viewer merges nodes:
  each tier pages with its own cursor position, merged by timestamp and
  record id, with both positions carried in the cursor.
- Sizing: `memoryRetentionBytes` in the agent configuration, absent
  meaning the rule itself — host memory of 8 GB or more reserves 500 MB,
  less than that leaves the feature off; an explicit value pins it.
- The disk budget (`maxStorageBytes`) keeps governing the cold tier, so
  U0's bounded compaction is the spill's landing zone.

Acceptance for U5: the idle harness on a capped shape with the tier on
shows record writes to the SSD at ~zero while the retained volume fits
the tier, the spill moving batches once per sweep when it does not; a
restart re-ingests from the flushed cursors with the existing uncertain
marking; `LogIndexTest` gains cases for the spill, the merged cursor and
the auto rule; the full `LogAgentTest` suite still passes.

Landed 2026-12-05, with one decision the design forced: RAM is
per-process, and the query server and collector were separate processes
sharing only the disk file, so merged queries required either one process
or a private socket protocol. The owner chose one process — the collector
runs as a 250 ms timer in the HTTP worker, its stream and file reads
coroutine-scheduled (`hook_flags` names the families), and the read
protocol answers from the shared index instead of a per-request read-only
connection. The measured shape: while the tier fits, the disk index stays
at its 0.2 MB schema floor with thousands of records resident in memory;
a sweep over budget lands one bounded transaction — about 2000 records
grew the disk store by roughly 35 MB including the trigram index, once
per sweep, with every mirrored checkpoint flushed in the same commit. The
host's `/proc/self/io` does not attribute buffered writes to a process
(a 10 MB fwrite control registered zero), so the harness evidence is
file sizes, not write counters. A paged walk over 20,000 records across
10 spills delivered every record exactly once: 40 pages, no duplicates,
no losses — the walk resumes by `(timestamp, id)`, coordinates a record
keeps when it spills, and the disk tier is never marked exhausted
because a spill can land records inside a live walk's remaining window.

### U6 — Row-only records: drop the duplicated payload column (the owner's "reduce the size it writes", 2026-12-05)

The owner watched the fixed agent's ingestion windows still flush at
12 MB/s and asked to improve the compression or reduce the size written.
Measurement of the newest 200 live records attributed the bulk: the
`payload` column duplicated the whole record JSON — 1363 bytes average
against 868 bytes for every real column combined (raw 494, message 144,
context 159, extra 71), 61 percent of stored record text. Dropping the
duplicate and reconstructing the record from its columns at read time is
lossless and beats any compression: nothing is encoded that must be
decoded per query, and the trigram full-text index shrinks with its
content tables.

- The `logs` table drops `payload` and gains `format` (at most a few
  bytes; previously buried in the duplicate). Writes store the fifteen
  normalizer fields as columns only.
- `recordFromRow()` reconstructs the record for `detail()` and
  `querySnapshot()`; the SQL sandbox keeps building its own scratch
  table from record arrays, untouched.
- A stale-schema index (no `format` column) is a derived cache, so the
  constructor unlinks it and the sources re-ingest into a fresh one —
  no migration fallback, per the pre-release policy.
- The retention sweep's full-text merge now runs only after deletions:
  without tombstones SQLite's automerge already consolidates
  insert-driven segments, and the unconditional merge was rewriting
  pages every sweep as part of the flush burst.

Measured density: the same 303 MB seeded index holds 105,001 records
where the payload schema held 55,001 — 1.9x. Acceptance: `LogIndexTest`
pins the reconstruction through the existing detail and query cases plus
a stale-schema rebuild case; the unit suites and PHPStan pass on the
row-only tree, and the full integration suite keeps its CI-image
checkpoint.

---

## Acceptance

- The steady-cycle integration test still passes: a quiet cycle issues no
  identity re-verification, no re-inspect and no index writes; after U4 it
  additionally pins that a quiet cycle issues no log-tail request and no event
  window request — the daemon request counter shows only the periodic list.
- The idle harness, rerun after each unit on the live-mirrored shape, shows:
  after U1 idle disk writes below 1 KB/s outside the sweep; after U3 the
  enumeration cost is gone from the file-side cycle, which measured 8.9 ms
  down to 7.6 ms at 102 files — the remainder is per-file tail reading, the
  product's latency guarantee, and the plan's original projection of a
  halving was wrong; after U4 fewer than one Docker request per second at
  idle — measured as one request per endpoint across three cycles in the
  steady-cycle test, with the followed streams held open; after U5 record
  writes at ~zero while retention fits the tier;
  after U6 each ingested record costs the SSD roughly half the bytes
  (1.9x measured density on the seeded shape, the duplicate's live share
  was 61 percent).
- The full `LogAgentTest` suite, in the CI image, passes after the last unit.
- `ROADMAP.md` records each unit with its verification checkpoint.
