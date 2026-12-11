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
- **Means:** One compiled Symfony container per deployment start instead of one per container (KTD1), a kernel-free worker supervisor and autoscaler (KTD2, KTD6), no autoscaler where the consumer count is fixed (KTD7), and on the 1 and 2 GB presets a compact layout: the control unit's relay, scheduler and media coordinator share one process (KTD3, KTD4) and the execution unit's one consumer drains both queues (KTD8).
- **Product authority:** The owner decided on 2026-12-08, after the 1 GB leg failed: improve the code so 1 GB runs, planning both levers, with the compiled container produced once per start at runtime. On 2026-12-10, after the 1 GB leg on the U1-U3 images still failed and the pair measured 513 MiB PSS mid-start at 4 GB against the 300 MiB budget, the owner chose three further cuts: no autoscaler at a fixed consumer count, one consumer for both queues in the compact layout, and the media coordinator inside `control-loops`. This plan supersedes one non-goal of `docs/plans/2026-12-05-2145-preset-ladder-and-requirements-plan.md` ("no change to the worker pair's shape"), and only for the 1 and 2 GB sizes.
- **Execution profile:** One delivery on `master` as local commits, one per unit, pushed to both remotes at verified checkpoints. Gates per unit are in the Verification Contract. Measurement units run the qualification harness in the libvirt guests and record raw numbers in `ROADMAP.md`. The lead agent finishes and ships.
- **Stop conditions:**
  - Stop and ask before adding any container CPU, memory or PID limit (standing decision: capacity is bounded by transcode slots).
  - Stop and ask before removing or narrowing a capability beyond the three cuts the owner chose on 2026-12-10; every other role keeps running at every size.
  - Stop and ask if the compiled container turns out to depend on per-container runtime values, which would make a shared cache wrong.
  - Stop and ask if U8 still fails at 1 GB after every unit has landed; the next levers (web, PostgreSQL, log agent) change other services' sizing and need the owner.
- **Open blockers:** None.

---

## Product Contract

### Summary

The plan cuts the worker pair's fixed memory so the 1 GB remux starting point starts and serves its claim. Every size gains a single compile per start and lighter supervisors, and a size with a fixed consumer count runs no autoscaler. The 1 and 2 GB sizes also run the control unit's relay, scheduler and media coordinator in one process and drain both queues with one consumer.

### Problem Frame

U5 of the preset-ladder plan ran the 1 GB remux leg on 2026-12-08 in a 959 MiB libvirt guest with no swap. `start` failed after about ten minutes: worker readiness was never confirmed, memory pressure stalled some tasks 99 % and all tasks 86 % of the time, and nothing was OOM-killed.

Proportional memory measured on the persistent instance (4ec20fca0) shows where it goes. The worker pair holds about 840 MiB across nine PHP processes. Each unit's supervisor (`bin/console app:worker`) holds 228 MiB, 134 MiB of it OPcache: the production image deletes `var/cache` (`Dockerfile`, commit 6283e6a79, so the kernel builds with runtime configuration), every container therefore compiles the Symfony container cold, and in each worker unit the supervisor is the process that compiles. `docs/optimize/http-worker-opcache-report.md` measured a cold compile at about 133 MiB of OPcache and 7,564 classes against 703 for a warm boot. CLI OPcache is per process, so each of the other seven processes holds its own 12-38 MiB copy of the code it runs. At `start`, web, control and execution compile at the same moment.

On the 4 GB guest the idle deployment measured: execution 621 MiB, control 463 MiB, web 417 MiB, PostgreSQL 355 MiB, log agent 61 MiB, Redis, pooler, gateway and proxy about 38 MiB together. The services other than the worker pair need roughly 350 MiB at the 1 GB sizing (estimate from the 4 GB numbers scaled to one web worker and 32 MiB of shared buffers), which leaves the pair about 300 MiB beside page cache and one remux job.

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

**Claim**

- R7. The 1 GB remux leg passes in the libvirt guest: cold start, original-overlap and fresh-copy-overlap with one player, swap off.
- R8. The 4 GB and 16 GB legs show no regression against their 2026-12-08 baseline runs.

### Success Criteria

- The 1 GB leg's report shows `status: passed` for all three scenarios, with its memory peaks recorded in `ROADMAP.md`.
- The idle worker pair at 1 GB measures at or below about 300 MiB PSS (the budget in the Problem Frame), recorded with the image digest.

### Scope Boundaries

- No change to web, PostgreSQL, Redis, pooler or log-agent sizing; if U8 fails after the worker work lands, the plan stops (stop condition).
- No container memory, CPU or PID limits.
- No merge of the two worker units into one container: about fifteen sites hard-code the pair, the units carry different kill-order scores, and only execution has device access.
- No fold of the scheduled consumer into the async consumer at 4 GB and up. In the compact layout the owner accepted that delay on 2026-12-10 (R10).
- No change to the lease agent's per-operation process. It is a transient spawn every renewal with a 2 s timeout; it costs memory only while it runs, and its isolation is a protocol non-goal of the idle-cost plan. Revisit if U8 shows lease timeouts under pressure.
- No per-size OPcache reservation changes: a smaller `opcache.memory_consumption` saves nothing unless the cache fills, which the measurements do not show.
- No ARM64 or Raspberry Pi work.

#### Deferred to Follow-Up Work

- The Raspberry Pi 3 B+ claim, with the ARM64 image workstream.
- Re-running the household memory table (U5 of the preset-ladder plan) at 1 GB once U8 passes.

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
- KTD6. The autoscaler gets a kernel-free entry point like the supervisor's, at every size: `bin/worker-autoscaler.php` boots the kernel only to fetch `worker.autoscaling_runner`, which is built from plain objects (`RedisQueueSampler`, `AdmissionLedger`, `ResourceChannel`, `AutoscalingPolicy`). It stays its own process with its first-generation identity unchanged. (session-settled: user-directed — chosen over folding it into `control-loops`: see KTD4.)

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

### Assumptions

- The compiled container holds no per-container values; `%env()%` placeholders resolve at runtime. U1 verifies this before anything mounts the cache (stop condition).
- Symfony's runtime cache pools tolerate concurrent writers in one cache directory, as they do under multi-worker web servers. U1 checks the pools the image actually writes.

### Sequencing

U1 first: every later measurement depends on warm boots. U2 and U3 follow, with U3b and U3c for the stop's normal-exit evidence, and are measured at 1 GB (U8's first run) before U4-U6 land, so the record shows what each lever bought. U4 adds the layout, U5 the control-loops process with media, U5b the compact consumer and U5c the fixed-count autoscaler; U6 makes readiness and evidence expect each layout's role set. U7 documents, U8 accepts.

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

### U8. Acceptance in the guests

**Goal:** The 1 GB leg passes and the 4 GB and 16 GB legs hold (R7, R8).

**Requirements:** R7, R8

**Dependencies:** U1-U6, U3b, U3c (a first 1 GB run after U3 records the supervisor and cache levers alone)

**Files:** `ROADMAP.md`

**Approach:**
1. After U3, run the 1 GB leg once and record the idle worker pair's PSS against the Problem Frame's allowance, with the remaining gap, in `ROADMAP.md` before U4-U6 start.
2. After U6, rebuild the qualification images from the landed tree and re-run the 1 GB leg (cold start, original-overlap, fresh-copy-overlap, one player) in the 959 MiB guest, and the 4 GB and 16 GB legs against their 2026-12-08 baselines.
3. Record each leg's peaks, PSI and image digest.

The 2026-12-11 legs exposed two harness defects, fixed in `packages/baander-dev-qualification`: a generated library public ID that began with a dash reached the console as an option, and the observer, confined by Docker's default AppArmor profile, could not read `/proc/<pid>/exe` of runc's init processes, so 3.6-4.7 % of samples listed missing telemetry.

**Test expectation:** none -- measurement unit.

**Verification:** All three legs' reports pass; the roadmap entry names the digest, the guests and both baselines.

---

## Verification Contract

- Unit suites in the CI image for each touched area: `tests/Unit/Shared/Infrastructure/Worker/`, the scheduler, autoscaler and relay runner tests, and `tests/Unit/Shared/Application/DTO/` for the profile.
- Package suites: `packages/baander-deployment/tests/` (`PresetDeploymentTest`, `WorkerLifecycleTest`), `packages/baander-dev-qualification/tests/`, `packages/baander-images/tests/ApplicationBuildContractTest.php`.
- The production worker drill (CI step "Production worker lifecycle and dependencies") after U2, U5 and U6.
- `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` under both configurations on changed PHP, `composer check:imports`, and `.php-cs-fixer.tooling.php` on package and `scripts` files.
- `prose-fix` on every changed documentation page.
- Measurement: the qualification harness in the libvirt guests (U8).

## Definition of Done

- U1-U8 landed with their gates green and recorded in `ROADMAP.md` with suite counts.
- The 1 GB leg passes all three scenarios; the 4 GB and 16 GB legs show no regression against their 2026-12-08 baselines.
- No code from abandoned approaches remains in the diff.
- The requirements page and `CONCEPTS.md` state the 1 GB claim with host, image and date.
