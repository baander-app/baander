---
title: A pdo_pgsql connect under Swoole 6.2.4 ignores connect_timeout; libpq's tcp_user_timeout bounds it
date: 2026-12-16
last_updated: 2027-01-02
category: runtime-errors
module: Shared Doctrine connection setup (BaanderDriverMiddleware) and the web-runtime drill
problem_type: runtime_error
component: database
related_components: [observability, testing_framework]
symptoms:
  - "The web-runtime drill fails with: The health monitor did not report PostgreSQL unhealthy while it was stopped."
  - "Worker 0 waits in poll() with no timeout on a TCP socket to port 5432 that stays in SYN_SENT"
  - "A pdo_pgsql connect given PDO::ATTR_TIMEOUT 5 takes 71 seconds to fail against an address that does not answer"
root_cause: wrong_api
resolution_type: code_fix
severity: medium
framework_version: swoole 6.2.4 (fixed in 6.2.8), doctrine/dbal 4.6.0
tags: [postgresql, pdo-pgsql, libpq, swoole, connect-timeout, tcp-user-timeout, health-monitor, runtime-drill, docker-dns, flaky-test]
---

# A pdo_pgsql connect under Swoole 6.2.4 ignores connect_timeout; libpq's tcp_user_timeout bounds it

Swoole 6.2.8, which the images load since January 2027, ends a connect at the time limit
that pdo_pgsql sets. The bound of this page stays, for the reasons under
"Since Swoole 6.2.8". The other sections describe 6.2.4.

## Problem

CI run 49852262924's web-runtime drill stopped PostgreSQL and waited for the health
monitor to report it. The report did not arrive in time. That run predates the
drill's worker diagnostics, so the cause comes from a forced local reproduction for
e32931ec7: worker 0, which runs the monitor, was held in a pdo_pgsql connect to the
stopped container's address.

Every Baander process loads the swoole extension, 6.2.4 at that time. With it
loaded, a pdo_pgsql connect does not end at libpq's `connect_timeout`, nor at
`PDO::ATTR_TIMEOUT`, which pdo_pgsql hands to libpq as `connect_timeout`. A connect
to an address where nothing answers, such as a just-stopped container's, waits out
the kernel's SYN retransmissions, about 135 seconds. In a web worker the whole worker
waits with it, because its PostgreSQL I/O does not yield.

## Symptoms

- The drill's PostgreSQL outage step fails with "The health monitor did not report
  PostgreSQL unhealthy while it was stopped."
- In the forced reproduction, the diagnostics the drill prints since e32931ec7
  showed worker 0 in wait channel `poll_schedule_timeout`, in system call 7 (`poll`)
  on one descriptor with timeout `0xffffffffffffffff`, which is no timeout, and a
  TCP socket to port 5432 in SYN_SENT whose retransmission count kept rising. The
  ARP entry for the address stayed complete.
- A connect given `PDO::ATTR_TIMEOUT => 5` fails after 71 seconds.

## What Didn't Work

These were measured for e32931ec7 on 2026-12-16 in the CI image: one pdo_pgsql
connect to the address of a PostgreSQL container that had just stopped.

| Setting | swoole | The connect failed after |
|---|---|---|
| none (pdo_pgsql appends `connect_timeout=30`) | loaded | 135.0 s |
| `PDO::ATTR_TIMEOUT => 5` | loaded | 71.0 s |
| `connect_timeout=5` in the DSN | loaded | 14.3 s |
| `tcp_user_timeout=5000` in the DSN | loaded | 5.03 s |
| `PDO::ATTR_TIMEOUT => 5` | not loaded (`php -n -d extension=pdo_pgsql.so`) | 5.005 s, "timeout expired" |
| `connect_timeout=5` in the DSN | not loaded | 30.03 s |

- **`PDO::ATTR_TIMEOUT`.** It works only without swoole. With swoole it cut 135 s to
  71 s, not to 5 s.
- **`connect_timeout` in the DSN.** With swoole the connect failed after 14.3 s, not
  5 s. Without swoole the setting loses outright: pdo_pgsql appends its own
  `connect_timeout`, `ATTR_TIMEOUT` or 30, after the DSN, the later value wins, and
  the connect ran 30 s.
- Neither 71 s nor 14.3 s has been explained. A timeout that works under `php -n`
  may not work in a Baander process, so measure with swoole loaded.

## Solution

`BaanderDriverMiddleware`
(`src/Shared/Infrastructure/Doctrine/Platform/BaanderDriverMiddleware.php`) gives
every pdo_pgsql connection that names a host libpq's `tcp_user_timeout` of
`TCP_USER_TIMEOUT_MILLISECONDS`, 10 000 ms, the owner's choice of 2026-12-16.
DoctrineBundle's connection and `DedicatedConnectionFactory`'s both pass through the
middleware. Since 2026-12-24 the same method also appends `keepalives_idle` and
`keepalives_interval`, for the reason under "An open connection".

The option rides on the host. DBAL 4.6 builds the DSN in
`Doctrine\DBAL\Driver\PDO\PgSQL\Driver::constructPdoDsn` from the parameters it
knows, `host` first and unescaped, so a libpq keyword DBAL has no parameter for can
only be appended to a value it does write:

```php
$params['host'] = $host . ';tcp_user_timeout=' . BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS;
```

`withConnectionBounds()` leaves a connection without a host alone. pdo_pgsql turns the
DSN's `;` into spaces and libpq skips blanks after `=`, so an empty `host=` would
take `tcp_user_timeout=10000` as the host's value.

## Why This Works

`tcp_user_timeout` sets the socket's `TCP_USER_TIMEOUT`: the kernel ends a
connection whose sent data, the opening SYN included, has gone unacknowledged that
long. The kernel enforces it whatever loop waits on the socket. Measured for
e32931ec7: a connect to a loopback listener that never answers failed after 10.009 s
with the 10 000 ms bound and after 133.6 s without it.

Why neither the libpq nor the PDO timeout holds comes from reading swoole-src v6.2.4,
not from a trace. `php_swoole_pgsql_minit` in `ext-src/swoole_pgsql.cc` registers
Swoole's own pdo pgsql driver in place of PHP's, and `ext-src/php_swoole_pgsql.h`
defines `PQconnectdb` as `swoole_pgsql_connectdb`, which drives `PQconnectStart` and
`PQconnectPoll` itself. libpq applies `connect_timeout` only in `PQconnectdb`'s own
wait; its documentation says `PQconnectPoll` ignores the parameter. The reading does
not explain everything observed: the blocking branch of `swoole_pgsql_socket_poll`
polls in 100 ms steps, while the held worker sat in a `poll()` with no timeout.
Which call waits has not been traced.

### Since Swoole 6.2.8

Measured on 2027-01-02 in the CI image with each version: one connect to a loopback
listener whose accept queue is full, so that the kernel drops the SYN.

| Setting | Swoole 6.2.4 | Swoole 6.2.8 | without swoole |
|---|---|---|---|
| none (pdo_pgsql appends `connect_timeout=30`) | 135.5 s | 30.1 s | 30.0 s |
| `PDO::ATTR_TIMEOUT => 5` | 135.5 s | 5.0 s | 5.0 s |
| `connect_timeout=5` in the DSN | 135.4 s | 30.0 s | 30.0 s |
| `PDO::ATTR_TIMEOUT => 5`, two hosts in the DSN | 135.5 s | 10.0 s | not measured |
| `tcp_user_timeout=10000` in the DSN | 10.0 s | 10.0 s | not measured |

6.2.8 waits for the connection in `swoole_pgsql_wait_connect`, which reads
`connect_timeout` from the connection and multiplies it by the number of hosts. The value in
the DSN still loses against the one that pdo_pgsql appends.

With `SWOOLE_HOOK_PDO_PGSQL` in a coroutine, 6.2.8 gives the same times. 6.2.4 failed after
0.1 s, whatever the setting, with "could not send SSL negotiation packet: Resource
temporarily unavailable". The cause was not traced.

`tcp_user_timeout` stays. It ends a connect after 10 seconds and not after 30, and it is the
only one of these settings that acts on an open connection.

### An open connection

The same bound acts on an open connection. In a measurement for e32931ec7, a
connection was opened, the PostgreSQL container was taken off its network with
`docker network disconnect`, and `SELECT 1` was sent. With the bound it failed after
10.4 s with "could not receive data from server: Connection timed out"; without the
bound it was still waiting at 60 s. A slow query is not affected, because the server
host acknowledges the query's bytes before it runs the query.

The bound times unacknowledged data only, so it does nothing for a client that waits
for the result of a query the host acknowledged before it vanished. `SELECT
pg_sleep(300)` over a direct connection was still waiting 96 s after the network cut.
With `keepalives_idle=10` and `keepalives_interval=5` it failed after 15.3 s: the
unanswered probe is what `TCP_USER_TIMEOUT` then times. Without them the kernel sends
its first probe after two hours.

### Behind PgBouncer

PgBouncer answers the connect itself, so a client's own settings say nothing about the
wait for PostgreSQL behind it. Measured on 2026-12-24 with PgBouncer 1.26.1 in a
preview, before and after the settings below in `docker/postgres/pooler/pgbouncer.ini`:

| Outage | Query | PgBouncer's defaults | Now |
|---|---|---|---|
| Database host off the network | `SELECT 1`, sent into it | over 157 s, ended by reconnecting the network | 10.4 s |
| Database host off the network | `pg_sleep(300)`, already running | still waiting at 56 s | 15.2 s |
| PostgreSQL stopped | `SELECT 1`, queued before the first failed login | 120.3 s | not measured; the wait is limited to 10 s |
| PostgreSQL restarted, about 1 s | `SELECT 1` in a loop | up to 15.1 s of waiting or errors, in two of four runs | at most 1.1 s in three runs |
| PostgreSQL paused | `SELECT 1`, sent into it | 498.7 s, ended by resuming it | ended by `baander-pooler-watch`, below |

`query_wait_timeout` (default 120 s) limits the wait for a server connection.
`server_login_retry` (default 15 s) is how long PgBouncer refuses new clients after a
failed login, which made a one-second restart a 15-second outage.
`tcp_user_timeout`, `tcp_keepidle` and `tcp_keepintvl`, off or the kernel's by default,
end a query that was already sent. The effect on a web server whose database host
vanished: `/live`, asked over a new connection each time, went unanswered 32 times out
of 55 until the host returned 70 s later, and 5 times out of 288, all in the first
11 s, with the settings. The live-update projector queries every 250 ms in worker 0,
so bounding only the health check would not have freed that worker.

### A frozen PostgreSQL

No socket option helps against a paused PostgreSQL: its host's kernel completes the TCP
handshake and acknowledges data, so nothing is unacknowledged. PgBouncer does not fail
new queries at once either. Its `check_fast_fail()` refuses a client after a failed
login only when the pool holds no other server connection, and the session that hangs
counts as one. Measured on 2026-12-25 with PgBouncer 1.26.2 and a container paused for a
minute: the query sent over the idle server connection waited 62 seconds, and each of six
later ones waited the 10 seconds of `query_wait_timeout`.

`docker/postgres/pooler/baander-pooler-watch` runs beside PgBouncer and opens a connection
to PostgreSQL every 5 seconds with `pg_isready`. After three attempts of 5 seconds without
an answer it sends `DISABLE` and `KILL` for both aliases, and `KILL`, `RESUME` and
`ENABLE` once PostgreSQL answers. Three things about these commands decide its form:

- After `KILL` and `RESUME` alone, each new client still waited 10 seconds: the pool is
  new, and its first client waits for a server's greeting before PgBouncer looks at the
  last login. `DISABLE` makes PgBouncer refuse clients at once.
- `KILL` without a name stops every alias, but `RESUME` without a name then answers
  `pooler is not paused`, so the script names each alias. A `RESUME` that got lost
  leaves an enabled alias whose clients wait 10 seconds each, while `pg_isready` calls it
  healthy; the second `KILL` makes the whole recovery repeatable until it succeeds.
- PgBouncer admits its own system user as `pgbouncer` over its Unix socket without a
  password, so the script holds no credential.

A preview's PostgreSQL was paused for 60 seconds, with two clients asking for a signed-in
read twice a second and one for `/live`:

| | Without the watch | With it |
|---|---|---|
| Reads sent when the pause began | answered after 59.6 s | failed after at most 10.2 s |
| Reads from 20 s into the pause | none was sent; both clients still waited | 160, each failed within 0.05 s |
| `/live` from 20 s into the pause | up to 10.3 s | at most 0.03 s |
| First good read after the resume | 0.5 s | 0.2 s |

### The drill's hold

The hold needs worker 0 to start a connect after the PostgreSQL container's network
is gone, while Docker's DNS still returns the stopped container's address and the
ARP entry for it is complete. On the host where e32931ec7 was measured, Docker's DNS
dropped the name 0.5 to 1.3 s after the stop. `docker stop` shuts PostgreSQL down
before its network goes, and the monitor usually sees the shutdown errors first. The
hold never occurred in 24 local runs without the reproduction patch, 12 before the
bound and 12 after; the CI failure is attributed to it.

To reproduce it, patch a throwaway copy of
`packages/baander-dev-qualification/src/Fixtures/Web/RuntimeWorkflow.php`:

1. Pin the name: add `'--add-host', 'postgres:' . $this->containerAddress($this->id . '-postgres')`
   to the app container's arguments.
2. In `postgresOutage()`, replace `docker stop` with `docker kill`, so PostgreSQL
   sends no shutdown errors. About 2.5 s after the kill returns, drop the pin as root
   in the app container: `grep -v '[[:space:]]postgres$' /etc/hosts > /tmp/hosts; cat /tmp/hosts > /etc/hosts`.

With the name pinned for the whole run and no bound, the drill failed in 92.7 s,
with worker 0 in `poll()` with no timeout on a SYN_SENT socket. With the bound and
both steps, three runs reported 10.9 to 11.2 s after the stop: one connect held to
the bound, then fast failures, inside the drill's 18-second wait.

## Prevention

- `tests/Integration/PostgresConnectBoundTest.php` connects to a loopback listener
  whose accept queue is full (backlog 0 and one filler connection), so the kernel
  drops every further SYN, as at a stopped container's address. Through a connection
  built from the application connection's parameters and configuration, and through
  `DedicatedConnectionFactory`, with swoole loaded, the connect must fail no sooner
  than 0.1 s before the bound and within 2 s after it. It also reads an open
  connection's keepalive timer from `/proc/self/net/tcp`.
- `PresetDeploymentTest::testThePoolerBoundsItsServerConnectionsAsTheApplicationBoundsItsOwn`
  keeps PgBouncer's settings equal to the middleware's.
- `php scripts/test.php run pooler-outage` restarts, freezes and disconnects a PostgreSQL
  behind the pooler and checks how long each query waits. It fails on an image without
  `baander-pooler-watch`.
- `WebRuntimeWorkflowTest::testThePostgresqlReportWaitCoversOneBoundedConnectTwoMonitorIntervalsAndAMargin`
  ties the drill's 18-second wait, `RuntimeWorkflow::POSTGRES_REPORT_WAIT_SECONDS`,
  to the bound: one bounded connect, two monitor intervals and a 4-second margin.
- Do not reach for `connect_timeout` or `PDO::ATTR_TIMEOUT` to bound a PostgreSQL
  wait in a Baander process: neither acts on an open connection, and one in the DSN has no
  effect.
- A connection that bypasses `BaanderDriverMiddleware` gets no bound, such as the raw
  `PDO` that `packages/baander-dev-ci/src/Backend/StackIsolation.php` opens.

## Related

- [Health checks run in a Messenger consumer cannot see outages that stop it](../architecture-patterns/health-checks-run-in-a-messenger-consumer-cannot-see-outages-that-stop-it.md):
  the health monitor in worker 0, and why its checks hold the worker while they wait.
- `docs-book/part-2-developer-guide/testing/runtime-drills.md` describes the drill's
  18-second wait and the diagnostics it prints.
- `docs-book/part-1-operator-guide/operations/health-and-metrics.md` states the bound
  for operators.
