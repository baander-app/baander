---
title: Health checks run in a Messenger consumer cannot see outages that stop it
date: 2026-10-08
last_updated: 2026-12-16
category: architecture-patterns
module: Shared health alerting
problem_type: architecture_pattern
component: observability
severity: medium
applies_when:
  - Scheduling a health check, watchdog or liveness probe through the Scheduler or Messenger
  - Choosing which process should raise admin alerts for an outage
  - Adding a component check to HealthCheckService that alerting depends on
  - Adding I/O to the web server's health monitor in HTTP worker 0
tags: [health-check, admin-alerts, messenger, scheduler, worker, observability, swoole, coroutine-hooks]
---

# Health checks run in a Messenger consumer cannot see outages that stop it

## Context

`notifications.admin_alerts` gates alerts from `HealthAlertService`, but nothing called that service, so no health alert was ever sent. The fix, merged from branch `feat/general-settings-email-language`, seeds a scheduler job that runs `CheckHealthCommand` every five minutes (`migrations/Version20261007140000.php:14-15`). Its handler calls `HealthAlertService::checkAndAlert()`.

A scheduled job does not run in the web server. It runs in the worker's Messenger consumer, `messenger:consume async scheduler --memory-limit=256M` (`src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php:139`). The code review of that branch (run 20261008-121847-0bad858a, finding #4) traced what the check can see from there, and it is very little.

## Guidance

Do not rely on a check that runs inside a process to report the failures that stop that process, or the failures that stop its alert from being delivered. For each component, ask two questions before wiring a check into alerting:

1. Does an outage of this component stop the check from running? The occurrence that triggers the job arrives on the Redis `scheduler` transport (`config/packages/messenger.yaml:36-38`). A Redis outage therefore stops the trigger.
2. Does an outage of this component stop the alert from being delivered? `AdminAlertService` stores each alert as a `Notification` row (`src/Shared/Infrastructure/Event/AdminAlertService.php:48`). A PostgreSQL outage therefore stops delivery.

Also check what each component check measures in the process that runs it:

- `checkMemory()` always returns `HealthStatus::Healthy` (`src/Shared/Infrastructure/Health/HealthCheckService.php:200-218`).
- `checkSwoole()` reports on the process it runs in (`HealthCheckService.php:169-198`). In the consumer that is the consumer itself, never the HTTP server.
- The messenger check reads the heartbeat that the same consumer writes, per the investigation on that branch. A dead consumer cannot run the check, so the check cannot fail.

Raise alerts for outages from a process that stays up while the component is down, such as the web server's health endpoint, or from outside the application.

## Why This Matters

The scheduled check looks like coverage, but it alerts only for brief PostgreSQL or Redis failures that happen while the job runs. It never alerts for an outage that stops the worker, for a sustained Redis or PostgreSQL outage, or for a problem in the web server.

Two more properties make it weaker:

- `HealthAlertService` keeps each component's previous status in memory, per process (`src/Shared/Infrastructure/Health/HealthAlertService.php:29`). It alerts only on a change from healthy to something else (`HealthAlertService.php:70-75`). The consumer restarts when it reaches its memory limit or on deploy. A component that is already unhealthy at restart is recorded as the new baseline and never alerts.
- Symfony's Worker drains the earlier receiver (`async`) before it polls `scheduler`. A large library scan can therefore delay the five-minute check, per the review's analysis.

## When to Apply

- Scheduling any health, liveness or watchdog job through `scheduled_jobs`.
- Adding a component to `HealthCheckService` whose failure should alert admins.
- Deciding where `HealthAlertService::evaluateAndAlert()` should be called from.

## Examples

One mitigation is already in place on that branch. `HealthAlertService` records a component's new status only after `alertAdmins()` succeeds (`HealthAlertService.php:92-111`). An alert that fails, for example while PostgreSQL is down, is retried on the next check instead of being lost:

```php
try {
    $this->adminAlertPort->alertAdmins(/* ... */);
} catch (\Throwable $e) {
    $this->logger->error('Health degradation alert for {component} failed; the next check retries it.', [/* ... */]);
    continue; // previousState keeps 'healthy', so the next check alerts again
}

$this->previousState[$component] = $currentStatus;
```

The larger decision was still open when this was written: what should alert, and from where. The review recommended calling `evaluateAndAlert()` from the web server's health path. The alternatives are to persist the baseline, or to add checks that can fail while PostgreSQL and Redis are up, such as disk space or FFmpeg presence.

## Resolution (2026-10-10)

Alerting moved from the scheduled Messenger job into the web server's health monitor, following the guidance above. The sections before this one describe the state on 2026-10-08, and the code under Examples is from then.

- **Where alerts come from.** `HealthMonitorSubscriber` starts a Swoole timer in HTTP worker 0 of the web server that calls `HealthAlertService::checkAndAlert()` every 60 seconds (`HEALTH_MONITOR_INTERVAL_SECONDS`), the first time one interval after the worker starts. Each tick calls `CoWrapper::defer()` first and skips with a logged warning if the worker's previous tick still runs, so a hung check leaves a trace; the timer is cleared when the worker stops. The web server stays up through a worker, Redis or PostgreSQL outage, so it can see them. Worker 0 was chosen over the master process, which has no pooled kernel services and would stall the whole server on a hung check, and over a Swoole user process, which had no precedent here.
- **The checks hold worker 0 while they wait.** Corrected 2026-12-16: this bullet replaces a claim that the PostgreSQL and Redis checks yield under the server's coroutine hooks. They do not. The server enables only `SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_PROC | SWOOLE_HOOK_SLEEP` (`HookFlags::webServer()`, the last flag since 2026-12-24, which `config/packages/swoole_hooks.php` sets as the HTTP server's `hook_flags`), and before 2026-11-20 it set no hook flags at all. Without `SWOOLE_HOOK_PDO_PGSQL`, Swoole runs pdo_pgsql's I/O blocking. Without `SWOOLE_HOOK_TCP`, PHP's `tcp` stream transport stays unhooked, and phpredis opens its socket through that transport. While either check waits, worker 0 serves no request and runs no timer, so the skip warning above appears only when the previous tick waits in something hooked: native curl, a child process or a sleep. The Redis client bounds each wait with its 1-second connect and read timeouts (`RedisClientFactory::TIMEOUT_SECONDS`). On a direct PostgreSQL connection with a host, libpq's `tcp_user_timeout` of 10 seconds bounds a wait on a host that stopped answering. Behind PgBouncer, which deployments use, the PostgreSQL check's `SELECT 1` waits at most 10 seconds for a server connection; until 2026-12-24 it was PgBouncer's default of two minutes. Before the PostgreSQL bound, a direct connect to a stopped database container's address could hold worker 0 for about two minutes. A forced local reproduction showed it, and a CI failure of the web-runtime drill is attributed to it; see [A pdo_pgsql connect under Swoole ignores connect_timeout](../runtime-errors/pdo-pgsql-connect-under-swoole-ignores-connect-timeout.md).
- **The baseline survives worker reloads.** Each component's alert state (healthy, pending or acknowledged, with the outage window) lives in `HealthAlertTable`, a `Swoole\Table` created before the server forks, so worker reloads keep it. Rows start healthy, so a server that starts during an outage alerts once. `HealthAlertTransition` holds the rules as pure functions.
- **Delivery during a PostgreSQL outage.** A pending alert stays owed until delivered, even after its component recovers. A tick that finds PostgreSQL unhealthy skips delivery; the first tick that can deliver sends the alert, naming the outage window if the component has recovered by then. The `notifications.admin_alerts` read moved inside the delivery's error boundary, where it no longer aborts the remaining components.
- **The worker is visible from outside it.** Durable consumers publish a heartbeat to Redis (since 2026-12-24 one field per worker slot in the hash `baander:messenger:consumer_heartbeats`), judged by age: 45 seconds idle, 90 seconds busy, with the busy heartbeat refreshed from the `--keepalive=30` console alarm. A heartbeat never seen reads not available, so a stack without a worker does not alert; with Redis unreachable it also reads not available and the Redis check alerts. A `stopped` heartbeat reads not available for the 45-second idle window and unhealthy after it. The consumer writes `stopped` on every routine recycle at `--memory-limit=256M`, so reading it as unhealthy at once would alert whenever a tick landed before the replacement wrote `starting`. The PID check went, because PID namespaces differ across containers. `/ready`, the `/health` status code and `app:health:check`'s exit status leave the worker out, so a worker outage alerts without making the web container unready.
- **The checks measure the web server.** `checkSwoole()` now runs in the server it reports on. `checkMemory()` compares each HTTP worker's real memory, reported every 5 seconds into `WorkerMemoryTable`, against the parsed `memory_limit`, unhealthy at 90 percent. Memory pressure alerts administrators but, like the worker, stays out of `/ready`, the `/health` status code and `app:health:check`'s exit status, so it does not take the web container out of rotation.
- **The scheduled job is gone.** The migrations no longer seed the **Check system health** job; `CheckHealthCommand`, `CheckHealthHandler` and `HealthAlertPortInterface` were removed.

Current worker wiring runs ordinary `async` consumers and a separate `scheduler`
consumer (`src/Shared/Infrastructure/Worker/WorkerSupervisorRunner.php`). Until
2026-12-24 they shared one heartbeat key, so any live consumer kept it fresh and hid the
others' outages. Now the worst slot of the boot that reported last decides. Slots of an
earlier boot are ignored: a boot with fewer consumers leaves its predecessor's `stopped`
fields behind, and they would otherwise read as an outage for good.

Limits that remain: the web server cannot report its own outage, so external monitoring of the health endpoints still covers that. One web server is assumed; two would each alert. A handler blocked in one C call for longer than 90 seconds cannot refresh its heartbeat, and its consumer reads unhealthy until the call returns. Recovery is logged, not notified.

## Related

- `docs-book/part-1-operator-guide/administration/notifications.md`, section "Health alerts", describes notification delivery and links to Monitoring for alert state, timing and the worker heartbeat.
- `docs-book/part-2-developer-guide/contexts/notification.md` describes the `notifications.admin_alerts` toggle and the monitor's classes.
- [A pdo_pgsql connect under Swoole ignores connect_timeout; libpq's tcp_user_timeout bounds it](../runtime-errors/pdo-pgsql-connect-under-swoole-ignores-connect-timeout.md) measures how long a PostgreSQL connect held worker 0 and how the bound ends it.
