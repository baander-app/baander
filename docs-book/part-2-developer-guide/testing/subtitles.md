# Subtitle qualification

A selected track is qualified when the viewer can read its expected mark at the
right source time. An active `TextTrack`, a successful asset request or a completed
encode proves only part of that path. Use the product caption menu, inspect the
composited picture and record the transport that actually played.

## Evidence available

The [subtitle fixtures](../../../tests/Fixtures/Transcode/Subtitles/README.md)
passed 32 authored/bitmap mask and timing samples with host FFmpeg 8.1.3 on
2026-11-29, plus missing-font and wrong-track negative controls. That result
qualifies the fixture content. The [existing lifecycle checks](playback-lifecycle.md)
cover TextTrack selection and continuity. The [adaptive checks](adaptive-playback.md)
cover signed embedded cue activity. The Cinema matrix supplies the corresponding viewer screenshots.

The final checkpoint on 2026-11-29 qualifies the [Cinema matrix](../../../ui/web/tests/e2e/playback-destinations/subtitle-qualification.spec.ts)
on Chromium 156.0.8078.4 and Firefox 157 for six formats on HLS, the same six on
DASH, and native text with an original MP4. Each engine also passed the separate
three-track sidecar flow. The authoritative result table, under "Playback
investigation and evidence limits" in `git show 7b91099f8:ROADMAP.md`, records
product and worker revisions, batch/rerun boundaries and retained raw
screenshots. Each engine passed 13 standard cases and one sidecar case across these runs.

The captures show readable cues with the ordinary paused controls and during
playback, plus Off, timed clearance and seek return. Full-player Normal/Large
captures supplement diagnostic picture crops. The [series choice spec](../../../ui/web/tests/e2e/playback-destinations/series-subtitle-choices.spec.ts)
passed separately on Chromium and Firefox for selection and persistence across episodes and
browser sessions. Browser-native
caption menus, Safari native HLS and all three physical receiver families remain
open. General DASH EOF and CMAF qualification are separate from these subtitle
results.

## Run the application matrix

Use the worktree's isolated preview and the [development environment guide](../getting-started/development-environment.md).
Install the repository's web dependencies and browser binaries, and make sure
the preview's independent media worker is available. The fixture executor runs
inside that preview, creates owned accounts and media, and removes them when each
case finishes. Do not target the persistent instance or an external installation.

```bash
make preview-up
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/playback-destinations/subtitle-qualification.spec.ts \
  --project=chromium

E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/playback-destinations/subtitle-qualification.spec.ts \
  --project=firefox
```

The fixture contains an eight-second flat blue movie. Cues run at source seconds
1–3 and 5–7. Each case selects through **Settings → Subtitles**, captures the
picture at second 2, checks clearance at second 4, then seeks back to second 2.
Off at the same source time provides the comparison image. The capture includes
native text and sibling libass overlays; drawing the video alone into a canvas
would omit those overlays. ASS must show the attached font's yellow staircase
and SSA its green staircase at the authored position. PGS must show the white
bitmap staircase and VobSub its cyan staircase. Check both the shape and the
track-specific color so another track cannot satisfy the comparison. The capture
hides player controls and changing clock labels while leaving subtitles visible.
Native text cases also compare size and background changes. See
[the pixel comparison helper](../../../ui/web/tests/e2e/playback-destinations/subtitle-pixels.ts)
for the masks and tolerances.

The `subtitle-*` and `appearance-*` images are diagnostic picture crops with
player chrome hidden by screenshot CSS. They isolate cue pixels but cannot prove
that a viewer can read them beside the actual controls. Keep the unmodified
`viewer-paused-with-controls` screenshot as well: the picture must fit between
the visible header and footer, with the cue unobscured. Compare initial Normal
with explicitly selected Normal before comparing Large. Use the same viewport,
DPR, decoded source time and video rectangle so a resized picture cannot satisfy
the font-size check. Retain the full-player Large capture alongside its diagnostic
crop; the latter alone cannot show whether controls obscure the larger text.

Keep the raw idle-playback cue and Off captures, too. `captureViewerFrame` adds no
screenshot CSS or animation override. The application must fade its own controls
before capture; record their computed opacities, the expanded picture rectangle,
playing state and actual source time. These viewer captures supplement the
isolated mask checks. They do not replace the separate native caption-menu gate.

For adaptive cases, the test restricts an already advertised transport to HLS or
DASH and records manifest and child responses. The direct MP4 case instead
requires the negotiated delivery kind to be `original`. A missing DASH capability
is a missing case, not a passing HLS substitute. Text cases compare producer IDs
before and after selection and require all observed video jobs to remain stream
copies; bitmap cases require an encode job with a selected subtitle. The native
SRT cases on HLS and DASH also switch to ASS and back. Keep `subtitle-on`, `subtitle-off` and
`subtitle-evidence` attachments with each result. The JSON records the engine,
transport, source sample times, pixel comparison, media responses, delivery
decisions, selected assets and producer inspections; it explicitly leaves native
caption chrome unqualified.

The [shared Playwright configuration](../../../ui/web/tests/e2e/playwright.config.ts)
runs this matrix in Chromium and Firefox; the subtitle cases carry the required
`@firefox` tag. Each engine discovers 13 matrix cases: six formats on each of
two adaptive transports and the direct MP4/SRT case. Run them separately and record actual passed, failed and skipped
counts. Test discovery alone does not qualify either engine. Safari needs a real
Safari run on macOS or iOS; Linux WebKit cannot close that checkpoint.

## Check indexed sidecars separately

The [sidecar spec](../../../ui/web/tests/e2e/playback-destinations/subtitle-sidecars.spec.ts)
adds one case per engine. It discovers the three adjacent SRT, WebVTT
and ASS variants from the fixture's filenames, checks their English language
metadata, and selects the ordinary, forced and SDH labels through the Cinema
menu. Run it separately from the 13-case matrix:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/playback-destinations/subtitle-sidecars.spec.ts \
  --project=chromium --project=firefox --workers=1
```

Each selected asset must use the sidecar's opaque `x` key, followed by 64 lowercase
hexadecimal characters. At source second 2 the native tracks show `SIDECAR SRT 1`
or `SIDECAR VTT 1`; the ASS sidecar shows an orange staircase. The test checks
visible pixels, the native cue words or ASS shape and color, and the matching
signed asset key. Selecting Off after each track must clear the picture. Retain
its `sidecar-choices` JSON and `sidecar-srt`, `sidecar-webvtt` and `sidecar-ass`
screenshots. Both engines passed this HLS sidecar case. The [series choice
spec](../../../ui/web/tests/e2e/playback-destinations/series-subtitle-choices.spec.ts)
checks remembered intent separately, as described below.

## Check encoded output independently

[SubtitleBurnInTest](../../../tests/Unit/Transcode/Infrastructure/FFmpeg/SubtitleBurnInTest.php)
runs the production segment encoder and decodes its MPD output back into frames.
Its current cases cover SubRip, attached-font ASS, PGS and VobSub, each at the
initial position, after a seek and with a one-second delay through the software
fallback for a hardware encoder profile. The suite checks visible differences
during a cue and clearance afterward. Run it in the CI image:

```bash
php scripts/test.php run backend --testsuite Unit --filter SubtitleBurnInTest
```

[StreamSubtitleMediaTest](../../../tests/Unit/Transcode/Infrastructure/FFmpeg/StreamSubtitleMediaTest.php)
measures where and how brightly a stream's subtitle is drawn. It covers SDR, HLG and PQ
films, pixels that are not square, a PGS canvas larger than the picture, a cue before the
first picture, a start 42 seconds into the film, and corrections of half a second either
way.

Keep the actual suite count with the tested revision. A passing encode/decode
case verifies FFmpeg output, not a browser renderer, receiver delivery or native
hardware compositing. The hardware-profile cases here exercise the permitted
software fallback.

## Complete the browser checks

For each engine and transport under qualification, keep the fixture identity,
source revision, selected track and stream index, browser/OS versions, and actual
manifest type alongside the screenshots or recording. Align samples to decoded
source time, accounting for a nonzero presentation origin. The timeline fixture
and its [inventory](../../../tests/Fixtures/Transcode/Subtitles/media/inventory.json)
provide the expected content and coordinates.

1. **Selection and appearance.** Select each supported format, then Off, through
   the product menu. Check cue entry, clearance and re-entry after seeking. For
   native text, change size and background and capture both results. For authored
   text, include a missing-font or wrong-track negative control that fails the
   expected glyph mask. Record any engine-specific raster tolerance.
2. **Continuity.** Pause inside a cue, seek with a nonzero origin, change subtitle
   timing, renew the playback grant, change quality, replay and leave the player.
   Check that only the current renderer remains visible and an older fetch or
   worker result cannot restore a cleared cue. Use the existing lifecycle and
   adaptive runners for their documented scenarios as well.
3. **Delivery cost.** Check original, compatible cached and stream-copy sources
   with client-rendered text, and a source that needs video encoding already.
   Record the producer operation and slot/session identity. Subtitle extraction
   alone is not a video encode. For bitmap or incapable-client fallback, inspect
   decoded encoded frames and correlate the selected subtitle, applied offset
   and video operation. Repeat with another track and Off to detect wrong cache
   reuse. Exercise saturation and cancellation without deleting source media.
4. **Remembered choices.** Choose English SDH in a series, reopen it in another
   authenticated device context, then play an episode with ordinary English only
   and one with SDH at a different stream index. Check the temporary substitution
   and restored SDH. Repeat with Off, another member, another series and a
   forced-only default with no matching forced track. Check saved intent as well
   as the effective selection. The movie-only matrix does not prove this flow.

Run the separate series choice spec on both engines:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/playback-destinations/series-subtitle-choices.spec.ts \
  --project=chromium --project=firefox
```

This adds one case per engine. It saves through the Cinema menu, opens a second
authenticated device context, verifies ordinary-English substitution and SDH
restoration at a different stream index, and checks explicit Off, another series,
another member and a missing forced track. Keep its
`series-subtitle-choice-evidence` JSON and screenshots. It checks the displayed
selection and saved/effective preference responses; it does not add a timed
subtitle-pixel assertion for those series steps.

On 2026-11-29, Chromium 156.0.8078.4 on Linux passed this case in 2.9 minutes
with the fresh-load correction in `32a3df050`. The run used the isolated preview,
the original-delivery TV fixture and the command above with `--project=chromium`,
`--workers=1 --retries=0 --trace=on`. It finished with one passed case and no
failed or skipped cases. Firefox 157 on Linux passed the same case in 2.3 minutes
at `15edf5157`. Both runs verified the choices below and cleaned up their fixtures
and browser devices.

| Step | Saved choice and version | Effective track | Result |
|---|---|---|---|
| Select English SDH in episode 1 | English SDH, version 1 | `s3` | Series choice saved through the Cinema menu |
| Open episode 2 in another authenticated browser context | English SDH, version 1 | `s2` | Ordinary English substituted without changing the choice |
| Open episode 3 with reordered streams | English SDH, version 1 | `s4` | SDH restored at its new stream index |
| Open another series | No series choice, version 0 | Off | The member's French default had no matching track |
| Save Off and reopen episode 1 in another browser context | Off, version 2 | Off | Explicit Off survived the new playback session |
| Open episode 1 as another member | No series choice, version 0 | `s2` | That member retained the source default |
| Enable forced-only for that member, then reopen episode 1 | No series choice, version 0 | Off | Both the preference API and player selected Off |

Each transition stopped through the Cinema Back button, recorded the stopped
snapshot, reloaded the page and waited for the server to release its active
incarnation before starting again. The assertions checked the menu label and
loaded, showing native track, or no showing track for Off. The format matrix checks timed cue pixels.

The run exposed a fresh-load defect: the preference API returned Off, but a new
Load for the stopped video inherited its previous subtitle. The correction
preserves selections for live continuation and explicit Load choices, while a
fresh Load after Stop or endpoint release resolves current preferences. The
[Session regression suite](../../../tests/Unit/Session/) passed 236 tests with
1,325 assertions, including [production-coordinator cases](../../../tests/Unit/Session/Application/Service/SubtitleCoordinationTest.php)
for stopped, released and live loads, explicit choices, Play and Seek.

The [operator subtitle guide](../../part-1-operator-guide/media/transcoding.md#subtitles)
describes filenames, defaults and rendering behavior. Backend checks for
inventory, authorization and preference persistence remain separate from visible
browser evidence; choose their runners from [Testing](README.md).

## Native caption menu and Safari

The shipped web app mounts a single [video playback runtime](../../../ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx). It requests coordinated playback, which disables the built-in video controls in [the player hook](../../../ui/web/src/features/catalog/hooks/useBaanderPlayer.ts). The Cinema overlay reparents that same player. On this route a viewer can use the Cinema caption menu. Qualification of the browser’s own menu requires a viewer-accessible native-controls path. Record
an actual gesture in the browser or operating system caption menu, select a native
text track, and capture its visible cue and subsequent Off result. Record which
control path and capture method were available. Setting `TextTrack.mode` from a
test script does not exercise that menu.

For Safari, record the Safari and OS versions and confirm that the video used
native HLS before repeating cue entry, clearance, seek and renewal. Capture the
whole composited player or use a screen recording when browser chrome cannot be
captured by the automation tool. If native menu interaction or visible output
cannot be captured, leave that case open and name the missing prerequisite.

## Physical receivers

Receiver delivery depends on the upstream grants, sender/receiver adapters,
companion, and pairing or Cast registration. When a route is absent, record the
missing route and stop that receiver's qualification. A capability-limited test
client can verify negotiation and stale-command handling, but cannot replace a
physical result. The [destination guide](playback-destinations.md) documents the
existing browser coordination checks.

The delivery request reports whether the receiver can render the selected track
in `subtitleRendererSupported`. Coordination stores one `subtitle-rendering`
capability for the entire endpoint. A receiver that can show WebVTT but cannot
render ASS must request burn-in for ASS. Leaving the endpoint capability unset
requests burn-in for each enabled track on that destination. Check the actual
video operation when exercising a partially capable receiver.
[Delivery request](../../../src/Media/Interface/Request/DeliveryRequest.php) ·
[Endpoint registration](../../../src/Session/Interface/Request/RegisterPlaybackEndpointRequest.php)

Run each of these routes independently against the isolated fixture instance:

| Route | Required physical output |
| --- | --- |
| iPhone/Safari → Apple TV | Burned-in selected cue visible on the AirPlay receiver |
| Supported Cast sender → Chromecast | Burned-in selected cue visible on the Chromecast receiver |
| Companion → DLNA renderer | Burned-in selected cue visible on the DLNA receiver |

Record sender and receiver models, software versions, adapter/companion version,
fixture and track identity, transcode/session identity, source origin and offset.
Film or capture the receiver picture during the cue, after clearance and after
seeking back. Correlate that picture with the actual burn-in execution, and check
handoff position and pause state. A sender screenshot, available Cast button or
successful FFmpeg invocation cannot close the receiver row. Close only the
receiver families with recorded visible output; leave unavailable hardware and
adapter dependencies open in the roadmap.

## Retain a result

Copy the relevant receipts out of temporary output before cleanup. A tracked
result needs the tested revision, command and environment, case counts, fixture
hash, selected track, engine/transport or physical route, timed visible evidence,
and the matching producer operation. Keep credentials and signed grants out of
published receipts. Record failures and missing cases beside passes so a
Chromium HLS result cannot be read as Safari, DASH or television qualification.
