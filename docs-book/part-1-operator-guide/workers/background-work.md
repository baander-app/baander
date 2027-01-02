# Background work

A scan request can be accepted while its files have yet to appear in the catalog.
The web application records and queues work; the worker deployment carries it
through discovery, ingestion and any requested enrichment. A responsive web page
therefore does not establish that background work is progressing.

This chapter explains that path and the worker pair that runs it. Use
[Library management](../media/library-management.md) for scan procedures,
[Monitoring](../operations/README.md) for progress and failure signals, and the
[worker deployment reference](worker-deployment.md) for the exact
manifest, credentials and host commands.

## The worker deployment pair

A worker deployment is two containers with one deployment namespace and boot
identity. They share a private IPC volume for coordination and native execution.
The web container has no access to that volume or to Docker's socket.

| Unit | Responsibilities |
|------|------------------|
| Control | Renews the database deployment lease; supervises the outbox relay, scheduler poller and media coordinator, and the autoscaler when the consumer count can change. |
| Execution | Runs ordinary `async` consumers, the `scheduler` consumer and the native execution daemon. Runs probes, encoders, media CPU helpers and scheduled console children. |

The profile's [worker layout](../configuration/deployment-profiles.md#worker-layout)
decides how many processes carry these roles. In `split`, each control role and
the `scheduler` consumer run as processes of their own. In `compact`, the layout of
the 1 and 2 GB starting points, one `control-loops` process runs the outbox relay,
scheduler poller and media coordinator, and `consumer-0` consumes `scheduler` as
well as `async`.

The lease gives one admitted boot authority to work in its namespace. Both units
must exchange matching boot and lease-epoch evidence before admitting business
work; execution also needs its native daemon ready. A running container alone
does not establish that these conditions hold. Startup fails if the pair cannot
reach admission within 90 seconds.

The host controller creates and starts the pair from an admitted version 9
manifest. The complete-stack preset starts this pair through its host controller;
starting only the web Compose service does not start workers. Worker runtime uses the credentials
and image selected for that pair, separately from web configuration. See
[Configuration](../configuration/README.md#where-a-change-takes-effect) before changing either.

The [startup profile](../configuration/deployment-profiles.md#deployment-capability-and-size) binds both
units and web to the same capability and size. `transcode` permits encoding, with
the video and audio [media slots](../configuration/deployment-profiles.md#media-slots) it was started
with; `remux` runs its configured shared copy slots, with no audio or video
encoding. Every capability and worker layout retains the scheduler, outbox relay
and media coordination. Change capability or size by replacing the admitted
deployment, not by changing a running worker's environment.

## From request to result

Several mechanisms carry background work. They have different records and failure
signals, so start by identifying which phase has stopped.

1. **The request records or dispatches work.** Web scans enter the `async` queue.
   A console scan performs discovery in the calling process and records its job
   monitor entry there. Both can produce directory work for later ingestion.
2. **The outbox hands committed events onward.** For directory ingestion, the
   database retains an outbox event describing the accepted directory. Control's
   relay publishes its `FilesDiscovered` message to `async` and records the relay
   acknowledgment. A recorded directory or outbox entry is not an ingested track.
3. **An execution consumer handles the message.** Ordinary consumers receive
   `async` work such as ingestion, metadata, covers and notification delivery.
   Their generated consumer identities distinguish the deployment, boot, role and
   launch generation; do not replace them with a shared custom consumer name.
4. **The feature records its result.** Check its job status and resulting catalog
   or delivery state. Work can dispatch further work, so one completed job need
   not mean the whole user operation has finished.

The queues live in Redis. Job monitor history and Messenger's `failed_messages`
records live in PostgreSQL; outbox records also live in PostgreSQL. Queue state,
job history and catalog state answer different questions. See
[Storage and data](../getting-started/storage-and-data.md#what-must-be-preserved) for preservation and
[Monitoring](../operations/README.md) for the available views.

### Retries and failures

Both `async` and `scheduler` use three configured retries with increasing delay.
Recoverable exceptions can request further retries, so this is not a universal
limit on how many times work can run. Exhausted Messenger deliveries go to the
PostgreSQL failure transport, where the failure can be inspected before a manual
retry. Retry and removal are state-changing actions; use the procedure in
[Monitoring](../operations/README.md), after correcting the cause.

The outbox has a separate retry record. Its relay uses backoff and marks an event
dead-letter after five failed attempts. A Messenger failure retry does not reset
that outbox record. Inspect relay errors when accepted directories do not reach
ingestion. Do not clear Redis, delete database rows or launch another independent
relay as a general recovery step.

## Scheduled work

Schedules describe when a registered job should run. Control's scheduler records
durable occurrences in PostgreSQL and relays those occurrences to the separate
Redis `scheduler` transport. Execution's scheduler consumer handles them under the
worker deployment's authority. In the `compact` layout that consumer is
`consumer-0`, which polls `scheduler` before `async`: a due occurrence goes ahead
of queued ordinary work, but it can wait behind the message `consumer-0` is
handling, such as a long scan. Recovery passes can materialize pending schedule
intents; publication to Redis still does not establish execution success.

The scheduler records its own last result. Read that result as well as the queue
and worker state: a handler can return after recording a failed or skipped job.
For example, the seeded recommendations schedule runs daily but generates nothing
while `recommendations.auto_generate` is off. See
[Scheduled recommendations](../configuration/server-settings.md#scheduled-recommendations).

A scheduled console command runs in execution as a child of the consumer that
takes the `scheduler` queue, `consumer-0` in the `compact` layout. That consumer
starts the command itself rather than through the native daemon, with the
profile's PHP heap as its memory limit. The manifest's `scheduledConsoleMiB`
enables it with a value of at least the profile's PHP heap plus 64 MiB, 320 at the
default 256 MiB heap; `0` disables scheduled console execution. If completion
becomes uncertain, the scheduler records the failure and pauses the active
schedule to avoid dispatching duplicate work. Establish deployment containment and
inspect the job before resuming it. See
[Scheduler commands](../commands/README.md#scheduler) for schedule administration.

## Admission and native work

Worker admission binds the pair to its declared profile and storage. The worker
containers carry no CPU, memory or PID limit and no CPU set; the media slots and
the ordinary concurrency bound their work. The manifest is an operating recipe,
not a measurement of what any library will need. Its measured concurrency example
has workload and host limits documented in the
[worker deployment reference](worker-deployment.md).

Execution starts all configured ordinary consumer slots at boot. The autoscaler,
where one runs, changes the **ordinary admission target**: how many slots may
acquire permission to receive work. Lowering the target parks free slots before
their next receive. It does not remove the processes, reclaim their memory or
interrupt a handler.
An **occupied permit** remains held through handling, acknowledgment, retry
publication and keepalive. A reduction waits for occupied permits to drain before
admitting more work.

Missing or stale queue/resource measurements prohibit growth and reduce ordinary
admission to at most one. Without container limits, the execution supervisor's
resource sample measures its unit against the host: its CPU use over all host
CPUs, its memory over the host's memory and its processes over the kernel's task
limit. Severe memory or PID pressure closes ordinary admission; fresh samples are
needed for recovery. Missing consumer evidence stays unknown; it does not count as
an idle consumer or an empty queue. Check the decision reason and evidence age
before treating low concurrency as a fault.

A fixed consumer count has no autoscaler. When the manifest's autoscaling profile
sets `minimumConcurrency` equal to `maximumConcurrency`, control starts none, and
admission sets the target itself. Each consumer's request for a permit reads the
execution unit's latest resource sample, measured as above, and sets the target:

| Sample | Target | Reason |
|--------|--------|--------|
| No older than `maxSampleAgeMs`, with memory or PIDs at `memoryStopPercent` or `pidsStopPercent` | 0 | `severe_resource_pressure` |
| Older than `maxSampleAgeMs`, or without a memory or PID ratio | 1, or 0 if the target is already 0 | `measurements_unavailable` |
| Any other | The fixed count | `fixed` |

Severe pressure therefore closes ordinary admission at a fixed count as well, and
the first request that sees a fresh sample below both thresholds reopens it. Queue
measurements play no part. A delivery fault still closes admission, and the peer
and lease checks still apply. With no controller to go stale, the autoscaling
status stays `known` while authority holds and no delivery fault is recorded. Its
target, reason and evidence (the resource state, both ratios and the sample's age)
are those of the latest permit request.

Every managed preset runs this way. It writes the default autoscaling profile,
minimum and maximum 1, so a preset deployment runs one ordinary consumer and no
autoscaler at every size; the size's ordinary consumer setting only caps the
count.

Media execution has its own ownership. Under `transcode`, control's media
coordinator admits at most as many video jobs and audio renditions as the
profile's slots, 8 and 12 by default; with a hardware encoder, unset video slots
default to 12. Under `remux`, audio and video copy jobs
share the configured copy slots; jobs requiring re-encoding are refused. Original
files and compatible completed artifacts do not need a live producer. The coordinator
sends bounded native requests over
the private socket to execution, where FFmpeg, probes and helpers run. Each native
execution attempt carries its deployment and attempt identity. If completion is
uncertain, ownership remains until containment or a confirmed release; cancelling
the caller does not by itself free the native slot. A media file that makes a
command print more than the 1 MiB output bound fails that one command, for example
the playback of that file; other playbacks and the worker pair keep running. The native daemon starts each
FFmpeg command at nice 10, so encodes yield CPU to the execution unit's own
processes; [What you need](../getting-started/system-requirements.md#kill-order) describes the
out-of-memory kill order.

Worker admission accepts one device: the hardware encoder the deployment profile
names, mapped into execution only with its group. An `nvenc` encoder takes no
device; execution receives the host's NVIDIA GPUs through the NVIDIA container
runtime instead. Without a hardware encoder, execution receives no device and
encodes in software. See
[Hardware acceleration](../media/hardware-acceleration.md#hardware-acceleration), and do not infer worker
hardware support from optional device examples in the web Compose file.

## Observe background work

Use several observations together:

| Observation | What it establishes | Limit |
|-------------|---------------------|-------|
| Web readiness | The web readiness check can reach PostgreSQL and Redis. | It excludes worker readiness. |
| Worker controller `status` | Committed deployment observations and available autoscaling evidence. | Always reports `readiness: "not_checked"`. Missing measurements remain unknown. |
| Worker controller `readiness` | The exact admitted pair and active lease, and each supervisor's readiness record: its expected live child identities, matching its launch records, its Redis connectivity and, in execution, the expected registered consumers. | A record at most 6 seconds old, read without starting a process in either unit; it submits no sample job and proves no media or external-provider result. |
| Messenger health | Consumer heartbeat phase and age as seen through Redis. | A heartbeat is not completion evidence for a particular job or the whole pair. Redis failure can make the check unavailable. |
| Job and feature result | The recorded outcome and any resulting catalog or delivery state. | An accepted request, queued message or returned scheduler handler can precede or differ from success. |

Run controller observations on the trusted host with the `worker_deployment` function of
[Operating the workers](worker-deployment.md#operating-the-workers), which applies an
external deadline. Keep the exact manifest and private credentials for the boot being
observed:

```bash
worker_deployment status /etc/baander/worker-manifest.json /etc/baander/worker-credentials.json
worker_deployment readiness /etc/baander/worker-manifest.json /etc/baander/worker-credentials.json
```

A confirmed readiness result reports `state: "ready"` and `readiness: "ready"`.
Failure or timeout leaves readiness unconfirmed; inspect the cause rather than
starting another pair. Keep stdout separate from stderr when recording controller
JSON. The external timeout command can return without JSON.

For a stalled scan, first distinguish discovery from ingestion. Then inspect the
job result, outbox/relay errors, consumer health and admission evidence for the
phase involved. For a stalled transcode, include media coordinator and native
execution logs. [Monitoring](../operations/README.md) connects these signals to diagnostics;
[Troubleshooting](../operations/troubleshooting.md) gives symptom-based entry points.

## Stop, replace or recover workers

When using the deployment preset, keep its private state directory and use
its `stop` and `start` actions for replacement. They retain named data volumes and
recover the saved worker record before starting the selected release. When a
controller `status` or `recover` reply is unconfirmed, they run that action again,
up to three attempts in all and 10 seconds apart; recovery resumes after the last
proof it committed. They do not repeat a controller run that timed out or was
interrupted. The direct
worker-controller procedure below applies when managing the pair separately.

A web worker reload or web drain does not retire the worker deployment. The
worker pair has its own lease, boot and containment boundary. Follow
[Upgrading](../maintenance/upgrading.md) for an ordered replacement; use the
[worker deployment reference](worker-deployment.md) for lifecycle
commands and manifest requirements.

Child exit, peer failure, authority loss, `SIGTERM` or `SIGINT` starts a worker
drain. The supervisors allow 35 seconds before exiting for container teardown if
children remain; external stop handling needs a longer grace period. A
`worker_supervisor_stopped` log records direct-child drain completion, not proof
that every descendant is contained or that the deployment is ready to replace.

A pause of the host, or of PostgreSQL, Redis or the disk, does not drain the pair while
its lease can last. The lease lasts 30 seconds, and control starts to renew it when 20
are left. Execution reads every 2 seconds how long the lease still has, and keeps its
authority until shortly before that end. So about 20 seconds without any answer end
neither unit. A fresh helper process runs each check. The first try gets 2 seconds. One
that gives no answer in time, or returns a database error, is followed half a second later
by another with twice the time, up to what is left. A denial ends authority at once, as
does the end of the lease that was confirmed last. A peer heartbeat that is 6 seconds old
admits no new work, and one that is 20 seconds old counts as lost.

The scheduler and the media coordinator check the lease about once a second with a query
of their own. Without an answer they go on as long as the lease that they confirmed last.
The coordinator then also reads its queues again a second later. When the queues stay
silent for 30 seconds although the lease holds, the pair drains, because it would take no
new work.

A connection on which the network acknowledges nothing for 10 seconds is given up, and the
next query opens a new one. That holds for the web server, the consumers and the relay as
well. A transaction that was open is lost as a whole: nothing that follows in it runs, and an
import starts that part again.

Work that is running takes a pause as follows:

- A video job keeps its encoder running and continues when the database answers again, as
  long as its claim lasts: 15 seconds from the last renewal. After that it ends, and another
  process can take the job over while the session still wants it.
- A page, audio, download or disc menu job that gets no answer stops its command and ends
  as failed or is taken over, as after any other error.
- A request to the native daemon waits 10 seconds for its reply. Time in which the job's own
  process stood still does not count, up to 30 seconds for one request.
- A job's process that ends without an answer and has no command in the native daemon is
  started again, the first time after a quarter of a second and later after up to 5 seconds.

One case still drains the pair. When the daemon gives no answer for 10 seconds while a
command of the job runs, nobody can tell whether the command still runs, and only the end of
both units settles that.

A unit that ends on its own writes the reason to `error.log` in its directory on the log
volume, where it stays when the containers are removed. It does so when the drain begins, in
a record with the event `worker_supervisor_draining`. A second one, with the event
`worker_supervisor_stopped`, follows at the end. It says whether the deployment had retired
the unit, and is missing when the drain passes its 35 seconds or the container is stopped
earlier. When the lease checks were the reason, the `lease` field of the cause says how many
seconds ago the lease was confirmed last, how many checks had no answer since then, and what
the last helper reported.

A start gets more time than a renewal. Control acquires the lease once, and a helper that
gives no answer to that is not started again. It may take 15 seconds, and for 13 of them
it connects again while the connection pooler has no PostgreSQL connection for it.
Execution's first observation is repeated like the later ones. A unit that has not
launched a child within 90 seconds drains, for example because its peer did not come up.

Before all this, a unit asks the database for its time zone over each of its two
connections, `application` (`DATABASE_URL`) and `control` (`DATABASE_CONTROL_URL`). While
it gets no answer it repeats the question, and its log says so once:

```json
{"event":"worker_supervisor_database","connection":"control","state":"no_answer"}
```

With `"state":"refused"` the unit ends at once, because the server would refuse it again.
`refusal` then names what to correct in that connection's URL or on the server:
`password`, `database`, `role`, or `address` for an address without an entry in
`pg_hba.conf`. PostgreSQL also reports an unknown role as `password`.

Retirement still drains both units within a few seconds. The retirement request
fails the next lease check, which the lease helper answers with `retiring`, and it
fails the authority checks of the media coordinator and the scheduler. The first
unit to drain also stops its peer. Each of these causes would otherwise mean exit
status 1, so a unit whose drain began on a failure asks the lease helper once more
after its children are reaped. If the boot is retiring, the unit exits with
status 0. Its `worker_supervisor_stopped` cause is then `retirement_requested`, and
the `trigger` field names the first cause: the rejected lease reply
(`lease_reply_rejected`), the draining peer or a child that lost its authority. If
the helper fails, times out or gives any other answer, the unit keeps status 1.

Controller actions reserve ownership before submitting Docker work. Preserve
these recovery conditions when a command times out, is interrupted or returns an
unconfirmed result:

- After an uncertain `create`, use `reconcile-create` with the identical manifest
  and credentials. It reconciles never-started units without recreating a claimed
  unit.
- After an uncertain `start`, use `recover`; do not issue another `start`.
- Recovery retires that boot. Both units must have confirmed retirement before
  their joint reservation can be released. An unclaimed unit can be cancelled;
  a claimed unit needs containment evidence.
- Keep the old manifest for recovery. A replacement requires a fresh boot ID;
  changing a recipe or autoscaling profile does not authorize reuse of the old boot.

Timeout does not cancel work already submitted to Docker. Do not release a native
slot, delete deployment records or assume that a missing controller reply means
nothing started. Resolve ownership through the controller before replacement.

### Workers removed outside Bånder

Worker containers have no Docker restart policy, so after a host restart they stay
stopped, and `docker system prune` or `docker rm` can then delete them. `recover`
cannot retire such a boot: it reads a container's isolation settings before it accepts
that the container has stopped, and Docker no longer has them. The stop or start fails
with a message that names the boot and the flag `--workers-removed`.

With that flag you state that the containers were removed. The operator action
`recover-removed` then checks three conditions, and refuses without changing the
registration when one does not hold:

- The Docker daemon is the one the boot was registered on.
- The daemon lists no container with the boot's labels and none with its registered IDs.
- The boot's lease has expired. A running supervisor renews its lease, which lasts 30
  seconds, so a refusal for this reason means that a supervisor may still run, or that
  one stopped less than 30 seconds ago.

It then requests the retirement, which refuses every later registration and start of the
boot's containers, and checks the containers once more before it retires the boot. A
creation that was interrupted before it registered a container is cancelled in the same
step. If that creation did leave one of the two containers behind, the boot never started:
delete the container with `docker rm`, then use the flag.

For a source installation, run:

```bash
deploy/preset/deploy.sh stop --state /srv/baander/preset-state --workers-removed
```

`docker system prune --all` also deletes the operator image.
`deploy/preset/deploy.sh pull` fetches a published one again. After you built new images, use the flag with `start`
instead, which retires the old boot through the operator image of the new configuration:

```bash
deploy/preset/deploy.sh start --state /srv/baander/preset-state --config /srv/baander/preset.json --workers-removed
```

For an installation from the turnkey Compose file, stop the controller first, because it
keeps retrying its own start. Run these commands from the Compose file's directory:

```bash
docker compose stop controller
docker compose run --rm controller stop --workers-removed
docker compose up -d --wait
```

Each `stop` starts PostgreSQL and the pooler when those containers are gone too, retires
the boot and stops the remaining services. The named data volumes stay.
