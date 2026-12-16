---
title: Swoole waits for master timers after SIGTERM and closes client connections before it stops any worker
date: 2026-10-12
last_updated: 2026-12-16
category: runtime-errors
module: Shared Swoole infrastructure (web server shutdown)
problem_type: runtime_error
component: infrastructure
symptoms:
  - "`docker stop` on the web container waited out its whole grace period and ended in SIGKILL (exit 137); nothing was logged"
  - "With the timer gone, every stop still took up to a minute before any worker stopped"
  - "Drain steps placed in WorkerExit never reached clients: no WebSocket close frame, in-flight responses cut"
  - "A file download in flight was reset as soon as every worker reported idle"
  - "The drain test's 5.0 s stop bound passed with the reset removed, and CI failed it at 5.46 s"
root_cause: wrong_api
resolution_type: code_fix
severity: high
framework_version: "swoole 6.2.0 and 6.2.4 (process mode), php 8.5"
tags: [swoole, shutdown, sigterm, drain, master-timer, heartbeat, reactor-thread, sendfile, pid-1, websocket, so-linger, econnreset, test-fidelity]
---

# Swoole waits for master timers after SIGTERM and closes client connections before it stops any worker

## Problem

In Swoole 6.2 process mode, a SIGTERM does not stop the server while any PHP timer is left in the master. Once the master does stop, it closes every client connection before it signals a single worker. So code that tries to drain in the workers on shutdown writes to connections that are already gone. `app:serve` (PID 1 in the web container) ignored `docker stop` entirely, and a first drain design that ran in `WorkerExit` could not have finished a request or sent a WebSocket close frame.

## Symptoms

- Measured in the CI image during this work: `docker stop -t 40` ran the full 40 s and ended in SIGKILL. Ten seconds after SIGTERM every process was unchanged: master, manager, workers and the CPU pool. A bare Swoole server in the same image stopped in about 5 s.
- `Swoole\Process::signal(SIGTERM, ...)` in the master is refused (observed: "signal [15] processor has been registered by the system"), so a userland SIGTERM handler is not an option.
- With the master timer removed, a stop still took about 60 s before any worker exited (the old `heartbeat_check_interval`).
- Drain work done when the workers stop (`WorkerExit`) had no client left to talk to.
- During the drain, a sendfile download was reset the moment every worker reported idle.

## What Didn't Work

- **Registering a SIGTERM handler next to the SIGINT one.** Swoole refuses to replace a signal handler it registered itself; reading the 6.2.0 source, that covers SIGTERM, SIGUSR1 and SIGUSR2 in the master, which leaves SIGINT as the only shutdown signal userland can claim.
- **Suspecting the SIGINT listener.** Removing it one registration at a time showed it does not hold the loop; the CPU pool's health `Timer::tick` in the master does.
- **The old SIGINT handler's self-SIGKILL after `max_wait_time`.** As PID 1 the kernel ignores a SIGKILL the process sends itself, so the container was still running 20 s after SIGINT in the measurement. Its comment also claimed that `Server::shutdown()` from a custom handler bypasses `max_wait_time`. It does not: `shutdown()` takes the same path as a real SIGTERM (in the 6.2.0 source, it sends the master a pipe message and the master raises SIGTERM on itself), and the drill shows `onBeforeShutdown` running once for both.
- **Draining in `WorkerExit`.** A timestamped probe (below) showed client connections close when the master joins its reactor threads, before the manager sends any worker SIGTERM. Writes from `WorkerExit` therefore reach nobody.
- **Letting the window end when every worker reports idle.** Files sent with sendfile do not count in `worker_concurrency`, and `getClientInfo()['send_queued_bytes']` stays 0 while the reactor thread sends them, so a song download in flight looked idle and was reset.
- **Closing a connection whose client stopped reading without a reset.** From the master, `Server::close()` does not reliably close a connection whose reactor thread still holds output for it, and when it does not, joining that reactor thread does not end on its own. From a worker, a plain `Server::close($fd)` removes the connection from `$server->connections` while its reactor thread keeps flushing, so the master can no longer reset it and the join hangs until the watchdog fires (both observed in the drill while building the drain). Measurements made for commit 4b561e299 on 2026-12-16, with Swoole 6.2.4 in the CI image, show that a close from the master ends most such stalls but not all, so the reset stays necessary. They used the `DrainCoordinatorTest` held scenario, where the client stops reading while the server streams:
  - With the coordinator's `abortSocket()` emptied, so that the drain only called `Server::close($fd, true)` from the master, the stall ended with end of file in 37 of 40 runs: 27 of 30 on that CI image, nominal and under a 0.25 CPU quota, and 10 of 10 on an older image. In the other 3, the join hung until the 8 s watchdog, the server exited 1, and `server.log` held `Reactor::write_func() (ERRNO 1009): socket#15 output buffer overflow`.
  - With nothing closing the connection (`resetConnections()` returning 0), the join hung until the watchdog in 10 of 10 runs.
  - With `abortSocket()` in place, which sets `SO_LINGER 0` and shuts down a duplicate of the descriptor before `Server::close()`, the client saw `ECONNRESET` in 100 of 100 runs.

## Solution

The investigation below established the drain design in October 2026. The current
web server retains that design but no longer owns a CPU pool or media executor;
those processes belong to the independent worker deployment.

1. **No unrelated master timer may outlive the start of shutdown.** `onBeforeShutdown` runs once in the master before it stops accepting. The original fix stopped the CPU pool's health timer there. The current web server has no CPU pool; `DrainCoordinator::handle()` removes the SIGINT listener, records the drain start and opens the bounded drain window (`src/Shared/Infrastructure/Swoole/Drain/DrainCoordinator.php:63`).
2. **The heartbeat interval is 1 s**, because the master joins Swoole's heartbeat thread, which sleeps `heartbeat_check_interval` with signals blocked, before it stops any worker (`config/packages/swoole.yaml:70-74`).
3. **The drain runs in a window the master holds open.** The coordinator starts its own master `Timer::tick` (`DrainCoordinator.php:117`). While it runs, the reactor threads and every client connection stay up, and requests on kept-alive connections still reach workers. Each event worker polls a pre-fork drain flag on its own tick and drains while its connections work (`src/Shared/Infrastructure/Swoole/Drain/WorkerDrain.php:103`). The window ends when every worker is idle (`worker_concurrency === 0`, `WorkerDrain.php:173`) and no connection still has output to send, or when the window time S runs out.
4. **"Still sending" includes the kernel queue.** The master checks `send_queued_bytes` and, for a connection with none, the socket's `tx_queue` in `/proc/net/tcp` and `/proc/net/tcp6` (`DrainCoordinator.php:144-195`).
5. **Connections still open when the window ends are reset, not closed.** From the master the coordinator sets `SO_LINGER 0` and shuts down a duplicate of the socket descriptor before `Server::close($fd, true)` (`DrainCoordinator.php:199-238`). The close alone leaves some stalled connections to the watchdog; with the reset, the client saw `ECONNRESET` in every measured run (see What Didn't Work). From a worker, `Server::close($fd, true)` drops the queued output (`packages/swoole-bundle/src/Bridge/Symfony/HttpFoundation/InFlightStreams.php:39`).
6. **The backstop never asks PID 1 to kill itself.** A watchdog started through `proc_open` kills the manager at the deadline, and the master then exits through `pcntl_exec` (`DrainCoordinator.php:79,109`). A `docker exec` helper that waits for PID 1 to exit is killed together with it, so `swoole:server:stop` returns as soon as the stop is requested when the master is PID 1 (`packages/swoole-bundle/src/Bridge/Symfony/Bundle/Command/ServerStopCommand.php:66`).

The shutdown order, as the `web-shutdown` suite records it on a bare probe server running as PID 1. The drill asserts the order; the times are from one run, in seconds after the first SIGTERM:

| t (s) | Event |
|---|---|
| 0.000 | SIGTERM |
| 0.031 | `onBeforeShutdown` runs (once); the master starts a 3 s `Timer::tick` |
| 0.045 | a worker answers a held request, a kept-alive connection is still served, a WebSocket close frame reaches the client |
| 1.03 | a second SIGTERM and a worker's `Server::shutdown()` do not run `onBeforeShutdown` again |
| 3.031 | the master timer ends |
| 3.032 | idle client connections see EOF (reactor-thread join) |
| 3.032 | the first worker stops; the master is in `waitpid`, with one thread and zero connections |
| 3.040 | manager stop, `onShutdown`, `start()` returns |

New connections are not accepted from the moment shutdown starts.

## Why This Works

After SIGTERM, Swoole's master ends its event loop only when the loop has nothing left, and it checks for timers before it checks its own `max_wait_time` deadline. A master timer that never ends therefore keeps the server alive forever; one the application ends deliberately holds the server open for exactly as long as the drain needs. That second property is what makes the drain window possible. The sequence after the loop ends is fixed: join the heartbeat thread, join the reactor threads (which closes every client connection), then signal the manager, which stops event workers, then task workers, each for up to `max_wait_time`, with an alarm at twice that. Anything that must reach a client has to happen before the reactor join, so it has to happen while the master loop is still running. The window is the only such time.

## Prevention

- Treat every `Timer::tick` in the master as a shutdown blocker. End it in `onBeforeShutdown` (or the drain coordinator) and add it to the drain's teardown. The drill's idle-SIGTERM case fails if one is left.
- Never put client-facing drain work in `WorkerExit` or `WorkerStop`. Use the drain flag and the worker tick; `WorkerExit` may only clear the worker's own timers and stop its own child processes.
- Do not treat `worker_concurrency === 0` as "nothing in flight". Sendfile responses are invisible to it and to `send_queued_bytes`.
- Keep `heartbeat_check_interval` short; its value is added to every stop.
- Do not self-signal or wait on PID 1 from inside its namespace. Use `pcntl_exec` to exit and a separate process for any kill backstop.
- The `web-shutdown` suite (`php scripts/test.php run web-shutdown`, run in CI) records the shutdown order on a bare probe server and fails if a Swoole upgrade changes it, then runs `app:serve` as PID 1 through every stop route.
- Test the reset by what the client observes, not by how fast the server stops. `DrainCoordinatorTest::testAtTheWindowEndAStalledStreamIsReset` asserts that the server stopped before the held client resumed reading and that the client's last read failed with `ECONNRESET` (commit 4b561e299). The measurements above show why:
  - A stop-time bound cannot tell a working reset from a no-op. With `abortSocket()` emptied, the server stopped in 2.1–3.0 s in most runs, the stall ended with end of file, and the test's old 5.0 s bound passed.
  - The client reads through the sockets extension (`socket_recv()`, then `socket_last_error()`). On a reset, `fread()` returns false and `error_get_last()` is empty, so a stream client cannot tell a reset from any other read failure.
  - A slow stop in this scenario is not a late reset. Across 100 runs with the test's previous client (50 nominal, 50 under the quota), 10 stops took 4.29–4.95 s. In each, the manager forcibly terminated the test's endless-stream worker at its wait timeout, about 2 s after the reactor join: `server.log` held `Manager::terminate_all_worker() (ERRNO 9101): wait timeout, all worker processes will be forcibly terminated`, and 8 of the 10 also held thousands of `Server::send_to_connection() (ERRNO 1002): socket#21 is closed by client`.

## Related Issues

- `docs/solutions/runtime-errors/swoole-callbacks-outside-the-bundle-leak-pooled-services.md`: pooled services used by a Swoole callback need coroutine cleanup. The worker drain tick calls `CoWrapper::defer()`; the master drain tick deliberately uses no pooled services. The CPU pool timer described in the original investigation is no longer part of web.
- `docs/solutions/runtime-errors/swoole-table-default-conflict-proportion-drops-keys.md`: the drain state table follows its sizing rule (conflict proportion 1.0, checked `set()`).
- [Stopping and restarting the web server](../../../docs-book/part-1-operator-guide/maintenance/web-server-restarts.md#stopping-and-restarting-the-web-server) documents the drain window, stop routes and restart procedure for operators.
