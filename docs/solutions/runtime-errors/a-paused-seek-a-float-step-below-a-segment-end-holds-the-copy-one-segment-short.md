---
title: A paused seek a float step below a segment's end holds the copy one segment short
date: 2026-12-16
category: runtime-errors
module: Transcode video execution (Swoole session subscriber) and published-presentation coverage
problem_type: runtime_error
component: background_job
related_components: [frontend, testing_framework]
symptoms:
  - "The two-command drill's worker-firefox job timed out in final-seek-paused (GitHub run 49652217511); the job passed on the runs around it"
  - "Firefox 157 stayed seeking at ready state 1 with no decoded frame, the seek target 8.333 s exactly at the end of the buffered range [6.03, 8.333]"
  - "The worker had reported the paused generation ready and held its copy, although the segment after the target was never published"
root_cause: logic_error
resolution_type: code_fix
severity: medium
tags: [transcode, paused-seek, segment-boundary, float-rounding, timescale, ready-runway, two-command-drill, firefox]
---

# A paused seek a float step below a segment's end holds the copy one segment short

## Problem

A paused seek whose cursor lay a floating-point step below the end of a published segment
never completed in the browser. The worker counted that cursor as covered by the segment
ending there, reported the paused generation ready (the paused-ready rule in CONCEPTS.md,
"Ready runway") and held its producer. The browser placed the seek on the segment boundary
and waited for the next segment, which a held copy never publishes.

## Symptoms

- GitHub run 49652217511: `worker-firefox` timed out in the two-command drill's
  `final-seek-paused` step (`ui/web/tests/e2e/two-command/browser.mjs`).
- Firefox 157 stayed `seeking` at ready state 1 (metadata only, no decoded frame). The
  target, 8.333 s on the copy's local timeline, sat exactly at the end of the buffered
  range [6.03, 8.333].
- The runs before and after it passed. The drill reaches this target only when the paused thumb
  rounds to 35 or 39 and the worker's 100 ms coverage poll falls between the copy's
  publication of audio segment 1 and of video segment 1.

## What Didn't Work

- Reading it as a player or browser stall. The server had published exactly what its
  coverage rule asked for. The browser's request was correct, and the server's answer was
  one segment short.
- Reproducing it with the drill. Holding the drill's target on a keyframe does not make it
  fail every time, because the early hold still depends on where the worker's 100 ms
  coverage poll falls. Unit tests on the coverage predicate pin the rule instead.

## Solution

The final paused target was 25 s, a keyframe of the fixture movie, so the copy started one
keyframe earlier, at 16.667 s. The local cursor 25.0 − 16.667 = 8.332999999999998 lay a
float step below the end of video segment 0 (133 328 ticks at 16 kHz).
`PublishedTrack::covers` compared the unrounded `position × timescale` with integer
segment bounds and counted the cursor in segment 0. Firefox places a seek in whole
microseconds, rounded, which put it on the buffered end, so its frame had to come from
segment 1.

Commit `bb1e383f4` makes coverage compare whole ticks:

```php
private function ticks(float $position): int
{
    return (int) round($position * $this->timescale) + $this->presentationTimeOffset;
}
```

`covers()` and `coversWithLeadIn()` both use `ticks()`, so a cursor within half a tick
below a segment's end belongs to the next segment and the paused copy holds only once that
segment exists. Segment ends stay exclusive, so a cursor that rounds onto the last
segment's end lies in no segment. When that cursor is also the source's end, the existing
end-of-source branch covers it; when the source runs slightly longer (the test uses a
source of 8.35 s against a track ending at 8.333 s), nothing did. `PublishedPresentation::covers`
therefore counts such a cursor as covered by the last segment when the presentation is
complete (`$this->complete && $track->endsAt($position)`). Without that branch the
generation would never report ready, and a finished copy that never reported ready fails
with "Encoder exited before publishing complete playable tracks."

These tests failed before the change and pin it:
`PublishedPresentationTest::testACursorAFloatStepBelowASegmentEndIsCoveredOnlyByTheNextSegment`,
`PublishedPresentationTest::testOnlyACompletePresentationCoversACursorThatRoundsOntoItsLastSegmentsEnd`
and
`TranscodeWorkerExecutionTest::testAPausedCopyOnASegmentEndHoldsOnlyOnceTheNextSegmentIsPublished`.
At landing, the Packaging unit tests with `TranscodeWorkerExecutionTest` and
`PreparationStageTest` passed (128 tests, 624 assertions). With the final paused target
held at 25 by an uncommitted edit, the Playback worker's drill passed in Firefox 157.0
(645.5 s) and Chromium 156 (626.2 s) on a worker image built from the change, both on
generation 17 starting at 16.667 s; the worker reported these drill
runs, and they were not repeated at landing. Chromium placed the same seek at 8.332998,
inside segment 0, so its frame came from a published segment; only the Firefox job failed.

## Why This Works

Two parties decide which segment holds a cursor. The browser decides in whole
microseconds, and the server decided in raw floats. Half a tick spans at least half a
microsecond at every timescale up to 1 MHz, so rounding to whole ticks makes the server
choose the segment the browser will decode from for any cursor the browser rounds onto a
segment's end. The other callers (`TranscodeSessionSubscriber`'s hold and runway checks,
`TranscodeStreamingService::coversCursor`) reach the predicates through
`PublishedPresentation::covers`, so they all follow the same rule.

## Prevention

- A seek stuck at ready state 1, with its target at the end of the buffered range, means
  the server held the producer one segment short. Check how coverage classified the
  cursor before suspecting the player.
- A cursor that comes from subtracting two floats (target minus copy start) is never
  exactly on a boundary. Compare it with integer media positions only after rounding it to
  the same unit.
- Any new code that maps a cursor to a segment goes through `PublishedPresentation::covers`
  or `PublishedTrack::ticks()`, not its own `position * timescale` comparison.

## Related Issues

- `docs/solutions/runtime-errors/seek-to-the-end-of-a-finished-hls-presentation-never-completes-on-a-fresh-attachment.md`:
  the client-side stall at the end of a finished presentation, with the same
  `seeking`/ready-state-1 picture and a different cause.
- `docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md`:
  why a two-command drill that passes on most runs proves little about a timing window.
