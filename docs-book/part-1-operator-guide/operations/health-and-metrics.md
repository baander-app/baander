# Health Checks, Metrics, and Logs

Inspect component readiness, Swoole worker memory and connection pools, Prometheus metrics, rate-limiter namespaces, configuration validity, and service logs across the web stack and worker pair.

## Health Checks

Baander exposes three HTTP endpoints for health probing. None of these require authentication, so they answer each component's status and nothing else.

| Endpoint | Purpose | Healthy status | Unhealthy status |
|----------|---------|---------------|-----------------|
| `GET /health` | Component results (PostgreSQL, Redis, consumer, worker profile, Swoole, memory); worker, worker profile and memory do not decide HTTP status | `200` with `"status": "healthy"` | `503` with `"status": "unhealthy"` |
| `GET /ready` | Dependency readiness (PostgreSQL, Redis); not ready while the web server drains | `200` with `"status": "ready"` | `503` with `"status": "not_ready"` |
| `GET /live` | Process liveness (Swoole worker alive) | `200` with `"status": "alive"` and `"draining": false` | N/A (always 200 if responding; `"draining": true` while the web server drains) |

Each entry of a probe's `checks` list holds only `component` and `status`, and `/ready` and `/live` add a top-level `draining` flag. Latency, figures such as Redis's key count or a worker's memory, the deployment profile fingerprints and a failed check's error stay out of these answers; at the [log level](#log-level) `warning` the web server logs a failed check's error with the component's name. Administrators read the full report with [`app:health:check`](../commands/app-health-check.md) or its admin API counterpart `GET /api/debug/health`, which the **Run Health Check** action on the admin dashboard calls. Configuration validation and health alerts keep the detail too.

`/health` lists the background worker, its deployment profile and memory, but none of them decides the response code: a worker outage, a worker started with a different deployment profile from web, or a web server worker near its memory limit does not turn `/health` into `503`, and `/ready` checks none of them. The web server [alerts administrators](../administration/notifications.md#health-alerts) about all three instead.

While the web server [drains before it stops](../maintenance/web-server-restarts.md#stopping-and-restarting-the-web-server), `/ready` answers `503` with `"draining": true` without checking any dependency. Its `checks` list holds a single unhealthy `server` entry. The server accepts no new connections once the drain starts, so only a client that holds a kept-alive connection from before the stop sees this answer, and the answer carries `Connection: close`. `/live` still answers `200` during the drain, so liveness probes do not restart the container, and its body says `"draining": true`. The web player reads that answer as "server not back yet".

These endpoints are meant for orchestrator probes, and the Docker health check uses `/ready`: curl asks the running web server over loopback, so the check starts no PHP process. The web image's `Dockerfile` defines it as below, and the deployment's web service, which sets no health check of its own, uses that definition. The development stack's `docker-compose.yml` defines the same probe for its `app` service with a 15-second start period:

```dockerfile
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD ["curl", "--fail", "--silent", "--show-error", "--noproxy", "*", "--max-time", "4", "http://127.0.0.1:9501/ready"]
```

`/ready` answers `200` when PostgreSQL and Redis answer, the same components that decide the exit code of [`app:health:check`](../commands/app-health-check.md), so the probe passes only while web serves and both dependencies are up. It fails before web listens, and it fails when web stops answering although PostgreSQL and Redis are up; after the start period, three failed probes in a row mark the container unhealthy. `127.0.0.1` reaches web whether it listens on all IPv4 addresses or, on a dual-stack edge network, on `::`. `--noproxy '*'` keeps a proxy set in the container's environment out of the request, and `--max-time 4` ends a probe before Docker's 5-second timeout.

A failed probe within the start period does not count. Docker Engine 25 and later probe every 5 seconds within it, their default start interval, so the container turns healthy within about 5 seconds of web's first `200`; an older engine probes every 30 seconds throughout. At the [log level](#log-level) `info` each probe adds a line to web's access log.

Because the check starts no PHP process, a fault that only a newly booting process meets, such as a refused production secret or a compiled container from another image, does not turn a running web container unhealthy; web itself refuses to start with either fault. Run `app:health:check` by hand to see each component's latency and error.

### CLI health check

You can also run the health check from the command line inside the container. It prints a table with per-component status, latency and details:

```bash
dc exec -T web php bin/console app:health:check
```

This runs the same checks as `/health` and `GET /api/debug/health` and exits with code 1 if a component other
than the background worker, its deployment profile or memory is unhealthy; otherwise
it exits with code 0.
A `not_available` row does not fail the command. Outside a web worker, Swoole can
therefore read `N/A` even when the command succeeds. The memory row measures the
CLI process, not the web server's workers. FFmpeg, provider access and successful
media processing are not checked. See the
[full command reference](../commands/app-health-check.md).

### What is checked

The health check verifies six components:

| Component | What it checks |
|-----------|---------------|
| PostgreSQL | Connection to the database via `SELECT 1` |
| Redis | `PING` command and database size |
| Messenger (background worker) | The age of the heartbeat each background consumer writes to Redis. Unhealthy when any consumer has gone 45 seconds without a renewal while idle or 90 seconds while handling a message, and when the heartbeats disappear. A heartbeat that says the consumer stopped reads not available for 45 seconds and unhealthy after that; the 45 seconds give a restarted consumer time to report in. Not available until a heartbeat has been seen, and while Redis is unreachable. |
| Worker profile | Whether web runs with the deployment profile the active worker boot recorded when it started. Unhealthy when the two differ; not available when no worker boot is active or the boot recorded no profile. |
| Swoole | Swoole VM statistics when running inside a Swoole worker; not available outside one or without the extension |
| Memory | The real memory use of each HTTP worker of the web server against PHP's `memory_limit`, which the production image sets to [512M](../configuration/deployment-profiles.md#php-memory-limit). Each worker reports every 5 seconds, and the check reads the worker using the most. Unhealthy at 90 percent of the limit, about 461 MiB at 512M; not available when the limit is `-1`. |

The admitted worker deployment writes consumer heartbeats to Redis, where the
web container reads them. An idle consumer renews about every 10 seconds; while
handling a job, it renews every 30 seconds through the keepalive alarm. A handler that
spends more than 90 seconds in one database query or library call cannot renew, and its
consumer reads unhealthy until the call returns.

Each worker slot, such as `consumer-0` or `scheduled-consumer`, has a heartbeat of its
own, and the worst one decides the check. In the health details, `consumer` names that
consumer, `phase` and `heartbeatAgeSeconds` are its own, `reason` says how long an
unhealthy one has been silent, and `consumers` lists them all. The web server's warning
about the outage, which production logs [at `warning`](#log-level), carries the same reason. `lastDeliveryQueueAgeSeconds` and
`lastDeliveryAt` describe the last message any consumer dequeued, not the oldest message
still waiting. A consumer that has not reported since the worker started is missing from
the list; the controller's `readiness` action, below, checks that each one runs.

These health checks cover the Redis consumer, but do not check the outbox
relay. A fresh heartbeat can coexist with undelivered outbox work. Use the host
controller's separate `readiness` action and inspect progress and logs as described
in [Observe background work](../workers/background-work.md#observe-background-work).
Controller `status` returns `readiness: "not_checked"`; it is an ownership and state
observation, not a readiness test. See [app:outbox:consume](../commands/app-outbox-consume.md) for relay behavior
and [Worker deployment](../workers/worker-deployment.md) for ownership,
drain and explicit recovery procedures. Restarting web leaves background work
with the worker deployment.

The web server runs these checks every 60 seconds and alerts administrators once per outage; see [Health alerts](../administration/notifications.md#health-alerts). A planned stop or restart of the web server sends no alert: once the server drains, its checks stop. An outage of a checked component while the server is not draining still alerts.

A web worker serves nothing else while it waits on PostgreSQL, and while the
worker that runs these checks waits, the checks wait too. A connect to an address
where nothing answers, such as a stopped database host's, would wait out the
kernel's connection retries, about two minutes: with the Swoole extension loaded,
`connect_timeout` does not end it. Every database connection sets libpq's
`tcp_user_timeout` to 10 seconds, so such a connect fails after 10 seconds. The
same bound closes an established connection once the database host has left its
sent data unacknowledged for 10 seconds. That catches a host that stopped
answering, not a slow query: the host acknowledges a query's bytes before it runs
the query. While a query runs, nothing is unacknowledged, so an idle connection
also probes its peer after 10 seconds and again 5 seconds later; a database host
that vanishes during a query ends it after 15 seconds.

In a deployment the web server connects to the pooler, which keeps answering while
PostgreSQL is down. The pooler sets the same bounds on its own connections to
PostgreSQL. A query that finds no server connection waits at most 10 seconds, and
once a login to PostgreSQL has failed, new queries fail at once until one succeeds.
The pooler tries a login every second, so queries work again about a second after
PostgreSQL does. In a test that took the database host off the network, `/live` went
unanswered for about 11 seconds, then answered again while the outage went on.

The timers behind live updates, watch parties and playback commands query PostgreSQL
at least once a second. During an outage each logs its first failure with the
exception, then one error a minute, and, at the [log level](#log-level) `notice`, a record
when it works again; the `failures` field counts the failed runs.

A frozen PostgreSQL, such as a paused container, needs a bound of its own, because
the host's kernel still accepts connections and acknowledges data. Beside PgBouncer
the pooler runs `baander-pooler-watch`, which opens a connection to PostgreSQL every
5 seconds and waits up to 5 seconds for its first answer. After three attempts
without an answer, 15 to 20 seconds into the freeze, it closes every session through
the pooler, and new ones are refused at once until PostgreSQL answers again. Sessions
survive a shorter freeze, though a query that needs a new server connection still
fails after 10 seconds, or 1 second on the control alias. The pooler's log names both
moments:

```text
baander-pooler-watch: PostgreSQL did not answer for 15 s; ended its sessions and refusing new ones.
baander-pooler-watch: PostgreSQL answers again; accepting sessions.
```

A pause of PostgreSQL longer than 15 seconds, for a volume snapshot for example,
therefore ends the queries in progress. The watch sees a server that answers no
connection at all, not one query that hangs, on a lock or a stalled disk for example.
It does not cover connections that bypass the pooler.

While Redis is unreachable, requests that require rate-limit or DPoP state answer
`503` instead of treating the failure as an empty bucket or an invalid credential.
Rate-limit failures carry `Retry-After: 1`; DPoP store failures carry
`Retry-After: 5`. Both carry `Cache-Control: no-store`. The first check that rejects
the request determines its response. Each Redis connection has one-second connect
and read timeouts. A request can make several Redis calls, so those timeouts do
not promise a one-second response for the whole request.

Clients keep their sessions and retry after the delay. Logout and token revocation
retain a narrow availability exception: they can continue when the replay store or
generic API budget is unavailable, but still require the other authentication and
proof checks. A confirmed exhausted budget still applies. See
[Sessions, logout and a Redis outage](../../part-2-developer-guide/development/session-and-access-behavior.md#sessions-logout-and-a-redis-outage).

The Redis health check alerts once for the outage. The alert is delivered at once
because it is a row in PostgreSQL; the background worker check reads not available
meanwhile. At the [log level](#log-level) `warning` the server logs the store failure, not every `503` it answers.


## Server Stats

The server stats endpoint returns a snapshot of every HTTP worker of the web server. Requires `ROLE_ADMIN`. The [`app:server:stats`](../commands/app-server-stats.md) command prints the same data from the web container with `--json`; its default output shows each worker's memory and coroutines, the Redis figures and the database's deadlocks.

```bash
dc exec -T web php bin/console app:server:stats
```

The `data` object holds:

| Field | Contents |
|-------|----------|
| `workers` | One entry per worker that answered, each with `worker_id` and the groups below |
| `workers[].memory` | Current usage, peak, real usage, real peak (all in MB) |
| `workers[].process` | PID, UID, GID, user, uptime |
| `workers[].requests` | Requests the worker has received since it started (`received`): HTTP requests and control-socket reads |
| `workers[].swoole` | Swoole VM status, or `null` |
| `workers[].coroutines` | Running coroutines and the peak count |
| `workers[].pools` | Swoole connection pool stats (active, free, limit per connection) |
| `workers[].live_updates` | Live-update projection and delivery diagnostics; see [Live views stop updating](troubleshooting.md#live-views-stop-updating) |
| `missing_workers` | IDs of workers that did not answer in time |
| `worker_errors` | Workers whose figures could not be read, with the error |
| `redis` | Connected status, ping result, DB size, client count, memory usage; read once for the server |
| `database` | What PostgreSQL has counted for Baander's database: `deadlocks`, `transactions` (commits and rollbacks) and `stats_reset`, the time the counters were last reset; read once for the server. When this read fails, `connected` is `false` and `error` says why. The endpoint checks the sign-in against the same database, so during an outage read it with the command |

Use this for lightweight debugging of memory leaks, connection exhaustion, or hangs without setting up external monitoring.

A deadlock is two transactions that each wait for a lock the other holds. PostgreSQL ends one of them with an error so that the other can finish.

The counts survive a normal restart of PostgreSQL. After a crash they start again from zero, and `stats_reset` is `null`, as it is in a database whose counters were never reset.

## Prometheus Metrics

The web server exposes a Prometheus-compatible metrics endpoint at `GET /metrics` on its own port, `9501`. No authentication is required, so the shipped gateways keep it off the public listener: the production nginx (`docker/prod/nginx.conf`) and the preset gateway answer `/metrics` with `404`. Read it from a container on the application network:

```bash
dc exec -T web curl --fail --show-error --silent http://127.0.0.1:9501/metrics
```

The endpoint returns metrics in Prometheus text exposition format (`text/plain; version=0.0.4`). Available metrics:

| Metric | Type | Description |
|--------|------|-------------|
| `swoole_up` | gauge | Whether the Swoole worker is running (1 = up) |
| `swoole_coroutine_num` | gauge | Coroutines alive in the worker that answered |
| `swoole_request_count` | counter | Requests the server has received since it started |
| `swoole_connection_num` | gauge | Connections open to the server |
| `swoole_worker_num` | gauge | Number of HTTP worker processes |
| `swoole_pool_active{connection="N"}` | gauge | Active connections in pool N |
| `swoole_pool_free{connection="N"}` | gauge | Free connections in pool N |
| `swoole_pool_limit{connection="N"}` | gauge | Connection limit for pool N |

### Prometheus scrape configuration

Use a scrape target reachable from the Prometheus server. The example below assumes
that Prometheus shares the deployment's private network, `baander-private`, and
resolves its `web` service.
The web port is not a public metrics listener to expose separately:

```yaml
scrape_configs:
  - job_name: 'baander'
    scrape_interval: 15s
    static_configs:
      - targets: ['web:9501']
    metrics_path: '/metrics'
```

The coroutine and pool figures describe the worker that answers the scrape; the
request, connection and worker counts cover the whole web server. These web
metrics do not measure outbox delivery or establish consumer readiness. Restrict
network access to diagnostics as described in [Security](../maintenance/security.md#network-security).
Grafana dashboard setup is out of scope for this guide.

## Rate Limiter Monitor

Inspect and manage configured rate limiters. Listing them requires `ROLE_ADMIN`;
clearing them requires `ROLE_SUPER_ADMIN`, and every clear leaves a [record](../administration/user-management.md#administrator-actions) of who made it.

### List all rate limiters

```bash
dc exec -T web php bin/console app:rate-limiter:list
```

This lists every limiter configured under `framework.rate_limiter` in
`config/packages/framework.yaml`, with its effective policy, limit, interval,
description and Redis storage namespace. The API field for the namespace is
`storageNamespace`.

### Clear rate limiter state

After diagnosing a rate-limit incident, clear one limiter only if resetting every
subject's budget for that limiter is the intended action:

```bash
dc exec -T web php bin/console app:rate-limiter:clear auth_login_ip
```

Each limiter has its own Redis namespace. A clear advances its generation and
resets every subject's budget without scanning keys. Old subject states expire or
are replaced on the next read; an old writer must retry against the new generation.
Other limiters keep their state. An unknown name returns `404` through the API
and fails the console command.

To clear every limiter, call `DELETE /api/monitor/rate-limiters/clear?confirm=true`
as a super admin, or use the **Clear All** button that the admin Rate Limits tab shows
to super admins. Clear-all tries each
namespace sequentially and reports failures; successful clears remain in effect.
An unavailable or unacknowledged clear reports failure instead of claiming that
clients were unblocked. A successful generation change does not repair every kind
of corrupt subject record; see the
[clear command's recovery limits](../commands/app-rate-limiter-clear.md#details).

The CLI calls the same application service. Clearing all limiters resets every
subject's budgets across them; use it only when that is the intended scope:

```bash
dc exec -T web php bin/console app:rate-limiter:clear --all
```

### Rate-limit storage outages

All 27 configured limiters use atomic Redis state while retaining their configured
budgets and fixed-window, sliding-window or token-bucket policies. A protected request whose limiter state
cannot be established receives a generic `503`, `Retry-After: 1` and
`Cache-Control: no-store`; it does not receive a fresh budget from a cache miss.
Ordinary exhaustion keeps the limiter's existing response and retry delay.

The generic API limiter alone permits logout and token revocation to continue
when its store is unavailable. It still enforces confirmed exhaustion, and the
remaining authentication and DPoP checks still run. Media exemptions and the
development bypass are unchanged. The list command reads configuration only;
a successful listing does not prove that Redis accepts consumption or clear operations.

## Configuration Check

Validate your application configuration from the CLI or the API.

### CLI

```bash
dc exec -T web php bin/console app:config:validate
```

This runs all configuration checks and prints a table of results. See the [full command reference](../commands/app-config-validate.md).

### API

`GET /api/debug/config-check` is the admin API counterpart. Use the authenticated
admin interface or a DPoP-capable client.

The endpoint validates environment variables, key file existence, whether `APP_SECRET` is still the default placeholder, and framework config. It returns a summary with `errors`, `warnings`, and `passed` counts. The endpoint is rate-limited.

### What is checked

| Check | Severity when failing |
|-------|----------------------|
| Required env vars (`DATABASE_URL`, `REDIS_URL`, `APP_SECRET`, `APP_URL`, `APP_DOMAIN`) | Error |
| `REDIS_PASSWORD` is set | Error (prod only) |
| `DATABASE_URL` and `REDIS_URL` format | Error |
| `APP_URL` uses HTTPS | Error (prod only) |
| `APP_SECRET` is not the default placeholder | Error (prod only) |
| The configured access token signing mode's key: in `hmac` the secret file exists and holds 256 bits; in `rsa` both key files exist | Warning (dev) / Error (prod) |
| `OAUTH_ACCESS_TOKEN_SIGNING` is neither `hmac` nor `rsa` | Error |
| In `hmac` mode, RSA key files exist that the web server does not read | Warning; the check still passes |
| VAPID key pair consistency | Warning |
| External API key lengths | Warning |
| Optional `MAILER_DSN` or `MESSENGER_TRANSPORT_DSN` unset, or, in `rsa` mode, `OAUTH_PRIVATE_KEY_PATH` or `OAUTH_PUBLIC_KEY_PATH` unset | Warning |
| Self-registration is open while `MAILER_DSN` is a `null://` mailer, which discards the verification links new accounts need | Warning |

## Logs

Use Compose service names in the installed `dc` context; it selects the deployment's
Compose project by name. These commands read logs without restarting anything:

```bash
dc ps
dc logs --tail=100 web gateway postgres redis
dc logs --since=1h --tail=200 web
dc logs -f web gateway
```

Stop following with Ctrl+C. The deployment's PostgreSQL configuration enables no
logging collector, so `dc logs postgres` holds PostgreSQL's server log.

The gateway's access log belongs to `gateway`, not `web`; the gateway writes it to
the container's standard output, one JSON line per request:

```bash
dc logs --tail=100 gateway
```

The separate worker deployment has its own control and consumer containers. Use
its exact manifest and the inspection steps in
[Background Work](../workers/background-work.md#observe-background-work) to locate their logs;
web logs alone cannot explain an outbox relay failure. Docker logs carry the
application's errors. The same records are in `<environment>.log` in the log
directory that `BAANDER_LOG_DIR` names, a directory per rendered boot under
`/var/log/baander/web` in the web container; `error.log` beside it holds errors alone
at every log level. For Swoole failures, check the same directory:
`config/packages/swoole.yaml` selects `swoole_<environment>.log` there, which also
holds Swoole's warnings, such as a worker process that crashed.

### Log level

Production logs errors and anything more severe. To see more while you look into a
problem, set `BAANDER_LOG_LEVEL` in the configuration's `environment` and start the
deployment again, which gives the level to the web server and the workers:

| Level | Adds |
|-------|------|
| `warning` | Problems Bånder handled, such as a component that became unhealthy, a reached rate limit, a reused refresh token whose sign-in Bånder ended, a passkey that may be cloned, or a file whose tags it cannot read |
| `notice` | Who cleared a rate limiter, ended a party, removed a member from one or deleted a party room as an administrator |
| `info` | Who changed a member's setting, one line per web request, and several per background message. These were over 99.9 % of the log of a running instance |

The administrators' actions that the last two levels add are also in the database, whatever
the level: [Administrator actions](../administration/user-management.md#administrator-actions).

A console command shows its own warnings on the terminal at every level.

Before sharing logs or diagnostic output, redact tokens, credentials, private
paths and personal data. Preserve timestamps, job IDs and the relevant error chain.

