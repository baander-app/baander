# System Requirements

This page describes what a Bånder host needs and how to size media work for it.
Bånder bounds media work with its own job slots. No container carries a CPU,
memory or PID limit or a CPU set, so the host's real capacity, not a configured
reservation, decides how much it can run. You find that capacity by trial: start
from the default slots, watch playback, and lower the slots when encodes fall
behind. The measured figures below give each job's cost on one reference host;
they are a starting point, not a guarantee for yours.

## Host software

- A Linux Docker host with cgroup v2 and a local Docker Unix socket for the trusted
  worker controller. The Docker daemon must run rootful: rendering the managed
  preset and creating worker units both refuse a rootless daemon, which cannot
  apply the negative out-of-memory scores described under [Kill order](#kill-order).
- Docker with Compose and Buildx.
- Host PHP 8.5 with Swoole and Composer for the image-build and deployment tooling.
  The direct worker controller, `bin/worker-deployment.php`, also needs the `posix`
  and `pdo_pgsql` extensions; the deployment preset runs the controller from its
  operator image instead.

[Installation](installation.md#prerequisites) lists the complete prerequisites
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
nearest the host's memory: 4, 8 or 16 GB. None of them is qualified yet. The 4 GB
`remux` starting point is meant to carry a claim: one stream while a library scan
and metadata updates run, on an x86 host with 4 GiB of memory and swap off. Its
qualification run is pending. A second simultaneous stream at 4 GB is not refused,
but it is outside that claim. The 8 and 16 GB starting points are unqualified
guidance.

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
[earlier household measurements](#measurements-before-the-pooler) show their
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
| Control unit (supervisor, lease agent, scheduler, relay, autoscaler, media manager) | −500 | Worker creation |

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
clients: the rendered PostgreSQL file sets `max_connections` to 21 at the 4 GB
`remux` starting point and 35 at the 16 GB `transcode` starting point.
More slots add pooler clients, not PostgreSQL backends.

The Bånder database image starts PostgreSQL with transparent huge pages disabled.
With the host mode `always`, huge pages could otherwise inflate each such
connection to about 95 MiB and exhaust host memory unpredictably. Keep the
image's entrypoint when you override the PostgreSQL command.

### Measurements before the pooler

These peaks come from the qualification on 3 November 2026. They measure the
previous `household` and `full` profiles, before the connection pooler was added,
before container limits were removed and before profiles were replaced by
capability and size. The household profile ran what is now `remux` with 2 web
workers, 4 database slots, 1 ordinary consumer and 2 copy slots, the process values
of the 4 GB starting point; the full profile ran the process and slot values of
the 16 GB `transcode` starting point. Each deployment served two simultaneous
players for at least 30 minutes while a library scan and metadata
synchronisation ran. In every completed scenario both players
advanced without a stall, and no service was killed for lack of memory.

| Component | Household peak (MiB) | Full peak (MiB) |
| --- | ---: | ---: |
| Web server | 1,080–1,426 | 1,006–1,536 |
| PostgreSQL | 462–768 | 472–844 |
| Redis | 16–24 | 17–25 |
| Gateway | 15–20 | 18–23 |
| Worker control unit | 388–464 | 393–467 |
| Worker execution unit | 645–730 | 630 |
| **Simultaneous deployment total** | **2,149–3,029** | **2,208–3,286** |

The ranges cover the cold import and the original-file and stream-copy scenarios
of three household deployments and one full deployment. A container's peak
includes reclaimable page cache from media files and database pages. The web
server's peak therefore rose toward its former 1,536 MiB limit during streaming
without indicating memory exhaustion. Under this two-player workload, both
profiles consumed similar memory. No size has been measured with the pooler and
without container limits; the pending 4 GB qualification will replace these
figures for the 4 GB `remux` starting point. [The roadmap](../../../ROADMAP.md) records that
open work.

### Not yet established

- **Smallest host size.** The measurements ran on a workstation with 62.7 GiB of
  RAM and no whole-host memory cap. They show per-service consumption, not the
  smallest host on which a complete deployment fits.
- **4 GB hosts.** The 4 GB `remux` starting point awaits its qualification run on a
  4 GiB x86 VM with swap off. A second simultaneous stream at 4 GB stays outside
  the claim, and the 4 GB `transcode` starting point is unqualified.
- **8 and 16 GB hosts.** Their starting points are unqualified guidance.
- **ARM and Raspberry Pi.** No ARM hardware, including the Raspberry Pi, has been
  qualified.
- **Shared host figures.** The measured deployments ran concurrently on one host,
  so host-wide memory pressure and swap describe several stacks at once.
- **The complete workload.** The mixed music-and-video scenario and three
  complete repetitions of the household profile did not finish before the
  3 November measurements ended.
  [The roadmap](../../../ROADMAP.md) lists the open qualification work.
- **Slot counts above the defaults.** Media authority checks use the pooler's
  control pool, which grows with the media slots. Counts above 8 video and 12
  audio rely on that pool's one-second wait and are unproven.

## Idle footprint

The cost of a deployment with nothing to do, measured on the reference host
(16 cores, 62.7 GiB of RAM) on 5 December 2026, release image built from master
`78557d4c1`, at the default 8 + 12 slots of the 16 GB `transcode` profile with
no job running.

The worker pair is nine processes. Each supervisor idles at about two
10-millisecond ticks per ten seconds — 0.2 percent of a core — and the
scheduler, media manager, autoscaler and consumers take one tick or none; the
native daemon blocks in its select and takes none. The media manager asks
PostgreSQL on a 250 ms cadence with the authority check at one second, and the
pair's total idle CPU stays under one percent of a single core. The heartbeat
writes once per second to the pair's IPC store, a shared tmpfs-backed volume
capped at 16 MB that the deployment lifecycle creates per boot, so the store
costs no SSD writes: over a quiet minute the control unit wrote zero bytes to
the disk and the execution unit about 0.17 KB/s, its disk-backed log volume's
share.

The log agent keeps recent records in memory on hosts with 8 GiB or more — a
500 MB reservation, of which this instance held about 257 MB during the
measurement — and records reach the SSD only through the retention sweep's
spill, which kept the on-disk index at its 0.4 MB schema floor here. On the
same day's code the agent idled at about 1.2 percent of a core. Smaller hosts
leave the memory tier off, and their records write to the index as they
arrive, at the pace of ingestion.

An authenticated API request carries about 2.6 ms of security work in its 4.3
ms median — the access token check, DPoP, the revocation lookup and the rate
limiters — measured on 3 December 2026 on a disposable seeded environment;
the [roadmap entry](../../../ROADMAP.md) states its conditions.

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

The media volume is mounted read-only for playback and workers. Stream copies,
encoded renditions and transcode state are written to separate derived volumes,
which grow with the cached presentations an instance keeps. See
[Storage and Data](storage-and-data.md) for each volume, its writers and what to
back up.
