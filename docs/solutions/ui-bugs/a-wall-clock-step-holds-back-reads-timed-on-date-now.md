---
title: A wall-clock step holds back reads timed on Date.now(), and fake timers restart performance.now() at 0
date: "2026-12-15"
category: ui-bugs
module: Web live-query coordinator (LiveQueryCoordinator) and its Vitest suites
problem_type: ui_bug
component: frontend
related_components: [testing_framework]
symptoms:
  - "After the device clock steps back 60 s, a hinted live refresh waits about 60 s instead of 0.4 s"
  - "A failed live read's retry, or the next sample of a sampled family, waits for the length of a backward step"
  - "After a forward step, another family's hint behind a 16 s retry backoff waits 10.3 s instead of 0.1 s"
root_cause: wrong_api
resolution_type: code_fix
severity: medium
framework_version: vitest 5.1.2
retire_when: "Vitest's useFakeTimers() stops faking performance by default or its fake performance.now() no longer starts at 0 on install; check with a throwaway test that installs fake timers, steps vi.setSystemTime() and reads performance.now()"
tags: [live-updates, query-coordinator, monotonic-clock, performance-now, date-now, clock-step, fake-timers, vitest]
---

# A wall-clock step holds back reads timed on Date.now(), and fake timers restart performance.now() at 0

## Problem

When the device clock stepped, the web client's live reads fell behind. `LiveQueryCoordinator` (`ui/web/src/shared/live/query-coordinator.ts`) spaces a family's passes by 500 ms, backs off failed reads from 1 s to 30 s, samples some families on an interval, and wakes on a timer, and it stamped all of these with `Date.now()`, the wall clock. A clock step moved every stamp with it. After a backward step the last pass looked recent, so the next refresh, retry or sample waited for the length of the step; after a forward step, a short wake another family had asked for could be dropped.

## Symptoms

Measured by the U6 worker under Vitest fake timers with 60 s steps, before and after the fix in `6dafdb7a7`:

| Case | Before | After |
|---|---|---|
| Hinted refresh after a backward step | 60.4 s | 0.4 s |
| Retry after a failure and a backward step | 61 s | 1 s |
| Another family's hint behind a 16 s backoff, after a forward step | 10.3 s | 0.1 s |
| Next sample after a backward step | 64.1 s | 4.1 s |

## What Didn't Work

- **Keeping `Date.now()` and dropping stamps that lie in the future**, as `LiveHttpAdmission` does for its per-second attempt window. It fixes a backward step but not a forward one: the forward step still cut the requested short wake, measured at 10.3 s.
- **Reading `performance.now()` with no guards, and requiring every test to install fake timers before the coordinator exists.** About twenty live-updates test files use fake timers, and `collections.test.tsx` installs them mid-test on purpose, so every such file would depend on installation order.

## Solution

Time every delay on a monotonic clock, and guard each stored stamp against that clock appearing to move backward:

- The coordinator takes an optional fourth constructor argument, `{ now }`, defaulting to `() => performance.now()`. Existing call sites stay unchanged.
- A pass or sample stamp later than now counts as infinitely old (`age()` returns `Infinity`).
- A failed read keeps its failure time and backoff instead of an absolute retry time. A failure time later than now makes the retry due (`retryWait()` returns 0).
- An unsampled family starts at `-Infinity`, not `0`. The old `?? 0` worked only because `Date.now()` is a large number; on `performance.now()`, which can be small, it would hold the first sample back.

## Why This Works

`performance.now()` does not follow the device's wall clock, so a real clock step no longer reaches the coordinator. The guards cover the one way a monotonic clock still appears to move backward, which the tests produce themselves. In Vitest 5.1.2, `vi.useFakeTimers()` fakes `performance` by default, and the fake `performance.now()` starts at 0 when the fake timers are installed. A coordinator that stored real stamps earlier in the run then reads a clock behind them. The lead confirmed both facts on the current tree with a throwaway test: after `vi.useFakeTimers()`, `performance.now()` read 0; after `vi.setSystemTime()` stepped `Date` back 60 s it still read 0; and after `vi.advanceTimersByTime(1000)` it read 1000.

The same behaviour makes the bug testable. `vi.setSystemTime()` steps the wall clock while the faked monotonic clock runs on, so the "when the wall clock steps" tests in `ui/web/tests/live-updates/query-coordinator.test.ts` reproduce a device clock step. The "when the injected monotonic clock steps backward" tests pass a `now` with an offset and lower the offset. They are the only tests that pin the guards: with both guards removed, the live-updates suite fails exactly those two tests (2 failed, 349 passed, the worker's mutation run), and `collections.test.tsx` passes because its coordinator has stored no pass stamp when it installs fake timers.

## Prevention

- Time client-side intervals, backoffs and rate spacing on `performance.now()`, through an injectable `now` so tests can step it. Keep `Date` for instants that are shown to people or sent to the server.
- Treat a stored monotonic stamp later than now as expired, and default a "never happened" stamp to `-Infinity`, never `0`.
- In a Vitest test of such code, step the wall clock with `vi.setSystemTime()` and the monotonic clock through the injected `now`. Expect `performance.now()` to restart at 0 whenever a test installs fake timers.

## Related Issues

- `docs/solutions/runtime-errors/heartbeat-checked-against-an-earlier-clock-reading-looks-future.md`: the server-side case of a stamp that looks future when compared with a clock read earlier.
- The batch-three plan, `git show 9b382b06b:docs/plans/2026-12-15-1811-fix-roadmap-batch-three-plan.md` (KTD8), records the alternatives in full.
