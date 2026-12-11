---
title: A live worker timer makes Swoole force-terminate on SIGTERM, and a coroutine parked in a generator then exits 255
date: 2026-12-11
category: runtime-errors
module: Log agent (Swoole worker shutdown)
problem_type: runtime_error
component: infrastructure
symptoms:
  - "The log-agent container exited 255 about 3.1 s after SIGTERM at every qualification stop in the 4 and 16 GB guests"
  - "stderr: worker exit timeout, forced termination"
  - "stderr: [FATAL ERROR]: all coroutines are asleep - deadlock!"
  - "stderr: PHP Fatal error: Cannot resume an already running generator"
  - "Some stops exited 0: the outcome depends on where the collection coroutine is when the timeout fires"
root_cause: wrong_api
resolution_type: code_fix
severity: medium
framework_version: "swoole 6.2.4 (SWOOLE_BASE, the default mode of Swoole\\Http\\Server), php 8.5"
tags: [swoole, shutdown, sigterm, timer, worker-exit, generator, exit-255, log-agent]
---

# A live worker timer makes Swoole force-terminate on SIGTERM, and a coroutine parked in a generator then exits 255

## Problem

The log agent (`bin/log-agent.php`) runs its collection cycle on a 250 ms `Timer::tick` in its only Swoole worker and never cleared that timer. On SIGTERM the worker therefore never drained its event loop, so Swoole forced its termination after `max_wait_time`. When the collection coroutine was suspended inside a PHP generator at that moment, PHP's shutdown failed and the process exited 255 instead of 0. The qualification harness counts any status other than 0 or 143 at stop as an unexpected exit, so every run report failed its shutdown evidence.

## Symptoms

- In the qualification guests' Docker events, the log-agent container died with 255 about 3.1 s after the operator's SIGTERM, at every stop of the 2026-12-10 Debian 13 baselines and the 2026-12-11 U8 legs, at 4 and 16 GB.
- The agent's stderr reads `worker exit timeout, forced termination`, then `[FATAL ERROR]: all coroutines are asleep - deadlock!` and `PHP Fatal error: Cannot resume an already running generator`.
- The failure is intermittent. In the debugging run's stop trials with six followed containers, 2 of 8 stops exited 255, and all 8 were forced terminations after 2.3-2.8 s.

## What Didn't Work

- **Trusting the code comment.** The timer's comment said "the reactor clears the timer when the worker stops". It does not: while a timer is registered, the worker's event loop has work left and the worker does not exit on its own.
- **Reading every 255 as one bug.** In the same runs the agent also exited 255 from a separate cause: during a worker checkpoint, a wedged log stream made the collector recurse until PHP's 512 MiB `memory_limit` (U3c in the one-gigabyte footprint plan). That fatal arrives during the checkpoint `docker exec`, which itself exits 1 about 0.3 s before the container dies. The shutdown fatal arrives about 3 s after SIGTERM, with no checkpoint running. Telling them apart by timing in `docker events` separated the two causes.

## Solution

Keep the timer id where the `workerExit` callback can reach it, and clear the timer there (`bin/log-agent.php`, the `workerStart` and `workerExit` callbacks):

```php
// Before: the id was discarded and the timer lived until the process died.
Timer::tick(250, static function () use ($collector, $exchange, &$cycle): void { /* ... */ });

// After: workerStart publishes the id on the shared box; workerExit clears it.
$runtime->collection = Timer::tick(250, static function () use ($collector, $exchange, &$cycle): void { /* ... */ });

$server->on('workerExit', static function () use ($runtime): void {
    if (isset($runtime->collection)) {
        Timer::clear($runtime->collection);
        unset($runtime->collection);
    }
});
```

The debugging run measured 8 of 8 stops exiting 0 in 136-404 ms after the change, with no forced termination. `tests/Integration/LogAgentTest.php` (`testIndependentAgentServesAuthenticatedReadsAndBoundedLocalCheckpointThenStopsOnSigterm`) now sends SIGTERM and asserts exit 0 in under 2 s, which a forced termination (3 s) cannot meet.

## Why This Works

A Swoole worker that receives SIGTERM stops accepting new events and exits once its event loop has nothing left; `workerExit` runs in that phase. A registered timer always counts as something left, so the loop never empties, and after `max_wait_time` Swoole stops the worker by force (the `worker exit timeout, forced termination` line). That forced exit runs PHP's shutdown while coroutines are still suspended. A coroutine parked in `Coroutine::sleep` survives it. A coroutine suspended inside a generator, here `DockerClient::chunks` reading a Docker log stream, does not: the shutdown ends in "Cannot resume an already running generator" and the process exits 255. The investigation's reading is that the shutdown reaches the generator while its frame is still marked running; the reproduction below shows the outcome, not that internal path. The debugging run reproduced all three cases on a minimal Swoole 6.2.4 server in the application image: an idle tick exited 0, a coroutine in `Coroutine::sleep` exited 0, and a coroutine suspended in a generator read exited 255. Clearing the timer in `workerExit` lets the loop empty, so the cycle in flight finishes and the worker exits normally, without a forced termination.

## Prevention

- Treat every worker `Timer::tick` as a shutdown blocker: keep its id and clear it in `workerExit`. Most timer owners under `src/` already keep their ids; [the master-timer learning](swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md) states the same rule for the master in process mode.
- Give each Swoole server a stop test that asserts exit 0 within less than `max_wait_time`. Without the time bound, a forced termination that happens to exit 0 passes.
- Expect a forced termination to turn into 255 whenever a coroutine can be parked inside a generator. It is still possible here: a SIGTERM that arrives while a final checkpoint drain runs longer than the exit wait exited 255 in 3 of 3 trials. Closing that needs the collector to cut its final deadline when the worker exits, or a chunk reader that is not a generator.

## Related Issues

- [Swoole waits for master timers after SIGTERM and closes client connections before it stops any worker](swoole-sigterm-waits-for-master-timers-and-closes-connections-before-workers-stop.md): the same blocker in the master of a process-mode server, and the web server's drain design.
- The one-gigabyte worker footprint plan's unit U3c records this fix together with the log agent's wedged-stream memory growth.
