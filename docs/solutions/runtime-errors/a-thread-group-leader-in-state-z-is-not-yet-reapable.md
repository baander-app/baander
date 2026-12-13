---
title: A thread-group leader in state Z is not yet reapable
date: 2026-12-13
category: runtime-errors
module: baander-process (process runner, process-group lifecycle)
problem_type: runtime_error
component: testing_framework
symptoms:
  - "GitHub CI steps fail within seconds with \"docker exited with status -1.\""
  - "Backend runner steps fail with an empty \"Cannot prove saved Compose resource absence:\""
  - "registry-container-quality fails with an empty \"Cannot inspect owned image:\""
  - The same steps pass when run locally on the same commit
root_cause: async_timing
resolution_type: code_fix
severity: high
tags: [process-group, zombie, waitpid, proc-get-status, procfs, multithreaded, exit-group, docker-cli]
---

# A thread-group leader in state Z is not yet reapable

## Problem

`RunningProcess` (in `packages/baander-process`) treated a process-group leader as
exited once `/proc/<pid>/stat` showed state `Z`, and it read the exit code right away.
For a multithreaded leader, the state is `Z` before `waitpid` can reap the process, so
PHP returned exit code -1. That -1 became the command's result. On GitHub run
49036587761 (master `e148d5f12`), many docker calls through the runner failed this way.

## Symptoms

- Four quality-gate steps failed within seconds with `docker exited with status -1.`
- The two backend runner steps (PHPUnit with coverage, Messenger without Swoole)
  failed with an empty `Cannot prove saved Compose resource absence:`. A docker
  command had "failed" with exit -1 and no stderr.
- The watch-party session traced registry-container-quality's empty
  `Cannot inspect owned image:` to the same cause.
- Locally, on `8f27a8764`, Messenger without Swoole, the development step and the
  production worker lifecycle drill each passed once. The race needs a loaded host.

## What Didn't Work

- Reproducing the failing steps locally. Each passed, so a local pass says nothing
  about this race.
- Suspecting the newly pinned image digests, `AtomicFile` receipt paths, or the
  `docker exec` umask wrapper. The digests resolved on Docker Hub,
  `AtomicFile::write` creates its parent directory, and "Backend stack isolation"
  passed with the wrapper.

## Solution

Commit `d9e287e91` changes `RunningProcess`:

- The leader counts as ended only when its state is `Z` **and** `num_threads` is at
  most 1. `num_threads` is field 20 of `/proc/<pid>/stat`, the eighteenth after
  comm. `RunningProcess::finished()` holds this predicate, and `groupHasLiveMember()`
  uses it for every group member.
- `pump()` builds no result while `proc_get_status()` still reports the leader
  running; it retries on the next pump. PHP reports such a status with
  `exitcode` -1.
- The final group SIGKILL is recorded in `$killed`, so a retried pump does not send
  it again.

The leader stays unreaped until the final group signal, as before. While it is a
zombie, its PID cannot be recycled into an unrelated group.

## Why This Works

Linux marks a thread-group leader as a zombie as soon as its own thread exits. The
kernel delays reaping it until the group's other threads have gone (in kernel terms,
`delay_group_leader`). The Go docker CLI can call `exit_group` from a thread other than
the main one, so for a moment its leader is `Z` while other threads are still exiting.
In that window `waitpid(WNOHANG)` returns 0, and PHP's `proc_get_status()` reports the
process as running with `exitcode` -1.

`num_threads` still counts those threads, so "state `Z` and `num_threads` ≤ 1" is the
point at which `waitpid` can reap. `/proc/[0-9]*/stat` lists only thread-group
leaders, not threads, so scanning the group's members cannot see the remaining threads
either.

Before `84c5f3be2`, the runner always waited a 250 ms descendant grace after seeing
`Z`, which hid the window. That commit settled the group as soon as no live member was
left, and the race appeared on GitHub's loaded runners. Evidence:

- The watch-party session reported a C reproduction, where the main thread calls
  `pthread_exit` 150 ms before the process exits 0. Through `ProcessRunner` with
  `processGroup: true` it gave exit -1 in 19 of 20 runs on the unfixed code. Compiled
  in the CI image, it exited 0 in 20 of 20 runs with the fix.
- `ProcessRunnerTest::testALeaderWhoseThreadExitedFirstIsWaitedForUntilItsProcessExits`
  uses an FFI child whose main thread calls `pthread_exit` while a second thread sleeps
  300 ms, with SIGTERM ignored as inside `exit_group`. It failed 10 of 10 runs on the
  unfixed code (9 with exit 137, 1 with -1) and passed 20 of 20 with the fix.
- The process tests (61) and the PHP tooling suite (2,230 tests) passed with the fix.

## Prevention

- The FFI-child test above guards `RunningProcess`. It needs FFI and pcntl in the
  tooling image; the libc functions it calls are declared in
  `packages/baander-dev-website/phpstan/ffi.stub`.
- Treat state `Z` in `/proc/<pid>/stat` as "the main thread has exited", not "the
  process has exited". Where code must know that the whole process is finished, as
  before reaping it or reading its status, also require `num_threads` ≤ 1. Other code
  that reads state `Z` (tests that assert a child exited, `HostSampler`) has not been
  checked against multithreaded children such as FFmpeg.
- Never build a result from a `proc_get_status()` call that reports `running`; its
  `exitcode` is -1 then.

## Related Issues

- `84c5f3be2` introduced the early settle; `d9e287e91` fixed it.
- [pg_isready on the Unix socket passes against the PostgreSQL init server](../developer-experience/pg-isready-on-the-socket-passes-against-the-postgres-init-server.md):
  another readiness signal observed before the state it stands for.
