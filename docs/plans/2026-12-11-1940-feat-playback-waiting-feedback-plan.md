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
- **Means.** A waiting screen in the player, plus a preparation stage that the server reports with each playback session.
- **Product authority.** On 2026-12-11 the owner chose waiting feedback as this plan's area, the four waiting moments, the waiting screen design, text-only long waits, and the preparation stage with the playback status contract change it needs. Faster transcoding and seamless quality switching are not active scope.
- **Open blockers.** None.

---

## Product Contract

### Summary

The web video player gets a waiting screen: what the player shows between a skip, start, quality or subtitle change, or stall and the picture that follows it. The playhead, time and a placeholder picture respond at once. A spinner follows after a moment. Once the wait runs long, a line of text names the server's preparation stage, the step the server has reached in producing media for the session. The server starts reporting that stage so any client can show it.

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
- **The waiting screen shows a placeholder of the target, then a spinner, then one line of text.** (session-settled: user-approved — chosen over a spinner on the last frame, a preview and spinner without text, and a determinate progress bar: the placeholder shows where playback is going at once, and most of today's wait happens before the server has media it could count as progress) Governs R3–R10.
- **Long waits get text only.** (session-settled: user-approved — chosen over offering a lower quality or a return to the previous position: skipping elsewhere, pausing and closing already let the viewer act, and the existing error covers failures) Governs R10, R11.
- **The server reports the preparation stage, so the text can say why a wait is long.** (session-settled: user-directed — chosen over a waiting screen built only from the player's own states: a stage such as a busy video slot tells the viewer why; the owner approved the playback status contract change this needs) Governs R9, R12–R15.
- **Controls stay usable during a wait, and the latest skip wins.** The owner skips again when nothing happens, so a second skip must retarget the wait, not be refused. Governs R16–R19.
- **The timing thresholds are starting values.** Planning calibrates them against measured waits so a sub-second copy seek never flashes a spinner. Governs R8–R10.

### Requirements

**Acknowledgement**

- R1. The player acknowledges every skip, start, and quality or subtitle change on screen within 100 ms of the input, without waiting for a server answer.
- R2. On a skip, the playhead and elapsed time move to the target at once and stay there for the whole wait.

**Picture area during a wait**

- R3. A skip, or a start at a saved position, shows the timeline preview frame for the target, softened so it reads as a placeholder.
- R4. A start from the beginning shows the title's artwork: a movie's backdrop or an episode's still.
- R5. A quality or subtitle change, or a stall, keeps the current frame, dimmed, because the position does not change.
- R6. When the preferred placeholder is missing, a skip falls back to the dimmed current frame and a start falls back to the artwork, then to black.
- R7. The real picture replaces the placeholder as soon as it plays.

**Indicator and text**

- R8. An indeterminate spinner appears over the placeholder once a wait passes about 0.5 s and keeps moving until the picture plays or the wait ends in an error.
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

- AE1. **Covers R8.** **Given** a copy delivery that lands a skip in about a quarter of a second, **when** the viewer skips, **then** no spinner appears and the picture continues at the target.
- AE2. **Covers R9, R13, R14.** **Given** every video slot is held by another member's stream, **when** the viewer starts a movie, **then** after about 3 s the line says the player is waiting for a free video slot and does not name the other member.
- AE3. **Covers R17.** **Given** a skip to 1:23:45 is still waiting, **when** the viewer presses the right arrow three times, **then** the time and preview move to 1:24:15, the waiting screen stays up without flicker, and no picture from 1:23:45 appears before playback starts at 1:24:15.
- AE4. **Covers R15.** **Given** a skip to 1:23:45 is waiting for a free video slot, **when** the viewer skips to 0:40:00 and that request starts producing media, **then** the line shows the stage of the 0:40:00 request, not the slot wait of the earlier one.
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

**Deferred to Planning**

- Which stages exist beyond R13, for example the copy path's source verification (about 2.2 s of hashing) and subtitle preparation, and how disc titles map onto them.
- How the stage reaches the player and how fresh it stays.
- The calibrated values for the 0.5 s, 3 s and 30 s thresholds, given that a 15-minute 4K skip takes about 20 s today.
- How long media must run dry before a stall counts, so a brief underrun does not flash the waiting screen.
- What the spinner does for a viewer who prefers reduced motion, given the HIG's advice to keep indicators moving.
- Whether a start should request the timeline preview early enough for R3 to find it ready.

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
