# Worker supervisor

`bin/worker-supervisor.php` runs one unit of the paired worker deployment as its
container's PID 1. Control supervises the outbox relay, scheduler poller,
independent autoscaler and media coordination. Execution runs resident ordinary
`async` consumers, one separate `scheduler` consumer and the native execution
daemon. Native probes, encoders, CPU helpers and scheduled console children run in
execution. The supervisor runs without the Symfony kernel, and so does the
autoscaler it starts. The host `bin/worker-deployment.php` supplies the options
from a version 9 manifest; see [Worker deployment](worker-deployment.md).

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
| `--scheduled-console-mib` | `0` | Execution reservation for one synchronous scheduled console child; `0` disables it, otherwise at least 320 MiB; control requires `0` |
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
PID budget. Its child ceiling follows from the profile: the fixed roles, the media
manager with one child per slot, one local helper per consumer, the scheduled
console child and the lease helper. The supervisor refuses to start when
PostgreSQL's default time zone is not UTC, or when PostgreSQL cannot be reached to
check it. It checks both database URLs, each on a connection of its own.

The deployment profile is fixed at startup. It carries the capability and the
size: up to four ordinary consumers, and either `transcode` encoding in the
configured video and audio slots or `remux` stream copy in the configured shared
copy slots, with no audio or video encoding. Web and workers must run the same
profile. Changing capability or size requires retirement and a new admitted boot.

Execution starts `consumer-0` through `consumer-(maximumConcurrency - 1)` for
`async`, plus one separate `scheduler` consumer. Every ordinary slot remains
resident, including when parked. Parking gates the next receive
without reclaiming RSS or interrupting handling, acknowledgment, retry publication
or keepalive. A shrink waits for occupied permits to drain below the target before
admitting more work. Control's independent private autoscaler collects queue and
execution cgroup evidence, measured against the host because the cgroup has no
limits, and updates admission through boot/epoch-fenced IPC; it does not consume
ordinary work.

The [manifest reference](worker-deployment.md#autoscaling-and-ordinary-consumers) defines profile bounds and
the measured maximum-two example and its workload limits. Missing
measurements prevent growth and reduce ordinary admission to at most one. Severe memory/PID pressure closes admission;
recovery needs fresh samples. Status exposes slot counts, decision reason and
freshness without treating missing consumers as idle.

Container compilation checks default routes,
handlers registered for the transport, payload codecs, JSON serialization and
bounded retry policies. Producer dispatch checks the actual selected senders,
including explicit transport stamps. Catalog resource classes describe work; the
profile's consumer and slot counts remain the admission policy. The supervisor
checks that the messenger configuration defines exactly the `async` and
`scheduler` receivers its roles consume. PHP kernel processes use a 256 MiB heap
ceiling.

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
Under `remux`, audio and video copy jobs share the configured copy slots. Completed artifacts can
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
outbox relay recycles when it reaches its 24-hour time limit. The policy allows
five restarts within 60 seconds, with a growing delay between them; the next clean
exit inside that window exhausts it and drains the unit.

Any other exit drains the unit with the cause `role_failed`: a non-zero status, a
termination by signal, a failed launch, or a clean exit of a role that reserves
descendant processes, whose containment the supervisor cannot prove. The
autoscaler accepts only its first launch: a relaunch refuses to start, and that
exit drains the unit.

The supervisor does not restart itself. Reconcile a failed deployment through the
host controller before replacing it; see the lifecycle procedure linked above.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The deployment drained after a stop signal, or after the operator requested its retirement |
| 1 | A child or the lease failed, the drain timed out, or the supervisor could not start or load its environment files; error output omits diagnostics that could contain secrets |
| 2 | An option is missing, repeated, unknown or invalid, it differs from the container's deployment, boot or unit identity or from the environment's deployment profile, or worker transport configuration is invalid |
