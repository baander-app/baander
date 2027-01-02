# Troubleshooting

Start with the failed operation and its time: a login, a scan submission, a queued
job or playback. Then check the component that owns that stage. Restarting the web
server can restore a web process, but it does not restart the separate worker
deployment or deliver work waiting in the outbox.

These examples run on the installation host, from its checkout, using the `dc`
function from [Install](../getting-started/installation.md#command-context). They target the
deployment's Compose services: `gateway`, `web`, `postgres`, `pooler`, `redis` and
`log-agent`. The worker pair is not among them. `deploy/preset/deploy.sh status`
reports in `workersRunning` whether both of its containers run, and
[Background Work](../workers/background-work.md#observe-background-work) describes its
observation.

## Diagnostic Commands

First collect service state and recent logs, then ask the application to check its
connections and configuration:

```bash
dc ps
dc logs --since=1h --tail=200 web gateway postgres redis
dc exec -T web php bin/console app:health:check
dc exec -T web php bin/console app:config:validate
```

Read individual rows, including warnings. `app:health:check` can exit successfully
while the consumer, worker profile or memory row is unhealthy. Its CLI memory row describes the
checking process; Swoole can read `N/A` outside a web worker. It does not check
FFmpeg, outbox delivery or provider access. Configuration validation detects missing
or malformed settings but does not prove that every integration works. See
[Monitoring](health-and-metrics.md#health-checks) for the response and exit-code rules.

| Symptom | Start with | Next evidence |
|---------|------------|---------------|
| Pages return 502 or the web container restarts | [Swoole crashes](#swoole-crashes) | Proxy and application logs; web worker statistics |
| Requests return 503 and jobs stop | [Redis unreachable](#redis-unreachable) | Redis health row, service logs and effective credentials |
| All pages fail with connection errors | [Database connection refused](#database-connection-refused) | PostgreSQL health row and database logs |
| Scan submitted but catalog unchanged | [Media not appearing after scan](#media-not-appearing-after-scan) | Discovery, outbox, consumer and ingestion evidence |
| A mounted view stays stale | [Live views stop updating](#live-views-stop-updating) | Committed producer result, publication backlog, delivery health, authorization and HTTP refresh |
| Stream fails or a quality tier is absent | [Transcoding failures](#transcoding-failures) | Selected media job, FFmpeg and source permissions |
| Login or token renewal fails | [OAuth token issues](#oauth-token-issues) | Configuration, key readability, clock and DPoP error |
| The installer or a start refuses a media folder, or a library stopped playing and its scan fails | [A media folder is refused or missing](#a-media-folder-is-refused-or-missing) | The message, which names the folder and what to do |
| Upload or source access says permission denied | [Permission errors](#permission-errors) | Exact mount, process identity and path permissions |
| Registry registration or recovery fails | [Registry operations](../administration/registry.md) | Registry and relay service evidence |

## Log Locations

Use service names through `dc` so the command stays attached to the deployment's
Compose project:

```bash
# Follow this installation's web logs; Ctrl+C stops following
dc logs -f web gateway

# Bounded logs for a particular service
dc logs --since=1h --tail=100 redis
```

Docker logs carry the gateway's access log and the application's errors. Set
[`BAANDER_LOG_LEVEL`](health-and-metrics.md#log-level) to log warnings or every request
and background message as well. The application log is also `<environment>.log` in the
web container's log directory, which `BAANDER_LOG_DIR` names: a directory per rendered boot under
`/var/log/baander/web`, on the deployment's logs volume. Swoole's configured log is
in the same directory. The deployment's PostgreSQL configuration enables no logging
collector, so PostgreSQL's server log is its container output, `dc logs postgres`.
See [Monitoring: Logs](health-and-metrics.md#logs) for commands and worker-log
boundaries.

## Common Issues

### Live views stop updating

A connected socket does not establish that a change was published or that the
browser read its new contents. Record the affected view, account permissions and
operation time, and whether the browser reported an outage. Once freshness has been
degraded for 15 seconds of visible time, the browser shows a **Live updates
unavailable** toast; after 2 minutes it also adds an outage entry to the
notification bell. Routine refreshes show nothing, so a missing toast or entry does
not prove the view is current. Then trace the stages in order:

1. Confirm that the producer committed the expected change. For a scan or queued
   job, follow its completion through [Background Work](../workers/background-work.md#observe-background-work).
   A submitted job or successful enqueue is not a completed catalog change.
2. Collect web worker diagnostics:

   ```bash
   dc exec -T web php bin/console app:server:stats --json
   ```

   Inspect `live_updates` for every responding worker. Worker zero owns projection;
   `projector_enabled` need not be true elsewhere. A recent
   `last_successful_projection_check_age_ms` includes empty or busy checks and does
   not prove publication advanced. Compare `projection_error_count`,
   `backlog_observed`, and `last_observed_oldest_pending_age_ms`. That last value
   belongs to the most recent successful observation; it does not age with the
   clock. Null means an empty observed inbox only when `backlog_observed` is true.
   Backlog older than five seconds makes the pipeline degraded.
3. Check delivery separately. `last_successful_reconciliation_age_ms` and
   `max_subscription_read_age_ms` describe successful permission/revision reads;
   null means no successful read was recorded. Compare `active_subscriptions`,
   `read_error_count`, `pending_send_count`, and `slow_peer_close_count` across
   workers. Pending sends exclude a send already in progress. Error and close
   counts accumulate since worker startup, so compare samples and incident times.
4. Inspect the affected browser's network results without copying tokens or DPoP
   proofs. An authorization reset deliberately removes protected cached data and
   obtains `/api/live/recovery` before protected reads resume. A recovery `401` or
   `403` requires checking the account and current library, playlist, or admin
   access. Restoring a socket cannot restore revoked permissions. A temporary
   delivery failure with unchanged permissions instead retains readable data.
5. Once recovery succeeds, confirm that the affected resource endpoint is read
   again and returns the committed result. A failing HTTP refresh keeps the outage
   running after delivery recovers, so its toast or bell entry can still appear. A
   slow refresh that never fails shows nothing; the network results from step 4
   reveal it. Check that endpoint's status and application logs. If its response
   is current but the view is stale, retain a browser reproduction with the view
   and timestamps for a client-refresh investigation.

A `301` followed by a protected collection read's `403` can indicate a client URL
that differs from the registered route, including its trailing slash. DPoP signs
the original request URL; following a redirect does not sign the destination anew.
Retain the path and status sequence without the proof or token for a client fix.
Do not disable proof verification to make the redirected request succeed.

The browser expects readiness within ten seconds and valid health messages within
fifteen seconds. Visible degraded clients also recover over HTTP every thirty
seconds, with bounded retries. These are configured detection and recovery budgets,
not measured end-to-end latency. Server diagnostics describe the web process;
they do not prove rendered browser freshness. See the
[developer guide's field table](../../part-2-developer-guide/architecture/live-updates.md#inspecting-the-runtime)
for the diagnostic meanings. Verify the original view after correcting the failed
stage, without discarding a user's unsaved edits or restarting playback.

After a worker reload, a socket can remain open while its worker's authentication
and subscription maps have been replaced. The browser replaces that connection
when its ready or health deadline expires and obtains a fresh ticket. An open
socket alone is therefore insufficient recovery evidence: confirm new readiness,
the resource's authorized HTTP response and the rendered result. The same view can
retain readable data during a delivery outage while a later authorization change
requires it to remove protected content.

### Redis unreachable

Sessions, rate-limit checks, DPoP replay protection and background processing can
fail together because they use Redis. Protected requests may return `503` with a
retry delay. This is different from an exhausted rate limit or an invalid token;
see [Redis outage behavior](../../part-2-developer-guide/development/session-and-access-behavior.md#sessions-logout-and-a-redis-outage).

1. Inspect `dc ps`, `dc logs --tail=100 redis` and the Redis row in
   `app:health:check`. A stopped service, failed authentication and exhausted Redis
   memory require different corrections.
2. Check the credential source. The deployment derives `REDIS_URL` for web and
   workers from the configuration's `REDIS_PASSWORD`, and Redis takes its password
   from the same value when its container starts, so all three agree after a
   successful `start`. Editing the configuration changes none of them until the
   next `start`. Do not paste the configuration file or connection URLs into an
   incident report.
3. If the service is stopped, establish why before starting the deployment again
   with `deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state`.
   `start` retires the worker pair and stops the saved services before it starts
   the deployment, so the restart interrupts web and background work. To change the
   password, use the coordinated
   [Redis password rotation procedure](../maintenance/credential-rotation.md#rotating-redis-password).
4. Run `app:health:check` again, observe worker readiness and follow a pending job
   to progress. Restored connectivity alone does not show that delayed work has
   completed.

If the service is running but unreachable, inspect the deployment's private network,
`baander-private`, and the service attachments. Correct the cause before starting
the deployment again. Keep Redis data and queued messages intact; use
[Backup and Recovery](../maintenance/backup-and-recovery.md) if state recovery is required.

### Transcoding failures

A failed stream or missing quality tier can come from an unreadable source, an
unsupported codec, FFmpeg, worker execution or resource exhaustion.

1. Identify the media item and failed operation in the admin interface. Inspect
   the associated job, when present, with the job-monitor commands in
   [Monitoring](job-monitoring.md#job-monitoring). A health check is not a list of failed
   transcodes.
2. Identify the execution container and immutable image from the exact worker
   deployment's controller status. Inspect that unit's logs for probe or encoder
   errors. FFmpeg runs in this worker image; checking it in `web` only checks web.
   If the worker image is missing the binary, correct and rebuild the
   [worker image](../workers/worker-deployment.md#building-the-worker-image), then follow the confirmed
   retirement and fresh-boot procedure in [Upgrading](../maintenance/upgrading.md).
   Repeatedly retrying the job will not add the binary.
3. Inspect the source path and permissions in the container executing the work.
   The same source mount must be available to the admitted worker when it handles
   queued work. See [Storage and Data](../getting-started/storage-and-data.md).
4. Read web and worker logs around the failure. Check memory, disk space and codec
   errors before changing resource settings. When no encoder of the configured
   hardware accelerator qualifies, media control stops with the reason
   `hardware_encoder_unavailable`, and when the software encoder fails, with
   `software_encoder_unavailable`; see [Hardware acceleration](../media/hardware-acceleration.md#hardware-acceleration).
   Use [server statistics](health-and-metrics.md#server-stats) for the web process; they do
   not describe the worker containers.
5. Once the cause is corrected, verify playback of the affected item and the
   expected tier, rather than relying on a healthy probe. A transcode has no
   job-monitor record or failure-transport entry, so
   [failed-message handling](job-monitoring.md#failed-messages) has nothing to retry for it.

### The installer ended without a password

An installation made with `curl … | bash` before 28 December 2026 stopped after "Creating
the sign-in clients" without an error: the server runs, but it has no administrator and
no library. Run the same command again. It completes the installation and prints the
password.

### A media folder is refused or missing

Bånder looks at each [media folder](../getting-started/storage-and-data.md#media-folders)
before a start. The message names the folder and what to do, often as a command to copy.
The installer prints it. For a server that already runs, or that waits for a folder, read
the controller's log in the installation's directory:

```bash
docker compose logs --tail=50 controller
```

A deployment preset prints it at `deploy.sh start`, and `deploy.sh status` repeats it under
`mediaFoldersLeftOut`.

| The message says | What to do |
|---|---|
| The folder is closed to the user with the number 1000 | Run the command it prints, such as `sudo setfacl -R -m u:1000:rX,d:u:1000:rX '/srv/music'`. It adds the right to read and takes none away |
| SELinux keeps Bånder out | Run the command it prints, such as `sudo chcon -R -t container_file_t '/srv/music'`. A file you copy into the folder later gets the label too; a file you move there keeps its old one, so run the command again |
| The folder is empty | Mount its drive or share. If the folder is empty on purpose, put a file into it: `touch '/srv/music/empty.txt'` |
| The folder does not answer, or cannot be read | Check the drive, or the computer that shares the folder, then mount it again |
| The folder is a whole home, belongs to the operating system, or holds private keys or a socket | Name the folder with your media itself, such as `/home/anna/Music` |
| Two folders overlap | Name only the outer one, or put the two beside each other |
| Docker or Linux is too old | Update to Docker 25 and Linux 5.12 or newer |

While the server runs without a folder, its library keeps its titles, but they do not play
and a scan fails: `The folder /media/music is empty or cannot be read.` The one-command
installation looks for the folder every 30 seconds and takes it in by itself. With a
deployment preset, run `deploy.sh start` again.

When a drive went away while the server ran and is back now, the scan can still fail,
because running containers do not see a drive that is mounted later. Start the server
again, as [When a folder is missing](../getting-started/storage-and-data.md#when-a-folder-is-missing)
shows, then scan.

A scan can also fail with `None of the files that earlier scans found is in the folder`.
The mount point then holds a leftover file but not your collection: mount the drive. If you
removed or replaced the whole collection on purpose, put a file named `empty.txt` into the
folder and scan again; see
[Missing and returning files](../commands/app-library-scan.md#missing-and-returning-files).

### Permission errors

A path can be readable on the host and inaccessible to the user running the
application or worker. Check the exact failing path and its parent directories.
Replace `/media/music` below with the configured container-side library path:

```bash
dc exec -T web id
dc exec -T web ls -ld /media /media/music
```

Compare the effective process UID and GID with the mounted host path's owner, group,
mode and ACL. Check whether the mount is read-only. `HOST_UID` and `HOST_GID` are
`Dockerfile` build arguments that default to 1000; `deploy/preset/deploy.sh build`
does not pass them, so the supplied image's user keeps UID and GID 1000 whatever the
host shell exports. The worker has a separate mount
specification and must be checked separately.

For source media, grant the required read and directory traversal access;
[A media folder is refused or missing](#a-media-folder-is-refused-or-missing) has the
commands. Writable application data needs access at its own destination. Change only
the intended path's permissions after confirming ownership; a recursive ownership change over
all media or configuration can damage shared access. See
[Storage and Data](../getting-started/storage-and-data.md) for source and generated-data boundaries and
[File permissions](../maintenance/security.md#file-permissions) for secret-file protection.
Verify the same operation with the actual application or worker identity afterward.

### Swoole crashes

A 502 response can mean that the gateway cannot reach the web server; repeated
container restarts can mean the process exits or is killed.

```bash
dc ps
dc logs --tail=200 gateway web
```

Inspect the installed web container without assuming its Docker name:

```bash
docker inspect --format '{{.RestartCount}} {{.State.Status}} {{.State.OOMKilled}}' "$(dc ps -q web)"
```

Read the timestamps and error preceding an exit. If the process still responds,
collect `dc exec -T web php bin/console app:server:stats --json` to see web worker
memory, missing responses and connection pools. An OOM kill or increasing memory use
requires checking the host's memory and the workload before adjusting worker counts
or PHP's memory limit; the deployment sets no container memory limit. Use the effective Swoole settings in
`config/packages/swoole.yaml`; do not assume a shell variable changes them.

After correcting the cause, use the [web stop and restart procedure](../maintenance/web-server-restarts.md#stopping-and-restarting-the-web-server),
then verify `/live`, `/ready` and the failed user operation. A planned web restart
leaves the admitted background worker deployment running.

### Database connection refused

A refused connection means the client could not establish a database connection;
authentication, database-name and schema errors occur later and need their own fix.

1. Check `dc ps` and `dc logs --tail=100 pooler postgres`. The application reaches
   PostgreSQL through the `pooler` connection pooler, so a refusal can come from
   either service.
2. Check the credential source privately. The deployment derives `DATABASE_URL` and
   `DATABASE_CONTROL_URL` from the configuration's `DB_USERNAME`, `DB_PASSWORD` and
   `DB_DATABASE`. Both name the pooler, `pooler:6432`, on the deployment's private
   network, not `localhost`. Compare the database name and credentials without
   printing the URL.
3. If PostgreSQL is stopped, identify the cause and preserve its volume,
   `baander-postgres`, before starting the deployment again with `deploy/preset/deploy.sh start`.
   Storage corruption or missing data calls for
   [Backup and Recovery](../maintenance/backup-and-recovery.md), not a new empty volume.
4. Run `app:health:check` from the web container. Its PostgreSQL row executes
   `SELECT 1`. Then verify the failed operation and worker readiness. A successful
   connection does not establish that the schema is compatible with the running
   code; check [Upgrading](../maintenance/upgrading.md) if failures began after a release change.

### Database queries that reach a time limit

The web server gives each of its database queries 10 seconds to wait for a server
connection of the pooler, 5 seconds to wait for a lock and 20 seconds to run. Past either
of the last two, PostgreSQL cancels the query and rolls its transaction back, so nothing
is half written. Background workers, console commands and migrations have neither of these
two.

| The web log names | What happened | What the client gets |
|---|---|---|
| `ConnectionWaitExceeded` | Every server connection of the web server was in use for 10 seconds, or PostgreSQL did not answer. | `503` with `Retry-After`; the same request can succeed a moment later. |
| `LockWaitExceeded` | Another transaction held a row or a claim for longer than 5 seconds. | `503` with `Retry-After`; the same request can succeed a moment later. |
| `QueryTimeExceeded` | The query itself ran longer than 20 seconds. | `503` with the reason `query_time_limit`; the apps do not repeat it by themselves. |

After `ConnectionWaitExceeded` and `LockWaitExceeded` the answer to a request that changes
something has no `Retry-After` and the reason `partly_done` when it had already saved a part of
its changes. Whoever sent it looks at the result before sending it again.

1. For a lock, find who holds it while it lasts:
   `dc exec -T postgres psql -U postgres -d <DB_DATABASE> -c "SELECT pid, pg_blocking_pids(pid), state, left(query, 80) FROM pg_stat_activity WHERE cardinality(pg_blocking_pids(pid)) > 0"`.
   A long import or a console command is the usual holder; let it finish.
2. For a slow query, note the request and the time from the log line and report both.
   Repeating the request loads the database again for as long.
3. `unsupported startup parameter in options: statement_timeout` in the web log, or `no such
   database` with the database name and `_worker` in a worker's log, means that the
   application is newer than the connection pooler. Every connection of that container fails
   until both run the same release: finish the update, or start the deployment again with the
   images of one release.

### OAuth token issues

First distinguish a login rejection, an expired token, a DPoP proof rejection and
a dependency outage. Preserve the HTTP status and error from the client, and the
server timestamp. A Redis outage can produce a retryable `503` during an otherwise
valid request.

1. Run `app:config:validate` and inspect its key-file and `APP_SECRET` results.
   Privately confirm that the intended environment and OAuth keys are loaded by
   every participating process. Do not print `APP_SECRET`, encryption keys or
   private key contents.
2. Confirm that clients use the expected HTTPS origin and correct time. A bound
   access token needs the matching DPoP key and a fresh proof for the request; a
   token-only curl command does not reproduce an authenticated application request.
3. If the problem began after a configuration change, compare the effective
   settings and key files with the preserved deployment record. An application
   secret, OAuth signing keys and the OAuth encryption key serve different roles.
4. Follow [Security](../maintenance/security.md) for the particular secret involved. OAuth key
   rotation is an offline coordinated procedure, not a routine diagnostic step.
   Verify login, token refresh and a protected request with a supported client
   after the repair. If exposure is suspected, use
   [Breach Recovery](../maintenance/incident-response.md#breach-recovery).

### Media not appearing after scan

Discovery and ingestion are separate. A scan can find files and queue ingestion
without immediately creating catalog entries. Current catalog ingestion supports
music, movie and TV libraries; selecting another media type does not establish an
implemented ingestion path. See [Library Management](../media/library-management.md).

1. Confirm the library's configured path and media type. Inspect that path inside
   `web`, and confirm the admitted worker has the matching mount and read access.
   Both containers see a host directory only when it is one of the installation's
   [media folders](../getting-started/storage-and-data.md#media-folders), at `/media/<name>`.
2. Inspect the scan result and logs. Distinguish a scan that has only been
   submitted from one that has finished discovering files. If paths or filters
   explain zero discovered files, correct those before submitting another scan.
3. For files queued for ingestion, follow the worker observations in
   [Background Work](../workers/background-work.md#observe-background-work). Check the outbox
   relay as well as the consumer. Read the `messenger` component in a fresh
   `/health` response: the top-level status can be healthy while workers are
   stopped, and saved readiness flags can outlive them. `/ready` checks only
   PostgreSQL and Redis; a fresh consumer heartbeat does not prove that the outbox
   relay has delivered a message.
4. Inspect current and failed jobs:

   ```bash
   dc exec -T web php bin/console app:monitor:status
   dc exec -T web php bin/console app:monitor:jobs --status=failed --limit=20
   dc exec -T web php bin/console app:monitor:transport
   dc exec -T web php bin/console app:failed-message:list
   ```

   Match the operation and timestamps. Redis stream length and consumer
   registration are not proof of live consumption, and an empty Redis stream does
   not rule out undelivered outbox work. Inspect worker logs and job details before
   retrying. If termination of a worker is uncertain, follow the explicit recovery
   rules in Background Work before starting any replacement.
5. Once ingestion completes, check the catalog item. Covers, artist information
   and other enrichment may follow through separate provider work. Diagnose missing
   enrichment after confirming the item exists; provider-key configuration and
   outbound access are separate from local file discovery.

If a rescan is needed after correcting the source or configuration, use the
[scan procedure](../media/library-management.md#scanning), then observe it through
ingestion. Repeated scan submissions are not a substitute for restoring a stopped
relay or consumer.

## Getting Help

Collect the failed operation, timestamps, affected component, service state and
relevant job IDs. Include the diagnostic rows and a bounded log excerpt after
redacting credentials, tokens, private paths and personal data. Record whether the
failure affects web requests, background work or both, and what changed before it
started.

Report the issue through the tracker for the repository used by your installation.
Include reproduction steps and expected behavior. Use your project's private
reporting channel for exposed credentials or a suspected security vulnerability.

## See Also

- [Monitoring](README.md) — component signals, endpoints and job handling
- [Background Work](../workers/background-work.md) — worker ownership, observation and recovery
- [Storage and Data](../getting-started/storage-and-data.md) — mounts and data ownership
- [Backup and Recovery](../maintenance/backup-and-recovery.md) — preserve and restore state
- [Security](../maintenance/security.md) — secret rotation and incident recovery
- [app:health:check](../commands/app-health-check.md) — health-check result rules
- [app:config:validate](../commands/app-config-validate.md) — configuration checks
