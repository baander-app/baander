# Deployment Capability, Size and Runtime

This page describes the settings that bound web and worker capacity across a
Bånder deployment: its capability and size, its media slots, the PgBouncer
connection pooler and the Swoole runtime.

## Deployment capability and size

A deployment is described by two independent choices, both made before it starts:
its capability, which decides what media work the server may run, and its size,
which decides how much it runs. Any capability combines with any size within the
bounds below. Neither is a live server setting: changing either one replaces the
deployment.

### Capability

| Capability | `transcode` | `remux` |
|------------|-------------|---------|
| Original-file and compatible cached playback | Yes | Yes |
| Stream copy | In the video or audio slot of its kind | In shared copy slots |
| Audio and video re-encoding | In video and audio slots | Never |
| Video and audio slots | Accepted, bounded by the pooler | Refused |
| Copy slots | Refused | Required, 1–8 |
| Pages of magazines | In one slot of their own | In one slot of their own |
| Hardware encoder | Accepted with video slots above zero | Refused |

The `remux` capability permits original-file delivery, compatible completed cache
entries and stream copy, without audio or video re-encoding on any path. It
retains ordinary library maintenance, scheduling, relay and media coordination.
When original, cached and copied media cannot meet the receiving browser's
requirements, playback returns a compatibility explanation. Subtitle burn-in
requires re-encoding. Changing the audio transcoding setting does not enable an
encoder under `remux`. See [Transcoding](../media/transcoding.md#how-it-works) for delivery
selection.

### Size

Each size setting has a lower and an upper bound. A value outside its bound is
refused before anything starts, with the setting and its bound named.

| Setting | Preset `size` key | Profile field | Bounds |
|---------|-------------------|---------------|--------|
| Web workers | `webWorkers` | `webWorkers` | 1–16 |
| Database connection slots per web worker | `databaseSlots` | `doctrinePoolSlots` | 1–16 |
| Ordinary consumer limit | `ordinaryConsumers` | `ordinaryConsumerLimit` | 1–4 |
| Copy slots, `remux` only | `copySlots` | `sharedCopySlots` | 1–8 |
| Video slots, `transcode` only | `videoSlots` | `videoEncoderSlots` | 0 to the [pooler maximum](#media-slots); 8 by default, 12 with a hardware encoder |
| Audio slots, `transcode` only | `audioSlots` | `audioEncoderSlots` | 0 to the [pooler maximum](#media-slots); 12 by default |
| PostgreSQL shared buffers | `sharedBuffersMiB` | — | 32–16,384 MiB |
| PostgreSQL work memory per operation | `workMemMiB` | — | 1–1,024 MiB |

A request that uses the database holds one connection slot of its web worker while it
runs. A request that finds no slot free waits for one, for at most 30 seconds. Until
January 2027 each web worker opened one connection more than its number of slots. A
preset file of your own that started as the 1 GB or 2 GB example keeps today's number of
connections when you raise its `databaseSlots` by one.

A slot costs the web worker itself little: in a trial in January 2027 with 30,000 songs, a
worker with six busy slots held 2 MiB more than one with a single slot. What counts is
PostgreSQL's memory, and there the [server pools](#connection-pooler) are the limit, not the
slots. In that trial members read their lists, one or up to ten at a time, and a server
connection held 21 to 65 MiB of its own memory, most of them about 25. While seven members
read, the web server of the 1 GB starting point worked with three of them with
[`WEB_QUERIES_YIELD`](#server) set to `true`, and with one with `false`.

With `WEB_QUERIES_YIELD` set to `true`, a worker answers its other requests beside queries
that wait for locked rows as long as a slot and a server connection are free.

The two PostgreSQL settings exist only in the managed preset's configuration; no
PHP process reads them, so they are not part of the startup profile. The preset
derives the remaining database settings from the size:

| Derived setting | Value |
|-----------------|-------|
| Application server pool | 5 per web worker, or its database slots when it has fewer |
| Worker server pool | The ordinary consumer limit, 1 more in the `split` [worker layout](#worker-layout), and 1 for every 10 media slots, at least 1 |
| Control server pool | The larger of 4 and 2 × media slots ÷ 5, rounded up, where media slots are the copy, video and audio slots together |
| Direct connections | 4 |
| `max_connections` | The three pools, the direct connections and 3 superuser slots |
| `maintenance_work_mem` | Half of shared buffers, at most 256 MiB |
| `autovacuum_work_mem` | Half of `maintenance_work_mem` |
| `effective_cache_size` | Four times shared buffers |

The rendered PostgreSQL file keeps parallel query off, so a query's memory stays
within one backend's work memory, and sets `timezone = 'UTC'`.

The PHP heap follows the host's memory as well: every web worker and
worker-side PHP role runs with a memory limit the preset derives from the
size's shared buffers — 128 MiB where shared buffers stay at or below
64 MiB, the two smallest starting points; 512 MiB where they reach
512 MiB, the two largest; and the 256 MiB default between. The startup
profile carries the limit as `phpHeapMiB`, bounded between 128 and
512 MiB, and a profile without the field keeps the 256 MiB default.

The same 64 MiB threshold selects the [worker layout](#worker-layout). The 1 and
2 GB starting points set `workerLayout` to `compact`, which runs fewer worker
processes; the larger starting points set `split`. A profile without the field
keeps `split`.

### Size starting points

Bånder ships one example preset configuration per starting point and capability
in [`deploy/preset/`](../../../deploy/preset/README.md). Start from the point nearest
the host's memory and adjust within the bounds, or generate a private preset for any
whole-gigabyte size with the preset generator, which interpolates every setting
between the bracketing steps and refuses values outside the bounds. The process and
PostgreSQL values of a starting point are the same for both capabilities; only the
media slots differ.

| Starting point | Web workers / database slots / consumer limit | Shared buffers / work memory | `transcode` media | `remux` media | Example files |
|----------------|------------------------------------------|------------------------------|-------------------|---------------|---------------|
| 64 GB | 12 / 16 / 4 | 1024 MiB / 64 MiB | 16 video, 24 audio | 8 copy | `example-64gb-transcode.json`, `example-64gb-remux.json` |
| 32 GB | 8 / 12 / 4 | 512 MiB / 32 MiB | 12 video, 16 audio | 8 copy | `example-32gb-transcode.json`, `example-32gb-remux.json` |
| 16 GB | 4 / 10 / 4 | 256 MiB / 16 MiB | 8 video, 12 audio | 8 copy | `example-16gb-transcode.json`, `example-16gb-remux.json` |
| 8 GB | 2 / 6 / 2 | 192 MiB / 8 MiB | 3 video, 6 audio | 4 copy | `example-8gb-transcode.json`, `example-8gb-remux.json` |
| 4 GB | 2 / 4 / 1 | 128 MiB / 4 MiB | 1 video, 2 audio | 2 copy | `example-4gb-transcode.json`, `example-4gb-remux.json` |
| 2 GB | 1 / 4 / 1 | 64 MiB / 2 MiB | 0 video, 2 audio | 1 copy | `example-2gb-transcode.json`, `example-2gb-remux.json` |
| 1 GB | 1 / 3 / 1 | 32 MiB / 2 MiB | 0 video, 2 audio | 1 copy | `example-1gb-transcode.json`, `example-1gb-remux.json` |

The consumer limit only caps the ordinary consumers: every starting point runs
one, as [Worker layout](#worker-layout) explains.

None of these starting points is qualified yet. The 2, 8 and 32 GB points
are unqualified guidance. The 4 GB `remux` point is meant to carry a claim: one
stream while a library scan and metadata updates run, on an x86 host with 4 GiB of
memory and swap off. Its cold start and two-player scenarios passed once on
11 December 2026. Its qualification still needs three repetitions and the
recovery, replacement and insufficient-memory runs, and those runs may reduce its
values. A second simultaneous stream at 4 GB is not refused, but it is outside
that claim. The 4 GB `transcode` point is accepted and unqualified. The 1 GB
`remux` point carries no claim. The floor claim it was meant to carry, one
original-file playback plus one stream copy on 1 GiB with swap off, was withdrawn
on 11 December 2026, after available memory in a 1 GiB x86 guest with swap off
fell to 6 MiB while the worker pair was starting and `start` did not finish. The
1 and 2 GB points stay as unqualified examples. The 1 and 2 GB `transcode` points are
audio-only: zero video slots disable video conversion, and two audio slots run
renditions. The 64 GB point stays
unqualified guidance until a larger qualification host exists. ARM hosts and
the Raspberry Pi remain unqualified.
[What you need](../getting-started/system-requirements.md) records what has been measured.

### Worker layout

The worker layout decides how many processes carry the roles of the
[worker deployment pair](../workers/background-work.md#the-worker-deployment-pair).
Both layouts run the same roles. A command-line PHP process keeps its own OPcache
copy of the code it runs, so `compact`, which runs the roles in fewer processes,
holds less fixed memory.

| Unit | `split` | `compact` |
|------|---------|-----------|
| Control | The supervisor; the outbox relay, the scheduler and the media coordinator, one process each; the autoscaler, unless the consumer count is fixed | The supervisor; one `control-loops` process that runs the outbox relay, the scheduler and the media coordinator; the autoscaler, unless the consumer count is fixed |
| Execution | The supervisor; the ordinary consumers `consumer-0` and up on `async`; a separate `scheduler` consumer; the native daemon | The supervisor; `consumer-0` on `scheduler` and `async`; any further ordinary consumers on `async` alone; the native daemon |

The consumer count is fixed when the worker manifest's `autoscaling` profile sets
`minimumConcurrency` equal to `maximumConcurrency`. Control then starts no
autoscaler in either layout, and admission holds the consumers at that count
unless the execution unit's resource sample shows severe memory or PID pressure or
goes stale; see
[Admission and native work](../workers/background-work.md#admission-and-native-work).
Every managed preset writes minimum and maximum 1, so a preset deployment runs one
ordinary consumer and no autoscaler at every size, and the size's
`ordinaryConsumers` only caps the count.

`control-loops` steps each loop when its pass comes due, in the order media,
scheduler, outbox relay when several are due together, and sleeps until the
nearest due time. The media coordinator's pass comes due every 50 ms to reap
finished media job children. To keep that cadence, the outbox relay hands on at
most one event and one delivery intent per pass in `control-loops` and comes due
again at once while a backlog remains. The process recycles itself when its heap
reaches 75 % of the PHP heap, 96 of 128 MiB at the 1 and 2 GB starting points, or
after 24 hours: it exits with status 0 at the first moment no media job child
runs, and the supervisor restarts it. A heap recycle stops admitting media jobs so
that the running ones can finish; a 24-hour recycle keeps admitting them unless the
heap reaches that mark while it waits. See
[Child restarts](../workers/worker-supervisor.md#child-restarts).

`consumer-0` polls `scheduler` before `async`, so a due scheduled occurrence goes
ahead of queued ordinary work. It can still wait behind the message the consumer
is handling, such as a long library scan. In the `split` layout the separate
`scheduler` consumer does not wait behind ordinary work.

### Startup profile

Web and worker processes read their capability and process size from one
environment variable, `BAANDER_DEPLOYMENT_PROFILE`, which holds the profile as
JSON:

```json
{"capability":"transcode","webWorkers":4,"doctrinePoolSlots":10,"ordinaryConsumerLimit":4,"sharedCopySlots":0,"videoEncoderSlots":8,"audioEncoderSlots":12,"phpHeapMiB":256,"workerLayout":"split","hardware":null}
```

An unset or empty variable means this default: `transcode` at the 16 GB starting
point. Development instances and the development Compose stack run it; the
deployment preset, the worker controller and the qualification harness always
write the profile explicitly. Web, workers and the version 9 worker manifest must agree;
conflicting settings fail startup, and web health reports a profile that differs
from the active worker boot's. Print the effective profile, or one built from other
settings, with
[`app:deployment:profile:show`](../commands/app-deployment-profile-show.md) instead
of writing the JSON by hand.

The development Compose stack's PostgreSQL loads `docker/postgres/conf/postgresql.conf`,
which is the file rendered for the 16 GB starting point, and its Compose file sets
the pooler pools of that default profile. An installation renders its PostgreSQL
configuration and pooler pools from its own size.

### Managed preset

An installation runs the managed complete-stack preset. Set `capability` and `size`
in its private configuration and run the deployment tool:

```bash
deploy/preset/deploy.sh render --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh status --state /srv/baander/preset-state
deploy/preset/deploy.sh stop --state /srv/baander/preset-state
```

The tool resolves available images to immutable IDs and starts the gateway,
web, PostgreSQL, the connection pooler, Redis and worker pair. It does not build or
pull images. A later `start` retires the saved workers and stops the saved services
before installing the selected configuration. `stop` retains named data volumes.
Preserve the private state directory to recover an interrupted operation: the next
`start` or `stop` first removes the helper containers that a killed one left behind. If
the worker containers were removed outside Bånder, `start` or `stop` needs
[`--workers-removed`](../workers/background-work.md#workers-removed-outside-bånder). See
[Install](../getting-started/installation.md) for image preparation and account setup.

Each `start` compiles the application's Symfony container once, after PostgreSQL,
Redis and the pooler are up and before migrations, web or the worker pair run. A
one-off helper on the application image empties the deployment's kernel cache
volume, `<name>-kernel-cache`, compiles into it with the deployment's runtime
configuration, and records the application build it compiled. Web, the migration
and secrets steps and both worker units mount that volume as their `var/cache`
and boot from the one compile instead of each compiling its own; a restarted web
container boots from it as well. A process whose image carries another application
build refuses to boot from the volume and names both builds; run `start` again to
compile for the current images. A failed compile stops `start` before migrations.

The preset turns OpenTelemetry export off for web and workers. To export traces,
set `OTEL_ENABLED` and `OTEL_EXPORTER_OTLP_ENDPOINT` in the configuration's
`environment` object.

No rendered service or worker unit carries a CPU, memory or PID limit or a CPU
set. The only limit the preset keeps is Redis's own `maxmemory`, set by
`resources.redisMaxmemoryMiB` (default 192). Media work is bounded by the media
slots instead; [What you need](../getting-started/system-requirements.md) explains how to choose
them and the kill order that applies under host memory pressure.

### Media slots

A `transcode` configuration sets its slots in the `size` object:

```json
{
    "capability": "transcode",
    "size": {"webWorkers": 4, "databaseSlots": 10, "ordinaryConsumers": 4, "sharedBuffersMiB": 256, "workMemMiB": 16, "videoSlots": 8, "audioSlots": 12}
}
```

`videoSlots` and `audioSlots` are each optional. An unset count takes its default,
8 video or 12 audio. Zero disables that kind: instead of waiting for a slot, its
conversions and stream copies are refused with the compatibility explanation
described above. A `remux` configuration requires `copySlots` and refuses
`videoSlots` and `audioSlots`. A deployment managed without the preset sets the same
counts through `BAANDER_DEPLOYMENT_PROFILE` and the worker manifest's `deploymentProfile`;
`app:deployment:profile:show` prints both.

Every deployment has one more slot, which draws the pages of magazines, comics and other
PDF files. No setting changes it, it takes nothing from the slots above, and readers get
their pages while every other slot is busy.

A top-level `hardware` entry in a `transcode` configuration names a hardware
encoder, for example
`"hardware": {"accelerator": "vaapi", "device": "/dev/dri/renderD128"}`. When a
hardware encoder is named, unset video slots default to 12 instead of 8. [Hardware
Acceleration](../media/hardware-acceleration.md#hardware-acceleration) describes the fields, the
device pass-through and the startup check.

The maximums come from the pooler, the only fixed resource bound left. PgBouncer
admits 500 client connections. The web workers, worker roles, scheduler, lease
agents, the page job, and an operator's console command and deployment controller hold
a number that follows the size; at the 16 GB starting point they hold 67, which leaves
433 for video and audio jobs. A video job opens 3 pooled connections and an audio job 2. Disc
menus run on video slots, and each media worker keeps up to 4 of them without a
slot while their titles play, at 2 connections each, so a profile with video slots
also reserves 8. At that size a profile accepts at most 141 video slots or 216
audio slots, and both kinds together must satisfy
`3 × videoSlots + 2 × audioSlots + 8 ≤ 433` when it has video slots. A smaller
size leaves more connections for media jobs.
[`app:deployment:profile:show`](../commands/app-deployment-profile-show.md) prints the
maximums for any size. Rendering the preset and building the profile both reject a
larger value and name the bound it exceeds.

### Connection pooler

Every deployment reaches PostgreSQL through PgBouncer 1.26.2, run from the database
image as its own `pooler` service on port 6432. It runs in transaction mode: a
client holds a server connection only for the length of a transaction, so
PostgreSQL's backend count follows the pooler's server pools instead of the number
of clients. The pooler starts once PostgreSQL is healthy and runs without resource
limits.

The pooler exposes three aliases, each with its own server pool:

| Alias | Clients | Role | Server pool |
|-------|---------|------|-------------|
| Application, named like the database | Web and the console commands run beside it | The database user | 5 per web worker, or its database slots when it has fewer |
| Worker, the database name with `_worker` appended | The worker pair: queue consumers, the outbox relay, the scheduler and media jobs | The database user | The ordinary consumer limit, 1 more in the `split` [worker layout](#worker-layout), and 1 for every 10 media slots, at least 1 |
| Control, the database name with `_control` appended | Worker lease agents, media authority checks and the scheduler's own records | The database user's name with `_control` appended | The larger of 4 and 2 × media slots ÷ 5, rounded up |

The pools follow the [deployment size](#size). The development Compose stack uses those of
the 16 GB `transcode` starting point; an installation sizes them from its configuration.

| Starting point | Application | Worker, `remux` / `transcode` | Control, `remux` / `transcode` | `max_connections`, `remux` / `transcode` |
|----------------|-------------|-------------------------------|--------------------------------|------------------------------------------|
| 1 GB | 3 | 2 / 2 | 4 / 4 | 16 / 16 |
| 2 GB | 4 | 2 / 2 | 4 / 4 | 17 / 17 |
| 4 GB | 8 | 3 / 3 | 4 / 4 | 22 / 22 |
| 8 GB | 10 | 4 / 4 | 4 / 4 | 25 / 25 |
| 16 GB | 20 | 6 / 7 | 4 / 8 | 37 / 42 |
| 32 GB | 40 | 6 / 8 | 4 / 12 | 57 / 67 |
| 64 GB | 60 | 6 / 9 | 4 / 16 | 77 / 92 |

Requests that wait for one locked row can take every connection of the application pool.
The worker pair then goes on, because its alias has server connections of its own. They are
one for each process that can keep a transaction open for the length of a job, which is an
ordinary consumer and in the `split` layout the consumer of the schedule. The outbox relay,
the scheduler, the media coordinator and the media jobs, whose transactions are short, share
one more for every ten media slots. A media job renews its claim every three seconds, and a
renewal that waits for ten seconds costs it the claim. The control
alias keeps its own server connections for the same reason, so lease renewals and authority
checks do not wait behind either. PgBouncer sets its query wait per user, so control
traffic logs in as its own role, a member of the application role. A control
query that finds no free server connection fails after one second, before the
lease agent's 2-second deadline; a query on another alias fails after 10 seconds. The web
server then answers `503`, because nothing of the transaction has begun, and asks the client
with `Retry-After` to send the request again. It leaves `Retry-After` out when the request
has already committed another transaction; see
[Database queries that reach a time limit](../operations/troubleshooting.md#database-queries-that-reach-a-time-limit).
[Health and metrics](../operations/health-and-metrics.md) describes what the pooler
does while PostgreSQL is stopped, unreachable or frozen.

`DATABASE_URL` points at the application alias, in the worker pair at the worker alias, and
`DATABASE_CONTROL_URL` at the control alias and role. Web and workers require both; the
preset derives them from `DB_USERNAME`, `DB_PASSWORD` and `DB_DATABASE`. Work that needs session
state or the server itself bypasses the pooler and connects to PostgreSQL
directly; no URL setting names that path. The direct path serves the preset's
migrations, the pooler credentials step, the preset's PostgreSQL settings
verification, development checkpoints, `pg_dump` backups run inside the PostgreSQL
container and an operator's `psql` session. The migrations' session therefore ends
with them instead of staying in the application pool. The test configuration also
points both URLs directly at PostgreSQL.

The pooler authenticates with SCRAM-SHA-256 from an auth file. Before the pooler
starts, a one-off credentials step derives one verifier per role from
`DB_PASSWORD`, applies it with `ALTER ROLE` over a direct connection and writes
the same verifiers to `userlist.txt` in a dedicated pooler credentials volume.
Only the pooler mounts that volume, read-only. The file holds no plain-text or
MD5 password, and the pooler does not mount the application secrets volume. An
unchanged password keeps its verifiers, so rerunning the step leaves a running
pooler working.

PostgreSQL's `max_connections` is the three pools plus a direct reserve of four plus
three superuser slots: 20 + 7 + 8 + 4 + 3 = 42 at the 16 GB `transcode` starting point
and 8 + 3 + 4 + 4 + 3 = 22 at the 4 GB `remux` starting point. The direct reserve
serves the direct connections above. `start` holds at most one of them at a time, so a
backup, an operator's session and the settings verification fit beside each other while
all three pools are full. The database user's fifth direct connection is refused with
`remaining connection slots are reserved for roles with the SUPERUSER attribute`; the
role `postgres` can still connect through the superuser slots.

Pooled connections disable named server-side prepared statements. The image's
PostgreSQL driver frees them with SQL `DEALLOCATE`, and PgBouncer does not map that
statement to its own renamed statements, so the transaction would abort.

PostgreSQL runs in UTC. Every rendered PostgreSQL file sets `timezone = 'UTC'`, a
migration sets the database's default zone, and web and each worker supervisor
refuse to start when the server's default zone is not UTC. The check runs only at
start, and a zone it cannot read counts as wrong: while PostgreSQL cannot be reached,
they refuse to start as well.


## Server

| Variable | Default | Description |
|----------|---------|-------------|
| `DEFAULT_URI` | `https://localhost` | Base URL used by the router for generating absolute URLs. Should match `APP_URL` in production. |
| `HEALTH_MONITOR_INTERVAL_SECONDS` | `60` | Seconds between the web server's health checks, which raise [health alerts](../administration/notifications.md#health-alerts). |
| `WEB_DRAIN_SECONDS` | `30` | The web server's drain deadline: how many seconds a stop or restart of the web server may take at most. At least `8`; a smaller value stops the server from starting, and the deployment preset refuses it. Give the container a stop timeout of this value plus 5 seconds, as the deployment preset does; see [Stopping and restarting the web server](../maintenance/web-server-restarts.md#stopping-and-restarting-the-web-server). |
| `WEB_QUERIES_YIELD` | `false` | Whether a web worker serves its other requests while a query waits, for example for a row that another request has locked. `false`: the whole worker waits with the query, at most 5 seconds for a lock. `true`: only the request waits that sent the query. A value that is neither stops the server from starting. |

### Swoole

Configured in `config/packages/swoole.yaml`:

| Setting | Default | Description |
|---------|---------|-------------|
| `swoole.http_server.host` | `0.0.0.0` | Address to bind the HTTP server; `app:serve --host` overrides it. An IPv6 address binds an IPv6 socket; on `::` it also accepts IPv4 clients, which the server logs, rate limits and matches against trusted proxies as plain IPv4 addresses. |
| `swoole.http_server.port` | `9501` | HTTP server port. |
| `swoole.http_server.shutdown_timeout` | `WEB_DRAIN_SECONDS` | Seconds `swoole:server:stop` expects a stop to take; it waits 5 seconds longer for the server to exit. When the server is its container's PID 1, as in the shipped images, the command does not wait: it exits once the stop is requested. |
| `swoole.http_server.settings.heartbeat_check_interval` | `1` | Seconds between Swoole's checks for idle connections. A stop waits for the current interval to end before any worker stops, so keep it short. |

Swoole's `max_wait_time` is not set in this file. When the server starts, it derives the whole drain budget from the deadline D, `WEB_DRAIN_SECONDS`:

- the drain window, during which requests finish and clients are told to reconnect, is `floor((D - 4) / 2)`: 13 seconds at the default of 30;
- `max_wait_time` is `floor((D - 4 - window) / 2)`: 6 seconds at the default. After the window, Swoole stops the HTTP workers. The formula retains room for two Swoole stop phases;
- 4 seconds remain reserved as shutdown margin. Web starts no CPU process pool; encoders belong to the independent worker deployment.

The window, twice `max_wait_time` and those 4 seconds never add up to more than D.

The startup table of `app:serve` shows the derived `max_wait_time`, and the line the server logs when a drain starts names the deadline, the window and `max_wait_time`.

### Coroutine file I/O

The image builds Swoole 6.2 with its asynchronous thread backend for coroutine
file I/O. An io_uring-enabled build cannot read coroutine files under Docker's
default seccomp profile, and this Swoole version has no supported runtime INI
switch to select another backend. Rebuild the image with the shipped flags;
changing PHP INI or relaxing the worker's security profile is not the deployment
recipe.

Web configures `aio_core_worker_num: 1` and `aio_worker_num: 4`. Each private media
job sets both limits to `1` before its helper forks or a reactor starts. These
finite thread limits apply independently of the host CPU count.

### PHP memory limit

The production image sets `memory_limit` to `512M` in
`/usr/local/etc/php/conf.d/zz-baander-production-memory.ini`. Processes use that
image default unless their launch command supplies an override. To change the image
default, override the file or add a later one in `conf.d`; explicit launch limits
still take precedence. Five kinds of process do not read `conf.d`: the log agent
and the worker processes that run without the kernel, which are the supervisor,
the native daemon, the autoscaler and the lease helper. Each starts from a role ini
that the image build writes from `php.ini` and `conf.d`, so a file added there
later does not reach them; the log agent also takes its memory limit from its role
ini. The managed preset starts web with the selected profile's PHP heap limit, and
the [worker supervisor](../workers/worker-supervisor.md) sets its children's limits with
`-d`. Every capability uses the PHP heap its size sets, 128, 256 or 512 MiB as
[Size](#size) describes, while reserving additional native and management memory.
The web server's
[memory check](../operations/health-and-metrics.md#what-is-checked) measures each HTTP worker against its
effective limit. Changing PHP's heap limit alone does not change the worker's
admission reservation.

