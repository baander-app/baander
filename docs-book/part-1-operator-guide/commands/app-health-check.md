# app:health:check

Check the health of the system's components, such as the database, Redis and the background worker, and report the status, latency and details of each.

## Quick start

Run from the installed-instance host shell with the `dc` function from
[Installation](../getting-started/installation.md#command-context). Paths name locations
inside the application container.

```bash
dc exec web php bin/console app:health:check
```

## Details

The command checks each system component and prints a table with the component name, status (`OK`, `FAIL`, or `N/A`), response latency in milliseconds, and any additional details. It is the console counterpart of the admin API's `GET /api/debug/health`, which returns the same report as JSON. The public [`/health` probe](../operations/health-and-metrics.md#health-checks) runs the same checks but shows only each component's status.

The `messenger` row judges the heartbeats of the background consumers, and a second
table lists each consumer with its phase, the age of its heartbeat and the time of the
last message it took. The row reads `N/A` when Redis is unreachable, when no
heartbeat has been seen by this observation process, or while a consumer's `stopped`
phase is fresh. It reads `FAIL` when any consumer's heartbeat is stale or invalid, and
when all heartbeats disappear after this process has seen them. Freshness allows 90
seconds for `busy` and 45 seconds for other phases. This signal does not prove that the
scheduler, the outbox relay or media execution is making progress. See [Monitoring](../operations/health-and-metrics.md#health-checks) and
[Background work](../workers/background-work.md#observe-background-work) for those checks.

The `worker_profile` row compares this process's deployment profile with the one
the active worker boot was started with, including its capability and size. It
reads `FAIL` when they differ, for example when web was configured for 8 video
slots and the workers for 4, or web for `transcode` and the workers for `remux`,
and lists each disagreeing boot with its profile fingerprint. It reads `OK` when
they match, and `N/A` when no worker boot holds the deployment lease or the boot did
not record its profile. [app:deployment:profile:show](app-deployment-profile-show.md)
prints a profile's fingerprint.

The exit status describes this container, so it leaves out the background worker, its deployment profile and memory; the web server alerts administrators about those instead. If no other component is unhealthy, the command prints `This container is healthy.` and exits with code 0. If the worker, its profile or memory is unhealthy, it also prints a warning that names them as unhealthy but not counted toward this container. If any other component is unhealthy, it exits with code 1.

The command runs in its own PHP process, so the `memory` row measures that process against its `memory_limit`, not the web server's workers. `GET /api/debug/health`, answered by a web server worker, reports the largest worker's memory against its limit; `/health` shows only that row's status.

The Docker health check of the web image, and of the development stack's `app` service, does not run this command. It asks the running web server for [`GET /ready`](../operations/health-and-metrics.md#health-checks), which decides on the same components as this command's exit code: PostgreSQL and Redis. The probe reports only pass or fail; when the container turns unhealthy, run this command to see each component's latency and error.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | No component other than the background worker, its deployment profile and memory is unhealthy |
| 1 | One or more components other than the background worker, its deployment profile and memory are unhealthy |

## Tips

- Use this as a first diagnostic when something seems wrong: it checks the database and Redis connections in seconds.
- The container health check reads `/ready` every 30 seconds and does not say why it failed; this command does.
- Use [app:config:validate](app-config-validate.md) for additional configuration
  checks; neither command establishes complete background delivery.
