---
title: A browser check closed without leaving its page stays the playback runner for 30 s
date: "2026-12-02"
category: best-practices
module: Playback session coordination and browser checks against a running instance
problem_type: best_practice
component: testing_framework
related_components: [frontend, service_layer]
severity: medium
applies_when:
  - "Several Playwright checks sign in as the same account and press Play on a running instance, one after another"
  - "A check ends with browser.close() or context.close() while its page holds a playback registration"
symptoms:
  - "The next check's Play never opens the player and the page shows: The destination did not answer the playback request. Nothing changed there; try again."
  - "The failure appears only when a check starts within about 30 s of the previous one ending, so it looks like a flaky network or a slow server"
root_cause: async_timing
tags: [playwright, playback-session, presence-lease, pagehide, close-report, runner, browser-check, flaky]
---

# A browser check closed without leaving its page stays the playback runner for 30 s

## Context

On 2026-12-02 a headless Play check of a DVD title on the preview failed twice in
four runs with "The destination did not answer the playback request. Nothing
changed there; try again." Both failing runs had also met
`net::ERR_NETWORK_CHANGED` while Docker added network interfaces on the host, so
the first theory was a dropped WebSocket. A debug worker traced the failures to a
different cause, and reproduced them with no network change at all: run one check,
start the next at once, and the second fails.

The chain, in the tree of `99c1e9c3c`:

1. The page that played in the previous check was the account's session runner.
2. Playwright's `browser.close()` ends the page without a `pagehide`, so the
   close report (`PlaybackCloseReporter`, `POST /api/session/close`, sent as a
   keepalive request from the coordinator's `pagehide` listener) never goes out.
3. The server keeps that page's incarnation available until its presence lease
   ends, `PRESENCE_LIFETIME = 30` seconds after its last presence report
   (`src/Session/Infrastructure/Doctrine/PlaybackStore.php`).
4. The details page's Play sends a load without preferring the local page when the
   runner is stopped, and the server addresses a control to the session's runner
   while that runner is available (`PlaybackCoordinator`).
5. The dead page never receives the command. When the command's lifetime ends,
   `PlaybackCoordinator::neverEffective()` settles it as `never_effective`, and the
   client shows the message above.

The two failing loads came 28.96 s and 28.56 s after the previous runner's last
answer, inside the 30 s lease; the passing run came after a page that never became
the runner. These figures and the reproduction are the debug worker's; the lead
reran the check afterwards with the fix below and three Plays in a row passed.

## Guidance

End every browser check that may have played something by leaving the page before
closing the browser, so `pagehide` fires and the close report retires the
incarnation:

```js
for (const open of browser?.contexts().flatMap(context => context.pages()) ?? []) {
  await open.goto('about:blank', { timeout: 5_000 }).catch(() => undefined)
}
await browser?.close().catch(() => undefined)
```

The debug worker's probe saw navigation to `about:blank` send the close report and
retire the incarnation 5 times out of 5. Waiting 30 s between checks also works but
costs time and hides the cause.

When a Play check fails with this message, look at the session state before
suspecting the network: a runner that is `available` and `stopped` but belongs to a
page that no longer exists is this case.

## Applicability

This is about checks, not a server defect: a real browser tab that closes normally
fires `pagehide`. A crashed browser, a killed process or a lost close report leaves
the same 30 s window for a Play from another tab; on 2026-12-02 the lead kept the
server's presence lease unchanged and recorded that window as open work in
`ROADMAP.md`. Playwright test suites that create a fresh context per test against
mocked APIs are not affected; suites that share one account on a running instance
are.
