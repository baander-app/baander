# Video playback controls

This reference follows client controls through durable desired state, request receipts
and execution generations. It records the ordering and recovery rules needed when
changing the player or playback API. Operators should begin with
[Transcoding](../../part-1-operator-guide/media/transcoding.md) and
[video state](../../part-1-operator-guide/media/video-transcoding.md).

## Playback controls and generations

Pause, resume, seek, audio-profile changes, progress and cancellation update durable desired state synchronously. The transaction applies each change to sibling renditions of the same client session and video. Other clients' sessions remain independent, including clients signed in to the same account. Durable per-session/request receipts prevent a repeated request from applying again after an intervening control. Controls have ordered revisions; playback progress includes the currently attached generation and revision so an old player cannot overwrite a later seek. Cancellation is terminal.

Seeking while paused preserves the paused state.

Native seek events carry the generation captured when the media element was
attached. The server checks it under the existing playback locks and ignores an
old event without changing the generation, revision or desired position. An event
is old when the client has not seen the generation that the latest seek or
audio-profile change began (`requested_generation`). A worker's claim of that
request begins one more generation without a new request, so a client that saw
the request still seeks. Explicit
seek requests remain new user intent. Progress separately requires both the
current generation and revision; it cannot overwrite a later explicit seek.

### Seeks while a previous seek is pending

When another native seek arrives before the previous one finishes, the player keeps the latest queued target. Pause and resume commands retain their order. A following native seek normally uses the generation acknowledged by its predecessor. If a seek encounters a temporary network, timeout or server failure, the player may resend that exact request once with its original identity and generation.

A successful resend without an accepted generation requires a fresh authenticated read started after that response before the latest unsent target can use the canonical generation. A read after a timeout alone cannot establish that delivery has settled. A successful first response without an accepted generation still abandons the queued tail. Stale, terminal or unproven responses cannot continue the chain.

If both transport attempts fail, the player abandons the unsent tail and restores the current execution and cursor from fresh authenticated state, preserving pause intent. It sends no third copy. A new gesture immediately reserves its place in the control queue. Consecutive unsent seeks coalesce to the latest target, while pause and resume commands keep their order between seeks. Submission waits for a fresh authenticated generation and uses a new request identity.

This resend policy applies only to transient seek failures; pause, resume and progress retain their separate recovery rules.

Replacing the source, session or player component invalidates pending intent;
generation checks and the latest pause/resume intent still apply.

### When a seek is answered

In a transcode session, the player answers a seek command once the session has accepted
the seek and the player has read back the generation it accepted. The media at the
target may still be in production at that point. The answer reports the target as the
position, and the player attaches the new generation when signing reports it ready;
until the first frame at the target is on screen, the viewer sees the
[waiting screen](../../../CONCEPTS.md#waiting-screen). Without a transcode session the
media element seeks the file itself, so the player answers the seek only once the
element stands at the target.

A pause that arrives while the media at a seek's target is still in production goes to
the session with the target as its position and stops the media element at once. The
new generation then attaches paused instead of playing first. A play in that
window goes to the session in the same way, and the generation attaches playing.

### Which state the Play button shows

The film overlay's Play button follows the player of its own tab. The playback session
learns only from an acknowledgement or the next presence report whether that player
plays. When the browser pauses the element on its own, that report can be ten seconds
away. While the player prepares, waits or has yet to begin, the button shows the state
the session wants, so a press does what its label says. For a video on another
destination the button shows the state the session last observed.

### The operating system's media controls

Media keys, headset buttons and the browser's media panel reach the page through the
[Media Session API](https://developer.mozilla.org/en-US/docs/Web/API/Media_Session_API)
([`use-media-session.ts`](../../../ui/web/src/shared/hooks/use-media-session.ts)). While
this tab plays a film, the film holds these controls instead of the music queue: they show
its title, picture and position, and they pause, resume and skip it. A skip counts from
the position on screen, which during another skip is that skip's target. Previous starts
the film over. Next is withdrawn, because the music queue's next song would end the film.
During a watch party, the controls go to the party, with skips counted from its video.

### Progress, pause and resume after temporary failures

If a progress report fails because of a temporary network, timeout or server error,
the player keeps the media attachment, local position and play or pause intent. The next eligible report sends the current position rather than
replaying the failed update.

Temporary network, timeout or server failures during pause or resume preserve the
media and its current local position. The player keeps the requested status until
a fresh authenticated read can reconcile it with the server's accepted status;
newer local pause or resume intent takes precedence. Reconciliation changes only
play or pause status, without replaying the command, rewinding to an older server
position or submitting another seek. Initial signing failures and nontransient
control failures retain their existing handling.

A seek or recovered execution uses a new generation. The worker retires superseded work before acknowledging its effects. Manifests, init segments, media segments and subtitles carry that generation; stale files cannot satisfy current delivery requests.

Signing returns the current job, generation, revision, readiness, position and desired status. Once ready, it also returns `startTime` and source `duration`. A generation may begin at a nonzero source position. The player adds `startTime` to the media element's local clock for progress and subtracts it when restoring a source position. After a generation change it obtains the current signed manifest and restores position and paused state.

A player can be prepared at a cursor before its session has a duration, for example
when Play resumes a movie. It does not wait for media at zero. If the start has not
answered yet, the player seeks to the cursor as soon as it answers, as it does after an
expired session; if the start has answered without media, the player seeks at once. The
worker probes the source before its first encode. A seek that arrives during the probe
makes the first encode begin at the cursor, and one that arrives later restarts the
encode there. Either way the player attaches only at the cursor. Without a duration the
player cannot recognize a cursor at the source end, so a Play prepared there first
seeks to the end and then starts again at zero.

### Where a generation starts

An encode starts on the six-second segment grid. The worker first chooses a candidate
segment: the cursor's own segment when the cursor lies at least a second into it, and
the segment before otherwise. It then lists the source's video packets from the start
of the candidate to the cursor. If they show video at least once a second, the
generation starts at the candidate, and its first frame comes no more than a second
after its start. If the listing finds a gap, gives no answer within three seconds, or
does not run, the generation starts three segments before the cursor's segment, so that
a frame held from before the cursor is decoded. The listing runs when the source
averages at least one frame a second and either its container names its video end or
it is a DVD title, whose packets FFprobe lists from the title's time search. A copy
starts at the source keyframe at or before the cursor.

### Readiness and the quality ladder

Readiness requires a closed, available fragment at the desired playback cursor,
for running and paused sessions alike. Resuming a still-encoding rendition does
not bypass this check. A pause event caused by a media error does not persist a
new user pause.

A running generation at a cursor past zero is first reported ready only once it also
holds the [ready runway](../../../CONCEPTS.md#ready-runway): six seconds of published
media after the cursor, or the rest of the source. The player waits for that much
buffered media before it plays a restored encoded cursor. hls.js reads a growing
playlist again only a target duration after its first read, so a generation offered
with less would keep the player waiting for that second read, about six seconds later.
Copies follow the same rule; a copy reads its source in an initial burst. A paused
generation is ready at its cursor's fragment, so its encoder can pause without
publishing more.

The session's lowest tier alone decides readiness. Each other tier belongs to the signed rendition set only while it can keep up with playback. A tier that is still encoding joins once its published media leads the playback cursor by the join lead of 18 seconds, which is three segments, or reaches the end of the source. A finished tier joins at once.

A tier the player has attached stays while it leads the cursor by more than one segment, and is withdrawn when that lead has shrunk to 6 seconds, before the player reaches the end of what the tier published.

The player loads a new manifest whenever the set changes, which interrupts playback for a second or two. The two leads are two segments apart because the lead of an encoder running at playback speed swings by one segment with every publication; a single threshold would make such a tier leave and rejoin with each segment. A tier whose encoder runs slower than playback does not join while the cursor advances, so the movie plays in the lower tiers.

When the higher tiers of a movie do not appear, check the worker's encode speed for that tier before the player.

### Expired, failed and cancelled sessions

A refresh that names only ended sessions receives `410 Gone` with the reason. Sessions end as `expired` when [job cleanup](../../part-1-operator-guide/commands/app-transcode-job-cleanup.md) expired them as stale or removed their jobs. The player then starts new sessions and continues at its position, paused if it was paused. It does so again whenever sessions it has held expire.

Only when new sessions are reported ended before they answered a refresh or accepted a seek does the player show an error, so sessions that are gone at once cannot make it start in a loop. Sessions end as `failed` when an encode failed and as `cancelled` when they were cancelled on purpose. The player shows the error for both and starts nothing, so one failing encode is not restarted by every open tab and a cancellation is not undone.

A start that finds no capacity still receives `503` with `Retry-After`.

## Cinema controls and presentation choices

`MoviePlayerOverlay` presents a themed cinema console over the persistent
`VideoPlaybackRuntime`. Opening settings or chapters does not create another media
element. The console remains visible while paused, focused, showing a panel or
reporting an error; uninterrupted playback hides it after inactivity. Shared
controls retain keyboard labels and focus behavior. Fullscreen includes the
application document so portalled menus remain visible.

The persistent video host fills the available cinema area. The video scales within
those bounds while preserving its aspect ratio, leaving unused space when the
picture and player have different shapes. Display fit is independent of encoded
resolution: selecting a lower tier changes the decoded pixels, while the player
continues to fit the picture without cropping. Resizing and fullscreen use the
same containment behavior.

Quality selection uses delivery negotiation for original-file, copy, encoded and
native HLS playback. Auto keeps ordinary delivery selection and limits its
encoding ladder to the configured video encoder slots. A manual choice
requests the source quality or a supported resolution tier through `qualityTier`;
the source dimensions, quality policy and destination capabilities limit the
choices. The playback-information resource supplies these choices independently
of the current manifest: `source` first, then the tiers no taller than the source.
`QualityTier::framing()` stands a tier's frame upright for a source that shows
taller than wide, and the tier then fits a source at least as wide as it. The
probe's sample aspect ratio decides how the source shows, not its stored width and
height. A job records the frame its tier was started with, and reads it back.
A source with unknown dimensions has no manual choice and keeps Auto. A source
smaller than every tier still offers `source`, and no tier upscales.

`source` asks for the source's own frame: the original file, a copy, or an encode
at the source's coded size with its sample aspect ratio and no scale filter, in
that order. Delivery refuses it with `requested_quality_unavailable` for a
destination smaller than the source. It also refuses an encode that the worker's
encoder cannot take at the source frame, or that the quality policy does not qualify
through the reference tier: the smallest tier whose pixel count, raised by the
margin of `EncoderProfile::COMMON_FRAME` (4096x2304) over the 4K tier's 3840x2160,
covers the source's, or 12K, the tallest tier, for a larger source. Session creation and stream signing refuse such
a `source` encode by the same rule, with `422` and `requested_quality_unavailable`
rather than `503` with `Retry-After`. A video delivery decision carries `sourceQualityAvailable`, which
judges the same destination and selection at the source quality without starting
a copy. It is null where the decision ended before that judgement, such as for an
unavailable audio or subtitle selection. The player lists `source` only while the
latest judged decision reports it playable.

A compatible original or copy can satisfy a manual tier at the source height, or
at the source width when the tier stands upright.
Otherwise delivery reuses an exact completed presentation or admits the requested
encode tier alone. A source-quality request reuses only a completed source-quality
encode or a completed copy at the source frame. It does not substitute a smaller
cached rendition. The player
shows the pending request separately from the confirmed selection and current
output; failed admission does not confirm the requested quality. Transport and
volume commands continue through the listening session, and presentation settings
require the matching local video owner.

The playback-information API supplies scoped audio tracks, subtitle descriptions,
source chapters and preview state. The live-query coordinator samples this
information every five seconds while the player is visible; its dedicated sampled
descriptor covers preview changes that do not update catalog rows. Preview
preparation is queued through the
admitted media consumer. `VideoTimelinePreview` publishes a contact sheet only
after successful generation and source-identity verification; the HTTP image route
checks library scope again. A missing or failed preview leaves the seek slider
usable. The cache lives beneath `CONVERT_STORAGE_PATH`, shared by HTTP and workers.
`TimelinePreviewSheet` limits each sheet to 100 frames of 160×90 pixels, ten
columns and 4 MB. FFmpeg seeks to each frame, because decoding a film whole takes
minutes: a frame shows the middle of its part of the film, or, where a part is longer
than ten seconds or decoding up to its middle takes longer than three, the last keyframe
before that. HDR pictures are tone-mapped. A Dolby Vision film without an HDR10 base
layer (profile 5) keeps its false colours: libplacebo, which could correct them, took 4.5
seconds a frame on the CPU. One message works on a sheet for about five
seconds and then queues the rest behind the messages that wait for the same consumer,
such as a subtitle the viewer has just selected. A keyframe has 30 seconds and so has the
finished sheet, so the longest message can take about 70. A keyframe that runs out of time
ends the sheet without a retry. So does a film in which every seek ends at the first
picture, such as a cut-off AVI, whose index is missing. A viewer who opens the film five
minutes later asks for its sheet again.
`VideoTimelinePreview` retains at most 64
sheets and removes cached files older than one day. Preparation claims expire
after ten minutes, failed generation can retry after five minutes, and the queue
accepts at most 256 outstanding claims. Existing claims remain visible as pending
when that limit is reached.

### Audio tracks and timing

Audio choices use absolute source stream indexes. `DeliveryRequest` and signed
transcode admission carry the selected index and `audioOffsetMs`. A nonzero audio
offset selects encoded delivery. `PresentationSelection` and the encoding
fingerprint include that offset, preventing reuse of a differently corrected
presentation. Worker encoding attributes and manifest language come from the
selected source track.

Both timing controls accept integer milliseconds from −10000 to +10000. Earlier
and Later change the offset by 100 ms; Reset changes only that control to zero.
Positive values mean later audio or subtitles, and negative values mean earlier.
`SegmentEncoder` applies audio correction against the source clock, including
preceding audio needed after a seek, and retains endpoint padding and trimming.
The subtitle adapter applies each correction to saved original cue times and
reconciles cues that arrive later.

A text track inside a video is read out of the file when a player first selects it. A
worker reads only the subtitle blocks of a Matroska film whose
[cue index lists them](../contexts/transcode.md#ffmpeg), which takes seconds, and any other
film whole, which can take many minutes. Until the track is ready, its address answers `503`
with the reason `subtitle_preparation_pending`. The web player and the client core ask
again every second, and every five seconds after the first thirty waits, for as long as
the answer names that reason. Any other `503` is asked again up to 30 times and then
reported as a failure. After the third wait the player says that the subtitles are being
prepared. The film starts and plays on meanwhile, and the track appears when it is ready.
A stream with the track drawn into its picture cannot start before the track is there. It
waits in the stage `preparing_subtitles`, also without a limit, until the viewer chooses
another track or turns subtitles off.

The runtime keeps the source cursor and play/pause intent while replacing an
audio or quality presentation. Its reported source cursor uses the retained
position while the replacement resets the media element's clock. Both choices share the same transition revision,
so an older completion cannot overwrite newer intent. The UI distinguishes pending
and accepted settings. Selectors show the pending choice, allowing a return to
the accepted Auto or default audio setting while a replacement is being prepared.
Audio-track and timing changes retain the pending companion value; repeated
100 ms timing gestures accumulate against the pending offset.

Changes serialize cancellation and admission. Before starting a replacement or
recovering the accepted presentation, the runtime must successfully cancel any
session whose identifier it already holds. Copy negotiation returns that
identifier before signing, so even a replacement that fails during signing can
be cancelled. This ordering allows a single producer slot to serve successive
choices.

If cancellation fails, the player retains the accepted settings, source cursor
and play/pause intent. Its existing one-second poll queues another cancellation
attempt for the same session, with a five-second timeout for each request.
Admission waits for cancellation to succeed; newer intent or loss of playback
ownership prevents the old recovery from continuing. If preparation fails after
cancellation succeeds, recovery restarts the accepted presentation. A destination
handoff waits for pending presentation changes to settle and fails if cancellation
remains unconfirmed, so a late cancellation cannot overtake the handoff.

Settings survive seeks and attachment renewal for the same movie and reset when
a different movie is selected. Remote destinations keep transport controls;
presentation settings explain that they must be changed on the playing destination.

Back from the active local movie waits for admission already in flight and
cancels the presentation owned by that browser before it closes the player.
The cancellation asks the worker to release its slot. If cancellation fails,
the player stays open and Back retries the same session. Destination handoff
quiesces the source player so it can retain its presentation and cursor.

If a movie fails to start, open its player and use Back to close the failed
attempt. Reopen the movie and choose Play in the player to start a new attempt.

If a response is lost or the server returns an error after admission, the player
can close without receiving the allocated session identifier. The session can
remain until server expiry. Safe cleanup requires server-side reconciliation of
admission and cancellation. A successor page can use the same Playback
client-session identity, so cancelling the whole group can also cancel the
successor's presentation.
