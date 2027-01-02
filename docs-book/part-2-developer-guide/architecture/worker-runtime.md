# Worker Runtime

Bånder divides its runtime between the web server and a pair of worker
containers. The web container answers clients; the control unit and the execution
unit of the worker pair run everything that is queued, scheduled or encoded. This
page is the developer reference for that division: which process owns which work,
how the asynchronous workload catalog decides whether a dispatched message leaves
the calling process, and which state the processes share. Deployment and operation
belong to the operator manual: [Background Work](../../part-1-operator-guide/workers/background-work.md)
covers the pair's duties, admission and recovery,
[Worker Deployment](../../part-1-operator-guide/workers/worker-deployment.md) the
host manifest and controller, and
[Worker Supervisor](../../part-1-operator-guide/workers/worker-supervisor.md) the
supervisor's options, restarts and exit codes.

## Process Ownership

### Web

`app:serve` is the web server. [ServeCommandPass](../../../src/Shared/Infrastructure/Swoole/ServeCommandPass.php)
registers it as a second name for the Swoole bundle's `swoole:server:run`, and
[start-web.sh](../../../docker/general/start-web.sh) runs it as the web
container's process. It owns HTTP requests, file and media delivery, WebSocket
connections and the `/health`, `/ready` and `/live` checks of
[HealthCheckController](../../../src/Shared/Interface/Controller/HealthCheckController.php).

The web server runs no background work. [swoole.yaml](../../../config/packages/swoole.yaml)
sets `task_worker.settings.worker_count` to `0`, and
[services.yaml](../../../config/services.yaml) excludes `CpuProcessPool` from
service registration. Encoding, scheduling and the outbox relay run in the worker
pair, so restarting web ends its client connections while work in the pair
continues. Replacing the pair is a separate retirement; see
[Stop, replace or recover workers](../../part-1-operator-guide/workers/background-work.md#stop-replace-or-recover-workers).

PostgreSQL I/O of a Swoole worker does not yield, so a query that waits holds every
request and WebSocket of its worker.
[QueryLimits](../../../src/Shared/Infrastructure/Doctrine/Platform/QueryLimits.php)
therefore bounds the web server's queries: 5 seconds for each wait on a lock and 20
seconds for a statement. The server master turns the limits on before it forks its
workers, each connection asks for them in its start-up options, and PgBouncer keeps
them per client, so a worker or a console command that gets the same server connection
next has none. A request with a good reason to run longer calls
`QueryLimits::extendStatements()` inside its transaction.

A cancelled query reaches the application as `LockWaitExceeded` or
`QueryTimeExceeded`. Both are a `ServerFault`, which
[ExceptionSubscriber](../../../src/Shared/Infrastructure/EventListener/ExceptionSubscriber.php)
answers with `503`. A `catch` that turns every failure into a refusal, as a sign-in
does, has to let a `ServerFault` through.

`ConnectionWaitExceeded` is one too: the pooler gave the transaction no server connection
within 10 seconds, so PostgreSQL has seen nothing of it. Both waits decide nothing about their
own transaction, and the answer asks the client with `Retry-After` to send the request again.
A request that has committed another transaction before is not asked, and its answer gives the
reason `partly_done`, unless its method is safe, such as `GET`. The Subsonic API writes by `GET`,
so its route declares that
([WritesByGet](../../../src/Shared/Application/Http/WritesByGet.php)), and the commits decide
there too. A write that is as good when it happens twice, such as the time of an app key's last
use, runs in `CommittedWork::bookkeeping()` and does not count. The driver middleware notes each commit of a change for the coroutine of
the request ([CommittedWork](../../../src/Shared/Infrastructure/Doctrine/Platform/CommittedWork.php));
it does not see a function that writes. A connection that is lost later
stays Doctrine's `ConnectionLost` and a `500`, because its transaction may have been
committed. Doctrine closes a connection after `ConnectionLost` alone;
[BaanderConnection](../../../src/Shared/Infrastructure/Doctrine/Platform/BaanderConnection.php)
does so after `ConnectionWaitExceeded` as well. When Swoole cancels the coroutine of a
waiting query, its connection cannot serve another one and counts as lost. A query on a
connection where another coroutine still waits for its result fails with `ConnectionInUse`.
That is a mistake in the code, and the connection stays open, because the other coroutine may
be in a transaction.

A web worker has few database connections, three in the smallest preset, and a request
keeps the one it has borrowed until it ends. A request that waits for something else
therefore calls
[RequestWait](../../../src/Shared/Infrastructure/Doctrine/RequestWait.php) first, which
gives back its entity manager, connection and event manager. The next query borrows them
again, and entities loaded before are detached. A request therefore saves what it has
changed before it waits, because unsaved changes are lost. The tests refuse such a wait.
Elsewhere `RequestWait` only logs entities that were persisted or removed and not flushed;
it does not look for changed ones. These callers cover most code:

- `WaitingHttpClient` wraps both HTTP transports, that of `PublicHttpClient` and
  Symfony's `http_client`; `NativeDnsResolver` and the log viewer's node client and SQL
  process call it themselves.
- `AsyncSleeper`, the service of `SleeperInterface`, calls it before each sleep. The
  MusicBrainz and LRCLIB clients wait for their turn through it.
- `ServerControl` calls it before the other web workers answer.

Inside a transaction `RequestWait` releases nothing and logs the caller at `debug`. Work
outside a request, such as a job or a command, keeps its connection. A streamed response
runs in a coroutine of its own, without a request: a callback that reads the database and
then writes for long calls `PooledDatabaseInterface::release()` in between, as
`StreamSegmentController` does.

The container builds services one at a time, so a constructor that waits for a pooled
connection would keep every other request from getting a new service.
`DatabaseCallInConstructorRule` makes PHPStan report a constructor in `App` code that
calls an entity manager, a connection or a manager registry. It does not see such a call
in another method that the constructor calls, nor one that a repository makes for it.

Mail would hold the whole worker, because PHP's network streams do not yield there
(`HookFlags::webServer()` says why). `MailProcessTransport` sends it from a process of
its own, `bin/send-mail.php`, one message at a time; a message that has waited five
minutes for its turn is given up.

When a web worker dies, by a fatal error, by the kernel or at the end of a reload, the master
keeps its connections and hands them to the worker that replaces it. That one knows nothing of
the requests, so
[OrphanedRequests](../../../src/Shared/Infrastructure/Swoole/OrphanedRequests.php)
answers each one that the dead worker had not begun to answer with `503` and
`Connection: close`, without `Retry-After`, because nobody knows what the request has changed.
An answer that had begun stays as it is: the master sends a file to its end without the worker.

`BackgroundWork` runs what a request leaves behind in a coroutine of its own, so that the
next request on the same connection does not wait for it. A draining worker reports itself
drained only when that work has ended. Half a second before its window ends it cancels
what is left, whose next wait throws `CoroutineCanceledException`.

### Worker units

`bin/worker-supervisor.php` is PID 1 of each worker container;
[start-worker.sh](../../../docker/general/start-worker.sh) execs it. The supervisor
runs without the Symfony kernel.
[WorkerSupervisorEntryPoint](../../../src/Shared/Infrastructure/Worker/WorkerSupervisorEntryPoint.php)
checks its options against the container's deployment, boot and unit identity and
against the deployment profile, and
[WorkerSupervisorRunner](../../../src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php)
builds the unit's children as `WorkerDefinition` objects. Which children a unit
runs depends on the deployment profile's worker layout and on whether the consumer
count is fixed:

| Unit | Worker ID | Layout | Process | Symfony kernel |
|------|-----------|--------|---------|----------------|
| Control | `relay` | `split` | `bin/console app:outbox:consume --time-limit=86400` | Yes |
| Control | `scheduler` | `split` | `bin/worker-scheduler.php` | Yes |
| Control | `media` | `split` | `bin/worker-media.php`, which starts one `bin/worker-media-job.php` child per admitted media job | Yes; each job child boots its own |
| Control | `control-loops` | `compact` | `bin/worker-control-loops.php`, which hosts the relay, scheduler and media loops and starts the media job children | Yes; each job child boots its own |
| Control | `autoscaler` | Both, unless the consumer count is fixed | `bin/worker-autoscaler.php` | No |
| Execution | `consumer-0` to `consumer-(n-1)` | Both | `bin/console messenger:consume async`; in `compact`, `consumer-0` runs `messenger:consume scheduler async` | Yes |
| Execution | `scheduled-consumer` | `split` | `bin/console messenger:consume scheduler` | Yes |
| Execution | `native` | Both | `bin/worker-native.php`, the native execution daemon | No |

Here n is the autoscaling profile's `maximumConcurrency`
(`WorkerAutoscalingProfile::consumerIds()`). The supervisor starts each
`WorkerDefinition` child with `-d memory_limit` set to the deployment profile's PHP
heap, and the consumers also pass it as `--memory-limit`. The native daemon is not
a `WorkerDefinition`: the execution supervisor starts it once it holds authority,
with a fixed 128 MiB heap (`DeploymentProfile::nativeManagerHeapMiB()`), and its
exit drains the unit. Both supervisors run each lease check in a fresh,
kernel-free `bin/worker-lease-agent.php` process.

Each child receives its launch identity in its environment:
`BAANDER_WORKER_NAMESPACE`, `BAANDER_WORKER_BOOT_ID`, `BAANDER_WORKER_ID`,
`BAANDER_WORKER_GENERATION`, `BAANDER_WORKER_LEASE_EPOCH` and
`BAANDER_WORKER_ROLES`. The supervisor replaces any inherited
`MESSENGER_CONSUMER_NAME` with `worker-<hash>-<boot>-<worker ID>-<generation>`,
where the hash is the first 16 hexadecimal digits of the namespace's xxh128
digest. A Redis consumer name is therefore unique to its deployment, boot,
worker and launch.

`BAANDER_WORKER_ROLES` lists the roles a process runs: one to four names,
comma-separated. A definition runs the role its worker ID names unless it is given
roles; the ordinary consumers carry `consumer`, the native daemon `native`,
`control-loops` carries `relay`, `scheduler` and `media`, and the `compact`
`consumer-0` carries `consumer` and `scheduled-consumer`.
[WorkerRoles](../../../src/Shared/Infrastructure/Worker/WorkerRoles.php) returns an
empty list for a missing or malformed value, so a role check fails closed. The
entry points check their role list rather than their worker ID:
`bin/worker-scheduler.php` and the scheduler's lease authority
([DoctrineSchedulerWorkerAuthority](../../../src/Scheduler/Infrastructure/Doctrine/DoctrineSchedulerWorkerAuthority.php))
require `scheduler`, the media environment
([MediaWorkerEnvironment](../../../src/Transcode/Infrastructure/Worker/MediaWorkerEnvironment.php))
requires `media`, `bin/worker-control-loops.php` requires exactly `relay`,
`scheduler` and `media`, and the scheduled console executor requires
`scheduled-consumer`.

The deployment profile's `workerLayout` is `split` or `compact`
([DeploymentProfile](../../../src/Shared/Application/DTO/DeploymentProfile.php)),
and `WorkerSupervisorRunner::definitions()` builds the children for it. In
`split`, each control role and each queue's consumer has a process of its own. In
`compact`, `control-loops` hosts the relay, the scheduler and the media manager,
and `consumer-0` consumes `scheduler` before `async`. Messenger's worker polls its
receivers in the order given and starts again from the first after each message,
so a due scheduled message waits only behind the message in hand. Further
consumers of a `compact` profile consume `async` alone. A profile whose
`minimumConcurrency` equals its `maximumConcurrency`
(`WorkerAutoscalingProfile::isFixed()`) has no `autoscaler` definition in either
layout. `WorkerRuntimeConfiguration::childProcessCeilingFor()` sizes each unit's
child ceiling for the layout and the fixed count.
[Size](../../part-1-operator-guide/configuration/deployment-profiles.md#size) names
the starting points that select `compact`.

The supervisor's readiness observation
([WorkerReadinessObservation](../../../src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php)),
described under [Readiness record](#readiness-record), checks the same role sets.
A process is a worker when its argument vector names a worker program; media job
children inherit `BAANDER_WORKER_ROLES`, so the variable alone never makes one. The
roles a worker declares must equal the roles its program runs (`programRoles()`),
and the unit's workers must match the worker IDs and role sets of `layout()`
exactly (`verifyLayout()`): a missing role, a role claimed twice other than
`consumer`, or an autoscaler at a fixed count fails the observation. The
worker-command drill check uses the same functions.

### PHP configuration and heap

The four kinds of process that run without the kernel load less PHP than the
image's default configuration. Each starts as `php -n -c <role ini>`, where the role
ini is a configuration file written for that process, so it reads that file and no
scanned directory:

| Process | Started by | Role ini | Shared extensions |
|---------|------------|----------|-------------------|
| Supervisor | [start-worker.sh](../../../docker/general/start-worker.sh) and the deployment's container recipe | `worker-supervisor.ini` | igbinary, pcntl, pdo_pgsql, redis |
| Native daemon | The execution supervisor | `native-manager.ini` | pcntl |
| Autoscaler | The control supervisor | `autoscaler.ini` | igbinary, pcntl, redis |
| Lease helper and retirement probe | Either supervisor ([LeaseAgentProcess](../../../src/Shared/Infrastructure/Worker/LeaseAgentProcess.php)) | `lease-agent.ini` | pdo_pgsql |

The image build writes the role inis into `/usr/local/etc/php/roles/` from
[roles.php](../../../docker/php/roles.php), and
[PhpRole](../../../packages/baander-core/src/PhpRole.php) names them for the code.
A role ini repeats the image's `php.ini` and settings files, so OPcache stays on,
the URL wrappers stay off and the memory limit matches the default. The build starts
PHP from each one and checks its extensions, OPcache, URL wrappers and memory limit.
The runtime stage writes the role inis first. The dev, production, ci and dev-runtime
stages change `php.ini` or `conf.d`, so each writes and checks them again after its
last change, and every image's role inis match its own default configuration.
The extensions cover what each process's code and Composer's autoload files call;
phpredis is built against igbinary and refuses to load without it, so the roles that
reach Redis list both. A call into an extension missing from the list fails when it
runs, not at build, so a change that makes one of these processes call a new
extension adds it to the role's entry.

The role options travel in the argument vector, never in the environment, which the
supervisor copies into every child. The relay, the scheduler, media,
`control-loops`, the consumers, each media job and each scheduled console command
boot the kernel and start as `PHP_BINARY` without role options, so they read the
default configuration with every installed extension.

Each resident process calls
[BootstrapMemory::release()](../../../src/Shared/Infrastructure/Worker/BootstrapMemory.php)
once, between its bootstrap and its loop: `gc_collect_cycles()`, then
`gc_mem_caches()`, which returns to the system the pages the bootstrap's peak left
in the Zend allocator's caches. The supervisor, the native daemon, the autoscaler,
the split scheduler and the relay call it before their loops; `control-loops` and
split media call it in their ready callbacks; a consumer calls it from
[ConsumerBootstrapMemorySubscriber](../../../src/Shared/Infrastructure/Messenger/ConsumerBootstrapMemorySubscriber.php),
the last listener of Messenger's `WorkerStartedEvent`. The memory stays returned
while the loop's working set stays below the bootstrap's peak. The lease helper,
media jobs and scheduled console commands exit after one task and do not call it.

### Restarts and drain

A child that exits with status 0, without a signal or error, and that reserves no
descendant processes has its containment confirmed and restarts under its
[RestartPolicy](../../../src/Shared/Infrastructure/Worker/RestartPolicy.php): five
restarts within 60 seconds. The relay, the scheduler and the autoscaler reserve no
descendants. The relay recycles this way at its 24-hour time limit; the autoscaler
refuses every launch after its first, so its relaunch fails. Any other exit drains
the unit with cause `role_failed`.

`control-loops` reserves the media job children and is the one exception.
[CooperativeLoopHost](../../../src/Shared/Infrastructure/Worker/CooperativeLoopHost.php)
steps the media, scheduler and outbox relay loops, in that order when several are
due together, and sleeps until the nearest due time. The media loop is due every
50 ms to reap its children, so the hosted relay
([OutboxRelayLoop](../../../src/Shared/Infrastructure/Event/OutboxRelayLoop.php))
relays at most one event and one delivery intent per step and is due again at once
while a backlog remains; the `split` relay keeps batches of 50. At 75 % of the PHP
heap (`CooperativeLoopHost::SOFT_HEAP_PERCENT`) or after 24 hours the host starts a
recycle: it returns, and the process exits 0, at the first point between steps
where no loop holds a child. A heap recycle first closes media admission, so the
wait ends once the running media children have exited and been reaped. A lifetime
recycle keeps admitting, since age does not grow the heap and closed admission
would hold queued work behind the longest-running child; if the heap reaches the
threshold while it waits, admission closes then. After that exit the supervisor
scans its PID
namespace ([PidNamespaceScan](../../../src/Shared/Infrastructure/Worker/PidNamespaceScan.php)):
a live process outside the tracked children's trees, other than PID 1, the lease
helper, a fork that has not called exec yet and a process entered from outside
the namespace, drains the unit with `role_failed`, and so does a process table it
cannot read. Otherwise the restart policy applies. A stop drains the media
children; a step that throws drains them and the process exits 1. A clean exit of
any other role that reserves descendants still drains the unit.

A unit that has not attempted a child launch within 90 seconds of starting
(`WorkerPeerHandshake::STARTUP_SECONDS`) drains, with cause `no_launch` unless the wait
for its peer failed first. Control starts first and waits for execution, which the
operator starts only after about 35 Docker calls that verify its container.

Once a drain begins, the supervisor waits up to 35 seconds for its
children and the native daemon to be reaped. It then exits 0 after a stop request,
and 1 after a failure, unless one lease observe through the lease helper answers
`retiring`: the failure was the deployment's retirement, and the supervisor exits
0 with cause `retirement_requested`. If the deadline passes first, it replaces
itself with a process that exits 1.
[Child restarts](../../part-1-operator-guide/workers/worker-supervisor.md#child-restarts)
and [Stop, replace or recover workers](../../part-1-operator-guide/workers/background-work.md#stop-replace-or-recover-workers)
give the operator's view of these rules, including lease timing and retirement.

### Lease and peer

Control acquires and renews the deployment lease (`LeaseAuthority::control()`);
execution observes it (`LeaseAuthority::observer()`) and cannot take it over. The
lease helper connects with `DATABASE_CONTROL_URL`.
[DeploymentJournalLimits](../../../src/Shared/Infrastructure/Worker/DeploymentJournalLimits.php)
holds the SQL limits: those of a renewal or an observation, which another one
follows, grow with the time its helper has, and the acquisition and the operator's
commands, which happen once, have longer ones.

A check that gets no answer is not a denial. A unit keeps its authority for as long as the
last confirmed lease can last, and that end is set so that it comes before the database's:
a confirmation says how much of the lease was left on the database's clock, and the unit
counts that from before it sent the request, on the host's monotonic clock, less 0.1
seconds. Only another confirmation moves the end.
[WorkerLeaseCheck](../../../src/Shared/Infrastructure/Worker/WorkerLeaseCheck.php) keeps the
same rule for the checks that the scheduler, the media coordinator and each media job make
themselves. `LeaseAuthorityTest` runs it against a database whose clock is a different one.

Business admission waits on the
admission gate in `WorkerSupervisorRunner::run()`: the unit must hold current
authority, and the peer's heartbeat on the IPC volume
([WorkerPeerHandshake](../../../src/Shared/Infrastructure/Worker/WorkerPeerHandshake.php))
must be fresh and at the same lease epoch. Execution also requires its native
daemon to answer a handshake on the socket. Control creates the boot's admission
ledger before execution can observe ready authority.

### Readiness record

Each supervisor publishes its unit's readiness as a record on the IPC volume,
`<boot>/<unit>-readiness.json`
([WorkerReadinessRecord](../../../src/Shared/Infrastructure/Worker/WorkerReadinessRecord.php)).
The record carries the namespace, boot, unit, lease epoch, both profiles, the
observed workers with their launch generations, and a monotonic timestamp. It is
written atomically with mode 0600, and spaces fill it to 4096 bytes. `docker container cp`
takes a file's size and its content in two steps, so every record needs the same length: a
shorter one that is replaced by a longer one in between would arrive cut off.
[WorkerReadinessFile](../../../packages/baander-core/src/WorkerReadinessFile.php)
in `baander-core` holds the file's path, its 4096-byte bound and the reader that
takes the record out of the tar stream `docker container cp` writes. The host's
`readiness` action and the deployment lifecycle both read the record through it.

While the unit holds admission,
[WorkerReadinessReporter](../../../src/Shared/Infrastructure/Worker/WorkerReadinessReporter.php)
observes it every 2 seconds with
[WorkerReadinessObservation](../../../src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php).
An observation reads the direct children's programs, roles and launch environment,
then connects to each Redis endpoint, pings it and, in execution, checks the
consumer registrations. One 1.5-second deadline bounds every connect and call, so a
stalled endpoint ends the observation before the peer heartbeat or the lease could
go stale. The reporter writes a ready record only when each observed PID and launch
identity matches the supervisor's own launch record. A child's launch or exit
rewrites the record as not ready until the next observation; a failed observation
records only its exception class and source line; a drain withdraws readiness.

The host's `readiness` action
([DeploymentReadiness](../../../src/Shared/Infrastructure/Worker/DeploymentReadiness.php))
reads both records with `docker container cp`, which copies from the container's
filesystem without starting a process in it. It accepts a single regular file of at
most 4096 bytes, closed to other users, for the active boot, lease epoch, unit,
layout and profiles. By a monotonic clock read after the copy returns, the record
must be less than 6 seconds old and not dated ahead; the host and the containers
read the same kernel's clock. A not-ready record is read again for up to 6 seconds,
three observation intervals. `Lifecycle::ready()` runs the operator's `readiness`
action as soon as both records read ready. If the action rejects while both records
still read ready, the next pass, 2 seconds later, runs it again. When 10 seconds
remain before its deadline, it runs the action whatever the records say, and that
run's verdict stands, so a pair that never settles fails with the operator's
diagnostic. An interrupt or a timeout ends the wait at once.

### Ordinary admission

Execution starts every ordinary consumer at boot, and a consumer stays resident
while it is parked. The *admission target* is the number of consumers that may
hold a receive permit.
[OrdinaryAdmissionTransport](../../../src/Shared/Infrastructure/Messenger/OrdinaryAdmissionTransport.php)
decorates the `async` transport. In a `consumer-N` process it acquires a permit
from the boot's [AdmissionLedger](../../../src/Shared/Infrastructure/Worker/Autoscaling/AdmissionLedger.php)
before each receive; in every other process it returns the undecorated transport.
Receive admission never gates publication, keepalive or the completion of a
delivery already held.

The control unit's autoscaler
([AutoscalingRunner](../../../src/Shared/Infrastructure/Worker/Autoscaling/AutoscalingRunner.php))
sets the target from samples of the `messages` stream
([RedisQueueSampler](../../../src/Shared/Infrastructure/Worker/Autoscaling/RedisQueueSampler.php))
and of the execution unit's cgroup. The execution supervisor takes the cgroup
samples with
[CgroupResourceSampler](../../../src/Shared/Infrastructure/Worker/Autoscaling/CgroupResourceSampler.php)
and publishes them through
[ResourceChannel](../../../src/Shared/Infrastructure/Worker/Autoscaling/ResourceChannel.php).
The `scheduler` queue and the media slots have their own admission. Only the
`async` transport is decorated, also in the `compact` `consumer-0`, so a receive
from `scheduler` takes no permit.

At a fixed consumer count no autoscaler runs. `AdmissionLedger::initialize()`
writes the target at the fixed count with reason `fixed`, and `tryAcquire()` skips
its controller-freshness test for that profile only; the fatal flag, the
future-clock check and the peer heartbeat check, which compares boot and lease
epoch, stay. The ledger keeps the autoscaler's severe-pressure brake itself: under
its admission lock, each acquire reads the execution unit's latest resource sample
and sets the target to 0 with `severe_resource_pressure` when the sample is no
older than `maxSampleAgeMs` and memory or PIDs reach `memoryStopPercent` or
`pidsStopPercent`, to `min(1, target)` with `measurements_unavailable` when the
sample is older or lacks a ratio, so a braked target stays at 0, and to the fixed
count with `fixed` otherwise. Memory is
`memory.current` over `memory.max`, or over `MemTotal` when the cgroup has no
limit; PIDs are `pids.current` over `pids.max`, or over the kernel's task bound.
The evidence (resource state, both ratios and the sample's age) lands in the
ledger.
[AutoscalingStatus](../../../src/Shared/Infrastructure/Worker/Autoscaling/AutoscalingStatus.php)
reports it, and with no controller to go stale its state stays `known` while
authority holds and no fault is recorded. Every managed preset writes the default
profile, minimum and maximum 1, so preset deployments run one consumer and take
this path at every size.
[Admission and native work](../../part-1-operator-guide/workers/background-work.md#admission-and-native-work)
states the policy for operators.

## Asynchronous Workload Catalog

The workload catalog is the `$workloads` array in
[messenger.php](../../../config/packages/messenger.php). Each entry names a message
class, its transport, a resource class and a `default` flag. A message with
`default` on is routed to its transport whenever it is dispatched. A message with
`default` off reaches its transport only when the dispatcher names it in a
`TransportNamesStamp`; otherwise it runs inline, like any message outside the
catalog. [Routing](../development/cqrs-and-messaging.md#routing) draws that
decision.

The catalog holds 29 production workloads. 27 are routed by default: 26 to
`async` and `ExecuteScheduledOccurrenceCommand` to `scheduler`.
`FetchLyricsCommand` and `SendWebhookCommand` are explicit-only. The test
environment adds `FailureTransportProbe`, routed to `async`.

| Message | Context | Transport | Resource class | Routing |
|---------|---------|-----------|----------------|---------|
| `BatchExtractCoversCommand` | Catalog | `async` | `coordination` | Default |
| `DrainAlbumMatchesMessage` | Catalog | `async` | `io` | Default |
| `DrainIntroAnalysisMessage` | Catalog | `async` | `cpu` | Default |
| `DrainVideoMatchesMessage` | Catalog | `async` | `io` | Default |
| `RefreshVideoMatchMessage` | Catalog | `async` | `io` | Default |
| `RunIntroAnalysisInlineCommand` | Catalog | `async` | `cpu` | Default |
| `DiscBackupObserved` | Library | `async` | `io` | Default |
| `FilesDiscovered` | Library | `async` | `io` | Default |
| `ScanLibraryCommand` | Library | `async` | `io` | Default |
| `FetchLyricsCommand` | Lyrics | `async` | `io` | Explicit only |
| `DeleteImageFilesCommand` | Media | `async` | `io` | Default |
| `GenerateImageDerivativeCommand` | Media | `async` | `cpu` | Default |
| `PruneMissingImagesCommand` | Media | `async` | `io` | Default |
| `ExtractAlbumCoverCommand` | Metadata | `async` | `cpu` | Default |
| `SyncAlbumMessage` | Metadata | `async` | `io` | Default |
| `SyncArtistMessage` | Metadata | `async` | `io` | Default |
| `SyncArtistsMessage` | Metadata | `async` | `io` | Default |
| `SyncLibraryMessage` | Metadata | `async` | `coordination` | Default |
| `SyncPeopleMessage` | Metadata | `async` | `io` | Default |
| `SyncSongMessage` | Metadata | `async` | `io` | Default |
| `SendEmailCommand` | Notification | `async` | `io` | Default |
| `SendPushCommand` | Notification | `async` | `io` | Default |
| `SendPushToSubscriptionCommand` | Notification | `async` | `io` | Default |
| `SendWebhookCommand` | Notification | `async` | `io` | Explicit only |
| `SyncCountryStationsCommand` | Radio | `async` | `io` | Default |
| `ExecuteRecommendationJobCommand` | Recommendation | `async` | `cpu` | Default |
| `ExecuteScheduledOccurrenceCommand` | Scheduler | `scheduler` | `coordination` | Default |
| `RelayOutboxCommand` | Shared | `async` | `coordination` | Default |
| `PrepareSubtitleAsset` | Transcode | `async` | `cpu` | Default |
| `PrepareTimelinePreview` | Transcode | `async` | `cpu` | Default |

The resource classes `io`, `cpu` and `coordination` describe the work. They
reserve no memory, CPU or slot; the deployment profile's consumer and slot counts
are the admission policy.

### Transports

[messenger_transports.php](../../../config/messenger_transports.php) is plain data,
read by `messenger.php` and, without a kernel, by the supervisor and the
autoscaler. It names the receivers, `async` then `scheduler`, and the `async`
stream, `messages`. It also holds the Redis options both stream transports share:
group `baander`, `delete_after_ack`, a 3600-second redelivery timeout, a
60000-millisecond claim interval, and `stream_max_entries: 0`, because MAXLEN
trimming would drop unread and pending deliveries. The `scheduler` transport reads
the stream `scheduler_occurrences`, which `messenger.php` selects through the
transport's DSN path. Both transports retry three times, starting at one second
and doubling up to 60 seconds. An exhausted delivery goes to the `failed`
transport, the PostgreSQL table `failed_messages`, which does not retry. The
supervisor refuses to start unless the receivers are exactly `async` and
`scheduler`.
[Retries and failures](../../part-1-operator-guide/workers/background-work.md#retries-and-failures)
gives the operator's procedure.

### Catalog checks

Three checks hold the container to the catalog:

1. [AsyncWorkloadCatalog](../../../src/Shared/Infrastructure/Messaging/AsyncWorkloadCatalog.php)
   validates the configuration when it is constructed: each entry names a concrete
   class, a transport that has a retry policy, one of the three resource classes
   and a boolean `default`. The policies must be exactly `async` then `scheduler`,
   each with bounded retry values.
2. [AsyncWorkloadCompilerPass](../../../src/Shared/Infrastructure/Messaging/AsyncWorkloadCompilerPass.php)
   compares the compiled container with the catalog. The routes must be exactly the
   default routes. Each workload needs a payload codec registered for the
   [JSON codec](../../../src/Shared/Infrastructure/Messaging/JsonMessageCodec.php)
   and a handler on the default bus that accepts its transport. Each transport must
   serialize through the signing serializer over
   [JsonTransportSerializer](../../../src/Shared/Infrastructure/Messenger/JsonTransportSerializer.php),
   sign every codec-registered type, and use a retry strategy equal to its policy.
   A mismatch fails container compilation.
3. [ValidatedSendersLocator](../../../src/Shared/Infrastructure/Messenger/ValidatedSendersLocator.php)
   checks each dispatch's selected senders, including an explicit
   `TransportNamesStamp`. A message outside the catalog may not select a transport,
   and a catalog message that selects one must select exactly its own. An envelope
   with a `ReceivedStamp` skips the check, so handling a delivery and retrying a
   failed message are not treated as new dispatches.

[WorkerTransportConfiguration](../../../src/Shared/Infrastructure/Messaging/WorkerTransportConfiguration.php)
checks `REDIS_URL` and `MESSENGER_TRANSPORT_DSN` in three places: before the host
controller creates containers
([DeploymentRuntimeEnvironment](../../../src/Shared/Infrastructure/Worker/DeploymentRuntimeEnvironment.php)),
before the supervisor launches a child, and in the readiness observation
([WorkerReadinessObservation](../../../src/Shared/Infrastructure/Worker/WorkerReadinessObservation.php)).
It admits one unambiguous `redis` or `rediss` endpoint that keeps the `messages`
stream, the `baander` group and the generated consumer name, and requires
`REDIS_URL` to have neither path nor query.
[Messenger configuration](../../part-1-operator-guide/configuration/environment-variables.md#messenger)
lists the accepted forms. The check reads the URLs only; it establishes neither
connectivity nor capacity.

### Work outside the queues

Several kinds of work stay in the calling process or reach a worker by another
path:

- `LyricsController` and `app:song:lyrics:fetch` dispatch `FetchLyricsCommand`
  without a stamp, so the fetch runs inline.
  `LyricsFetchRequester` and `BulkFetchLyricsHandler` stamp it for `async`.
- `CreateNotificationHandler` dispatches the email, push and webhook commands on
  [NotificationDeliveryBus](../../../src/Shared/Infrastructure/Event/NotificationDeliveryBus.php),
  which records a delivery intent in the caller's transaction instead of
  dispatching. The control unit's relay
  ([RelayNotificationDeliveriesHandler](../../../src/Shared/Infrastructure/Event/RelayNotificationDeliveriesHandler.php))
  decodes each committed intent, checks it against its stored channel and
  notification, and dispatches it with `TransportNamesStamp(['async'])`. This is
  the path by which `SendWebhookCommand`, which has no default route, reaches
  `async`. [Durable Event Replay](../development/cqrs-and-messaging.md#durable-event-replay)
  describes the outbox side.
- Recommendation generation admits its job synchronously:
  [GenerateRecommendationsHandler](../../../src/Recommendation/Application/CommandHandler/GenerateRecommendationsHandler.php)
  returns a `RecommendationGenerationResult`, and the queued
  `ExecuteRecommendationJobCommand` carries only the persisted job ID.
- [ImageController](../../../src/Media/Interface/Controller/ImageController.php)
  serves the original image when a preset or WebP derivative is missing and
  dispatches `GenerateImageDerivativeCommand`; once a worker has written the
  derivative, later requests serve it.
- Video transcodes, audio renditions, page pictures and prepared books do not use the bus. The web
  request commits an execution request in PostgreSQL, and the control unit's media
  coordinator claims it, so neither playback nor a reader waits behind the `async`
  backlog.

## Media Work

The control unit's media coordinator,
[MediaWorkerRunner](../../../src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php),
polls pending video, audio, disc-menu and page work while a slot is free. For each
claimed job it starts one `bin/worker-media-job.php` child on a native client slot,
with a fresh generation for that slot. The slots come from the deployment profile
(`DeploymentProfile::mediaClientIds()`): video and audio encoder slots under
`transcode`, one shared pool of copy slots under `remux`, and in every deployment one
page slot, `media-page-0`. A `remux` deployment encodes no video, so it runs no disc
menus.
[Media slots](../../part-1-operator-guide/configuration/deployment-profiles.md#media-slots)
gives the defaults.

A conversion of more than ten minutes of audio leaves the last free audio slot to songs,
unless the deployment has only one ([The queue](../contexts/transcode.md#the-queue)).

The page slot is a constant of the profile and no setting. It draws one batch of
[page pictures](../contexts/transcode.md#page-pictures) or prepares one
[book](../contexts/transcode.md#the-prepared-form) at a time, waits for no other kind
and takes no slot from one. A page job whose batch has no waiting reader gives the slot
up when a reader waits for another batch: it puts its batch back, keeps the finished
pages and exits 0, and the freed slot brings the next claim at once. `MediaSlotBounds`
counts its two pooled connections with those of the web and worker processes. A page or
a book that cannot be made is recorded in the batch's row, and the child still exits 0,
because any other status drains the unit.

A disc menu child encodes on a video slot. While the title it started plays
without a pop-up, it gives the slot back with `park` on its slot channel and says
`resume` before its menu runs again; the runner grants a free slot under a new
generation before it applies the cap below and before it admits new work. The
runner keeps at most four of these children without a slot
(`MediaSlotBounds::PARKED_DISC_MENUS`). A park beyond the cap sends `end` to the
longest-parked child whose channel is open and closes that channel; the child then
fails its session with its own message and removes the session's files.
`MediaSlotBounds` reserves the parked children's pooled connections in the video
slot maximum. An ended child holds its connections until it exits, so while more
than four children lack a slot, the runner keeps one video slot from new jobs for
each child beyond the cap. Renewal fails a session whose title has played six hours
without input.

The runner keeps a slot record, the PostgreSQL table `media_slot_holders`
([DoctrineMediaSlotRecord](../../../src/Transcode/Infrastructure/Worker/DoctrineMediaSlotRecord.php)),
with one row per child: its job kind and key, the session a video child's admission
named, and the native slot and generation it holds. A disc menu child that parked or
waits for a grant holds no slot. A launch, park, grant or reap marks the record
stale, and the step that marked it rewrites the launch's rows in one transaction at
its end. A write the database refuses is logged as a warning and retried by the next
step; a constraint violation is a defect and fails the step. `prepare()` deletes the
rows of the namespace's earlier launches while this launch holds the active lease,
and `drain()` writes the empty set once, after it has reaped every child. The web
server counts only the rows of a launch whose deployment lease is active and
unexpired, so the rows of a launch that stopped before its last write stop counting
when its lease expires.
[Worker pair execution](../contexts/transcode.md#worker-pair-execution) describes
the counts.

Each job child boots a fresh kernel in control. Probes, FFmpeg and media helpers
run in execution: the child submits them to the native daemon over the Unix socket
`native.sock` in the boot's directory on the IPC volume, and every request carries
the deployment, boot, lease epoch, client slot and generation. Scheduled console
commands also run in execution, but as direct children of the process that carries
the `scheduled-consumer` role, `scheduled-consumer` in `split` and `consumer-0` in
`compact`
([BoundedScheduledConsoleExecutor](../../../src/Scheduler/Infrastructure/Process/BoundedScheduledConsoleExecutor.php)),
not through the native daemon. The child runs with the profile's PHP heap.

The hardware probe runs only in the media coordinator: `bin/worker-media.php`, or
`bin/worker-control-loops.php` in `compact`, calls
`HardwareCapabilitiesProber::probeForWorker()` and publishes the encoder profile
through
[WorkerEncoderCapabilitiesSnapshotStore](../../../src/Transcode/Infrastructure/FFmpeg/WorkerEncoderCapabilitiesSnapshotStore.php).
Web reads that snapshot. It has no lazy probe: `HardwareCapabilitiesProber::getProfile()`
throws until a probe has run in the same process.
[Worker pair execution](../contexts/transcode.md#worker-pair-execution) lists the
Transcode components on both sides.

### Shared state

The processes share state through PostgreSQL, Redis, the IPC volume and derived
storage:

| State | Store | Written by | Read by |
|-------|-------|------------|---------|
| Deployment lease | PostgreSQL, through `DATABASE_CONTROL_URL` | Control's lease helper | Execution's lease helper |
| Peer heartbeat | IPC volume, per boot ([WorkerPeerHandshake](../../../src/Shared/Infrastructure/Worker/WorkerPeerHandshake.php)) | Each supervisor | The other supervisor |
| Readiness record | IPC volume, per boot ([WorkerReadinessRecord](../../../src/Shared/Infrastructure/Worker/WorkerReadinessRecord.php)) | Each supervisor | The host's `readiness` action and lifecycle, through `docker container cp` |
| Admission ledger | IPC volume, per boot ([AdmissionLedger](../../../src/Shared/Infrastructure/Worker/Autoscaling/AdmissionLedger.php)) | Control creates it; the autoscaler sets the target, or each acquire at a fixed count; consumers take and return permits | Autoscaler and consumers |
| Resource samples | IPC volume, per boot ([ResourceChannel](../../../src/Shared/Infrastructure/Worker/Autoscaling/ResourceChannel.php)) | Execution supervisor | Autoscaler; the admission ledger at a fixed count |
| Native requests | IPC volume, `native.sock` per boot | Media coordinator and job children, execution supervisor | Native daemon |
| Messages | Redis streams `messages` and `scheduler_occurrences` | Producers in web and workers, the relay, the scheduler | Consumers in execution |
| Queue of page pictures and books | PostgreSQL, `page_picture_batches` ([PagePictureBatches](../../../src/Transcode/Infrastructure/Doctrine/PagePictureBatches.php)) | Web admits and marks its waiting requests; page job children claim, renew and remove | Media coordinator, page job children, web |
| Page pictures and words | `CONVERT_STORAGE_PATH/page-pictures` ([PagePictureFiles](../../../src/Transcode/Infrastructure/Storage/PagePictureFiles.php)) | Page job children | Web |
| Prepared books | `CONVERT_STORAGE_PATH/prepared-books` ([PreparedBookFiles](../../../src/Transcode/Infrastructure/Storage/PreparedBookFiles.php)) | Page job children | Web |
| Media slot record | PostgreSQL, `media_slot_holders` ([DoctrineMediaSlotRecord](../../../src/Transcode/Infrastructure/Worker/DoctrineMediaSlotRecord.php)) | Media coordinator | Web, for the video slot counts of a start |
| Video and audio execution authority | PostgreSQL ([TranscodeRuntimeState](../../../src/Transcode/Infrastructure/Doctrine/TranscodeRuntimeState.php), [AudioRenditionRuntime](../../../src/Transcode/Infrastructure/Doctrine/AudioRenditionRuntime.php)) | Web admits; media job children claim, renew and observe | Media coordinator, web delivery |
| Encoder profile | `CONVERT_STORAGE_PATH/worker-encoder-capabilities.json` | Media coordinator | Web |
| Stream-governor learning | `CONVERT_STORAGE_PATH/qol-state` | Media job children | Media job children |

Both media authorities fence publication with the same primitives
([MediaRuntimeOwnership](../../../src/Transcode/Infrastructure/Doctrine/MediaRuntimeOwnership.php)).
A claim records the worker's namespace, boot, worker ID, launch generation, lease
epoch and a random claim token, with a lease that PostgreSQL measures by
`clock_timestamp()`. A write succeeds only while that exact owner holds a live
lease. Each claim starts a new execution generation, and desired state carries an
ordered revision, so a worker whose lease has expired cannot publish into the
current generation. `TranscodeRuntimeState::admit()` refuses to run outside the
producer transaction, so a video session and its execution intent commit or roll
back together. Resetting an evicted audio rendition
(`AudioRenditionRuntime::resetCompleted()`) succeeds only for the generation the
caller observed.
[Video Playback Controls](../development/video-playback-controls.md#playback-controls-and-generations)
follows controls, receipts and generations from the client side;
[Audio Renditions](../contexts/transcode.md#audio-renditions) covers the rendition
lifecycle.

A media job child restores the stream governor's learning before it admits work
and merges only its new samples back, under an exclusive lock on
`governor_state.lock` that it waits for with a bound
([LearningDataPersister](../../../src/QoL/Infrastructure/Swoole/LearningDataPersister.php)).

## Coroutine File Backend

The image builds Swoole 6.2.8 without io_uring: the `builder-swoole` stage of the
[Dockerfile](../../../Dockerfile) passes no io_uring option to `configure`, so
coroutine file reads and writes use Swoole's asynchronous thread backend. Docker's
default seccomp profile denies the io_uring system calls, and Swoole offers no
runtime fallback. The thread pool is bounded in two places:
[swoole.yaml](../../../config/packages/swoole.yaml) gives web
`aio_core_worker_num: 1` and `aio_worker_num: 4`, and `bin/worker-media-job.php`
sets both to `1` with `swoole_async_set()` before its coroutine runtime starts.
The `worker-production` suite (`php scripts/test.php run worker-production`)
writes a file and reads it back through coroutine file I/O in the built worker
image, in a container with no network, all capabilities dropped and
`no-new-privileges`.
[Coroutine file I/O](../../part-1-operator-guide/configuration/deployment-profiles.md#coroutine-file-io)
states the constraint for operators.

## Verification

The [worker runners](../testing/README.md#worker-runners) of the testing guide
qualify this runtime. [Messaging and Worker Qualification](../testing/workers-and-messaging.md)
covers the catalog and transport checks,
[Worker Transport and Runtime Qualification](../testing/worker-runtime-qualification.md)
the lease helpers, containment and worker commands,
[Worker Lifecycle and Production Image Qualification](../testing/worker-lifecycle-qualification.md)
recovery and the production image, and
[Worker Capacity and Autoscaling Qualification](../testing/worker-capacity-qualification.md)
the pressure drills and autoscaling measurements.
[Worker Runtime History](../../../docs/verification/worker-runtime-history.md)
keeps the dated inventories and verification evidence of the runtime redesign.

## See Also

- [Communication Map](communication-map.md#worker-deployment-pair) — the worker pair among the other communication paths
- [CQRS and Messaging](../development/cqrs-and-messaging.md) — commands, handlers, routing, retries and durable event replay
- [Transcode](../contexts/transcode.md) — the media components that run in the worker pair
- [Background Work](../../part-1-operator-guide/workers/background-work.md) — the worker pair for operators
- [Worker Deployment](../../part-1-operator-guide/workers/worker-deployment.md) — the host manifest, credentials and controller
- [Worker Supervisor](../../part-1-operator-guide/workers/worker-supervisor.md) — supervisor options, child restarts and exit codes
