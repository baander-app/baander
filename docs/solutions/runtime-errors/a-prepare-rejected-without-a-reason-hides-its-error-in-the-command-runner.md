---
title: A prepare rejected without a reason hides its error in the command runner
date: 2026-12-13
category: runtime-errors
module: Remote playback command runner and the web video player (useBaanderPlayer)
problem_type: runtime_error
component: frontend
related_components: [testing_framework]
symptoms:
  - "The two-command Chromium drill fails at the web-restart resume. Play ends with 'The playback transfer failed or was superseded.', and the checkpoint times out waiting for a video element (GitHub) or for decoding from the recovered position (locally)"
  - "The prepare acknowledgement is 'rejected' with no rejectionReason, and neither failure.json, the player's marks nor the web logs name an error"
  - "The web log shows a second POST /api/stream/delivery after the first POST /api/stream/sign, then the acknowledgement, and no further sign and no master.m3u8"
root_cause: async_timing
resolution_type: code_fix
severity: high
tags: [two-command-drill, command-runner, rejected-prepare, web-player, delivery, race, diagnosis, subtitles]
---

# A prepare rejected without a reason hides its error in the command runner

## Problem

A remote Play can fail in the browser while every request it sends gets a 200, and
the drill evidence names no cause. `PlaybackCommandRunner.execute`
(`ui/web/src/features/session/services/playback-command-runner.ts`) catches every
error a command raises. It copies a reason into the acknowledgement only for a
`MediaCompatibilityError` (line 138) and drops every other error. The server records
a rejected prepare, the web client's session coordinator reports "The playback
transfer failed or was superseded.", and the error that caused it is gone.

## Symptoms

- GitHub runs 48999875019 and 49015889539 failed "Independent web and worker media
  ownership in Chromium" at the web-restart resume with
  `locator.elementHandle: Timeout 30000ms exceeded`, waiting for `locator('video')`.
- The prepare was acknowledged `rejected` without `rejectionReason`.
- In the web log, the resume ran: subtitle asset sign, first delivery, signed
  subtitle asset GET, first stream sign, second delivery, acknowledgement, then a
  transfer and the transcode session's DELETE, with no further sign and no
  `master.m3u8`. In the local run with the fix, the same order up to the second
  delivery was followed by `master.m3u8` and a second sign.

## What Didn't Work

- Reading the logs for a server-side cause. Every request in the window answered
  200, and no length check on this path rejected the new 16-hex digests. The logs
  show the order of requests, not the error.
- Comparing response sizes and digest lengths. They explained the byte counts, not
  the rejection.

## Solution

The diagnosis that found the cause:

1. **Reconstruct the client's request order.** In the drill's artifacts directory
   (`BAANDER_TEST_ARTIFACTS`), the web container's `web-logs/prod.log` records each
   request twice, both to the millisecond: a `Matched route "<name>".` line when it
   reached the router, and an access-log line when it ended. Pair them to see which
   requests overlapped. `failure.json`'s `apiResponses` give the browser's
   view; take times relative to the `clientControls` entry of the phase, here
   `web-restart-released-paused`. In both failing runs the first delivery answered
   before the signed subtitle asset GET reached the router; in the last passing
   GitHub run, on 3f72fb379, the asset GET was routed while the delivery ran.
2. **Make the swallowed error visible.** Add a temporary `console.error` in the
   runner's `catch`, logging the command type and the error's name and message
   before its stack. `failure.json` records console errors and warnings under
   `pageErrors` and keeps only the first 500 characters of each. Rebuild the
   bundle and the worker image under a tag of your own, then rerun the drill into a
   fresh artifacts directory, as
   [Iterating on the drill locally](../../../docs-book/part-2-developer-guide/testing/playback-lifecycle.md#iterating-on-the-drill-locally)
   describes. On a warm BuildKit cache the rebuild took about two minutes and the
   Chromium drill with client controls about eight.
3. **Read the logged error.** The local run without the fix logged
   `prepare Error: Video source could not be prepared.`. `useBaanderPlayer` raises
   that message in `waitFor` when the player is terminal without a `terminalError`.
   `fail()` leaves the player in that state when a refresh throws a non-transient
   error (the `catch` at the end of `signPlayback`). So the real error is a throw
   inside `signPlayback`, and the logged message is only its consequence.

The throw was a `TypeError`. A subtitle choice that settles while there is no
snapshot and a start is pending sets the shared `delivery` to `null` and begins a
second start. The first start had already negotiated and was waiting for its sign.
When that sign returned before the second start's negotiation, the first start read
`delivery.kind` from `null` (two reads after the sign, for the recovery-buffer wait
and for choosing the attachment). TypeScript did not flag it, because it keeps the
narrowing of the closure-shared `let delivery` across the `await`.

The fix (7bad4499a) keeps the delivery each start negotiated in a local
`requestDelivery` and attaches with it. Its test in `useBaanderPlayer.test.ts` holds
the first start's sign and the second start's negotiation open, releases the sign
first, and checks that the player is not in `error`; without the fix the player was.
A local Chromium drill failed at the same resume without the fix and passed every
phase with it.

## Why This Works

Each start now builds its attachment from the delivery that produced its signed
snapshot, so a second start that clears or replaces the shared delivery cannot
break the first one. Before the fix, the first start depended on the order in which
two network answers arrived.

Why the signed subtitle asset GET reaches the router only after the first delivery
finishes, in both failing GitHub runs and both local runs, is not established. That
order opened the window. The fix holds in either order.

## Prevention

- When a remote command is rejected with no reason, instrument the runner's `catch`
  before reading more logs. The request order narrows the window; only the error
  names the cause.
- Proposed, not built: have the runner record the error name and message of a
  rejected command, for example as a `baander:` performance mark, which
  `failure.json` already collects. The drill would then show the cause without a
  rebuild.
- In `useBaanderPlayer`, copy a value that another closure can reset while this one
  awaits into a local before the `await`, and read the local after it. TypeScript
  keeps the narrowing of a closure-shared `let` across the `await`, so it does not
  flag a read made after another closure has set the variable to `null`.

## Related Issues

- [A seek to the end of a finished HLS presentation never completes on a fresh attachment](seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md):
  another failure that surfaced only as "The playback transfer failed or was
  superseded."
- [A browser gate that passes by where a server tick falls proves nothing](../best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md):
  reading request timing in the same drill.
- `ROADMAP.md`, "Non-security digests on xxh3, 2026-12-12": the record of the
  failing runs, the fix and the open question about the request order.
