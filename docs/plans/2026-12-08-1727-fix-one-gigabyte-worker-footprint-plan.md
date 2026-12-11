---
title: One Gigabyte Worker Footprint - Plan
type: fix
date: 2026-12-08
topic: one-gigabyte-worker-footprint
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# One Gigabyte Worker Footprint - Plan

## Goal Capsule

- **Objective:** An operator with a 1 GB host can run Baander from the 1 GB remux starting point: the deployment starts, plays one original file while it copies one stream, and finishes library maintenance with swap off, so the 1 GB claim on the requirements page holds.
- **Means:** One compiled Symfony container per deployment start instead of one per container (KTD1), a kernel-free worker supervisor and autoscaler (KTD2, KTD6), no autoscaler where the consumer count is fixed (KTD7), and on the 1 and 2 GB presets a compact layout: the control unit's relay, scheduler and media coordinator share one process (KTD3, KTD4) and the execution unit's one consumer drains both queues (KTD8). Around the pair, start-up starts no PHP process inside the worker units to confirm readiness and runs the operator's check once (KTD9), the pair's resident processes trim their PHP heaps (KTD10), web's health check probes the running server (KTD11), the migrations reach PostgreSQL directly, so their session leaves no pooled server behind (KTD12), and the log agent runs without OPcache (KTD13).
- **Product authority:** The owner decided on 2026-12-08, after the 1 GB leg failed: improve the code so 1 GB runs, planning both levers, with the compiled container produced once per start at runtime. On 2026-12-10, after the 1 GB leg on the U1-U3 images still failed and the pair measured 513 MiB PSS mid-start at 4 GB against the 300 MiB budget, the owner chose three further cuts: no autoscaler at a fixed consumer count, one consumer for both queues in the compact layout, and the media coordinator inside `control-loops`. On 2026-12-11, after the 1 GB leg on images built from b1cfa33f7 (every unit through U6, U3b and U3c) still failed readiness and a per-process measurement traced the collapse to transient PHP processes stacked on a settled pair (Problem Frame), the owner lifted the sizing boundary for five levers and only these: readiness without PHP spawns, trimmed PHP heaps in the pair, web's health check over HTTP, PostgreSQL backends checked and then trimmed as the evidence supports, and the log agent without OPcache and with fewer extensions. The owner did not choose OPcache off in the supervisors, the native manager or the lease agent. This plan supersedes one non-goal of `docs/plans/2026-12-05-2145-preset-ladder-and-requirements-plan.md` ("no change to the worker pair's shape"), and only for the 1 and 2 GB sizes.
- **Execution profile:** One delivery on `master` as local commits, one per unit, pushed to both remotes at verified checkpoints. Gates per unit are in the Verification Contract. Measurement units run the qualification harness in the libvirt guests and record raw numbers in `ROADMAP.md`. The lead agent finishes and ships.
- **Stop conditions:**
  - Stop and ask before adding any container CPU, memory or PID limit (standing decision: capacity is bounded by transcode slots).
  - Stop and ask before removing or narrowing a capability beyond the three cuts the owner chose on 2026-12-10; every other role keeps running at every size.
  - Stop and ask if the compiled container turns out to depend on per-container runtime values, which would make a shared cache wrong.
  - Stop and ask before changing an API or protocol contract beyond OD1 and OD2 as decided below.
  - Stop and ask if U8 still fails at 1 GB after U9-U14 have landed; further levers, such as OPcache off in the supervisors, the native manager or the lease agent, or sizing changes beyond U9-U13, need the owner.
- **Open blockers:** None. OD1-OD3 are decided (Open Questions); U10 follows U13.

---

## Product Contract

### Summary

The plan cuts the worker pair's fixed memory so the 1 GB remux starting point starts and serves its claim. Every size gains a single compile per start and lighter supervisors, and a size with a fixed consumer count runs no autoscaler. The 1 and 2 GB sizes also run the control unit's relay, scheduler and media coordinator in one process and drain both queues with one consumer. Around the pair, at every size, start-up confirms readiness without starting PHP in the units, web's health check asks the running server, the migrations leave no pooled PostgreSQL session behind, and the pair's kernel-free processes and the log agent load less PHP.

### Problem Frame

U5 of the preset-ladder plan ran the 1 GB remux leg on 2026-12-08 in a 959 MiB libvirt guest with no swap. `start` failed after about ten minutes: worker readiness was never confirmed, memory pressure stalled some tasks 99 % and all tasks 86 % of the time, and nothing was OOM-killed.

Proportional memory measured on the persistent instance (4ec20fca0) shows where it goes. The worker pair holds about 840 MiB across nine PHP processes. Each unit's supervisor (`bin/console app:worker`) holds 228 MiB, 134 MiB of it OPcache: the production image deletes `var/cache` (`Dockerfile`, commit 6283e6a79, so the kernel builds with runtime configuration), every container therefore compiles the Symfony container cold, and in each worker unit the supervisor is the process that compiles. `docs/optimize/http-worker-opcache-report.md` measured a cold compile at about 133 MiB of OPcache and 7,564 classes against 703 for a warm boot. CLI OPcache is per process, so each of the other seven processes holds its own 12-38 MiB copy of the code it runs. At `start`, web, control and execution compile at the same moment.

On the 4 GB guest the idle deployment measured: execution 621 MiB, control 463 MiB, web 417 MiB, PostgreSQL 355 MiB, log agent 61 MiB, Redis, pooler, gateway and proxy about 38 MiB together. The services other than the worker pair need roughly 350 MiB at the 1 GB sizing (estimate from the 4 GB numbers scaled to one web worker and 32 MiB of shared buffers), which leaves the pair about 300 MiB beside page cache and one remux job. That allowance left out the Docker daemons and shims, which the 2026-12-11 sample below put at about 211 MiB; the pair then measured inside 300 and the start still failed, so the guest's free memory at its lowest point, not the pair's size, decides the claim.

On 2026-12-11 the 1 GB leg on images built from b1cfa33f7, with every unit through U6, U3b and U3c in, failed again: `start` reported that worker readiness was not confirmed, and nothing was OOM-killed. A second 1 GB start, sampled per process every 0.5 s in the 966 MiB guest with no swap, showed where it went (all MiB):

- Just before the pair started, MemAvailable was 292 and total PSS 574: dockerd 97, containerd 59 plus shims 55, PostgreSQL 105 (including 89 for the pooled server connection the migration opened, which web went on using), web 116, log agent 40, the harness observer 37, pooler 9, gateway 8, Redis 4 and the userland proxy 2.
- The pair itself rose to about 214 PSS, inside the 300 budget: control's supervisor 36 and `control-loops` 56, execution's supervisor 36, consumer 52 and native manager 34. About 92 of it is OPcache shared memory, which each PHP CLI process holds on its own. With the pair up the guest was still stable, at about 725 unreclaimable and about 60 available.
- Within the next 2.5 s three transient PHP processes stacked to about 121 together: the operator's readiness container (43.7, plus a 5.7 shim), web's image `HEALTHCHECK`, `php bin/console app:health:check` every 30 s (39.7), and the readiness observation that the operator runs in the control unit with `docker exec php` (33.4). PostgreSQL also opened a pooled `baander_control` backend (24 anonymous). MemAvailable fell to 6.6, then the guest stalled for 9.6 s at a full pressure stall of 40 %.
- In the stall, web's live-revision projection hit PostgreSQL's `transaction_timeout`, the `worker_deployment_leases` check hit `statement_timeout`, `control-loops` raised a Doctrine `DriverException`, and the execution unit lost authority (`authority_lost`) because the stall outlasted the 8 s observe TTL; control then drained.
- The shortfall at the low point was about 105-120. The harness observer accounts for about 42 of it; its inherited 30 s health check, a further transient of about 60, is fixed in the harness (commit 446de2499).

Measured in the worker image: a bare `php -r` that requires `vendor/autoload.php` costs 22.8 anonymous plus 12.7 of OPcache shared memory, and `gc_mem_caches()` after that bootstrap returned 3.9. Running it with `php -n` measured 18.2 anonymous against 22.8, so loading no extensions saves up to 4.6 per process. OPcache off saves the 12.7. Research in the same images the same day refined both numbers:
- `gc_mem_caches()` frees whole 2 MiB Zend chunks, each one huge page under THP `always`, and frees nothing with OPcache off. It freed 2.0 with the supervisor's resident classes loaded and 2.0 after a warm kernel boot, once; later work grows the heap again.
- The supervisor's resident code holds 22.3 anonymous with the default extension set, 15.9 with only pcntl and pdo_pgsql, and 13.9 after `gc_mem_caches()` on top.
- A process that boots the kernel needs nearly every extension. Only nine installed ones are referenced nowhere in the code, and leaving them out saves 1.5 per warm kernel boot.
- The log agent at idle measured 55.6-56.6 PSS with the default configuration, and 32.5 with OPcache off and only sockets, swoole and zip loaded (anonymous 23.6-25.5 to 20.2, OPcache shared memory 12.8 to 0).

Pooled PostgreSQL backends held 21.6-24.7 anonymous each, and the migration's 33.2. A probe on 2026-12-11, in a disposable container of the database image (PostgreSQL 18.7, PGroonga 4.1.0) at the 1 GB settings, found the cause:
- PGroonga loads in almost every backend. On PostgreSQL 18, planning an equality or sort on `bigint`, `boolean`, `double precision`, `integer`, `real`, `smallint`, `text`, `timestamp`, `timestamptz` or `uuid` loads `pgroonga.so`, on any table: PGroonga registers operator classes for those types, and `get_opmethod_canorder()` in `lsyscache.c` calls the handler of every index access method outside core. PostgreSQL 17 tested for B-tree there instead.
- A fresh backend held 1.7 anonymous, and 22.0-22.2 after its first such statement, which took about 51 ms. The memory stays until the backend exits. The supervisors' time-zone check on `pg_settings`, a lease lookup by namespace and a primary-key lookup each trigger it.
- The migration's backend holds a further 8-11 in catalog caches from building the schema. The sampler labelled it `CREATE INDEX` from its title at first sight; no code builds an index after the migrations.
- JIT starts only above a plan cost of 100000, and no probe without forced costs loaded it. The run recorded no memory maps, so its absence there is inferred. Forced, it added 8.5-25 anonymous and about 54 MB of `libLLVM` mappings, which `SET jit = off` does not release.
- What multiplies the cost is the number of open server connections, up to 9 in the 1 GB pools, at about 20 each.

### Requirements

**Start-up**

- R1. A deployment compiles its Symfony container once per start, before web and the worker units start, and every PHP kernel process in web and both units boots from that compiled container.
- R2. A compiled container is used only by processes running the application build it was compiled from; a mismatch stops the start with a visible error instead of a silent cold compile.

**Worker pair**

- R3. The worker supervisor in both units and the autoscaler boot without the Symfony kernel, at every size.
- R4. At the 1 and 2 GB sizes the control unit runs its relay, scheduler and media coordinator loops in one process, and the execution unit runs one consumer for the async and scheduler queues beside its native manager.
- R5. Every role keeps its behaviour at every size, except where R9 and R10 narrow it: the same work runs, the scheduler dispatches due work on its existing cadence, the media coordinator reaps its jobs on its existing cadence, the relay keeps relaying, and the autoscaler keeps scaling wherever the consumer count can change.
- R9. A profile whose minimum and maximum consumer counts are equal runs no autoscaler; its consumers run at that fixed count without autoscaling decisions.
- R10. In the compact layout, due scheduled work can wait behind the message the one consumer is handling, such as a long scan; it never waits behind the rest of the async queue.
- R6. Readiness, the kill order and the qualification evidence identify every role at every size.

**Memory beside the pair**

- R11. Confirming worker readiness at start runs no PHP process inside either worker unit, and the operator's readiness check starts only once both units have reported their roles up, or, if they never do, once the start deadline leaves room for one run to report the failure.
- R12. Each PHP process of the worker pair that runs without the kernel loads only the PHP extensions its code uses, and each resident process hands the memory its bootstrap left cached back to the system before its loop starts.
- R13. Web's container health check boots no PHP process: at every size it asks the running web server over HTTP.
- R14. The migrations' PostgreSQL session ends with the migrations instead of staying in the pool, and JIT is off wherever U12's evidence or the owner's answer to OD3 supports it.
- R15. The log agent runs without OPcache and loads only the PHP extensions it uses.

**Claim**

- R7. The 1 GB remux leg passes in the libvirt guest: cold start, original-overlap and fresh-copy-overlap with one player, swap off.
- R8. The 4 GB and 16 GB legs show no regression against their 2026-12-10 baseline runs, the first on the guests' Debian 13 platform.

### Success Criteria

- The 1 GB leg's report shows `status: passed` for all three scenarios, with its memory peaks recorded in `ROADMAP.md`.
- The lowest MemAvailable during the 1 GB start and during each scenario is recorded with the image digest and the processes present at that moment, with their PSS, beside the idle worker pair's PSS.

### Scope Boundaries

- No change to Redis, gateway or proxy sizing, and no change to web, PostgreSQL, pooler or log-agent sizing beyond U11-U13, the levers the owner chose on 2026-12-11. Web keeps its worker count and heap, and PostgreSQL its shared buffers and work memory. If U8 still fails, the plan stops (stop condition).
- OPcache stays on in both supervisors, the native manager and the lease agent: the owner did not choose that lever on 2026-12-11.
- The nine installed PHP extensions no code references (excimer, exif, gettext, imagick, mailparse, shmop, sysvmsg, uv, yaml) stay in the images. Per-process configurations leave them out where they apply (U10, U13); removing them from the images would narrow a capability, which needs the owner.
- No container memory, CPU or PID limits.
- No merge of the two worker units into one container: about fifteen sites hard-code the pair, the units carry different kill-order scores, and only execution has device access.
- No fold of the scheduled consumer into the async consumer at 4 GB and up. In the compact layout the owner accepted that delay on 2026-12-10 (R10).
- No change to the lease agent's per-operation process. It is a transient spawn every renewal with a 2 s timeout; it costs memory only while it runs, and its isolation is a protocol non-goal of the idle-cost plan. Revisit if U8 shows lease timeouts under pressure.
- No per-size OPcache reservation changes: a smaller `opcache.memory_consumption` saves nothing unless the cache fills, which the measurements do not show.
- No ARM64 or Raspberry Pi work.

#### Deferred to Follow-Up Work

- The Raspberry Pi 3 B+ claim, with the ARM64 image workstream.
- Re-running the household memory table (U5 of the preset-ladder plan) at 1 GB once U8 passes.
- Fewer open PostgreSQL server connections at the small sizes, through smaller pools or a shorter PgBouncer `server_idle_timeout`. Each open server holds about 20 MiB of PGroonga (Problem Frame), and the 1 GB pools allow 9. The owner did not choose this lever on 2026-12-11; U8's re-run shows whether it is needed (stop condition). The control pool has the least room: its 1 s queue wait sits against the lease agent's 1.5 s deadline.
- A report to PGroonga: initialising Groonga at a backend's first real use of PGroonga, not at library load, would spare backends that never search. Upstream work.
- The live projector's `SET LOCAL transaction_timeout` ends the whole session when it fires, so behind transaction pooling each firing destroys a shared server connection, and its replacement reloads PGroonga (about 51 ms and 20 MiB). In the 2026-12-11 stall it most likely ended the migration's server; that match rests on timing. Separate work on live updates, not a memory lever, and not verified as a defect.
- Starting the operator's one readiness run from a role ini without OPcache, as the log agent runs (KTD13). After U9 that run, about 49 MiB with its shim, still starts on the settled pair. It is a sizing lever outside the five the owner chose on 2026-12-11; U8's re-run shows whether it is needed (stop condition).

### Open Questions

AGENTS.md requires the owner's consent before an API or protocol contract changes. The owner chose the levers on 2026-12-11. OD1 and OD2 ask for consent to the contract changes the planned designs make; OD3 asks about a step the evidence leaves open.

**Decided on 2026-12-11 under the owner's delegation.** The owner asked the lead to finish the session autonomously, taking the recommended option at each decision and listing contract changes for review. The lead took Option A for OD1, OD2 and OD3. The owner reviews these three choices in the session's final report; a different answer reshapes U9, U11 or U12's JIT step.

- OD1. Blocks U9. May the operator's `readiness` action confirm readiness from each supervisor's published record (KTD9) instead of an observation the operator starts inside each unit at the moment of the check, and may `Lifecycle::ready` wait for both records before its first check? The action's output, exit codes and checks stay; what changes is who observes and when: the supervisor, at most `WorkerPeerHandshake::STALE_AFTER_SECONDS` (6 s) before the check, cross-checked against its launch records.
  - **Option A (recommended):** the record, as KTD9 plans it. It keeps every check the action makes today. At the measured low point it removes the in-unit observation, about 33 MiB, and it ends the operator runs every 2 s while the pair boots. The one operator run that confirms readiness, about 49 MiB with its shim, still starts on the settled pair; with U11 that run is the only transient left of the three that stacked to 121.
  - **Option B:** keep the in-unit `docker exec php` observation, and only delay the first operator run until both units' records read ready. It ends the repeated runs while the pair boots, but at the measured low point it saves nothing: the one run and its 33 MiB PHP process in each unit still start on the settled pair.
  - **Option C:** keep today's protocol. The lever saves nothing.
- OD2. Blocks U11. May web's container health check ask the running server over HTTP (KTD11) instead of booting `app:health:check`? The deciding predicate stays PostgreSQL and Redis healthy, but what "healthy" covers changes:
  - Healthy now requires a serving server. Today a probe at +5 s can pass before `app:serve` listens, so the gateway's `service_healthy` gate and `compose up --wait` open early; after the change they open only once web answers.
  - A wedged server, its master or only worker blocked while PostgreSQL and Redis are up, turns unhealthy after three timeouts; the console probe cannot see it.
  - A new process that cannot boot while the running server is fine (a refused production secret, a compiled-container marker mismatch) no longer turns the container unhealthy. The server refuses to start in those cases, and `app:health:check` stays the manual diagnostic.
  - Each probe adds one access-log line, about 2,880 a day.
  - **Option A (recommended):** curl to `/ready`, as KTD11 plans it. It keeps the deciding predicate, does half of `/health`'s database work, and removes about 35 MiB transient every 30 s at every size.
  - **Option B:** curl to `/health`, the literal equivalent of the console's exit code, at twice the database work per probe.
  - **Option C:** keep the console probe. The lever saves nothing.
- OD3. Decides U12's JIT step if U12's measurement finds no statement that JIT compiled. The owner chose JIT off as the evidence supports it. The probe shows JIT played no part in this failure, but once it starts in a backend, that backend keeps 8.5-25 MiB anonymous and about 54 MB of `libLLVM` mappings for the rest of its life, which behind the pooler can be up to an hour (`server_lifetime`). No measurement shows JIT helping any Baander query.
  - **Option A (recommended):** leave JIT on, which is what "as the evidence supports" gives when no statement compiled. U8's re-run records JIT use again; a statement that compiles there turns JIT off as KTD12 states.
  - **Option B:** turn JIT off at every size as a guard. It is one rendered line, and a job that measures a gain can `SET LOCAL jit = on`, which is safe behind the pooler.
  - **Option C:** turn it off at the 1 and 2 GB sizes only.

---

## Planning Contract

### Key Technical Decisions

- KTD1. A one-shot `kernel-cache` step compiles the container at every start into a deployment-owned cache volume, and web and both worker units mount it as their `var/cache`. The step runs the application image with runtime configuration, writes a marker naming the application build, and exits before web, migrations and the worker units start. The build identity is a file the production stage writes during the image build, so the worker image, built `FROM production`, carries the same identity while its image ID differs. Each consumer compares the marker with its own build identity before the kernel boots and refuses to run on a mismatch (R2). (session-settled: user-directed — chosen over compiling in the image build and over a throwaway compile per container: it keeps the October decision to compile with runtime configuration while removing the simultaneous compiles.)
- KTD2. The supervisor gets a kernel-free entry point modelled on `bin/worker-native.php`, and the console command `app:worker` goes away under the pre-release policy. The runner already uses only plain objects; its three kernel uses move off the container: the database time-zone check runs on a dedicated connection, the receiver list comes from a small PHP file that `config/packages/messenger.php` also reads, and `WorkerTransportConfiguration::validate` is already static.
- KTD3. A new deployment-profile field, `workerLayout` with the values `split` and `compact`, selects the process layout. `Presets/Configuration::profileSettings()` derives it beside `phpHeapMiB`: `compact` when `sharedBuffersMiB` is 64 or less, which is exactly the 1 and 2 GB presets. Through `DeploymentProfile` it reaches the manifest, the supervisor argv, readiness, the heartbeats and both recipe fingerprints with no new plumbing. An unset profile keeps `split`, so development instances do not move. (session-settled: user-approved — chosen over compacting only the 1 GB size: the 1 and 2 GB presets already share the reduced-heap threshold.)
- KTD4. The compact control unit runs `relay`, `scheduler` and `media` in one process, `control-loops`, hosted by a cooperative loop: each runner exposes a non-blocking step with its next due time, the host sleeps until the nearest one, and one async signal disposition serves all three. Media's step comes due every 50 ms to reap encoder children, so no other step may block longer than that; the relay's pass is bounded to keep it so. `control-loops` carries media's descendant reservation. Because a clean exit of a process that reserves descendants drains the unit (U3), `control-loops` recycles only when media holds no child. On reaching a soft heap threshold below its hard `memory_limit`, it stops admitting media jobs, keeps stepping until every media child has exited and been reaped, then exits 0; the hard heap limit bounds that wait, and reaching it is a PHP fatal that drains the unit with `role_failed`, as any heap exhaustion does today. On reaching its 24-hour time limit it keeps admitting and exits 0 at the first step after which media holds no child: a time limit does not grow the heap, and closing admission would leave queued media work waiting behind the longest transcode or disc-menu session (owner decision, 2026-12-10, after code review). The supervisor, as PID 1 of the unit's PID namespace, inherits any orphan of an exited child, so it confirms containment for `control-loops` alone by finding no process in the namespace outside its tracked children; every other role that reserves descendants still drains the unit on a clean exit. The autoscaler stays separate because its identity accepts only its first generation (KTD6). (Media joined on 2026-12-10, user-directed; it was kept out at first for its 50 ms cadence and its descendants.) When the process reaches its heap or time limit it exits cleanly and the supervisor restarts it under the restart policy, as the relay's own process does today; a heap limit measures the whole process, so resetting one loop's state could not bring it back under. (session-settled: user-directed — chosen over folding the autoscaler too and relaxing its first-generation rule: a clean exit and restart stays safe without changing an identity rule the verifiers pin.)
- KTD5. A process states its roles. Every worker child carries `BAANDER_WORKER_ROLES` (one role, or two for `control-loops`), and readiness, the identity checks, the kill-order evidence and the qualification verifiers expect the role set the profile's layout implies. Single-role checks become role-set checks; the per-role `BAANDER_WORKER_ID` stays for the single-role processes.
- KTD7. A profile with equal minimum and maximum consumer counts runs no autoscaler (R9). `AdmissionLedger::initialize` writes the target at that fixed count, and `tryAcquire` skips its controller-freshness test (`now - controllerAt >= maxSampleAgeMs`, which today parks every request about 3 s after the autoscaler's last decision) for a fixed-count profile only; the fatal flag and the peer and lease checks stay. Readiness, the kill-order evidence and the verifiers expect no autoscaler for such a profile. Every managed preset writes the default autoscaling profile (minimum and maximum 1), so preset deployments run one ordinary consumer at every size; `ordinaryConsumers` only caps the count. The autoscaler's severe-pressure brake stays: at a fixed count, admission parks while the execution unit's published resource sample reaches `memoryStopPercent` or `pidsStopPercent`, as the autoscaler's `severe_resource_pressure` target of 0 did (owner decision, 2026-12-10). While braked, a stale or incomplete sample keeps the target at `min(1, target)`, as the autoscaler's unavailable-measurement rule does, so the brake releases only on a fresh sample below both thresholds (owner decision, 2026-12-10, after code review). (session-settled: user-directed on 2026-12-10 — chosen because there is nothing to scale; saves about 37 MiB PSS, measured mid-start at 4 GB.)
- KTD8. In the compact layout the execution unit runs one consumer, `messenger:consume scheduler async`, in place of the async consumer and the scheduled consumer. Messenger polls the receivers in the order given, so due scheduled work goes before queued async work and waits only behind the message in hand (R10). The consumer keeps the worker ID `consumer-0`, so async admission through `WorkerAdmissionContext` and the ledger is unchanged, and carries both roles in `BAANDER_WORKER_ROLES`; the scheduled console's executor and the supervisor's console reservation accept it by that role set instead of the ID `scheduled-consumer`. A compact profile with more than one ordinary consumer, which no preset writes, keeps the others on `async` alone; only `consumer-0` also consumes `scheduler`. (session-settled: user-directed on 2026-12-10 — about 70-90 MiB PSS, measured mid-start at 4 GB.)
- KTD6. The autoscaler gets a kernel-free entry point like the supervisor's, at every size: `bin/worker-autoscaler.php` builds `AutoscalingRunner` from plain objects (`RedisQueueSampler`, `AdmissionLedger`, `ResourceChannel`, `AutoscalingPolicy`) and never boots the kernel. It stays its own process with its first-generation identity unchanged. (session-settled: user-directed — chosen over folding it into `control-loops`: see KTD4.)
- KTD9. Each worker supervisor observes its own unit and publishes a readiness record; the operator reads the record instead of starting PHP in the unit. The supervisor already owns the evidence: it is PID 1 of the unit's namespace, it holds every child's launch identity, and `LeasedWorkerRuntime::isReady` already checks external evidence against those identities, though nothing in production calls it. Running `WorkerReadinessObservation::observe` in the supervisor keeps the kernel's process table, Redis connectivity and the consumer registrations as the evidence and adds the cross-check against launch records. The operator accepts a record only if its namespace, boot, unit, lease epoch and both profiles match, its worker map equals what `WorkerReadinessObservation::layout` gives for the manifest, `ready` is true, and its time lies within `WorkerPeerHandshake::STALE_AFTER_SECONDS` of a host-monotonic reading the operator takes after the read (`docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md`). The comparison is sound because the operator's Docker endpoint is a local Unix socket (`DockerWorkerCommand`), so operator and units share one kernel clock. It reads the record with `docker cp`, which starts no process in the unit and needs no volume mount, so the documented host-run `readiness` keeps working: a process on the host cannot read the tmpfs-backed IPC volume directly. `Lifecycle::ready` reads the same records first, so the operator container no longer starts while the pair boots; it starts once, on the settled pair, where at about 49 MiB with its shim it is the one readiness transient left (OD1). An observation holds the supervisor's loop at most 1.5 s, whatever the Redis endpoints do: its calls share one deadline, each call's timeout set to the time left, so the heartbeat, which the peer reads as stale after 6 s, and the lease-agent poll keep their cadence. Today's per-call 1 s timeouts alone, over a connect and up to four commands on each of two endpoints, would let a slow endpoint hold the loop for several seconds. This changes the readiness protocol: the evidence comes from the supervisor's own observation at most one staleness bound old, not from a process the operator starts at the moment of the check (OD1). (session-settled: user-directed — readiness without PHP spawns, polling once the units settle, chosen on 2026-12-11 over keeping the `docker exec php` observation, on an estimate of 33-81 MiB at the critical moment. The record design is this plan's proposal and waits on OD1.)
- KTD10. Each PHP process of the pair that runs without the kernel loads a role ini with only the extensions its code uses, and each resident process calls `gc_mem_caches()` once between its bootstrap and its loop. A role ini is generated at image build from the stage's `php.ini`, the Baander inis and the role's `extension=` lines in load order (igbinary before redis, sockets before swoole), and a process loads it with `php -n -c <ini>`; U13 adds the build step. The sets: the supervisor pcntl and pdo_pgsql, plus igbinary and redis once it runs the readiness observation (KTD9); the native manager pcntl; the autoscaler pcntl, igbinary and redis; the lease agent pdo_pgsql. The flags travel in argv, not in the environment: `WorkerSupervisorRunner::environment` copies the supervisor's environment into every child, so a `PHP_INI_SCAN_DIR` there would reach the consumers, media jobs and scheduled console children, which need the full set. A child started as `PHP_BINARY` without flags reads the default configuration. The processes that boot the kernel (control-loops, the consumer, and the split relay, scheduler and media) keep the default set: a consumer runs arbitrary handlers, the nine unreferenced extensions are worth 1.5 MiB per process, and the CI lane that runs without Swoole switches it off in the default scan. They still trim with `gc_mem_caches()`. The estimate for the compact pair is 28-32 MiB anonymous: about 8.7 per supervisor, 6.5-10.5 for the native manager, and about 2 each for control-loops and the consumer, with about 6 less in each lease-agent spawn. It comes from single-process measurements, not a deployment. (session-settled: user-directed — trim PHP heaps with `gc_mem_caches()` after bootstrap and load only the extensions each process needs, chosen on 2026-12-11. Role inis passed in argv, and the default set for kernel processes, are this plan's proposals.)
- KTD11. The production image's `HEALTHCHECK` asks the running server with curl on loopback: `GET http://127.0.0.1:9501/ready` with `--fail`, `--noproxy '*'` and a `--max-time` under Docker's 5 s timeout. In the application image curl measured about 4 MiB PSS against the console's 39.7. `127.0.0.1` reaches the server in both listener modes `Renderer::webListener` produces, because a Swoole socket on `::` also accepts IPv4 peers. `/ready` decides on the predicate the console's exit code uses, PostgreSQL and Redis healthy (`HealthCheckService::containerHealthy`), with half of `/health`'s database work; its drain answer never reaches a new connection, because a draining server leaves new connections unanswered. The probe can pass only once the server listens, so the start period must cover web's time to its first answer at 1 GB, which U11 measures, and a short start interval polls inside it so the gateway's `service_healthy` gate opens soon after the server answers rather than at the next 30 s tick. The preset's one-shot helpers built from the application image (`Preset::seedVolume`, `compileKernelCache`, `migrate`, `initializeSecrets`) start with `--no-healthcheck`, as the observer does since 446de2499: today a helper that lives past 5 s gets a console probe, and inside `compileKernelCache` that probe would boot a kernel against the cache being compiled. This changes what a healthy web container means (OD2). (session-settled: user-directed — a probe of the running server over HTTP at every size, chosen on 2026-12-11 over keeping the console boot: about 35 MiB transient every 30 s. The endpoint, curl and the helper exemption are this plan's proposals and wait on OD2.)
- KTD12. The migrations connect to PostgreSQL directly instead of through the pooler. `Preset::migrate` gets a `DATABASE_URL` for `postgres:5432` with the application role, its password and the database. No secret is new: `pg_hba` allows `host all all all scram-sha-256`, and the pooler's own server login takes the same route with the same role. The migration's session then ends with its helper, taking its 8-11 MiB of schema-building caches along, and no migration session state can reach a shared server connection. Development's rehearsal already migrates over a direct connection (`packages/baander-dev-environment/src/Runtime/Database.php`). The migration takes one of the direct slots `Pooler::pools` budgets, at a moment when the pools hold almost nothing because web and the workers start after it. JIT goes off at every size if `pg_stat_statements` shows any statement compiled during the 1 GB leg's library maintenance, since the same statements run at every size; if none did, OD3 decides. Neither remedy touches the larger cost: PGroonga loads in nearly every backend on PostgreSQL 18 (Problem Frame), so every open server connection holds about 20 MiB, and fewer open servers is a lever the owner did not choose (Deferred to Follow-Up Work). (session-settled: user-directed — check the backends first, then direct-connection migrations and JIT off as the evidence supports, chosen on 2026-12-11. The research probe named PGroonga as the cause and put the direct route's saving at 8-11 MiB, against the 20-60 estimated.)
- KTD13. The log agent runs `php -n -c <log-agent ini> bin/log-agent.php`, with OPcache off and, beyond PHP's static extensions, only sockets, swoole and zip; its ini keeps the URL-wrapper and memory settings. CLI OPcache is per process, and the agent is one process with no preload and no file cache, so nothing shares its 12.8 MiB segment. On the real agent at idle in the operator image, PSS fell from 55.6-56.6 to 32.5 MiB; the agent answered HTTP, exited 0 on SIGTERM, and still answered its first request 9-11 ms after start. The checkpoint client that `DockerWorkerContainment` runs inside the agent's container takes the same flags. This unit adds the build step that generates role inis, with a gate that loads each one and checks its settings, which KTD10 reuses. (session-settled: user-directed — the log agent without OPcache and with fewer extensions, chosen on 2026-12-11: about 23 MiB PSS at idle, about 15 of it anonymous and shared memory, which pressure cannot reclaim. The role-ini mechanism is this plan's proposal.)

### High-Level Technical Design

Start-up order after this plan:

```mermaid
sequenceDiagram
    participant C as Compose
    participant K as kernel-cache (one-shot)
    participant W as web
    participant O as operator
    participant CU as control unit
    participant EU as execution unit
    C->>K: start (release image, runtime config)
    K->>K: compile container into cache volume, write image marker
    K-->>C: exit 0
    C->>W: start (mounts cache volume, checks marker)
    O->>CU: start supervisor (kernel-free)
    O->>EU: start supervisor (kernel-free)
    CU->>CU: launch roles for the profile's layout
    EU->>EU: launch consumers and native
    O->>CU: readiness (role set per layout)
    O->>EU: readiness
```

Process layouts:

| Unit | `split` (4 GB and up, development) | `compact` (1 and 2 GB) |
|---|---|---|
| control | supervisor, relay, scheduler, media, autoscaler (none at a fixed consumer count) | supervisor, control-loops (relay, scheduler, media), autoscaler (none at a fixed consumer count) |
| execution | supervisor, consumers, scheduled consumer, native | supervisor, one consumer (async and scheduler), native |

Readiness after U9 (KTD9). Today the host polls with an operator container every 2 s from the moment `start` returns, and each poll runs `php` in both units through `docker exec`:

```mermaid
sequenceDiagram
    participant L as Lifecycle (host CLI)
    participant D as Docker daemon
    participant O as operator container
    participant V as IPC volume
    participant CS as control supervisor
    participant ES as execution supervisor
    CS->>CS: observe own unit every 2 s, cross-check launch identities
    CS->>V: control-readiness.json
    ES->>ES: observe own unit and consumer registrations every 2 s
    ES->>V: execution-readiness.json
    loop every 2 s until both records read ready
        L->>D: docker cp each record
        D->>V: read (no process in a unit)
    end
    L->>O: readiness (one operator run)
    O->>O: boot row and active lease epoch
    O->>D: inspect and docker cp each unit's record
    O->>O: identity, epoch, layout, freshness
    O-->>L: state ready
```

PHP configuration per process after U10 and U13 (KTD10, KTD13). "Default" is today's configuration: every installed extension and OPcache on.

| Process | Configuration | Shared extensions | OPcache | `gc_mem_caches()` before the loop |
|---|---|---|---|---|
| Supervisor, both units | role ini | pcntl, pdo_pgsql; igbinary and redis with U9 | on | yes |
| Native manager | role ini | pcntl | on | yes |
| Autoscaler (scaling profiles only) | role ini | pcntl, igbinary, redis | on | yes |
| Lease agent (per operation) | role ini | pdo_pgsql | on | no, not resident |
| control-loops; split relay, scheduler, media; consumers | default | all | on | yes |
| Media jobs, scheduled console children | default | all | on | no |
| Log agent and its checkpoint client | role ini | sockets, swoole, zip | off | no |

### Assumptions

- The compiled container holds no per-container values; `%env()%` placeholders resolve at runtime. U1 verifies this before anything mounts the cache (stop condition).
- Symfony's runtime cache pools tolerate concurrent writers in one cache directory, as they do under multi-worker web servers. U1 checks the pools the image actually writes.
- `docker cp` reads a file from a running unit's tmpfs-backed IPC volume without starting a process in the unit. U9 confirms this first and otherwise reads with `docker exec ... cat`.
- What `gc_mem_caches()` returns after bootstrap stays returned only while a resident loop's working set stays below its bootstrap peak. U10 measures each process once after a start and U8's per-process sample shows whether it holds.
- The static extension scan bounds what a process needs only from below, because DI-built services and dynamically named classes escape it. The role inis cover only processes that run without the kernel, whose code the scan reads in full, and the drill exercises each one.

### Sequencing

U1 first: every later measurement depends on warm boots. U2 and U3 follow, with U3b and U3c for the stop's normal-exit evidence, and are measured at 1 GB (U8's first run) before U4-U6 land, so the record shows what each lever bought. U4 adds the layout, U5 the control-loops process with media, U5b the compact consumer and U5c the fixed-count autoscaler; U6 makes readiness and evidence expect each layout's role set. U7 documents.

U9-U14 follow U6 and all land before U8's re-run:
- U9 (readiness) follows OD1 Option A, U11 (health probe) OD2 Option A.
- U13 (log agent) depends on nothing new and adds the role-ini build step, so it goes first.
- U10 (PHP heaps) follows U13. Whichever of U9 and U10 lands second adds igbinary and redis to the supervisor's role ini, because the readiness observation reaches Redis through phpredis.
- U12 (PostgreSQL) changes the migrations' route at once; its JIT step follows its measurement and OD3 Option A.
- U14 (harness) depends on nothing new.

If OD1 or OD2 is still open once U10, U12, U13 and U14 have landed, one 1 GB cold start measures the gap the landed levers leave (U8 step 3). U8 accepts.

---

## Implementation Units

### U1. Compile the container once per start

**Goal:** One compile per deployment start, shared by web and both worker units (R1, R2; KTD1).

**Requirements:** R1, R2

**Dependencies:** None

**Files:**
- `packages/baander-deployment/src/Presets/Renderer.php` (the one-shot service, the volume, web's mount and `depends_on`)
- `packages/baander-deployment/src/Preset.php` (run the one-shot before `migrate()`, mount the cache in the migration helper, start the worker units only after the one-shot exits 0)
- `packages/baander-deployment/src/Workers/Lifecycle.php`, `src/Shared/Infrastructure/Worker/DeploymentContainerRecipe.php` (an optional cache mount on the worker recipe)
- `Dockerfile` (the production stage writes the build identity)
- A new `bin/kernel-cache.php` (compile and marker) and one PHP guard called before the kernel boots from `bin/console`, `bin/worker-scheduler.php`, `bin/worker-media.php` and `bin/worker-control-loops.php`; presets bypass `docker/general/start-*.sh`, so the guard cannot live there
- `packages/baander-deployment/src/Observability/LogCollection.php` (`BOOT_SERVICES`, if the one-shot logs through the agent)
- `packages/baander-dev-qualification/src/Fixtures/Qualification/*` (service accounting for the new one-shot)
- Tests: `packages/baander-deployment/tests/PresetDeploymentTest.php`, `packages/baander-deployment/tests/WorkerLifecycleTest.php`, `tests/Unit/Shared/Infrastructure/Worker/DeploymentPairManifestTest.php`

**Approach:**
1. Prove the assumption first: compile the container under web's environment and under the worker environment (`Renderer::workerEnvironment`), both with the same `SOURCE_DATE_EPOCH` so `container.build_time` matches, and compare the compiled files; any remaining difference stops the plan.
   - Result, 2026-12-08: on the `qualify-20261207` application and worker images, both compiles with the same `SOURCE_DATE_EPOCH` and the same `BAANDER_LOG_DIR` matched in all 4,234 files. A different `BAANDER_LOG_DIR` changed the compile: `Kernel::getLogDir()` set `kernel.logs_dir`, and the Monolog and Swoole log paths were built from it at compile time. The owner chose to resolve the log directory at runtime (an env processor behind `default:kernel.logs_dir:`), so each container keeps its own directory under one compile.
   - The compile runs as a measured helper container in `Preset::start`, before migrations, rather than as a Compose service: a Compose one-shot that web depends on would compile again on every `compose up` of web. The cache volume is a derived volume of the deployment, and the migration and secrets helpers mount it as web does.
2. Add the one-shot service and the volume, keyed to the Compose project. The one-shot clears the volume and compiles on every start. Web waits on `service_completed_successfully`, and `Preset::start` runs it before migrations and starts the worker units only after it exits 0.
3. Mount the volume at `var/cache` in web, in the migration helper and, through an optional recipe field that only `Preset::start` sets, in both worker units. Development instances and the qualification worker drill build recipes without the field and keep the image's own `var/cache`.
4. The guard compares the marker with the build identity only when the cache mount is present; a mismatch exits with a message naming both identities.
5. Teach the qualification harness the new one-shot service so its service accounting stays complete.

**Patterns to follow:** the `ipc-initialize` one-shot in `Workers/Lifecycle.php`; the pooler's `depends_on` conditions in `Renderer.php`.

**Test scenarios:**
- A rendered preset contains the one-shot service, the cache volume, and web's mount and dependency.
- Both worker recipes built by `Preset::start` mount the cache volume, and their fingerprints differ from a recipe without it.
- A recipe without the cache field has no cache mount and an unchanged fingerprint (development and drill paths).
- Web on the application image and both worker units on the worker image, from the same build, accept the same marker.
- A consumer whose build identity differs from the marker refuses to boot with a message naming both identities.
- Web, the migration helper and both worker units boot from the one-shot's compile without compiling again themselves.
- The harness's service accounting accepts the one-shot's exit as expected.

**Verification:** On the persistent instance, each worker supervisor's OPcache drops from about 134 MiB to the warm-boot range, and web, control and execution start without a cold compile.

### U2. Kernel-free supervisor

**Goal:** The supervisor and the autoscaler boot without the kernel at every size (R3; KTD2, KTD6).

**Requirements:** R3, R5

**Dependencies:** U1

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php`, `src/Shared/Interface/Console/WorkerCommand.php` (removed), a new `bin/worker-supervisor.php`
- `bin/worker-autoscaler.php` (kernel-free, KTD6), `src/Shared/Infrastructure/Worker/Autoscaling/AutoscalingRunner.php`, `tests/Unit/Shared/Infrastructure/Worker/Autoscaling/AutoscalingRunnerTest.php`
- `config/services.yaml`, `config/packages/messenger.php` and a new receiver-list file
- `src/Shared/Infrastructure/Worker/DeploymentOperatorManifest.php` (argv), `docker/general/start-worker.sh`
- `packages/baander-images/tests/ApplicationBuildContractTest.php`, `packages/baander-dev-ci/src/Architecture/SourceExceptions.php` (the `app:worker` anchor), `packages/baander-dev-qualification/src/Fixtures/Worker/Command.php`, and the qualification package's `WorkerDrillTest`, `WorkerSamplerTest` and `WorkerOperatorBuildTest`
- `docs-book/part-1-operator-guide/commands/app-worker.md`, rewritten as the reference for `bin/worker-supervisor.php`
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`, `tests/Unit/Shared/Infrastructure/Worker/DeploymentOperatorManifestTest.php`

**Approach:**
1. Move the receiver list into a plain PHP file both the runner and the messenger configuration read.
2. Run the UTC time-zone guard on the supervisor's own dedicated connection.
3. Add the entry point; it loads the image's `.env` with Symfony Dotenv `bootEnv` before building the child environment, as Symfony Runtime does for `bin/console` today (the media worker's `FFMPEG_PATH`, `FFPROBE_PATH` and `HW_ACCEL_DEVICE` exist only there), and checks the profile against `DeploymentProfile::fromEnvironment()` as the command does today.
4. Point the manifest argv, the start script, the image contract and the architecture anchor at the new entry point; remove the command.
5. Build the autoscaling runner from its plain objects in `bin/worker-autoscaler.php` without booting the kernel.

**Execution note:** Keep the heartbeat clock order from `docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md` untouched; the runner's tick is moved, not rewritten.

**Patterns to follow:** `bin/worker-native.php` and `bin/worker-lease-agent.php`.

**Test scenarios:**
- The runner's existing twelve tests pass unchanged against the new entry point.
- The entry point refuses a profile argument that differs from the environment's profile.
- The receiver list the runner checks equals the receivers the messenger configuration defines.
- Booting the entry point on `.env.example` with empty optional values succeeds (the eager-service trap the learnings record).
- A child environment built by the entry point contains `FFMPEG_PATH` from `.env` when the container environment omits it.
- The kernel-free autoscaler starts, samples the queue and refuses a launch identity other than `autoscaler` at generation 1, as today.

**Verification:** The production worker drill (CI step "Production worker lifecycle and dependencies") passes, and a supervisor and the autoscaler each measure under about 30 MiB PSS on the persistent instance.

### U3. Check that a child's recycle keeps its unit up

**Goal:** Settle whether a clean, planned child exit (the relay's 24 h time limit or its heap limit) drains the whole unit, and fix it if it does (R5).

**Requirements:** R5

**Dependencies:** U2

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php`, `src/Shared/Infrastructure/Worker/WorkerSupervisor.php`
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`

**Approach:** The failure pass (around `WorkerSupervisorRunner.php:170-191`) counts any child with an exit code, including one in `backoff`, as failed and drains. Write the characterization test first; if a clean recycle drains, restart it under the existing restart policy instead, and keep crashes draining.

**Execution note:** Characterization first; this defect is unconfirmed.

**Test scenarios:**
- A relay child exiting 0 at its time limit is restarted under the restart policy and the unit stays admitted.
- A child crashing with a non-zero exit still drains the unit with `role_failed`.
- Five clean exits inside sixty seconds exhaust the policy and drain.

**Verification:** The characterization test records which behaviour held before the change; the roadmap entry states it.

### U3b. A retirement drain exits 0

**Goal:** A worker unit drained by a deployment retirement exits 0, so status 1 always means a real failure and the qualification's normal-exit evidence holds at stop. Found in the 8 December guest legs: both units exited 1 at every stop. The owner chose this contract change on 2026-12-10 over teaching the harness to accept 1.

**Dependencies:** U2, U3

**Files:**
- `src/Shared/Infrastructure/Worker/DoctrineDeploymentLease.php`, `bin/worker-lease-agent.php`, `src/Shared/Infrastructure/Worker/LeaseAgentProcess.php`, `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php`
- Drill: `packages/baander-dev-qualification/src/Fixtures/Worker/Command.php`, `tests/Fixtures/Worker/worker-command-check.php`
- Docs: `docs-book/part-1-operator-guide/workers/background-work.md`, `docs-book/part-1-operator-guide/workers/worker-supervisor.md`
- Tests: `tests/Integration/WorkerLeaseAgentTest.php`, `tests/Unit/Shared/Infrastructure/Worker/LeasedWorkerRuntimeTest.php`, the lease-agent process tests

**Approach:** A retirement reaches a unit through four triggers, each of which latches status 1 before the operator's SIGTERM arrives: the media coordinator's and scheduler's authority checks fail (`retirement_requested_at` is set), execution's lease observe is denied, control's renewal is denied, and the first draining unit stops its peer through the handshake. The lease agent answers `retiring` instead of `denied` for a boot whose retirement was requested; the runtime treats `retiring` as a denial, so authority still ends at once. When a drain began on a failure, the supervisor sends one lease observe at the end of the drain, through the lease-agent helper as at admission; a `retiring` answer turns the exit into 0 with cause `retirement_requested` naming the first trigger. A timeout, an error, any other answer and the 35-second deadline keep status 1.

**Test scenarios:**
- The lease agent answers `retiring` to observe and renew after a retirement request, and still `denied` to a wrong owner, an expired owner and a duplicate acquisition; a `retiring` frame that carries a lease is an invalid response.
- A `retiring` renewal drains at once and never grants.
- Drill `retire`: both units exit 0 with cause `retirement_requested`; the `term`, `expiry` and `scheduler` drills keep their exit codes.

**Verification:** The integration and drill runs in the CI image; the next guest qualification stop passes its normal-exit evidence.

### U3c. The log agent survives a worker checkpoint and stops with 0

**Goal:** The log agent's final checkpoint for a retired worker container completes in bounded memory, and the agent exits 0 on SIGTERM. Found in the 2026-12-11 U8 legs: in the 1 GB guest the kernel killed the agent's main process at 413 MiB of anonymous memory during the worker pair's start, taking a web process with it (the 2026-12-10 1 GB failure killed a 444 MiB root PHP process the same way); in the 4 and 16 GB guests the agent exited 255 at every stop, which failed the qualification's normal-exit evidence.

**Dependencies:** none

**Files:**
- `src/Shared/Infrastructure/LogViewer/Agent/DockerLogSession.php`, `bin/log-agent.php`
- Tests: `tests/Integration/LogAgentTest.php`, `tests/Integration/LogAgentStreamingDaemon.php`

**Approach:** A followed Docker log stream whose first 50 ms read window expired empty never advanced its generator: `DockerLogSession::collect` re-read the parked empty chunk, so the source showed as following while it collected nothing, and at the final checkpoint the collector's retry recursed on that settled, incomplete session at full speed until the 512 MiB PHP limit or the kernel OOM killer stopped it. Every taken chunk, the empty one included, now counts as consumed. Separately, the agent never cleared its 250 ms collection tick, so a stopping worker never drained its event loop, Swoole forced termination after `max_wait_time`, and a cycle suspended inside a stream generator at that moment failed PHP's shutdown with status 255; a `workerExit` handler now clears the tick.

**Test scenarios:**
- A stream silent at its first read window keeps collecting and drains to its end at the final checkpoint.
- The agent exits 0 within 2 s of SIGTERM.

**Verification:** `LogAgentTest` and the agent unit tests in the CI image; the U8 legs' stops pass the normal-exit evidence. Open, not covered here: a SIGTERM during a final drain that runs longer than the exit wait still exits 255.

### U4. The worker layout setting

**Goal:** A profile field selects `split` or `compact` by size (R4; KTD3).

**Requirements:** R4

**Dependencies:** U2

**Files:**
- `src/Shared/Application/DTO/DeploymentProfile.php`, `packages/baander-deployment/src/Profiles/DeploymentField.php`, `packages/baander-deployment/src/Profiles/ImageProfile.php`, `packages/baander-deployment/src/Presets/Configuration.php`
- `src/Shared/Application/DTO/WorkerRuntimeConfiguration.php` (`childProcessCeilingFor`), `src/Shared/Interface/Console/DeploymentProfileShowCommand.php`
- `docs-book/part-1-operator-guide/configuration/deployment-profiles.md`
- Tests: `packages/baander-deployment/tests/PresetDeploymentTest.php`, `tests/Unit/Shared/Application/DTO/DeploymentProfileTest.php`, `tests/Unit/Shared/Infrastructure/Worker/DeploymentPairManifestTest.php`, `tests/Functional/Console/DeploymentProfileShowCommandTest.php`

**Approach:** Add the field as a string enum (`fromJson` rejects booleans), derive it beside `phpHeapMiB`, default `split` for an unset profile, and make the child ceiling follow the layout.

**Test scenarios:**
- The 1 and 2 GB example presets derive `compact`; the 4 GB through 64 GB presets derive `split`.
- An unset profile reads as `split`.
- `fromJson` rejects an unknown layout value.
- Changing the layout changes both recipe fingerprints.
- The control unit's child ceiling is two lower in `compact` than in `split` (one `control-loops` process replaces relay, scheduler and media).
- The execution unit's child ceiling is two lower in `compact` (one consumer and its helper replace two consumers and their helpers); the scheduled console's child still counts once.

**Verification:** `app:deployment-profile:show` prints the layout for each example preset.

### U5. The control-loops process

**Goal:** In `compact`, one process runs relay, scheduler and media (R4, R5; KTD4).

**Requirements:** R4, R5

**Dependencies:** U4

**Files:**
- `src/Scheduler/Infrastructure/Process/SchedulerWorkerRunner.php`, `src/Shared/Infrastructure/Event/RelayOutboxWorkerCommand.php`, `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php` (each gains a step form; their own loops keep using it)
- A new loop host and `bin/worker-control-loops.php`
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php` (`definitions()` per layout, and the namespace containment check for `control-loops` beside `confirmCleanExits`)
- The hosted runners' identity checks: `src/Scheduler/Infrastructure/Doctrine/DoctrineSchedulerWorkerAuthority.php` (builds the deployment lease only for `BAANDER_WORKER_ID=scheduler`), `bin/worker-scheduler.php` and the relay
- Tests: `tests/Unit/Scheduler/Infrastructure/Process/SchedulerWorkerRunnerTest.php`, `tests/Integration/SchedulerWorkerRunnerTest.php`, `tests/Unit/Shared/Infrastructure/Event/RelayOutboxWorkerCommandTest.php`, `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`, a new loop-host test

**Approach:**
1. Extract each runner's loop body into a step that does one pass and returns its next due time; the existing single-role loops call the same step, so `split` behaviour stays identical.
2. Move the scheduler from `sigprocmask` polling to the async signal disposition the others use.
3. Make each hosted runner's identity check, including the scheduler authority's lease condition, accept a `BAANDER_WORKER_ROLES` set that contains its role.
4. The host steps whichever loop is due, sleeps until the nearest due time, and on a stop signal finishes the current step and exits.
5. On reaching its soft heap threshold or its time limit the host stops admitting media jobs, keeps stepping until every media child has exited and been reaped, then exits 0; the supervisor confirms that no process outside its tracked children remains in the PID namespace and restarts it under the restart policy (U3). Every other role that reserves descendants still drains the unit on a clean exit.
6. Bound the relay's pass so no step blocks media's 50 ms reaping cadence, and measure each loop's step duration in the loop-host test.

**Test scenarios:**
- In `compact`, the control unit's definitions are supervisor, `control-loops` and the autoscaler (none at a fixed consumer count); in `split` they are unchanged.
- The host reaps a finished media child within 50 ms while the relay and scheduler have work.
- The host steps the scheduler at its one-second cadence while the relay is mid-pass.
- A stop signal during a relay pass ends the process after that pass, within the 35 s drain deadline.
- `control-loops` reaching its heap limit with a media job running waits for that job, exits 0, is restarted, and the unit stays admitted with the autoscaler untouched at generation 1.
- `control-loops` reaching its 24-hour limit with a media child running keeps admitting media jobs and exits 0 at the first step after which no media child runs.
- A stop that arrives during a heap recycle's wait drains the remaining media children.
- A `control-loops` exit that leaves a media descendant behind drains the unit with `role_failed`.
- A clean exit of any other role that reserves descendants still drains the unit.
- Each relay, scheduler and media step returns within 50 ms on the test fixtures.
- A step that throws drains the unit with `role_failed`, as a crashed single-role process does today.

**Verification:** A compact profile on a preview starts relay, scheduler and media in one process, the scheduler dispatches due work on its cadence, and a media job runs to completion.

### U5b. One consumer for both queues in the compact layout

**Goal:** In `compact`, the execution unit runs one consumer for the scheduler and async queues (R4, R10; KTD8).

**Requirements:** R4, R5, R10

**Dependencies:** U4

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php` (`definitions()` per layout, and `roleEnvironment()`, which grants the console reservation), `src/Shared/Application/DTO/WorkerRuntimeConfiguration.php` (descendant reservations and ceiling)
- `src/Scheduler/Infrastructure/Process/BoundedScheduledConsoleExecutor.php` (accepts the scheduled-consumer role from `BAANDER_WORKER_ROLES`, not only the ID `scheduled-consumer`)
- `tests/Fixtures/Worker/worker-command-check.php` and `src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php` (both classify consumers from argv today, and reject a consumer that names both queues; they classify by role set, and the transport-separation check applies in `split` only)
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`, `tests/Unit/Shared/Application/DTO/WorkerRuntimeConfigurationTest.php`, the scheduled console executor's tests

**Approach:** In `compact`, replace the consumer slots and the scheduled consumer with one definition, `messenger:consume scheduler async`, scheduler first, with the worker ID `consumer-0`, both roles in `BAANDER_WORKER_ROLES`, the console reservation and the larger descendant reservation of the two. `split` keeps separate transports, and the drill still checks that separation there.

**Test scenarios:**
- In `compact`, the execution definitions are supervisor, one consumer naming `scheduler` before `async`, and native; in `split` they are unchanged.
- A due scheduled message is handled before an older queued async message.
- The compact consumer's descendant reservation covers what both former consumers reserved.
- A scheduled console command runs under the compact consumer, and async receives are still admitted through the ledger.

**Verification:** On a compact preview, a scheduled occurrence and an async message both complete through the one consumer.

### U5c. No autoscaler at a fixed consumer count

**Goal:** A profile with equal minimum and maximum consumer counts runs no autoscaler (R9; KTD7).

**Requirements:** R5, R9

**Dependencies:** U4

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php`, `src/Shared/Infrastructure/Worker/Autoscaling/AdmissionLedger.php`, `src/Shared/Application/DTO/WorkerAutoscalingProfile.php`
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`, the admission ledger tests

**Approach:** When the autoscaling profile's minimum equals its maximum, the control unit defines no autoscaler, `AdmissionLedger::initialize` writes the target at that count, and `tryAcquire` skips the controller-freshness test for that profile only (KTD7). A scaling profile keeps the test. The autoscaler's severe-pressure brake moves into admission (KTD7): at a fixed count, admission reads the execution supervisor's published resource sample and parks at the profile's stop thresholds.

**Test scenarios:**
- A profile with minimum 1 and maximum 1 defines no autoscaler, and its consumer is admitted with the clock advanced past `maxSampleAgeMs` and no `publishDecision` call.
- A scaling profile whose last decision is older than `maxSampleAgeMs` still parks requests.
- A profile with minimum 1 and maximum 2 still runs the autoscaler, which scales between them.
- With no autoscaler, the control unit's child ceiling is one lower.
- At a fixed count, a fresh resource sample at or above `memoryStopPercent` or `pidsStopPercent` parks admission, and a fresh sample below both admits again.
- At a fixed count, a stale or missing resource sample caps an unbraked target at one consumer and keeps a braked target at 0; a fresh sample below both thresholds restores the fixed count.

**Verification:** The 4 GB qualification cold start (one consumer) runs no autoscaler and passes readiness.

### U6. Role sets in readiness and evidence

**Goal:** Readiness, identity, kill-order evidence and the qualification verifiers expect the layout's role set (R6; KTD5).

**Requirements:** R6

**Dependencies:** U5, U5b, U5c

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php`
- `packages/baander-dev-qualification/src/Fixtures/Worker/KillOrderEvidence.php`, `packages/baander-dev-qualification/src/Fixtures/Worker/ControlCapacityVerifier.php`, `packages/baander-dev-qualification/src/Fixtures/Worker/AutoscalingVerifier.php`
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerReadinessObservationTest.php`, the qualification package's verifier tests

**Approach:** Readiness classifies processes by `BAANDER_WORKER_ROLES` instead of argv alone and compares the union against the set the layout and the consumer count imply: `control-loops` with relay, scheduler and media in `compact`, one consumer with both queues in `compact`, and no autoscaler at a fixed consumer count. The runners' own identity checks already accept role sets from U5.

**Test scenarios:**
- A compact control unit with supervisor and `control-loops` (and an autoscaler only when the consumer count can change) passes readiness.
- A compact control unit missing `control-loops` fails readiness naming relay, scheduler and media.
- A compact execution unit with supervisor, one two-queue consumer and native passes readiness.
- A fixed-count profile with an autoscaler running fails readiness, and so does a scaling profile without one.
- A split control unit still requires four single-role processes.
- A process claiming a role twice across the unit fails readiness.
- In `compact`, the kill-order evidence and the control-capacity verifier accept `control-loops` in place of the relay, scheduler and media processes, and the autoscaling verifier accepts no autoscaler at a fixed consumer count.

**Verification:** The qualification cold start passes readiness at 4 GB (split) and on a compact preview.

### U7. Documentation

**Goal:** The documentation states the start-up compile, the layouts and the 1 GB claim (R1, R4).

**Requirements:** R1, R4, R7

**Dependencies:** U1-U6

**Files:**
- `docs-book/part-1-operator-guide/getting-started/system-requirements.md` (idle footprint, memory section)
- `docs-book/part-1-operator-guide/commands/app-worker.md` (the heap figure on the page U2 rewrote; it still says 256 MiB)
- `docs-book/part-1-operator-guide/configuration/deployment-profiles.md`
- `CONCEPTS.md` ("Size starting point" still lists only 4, 8 and 16 GB; a new "Worker layout" entry)

**Approach:** State behaviour and measured numbers with host, image and date; run `prose-fix` on each page.

**Test expectation:** none -- documentation; the site's `ReferencePagesTest` covers rendered tables.

**Verification:** `prose-fix` audit and the site build pass.

### U9. Readiness without PHP spawns

**Goal:** Confirming worker readiness at start starts no PHP process inside either unit, and the operator's check runs only once both units have settled (R11; KTD9).

**Requirements:** R6, R11

**Dependencies:** U6. OD1 decided (Option A).

**Files:**
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php` (the observation cadence and the record write in the run loop), `src/Shared/Infrastructure/Worker/LeasedWorkerRuntime.php` (`isReady` gets its first production caller)
- `src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php` (`observe` also returns each worker's PID and launch identity, and its Redis calls take bounded timeouts)
- A new record class beside `WorkerPeerHandshake` in `src/Shared/Infrastructure/Worker/` (write, bounded read, validation)
- `src/Shared/Infrastructure/Worker/DeploymentReadiness.php` (reads both records instead of `docker exec php`), `bin/worker-deployment.php` (the `readiness` action keeps its output and exit codes)
- `packages/baander-deployment/src/Workers/Lifecycle.php` (`ready()` waits for both records before the first `readiness` invocation)
- The supervisor's role ini gains igbinary and redis, if U10 has landed first
- Docs: `docs-book/part-1-operator-guide/workers/worker-deployment.md` and `docs-book/part-1-operator-guide/workers/background-work.md` (what `readiness` establishes), `docs-book/part-2-developer-guide/architecture/worker-runtime.md`, `CONCEPTS.md` ("Worker deployment pair": the IPC volume also carries each unit's readiness record)
- Tests: `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php`, `tests/Unit/Shared/Infrastructure/Worker/WorkerReadinessObservationTest.php`, a new `tests/Unit/Shared/Infrastructure/Worker/DeploymentReadinessTest.php`, `tests/Unit/Shared/Infrastructure/Worker/DeploymentOperatorEntrypointTest.php`, `packages/baander-deployment/tests/WorkerLifecycleTest.php`, `packages/baander-dev-environment/tests/DevelopmentWorkersTest.php` (development instances call the same `Lifecycle::ready`)

**Approach:**
1. In the supervisor, run `WorkerReadinessObservation::observe` once admission holds, every 2 s and after any tracked child launches or exits. Feed the observed PIDs and launch identities to `LeasedWorkerRuntime::isReady`, so the kernel's process table and the supervisor's own launch records must agree. Give each observation one 1.5 s deadline across both Redis endpoints, each call's read timeout set to the time left; an observation that misses it counts as failed.
2. Write the result atomically to `<unit>-readiness.json` in the boot's IPC directory, as `WorkerPeerHandshake::publish` writes the heartbeat: identity, lease epoch, both profiles, the worker-to-generation map, `ready` and a host-monotonic time. A failed observation, a child launch or exit, or a drain rewrites it with `ready: false`, recording the failure's class and source line only, as the drain cause does.
3. In `DeploymentReadiness::verify`, replace the `docker exec ... php -r` with one `docker cp <container>:<record> -` per unit, a bounded single-file tar read through the existing `$execute` transport, and validate the record as KTD9 states. The boot, lease, containment and running checks stay as they are.
4. In `Lifecycle::ready`, read `/run/baander-worker/<bootId>/<unit>-readiness.json` from both units through the deployment's Docker client every 2 s, and run the `readiness` action once both read `ready`. Find each unit's container by its `app.baander.worker.namespace`, `app.baander.worker.boot-id` and `app.baander.worker.role` labels, as `Lifecycle::running` does: the deployment package cannot load the application's `RegisteredDeploymentStart`. If they have not by the time the 90 s deadline leaves room for one operator run, run it anyway, so a failure still carries the operator's verdict and diagnostic.

**Execution note:** First confirm on a preview that `docker cp` reads a file from the tmpfs-backed IPC volume of a running unit. If it does not, read the record with `docker exec <container> cat`, which starts no PHP process. The rest of the unit is unchanged either way.

**Patterns to follow:** `WorkerPeerHandshake::publish` and `ready` (atomic write, bounded read, read-after clock); `LeasedWorkerRuntime::isReady` (external evidence checked against launch identities); the drain cause's class-and-source-line diagnostics in `WorkerSupervisorRunner`.

**Test scenarios:**
- A unit whose observation passes writes a record with `ready: true`, its lease epoch and each worker's generation.
- A missing role, a role claimed twice, or an observed PID or identity that differs from the supervisor's launch record writes `ready: false` with the failure's source line.
- A child exit or relaunch rewrites the record as not ready until the next observation passes for the new generation.
- A drain rewrites the record as not ready before the unit exits.
- A Redis endpoint that accepts connections and never answers, and one that answers each call just under its 1 s timeout, each end the observation within its 1.5 s deadline with a `ready: false` record; the supervisor's tick, lease-agent poll and heartbeat keep their cadence.
- The operator accepts two fresh matching records and reports `state: "ready"` and `readiness: "ready"`, as today.
- The operator rejects a record older than the staleness bound, one dated ahead of a clock reading taken after the read, a foreign namespace, boot or unit, an epoch other than the active lease's, a profile mismatch, a worker map that differs from the layout (split, compact and fixed-count cases), a missing record and an oversize one.
- No docker argument list the operator runs during `readiness` contains `exec`.
- `Lifecycle::ready` makes no operator invocation while either record is missing or not ready, and makes one as soon as both read ready.
- `Lifecycle::ready` still invokes the operator when the records never pass, and reports the operator's failure at the deadline.
- A development instance's start waits for both records the same way.

**Verification:** The production worker drill passes readiness. In U8's 1 GB re-run, the per-process sampler shows no PHP process started in either unit during readiness, and the first operator readiness container starts after both records read ready.

### U10. Trimmed PHP heaps in the pair

**Goal:** The pair's kernel-free processes load only the extensions they use, and every resident process returns its bootstrap's cached memory before its loop (R12; KTD10).

**Requirements:** R5, R12

**Dependencies:** U13 (the role-ini build step). If U9 has landed, the supervisor's set includes igbinary and redis; otherwise U9 adds them.

**Files:**
- The role list U13 adds under `docker/php/` (supervisor, native manager, autoscaler and lease-agent roles) and the `Dockerfile` gate
- `src/Shared/Infrastructure/Worker/DeploymentOperatorManifest.php` (the supervisor's recipe argv) and `docker/general/start-worker.sh` (the image's default entry point, which the qualification fixtures use)
- `src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php` (the native manager's and the autoscaler's argv; the trim before the supervisor's loop), `src/Shared/Infrastructure/Worker/LeaseAgentProcess.php` (the lease agent's argv, which the retirement probe shares)
- The trim points: `src/Shared/Infrastructure/Worker/NativeExecutionDaemon.php`, `src/Shared/Infrastructure/Worker/Autoscaling/AutoscalingRunner.php`, `bin/worker-control-loops.php` and `bin/worker-media.php` (their ready closures), `bin/worker-scheduler.php`, `src/Shared/Infrastructure/Event/RelayOutboxWorkerCommand.php`, and a new lowest-priority `WorkerStartedEvent` subscriber for the consumer in `src/Shared/Infrastructure/Messenger/`
- Docs: `docs-book/part-2-developer-guide/architecture/worker-runtime.md` (how each child is launched)
- Tests: `packages/baander-images/tests/ApplicationBuildContractTest.php` (the start script's argv), `tests/Unit/Shared/Infrastructure/Worker/DeploymentOperatorManifestTest.php` (the recipe argv and fingerprint), `tests/Unit/Shared/Infrastructure/Worker/WorkerSupervisorRunnerTest.php` (child argv), the lease-agent process tests, a test for the consumer's subscriber

**Approach:**
1. Add the four roles to the role list: supervisor (pcntl, pdo_pgsql, and igbinary and redis once U9 is in), native manager (pcntl), autoscaler (pcntl, igbinary, redis) and lease agent (pdo_pgsql). The build gate loads each.
2. Start each with `-n -c <role ini>` ahead of its `-d memory_limit`: the supervisor through the recipe argv and `start-worker.sh`, the native manager and the autoscaler through `WorkerSupervisorRunner`, the lease agent and the retirement probe through `LeaseAgentProcess`. Kernel processes and every descendant keep `PHP_BINARY` without flags.
3. Call `gc_mem_caches()` once where each resident process's bootstrap ends: before the supervisor's, native manager's, autoscaler's, split scheduler's and relay's loops, in the ready closures of control-loops and split media, and in the consumer's subscriber, which runs after the other `WorkerStartedEvent` subscribers. Use a small named helper, as `WorkerMemoryMaintenance` calls it for web.
4. On a compact preview, measure each process's anonymous and OPcache shared memory before and after, and record both in `ROADMAP.md`. Whether the trim holds under work is U8's to show.

**Execution note:** A role ini must give its process every setting the default configuration gives it, not just fewer extensions: `php.ini`, OPcache on, URL wrappers off, the memory limit. A missing ini with `-n` falls back to a PHP with no extensions and OPcache off, so the gate checks that each ini exists in every image that starts the process.

**Patterns to follow:** `WorkerMemoryMaintenance` in `src/Shared/Infrastructure/Swoole/` (the trim); the existing `-d memory_limit` argv in `WorkerSupervisorRunner` (flags before the script).

**Test scenarios:**
- The supervisor's recipe argv carries `-n -c` with its role ini before the script and keeps `-d memory_limit`; the recipe fingerprint changes.
- The native manager's, the autoscaler's, the lease agent's and the retirement probe's argv carry their role inis; the argv of the consumer, control-loops, the split relay, scheduler and media, a media job and a scheduled console child carry none.
- Loaded in the worker image, each role ini has OPcache on with `enable_cli`, `allow_url_fopen` off, the memory limit `-d` gives it, and exactly its shared extensions.
- A supervisor started from its role ini passes its pcntl check and time-zone guard; the native manager serves a native command; the lease agent acquires, renews and observes; the autoscaler samples the queue.
- The consumer's subscriber calls the trim once per worker start, after the heartbeat subscriber.
- The production worker drill passes with the role inis.

**Verification:** On a compact preview each supervisor holds about 14 MiB anonymous memory, against 22.3 measured on 2026-12-11, and the native manager about 12. U8's sample records every process of the pair.

### U11. Web's health check over HTTP

**Goal:** Web's container health check asks the running server over HTTP at every size, and no one-shot helper built from the application image inherits a probe (R13; KTD11).

**Requirements:** R13

**Dependencies:** None in this plan. OD2 decided (Option A).

**Files:**
- `Dockerfile` (the production stage's `HEALTHCHECK`, and the comment above the memory-limit `RUN` that says the HEALTHCHECK CLI reads it)
- `packages/baander-deployment/src/Preset.php` (`--no-healthcheck` in `seedVolume`, `compileKernelCache`, `migrate` and `initializeSecrets`)
- `docker-compose.yml` (the development `app` service's own console check, so both checks probe the same way)
- `src/Shared/Interface/Console/HealthCheckCommand.php` (the docblock that calls it the image's container health check)
- Docs: `docs-book/part-1-operator-guide/operations/health-and-metrics.md`, `docs-book/part-1-operator-guide/commands/app-health-check.md`, `docs-book/part-1-operator-guide/configuration/deployment-profiles.md` (the memory-limit paragraph)
- Tests: `packages/baander-images/tests/ApplicationBuildContractTest.php`, `packages/baander-deployment/tests/PresetDeploymentTest.php`, `tests/Functional/Controller/HealthCheckControllerTest.php`, and `tests/Unit/Shared/Interface/HealthCheckWorkerOutageTest.php` and `HealthCheckMemoryPressureTest.php`, whose names call the command's exit code the container check

**Approach:**
1. Measure web's time from container start to its first `/ready` answer on a 1 GB preview, and set the start period above it with margin. Rely on Docker's start interval, 5 s by default since Engine 25, to poll inside the start period; first check whether the image build accepts `HEALTHCHECK --start-interval` and whether the docs name a minimum Docker version, and set it shorter if both allow.
2. Replace the `HEALTHCHECK` command with curl as KTD11 states: `--fail`, `--silent`, `--noproxy '*'`, `--max-time 4`, against `http://127.0.0.1:9501/ready`. Keep the 30 s interval, the 5 s timeout and three retries.
3. Add `--no-healthcheck` to the four preset helpers that run the application image.
4. Point the development compose file's `app` check at the same probe.
5. Rewrite the pages that say the Docker check runs `app:health:check`. Keep every page that runs the command by hand: it stays the diagnostic.

**Patterns to follow:** the observer's `--no-healthcheck` in `packages/baander-dev-qualification/src/Fixtures/Qualification/Observer.php` (446de2499).

**Test scenarios:**
- The application image's health check is the curl command against `127.0.0.1:9501/ready` with `--fail` and `--noproxy '*'`, a `--max-time` under the 5 s timeout, and the start period U11 measured; the worker and operator images keep `NONE`.
- `/ready` answers 200 exactly when `app:health:check` exits 0, with PostgreSQL down, with Redis down, with the messenger heartbeat missing and under memory pressure.
- In a container of the application image under `cap_drop ALL`, `no-new-privileges` and the `www-data` user, the probe exits 0 against a serving server, non-zero on a 503, non-zero on a refused connection, and non-zero within its `--max-time` against a server that accepts and never answers.
- A dual-stack preset's web, listening on `::`, passes the probe on `127.0.0.1`.
- Every application-image helper `Preset::start` runs carries `--no-healthcheck`; the rendered web service still carries no health-check override, and the gateway still waits on `service_healthy`.

**Verification:** A preview starts with web healthy and the gateway up. In U8's 1 GB re-run, the sampler shows no `app:health:check` process, and web turns healthy within one start interval of its first answer.

### U12. PostgreSQL backends: direct migrations, JIT by evidence

**Goal:** Confirm the probe's account of the pooled backends' memory on a real deployment, end the migrations' session with the migrations, and turn JIT off where the evidence or the owner supports it (R14; KTD12).

**Requirements:** R14

**Dependencies:** None; the direct route does not wait on the measurement. If the measurement finds no statement that JIT compiled, JIT stays on (OD3 Option A).

**Files:**
- `packages/baander-deployment/src/Database/Pooler.php` (a direct URL beside `Pooler::urls`; the class docblock and the `DIRECT_CONNECTIONS` docblock, which say migrations use the application alias), `packages/baander-deployment/src/Preset.php` (`migrate` passes the direct URL)
- `docker/postgres/pooler/pgbouncer.ini` (the comment naming migrations among the alias's clients)
- If JIT goes off: `packages/baander-deployment/src/Database/PostgresConfiguration.php` and the regenerated `docker/postgres/conf/postgresql.conf`; `packages/baander-deployment/src/Database/PostgresSettings.php` verifies the value
- Docs: `docs-book/part-1-operator-guide/getting-started/deployment-topology.md`, `docs-book/part-1-operator-guide/getting-started/installation.md`, `docs-book/part-1-operator-guide/maintenance/upgrading.md`, `docs-book/part-1-operator-guide/maintenance/credential-rotation.md`; `CONCEPTS.md` ("Connection pooler": migrations connect directly)
- `.agents/skills/postgres-remediation/references/extensions.md` ("Size memory per PGroonga backend": the PostgreSQL 18 load trigger, re-measured on PGroonga 4.1.0)
- Tests: `packages/baander-deployment/tests/PresetDeploymentTest.php` (`testMigrationsTransferGeneratedCredentialsThroughTheRealDisposableWrapper` and, if JIT goes off, `testDevelopmentDatabaseConfigurationIsTheRenderedDefaultDeployment`), `packages/baander-deployment/tests/PresetPostgresSettingsTest.php`

**Execution note:** Run this unit through the postgres specialist (`.agents/agents/postgres.md`) and follow the postgres-remediation skill (`.agents/skills/postgres-remediation/SKILL.md`): audit the touched connection and configuration code against Don't Do This, remedy, verify, and state any exception. The specialist is the one writer of the extension inventory update, which is reviewed with the implementation.

**Approach:**
1. Measure, read-only, on a deployment of `deploy/preset/example-1gb-remux.json`, just before the worker pair starts and again after the qualification library's maintenance. For each PostgreSQL process: `Pss_Anon` from `smaps_rollup`, whether `/proc/<pid>/maps` maps `libgroonga` or `llvmjit`, and its current command line. Map the backends to roles and last statements with `pg_stat_activity` (as `postgres` over the local socket), and the pooled ones to their ages with PgBouncer's `SHOW SERVERS`. After maintenance, read `pg_stat_statements` for rows with `jit_functions > 0`. Record the numbers in `ROADMAP.md`. A result that contradicts the Problem Frame's account stops the JIT step until the plan is revised.
2. Independently of step 1, since a direct route ends the migrations' session whatever the backends hold, give `Preset::migrate` a `DATABASE_URL` for `postgres:5432` with the application role, password and database (KTD12). The secrets helper, web and both units keep the pooled URLs.
3. If step 1 found a statement that JIT compiled, add `jit = off` to `PostgresConfiguration::render` at every size, regenerate the development configuration, and let `PostgresSettings` verify the effective value. If it found none, follow OD3's answer.
4. Update the pages, the concept entry and the docblocks that say migrations run through the pooler, and the extension inventory with the probe's PostgreSQL 18 figures.

**Patterns to follow:** the development rehearsal's direct migration in `packages/baander-dev-environment/src/Runtime/Database.php`; `Pooler::urls` for the URL shape.

**Test scenarios:**
- The migration helper's `DATABASE_URL` names `postgres:5432` with the application role and the deployment's database; every other helper and service keeps the pooler URLs.
- On a disposable deployment, after the migrations the pooler holds no server connection and PostgreSQL no client backend left from them.
- The migrations pass at the 1 GB connection budget (`max_connections` 16) with the pooler running.
- If JIT goes off: every size renders `jit = off`; `verifyPostgres` accepts a server whose effective `jit` is off from the configuration file and refuses one where it is on; the development configuration still equals the 16 GB render.

**Verification:** In U8's 1 GB re-run, no backend from the migrations remains when the pair starts, and the per-backend record shows which libraries each client backend mapped.

### U13. The log agent without OPcache

**Goal:** The log agent runs with OPcache off and only the extensions it uses, through a role ini the image build generates (R15; KTD13).

**Requirements:** R15

**Dependencies:** None

**Files:**
- `Dockerfile` and a new role list with its generator under `docker/php/`: generate the role inis in the runtime stage and again in the production stage after its `php.ini` and memory ini, and gate each one
- `packages/baander-deployment/src/Observability/LogCollection.php` (`service()`'s command, which presets and development instances share)
- `src/Shared/Infrastructure/Worker/DockerWorkerContainment.php` (the checkpoint client's argv)
- `docker-compose.yml` (the hand-run stack's log agent command)
- `packages/baander-dev-ci/src/Backend/Runtime.php`, if the CI lane that runs without Swoole must also strip Swoole from role inis
- Docs: `docs-book/part-1-operator-guide/operations/log-viewer.md` (the command for a separately managed agent)
- Tests: `tests/Integration/LogAgentTest.php`, the `LogCollection` tests in `packages/baander-deployment/tests/`, `packages/baander-images/tests/ApplicationBuildContractTest.php`

**Approach:**
1. Add the generator: for each role it concatenates the stage's `php.ini`, the Baander inis that role keeps and its `extension=` lines in load order, into one file per role under the PHP configuration directory. The log-agent role leaves out `baander-opcache.ini` and loads sockets, swoole and zip.
2. Gate each role ini in the build: it loads, it has exactly its extensions, OPcache matches the role, `allow_url_fopen` is off, and the memory limit matches the default configuration. For the log agent, repeat the existing log viewer gate under its ini (curl, mbstring, sqlite3, xml, zip and zlib loaded, SQLite FTS5 with the trigram tokenizer).
3. Start the agent and its checkpoint client with `-n -c <log-agent ini>`, in `LogCollection::service`, `DockerWorkerContainment` and the hand-run compose stack.

**Patterns to follow:** the Dockerfile's CLI OPcache gate and log viewer gate in the runtime stage.

**Test scenarios:**
- The rendered log-agent service runs `php -n -c` with the log-agent ini before `bin/log-agent.php`, for a preset and for a development instance.
- Under its ini the agent has OPcache off, sockets, swoole and zip as its only shared extensions, and `allow_url_fopen` off.
- Started from its ini, the agent answers a query, follows a container's log, completes a checkpoint and exits 0 on SIGTERM.
- The checkpoint client run through `docker container exec` uses the same ini and completes.
- The CI image carries the role inis, so the integration test starts the agent with its ini.

**Verification:** On a preview the idle log agent measures about 32 MiB PSS, against 55.6-56.6 with the default configuration, and holds no OPcache shared memory; U8's sample records it.

### U14. Per-process evidence and a lighter maintenance poll in the harness

**Goal:** The qualification harness records the per-process evidence that U8 and the verification of U9-U13 read, and its own maintenance poll stops starting PHP in the guest at a rate the product never does (R7).

**Requirements:** R7

**Dependencies:** None

**Files:**
- `packages/baander-dev-qualification/src/Fixtures/Qualification/HostSampler.php` and `Observer.php` (per-process sampling)
- `packages/baander-dev-qualification/src/Fixtures/Qualification/Qualification.php` (`waitMaintenance`, `diagnostics`) and `Application.php` (`queues`)
- Tests: the host sampler's and the maintenance wait's tests in `packages/baander-dev-qualification/tests/`

**Approach:**
1. Today the observer's `HostSampler` samples once a second, records `VmRSS`, and keeps a command line only for FFmpeg; the 2026-12-11 per-process figures came from an untracked measurement script. Through the start window, sample every 0.5 s and record for every process `Pss`, `Pss_Anon` and `Pss_Shmem` from `smaps_rollup` and its current command line in each sample, so a PostgreSQL backend's title stays current; for PostgreSQL processes, also record whether `maps` names `libgroonga` or `llvmjit`. Label every process the harness itself starts, so a report separates harness memory from the deployment's.
2. After the leg's library maintenance, record the `pg_stat_statements` rows with `jit_functions > 0`.
3. Lighten the maintenance poll. Each pass of `Qualification::waitMaintenance`, every 5 s for the length of maintenance, boots `bin/console app:server:stats` in web for diagnostics, starts `php` in web for the queue depths and `php -r` in the observer for its clock. Run the diagnostics' console boot once per scenario and on a failure, and start at most one PHP process per pass.

**Patterns to follow:** 446de2499, which took the observer's inherited health check off the guest.

**Test scenarios:**
- Over a fixture `/proc`, the sampler records `Pss`, `Pss_Anon`, `Pss_Shmem` and the current command line for every process, and library presence for PostgreSQL processes.
- A process whose command line changes between samples is recorded with each one.
- Processes the harness starts carry the harness label in the samples.
- A maintenance wait of N passes starts at most N PHP processes and one console boot, plus one on a failure.

**Verification:** The qualification package suite passes; U8's re-run carries the per-process samples and labels the harness's processes.

### U8. Acceptance in the guests

**Goal:** The 1 GB leg passes and the 4 GB and 16 GB legs hold (R7, R8).

**Requirements:** R7, R8

**Dependencies:** U1-U6, U3b, U3c, U9-U14 (a first 1 GB run after U3 records the supervisor and cache levers alone)

**Files:** `ROADMAP.md`

**Approach:**
1. After U3, run the 1 GB leg once and record the idle worker pair's PSS against the Problem Frame's allowance, with the remaining gap, in `ROADMAP.md` before U4-U6 start.
2. After U6, U3b and U3c, run the 1 GB leg on images built from the landed tree. Done on 2026-12-11 on images from b1cfa33f7: it failed readiness, and the Problem Frame records the per-process measurement. Record that run and its measurement in `ROADMAP.md`.
3. If OD1 or OD2 is still open once U10, U12, U13 and U14 have landed, run the 1 GB cold start once on images from the landed tree. Record each landed lever's saving at the start's low point and the remaining gap against the Problem Frame's shortfall of about 105-120 MiB in `ROADMAP.md`, so the owner answers against a measured gap.
4. After U9-U14 land, rebuild the qualification images from the landed tree and re-run the 1 GB leg (cold start, original-overlap, fresh-copy-overlap, one player) in the 1 GB guest with swap off, with U14's per-process sample. Then run the 4 GB and 16 GB legs against their 2026-12-10 baselines on Debian 13, which `ROADMAP.md` records.
5. Record each leg's peaks, PSI and image digest; for the 1 GB start and each 1 GB scenario, the lowest MemAvailable and the processes present at that moment with their PSS; and after the leg's maintenance, the statements JIT compiled, if any.

Three harness defects found in the 2026-12-11 legs are fixed in `packages/baander-dev-qualification`; the re-run uses them, with U14:
- 34c0113c1: a generated library public ID that began with a dash reached the console as an option; console arguments now follow the end-of-options marker.
- a488d3dd9: the observer, confined by Docker's default AppArmor profile, could not read `/proc/<pid>/exe` of runc's init processes, so 3.6-4.7 % of samples listed missing telemetry; it now runs without an AppArmor profile.
- 446de2499: the observer inherited the application image's 30 s `HEALTHCHECK`, a console boot charged to the guest; it now starts with `--no-healthcheck`.

**Test expectation:** none -- measurement unit.

**Verification:** All three legs' reports pass; the roadmap entry names the digest, the guests and both baselines.

---

## Verification Contract

- Unit suites in the CI image for each touched area: `tests/Unit/Shared/Infrastructure/Worker/`, the scheduler, autoscaler and relay runner tests, and `tests/Unit/Shared/Application/DTO/` for the profile.
- Package suites: `packages/baander-deployment/tests/` (`PresetDeploymentTest`, `WorkerLifecycleTest`), `packages/baander-dev-qualification/tests/`, `packages/baander-images/tests/ApplicationBuildContractTest.php`.
- The production worker drill (CI step "Production worker lifecycle and dependencies") after U2, U5, U6, U9 and U10.
- U9: the worker unit suites above, `DeploymentOperatorEntrypointTest` and the new `DeploymentReadinessTest`, `packages/baander-deployment/tests/WorkerLifecycleTest.php` and `packages/baander-dev-environment/tests/DevelopmentWorkersTest.php`.
- U10 and U13: an image build, whose gates load every role ini, then `ApplicationBuildContractTest`, `DeploymentOperatorManifestTest`, `WorkerSupervisorRunnerTest`, `tests/Integration/LogAgentTest.php` and the `LogCollection` tests in the CI image; per-process memory on a compact preview before and after.
- U11: the image build, `ApplicationBuildContractTest`, `PresetDeploymentTest`, `HealthCheckControllerTest` and the health-check command tests; a preview start with web healthy and the gateway up.
- U12: the postgres-remediation skill's verification on a disposable PostgreSQL from the project's database image, with its extensions; `PresetDeploymentTest` and `PresetPostgresSettingsTest`.
- U14: the qualification package suite in the CI image.
- `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` under both configurations on changed PHP, `composer check:imports`, and `.php-cs-fixer.tooling.php` on package and `scripts` files.
- `prose-fix` on every changed documentation page.
- Measurement: the qualification harness in the libvirt guests (U8).

## Definition of Done

- U1-U14 landed with their gates green and recorded in `ROADMAP.md` with suite counts. U9 and U11 take the shape of the owner's answers to OD1 and OD2, and drop out if an answer keeps today's contract; U12's JIT step follows OD3 if its measurement leaves it open.
- The 1 GB leg passes all three scenarios; the 4 GB and 16 GB legs show no regression against their 2026-12-10 baselines on Debian 13.
- No code from abandoned approaches remains in the diff.
- The requirements page and `CONCEPTS.md` state the 1 GB claim with host, image and date.
