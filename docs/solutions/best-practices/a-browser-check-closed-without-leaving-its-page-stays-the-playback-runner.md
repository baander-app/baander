---
title: A browser check closed without leaving its page stays the playback runner
date: "2026-12-02"
last_updated: "2026-12-30"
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
  - "The next check's Play never opens the player and the page shows: The other device does not answer, and it may still be playing. (Until 2026-12-30: The destination did not answer the playback request. Nothing changed there; try again.)"
  - "The failure appears only when a check starts within about 30 s of the previous one ending, so it looks like a flaky network or a slow server"
  - "A check that frees video slots by sending pages away waits about a minute before a slot frees, and nginx logs the pages' close reports or stream releases with status 499"
root_cause: async_timing
tags: [playwright, playback-session, presence-lease, pagehide, close-report, stream-release, keepalive, runner, browser-check, flaky]
---

# A browser check closed without leaving its page stays the playback runner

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
incarnation. Then give the page's keepalive requests time to be answered before
closing its context or the browser:

```js
for (const open of browser?.contexts().flatMap(context => context.pages()) ?? []) {
  await open.goto('about:blank', { timeout: 5_000 }).catch(() => undefined)
}
// The close report and the stream release left as keepalive requests on pagehide;
// closing the context now aborts the ones still in flight.
await new Promise(resolve => setTimeout(resolve, 3_000))
await browser?.close().catch(() => undefined)
```

The debug worker's probe saw navigation to `about:blank` send the close report and
retire the incarnation 5 times out of 5. Waiting 30 s between checks does not help
when the earlier page played: its registration ends, and the session still names it
until somebody chooses "Play here anyway".

The wait was added on 2026-12-13. The busy start check in `playback-waiting.spec.ts`
frees every video slot by sending the slot holders' pages away, and it closed each
holder's context straight after `goto('about:blank')`. nginx answered 499, the client
having gone away, to four of six close reports and to the one stream release that
arrived. The server then freed those slots only when it expired the sessions, about
a minute later. With the contexts kept open until the check's cleanup, every close
report was answered with 200. A check that must see the slots free mid-run keeps the
holders' contexts open, as that check now does; a check that is ending can wait a few
seconds instead.

When a Play check fails with this message, look at the session state before
suspecting the network: a runner that is `available` and `stopped` but belongs to a
page that no longer exists is this case.

## Seeing what a leaving page sends

Two requests leave on `pagehide`, and they do different things. The close report
(`POST /api/session/close`) retires the page's playback registration. The stream
release (`DELETE /api/transcode/sessions/<id>`, signed ahead by
`TranscodeSessionRelease`) cancels the page's transcode sessions and frees their
video slots; the server applies it to every session of the release's group
(`TranscodePlaybackControl::apply`). A close report alone frees no slot.

- Playwright's `request`, `requestfinished` and `requestfailed` events, on the page
  or on the context, did not report keepalive requests sent during a real unload,
  even ones nginx logged. Count them in the preview's nginx access log instead:
  `docker logs --timestamps --since <UTC time> <preview>-nginx-1`, filtered for
  `/api/session/close` and `"method":"DELETE"`. It also logs the 499s.
- A synthetic `window.dispatchEvent(new PageTransitionEvent('pagehide'))` on a live
  page is no stand-in for leaving it. Chromium runs a window's `pagehide` listeners
  in the order they were added, whatever their phase, while jsdom and Firefox run
  capture listeners first. In a real unload Chromium also runs microtasks between
  the listeners. In the 2026-12-13 trials, the playback session's listener ran first
  and its disconnect stopped the player. That removed the player's own capture-phase
  release listener before it ran, so Chromium lost the release in most real
  navigations. A synthetic dispatch sent it every time, because microtasks wait
  until a script's dispatch ends. `onPageDeparture()` in
  `ui/web/src/shared/api-client/keepalive-request.ts` now runs such sends from a
  listener added before the session's.
- In Firefox the live socket closes a few hundred milliseconds after a navigation
  starts, before `pagehide`, and the playback session's disconnect used to drop both
  prepared requests. Since 2026-12-13 the close reporter keeps the lost
  registration's report, and a player stopped by that disconnect keeps its release
  until the page goes away, so a check can count both in Firefox too.

## Applicability

This is about checks, not a server defect: a real browser tab that closes normally
fires `pagehide`. A crashed browser, a killed process or a lost close report leaves
the session with a runner that is gone. Since 2026-12-30 a Play from another tab
shortens that runner's registration to three seconds, so the tab says that the other
device does not answer and offers "Play here anyway". A check still has to leave its
page, because no tab takes over by itself. Playwright test suites that create a fresh context per test against
mocked APIs are not affected; suites that share one account on a running instance
are.
