---
title: Playback waiting feedback - Plan
type: feat
date: 2026-12-11
topic: playback-waiting-feedback
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Playback waiting feedback - Plan

## Goal Capsule

- **Objective.** In the web video player, every skip, start, and quality or subtitle change is acknowledged on screen at once, and every wait for the server shows where playback is going and, once the wait runs long, why.
- **Means.** A waiting screen in the cinema overlay that reads one waiting state, begun at input and ended by the player hook (KTD4, KTD5), plus a preparation stage that the server derives from state it already records and returns with the stream signing answer and its busy answers (KTD1, KTD2).
- **Product authority.** On 2026-12-11 the owner chose waiting feedback as this plan's area, the four waiting moments, the waiting screen design, text-only long waits, and the preparation stage with the playback status contract change it needs. The same day the owner confirmed the planning summary: the busy-slot timing, the rewritten examples AE2 and AE4, a derived stage, a wait that ends on a painted frame, and a still spinner under reduced motion. In the plan review that day the owner approved that this tab's player confirms a seek once the server accepts it (KTD13). Faster transcoding and seamless quality switching are not active scope. The Product Contract governs behaviour, the Key Technical Decisions govern mechanism, and a unit overrides neither.
- **Execution profile.** One change set on `master`, landed in verified checkpoints as `AGENTS.md` describes; no pull request. U1 runs first so the play-to-picture baseline predates the waiting screen.
- **Stop conditions.** Stop and ask the owner if deriving the stage turns out to need a worker write or a schema change, or if any contract change goes beyond the additive fields KTD2 and KTD3 name and the seek confirmation KTD13 names.
- **Who finishes.** `ce-work` implements the units, `ce-simplify-code` runs at phase boundaries, `ce-code-review` runs before the feature is declared complete, and `ROADMAP.md` records each delivered unit with its checks.
- **Open blockers.** None.

---

## Product Contract

Product Contract preservation: changed AE1, AE2, AE4, R1, R5 and R8. A skip reuses the running encoder and never waits for a slot, and a start learns that no slot is free only when its first wait of about 5 s ends; the owner confirmed both rewrites on 2026-12-11. R8 gains the still spinner under reduced motion, which the owner approved in the plan review the same day. On 2026-12-12 the owner kept the 0.5 s spinner threshold after copy skips measured 1.3 to 2.8 s, which rewrote AE1, and added audio changes to R1 and R5. The Summary gains the implementation approach, and Outstanding Questions now point at the decisions that resolved them.

### Summary

The web video player gets a waiting screen: what the player shows between a skip, start, quality or subtitle change, or stall and the picture that follows it. The playhead, time and a placeholder picture respond at once. A spinner follows after a moment. Once the wait runs long, a line of text names the server's preparation stage, the step the server has reached in producing media for the session. The server starts reporting that stage so any client can show it.

The player derives one waiting state from its own requests and the video element. The server works out the stage from its transcode runtime state and the published media, and returns it with the stream signing answer and with its busy answers.

### Problem Frame

When the owner skips in a movie, starts a title, or changes quality, the player shows nothing new until the next picture plays. For local playback, the overlay renders no waiting indicator or status text; only playback on a remote destination gets a status line. The player hook tracks a pending seek and a `preparing` state, but no component shows either.

After the 2026-11-29 recovery work, a 15-minute skip in the reported 4K HEVC movie took 17.157 s in Chromium to display the target and then waited 4.177 s for its first refill. The strategy's play-to-picture target for movies, TV and disc titles is under 10 s.

With no sign that a skip registered, the owner skips again and then waits. A skip into media the server has not yet produced starts a new transcode execution generation, so a repeated skip can replace work already under way. The HIG archive that the design guide cites describes this failure: "If your app presents blank or static content and doesn't provide feedback, people might think your app is frozen."

### Actors

- A1. Viewer: a member watching in the web player on the device that plays.
- A2. Web player: the cinema overlay and its player, which show the waiting screen.
- A3. Server: the transcode session and its worker, which prepare media and report the preparation stage.

### Key Decisions

- **This plan covers waiting feedback; making the wait shorter is separate work.** (session-settled: user-directed — chosen over a faster-transcoding brainstorm and over one plan for both: the feedback helps on its own, and the latency work already has a plan with open checks)
- **Four moments get the waiting screen: skips, starts, quality or subtitle changes, and stalls.** (session-settled: user-approved — chosen over skips and starts alone: each is a wait for the server with nothing on screen) Governs R1, R5.
- **An audio track or offset change gets the waiting screen too.** (session-settled: user-approved — chosen over leaving it out: it rebuilds the stream as a quality change does, so the picture drops out for the same swap) The owner kept it on 2026-12-12, after the code review found the build showing it. Governs R1, R5.
- **The waiting screen shows a placeholder of the target, then a spinner, then one line of text.** (session-settled: user-approved — chosen over a spinner on the last frame, a preview and spinner without text, and a determinate progress bar: the placeholder shows where playback is going at once, and most of today's wait happens before the server has media it could count as progress) Governs R3–R10.
- **Long waits get text only.** (session-settled: user-approved — chosen over offering a lower quality or a return to the previous position: skipping elsewhere, pausing and closing already let the viewer act, and the existing error covers failures) Governs R10, R11.
- **The server reports the preparation stage, so the text can say why a wait is long.** (session-settled: user-directed — chosen over a waiting screen built only from the player's own states: a stage such as a busy video slot tells the viewer why; the owner approved the playback status contract change this needs) Governs R9, R12–R15.
- **Controls stay usable during a wait, and the latest skip wins.** The owner skips again when nothing happens, so a second skip must retarget the wait, not be refused. Governs R16–R19.
- **The timing thresholds are starting values.** Planning calibrates them against measured waits so a sub-second copy seek never flashes a spinner. Governs R8–R10.

### Requirements

**Acknowledgement**

- R1. The player acknowledges every skip, start, and quality, subtitle or audio change on screen within 100 ms of the input, without waiting for a server answer.
- R2. On a skip, the playhead and elapsed time move to the target at once and stay there for the whole wait.

**Picture area during a wait**

- R3. A skip, or a start at a saved position, shows the timeline preview frame for the target, softened so it reads as a placeholder.
- R4. A start from the beginning shows the title's artwork: a movie's backdrop or an episode's still.
- R5. A quality, subtitle or audio change, or a stall, keeps the current frame, dimmed, because the position does not change.
- R6. When the preferred placeholder is missing, a skip falls back to the dimmed current frame and a start falls back to the artwork, then to black.
- R7. The real picture replaces the placeholder as soon as it plays.

**Indicator and text**

- R8. An indeterminate spinner appears over the placeholder once a wait passes about 0.5 s and keeps moving until the picture plays or the wait ends in an error. Under reduced motion it stands still and keeps the same timing.
- R9. Once a wait passes about 3 s, one line of text under the spinner names the current preparation stage, such as "Waiting for a free video slot…" or "Preparing the video from 1:23:45…".
- R10. Once a wait passes about 30 s, the line says the wait is taking longer than usual and offers no further action.
- R11. A wait that ends in failure shows the player's existing error with Retry; the waiting screen never stands in for an error.

**Preparation stage**

- R12. The server reports, with a playback session's status, which preparation stage its media is in, so any client can show it.
- R13. The stages distinguish at least waiting for a free video slot, starting media production at the new position, and producing the first media until the session is ready.
- R14. Stage text never names another member or their stream; a busy slot is described only as busy.
- R15. The stage shown always belongs to the latest request: a superseded skip's stage never appears for a newer target.

**Controls during a wait**

- R16. The timeline, chapter list, arrow keys, play and pause, and close stay usable during a wait.
- R17. A skip made during a wait moves the placeholder and time to the new target, and a quick burst of skips shows one continuous wait that plays only the last target.
- R18. Pause pressed during a wait is honoured: the picture arrives paused.
- R19. The timeline stays visible for the whole wait; the controls' idle hiding starts only once the picture plays.

**Presentation rules**

- R20. Waiting text follows the Writing rules in `ui/DESIGN.md`, including the ellipsis character on text for work in progress.
- R21. The spinner and every transition follow the Motion rules in `ui/DESIGN.md`.
- R22. Assistive technology announces each change of waiting text once, not repeatedly.
- R23. The waiting screen covers movies, TV episodes, extras and disc titles in the web player on the device that plays.

The waiting screen moves through these states; a new skip from any waiting state returns to the acknowledgement with the new target (R17).

```mermaid
flowchart TB
  A[Skip, start, quality or subtitle change, or stall] --> B["Acknowledged within 100 ms: playhead, time, placeholder (R1-R6)"]
  B -->|wait passes about 0.5 s| C["Spinner (R8)"]
  C -->|wait passes about 3 s| D["Stage line (R9)"]
  D -->|wait passes about 30 s| E["Longer than usual line (R10)"]
  B -->|picture plays| P[Playing or paused at target]
  B -->|failure| X
  C -->|picture plays| P
  D -->|picture plays| P
  E -->|picture plays| P
  C -->|failure| X["Existing error with Retry (R11)"]
  D -->|failure| X
  E -->|failure| X
```

### Key Flows

- F1. Skip into media the server has not produced yet
  - **Trigger:** The viewer clicks or drags the timeline, presses an arrow key, picks a chapter, or presses Skip Intro.
  - **Actors:** A1, A2, A3
  - **Steps:** The playhead, time and target preview respond at once. The spinner appears if the wait passes about 0.5 s. The stage line appears if it passes about 3 s. The real picture replaces the placeholder.
  - **Outcome:** Playback continues at the target, or holds there paused if the viewer paused during the wait.
  - **Covered by:** R1–R3, R6–R10, R16–R19
- F2. Start a title
  - **Trigger:** The viewer presses Play, Resume or Start Over, or the next episode starts.
  - **Actors:** A1, A2, A3
  - **Steps:** The player opens at once on the artwork, or on the preview for a saved position. The spinner and stage line follow the same timing as F1.
  - **Outcome:** The first picture replaces the placeholder.
  - **Covered by:** R1, R3, R4, R6–R12
- F3. Quality or subtitle change
  - **Trigger:** The viewer picks a quality, or turns burned-in subtitles on or off.
  - **Actors:** A1, A2, A3
  - **Steps:** The current frame dims at once. The spinner and stage line follow the same timing as F1.
  - **Outcome:** Playback continues at the same position with the new choice.
  - **Covered by:** R1, R5, R7–R12
- F4. Stall during playback
  - **Trigger:** Playback runs out of media, for example when the encoder falls behind real time.
  - **Actors:** A2, A3
  - **Steps:** The current frame dims and the spinner and stage line follow the same timing as F1.
  - **Outcome:** Playback continues when media arrives, or the existing error appears.
  - **Covered by:** R5, R8–R11

### Acceptance Examples

- AE1. **Covers R8.** **Given** a skip that lands within 0.5 s, **when** the viewer skips, **then** no spinner appears and the picture continues at the target. Copy skips on the preview took 1.3 to 2.8 s on 2026-12-11, so they show the spinner; the owner kept the 0.5 s threshold on 2026-12-12.
- AE2. **Covers R9, R13, R14.** **Given** every video slot is held by another member's stream, **when** the viewer starts a movie, **then** the line says the video is starting until the server reports that no slot is free, about 5 s after the start, and from then on says the player is waiting for a free video slot, without naming the other member.
- AE3. **Covers R17.** **Given** a skip to 1:23:45 is still waiting, **when** the viewer presses the right arrow three times, **then** the time and preview move to 1:24:15, the waiting screen stays up without flicker, and no picture from 1:23:45 appears before playback starts at 1:24:15.
- AE4. **Covers R15.** **Given** a skip to 1:23:45 is waiting and its line names that request's stage, **when** the viewer skips to 0:40:00, **then** the line never shows the 1:23:45 request's stage again: it shows the line for 0:40:00 until a stage for the 0:40:00 request arrives.
- AE5. **Covers R6.** **Given** a disc title, which has no timeline preview, **when** the viewer skips, **then** the dimmed current frame and the spinner show during the wait.
- AE6. **Covers R4, R6.** **Given** a movie with a backdrop, **when** the viewer starts it from the beginning, **then** the backdrop shows until the first picture; **given** an episode with no still, **then** the screen is black with the spinner.
- AE7. **Covers R18.** **Given** a skip is waiting, **when** the viewer presses pause, **then** the picture at the target arrives paused.
- AE8. **Covers R10, R11.** **Given** a skip whose wait passes 30 s, **then** the line says the wait is taking longer than usual; **when** the skip's request then fails, **then** the existing error with Retry replaces the waiting screen.

### Success Criteria

- Browser checks confirm R1 for skips, starts and changes across copy and encode deliveries.
- Adding the waiting screen does not increase play-to-picture time, measured as `firstPlayingAfterLoadMs` before and after the change.
- In browser checks of a slot-busy start and a long 4K skip, the stage line matches the stage the server reports.
- In daily use, the owner no longer skips a second time for lack of feedback.

### Scope Boundaries

- Making the wait shorter: fewer preroll segments, carrying the cursor into admission, and other worker latency work belong to the movie transcode recovery plan and later latency plans.
- Keeping the current picture playing through a quality or subtitle change until the replacement is ready; it needs a second free video slot.
- Playing a skip into media the browser already holds without a server round trip; this is a question for the latency work.
- Stage text on the controlling screen when playback runs on another destination; that screen keeps its current status line for now.
- Determinate progress indicators, and long-wait actions such as switching to a lower quality or returning to the previous position.
- The music footer player, which has its own recovery text, and the startup of disc menus.
- Native iOS and Android apps and `ui/rn`; the preparation stage (R12) is available to native apps when they come.

#### Considered and not built

- A stage column on `transcode_runtime_state` written by the worker (KTD1). It adds fenced writes and an expiry for a dead worker. Build it if a stage must name a step that the runtime row and the published media cannot tell apart, such as copy-source verification as a line of its own.
- A start that returns at once with a waiting snapshot instead of blocking (KTD2). It changes the start protocol and the admission deadline. Revisit if the slot line, about 5 s after a start, proves too late in use.
- A push channel for the stage. The player already polls the stream signing answer every second, ahead of the 3 s text threshold. Revisit when a native app needs the stage without polling.
- The stage on the seek answer (`POST /api/transcode/sessions/{id}/position`). The next poll brings it within a second.
- A separate cause for a lost connection. A wait during a connection loss shows as a stall with the client's own line (KTD10). Revisit if viewers misread it.

#### Deferred to Follow-Up Work

- Remove the inert subtitle readiness gate in `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`: `$subtitleQueue` starts empty, only `pollSubtitles` reads it, and nothing ever adds to it, so the gate always passes. This plan does not touch the worker loop, and the movie transcode recovery plan's statement that readiness waits for subtitle extraction needs the same correction. U9 adds the item to `ROADMAP.md`.

<!-- ce-section: work-relationships -->
### How This Work Fits Together

This plan covers the player's feedback while it waits for the server. The breakdown below is the current understanding, not a committed roadmap.

- Faster seeks and starts
  - Can proceed independently of this plan.
  - Builds on the movie transcode recovery plan, whose browser checks remain open.
  - Still to decide: whether its measurements use the preparation stage (R12) to attribute delay.
- Seamless quality and subtitle switching
  - Depends on spare video slot capacity.
  - Still to decide whether to pursue it.
- Stage text on controlling screens and native apps
  - Depends on this plan's preparation stage (R12).

### Dependencies / Assumptions

- The owner approved changing the playback status contract on 2026-12-11; `AGENTS.md` requires that approval before an API or protocol contract changes.
- Timeline preview frames are 160 px wide; scaled to the picture area they read as a soft placeholder, the look the owner chose from a rough sketch.
- The player's 90 s start retry and its error stay as they are.

### Outstanding Questions

**Resolve Before Planning**

None.

**Resolved in Planning**

- The stage set beyond R13, including copy-source verification, subtitle preparation and disc titles: KTD1 and KTD2.
- How the stage reaches the player and how fresh it stays: KTD1, KTD3 and KTD4.
- The values of the 0.5 s, 3 s and 30 s thresholds: KTD8.
- How long media must run dry before a stall counts: KTD7.
- The spinner for a viewer who prefers reduced motion: KTD9.
- Whether a start requests the timeline preview early: KTD6.

### Sources / Research

- Design guide: `ui/DESIGN.md` Philosophy, Writing, Motion, and Loading states.
- [HIG archive: Loading](https://martin-juul.github.io/aslice/library/apple-macos-hig-2018/index.html#87965291866ac28be627cceec818cdaaa5904281abffd3f4645d3291f00493b5.html): "Provide instant acknowledgment of user interactions"; "Show content as soon as possible".
- [HIG archive: Progress Indicators](https://martin-juul.github.io/aslice/library/apple-macos-hig-2018/index.html#2b8b23591ffaccf871d62e10f97d1cf28c1e8a56c4034c8dc6e97b8fc3b66446.html): "Always report progress accurately"; "Keep indeterminate progress indicators moving"; labels end with an ellipsis.
- [HIG archive: Providing User Feedback](https://martin-juul.github.io/aslice/library/apple-macos-hig-2018/index.html#77e4edda7fd50428913babbd7b88220fc214134d7f545c34060a2959765d1f96.html): "Unobtrusively integrate status and other types of feedback into your interface."
- `STRATEGY.md` Key Metrics: play-to-picture time and `firstPlayingAfterLoadMs`.
- `ROADMAP.md` "Movie transcode recovery" and [the recovery plan](2026-11-29-2110-fix-movie-transcode-recovery-plan.md) for measured seek waits and the restart path.
- `CONCEPTS.md` entries Transcode execution generation, Ready runway, Media job slot and Transcode session share.
- Current player: `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx` (remote-only status text, pending seek, idle hiding), `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts` (player states and the seek chain), `ui/web/src/features/catalog/components/CinemaTimeline.tsx` (timeline preview), `ui/web/src/features/player/services/playback-start.ts` (90 s start retry).
- Server: `src/Transcode/Infrastructure/Preview/VideoTimelinePreview.php` (preview states, no disc preview), `src/Transcode/Interface/Resource/TranscodeSessionResource.php` (session states without a stage).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The server derives the stage when it answers, from state it already records.** (session-settled: user-approved — chosen over a stage column the worker writes: the derivation needs no migration, and a dead worker cannot leave a stale stage) `TranscodeStreamingService::getPlaybackState` already reads the job's `transcode_runtime_state` row and the primary job record. It computes the stage from that same read, so the stage always belongs to the generation and revision the answer carries (R15). The published presentation cannot tell starting from producing: it becomes readable only when the worker reports ready, after the cursor and the ready runway are covered. The job record can, because the worker writes it under the same ownership fence when it spawns a generation (its output directory) and as each segment is published (its completed segments). Ownership liveness comes from the lease, so an execution whose worker died reports no producing stage. The stage is a string-backed enum in `src/Transcode/Domain/ValueObject/`, reused in the OpenAPI schema as `ddd-ports.md` asks. The table in High-Level Technical Design gives the rules. The cost is that copy-source verification (about 2.2 s, copy deliveries only, once per execution) and process spawn show together as starting. Disc titles derive the same way, and their title mapping before the first publication shows as starting too.
- KTD2. **A start's slot wait rides the existing busy answer.** (session-settled: user-approved — chosen over a start that returns at once with a waiting snapshot: that changes the start protocol and the 5 s admission deadline) The start blocks in `TranscodeStartupWait::await` for up to the admission deadline and then answers 503 with `Retry-After: 2`. When the deadline passes with every video slot occupied, `error.details.preparationStage` names the slot wait. When a slot was free and no worker accepted, the answer carries no stage, so the line never claims a busy slot that was not busy (R14 and "report progress accurately"). The subtitle 503 keeps `reason: subtitle_preparation_pending` and adds the subtitle stage. A skip never waits for a slot, because `control()` keeps the running execution's owner.
- KTD3. **The stage travels as a nullable `preparationStage` field on the stream signing answer.** The player polls `POST /api/stream/sign` every second, so a stage reaches it well before the 3 s line (R9). The same array feeds `TranscodeSessionResource.playback`, which gives other clients and `app:transcode:session:show --json` the field without a second builder (R12). The seek answer and the live session channel do not carry it (see Scope Boundaries).
- KTD4. **One waiting value lives in `video-presentation-store`: the input begins it, the player hook joins and ends it, and the overlay reads only that.** Today the wait is spread over `pendingSeekPosition`, the `preparing` state, `restart` and the start retry loop, and the overlay's `playing` comes from the playback session, which stays true during a skip. A pure model module holds the cause (skip, start, change or stall), the target, the start time, the accepted stage and the placeholder picture. A seek or Play reaches the hook only after the session control round trip, so the overlay's `seekTo` and the detail page's Play begin or retarget the wait synchronously through a store action before they call `requestPlayback` (R1, R2). The hook joins that wait when the command arrives, begins the waits only it can see (a change, a stall), and ends them all. The wait is keyed to the viewer's request, not the transcode session: a retarget and each start retry keep the start time, so a burst of skips and a busy-slot retry loop each read as one wait (R17). `pendingSeekPosition` keeps its meaning, because episode autoplay in `VideoPlaybackRuntime.tsx` reads it.
- KTD5. **A wait ends when a frame from the target is on screen, playing or paused.** (session-settled: user-approved — chosen over ending on the server's `ready` or the `playing` event: the old generation can still read ready during a skip, and a paused skip never fires `playing`) The end signal is the first frame the element presents after the attach of the accepted generation at the target, from `requestVideoFrameCallback`, with `seeked` plus `readyState >= 2` at the target as the fallback. A sign answer counts toward the wait only when its generation is at least the accepted generation of the latest seek. `fail()` ends the wait in the same publish that sets the error (R11), and `ended` ends it at the exclusive end.
- KTD6. **The placeholder comes from the best source each cause has, and changes at most once.** A skip uses the timeline preview frame for the target, reusing the sprite blob and geometry that `useVideoPlaybackInformation` already loads, with the frame arithmetic moved out of `CinemaTimeline.tsx` into a shared helper. A start uses artwork passed with the play request, loaded through `useImageBlob`. A quality or subtitle change captures the current frame to a canvas at display size before `releaseAttachment` clears the picture. A stall, and a skip without a preview, dim the live element under a scrim. A start at a saved position begins on artwork and switches once to the preview frame if the sprite arrives during the wait. Prefetching the sprite from detail pages is not built: it costs a request on every page view for a placeholder that artwork already covers.
- KTD7. **A stall is a `waiting` event outside another wait that lasts 0.5 s with less than the recovery runway buffered.** The element fires `waiting` on its own seeks and source swaps, so a `waiting` during an active wait is ignored, and the 0.5 s persistence keeps a brief underrun from flashing the screen. The stall ends at `playing` or when the frame advances. A connection loss that drains the buffer shows as a stall.
- KTD8. **The thresholds are one constant set of 0.5 s, 3 s and 30 s, measured from the wait's start time.** Elapsed time comes from `performance.now()` minus the start time, so a throttled background tab shows the right step when it returns instead of replaying earlier ones. U1 and U9 measure copy and encode skips. The 10 copy skips U9 measured took 1.3 to 2.8 s, and clearing them would have moved the spinner to the 3 s line. The owner kept 0.5 s on 2026-12-12 (session-settled: user-approved — chosen over 1 s and 3 s: these skips are waits of seconds, and a 3 s threshold leaves every wait without motion until the line appears), and AE1 now names a skip that lands within 0.5 s.
- KTD9. **Under reduced motion the spinner stands still and the text keeps its timing.** (session-settled: user-approved — chosen over keeping the spinner moving as the HIG advises: the global reduced-motion rule in `GlobalStyles.tsx` and `TransferSpinner` already stop it) The rotation is linear like `TransferSpinner`. Its appearance and the placeholder fades are 120 ms or less with `ease-out`, per the Motion rules (R21).
- KTD10. **The player shows its own line until a stage for the latest request arrives.** At 3 s the player may have no stage yet: a start's sign request can still be blocked, and a skip's first poll may predate the new generation. The line then names what the player knows. A start reads as starting the video, a skip as preparing the video from the target time, a change as switching quality or preparing subtitles, and a stall as waiting for the server. A stage replaces the line only when KTD5's generation check accepts it. The exact copy lives in `player.waiting.*` and follows R20.
- KTD11. **The waiting screen renders only on the playing device, with one polite live region.** It renders while this tab is the active destination or the target of the transfer in progress (`targetIncarnationId`), because a start's wait happens before the transfer commits. Remote destinations keep `remotePlaybackStatus`. The status line is a `role="status"` element mounted with the wait, so screen readers hear each new text once (R22). The spinner is `aria-hidden`, and the placeholder image has empty alternative text. The region sits apart from the overlay's error alert, so the handoff to the error does not announce twice.
- KTD12. **Waiting strings live in `translation.json` under `player.waiting.*`.** `ui/DESIGN.md` Writing places the application's English strings there, and the `player` namespace already holds the player's notices.
- KTD13. **This tab's player confirms a seek once the server has accepted it, not once the target's picture is ready.** (session-settled: user-approved — chosen over confirming at the picture: a later skip or pause waited behind the first target, and a wait past the 20 s command lifetime went unanswered) The playback session coordinator sends one request at a time and holds each until the destination answers it, and the video adapter answers a seek only after `ready()`. A second skip or a pause during a wait therefore ran only after the first target played (R17, R18). The runner also drops a command when its 20 s lifetime ends, so a longer wait was never answered. In a transcode session, the adapter's seek now resolves once `/position` has answered and the hook has read back the accepted generation, and the runner answers `applied` with the target position. The waiting screen carries the rest of the wait, and a later failure reaches the viewer through the player's error path (R11). A seek in a file without a transcode session keeps waiting for the element, which seeks locally.

### High-Level Technical Design

A skip into media the server has not produced, across the player and the server:

```mermaid
sequenceDiagram
  participant V as Viewer
  participant O as Cinema overlay
  participant P as Presentation store
  participant H as Player hook
  participant S as Server
  V->>O: Arrow key or timeline
  O->>P: begin or retarget wait (skip, target, start time)
  P-->>O: time and preview frame move at once
  O->>S: session control seek
  S->>H: seek command
  H->>P: join the wait
  H->>S: POST position (seek)
  S-->>H: acceptedGeneration N
  H-->>S: seek command applied (KTD13)
  loop every second
    H->>S: POST stream/sign (refresh)
    S-->>H: generation, revision, ready, preparationStage
    H->>H: accept stage only if generation >= N
    H->>P: publish waiting with stage
  end
  H->>H: attach generation N, frame painted at target
  H->>P: waiting = null, picture plays
```

The waiting model's lifecycle:

```mermaid
stateDiagram-v2
  [*] --> Idle
  Idle --> Waiting: skip, start, change, or stall after 0.5 s
  Waiting --> Waiting: retarget or start retry (start time kept)
  Waiting --> Waiting: stage accepted for the latest request
  Waiting --> Idle: frame painted at target on accepted generation
  Waiting --> Idle: ended at exclusive end
  Waiting --> Failed: request fails
  Failed --> [*]: existing error with Retry
```

How the server derives the stage for the current generation:

| Runtime row and published media | `preparationStage` |
|---|---|
| Terminal or cancelled outcome, or the primary rendition covers the cursor (`ready`) | `null` |
| Non-terminal outcome with no live owner | waiting for a free video slot |
| Live owner, and the job record holds no segment of the current generation | starting |
| Live owner, and the job record holds segments of the current generation while the cursor is not covered, or a readable publication no longer covers the cursor | producing |
| 503 from a start whose deadline passed with every video slot occupied | waiting for a free video slot (in `error.details`) |
| 503 for a pending subtitle asset | preparing subtitles (in `error.details`) |

The second row is right only if a takeover of a dead execution passes through the same slot admission as a start (`MediaWorkerRunner::admit`); U2 verifies that before relying on it and reports starting otherwise.

### Risks

- `requestVideoFrameCallback` is missing in older browsers. The fallback in KTD5 covers them, and the browser checks run in Chromium and Firefox.
- A canvas capture of a 4K frame costs memory. KTD6 captures at display size and revokes the object URL when the wait ends.
- The sprite blob has `gcTime: 0` and loads with the overlay, so a start at a saved position usually opens on artwork. KTD6 accepts one switch to the preview frame.
- Another device controlling this tab sees a skip confirmed before its picture plays, so its status line shows the target time while this tab still waits. That device keeps `remotePlaybackStatus` and shows no waiting screen (KTD11).
- `useBaanderPlayer.ts` is about 2,900 lines with most of its state in closures. KTD4 keeps the new logic in a pure module so the hook change stays a thin wiring layer.

### System-Wide Impact

- **API contracts:** an additive nullable field on the stream signing answer and in `TranscodeSessionResource.playback`, and an additive key in two 503 answers' `error.details`. `openapi.json` and the generated client change with them. Native apps can read the field when they come. In the playback session protocol, a seek command's `applied` answer from a web video player now means the server accepted the seek, not that its picture is ready (KTD13); the message shapes do not change.
- **Admin and CLI parity:** `app:transcode:session:show` gains a row for the stage, and its operator-guide command page documents it. `--json` carries the field through the resource.
- **Persistence:** none. No schema change and no migration (KTD1).
- **Load:** the derivation reuses the rows `getPlaybackState` already reads. The occupancy query runs once per start whose admission deadline passes.

---

## Implementation Units

```mermaid
flowchart TB
  U1[U1 Timing baseline] --> U9
  U2[U2 Stage on the sign answer] --> U3[U3 Stage on busy answers]
  U2 --> U4[U4 Client contract]
  U3 --> U4
  U4 --> U5[U5 Waiting state in the hook]
  U5 --> U6[U6 Spinner and waiting text]
  U5 --> U7[U7 Waiting screen]
  U6 --> U7
  U5 --> U8[U8 Overlay opens at Play, with artwork]
  U8 --> U7
  U7 --> U9[U9 Browser checks and records]
```

### U1. Play-to-picture and skip timing measurement

- **Goal:** Measure `firstPlayingAfterLoadMs` and skip-to-picture time in the browser before the waiting screen lands, so the success criteria have a baseline.
- **Requirements:** Success Criteria (play-to-picture, R1 checks); `STRATEGY.md` Key Metrics.
- **Dependencies:** None.
- **Files:**
  - `ui/web/tests/e2e/playback-destinations/playback-timing.ts` (new measurement helper)
  - `ui/web/tests/e2e/playback-destinations/playback-timing.spec.ts` (new)
  - `ui/web/tests/e2e/playback-destinations/video-diagnostics.ts`
  - `ROADMAP.md`
- **Approach:**
  1. In the page, stamp the Play click with `performance.now()` and take the first `playing` event that `VideoDiagnostics` records: that difference is `firstPlayingAfterLoadMs`.
  2. For a skip, stamp the key press and take the first frame whose `requestVideoFrameCallback` media time lies at the target.
  3. Cover a copy delivery and an encode delivery, tag the tests `@firefox`, and run them on the preview before U5 lands.
  4. Record the numbers, browsers, fixture and commit in `ROADMAP.md`.
- **Patterns to follow:** `cinema-player.spec.ts` (`FixtureClient.start`, `VideoDiagnostics`). From past runs: navigate to `about:blank` before closing a page, because `browser.close()` sends no `pagehide`, and give long-wait fixtures `realtime` pacing after `fps` on every track.
- **Test scenarios:**
  - Start a copy fixture from its detail page: the spec reports `firstPlayingAfterLoadMs` as a positive number in both browsers.
  - Start an encode fixture: the same, recorded separately.
  - Skip 10 minutes ahead in each fixture: the spec reports skip-to-picture time, and the painted frame lies within one segment of the target.
- **Verification:** Both numbers appear for both deliveries in Chromium and Firefox on the preview, and the baseline is in `ROADMAP.md` before U5 is committed. This seam catches regressions in the whole start and skip path; it cannot tell which layer added time.

### U2. Preparation stage on the stream signing answer

- **Goal:** The stream signing answer and the session resource's `playback` object carry `preparationStage`, derived per KTD1.
- **Requirements:** R12, R13, R14, R15; KTD1, KTD3.
- **Dependencies:** None.
- **Files:**
  - `src/Transcode/Domain/ValueObject/PreparationStage.php` (new)
  - `src/Transcode/Infrastructure/Transcode/TranscodeStreamingService.php`
  - `src/Transcode/Interface/Controller/StreamSigningController.php` (OpenAPI schema of the 200 answer)
  - `src/Transcode/Interface/Console/TranscodeSessionShowCommand.php`
  - `docs-book/part-1-operator-guide/commands/app-transcode-session-show.md`
  - `openapi.json`
  - `CONCEPTS.md` (Preparation stage entry, final stage names)
  - `tests/Unit/Transcode/Infrastructure/Transcode/PreparationStageTest.php` (new)
  - `tests/Integration/OpenApiSpecTest.php`
  - `tests/Functional/Transcode/TranscodeSessionLimitResponseTest.php` or a sibling functional test for the sign answer
- **Approach:**
  1. Add the enum with the four stages from the High-Level Technical Design table, named in snake case.
  2. Compute the stage inside `getPlaybackState` from the runtime snapshot and the primary job record it already loads in `allowedJobs`: a job output directory for the current generation with completed segments above zero is producing, and anything earlier is starting. Keep `ready` and the signed rendition set on the existing readiness fence, and check that the job repository returns the current record rather than a cached one.
  3. Verify whether a dead execution's takeover goes through `MediaWorkerRunner::admit` before mapping "no live owner" to the slot wait.
  4. Type the field in the sign answer's schema with `enum: array_column(PreparationStage::cases(), 'value')` and `nullable: true`.
  5. Add a "Preparation stage" row to `session:show`, update its command page, and regenerate `openapi.json`.
- **Patterns to follow:** `SessionState` and `TranscodeStatus` for the enum; `.agents/rules/ddd-ports.md` for reusing backed enums in schemas; `.agents/rules/admin-cli-parity.md` for the command row and docs.
- **Test scenarios:**
  - A runtime row with a live owner whose job record holds no segment of the current generation answers `starting`.
  - An `accepted` runtime during a start, whose job record holds segments of the current generation, answers `producing` with `ready: false`.
  - A `ready` runtime with a null output directory after a seek, whose job record holds segments of the new generation, answers `producing`.
  - A readable publication that no longer covers the cursor during playback answers `producing`.
  - A publication that covers the cursor answers `ready: true` and a null stage.
  - Covers AE4. After a seek raises the generation, segments of the previous generation in the job record do not count, and the stage is `starting` until segments of the new generation exist.
  - A non-terminal row whose lease expired answers the slot wait, or `starting`, as step 3 decided.
  - Failed, refused and cancelled outcomes answer a null stage.
  - A copy-mode execution during source verification answers `starting`.
  - The OpenAPI spec lists the field as a nullable enum on `/api/stream/sign`.
  - `session:show` prints the row, and `--json` carries the field in `playback`.
- **Verification:** The unit, integration and functional tests pass. PHPStan and the import check pass on the changed files. The `openapi.json` diff adds only the new field.

### U3. Preparation stage on busy answers

- **Goal:** A start whose admission deadline passes with every video slot occupied, and a start waiting for a subtitle asset, name their stage in the 503 answer, per KTD2.
- **Requirements:** R9, R12, R13, R14; KTD2.
- **Dependencies:** U2.
- **Files:**
  - `src/Transcode/Application/Exception/TranscodeStartupUnavailableException.php`
  - `src/Transcode/Application/Service/TranscodeStartupWait.php`
  - `src/Transcode/Application/Port/TranscodeSessionSharePort.php` and `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php`, or the service that already counts slots
  - `src/Transcode/Interface/EventListener/TranscodeStartupUnavailableListener.php`
  - `src/Transcode/Interface/Controller/StreamSigningController.php` (503 description)
  - `tests/Unit/Transcode/Application/Service/TranscodeStartupWaitTest.php`
  - `tests/Integration/TranscodeStartupUnavailableTest.php`
- **Approach:**
  1. When the deadline passes, compare `occupiedVideoSlots()` with the video slot capacity. `TranscodeSessionShare` counts that capacity from the media worker profile; expose it rather than count again.
  2. Count after the start's own admissions are refused: `OCCUPIES_SLOT` counts a pending admission only until its deadline.
  3. Carry the stage on the exception only when every slot is occupied. A worker refusal (`ended`) carries none.
  4. The listener puts the stage in `error.details.preparationStage`. The subtitle answer keeps its `reason`, because `isTransientPlaybackStartFailure` and the subtitle retry key on it.
- **Patterns to follow:** The existing `reason` detail in `TranscodeStartupUnavailableListener`; the `ApiError` details shape.
- **Test scenarios:**
  - Covers AE2. The deadline passes while another user's executions fill every video slot: the 503 carries the slot stage, and its body names no other user, session or video.
  - The deadline passes with a free slot and no worker accepting: the 503 carries no stage.
  - A worker refuses the session: the 503 carries no stage.
  - A pending subtitle asset: the 503 keeps `reason: subtitle_preparation_pending`, adds the subtitle stage, and still sends `Retry-After: 2`.
  - The start's own expired admissions do not count toward occupied slots.
- **Verification:** The unit and integration tests pass, PHPStan and the import check pass on the changed files, and the 503 description in `openapi.json` names the detail.

### U4. Client contract for the stage

- **Goal:** The web client types carry `preparationStage`, and the start retry reports each busy answer's stage to the hook.
- **Requirements:** R9, R12, R15; KTD2, KTD3.
- **Dependencies:** U2, U3.
- **Files:**
  - `ui/web/src/shared/api-client/gen/endpoints/index.ts` (generated)
  - `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts` (`PlaybackSnapshot` interface)
  - `ui/web/src/features/player/services/playback-start.ts`
  - `ui/web/src/features/player/services/subtitle-preparation.ts`
  - `ui/web/src/features/player/services/__tests__/playback-start.test.ts`
  - `ui/web/src/features/catalog/hooks/__tests__/useBaanderPlayer.test.ts` (`signSnapshot` fixture)
- **Approach:**
  1. Regenerate the client from `openapi.json`.
  2. Add the field to the hand-typed `PlaybackSnapshot` and to the test fixture.
  3. Give `retryPlaybackStart` and `retrySubtitlePreparation` an optional observer that receives the stage from a transient failure's `error.details` before the retry pause.
- **Patterns to follow:** The existing `error.details.reason` reads in `playback-start.ts`.
- **Test scenarios:**
  - A 503 with the slot stage calls the observer with that stage, and the retry continues.
  - A 503 without a stage calls the observer with null.
  - A subtitle 503 reports the subtitle stage through the subtitle retry.
  - A non-transient failure throws without calling the observer.
- **Verification:** The service tests pass, and `yarn generate:check` shows no drift.

### U5. One waiting state in the player hook

- **Goal:** One `waiting` value in `video-presentation-store`, begun at input and joined and ended by the hook, per KTD4 and KTD5.
- **Requirements:** R1, R2, R5, R7, R11, R15, R17, R18, R23; KTD4, KTD5, KTD6, KTD7, KTD13.
- **Dependencies:** U4.
- **Files:**
  - `ui/web/src/features/catalog/hooks/playback-waiting.ts` (new pure model)
  - `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts`
  - `ui/web/src/features/catalog/stores/video-presentation-store.ts`
  - `ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx`
  - `ui/web/src/features/catalog/hooks/__tests__/playback-waiting.test.ts` (new)
  - `ui/web/src/features/catalog/hooks/__tests__/useBaanderPlayer.test.ts`
  - `docs-book/part-2-developer-guide/development/video-playback-controls.md`
- **Approach:**
  1. Write the model as pure functions: begin, retarget, accept a stage for a generation and revision, end. It holds no timers and reads no DOM.
  2. Add a store action that begins or retargets a skip or start wait with the requested target and the input time. U7 calls it from the overlay's `seekTo` and U8 from Play, before `requestPlayback`.
  3. Wire the hook:
     - `seek()` and `enqueueSeek` join the store's skip wait, or begin one when a command arrives without it, such as a seek from another device.
     - The start path joins the start wait that Play began.
     - `preparePresentationReplacement` begins a change, with the frame captured first.
     - The stall detector from KTD7 begins a stall.
  4. Accept stages from sign answers under KTD5's generation check, and from U4's observer during a start retry.
  5. End the wait on the painted frame, `ended`, `fail()` and teardown, per KTD5.
  6. Capture the change frame to a canvas at display size, publish it as an object URL, and revoke it when the wait ends. A failed capture leaves the picture empty, so R6's fallback applies.
  7. Publish the hook's part of `waiting` beside the existing fields in the `VideoPlaybackRuntime` publish effect.
  8. Resolve the seek action in a transcode session once its control is accepted, per KTD13: drop the wait for the media after the seek's reconciliation, and keep it for a file without a transcode session. Describe the new answer on the video playback controls page.
- **Execution note:** Write the model tests first; the hook wiring then only maps events onto a tested model.
- **Patterns to follow:** The hook test helpers `settleAttachment()` and the mutable `serverSnapshot` fixture; the `/position` mock that raises `generation`.
- **Test scenarios:**
  - The store action begins a skip wait with the target before any session answer, and three calls retarget it from the previous target, giving +30 s for three 10 s steps.
  - Covers AE3. Three seeks in quick succession give one wait with the last target and the first start time, and only the last target reaches `/position`.
  - Covers AE4. A sign answer carrying the 1:23:45 generation's stage, arriving after a retarget to 0:40:00, is ignored.
  - Covers AE7. Pause during a skip wait: the wait ends on the painted frame at the target with the element paused.
  - A skip whose frame is painted 250 ms after the input begins and ends a wait within that time.
  - A sign answer for the old generation with `ready: true` during a skip does not end the wait.
  - A quality change begins a change wait whose picture is the captured frame; when the capture throws, the picture is empty.
  - A start whose first attempt answers 503 with the slot stage holds that stage, and the retry keeps the start time.
  - A `waiting` event during a skip wait does not begin a stall; one that lasts 0.5 s with less than the recovery runway buffered does, and `playing` ends it.
  - `fail()` during a wait publishes `waiting: null` together with the error.
  - A seek command resolves, and the runner answers `applied` with the target position, once `/position` has answered with the new generation while the target's media is still missing.
  - A second seek command during a skip wait reaches the hook before the first target plays and retargets the wait.
  - A pause command during a skip wait is answered before the target plays, and the wait ends on a paused frame at the target.
  - A seek in a file without a transcode session still resolves only once the element is ready.
  - A seek to the exclusive end ends the wait at `ended`.
- **Verification:** The model and hook tests pass, the existing hook tests pass unchanged, and `pendingSeekPosition` behaves as before.

### U6. Spinner and waiting text

- **Goal:** A shared spinner and the text for the waiting line, per KTD9, KTD10 and KTD12.
- **Requirements:** R8, R9, R10, R14, R20, R21; KTD8, KTD9, KTD10, KTD12.
- **Dependencies:** U5 (the waiting value's type).
- **Files:**
  - `ui/web/src/shared/components/ui/spinner.tsx` (new)
  - `ui/web/src/shared/components/ui/index.ts`
  - `ui/web/src/shared/i18n/locales/en/translation.json`
  - `ui/web/src/features/catalog/components/playback-waiting-text.ts` (new)
  - `ui/web/src/shared/components/ui/__tests__/spinner.test.tsx` (new)
  - `ui/web/src/features/catalog/components/__tests__/playback-waiting-text.test.ts` (new)
- **Approach:**
  1. Build the spinner from the `TransferSpinner` pattern: `LoaderCircle`, linear rotation, a reduced-motion rule, `aria-hidden`.
  2. Write a pure selector from the waiting value and its elapsed time to the line: nothing before 3 s, the stage or KTD10's line from 3 s, the longer-than-usual line from 30 s.
  3. Format the target time as the overlay's `Readout` does.
- **Patterns to follow:** `TransferSpinner` in `PlaybackDestinationSelector.tsx`; the `player.*` keys read through `useTranslation`.
- **Test scenarios:**
  - Each stage maps to its line, and the slot line names no member.
  - Without an accepted stage, each cause maps to KTD10's line.
  - At 2.9 s there is no line, at 3 s there is one, and at 30 s the long-wait line replaces it.
  - Every line ends with the ellipsis character and has no exclamation mark.
  - The spinner renders `aria-hidden` and carries the reduced-motion rule.
- **Verification:** The tests pass, and `yarn typecheck` and `yarn lint` pass.

### U7. Waiting screen in the cinema overlay

- **Goal:** The overlay shows the placeholder, spinner and line from the published `waiting` value, per R1–R11, R16 and R19.
- **Requirements:** R1–R11, R16, R19, R21, R22, R23; KTD6, KTD8, KTD9, KTD11.
- **Dependencies:** U5, U6, U8.
- **Files:**
  - `ui/web/src/features/catalog/components/PlaybackWaitingScreen.tsx` (new)
  - `ui/web/src/features/catalog/components/timeline-preview-frame.ts` (new, frame arithmetic moved from `CinemaTimeline.tsx`)
  - `ui/web/src/features/catalog/components/CinemaTimeline.tsx`
  - `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx`
  - `ui/web/src/features/catalog/components/__tests__/PlaybackWaitingScreen.test.tsx` (new)
  - `ui/web/src/features/catalog/components/__tests__/MoviePlayerOverlay.test.tsx`
  - `ui/web/src/features/catalog/components/__tests__/CinemaTimeline.test.tsx`
- **Approach:**
  1. Render the screen inside `VideoContainer` as a `pointer-events: none` plane, like `PopupPlane`, so it stays inside the fullscreen element and leaves the controls usable (R16).
  2. Choose the picture per KTD6.
  3. Drive the steps from one timeout to the next threshold, recomputed from the start time on `visibilitychange` (KTD8).
  4. Add `&& !waiting` to the idle-hiding condition (R19).
  5. Call the store action from `seekTo` before `requestPlayback`, and let `displayedTime` and the seek buttons read the wait's target (R2).
  6. Render on the playing device as KTD11 defines it, and drop the screen when the error appears (R11).
- **Patterns to follow:** `PopupPlane` and the `[role='status']` style in `MoviePlayerOverlay.tsx`; the hoisted `playback` object in `MoviePlayerOverlay.test.tsx` gains `waiting`.
- **Test scenarios:**
  - An arrow press moves the time and the preview frame before the session control answers.
  - Covers AE1. A wait that ends at 250 ms never renders the spinner.
  - The spinner appears at 0.5 s, the line at 3 s, and the long-wait line at 30 s, under fake timers.
  - Covers AE5. A disc title skip, with the preview unavailable, shows the dimmed live frame and the spinner.
  - Covers AE6. A start from the beginning with a backdrop shows the backdrop; an episode without a still shows black with the spinner.
  - Covers AE8. A wait past 30 s shows the long-wait line, and a failure then removes the screen and shows the existing error, with no long-wait text announced after it.
  - Idle hiding does not hide the controls during a wait and starts after it ends.
  - A remote destination shows no waiting screen and keeps its status line, while a transfer to this tab shows it.
  - The live region announces each distinct text once, and a retarget with the same text does not announce again.
  - A tab that returns after 40 s shows the long-wait line at once.
  - The frame helper clamps a target past the sprite's last frame to that frame.
- **Verification:** The component tests pass, the existing overlay and timeline tests pass, and `yarn typecheck` and `yarn lint` pass.

### U8. Overlay opens at Play, with the start artwork

- **Goal:** Play opens the overlay at once and passes the title's artwork to it, per R1 and R4.
- **Requirements:** R1, R4, R6, F2; KTD4, KTD6.
- **Dependencies:** U5 (the store action).
- **Files:**
  - `ui/web/src/features/catalog/components/use-video-detail-playback.ts`
  - `ui/web/src/features/catalog/components/ActiveVideoOverlay.tsx`
  - `ui/web/src/features/catalog/pages/MovieDetailPage.tsx`
  - `ui/web/src/features/movies/components/MovieActionProvider.tsx`
  - `ui/web/src/features/tv/pages/TVDetailPage.tsx`
  - `ui/web/src/features/catalog/components/__tests__/use-video-detail-playback.test.ts`
- **Approach:**
  1. In `useVideoDetailPlayback.start`, call `setActive` and the store action that begins the start wait when Play is pressed, before `requestVideoPlayback` resolves. A failed or abandoned load closes the overlay through the existing play abandonment and reports its error.
  2. Add an optional artwork URL to `DetailPlaybackOptions` and pass it through to `MoviePlayerOverlay`.
  3. Movies pass `backdropUrl`, extras and disc titles pass their movie's backdrop, and episodes pass `stillUrl`.
  4. Check whether the movie list resource in `MovieActionProvider` carries a backdrop, and whether the next-episode path in `useEpisodeAutoplay` can reach the successor's still. Where neither exists, the start falls back to black (R6).
- **Patterns to follow:** `useImageBlob` for authenticated `/api` images.
- **Test scenarios:**
  - Play opens the overlay with a start wait while the load is still pending.
  - A failed load closes the overlay and reports the error.
  - Play from a movie's detail page passes its backdrop.
  - Play on an episode passes its still, and an episode without one passes nothing.
  - Play on an extra passes the movie's backdrop.
- **Verification:** The tests pass, and `yarn typecheck` passes.

### U9. Browser checks, calibration and records

- **Goal:** Chromium and Firefox checks of the waiting screen on the preview, the after-change timing against U1's baseline, calibrated thresholds, and the records `AGENTS.md` asks for.
- **Requirements:** R1, R8–R10, R13, R17, R18; Success Criteria; KTD8.
- **Dependencies:** U1–U8.
- **Files:**
  - `ui/web/tests/e2e/playback-destinations/playback-waiting.spec.ts` (new)
  - `ROADMAP.md`
  - `CONCEPTS.md` (Waiting screen entry)
- **Approach:**
  1. Tag every scenario `@firefox`.
  2. For a busy start, fill every video slot of the preview with fixture sessions of a second user, with the slot count read from the preview's media worker profile.
  3. For a long skip, use a fixture with `realtime` pacing so the wait passes 3 s.
  4. Assert each stage line against the stage in the sign answer that carries the current revision, not after a fixed sleep.
  5. Rerun U1's timing spec and compare it with the baseline.
  6. Run one manual skip on the preview against the 4K HEVC movie from the recovery plan, with the library mounted read-only.
  7. Record numbers and browsers in `ROADMAP.md`, and add the inert subtitle gate as an open item.
- **Patterns to follow:** `cinema-player.spec.ts`, `manual-quality.spec.ts`, and `movie-transcode-recovery.spec.ts` for fixtures and quality changes.
- **Test scenarios:**
  - A skip shows the moved time and the placeholder within 100 ms of the key press.
  - Covers AE1. A copy skip never shows the spinner element.
  - Covers AE2. A start with every slot busy shows the starting line, then the slot line after the first 503, matching that 503's stage.
  - Covers AE3. Three right-arrow presses during a wait play only the last target, and no painted frame comes from an earlier target.
  - Covers AE7. A pause during a wait yields a paused frame at the target.
  - A long skip shows the line that matches the server's stage for the current revision.
  - A skip whose wait passes 20 s ends at the target with no playback error, and the session reports the seek applied.
  - A quality change shows the dimmed captured frame until the new picture plays.
- **Verification:** The specs pass in both browsers on the preview, `firstPlayingAfterLoadMs` is not above the U1 baseline beyond run-to-run spread, and `ROADMAP.md` states the numbers with the commit and fixture.

---

## Verification Contract

| Check | Command | Units |
|---|---|---|
| Backend unit and rule suites | `bash scripts/test-backend-container.sh --testsuite Unit,StaticAnalysisRules` | U2, U3 |
| Backend integration and functional files | `bash scripts/test-functional-container.sh <test file>` | U2, U3 |
| PHPStan on changed PHP | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` | U2, U3 |
| Import check | `composer check:imports` | U2, U3 |
| OpenAPI export and client drift | `composer openapi`, then `yarn generate:check` in `ui/web` | U2, U3, U4 |
| Web unit and component tests | `yarn vitest run <files>` in `ui/web` | U4–U8 |
| Types and lint | `yarn typecheck` and `yarn lint` in `ui/web` | U4–U8 |
| Browser checks | `make preview-up`, then `E2E_BASE_URL=<make preview-url> yarn e2e:headless <spec>` in `ui/web`, Chromium and Firefox projects | U1, U9 |
| Full gate before completion | `make ci` | all |

The authoritative gates run in the CI image, as the testing guide in `docs-book/part-2-developer-guide/testing/README.md` states.

---

## Definition of Done

- Every unit meets its Verification line, and every requirement and acceptance example has a test or browser check that names it.
- The play-to-picture baseline from U1 and the after-change numbers from U9 are in `ROADMAP.md`, with the commit, fixture and browsers.
- `CONCEPTS.md` entries for Preparation stage and Waiting screen match the shipped stage names and behaviour.
- `ce-simplify-code` has run after the server units and after the client units, and `ce-code-review` has run on the feature with its justified findings applied.
- The diff holds no code from abandoned approaches.
- Each verified checkpoint is on `master` and pushed to `origin` and `baander-github`, and the CI runs are reported as started.
