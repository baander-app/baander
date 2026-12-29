# Worker supervisor

`bin/worker-supervisor.php` runs one unit of the paired worker deployment as its
container's PID 1. Control supervises the outbox relay, scheduler poller and
media coordination, and the independent autoscaler when the consumer count can
change. Execution runs resident ordinary `async` consumers, the `scheduler`
consumer and the native execution daemon. The profile's
[worker layout](../configuration/deployment-profiles.md#worker-layout) decides
how many processes carry these roles: `split` gives each its own process, and
`compact` runs the relay, scheduler poller and media coordination in one
`control-loops` process and consumes `scheduler` in `consumer-0`. Native probes,
encoders, CPU helpers and scheduled console children run in execution. The
supervisor runs without the Symfony kernel, and so do the autoscaler, the native
daemon and the lease helper it starts. Each of the four starts from a role ini, a
PHP configuration the image build writes for it that loads only the extensions it
needs; see
[PHP configuration and heap](../../part-2-developer-guide/architecture/worker-runtime.md#php-configuration-and-heap).
The worker controller, `bin/worker-deployment.php` in the operator image, supplies the
options from a version 9 manifest; see [Worker deployment](worker-deployment.md).

## Quick start

The host deployment controller constructs this command and runs it as PID 1 in
each admitted worker container. Do not launch it with `dc exec` or as an
additional web-container process. Use the host
[manifest reference](worker-deployment.md#manifest-format) to provision the pair, and
[Background work](background-work.md#stop-replace-or-recover-workers) for
start, stop, replacement and uncertain outcomes.

## Options

Each option is one `--name=value` argument and may appear at most once. Any other
argument is refused.

| Option | Default | Description |
|--------|---------|-------------|
| `--deployment` | `BAANDER_WORKER_NAMESPACE` | Deployment namespace |
| `--boot-id` | `BAANDER_WORKER_BOOT_ID` | Fresh 32-character hexadecimal boot identity |
| `--unit` | `BAANDER_WORKER_UNIT` | Required unit identity: `control` or `execution` |
| `--scheduled-console-mib` | `0` | Execution reservation for one synchronous scheduled console child; `0` disables it, otherwise at least the profile's PHP heap plus 64 MiB, 320 MiB at the default 256 MiB heap; control requires `0` |
| `--deployment-profile` | — | Required complete startup profile JSON; it must agree with the runtime environment and version 9 manifest |
| `--autoscaling-profile` | — | Required complete ordinary-admission profile JSON from the version 9 manifest; all fields bind both unit recipes |
| `--lock-dir` | `/tmp/baander-worker-locks` | Private unit lock directory |
| `--ipc-dir` | `/run/baander-worker` | Private IPC directory shared by the pair |

## Details

Before it reads its options, the supervisor loads the image's `.env` file the way
`bin/console` does: a variable the container sets keeps its value, and the file
supplies the variables the container leaves out. Its children never load environment files themselves, so values
that only the file supplies, such as `FFMPEG_PATH`, `FFPROBE_PATH` and
`HW_ACCEL_DEVICE`, reach them through the supervisor.

When the environment sets `BAANDER_WORKER_NAMESPACE`, `BAANDER_WORKER_BOOT_ID` or
`BAANDER_WORKER_UNIT`, the matching option must be absent or equal to it. The
deployment profile option must equal the profile in `BAANDER_DEPLOYMENT_PROFILE`.
The scheduled console value is whole MiB up to 1048576. The supervisor has no
memory or PID options: the worker units run without Docker memory, CPU or PID
limits and without CPU sets, and the supervisor admits no work against a memory or
PID budget. Its child ceiling follows from the profile and the consumer count: the
roles the layout runs, the autoscaler when the consumer count can change, one media
child per slot and one that draws pages, one local helper per consumer, the scheduled console child and the
lease helper. The supervisor refuses to start when
PostgreSQL's default time zone is not UTC, or when PostgreSQL cannot be reached to
check it. It checks both database URLs, each on a connection of its own.

The deployment profile is fixed at startup. It carries the capability and the
size: a limit of one to four ordinary consumers, and either `transcode` encoding
in the configured video and audio slots or `remux` stream copy in the configured
shared copy slots, with no audio or video encoding. It also carries the PHP heap
and the worker layout. Web and workers must run the same profile. Changing
capability or size requires retirement and a new admitted boot.

Execution starts `consumer-0` through `consumer-(maximumConcurrency - 1)` for
`async`. In the `split` layout it adds one separate `scheduler` consumer; in
`compact`, `consumer-0` consumes `scheduler` before `async` and holds the
scheduled console reservation. Every ordinary slot remains
resident, including when parked. Parking gates the next receive
without reclaiming RSS or interrupting handling, acknowledgment, retry publication
or keepalive. A shrink waits for occupied permits to drain below the target before
admitting more work. Control's independent private autoscaler, where one runs,
collects queue and execution cgroup evidence, measured against the host because
the cgroup has no limits, and updates admission through boot/epoch-fenced IPC; it
does not consume ordinary work.

The [manifest reference](worker-deployment.md#autoscaling-and-ordinary-consumers) defines profile bounds and
the measured maximum-two example and its workload limits. Missing
measurements prevent growth and reduce ordinary admission to at most one. Severe memory/PID pressure closes admission;
recovery needs fresh samples. Status exposes slot counts, decision reason and
freshness without treating missing consumers as idle.

When the autoscaling profile's `minimumConcurrency` equals its
`maximumConcurrency`, the consumer count is fixed and control starts no
autoscaler. Admission then sets its own target at each permit request, from the
execution unit's latest resource sample: the fixed count while a fresh sample is
below `memoryStopPercent` and `pidsStopPercent`, 0 while a fresh sample reaches
either, and at most 1 while the sample is stale or incomplete, so a target at 0
stays there until a fresh sample is below both thresholds. Queue measurements play
no part. A delivery fault still closes admission, and the peer and lease checks still
apply. Every managed preset runs this way, with one ordinary consumer; see
[Admission and native work](background-work.md#admission-and-native-work).

Container compilation checks default routes,
handlers registered for the transport, payload codecs, JSON serialization and
bounded retry policies. Producer dispatch checks the actual selected senders,
including explicit transport stamps. Catalog resource classes describe work; the
profile's consumer and slot counts remain the admission policy. The supervisor
checks that the messenger configuration defines exactly the `async` and
`scheduler` receivers its roles consume. The supervisor, every role it starts and
each media job child run with the profile's PHP heap, `phpHeapMiB`, as their
memory limit: 128 to 512 MiB, which the managed preset derives from the size. The
native daemon runs with 128 MiB and the lease helper with 64 MiB.

The supervisor checks `REDIS_URL` and `MESSENGER_TRANSPORT_DSN` before launching
children. Accepted forms preserve the configured streams and `baander` group;
consumer overrides are rejected. Each admitted consumer receives an identity
derived from the deployment, boot, worker role and launch generation, replacing
an inherited `MESSENGER_CONSUMER_NAME`. See [Messenger configuration](../configuration/environment-variables.md#messenger)
for URL forms. Invalid configuration exits without child launch, and errors omit
credential-bearing values. The host deployment controller applies the same URL
checks before container creation.

Control owns the deployment lease; execution observes it. Both units require
matching boot/epoch peer evidence before business admission.
[Background work](background-work.md#stop-replace-or-recover-workers) defines
peer failure and the 35-second drain deadline; the
[worker pair](background-work.md#the-worker-deployment-pair) has a 30-second
startup admission deadline. A `worker_supervisor_stopped` log entry is neither
a readiness result nor a containment receipt.

Under `transcode`, the media coordinator admits at most the profile's video and
audio slots: by default 8 video slots, or 12 with a hardware encoder, and 12 audio
slots; see [Media slots](../configuration/deployment-profiles.md#media-slots).
Under `remux`, audio and video copy jobs share the configured copy slots. One more job
at a time draws the pages of magazines, under both capabilities. Completed artifacts can
be delivered without a producer, but their reuse never authorizes re-encoding.
Each job uses a fresh kernel in control and sends bounded native requests over
the private Unix socket to execution. Hardware probing, FFmpeg, video CPU helpers
and scheduled console children belong to execution. Execution receives no device
except the hardware encoder the deployment profile names: its device node, or the
host's NVIDIA GPUs for an encoder that uses no device node; control receives none.
Native requests carry deployment, boot, epoch, client generation and attempt
identity. Uncertain completion retains ownership until containment or a confirmed
release; caller cancellation alone does not free a native slot. A command's
standard output is bounded at 1 MiB: past that the daemon stops the command and
fails that attempt alone with `Native output byte limit exceeded.`, while every
other attempt keeps running. Error output keeps its newest 64 KiB. The daemon
still stops admission, and the pair drains, when it cannot prove what became of a
command, such as a launch or a stop whose outcome is unknown. The native daemon
starts each FFmpeg command at nice 10 with the media work out-of-memory score
600; each PHP media child in control raises its own score to 600. Control runs at
−500 and execution at 300, so under host memory pressure media work is killed
before either unit's own processes.

## Child restarts

A role that exits with status 0 and reserves no descendant processes is
restarted under its restart policy, and the unit stays up. This is how the
`split` layout's outbox relay recycles when it reaches its 24-hour time limit. The
policy allows five restarts within 60 seconds, with a growing delay between them;
the next clean exit inside that window exhausts it and drains the unit.

`control-loops`, the `compact` layout's control process, reserves the media job
children and still recycles without draining the unit. It recycles when its heap
reaches 75 % of the profile's PHP heap, 96 of 128 MiB at the 1 and 2 GB starting
points, or after 24 hours, and exits with status 0 at the first point between its
passes where no media job child runs. A heap recycle first stops admitting media
jobs and keeps the relay and scheduler running until every media job child has
exited and been reaped. A 24-hour recycle keeps admitting media jobs while it
waits, unless its heap reaches the 75 % mark, which stops admission then. The
supervisor restarts it under the same policy once it finds no
process in the unit's PID namespace outside its tracked children; a process left
behind, or a process table it cannot read, drains the unit with `role_failed`. If
the heap reaches its hard limit during that wait, PHP ends the process with a
fatal error, and the unit drains with `role_failed`. A stop request drains the
media job children before the process exits. A loop that fails drains them as
well, and the process exits with status 1.

`control-loops` writes JSON lines that identify it. Before its first pass it
writes one `worker_media_ready` line to standard output, with `control-loops` as
the identity's `workerId`, and when a recycle begins one
`worker_control_loops_recycling` line, whose `reason` is `heap` or `lifetime`; a
lifetime recycle that then reaches the heap mark writes a second line with `heap`.
A failure writes one `worker_control_loops_failure` line to standard error. It names
the exception class, source file and source line, and carries the encoder fields
that [Hardware acceleration](../media/hardware-acceleration.md) describes for
`worker_media_failure` when no encoder qualifies.

Any other exit drains the unit with the cause `role_failed`: a non-zero status, a
termination by signal, a failed launch, or a clean exit of any other role that
reserves descendant processes, whose containment the supervisor cannot prove. The
autoscaler, where one runs, accepts only its first launch: a relaunch refuses to
start, and that exit drains the unit.

The supervisor does not restart itself. Reconcile a failed deployment through the
host controller before replacing it; see the lifecycle procedure linked above.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The deployment drained after a stop signal, or after the operator requested its retirement |
| 1 | A child or the lease failed, the drain timed out, or the supervisor could not start or load its environment files; error output omits diagnostics that could contain secrets |
| 2 | An option is missing, repeated, unknown or invalid, it differs from the container's deployment, boot or unit identity or from the environment's deployment profile, or worker transport configuration is invalid |
