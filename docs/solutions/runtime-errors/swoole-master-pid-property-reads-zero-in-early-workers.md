---
title: Swoole's master_pid property reads 0 in workers that start before the master records it
date: "2026-12-03"
category: runtime-errors
module: Shared Swoole infrastructure (API server status and swoole:server:stop)
problem_type: runtime_error
component: infrastructure
symptoms:
  - "The PID 1 drain drill on GitHub failed: swoole:server:stop did not report the stop request; it exited 0 after 0.6 seconds with: [OK] Swoole server shutdown successfully"
  - "The server had drained normally (Drain window closed after 0.1 s, every worker drained), yet the stop command never waited for the master"
root_cause: wrong_api
resolution_type: code_fix
severity: medium
framework_version: Swoole 6.2.4
tags: [swoole, master-pid, manager-pid, server-stop, api-server, pid-1, drain, race]
---

# Swoole's master_pid property reads 0 in workers that start before the master records it

## Problem

`swoole:server:stop` asks the API server for the master's PID and then waits for
that process to exit; a master that is PID 1 is reported as a stop request instead.
The API server answered from Swoole's `$server->master_pid` property, which was 0 in
the worker that handled the request, so the command saw neither PID 1 nor a live
`/proc/<pid>`, concluded the master had already gone, and printed "[OK] Swoole server
shutdown successfully" at once (GitHub CI run 47009092749 on `9cf000a11`).

## Solution

Read the PIDs from the server's shared state, not from the properties copied at
worker start: `ApiServer::status()` reports `$server->getMasterPid()` and
`$server->getManagerPid()` (commit `8dee11a61`,
`packages/swoole-bundle/src/Server/Api/ApiServer.php`). `ServerStopCommand` also
exits 1 when the reported master PID is below 1, so a missing PID can no longer read
as a finished stop.

## Why This Works

Swoole copies `master_pid` into each worker's object at `onWorkerStart` from its
global state, but the master writes that state only after the manager has forked the
workers (the worker that traced this cites line 488 of Swoole 6.2.4's own
`master.cc`, outside this repository, after `manager_barrier.wait()`). Workers that start early keep 0 in the
property; `getMasterPid()` reads the shared state each time. In the CI image with PHP
as PID 1, the worker saw workers 0–2 report a `master_pid` property of 0 and worker 3
report 1 in six runs, while `getMasterPid()` returned 1; this evidence is the
worker's and was not rerun by the lead.

## Prevention

- In worker code, read the master and manager PIDs with `getMasterPid()` and
  `getManagerPid()`, never the `master_pid` and `manager_pid` properties.
- `tests/Unit/SwooleBundle/Server/Api/ApiServerTest.php` stubs a server whose property
  is 0 and whose live value is 1 and asserts the live value is reported;
  `ServerStopCommandTest::testAStatusWithoutAMasterPidFailsAfterRequestingTheStop`
  pins the exit 1.
- `src/Shared/Infrastructure/Swoole/Drain/DrainCoordinator.php:77` still reads the
  `manager_pid` property. It runs in the master on SIGTERM, not in an early worker;
  whether the master's own property is always set there was not checked.

## Related Issues

- `docs/solutions/runtime-errors/swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md`
