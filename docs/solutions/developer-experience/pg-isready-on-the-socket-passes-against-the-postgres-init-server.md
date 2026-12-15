---
title: pg_isready on the Unix socket passes against the PostgreSQL entrypoint's initialisation server
date: 2026-12-12
category: developer-experience
module: Development environment drills (packages/baander-dev-qualification/src/Acceptance/DatabaseDrill.php, formerly scripts/test-dev-database-container.php) and other PostgreSQL readiness waits
problem_type: test_failure
component: testing_framework
symptoms:
  - "A drill's psql fails right after its readiness wait with 'FATAL:  the database system is shutting down'"
  - The failure is intermittent; the same drill passes on the next run
root_cause: async_timing
resolution_type: test_fix
severity: medium
tags: [postgresql, pg-isready, readiness, docker-entrypoint, initdb, flaky-drill, development-environment]
---

# pg_isready on the Unix socket passes against the PostgreSQL entrypoint's initialisation server

## Problem

A readiness wait that runs `pg_isready` without `-h` checks the Unix socket. On a
container's first start, the official PostgreSQL image answers on that socket twice: first
from a temporary server that only runs the initialisation scripts, then from the real
server. A wait that returns on the first answer lets the next command connect while the
temporary server is stopping.

## Symptoms

- On 2026-12-12 the development safety step
  (`bash scripts/test-dev-environment-container.sh --components-only`) failed in its
  database drill with `psql: error: connection to server on socket
  "/var/run/postgresql/.s.PGSQL.5432" failed: FATAL:  the database system is shutting
  down`, and the drill's sanitized diagnostic showed `docker exited with status 2`.
- The same drill passed in the run before and in the run after; nothing in the change
  under test touched it.

## What Didn't Work

- Reading the failure as a regression in the change under test. The drill's own script
  had not changed, and an earlier run of the same tree had passed it.

## Solution

The drill in `scripts/test-dev-database-container.php` waited on the socket:

```sh
for n in $(seq 1 60); do pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB" && exit 0; sleep 1; done; exit 1
```

It now probes TCP, as the repository's other one-shot readiness waits already did
(`Database` in `packages/baander-dev-environment/src/Runtime/Database.php`, `Updater` in
`packages/baander-dev-environment/src/Release/Updater.php`, the qualification fixtures
under `packages/baander-dev-qualification/src/Fixtures/`, the `compose.test.yaml`
healthcheck and the preset `Renderer` healthcheck):

```sh
for n in $(seq 1 60); do pg_isready -h 127.0.0.1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" && exit 0; sleep 1; done; exit 1
```

The fix is on `master` as commit 88133daa3. The development step passed once after it;
one pass does not show the race is gone, since the drill had also passed once before.

## Why This Works

The image's `docker-entrypoint.sh` starts the initialisation server with
`-c listen_addresses=''` (line 297 of the script in the `baander-database` image), so that
server listens on the socket only. `pg_isready -h 127.0.0.1` cannot reach it and keeps
waiting until the real server, which listens on TCP, accepts connections. After that the
socket belongs to the real server too, so later `psql` calls over the socket are safe.

## Prevention

- Write every PostgreSQL readiness wait as `pg_isready -h 127.0.0.1 ...`, or with the
  pooler's TCP port where a pooler is the target.
- Two compose healthchecks still use the socket form and were not changed:
  `ComposeRuntime` in `packages/baander-dev-environment/src/Runtime/ComposeRuntime.php`
  (the `postgres` service healthcheck) and the `database` service in
  `docker-compose.yml`. A healthcheck that passes during initialisation can mark the
  database healthy early and start its dependents against the stopping server. Neither
  has been seen failing.
- A source check that rejects `pg_isready` without `-h` would hold this rule; it needs a
  new source-policy rule with entries for those two healthchecks or their change, so it
  was not written with this note.

## Related Issues

- [docker exec runs local tooling checks under umask 0000](docker-exec-runs-tooling-checks-under-umask-0000.md)
  is another local-only failure whose cause sits in container start-up rather than in
  the change under test.
