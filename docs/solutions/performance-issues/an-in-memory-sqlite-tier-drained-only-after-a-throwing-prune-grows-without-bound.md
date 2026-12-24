---
title: The log agent's in-memory SQLite tier grew without bound because its only drain ran after a prune that throws
date: 2026-12-13
category: performance-issues
module: Log agent (LogIndex in-memory tier)
problem_type: performance_issue
component: infrastructure
related_components: [database, observability]
symptoms:
  - "A preview's log agent grew linearly with log volume, from 838 MB at 3 min uptime to 7094 MB at 48 min, while the persistent instance's agent stayed near 150 MB"
  - "Resident memory passed PHP's 512M memory_limit many times over, so the growth was native SQLite memory and not the Zend heap"
  - "The agent's stderr repeated 'Log collector cycle failed.' 1427 times and never named the exception"
  - "Per-source checkpoints ran far ahead of the newest sequence on disk, for example app 628082 against 217063"
root_cause: logic_error
resolution_type: code_fix
severity: high
framework_version: "php 8.5 SQLite3; the FTS5 merge was measured on host SQLite 3.54.1 and in the CI image on SQLite 3.46.1"
last_updated: 2026-12-23
tags: [log-agent, sqlite, in-memory-database, fts5, backpressure, memory-growth, retention, freelist]
---

# The log agent's in-memory SQLite tier grew without bound because its only drain ran after a prune that throws

## Problem

The log agent (`bin/log-agent.php`) writes new records into an in-memory SQLite database, `LogIndex::$hot`, whose budget `AgentConfiguration::memoryRetentionBytes()` sets to 500 MB on hosts with at least 8 GiB. Nothing enforced that budget when a record was inserted. The tier's only drain was the spill in `LogIndex::compact()`, and `Collector::tick()` called `compact()` once a minute, after `prune()` returned. While the disk index was over its 1 GiB byte budget, `prune()` threw on every sweep, the spill never ran, and the tier kept every new record in memory until the host ran short of memory.

## Symptoms

- A preview's agent went from 838 MB at 3 min uptime to 7094 MB at 48 min (about 8.3 GB/h); a second preview's went from 640 MB to 5610 MB. Both grew linearly from 3 to 48 min. The persistent instance's agent stayed flat at about 150 MB. The previews that grew were running browser-test playback, which writes nginx segment logs.
- Another session's preview agent reached 17.8 GB, and the host ran out of memory at 12:53 CET; restarting the agent container was the only relief, and each restarted agent regrew (session history).
- Resident memory far exceeded PHP's 512M `memory_limit`. SQLite allocates its pages outside the Zend heap, so `memory_limit` never stopped it.
- The agent's stderr held 1427 lines of `Log collector cycle failed.`, the catch-all in the `bin/log-agent.php` timer callback, which does not print the exception. No spill ran for 45 minutes.

## What Didn't Work

- **Reading the growth as a leak.** The first hypothesis was a per-record reference held somewhere in the ingest path. What separated a retained tier from a leak was the agent's own state: each source's checkpoint sequence ran far ahead of the newest sequence on disk (app 628082 against 217063, nginx 242020 against 97510, gateway 241842 against 97332). About 700k records existed only in memory, roughly 10 KB each. A copy of the disk index then showed `prune()` throwing after freeing 2 MB.
- **Bounding the tier by `PRAGMA page_count`.** An in-memory database puts freed pages on its freelist for reuse, and `page_count` never falls. A bound on `page_count` stays tripped after a spill. The bound has to count `page_count - freelist_count` (`LogIndex::hotUsedBytes()`). It also subtracts the empty schema's pages, measured at construction, because tests run with budgets smaller than the schema.
- **Trusting a row delete to free the full-text pages.** The tier carries an external-content FTS5 trigram index. Deleting a row writes tombstones into a new segment beside the postings they cancel, and FTS5 frees both only when a merge writes the oldest segment. A code review measured what that did to the first version of the fix. At a 32 MB budget, records accepted per sweep fell 12234, 2450, 531, 391 … 99. At 1 MB with high-entropy text the tier ended empty of rows yet over budget, and every append was refused for good.
- **Spilling before a retiring container's final collection.** A full tier refused the final drain of a stopping container, and `CheckpointExchange` reported "Final collection failed; a collection gap remains." Running the spill first does not fit: `compact()` took 20 to 28 s per sweep at the 500 MB default, against the final collection's deadline (`Collector::tick()` defaults it to 5 s, and `CheckpointExchange::request()` accepts at most 10 s).

## Solution

Three changes in `src/Shared/Infrastructure/LogViewer/LogIndex.php` and `src/Shared/Infrastructure/LogViewer/Agent/Collector.php`:

1. `LogIndex::appendHot()` refuses a record with `LogStorageLimitException` once the tier's used bytes, less the schema's, exceed the budget. The collector already catches that exception per container and per file and leaves each checkpoint on the last accepted record, so collection pauses and re-reads from there after the next spill.
2. `LogIndex::mergeHotIndex()` runs a negative FTS5 merge on the tier after the spill and after `prune()` deletes tier rows:

   ```php
   $this->execute("INSERT INTO logs_fts(logs_fts,rank) VALUES('merge',:pages)", ['pages' => -2048], $this->hot);
   ```

   A negative page count first moves every segment onto one level, so the merge output is the oldest segment and the tombstones drop with their postings. When 2048 pages do not finish the merge, automerge completes it as later inserts flush. At the 500 MB budget, records accepted per sweep went 243129, 60840, 61028, 61566 with the merge, against 243130, 48819, 8110, 6408 without it. The merge took 0.09 to 0.11 s.

   This part was replaced on 2026-12-23, because the same merge on the disk index made it rewrite itself without end. Each negative merge raised the index's level count, up to 65, and FTS5's automerge does work in proportion to that count, so every second commit rewrote about 80 MB. A preview's agent at its 1 GiB limit wrote 1,728 GB in 16 h. `RecordBlocks` now splits the full-text index by arrival into tables, and retention and spills drop a whole table, which returns its pages to the freelist without a merge.
3. `LogIndex::pastMemoryBudget()` lifts the budget for the duration of a closure, and `Collector::tick()` runs a retiring container's final collection inside it. The final collection's deadline and `FileRecordReader`'s 8 MiB read cap (`maxReadBytes`) bound the overshoot, and the next retention sweep spills it. Those two bounds hold per container, not across a run of retirements while the disk stays over budget and no spill can drain them, so since `2b73c1237` the lifted budget stops at a 64 MiB headroom (`finalCollectionHeadroomBytes`); past it the final collection is refused and reported as a collection gap.

The tests that hold each part, in `tests/Unit/Shared/Infrastructure/LogViewer/LogIndexTest.php`: `testTheInMemoryTierRefusesRecordsPastItsBudgetUntilASpillMakesRoom`, `testEverySpillReadmitsASteadyShareOfTheInMemoryTier`, `testPruningTheInMemoryTierFreesItsFullTextPages` and `testAFinalCollectionWritesPastTheInMemoryBudgetOnlyWhileItRuns`. In `tests/Integration/LogAgentTest.php`, `testAFinalCollectionDrainsARetiringServiceWhileTheInMemoryTierIsFull` drives a final `Collector::tick()` against a full tier.

## Why This Works

The budget was enforced only by the drain, and the drain sat behind a step that can fail. `Collector::tick()` runs `prune()` and then `compact()` inside the same retention sweep. `prune()` deletes old disk rows through `pruneTier()`, which calls `pruneToSize()` while the disk index is over its byte budget. `pruneToSize()` makes one bounded pass and throws `LogStorageLimitException` when the index is still over, so `compact()` never ran. The refusal at insert moves the bound to the place every record passes. The tier then stops growing even when the sweep fails, and the collector's existing checkpoint handling turns the refusal into backpressure instead of loss. The refusal lifts once a spill or prune has freed space, because the bound counts used pages and the full-text pages leave with their records; without both, the bound would trip once and stay tripped.

## Prevention

- Enforce a memory or storage budget where data enters, not only in the job that drains it. A drain that runs after another step inherits every failure of that step.
- Measure an SQLite database's live size as `page_count - freelist_count`. `page_count` alone is a high-water mark, in memory and on disk alike until a vacuum.
- Do not reclaim space inside one FTS5 index that also takes new rows. A delete writes tombstones, and only a merge into the oldest segment, which rewrites the index, drops them with their postings. Split the index into tables that expire as a whole, and drop the table. `testAStoreAtItsBudgetWritesInProportionToWhatItTakesIn` bounds the bytes written per byte taken in.
- Measure what a storage limit costs to hold: `write_bytes` in `/proc/<pid>/io` showed the endless rewriting at once, while the index file kept its size.
- When native memory grows past `memory_limit`, compare the agent's checkpoints with what reached disk before hunting a leak: records that were accepted but never persisted sit in a tier, not in a lost reference.
- Log the exception class and message in a loop's failure line. Since `470d106b8` the "Log collector cycle failed." line carries both, cut to 1024 bytes; without them, 1427 repeats of the line never named this cause.
- Since the same commit, a file or archive the tier refuses reports `catching_up` with the refusal issue, because its checkpoint stays on the last accepted record and the next read resumes there. It no longer stays `gap` through every later update. A refused container still reconnects as `gap`, since its history is uncertain. `LogAgentTest` holds the per-file, per-archive and per-container refusals and the cycle line.
- Run each step of a maintenance sweep whatever the others did, and rethrow the first failure. Since `8f0a63913`, `Collector` runs `prune()`, `compact()` and `pruneToSize()` each in its own `try`; `prune()` runs the tier's time retention in a `finally` after the disk prune, and `compact()` spills only while the disk store is within its budget, so a full tier waits and is readmitted once the disk has room. A final collection skips maintenance, for the deadline reason above. This closed the 2026-12-14 open item: collection no longer stays paused while `prune()` keeps throwing.
- Measure the spill's trigger the way the insert-time refusal measures the tier. Until `90979de7b` the spill read `page_count`, so once that high-water mark passed the budget every sweep spilled; it now reads the live pages (`hotUsedBytes()` less the schema's). `page_count` stays the reported footprint and levels off. `testACompactWithoutNewRecordsSpillsNothing` and `testTheTiersFootprintLevelsOffOverFillAndCompactCycles` hold both points. Spilling only past the budget was itself wrong, as the group's code review found: the insert-time refusal fires at the same threshold, so every fill refused records until the next sweep, and a refused Docker session reconnects as uncertain. Since `2b73c1237` a sweep spills once the live pages pass seven eighths of the budget, down to three quarters, and the tier refuses only past the full budget (`testATierPastSevenEighthsOfItsBudgetSpillsBeforeItRefuses`).
- A spill that moves only part of a tier must carry each source's checkpoint as of the last record it copied. The source's leading checkpoint also covers records still in memory, so a restart that resumed from it skipped them; that was the one-off report of disk checkpoints dated after the last spilled record. Since `4bd72c5be` the spill copies in arrival order (`ORDER BY seq`) and deletes exactly what it copied, keeps each record's checkpoint in a tier-only `record_checkpoints` table whose rows an `AFTER DELETE ON logs` trigger removes, and writes the leading checkpoint only once the tier holds none of that source's records. `testAPartialSpillCarriesTheCheckpointOfItsLastRecord`, `testASpillKeepsEachSourcesCheckpointBehindItsOwnRecords` and `testARestartReadsAgainTheFileRecordsThatNeverSpilled` hold it.
- A per-record checkpoint is only as exact as every field a resume compares. `4bd72c5be` claimed a restart re-reads only the unspilled records, up to the tier budget; the group's code review showed otherwise with probe tests. A Docker record's checkpoint was its batch watermark, which fell back to 1970 when a chunk ended mid-frame, so a restart after a partial spill asked the daemon for `since=0` and stored the container's retained log again (1500 lines, 841 spilled, 2341 rows after the restart), or after a rotation lost the unspilled records without the missing-boundary issue; the same watermark made a first catch-up larger than the tier's free room restart from one point every tick. A file checkpoint kept the batch's prefix hash, taken over up to 256 bytes, while the resume hashed up to the new offset, so a spill inside the first 256 bytes started a new generation. Since `2b73c1237` a Docker checkpoint is the earliest timestamp still unstored, read from an incomplete frame's own RFC 3339 prefix (`DockerFrameDecoder::incompleteFrameTimestamp()`), with per-timestamp boundary counts, and a file checkpoint stores the length its hash covers (`prefixLength`). `testARestartAfterAPartialSpillResumesAtTheLastContainerRecordOnDisk`, `testAFirstCatchUpLargerThanTheTierAdvancesAcrossItsRefusals` and `testARestartAfterASpillInsideAFilesFirst256BytesKeepsItsGeneration` hold it; the restart tests count raw rows, because a de-duplicating assertion passed with the duplicates present.

## Related Issues

- [A live worker timer makes Swoole force-terminate on SIGTERM, and a coroutine parked in a generator then exits 255](../runtime-errors/swoole-worker-timer-forces-termination-and-a-parked-generator-exits-255.md): the same agent's shutdown fault, and a separate memory fault (a recursing stream retry) that reached `memory_limit` and exited 255. The tier growth here never counts against `memory_limit`.
