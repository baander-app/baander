# What you need

This page describes what a Bånder host needs and how to size media work for it.
Bånder bounds media work with its own job slots. No container carries a CPU,
memory or PID limit or a CPU set, so the host's real capacity, not a configured
reservation, decides how much it can run. You find that capacity by trial: start
from the default slots, watch playback, and lower the slots when encodes fall
behind. The measured figures below give each job's cost on one reference host;
they are a starting point, not a guarantee for yours.

## In short

A 64-bit Linux computer with Docker. Your collection stays in the folders it is in and
needs no room for a copy. The installer sets up for 16 GB of memory unless you choose
another size:

| Memory | What the server is set up for |
| --- | --- |
| 4 GB, `--size 4 --capability remux` | The goal is one stream. Video and audio are not converted. |
| 8 GB, `--size 8` | Up to 3 video and 6 audio conversions at once |
| 16 GB | Up to 8 video and 12 audio conversions at once |

These numbers are limits, not promises: how many conversions keep up with playback
depends on the processor or graphics card. No size is qualified yet. Bånder has been
installed on Linux hosts only; Docker on macOS or Windows, the container apps of a
network storage device and LXC guests have not been tried. Neither have media folders on a
network share (SMB or NFS) or on a drive formatted with exFAT or NTFS.

## Host software

- A Linux Docker host with cgroup v2 and a local Docker Unix socket for the trusted
  worker controller. The Docker daemon must run rootful: rendering the managed
  preset and creating worker units both refuse a rootless daemon, which cannot
  apply the negative out-of-memory scores described under [Kill order](#kill-order).
- Docker with Compose and Buildx. The turnkey Compose installation in
  [Install](installation.md#turnkey-docker-compose) needs nothing else. Reading
  [media folders](storage-and-data.md#media-folders) where they are takes Docker 25 and
  Linux 5.12 or newer.
- Disk space where Docker keeps its data, for the images, the database, artwork and
  converted media.
- Git and `bash` for an installation from a source checkout. The host needs no PHP in
  either installation: the image build, the deployment preset and the worker controller
  run in the operator image.

[Install](installation.md#prerequisites) lists the complete prerequisites
and the installation order.

## Choose a capability and size

Capability and size are chosen before startup and apply to web and workers
together. [Deployment capability and size](../configuration/deployment-profiles.md#deployment-capability-and-size)
describes each setting and its bounds.

| Capability | `remux` | `transcode` |
| --- | --- | --- |
| Original-file and cached playback | Unlimited by job slots | Unlimited by job slots |
| Stream copy | Shared copy slots, 1–8 | Uses the slots of its kind |
| Video conversion | None | Video slots, 8 by default |
| Audio conversion | None | Audio slots, 12 by default |

Only playback that needs a live copy or conversion occupies a job slot. Under
`remux`, a destination that would need re-encoding receives a compatibility
explanation instead; see [Transcoding](../media/transcoding.md). Under `transcode`, zero
slots disable that kind of conversion and stream copy.

Start the size from the [starting point](../configuration/deployment-profiles.md#size-starting-points)
nearest the host's memory, from 1 to 64 GB. None of them is qualified yet. The 4 GB
`remux` starting point is meant to carry a claim: one stream while a library scan
and metadata updates run, on an x86 host with 4 GiB of memory and swap off. Its
cold start and both two-player scenarios passed once on 11 December 2026, as
[Household memory with the pooler](#household-memory-with-the-pooler) records; the
claim still needs three repetitions and the recovery, replacement and
insufficient-memory runs. A second simultaneous stream at 4 GB is not refused,
but it is outside that claim. The 1 GB `remux` starting point carries no claim.
It was meant to carry the floor claim, one original-file playback plus one stream
copy on 1 GiB with swap off, which was withdrawn on 11 December 2026: that day's
run did not finish `start`, because the worker pair and the processes beside it
did not fit in 1 GiB together; [One-gigabyte hosts](#one-gigabyte-hosts) gives the
figures. The 1 and 2 GB starting points stay as unqualified examples, and the
other starting points are unqualified guidance.

## Choose media slots

A video slot runs one video conversion or video stream copy; an audio slot runs
one audio rendition or audio stream copy. The slots are the only bound on media
work: Bånder admits at most that many jobs of each kind and queues the rest. It
derives the native limits from the slots, and
[`app:deployment:profile:show`](../commands/app-deployment-profile-show.md) prints
them for any slot pair before you deploy it.

Choose the slots by trial and error:

1. Start from your starting point's slots, or the default of 8 video and 12 audio.
2. Load the host with the playback your listeners actually run at once, and watch
   whether converted streams keep playing in real time. A stream whose encode
   falls behind stalls while the player waits for the next segment.
3. If encodes fall behind, lower the slots of that kind and try again. Further
   requests then wait for a free slot instead of slowing every running encode.
4. If every slot stays busy while the host still has CPU and memory to spare, you
   can raise the slots, up to the [maximums](../configuration/deployment-profiles.md#media-slots).

Changing the slots replaces the deployment; it is not a live setting.
[Configuration](../configuration/deployment-profiles.md#media-slots) shows where to set them.

### Reference margins at the default slots

On 4 November 2026, a `transcode` deployment with four web workers ran every
default slot at once on the reference host described below: an AMD Ryzen 7
5800X3D with an AMD Radeon RX 9070 XT. Each video slot converted a 128-second
1080p30 excerpt of Big Buck Bunny to 1080p, and each audio slot converted
600-second tracks one after another, while signed-in web clients browsed the
library. A stream's real-time margin is its
steady speed minus one; a negative margin means the encode fell behind playback.

| Encode path | Slots | Video speed | Video margin | Audio speed |
| --- | --- | ---: | ---: | ---: |
| Software, `libx264` | 8 video + 12 audio | 0.251–0.256× | −0.749 to −0.744 | 12.0–20.7× |
| Hardware, `hevc_vaapi` | 12 video + 12 audio | 1.26–1.28× | +0.26 to +0.28 | 31.4–41.8× |

Both runs completed every job. No service was killed for lack of memory, no
worker unit restarted, and web requests were answered throughout. The two encode
paths differ in what they sustain. With a hardware encoder, the default 12 video
slots stay ahead of real time on this GPU. In software, the eight 1080p encodes
share the host's CPUs and together produced about 2 seconds of video per second,
so this host keeps about two software 1080p encodes in real time, not eight. The
default software slots therefore suit a host that mostly copies streams or
converts audio; a host that converts video in software should lower its video
slots as described above.

Alone on the same host after each run, every codec ran ahead of real time on this
content: `libx264` at 1.08×, `libx265` at 1.30×, `h264_vaapi` at 9.4× and
`hevc_vaapi` at 13.7×.

### Measured software cost per job

These costs were measured on 7 December 2026 with the project's own FFmpeg 8.1
build in the worker image. The host was an AMD Ryzen 7 5800X3D (8 cores, 16
threads) with other heavy work paused; no unit or container carries a CPU,
memory or thread limit, so the eight-at-once figures describe eight encodes
sharing the host's sixteen logical CPUs. Each video job encoded a synthetic
1080p30 H.264/AAC source.

| Job | CPU-seconds per output second, alone | With 8 at once | Speed alone | Speed with 8 at once | Peak memory |
| --- | ---: | ---: | ---: | ---: | ---: |
| H.264 encode (`libx264`) | 1.43 | 2.28–2.35 | 1.81× | 0.79–0.83× | 512 MiB |
| HEVC encode (`libx265`, six pool threads) | 3.13 | 4.64–4.77 | 1.70× | 0.38–0.40× | 635 MiB |
| Video stream copy | 0.004 | — | 2.0× | — | 56 MiB |
| Opus rendition | 0.009 | — | 134× | — | 30 MiB |
| AAC rendition | 0.021 | — | 52× | — | 49 MiB |
| MP3 rendition | 0.044 | — | 23.5× | — | 53 MiB |

Speed is output seconds per wall-clock second; below 1×, an encode cannot keep
up with playback. The HEVC row is the production setting, six pool threads with
two frame threads: alone it runs ahead of real time, but three concurrent HEVC
encodes drop to 0.94–0.97×, and eight encodes of either codec average about
fifteen of the host's sixteen logical CPUs. A stream copy's 2.0× speed is the
commanded input pace, not a CPU limit: the copy reads its source at twice real
time. Four copies at once cost 0.002–0.003 CPU-seconds each. Film content and
other frame rates change every figure here.

An encode that keeps pace with playback occupies about 1.4 CPUs for H.264 and
about 3.1 for HEVC on this synthetic source. Each media job also runs a PHP
child in the control unit, which peaked at 118 MiB for a video job and 83 MiB
for an audio job.

The CPU figures apply to software encoding only. A codec handled by a hardware
encoder, such as a GPU, QuickSync or another video engine, costs almost no CPU.
A deployment encodes in software unless its profile names a hardware encoder; see
[Hardware Acceleration](../media/hardware-acceleration.md#hardware-acceleration).

### Measured hardware cost per job

These costs were measured on 7 December 2026 on the same host, with the
project's own FFmpeg 8.1 build in the worker image and an AMD Radeon RX 9070 XT
(16 GiB) through VAAPI and Mesa radeonsi. Each stream decoded, scaled and
encoded a 1080p30 H.264/AAC source on the GPU. The speed column gives the
slowest stream at each concurrency.

| Encoder | Streams | Slowest stream speed | CPU-seconds per output second | Peak memory per stream |
| --- | ---: | ---: | ---: | ---: |
| `h264_vaapi` | 1 | 9.52× | 0.028 | 142 MiB |
| `h264_vaapi` | 8 | 1.18× | 0.028 | 139 MiB |
| `h264_vaapi` | 10 | 0.94× | 0.029 | 140 MiB |
| `hevc_vaapi` | 1 | 14.0× | 0.027 | 162 MiB |
| `hevc_vaapi` | 12 | 1.20× | 0.030 | 161 MiB |
| `hevc_vaapi` | 16 | 1.00× | 0.043 | 165 MiB |
| `hevc_vaapi` | 24 | 0.65× | 0.046 | 164 MiB |

The GPU's video engine, not the CPU, sets the limit: the video engine read
fully busy at every step while the shaders averaged 1–31%, and the streams
together produced 9.5–9.9× real time for H.264 and 14–16× for HEVC. Video
memory grew by just over 1 GiB per stream and levelled off near 12.8 GiB of the
card's 16 GiB above twelve streams.

With a hardware encoder, unset video slots default to 12, which follows the HEVC
rows and keeps a 20% margin; sixteen HEVC streams run exactly at real time with
none. A deployment that forces H.264 should set 8. Other GPUs sustain different
stream counts.

## Memory

Containers have no memory limits, so the host's memory is shared by every service
and every running job. Estimate the media share from the per-job peaks above: at
the default 8 + 12 with every slot encoding, the media processes alone peak near
7.5 GiB (8 × (635 + 118) MiB for HEVC video jobs, plus 12 × (53 + 83) MiB for
audio renditions). Web, PostgreSQL, Redis and the worker units
come on top of that, and on hosts with 8 GiB or more so does the log agent's
500 MB in-memory log reservation (see [idle footprint](#idle-footprint)); the
[household measurements](#household-memory-with-the-pooler) show their
consumption under a two-player workload. Lower the slots if the host cannot hold
that sum with room left for the page cache.

### Kill order

Without container limits, the kernel's out-of-memory killer picks victims across
the whole host. Bånder gives each process an `oom_score_adj` so that, under host
memory pressure, web workers and media work go before the services that hold
state. The kernel adds the adjustment to each process's share of memory when it
picks a victim, so a higher score goes first unless a lower-scored process holds
far more memory.

| Process | `oom_score_adj` | Set by |
| --- | ---: | --- |
| Web server container | 900 | Managed preset |
| FFmpeg commands in the execution unit | 600 | Native daemon, at launch |
| PHP media job children in the control unit | 600 | Each child, as it starts |
| Execution unit (supervisor, native daemon, consumers) | 300 | Worker creation |
| Redis | 100 | Managed preset |
| Gateway | 0 | Managed preset |
| PostgreSQL | −500 | Managed preset |
| Connection pooler | −500 | Managed preset |
| Control unit (supervisor, lease agent, the scheduler, relay and media manager or the compact layout's `control-loops`, and the autoscaler where one runs) | −500 | Worker creation |

A process may raise its own score without privilege, which is how FFmpeg commands
and media children reach 600. Lowering a score needs a rootful daemon, so the
preset and worker creation refuse a rootless one. The worker scores apply to every
deployment the worker controller creates. The Compose file of the source
installation sets no scores for web, PostgreSQL, the pooler or Redis.

### PostgreSQL sizing

Each database connection that searches or writes a full-text indexed title loads
PGroonga and keeps about 22 MiB of private memory until the connection closes.
Clients therefore reach PostgreSQL through a transaction-mode
[connection pooler](../configuration/deployment-profiles.md#connection-pooler), which holds a server
connection only for the length of a transaction. PostgreSQL's connection count
follows the pooler's server pools rather than the number of web, worker and media
clients: the rendered PostgreSQL file sets `max_connections` to 22 at the 4 GB
`remux` starting point and 42 at the 16 GB `transcode` starting point.
More database slots add pooler clients, not PostgreSQL backends.

The Bånder database image starts PostgreSQL with transparent huge pages disabled.
With the host mode `always`, huge pages could otherwise inflate each such
connection to about 95 MiB and exhaust host memory unpredictably. Keep the
image's entrypoint when you override the PostgreSQL command.

### Household memory with the pooler

These peaks come from the household qualification scenario on 11 December 2026,
images built from master `cddbfdea4`. Each deployment ran alone in a libvirt/KVM
guest on the reference host: Debian 13 with kernel 6.12, 4 vCPUs, no memory
balloon, no swap, Docker Engine 29.10.1. Both ran `remux`, one at the 4 GB
starting point in a 4 GiB guest and one at the 16 GB process values (4 web
workers, 10 database slots, a limit of 4 ordinary consumers, 8 copy slots) in a
16 GiB guest. Like every managed preset, each deployment ran one ordinary consumer
and no autoscaler, in the `split` worker layout.

After a cold import, each deployment served two simultaneous players for 30
minutes while a library scan and metadata synchronisation ran, once playing
original files and once freshly copied media. At both sizes the run reports of
the cold start and both playback scenarios read `passed` with no failure, and no
container was killed for lack of memory. The browser ran on the reference host. The
harness's observer container ran inside the guest under a 128 MiB limit; it is
left out of the component rows, but the simultaneous total and the host's memory
in use include it.

| Component | 4 GB `remux`, 4 GiB guest (MiB) | 16 GB process values, 16 GiB guest (MiB) |
| --- | ---: | ---: |
| Web server | 1,365 | 1,202 |
| PostgreSQL | 501 | 566 |
| Redis | 28 | 27 |
| Gateway | 8 | 8 |
| Worker control unit | 377 | 379 |
| Worker execution unit | 391 | 396 |
| **Simultaneous total, observer included** | **2,314** | **2,418** |
| Host memory in use, peak | 1,969 of 3,921 | 3,061 of 15,999 |
| Host memory available, lowest | 1,952 | 12,938 |

A component's figure is the kernel's `memory.peak` for its container over the
cold start and both playback scenarios. The simultaneous total is the largest sum
of the containers' `memory.current` at one sample. Both include reclaimable page
cache from media files and database pages, which is why the total exceeds the
host's own count of memory in use. The worker units peaked in the freshly copied
media scenario; by the end of the cold start their `memory.peak` stood at 223 MiB
for control at both sizes, and at 304 MiB (4 GB) and 297 MiB (16 GB) for
execution. Memory pressure (`some`, avg10) peaked during the cold start, at 0.78
at 4 GB and 0.79 at 16 GB, and stayed at 0 under playback. The 4 GB deployment
kept more than 1.9 GiB available throughout.

These figures are measurements, not a qualification claim. Each run report
passed its evidence checks, but a claim needs three fresh repetitions and the
recovery, replacement and insufficient-memory runs.
[The roadmap](../../../ROADMAP.md#deployment-and-host-sizes) lists the open
qualification work; the repository's history holds the record of these runs and of
earlier ones on older images.

### One-gigabyte hosts

On a 1 GiB host the fixed memory of the worker pair and of the processes beside it
decides whether a deployment starts at all. Each of the pair's PHP processes keeps
its own OPcache copy of the code it runs, so the cost grows with the number of
processes and with how much code each one loads. These mechanisms keep it down:

- **One compile per start.** `start` compiles the Symfony container once into the
  deployment's kernel cache, and web and both worker units boot from that compile
  instead of each compiling its own; see
  [Managed preset](../configuration/deployment-profiles.md#managed-preset).
- **Supervisors without the kernel.** Each unit's supervisor, and the autoscaler
  where one runs, starts without booting the Symfony kernel.
- **No autoscaler at a fixed consumer count.** Every managed preset runs one
  ordinary consumer, so control starts no autoscaler, and admission applies the
  memory and PID brake itself; see
  [Admission and native work](../workers/background-work.md#admission-and-native-work).
- **The compact layout.** At the 1 and 2 GB starting points, one control process
  runs the outbox relay, the scheduler and the media coordinator, and one
  execution consumer takes both queues; see
  [Worker layout](../configuration/deployment-profiles.md#worker-layout).
- **Readiness without PHP in the units.** Each supervisor records its own unit's
  readiness on the IPC volume, and `start` reads both records with
  `docker container cp` instead of starting a PHP process in each unit; see
  [Operating the workers](../workers/worker-deployment.md#operating-the-workers).
- **Role inis.** The supervisors, the native daemon, the lease helper, the
  autoscaler and the log agent start from a PHP configuration that loads only the
  extensions each needs; the log agent's also turns OPcache off.
- **Heap trim after bootstrap.** Each resident worker process collects garbage
  cycles and returns the allocator's cached pages to the system once, between its
  bootstrap and its loop.
- **Web's health check over HTTP.** Docker's health check asks the running web
  server for `/ready` instead of starting a PHP console process every 30 seconds;
  see [Health Checks](../operations/health-and-metrics.md#health-checks).
- **Migrations outside the pool.** The migrations connect to PostgreSQL directly,
  so their server process, and the catalog caches that building the schema filled,
  end with them instead of staying in web's pool; see
  [Connection pooler](../configuration/deployment-profiles.md#connection-pooler).

The first two were not enough on their own. On 10 December 2026 a 1 GB `remux`
deployment on images built from `eb140b230`, which have both, still failed
`start` in a 1,024 MiB guest with Debian 12, kernel 6.1 and no swap: worker
readiness was not confirmed, and in one sample the guest's available memory fell
to 1 MiB.

The 1 GB starting point carries no claim. On 11 December 2026 a 1 GB `remux`
deployment on images built from `3568ccd37`, which have every mechanism above,
again failed `start` in a 1,024 MiB guest with no swap. While the worker pair's
containers started, the guest's available memory fell from about 285 MiB to
56–97 MiB; the pair's five processes held about 190 MiB PSS. The qualification
harness then started a console process in the web container to create its users,
and available memory fell to 6 MiB. The execution unit's supervisor lost its
peer's heartbeat, and both worker units exited with status 1; nothing was killed
for lack of memory. The pair itself now fits. What runs beside it — web,
PostgreSQL, the log agent, Docker's own daemons and, in this run, the harness's
console process — does not fit in 1 GiB with it. The 1 GB claim was withdrawn the
same day.

### Not yet established

- **A claim below 4 GB.** The 1 GB floor claim was withdrawn on 11 December 2026.
  The 1 GB `remux` starting point does not start in its 1 GiB x86 guest: the
  worker pair fits, but not together with the processes beside it, as
  [One-gigabyte hosts](#one-gigabyte-hosts) describes. No size below 4 GB carries
  a claim, and none
  is named the smallest supported size until a 2 GB deployment passes its
  qualification runs. The Raspberry Pi waits for ARM64 hardware qualification.
- **The 4 GB claim.** The 4 GB `remux` starting point fits its 4 GiB guest under
  the two-player workload above, and each scenario's run report passed. The
  qualification claim waits for three repetitions and the recovery, replacement
  and insufficient-memory runs. A second simultaneous stream at 4 GB and the 4 GB
  `transcode` starting point remain unmeasured.
- **2 and 8 GB hosts.** Their starting points are unmeasured guidance.
- **16 GB `transcode`.** Only the 16 GB process values under `remux` were
  measured; the media slots of the 16 GB `transcode` starting point were not
  exercised.
- **The top end.** The 64 GB starting point waits for a host larger than the
  reference host's 62.7 GiB.
- **ARM and Raspberry Pi.** ARM64 images are published, but no ARM hardware,
  including the Raspberry Pi, has been qualified.
- **The complete workload.** The mixed music-and-video scenario has not run, and
  each scenario above ran once.
- **Slot counts above the defaults.** Media authority checks use the pooler's
  control pool, which grows with the media slots. Counts above 8 video and 12
  audio rely on that pool's one-second wait and are unproven.

## Idle footprint

The cost of a deployment with nothing to do, measured on the reference host
(16 cores, 62.7 GiB of RAM) on 5 December 2026, release image built from master
`78557d4c1`, at the default 8 + 12 slots of the 16 GB `transcode` profile with
no job running.

The worker pair ran nine processes, the `split` layout with an autoscaler. Each
supervisor idled at about two 10-millisecond ticks per ten seconds — 0.2 percent
of a core — and the scheduler, media manager, autoscaler and consumers took one
tick or none; the native daemon blocked in its select and took none. The media
manager asks PostgreSQL on a 250 ms cadence with the authority check at one
second, and the pair's total idle CPU stayed under one percent of a single core.
The heartbeat writes once per second to the pair's IPC store, a shared tmpfs-backed volume
capped at 16 MB that the deployment lifecycle creates per boot, so the store
costs no SSD writes: over a quiet minute the control unit wrote zero bytes to
the disk and the execution unit about 0.17 KB/s, its disk-backed log volume's
share.

The log agent keeps recent records in memory on hosts with 8 GiB or more — a
500 MB reservation, of which this instance held about 257 MB during the
measurement — and records reach the SSD only when the agent moves them to its
index, which kept the on-disk index at its 0.4 MB schema floor here. On the
same day's code the agent idled at about 1.2 percent of a core. Smaller hosts
leave the memory tier off, and their records write to the index as they
arrive, at the pace of ingestion. The reservation counts the pages the records
use; one full-text merge can carry the tier's footprint past it by at most 2048
pages (8 MiB). A retiring container's final collection may write up to 64 MiB
past the reservation, which moves to the index afterwards; a retirement that
needs more is reported as a collection gap. An agent that stops moves its
container records to the index first; the other records still in memory are read
again from their sources when it starts, up to the 500 MB.

An authenticated API request carries about 2.6 ms of security work in its 4.3
ms median — the access token check, DPoP, the revocation lookup and the rate
limiters — measured on 3 December 2026 on a disposable seeded environment;
the [measurement record](../../../docs/verification/security-layer-latency.md)
states its conditions.

### Worker pair memory at rest

A process's proportional set size (PSS) counts its private memory and an equal
share of each page it shares with other processes, so the figures of several
processes add up without counting a shared page twice. The
[worker layout](../configuration/deployment-profiles.md#worker-layout) sets how
many processes the pair runs.

On 10 December 2026, a 4 GB deployment in the 4 GB libvirt qualification guest
(Debian 12, kernel 6.1, no swap) ran images built from `eb140b230`. That build has
the start-up compile and the supervisors without the kernel, but none of the later
mechanisms that [One-gigabyte hosts](#one-gigabyte-hosts) lists. Without the
compact layout and the fixed-count rule, the pair ran the `split` layout with an
autoscaler. Sampled idle after `start` and again 120 seconds later, with the same
result:

| Unit | Process | PSS (MiB) |
| --- | --- | ---: |
| Control | Supervisor | 39 |
| Control | Outbox relay | 62 |
| Control | Scheduler | 50 |
| Control | Media coordinator | 54 |
| Control | Autoscaler | 37 |
| Control | **Total** | **245** |
| Execution | Supervisor | 38 |
| Execution | Native daemon | 37 |
| Execution | `async` consumer | 105 |
| Execution | `scheduler` consumer | 91 |
| Execution | **Total** | **272** |

The `compact` layout of the 1 and 2 GB starting points, with its fixed consumer
count, has no sample at rest yet: the 1 GB deployment that runs it has not
finished `start`, as [One-gigabyte hosts](#one-gigabyte-hosts) describes, and no
2 GB deployment has been measured.

## CPU

Original playback and stream copy need little CPU; conversion needs the CPU in
the [cost table](#measured-software-cost-per-job). No container is pinned to a CPU
set or capped by a CPU quota. Under contention, each container receives CPU
through its own cgroup at Docker's default weight, so web, PostgreSQL, the pooler
and the control unit keep their share while the execution unit encodes.

Inside the execution unit, the native daemon starts every FFmpeg encode, copy and
helper command at nice 10. Encodes therefore yield to the unit's own lease
renewal, supervisor, native daemon and consumers. Nice ranks processes only within
one cgroup; it has no effect between containers. On an otherwise idle host,
encodes still receive all the CPU they can use.

## Storage

Media folders and the media volume are mounted read-only for playback and workers.
Stream copies, encoded renditions and transcode state are written to separate derived
volumes, which grow with the cached presentations an instance keeps. See
[Storage and Data](storage-and-data.md) for each volume, its writers and what to
back up.
