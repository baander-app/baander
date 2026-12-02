# Baander roadmap

## Resume here

Choose work from the [retained plans](docs/plans/) and the open items below.
The [disc playback checkpoint](#disc-playback-checkpoint-2026-12-02-evening)
records the review fixes, the Source quality, disc extras and the remaining disc
work.
The [November backlog](#roadmap-open-items-2026-11-26) covers selected repairs.
[Movie transcode recovery](#movie-transcode-recovery) has open browser checks.
[Registry acceptance](#registry-release-acceptance) and
[application acceptance](#application-release-acceptance) describe the evidence
needed for release. [Deferred scope](#deferred-scope) records work the owner
has set aside.

The [testing guide](docs-book/part-2-developer-guide/testing/README.md) covers
verification, [CONCEPTS.md](CONCEPTS.md) defines project terms, and
[AGENTS.md](AGENTS.md) records standing decisions. The
[historical checkpoint](#completed-work-and-evidence) contains the full delivery
records and suite counts.

## Disc backup streaming and menus

Baander will render the authored DVD, HDMV and BD-J menus with its own navigation
adapter. VLC trials supply comparison captures. The built worker's package
inventory contained no VLC or libVLC packages. The Baander developer reviews
menu artwork, highlights and navigation in the browser preview before release.
[Implementation plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

### Trimmed Java runtime checkpoint (2026-12-02)

The worker image no longer installs Debian's JRE for BD-J menus. It carries a
Java 21 runtime linked from the seven modules libbluray's classes need, and a
BD-J session that shows nothing now leaves the runtime's error output in the
worker log. The remaining work of the evening checkpoint below still stands,
apart from its Java layer item.
[Plan](docs/plans/2026-12-02-1850-build-trimmed-bdj-java-runtime-plan.md) ·
[Menu runtime](packages/baander-disc-runtime/README.md) ·
[Notices](THIRD_PARTY.md)

| Commit | Change |
| --- | --- |
| `24edc6cc4` | A `builder-java-runtime` stage links `java.base`, `java.desktop`, `java.rmi` and `java.xml` with `jlink`. The worker copies the runtime to `/opt/baander/java` with libbluray's two Java archives and installs `libxi6`, `libxtst6`, `libasound2t64` and `libgif7`. `scripts/java-runtime-gate.sh` gates both stages. The menu runtime's Java home moves there and loses its `/etc/java-21-openjdk` read grant. |
| `057923f75` | `DiscMenuExecutor` logs one warning with the runtime's error output when a run of a BD-J disc ends without a failure and without a presentation, an overlay or a title. |
| `9e25412ba` | `THIRD_PARTY.md` names the linked runtime and its notice paths. |
| `bb26e8b5c` | Review fixes: the Makefile takes an optional `BLURAY_JAVA_HOME` for a BD-J check outside the worker image, and the gate names each unresolved module when the JVM resolves none. |

The lead ran these checks on worker images built with
`php scripts/build-application.php --target worker`. Each line names the commit
whose tree its image was built from. The branch was rebased onto `b6a5264d1`
before its last build. Lines that name `24edc6cc4` or `9e25412ba` ran on that
commit's tree before the rebase, which changed no file these commits touch.

- Gates. The link-stage gate reported 5 referenced modules linked and
  resolved (first build of the stage). The gate in the image reported 23 shared
  objects resolved and archives matching libbluray 1.3.4 (`bb26e8b5c`).
- `tests/bluray_fixture_check.py` passed HDMV, pop-up and BD-J from folders and
  images (`bb26e8b5c`, and before it `9e25412ba` and `24edc6cc4`). It ran in a
  throwaway image derived from the worker image, as www-data, read-only, without
  network or capabilities, with a fixture binary compiled from the same source.
  The same drive passed on the worker image of `27e663cf7` with Debian's runtime
  and that commit's source.
- The packaged inventory exited 0 with integrity passed (`9e25412ba`). The image
  holds 627 Debian packages, none of them an OpenJDK package or `libbluray-bdj`.
  Of 5,359 review gaps, 83 are files under `/opt/baander/java` and 2 are
  libbluray's archives: the linked runtime carries no build evidence.
- Sizes (`24edc6cc4`). The worker stage's layers come to 61.7 MB in the image
  history, against 257 MB before. Saved as layers they are 58.5 MiB against
  241.7 MiB uncompressed and 36.3 MiB against 79.5 MiB gzip-compressed.
- Start-up (`24edc6cc4`). The first BD-J overlay arrived after a median 0.596 s
  and 0.561 s (five runs, two rounds) on the linked runtime, and 0.617 s and
  0.563 s on Debian's.
- Module compression, the runtime alone: 54.3 MiB on disk and 33.6 MiB
  gzip-compressed at `zip-9`, which the image uses; 83.8 MiB and 27.1 MiB with
  an uncompressed module image.
- Negative controls. In a throwaway container with the same JDK, the gate named
  `java.rmi` for a runtime linked without it. The fixture drive still passed on
  that runtime, because the fixture's Xlet never uses the module. A runtime
  without `libawt_xawt.so` sent `ready` and nothing else, with the
  `UnsatisfiedLinkError` in its error output.
- `scripts/test-worker-production-container.sh` exited 0 (`24edc6cc4`). The new
  probe conditions threw on the worker image of `27e663cf7`.
- Tests: `packages/baander-images/tests` 96 tests, 396 assertions;
  `WorkerDrillTest` 16 tests, 71 assertions; the DiscMenu unit tests on host
  PHP 8.5.12, 98 tests, 368 assertions. PHPStan reported no errors through
  `make phpstan` on the three DiscMenu files and with `phpstan-tooling.neon` on
  the two tooling files. The import check found 0 of 3 files to fix and the
  tooling format check 0 of 2.
- Code review ran on the branch in its single-reviewer form and found two
  defects, both fixed in `bb26e8b5c`. In a throwaway container with the build
  packages and a linked runtime at another path, `make check` with
  `BLURAY_FIXTURES` and `BLURAY_JAVA_HOME` exited 0; without `BLURAY_JAVA_HOME`
  it failed at the BD-J drive.
- The link stage took 12.2 s for its packages and 7.3 s to link and gate,
  uncached, on the development host.

Workers reported, not rerun by the lead: the first two new DiscMenu tests
failing before the implementation, and mutation runs for the other three.

After the rebase the lead reran the image build, the gate in the image, the
fixture drive, the DiscMenu unit tests (98 tests, 369 assertions) and
`ApplicationBuildContractTest` (15 tests, 89 assertions), and nothing else. Not
run at all: the full tooling suite and `make ci`. No PHP process has read a
silent BD-J run from a real runtime. No real BD-J disc has run.

Open after this checkpoint:

1. **Two tooling tests fail on files this work does not touch.**
   `BuildInputsTest` reports the unpinned image in
   `tests/Fixtures/DiscMenus/browser/Dockerfile`, and `PythonBoundaryTest`
   reports eleven Python fixture files. Both sets were identical in `27e663cf7`.
2. **BD-J runs in no image build and no CI job.** The fixtures are untracked and
   need a host toolchain. The module gate is the only automated check on the
   runtime's contents.
3. **The linked runtime, the disc binaries and the project FFmpeg carry no build
   evidence.** Binding the runtime needs an evidence step that runs in the
   worker stage.
4. **libbluray is 1.3.4 from December 2022.** A worker compared upstream's later
   fixes with that source and reported 30 of 31 security-relevant fixes as
   missing, 25 of them in code the menu runtime reaches; the lead has not
   verified the report. Debian has patched none. A newer libbluray is also the
   precondition for any Java version after 21: the JDK removed the Security
   Manager call libbluray's start-up needs from Java 24 on.
5. **BD-J text falls back on font packages that no Dockerfile line declares.**

### Disc playback checkpoint (2026-12-02, evening)

Master `f924df915` applies the code review of the disc work and adds the
playback choices around it: exact DVD entry points, disc subtitles, Blu-ray
menus in the application, live updates for the disc tables, cleanup of streams
whose viewer has left, a Source quality, and a disc's other titles as extras.
This list of remaining work replaces the list in the morning checkpoint below.
[Concepts](CONCEPTS.md#bonus-disc) ·
[Video transcoding](docs-book/part-1-operator-guide/media/video-transcoding.md)

| Commit | Change |
| --- | --- |
| `f5c3df516` | The menu runtime reports DVD times on the presentation timeline (NTSC times scaled by 1001/1000). `ended` and an expired timed still send `navigate` with reasons `ended` and `still`; cells after a settled loop are emitted once; a key that selects an auto-action button follows libdvdnav's jump. |
| `5ce0cb10e` | The metadata reader counts an NTSC frame as 3003 ticks (Disc 1 chapter 17 at 3,823.486333 s) and emits DVD entry points; the encoder enters at the latest entry point before the start and trims the lead. A DVD title shorter than 1 s is bound without ffprobe. |
| `b91e1e6fc` | Stream preparation has its own 120 s lifetime, and failed starts are released. |
| `3c5d70d40` | A menu session in `content` gives its video slot back over the fd 4 slot channel. Blu-ray menus and pop-ups run in the application. Lease, Range, malformed-message and remux fixes land with the coverage worker's tests. |
| `094d34682` | Capture triggers publish `library_disc_backups` and `video_disc_titles` changes to the library's members. |
| `d8a9a0a64` | A copy source is verified in 1 MiB reads; each start logs its timings. |
| `3934394be`, `947bd71b7` | `make ci` starts the database lanes first and shows their progress; the coverage run's default budget is 5,400 s. |
| `d017c0d28` | Disc titles list their subtitle tracks and burn them in. |
| `bfdd690f2` | The probe marks each DVD title `linear`; a disc's feature is its longest linear title (Disc 2: title 7, not the gallery title 34). |
| `069addd71`, `80d6daf96` | A stream ends when its viewer's tab is gone: a keepalive DELETE on `pagehide`, 60 s presence expiry checked every minute, and an hourly job cleanup. `80d6daf96` restores the applied migration `Version20261201210000` and keys menu sessions by player in a forward migration. |
| `3e18f4127`, `54709e18c`, `a987fe915`, `a549347e2`, `2e50c0d83`, `a67bba24b` | Review fixes: title and menu reads stay correct after ends, failures and reopening; Blu-ray menu cells encode; the overlay action route is classified; orphaned menu files are swept; disc folders with members that escape the library are refused and the BD-J runtime is hardened; a menu counts as a video session in `sessions_per_user` and closes after 10 idle minutes; discs show why they need encoding; a menu session stays 5 minutes after its title's player closes; fewer automatic tiers start beside the player's own menu. |
| `a0981b21e` | Every tier no taller than the source is offered, and Auto includes 480p for 480–719-line sources. |
| `0b635e296` | A Source quality plays the original file, a stream copy, or an encode at the source frame, and is offered only when the destination can play it (`sourceQualityAvailable`). |
| `27e663cf7` | The stale-session sweep reads in a fixed number of statements; unchanged disc backups are no longer rewritten on every scan. |
| `f924df915` | A disc's other linear titles of 30 s or more, in whole seconds, are extras; a [bonus disc](CONCEPTS.md#bonus-disc) adds only extras; a menu-started extra plays as that extra; disc title ingest no longer reads per title. |
| `5b2f5cb26`, `93f756c48` | `AGENTS.md` and `STRATEGY.md` describe the project as it works today. |

The lead ran these checks; each commit message gives the scope of its runs:

- Runtime: `make check` passed the probe, confinement, menu and Blu-ray checks on
  the trees of `f5c3df516` and `a987fe915`, and `tests/bluray_fixture_check.py`
  passed the HDMV, pop-up and BD-J fixtures from folders and images. On Harry
  Potter Disc 1 the menu binary reached title 1 chapter 17 at 3,823.486333 s,
  and `menu root 1 3903.9` with Enter resumed at 3,904.5006 s.
- Probe: Disc 1 title 1 has 323 entry points. On Disc 2, 16 titles are
  non-linear, title 34 among them, and the longest linear title is title 7 at
  984.450133 s.
- Backend: on the tree of `f5c3df516` to `3c5d70d40` the focused unit run passed
  4,061 ordinary and 308 native tests and the database run 128 and 207. Later
  batches passed the runs in their commit messages; the largest were 3,558 and
  220 unit tests (`0b635e296`) and 2,090, 155, 36 and 13 (`27e663cf7`). PHPStan,
  Deptrac and the import check were clean on each batch, apart from one PHPStan
  error in `AdminUserLibraryAccessController.php`, a file no commit here touches.
- Web: the affected feature tests passed with typecheck and ESLint, for example
  1,680 on `3c5d70d40`, 1,436 on `0b635e296` and 1,112 on `f924df915`.
- Preview on `80d6daf96`: a headless Play of *Kampen Om Næsbygaard* reached
  playing after 24.7 s under build load.

Workers reported, not rerun by the lead: the sweep went from 56 statements with
6 kept sessions and 216 with 36 to 25 and 25; a repeat disc ingest from 30
statements at 6 titles and 78 at 30 to 19 at both; a Source encode of Disc 1
title 1 at 720×480 with SAR 8:9.

Owner decisions on 2026-12-02 (afternoon and evening): a disc menu counts as a
video session; an idle menu closes after 10 minutes; a disc folder with members
outside the library is refused; the runtime gets the three proposed limits; a
disc's other titles are extras of at least 30 seconds, and the menu plays them
as extras; a disc whose feature is under half the movie's longest version is a
bonus disc; a remux-only server accepts discs and shows why they need encoding;
a menu session stays briefly after its player closes; a low session limit starts
fewer tiers instead of refusing; Auto includes 480p; Source is offered whenever
the client can play it; Blu-ray direct stream is a follow-up. The lead chose to
round the 30-second minimum to whole seconds (Disc 2 title 5 runs 29.997 s) and
to hide disc extras on remux-only servers.

Remaining work:

1. **Browser checks.** Extras, menu-started extras, the bonus disc, the Source
   quality, the 5-minute session after close and Blu-ray pop-ups are verified by
   tests only. A playback of Harry Potter stalled once at 0:29 while builds held
   the host's load at 31–37; it has not been retested at normal load.
2. **Blu-ray.** No real Blu-ray disc has run. The Java layer is trimmed: see
   the trimmed Java runtime checkpoint above.
3. **Blu-ray direct stream.** Disc titles are always encoded. A Blu-ray title
   usually carries H.264 video that a copy presentation could pass through; the
   copy path refuses disc titles in `CopyPresentationService`,
   `CopySegmentArguments` and `TranscodeSessionSubscriber`, and lifting that
   needs the copy keyframe listing and seek on the `bluray:` input.
4. **Quality tiers above 4K.** 6K, 8K, 10K and 12K tiers with one tier list are
   in progress.
5. **CI on master.** Every completed GitHub `CI` run on master since 2026-12-01
   has failed; run 46915910991 on `5b2f5cb26` failed seven steps, among them
   PHPUnit with coverage. The `Public website` workflow has failed since
   `4cb7f81d4` on the equalizer page's font-swap check. A fix is in progress.
6. **Review follow-ups.** The orphaned-menu sweep runs inside the transcode cache
   sweep, which has no default schedule; the total Blu-ray scratch size has no
   bound; a symlink swapped in between the scanner's check and FFmpeg's open
   still escapes without Landlock in the execution daemon; the transcode
   session-create endpoint does not accept `source`; hardware encoder chains for
   a Source encode, which has no scale filter, are not verified. The review did
   not read the `PlaybackStore` prepare-lifetime changes in depth or the bodies
   of `menu.cpp`, `bluray_menu.cpp` and `probe.c`.
7. **Scale.** The stale-session sweep still loads every active session each
   minute, and finished presentations never leave that set. A disc title whose
   probe keeps failing is probed and written again on every scan. Discs of one
   movie in different folders are judged without the other backup's folder lock.
8. **Menu startup.** The first menu frame still waits for each presentation's
   encode.
9. **Coverage.** The worker job test has no real-runtime case: the CI image has
   neither the runtime nor the DVD fixture tools.
10. **Commit claims guard.** It judges a check by its latest run and cannot tell
    a stale run or a different artifact.

### Disc menu checkpoint (2026-12-02)

Master `c2d3acbbf` adds Blu-ray menu navigation to the runtime, the DVD
resume, end-of-title, timed-still and action-colour behaviours, one menu
session per player with state pushed over the WebSocket, and the published
FFmpeg image with disc inputs. This list of remaining work replaces the list in
the 2026-12-01 checkpoint below.
[Menu runtime](packages/baander-disc-runtime/README.md) ·
[Concepts](CONCEPTS.md#disc-menu-session)

| Commit | Change |
| --- | --- |
| `6651f3146` | Pins `ffmpeg-baander-static@sha256:615f852c2d7d…` (GitHub run 46726008188, built from `97d89f472`) and gates the runtime image on the disc list. The gate accepts `bsf` and `muxer` entries; the base list names the `noise` filter and `framecrc` muxer of the copy keyframe listing. |
| `67deee4e5` | The Transcode page and the threat model describe the stream-copied keyframe listing (about 58 bytes per keyframe, some 18,000 keyframes within the output bound). |
| `3b137dc5d` | Sessions keyed by member and playback client; `disc_menu.watch`/`state`/`unwatch` over the WebSocket with HTTP fallback; `content` status keeps the runtime; menu call from the viewer's position and `ended` input; audio choice applied to playback; action image and `stillSeconds` in the adapter and overlay. |
| `7b4499aab` | DVD: `menu KIND TITLE SECONDS`, `ended TITLE`, timed stills, action-colour PNGs, strict command parser. Blu-ray: `baander-disc-menu bluray …` for HDMV and BD-J with pop-up support; the worker image installs `libbluray-bdj` and `openjdk-21-jre`. |

The lead ran these checks:

- The capability gate on the pinned image passed the base list (50
  capabilities) and the disc list (5); a list with an absent filter and muxer
  failed. `ImageCatalogTest` passed 5 tests, `ToolingSourcePolicyTest` 46.
- On the merged tree of `3b137dc5d` and `7b4499aab`: the focused unit run
  (Transcode, Catalog, live-update capture, WebSocket controller, mutation route
  inventory) passed 3,042 ordinary and 279 native tests;
  `DiscMenuControllerTest`, `DiscMenuSessionStoreTest`,
  `InitialSchemaMigrationTest` and `DiscTitleBindingTest` passed 24 and 60; the
  web catalog and live-update coverage tests passed 728; typecheck, ESLint on
  the changed web files, PHPStan on the changed PHP files, Deptrac (0
  violations) and the import check passed; a fresh OpenAPI export equalled
  `openapi.json`.
- Runtime, built in a trixie container: `make check` passed the confinement,
  DVD menu and Blu-ray menu checks. `tests/bluray_fixture_check.py` passed the
  synthetic HDMV, pop-up and BD-J backups from folders and images inside
  `baander-worker:bluray-menu`, as www-data, read-only, without network. On
  Harry Potter Disc 1 the merged binary reached title 1 chapter 17 by keys at
  3,819.666667 s, resumed at 3,900.6 s after `menu root 1 3900` and Enter, and
  ignored `ended 2`.

Workers reported, not rerun by the lead: a worker image built from the Blu-ray
tree, with no VLC packages and a 257 MB Java layer; mutation runs that failed
the DVD (8) and Blu-ray (3) checks; Disc 1 runs of the end-of-title path
(title 1's post commands lead to the Special Features menu) and a 5 s timed
still; a store-level timing harness in which key to new state fell from a
161.6 ms mean with 250 ms polling to 48.0 ms with the 50 ms relay.

Owner decisions on 2026-12-02: DVD seeks anchor at cell starts; BD-J ships
with the full Java runtime and a later trim; a parked menu runtime releases its
video slot while the title plays; `make ci` starts the database lanes alongside
the other lanes.

Remaining work:

1. **DVD timeline.** A worker found two causes of the 0.56 s offset: FFmpeg's
   dvdvideo seek labels the keyframe it lands on with the requested time (3.2 s
   off at 3,798 s), and the metadata reader counted NTSC frames as 1/30 s
   (chapter 17 is at 3,823.486333 s, not 3,819.673333 s). Its fix, entering at
   the chapter start and trimming, measured +4.5 ms at chapter 17 but slows the
   first segment; cell-start anchoring is in progress and not merged. The menu
   runtime still reports libdvdnav's 1/30 s times.
2. **Menu behaviour.** Subtitle choices have no effect: disc titles list no
   subtitle tracks, because subtitle extraction and burn-in open the source as a
   file. Auto-action buttons, a dropped-cells case when a short title returns to
   a settled loop, and `navigate` reasons after `ended` and a timed still are
   open in the runtime.
3. **Sessions.** Releasing the slot of a parked runtime, failing sessions whose
   worker died, symmetric lease checks, a progress deadline for a stalled
   runtime message, Range responses under Swoole (a plain `BinaryFileResponse`
   sends the whole file) and refusing menus in remux deployments are open.
   Startup to the first menu frame still waits for each presentation's encode.
4. **Blu-ray in the application.** The PHP adapter does not start the Blu-ray
   runtime, lift the DVD-only gates, or carry pop-ups; no real Blu-ray disc has
   run. Trim the 257 MB Java layer.
5. **Coverage.** Tests for lease expiry, claim races, malformed runtime
   messages, runner scheduling, Range requests and the worker job exist in a
   worker tree and await the session changes. The worker job test cannot run
   the real runtime: the CI image has neither the runtime nor the DVD fixture
   tools.
6. **Live updates.** `library_disc_backups` and `video_disc_titles` are still
   excluded from capture; work is in progress.
7. **Disc 2.** Title 19 is a 0.5 s padding title (one frame, no audio); a fix
   that binds such titles without probing is not merged. FFmpeg stops title 34,
   the placed feature, at 74.1 s, where its cell 3 jumps back to cell 2.
8. **Copy playback from the start.** The browser retest of *Kampen Om
   Næsbygaard* after `bf8f7324b` and the cleanup of leaked transcode sessions
   are open.
9. **CI on master.** A worker found that the database lanes did not hang: with
   coverage they need about 80–85 minutes against the 3,600 s budget, and
   `--no-progress` hid their progress. A no-coverage run of both lanes ended
   with 7 failures (three preference controllers now answer 204, and a
   filmography page makes 7 queries); fixes and the concurrent lanes are in
   progress. `baander-database:latest` does not exist on this host.
10. **Commit claims guard.** It judges a check by its latest run and cannot tell
    a stale run or a different artifact.
11. **Code review** of the disc work has not run.
12. **Blu-ray direct stream.** Disc titles are always encoded today, so a disc
    version offers no source-quality or copy option. A DVD title cannot change
    that: browsers decode neither its MPEG-2 video nor its AC-3 audio. A Blu-ray
    title usually carries H.264 video, which a copy presentation could pass
    through with only the audio converted. The copy path refuses disc titles in
    `CopyPresentationService`, `CopySegmentArguments` and
    `TranscodeSessionSubscriber`; lifting that for Blu-ray needs the copy
    keyframe listing and seek on the `bluray:` input. Requested by the owner on
    2026-12-02 as a follow-up.

### Disc menu preview checkpoint (2026-12-01, evening)

Master `6c4a1ee6c` carries the first interactive DVD menu. Movie Details offers
**Disc menu** for a DVD version. The menu plays in the web player from a private
session that a media worker runs, and an authored title choice starts ordinary
playback of the bound title at its chapter start.
[Menu runtime](packages/baander-disc-runtime/README.md) ·
[Concepts](CONCEPTS.md#disc-title-binding) ·
[Plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

The lead ran these checks itself:

- The FFmpeg image `baander-ffmpeg:disc-title-check` passed its base gate (48
  capabilities) and disc gate (4). The selected-title script passed on the
  synthetic HDMV folder and ISO. On Harry Potter Disc 1, seeking title 1 to
  3,819.673333 s and opening chapter 17 directly gave the same first frame.
- `make check` in `packages/baander-disc-runtime` passed its probe, confinement
  and menu checks; a colour-nibble mutation failed the menu checks. On Disc 1 the
  runtime reached title 1 chapter 17 by keys (Down, Down, Enter, Enter, Right,
  Enter) and by pointer, and Languages → Español reported subtitle stream 1
  (`es`). The synthetic DVD fixture gave identical cells and overlays from its
  folder and ISO.
- A worker image built from `d1e57df53` with the Dockerfile change passed its base
  capability gate and has no VLC packages. Its own runtime binary refused to start
  under a PHP parent running as PID 1. With the fixed binary bind-mounted over it,
  PHP as www-data on a read-only root without capabilities or network drove Disc 1
  to chapter 17.
- Focused functional and integration runs on `96f3c08f4` passed 79 tests. The
  Unit suite passed 11,677 tests on `96f3c08f4` and 11,719 tests on the tree of
  `97d89f472`. On that tree Deptrac reported 0 violations, the import check
  found nothing to fix, and PHPStan passed on the 95 changed `src/` files.
  The full `make ci` has not run.
- Web: the disc menu overlay and live-update coverage passed 36 tests, Movie
  Details and TV 11, and MovieMetadata 1; typecheck and ESLint passed.
- In the preview built from `07eddc47e` (same tree as `97d89f472`), the rescan
  bound Disc 1's 6 titles, all probed, and 83 Disc 2 titles, 82 probed. A
  headless Chromium run opened Disc menu, played the warning and intro, skipped
  to the main menu and sent the six keys. Each key showed its new highlight in
  330–360 ms, most of it the overlay's 250 ms poll. The handoff came 319 ms
  after the last Enter and loaded the feature at 3,819.673333 s. The player
  started after 17 s, with two `503` startup retries on the master playlist, and
  played 5.1 s continuously at 640×480. Against a reference decode of the disc,
  the worker's output had an audio-video sync error of −8.6 ms.

The workers that wrote the backend reported their own focused runs: 351 and 26
tests for title binding, 69 for the session API and store, and 36 plus 30 for
the worker job. The lead did not rerun those sets separately.

Remaining work:

1. **Timeline offset.** Measured against a reference decode at chapter 17, both
   streams of the worker's output sat about 0.56 s late. The measurement assumes
   that output time zero is the generation's `startTime` of 3,798 s; the tracks
   themselves start at 0.067 s (video) and 0 s (audio), and that mapping has not
   been checked. If it holds, playback from a chapter start shows about half a
   second of the previous chapter.
2. **Published FFmpeg image.** The worker's gate does not check the disc capability
   list. Publish the FFmpeg image with disc inputs, update its pinned digest, then
   gate the worker on the disc list.
3. **Menu behaviour.** Return to the menu from the viewer's real position,
   end-of-title post commands, timed stills, the action-colour flash on activation,
   and applying the menu's audio and subtitle choice to playback. The runtime
   reports the choice, but playback ignores it.
4. **Sessions.** Two players of one member share one open session. Menu responses
   come from polling. Startup to the first menu frame waits for each
   presentation's encode.
5. **HDMV and BD-J menus.** The runtime handles DVD only; Blu-ray menus stay in
   scope.
6. **Coverage the time-boxed workers deferred.** Lease-expiry and concurrent-claim
   edge cases, malformed runtime messages, runner scheduling, file range requests,
   and an integration run of the worker job with the real store and runtime. The
   test environment aliases the disc title lookup to an in-memory double.
7. **Live updates.** The capture manifest excludes `library_disc_backups`,
   `video_disc_titles` and `disc_menu_sessions`. A backup's presence change
   reaches Movie Details on its next read.
8. **Disc 2.** One title failed its probe and is unplayable.
9. **Copy playback from the start.** On the persistent instance, copy delivery
   from position 0 never reaches `ready` when the audio track starts 0.261 s after
   the video. The coverage check required both tracks at the cursor, and the lead
   throttle then paused FFmpeg. Commit `62864e286` lets a track that starts less
   than 0.5 s after the cursor count as covered. In the preview, a copy job for
   *Kampen Om Næsbygaard* from position 0 then reached `ready` with 12 segments.
   The browser player still did not open there. The page reported "The playback
   transfer failed or was superseded." A debugging worker traced that to the 20 s
   transfer lifetime (`PlaybackStore::COMMAND_LIFETIME`): the player's prepare
   waits for a ready stream, and a copy job took 62–106 s from creation to its
   FFmpeg start. The worker measured 53.3 s of that in the keyframe probe, which
   decodes every keyframe of the 3.09 GB file; a packet listing found the same
   3,229 keyframes in 2.3 s. The remaining 9–41 s is not attributed. Original
   delivery (Big Buck Bunny) and the DVD encode played in the same harness, so
   today's commits did not break plain Play. Each failed attempt also left its
   transcode session active and its FFmpeg running; four were still running in
   the preview when the worker checked.
   Commit `bf8f7324b` replaces the keyframe decode with a stream copy of key
   packets into FFmpeg's framecrc muxer. On the 3.09 GB film the lead ran it in
   4.21 s, including container startup, and it found the 3,229 keyframes in
   187,432 bytes. The listing now fits about 18,000 keyframes instead of about
   87,000; the user accepted that. Copy playback in a browser has not been
   retried since, and the leaked sessions are not cleaned up.
   `docs-book/part-2-developer-guide/contexts/transcode.md:253` and
   `docs-book/part-2-developer-guide/architecture/application-threat-model.md:139`
   still describe the old keyframe format. The capability gate does not list the
   `noise` bitstream filter or the `framecrc` muxer.
10. **CI on master.** `make ci` at `24b1cf157` passed its static gates and the
   ordinary (10,767 tests) and native (1,016) lanes. Both database lanes were
   killed at the one-hour budget after printing no test progress; the cause is
   not known. The earlier run at `ea7b7a17f` stopped at PHPStan on a test
   fixture, fixed in `24b1cf157`. Code review of the disc work has not run.
11. **Commit claims guard.** Run `prose-fix` on the new skill and hook README.
   The hook cannot judge whether a passing run is stale or tested a different
   artifact.

The commit messages on this work overstated verification three times; the
[record](docs/model-behavior/2026-12-01-unverified-claims-in-commit-messages.md)
lists them and their corrections.

### Disc playback checkpoint (2026-12-01)

The disc changes through `cd5330d92` cover metadata scanning, native DVD and
BD-J fixture checks, and the FFmpeg changes for DVD and Blu-ray title input.
An isolated FFmpeg 8.1 build passed the DVD chapter seek and short Blu-ray
playlist checks. The full codec image build was stopped while compiling its
dependencies, before the image was exported. [FFmpeg image](docker/ffmpeg/Dockerfile) ·
[Native fixture checks](tests/Fixtures/DiscMenus/native/README.md)

1. Restart the local FFmpeg image build. Verify the DVD demuxer and Blu-ray
   input protocol in the new image, run the selected-title fixture check, and
   use that image to qualify playback in the worker.
   [Disc capabilities](docker/ffmpeg/disc/expected-capabilities.txt) ·
   [Selected-title fixture](tests/Fixtures/DiscMenus/bluray/README.md)
2. Continue U3 by binding disc titles to stable Catalog Videos. Verify that Play
   starts the selected title and that seeking uses its disc chapter timeline.
   [Title binding and playback](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md#u3-bind-playable-disc-titles-and-stream-the-selected-title)
3. Make the first interactive Movie Details preview a DVD. Compose the original
   menu and highlights, route input through the private menu session, and play
   the chosen scene with synchronized audio. Use Harry Potter Disc 1 for the
   developer's browser review of the scene menu and chapter 17. Keep HDMV and
   BD-J in scope for the rest of the feature and VLC in the comparison fixtures.
   [Menu sessions and player integration](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md#u4-admit-and-control-private-menu-sessions)

```sh
docker -H unix:///var/run/docker.sock buildx build --load --progress plain \
  --file docker/ffmpeg/Dockerfile --tag baander-ffmpeg:disc-title-check .
```

Movie scans discover ISO candidates and group structurally recognized `VIDEO_TS`
and `BDMV` folders into one candidate each. Recognition checks disc headers and
related members inside the selected backup. The movie scan sends ordinary media
through the existing file import. [Plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md) ·
[Scanner tests](tests/Unit/Library/Infrastructure/Scanner/DirectoryScannerTest.php)

The discovery checkpoint passed 443 unit tests with 1,390 assertions, two console
tests with 20 assertions and 15 observation integration tests with 186 assertions
in disposable CI containers. Targeted PHPStan and import formatting passed.
[Console tests](tests/Functional/Console/LibraryScanCommandTest.php) ·
[Observation tests](tests/Integration/Library/LibraryDiscoveryObservationTest.php)

Completed movie scans now write each disc candidate to `library_disc_backups`.
The observation keeps its UUID when the backup disappears and returns. The
discovery checkpoint and existing movie ingest suite passed 445 tests with
1,403 assertions.
The PostgreSQL persistence, schema, naming and migration checks passed 31 tests
with 538 assertions. The movie and TV scan integration checks passed 61 tests
with 1,115 assertions. [Scan integration](src/Library/Application/MovieScanner.php) ·
[Persistence checks](tests/Integration/Library/DiscBackupObservationTest.php) ·
[Movie scan checks](tests/Integration/VideoLibraryScanAvailabilityTest.php)

Movie scans now run the native reader before the observation transaction and
store confirmed title and chapter metadata with the backup. A scan clears the
metadata when it cannot confirm the source. The I/O worker starts the reader
with a fresh environment. The reader pins one library-relative backup and
confines its filesystem reads before opening disc metadata. The application
image builds the helper against libdvdread 6.1.3 and libbluray 1.3.4 and runs its
arithmetic and confinement checks. The built worker produced matching PHP
metadata for the DVD, HDMV, BD-J and pop-up folders and their ISOs in a read-only
container with no network. The CI image passed 459 tests with 1,450
assertions for library scanning, probe parsing and process execution.
The packaged helper also passed 61 scan integration tests with 1,115
assertions. PostgreSQL 18.7 passed 31 persistence and migration tests with
549 assertions.
Targeted PHPStan, import formatting, Deptrac and Symfony container lint passed.
[Movie scan](src/Library/Application/MovieScanner.php) ·
[Probe confinement](packages/baander-disc-runtime/README.md) ·
[Metadata persistence checks](tests/Integration/Library/DiscBackupObservationTest.php)

Synthetic runtime trials selected an authored DVD title from both a folder and an
ISO in Chromium. A local DVD trial also carried audible audio with the selected
video. Chromium displayed an original BD-J menu and started the selected title
from both representations using VLC 3.0.24, libbluray 1.5.0 and Java 17 with AWT.
[DVD fixture](tests/Fixtures/DiscMenus/dvd/README.md) ·
[Blu-ray fixtures](tests/Fixtures/DiscMenus/bluray/README.md)

The native disc probe reports title identities, durations and chapter boundaries.
Its strict C11 build and chapter arithmetic checks passed. The generated DVD,
HDMV, BD-J and pop-up folders produced the same metadata as their ISOs in native
checks. The supplied Harry Potter Disc 2 ISO yielded 83 titles and 453 chapter
entries. [Native probe](packages/baander-disc-runtime/README.md)

The authored DVD scene button opened chapter 2 of the blue title in Chromium.
The check verified the highlighted button, a marker decoded from the selected
chapter, and the chapter reported by VLC. Folder activation took 422 ms and ISO
activation took 397 ms. The HDMV ISO title check passed after the fixture change.
[DVD chapter check](tests/Fixtures/DiscMenus/browser/README.md)

Four native libbluray checks passed on freshly generated Blu-ray folders and ISOs.
The HDMV menu selected title 2 and emitted identical transport bytes from the
folder and ISO. FFmpeg decoded a frame from those bytes. The pop-up selected the
second chapter and continued the feature in both representations.
[Native checks](scripts/test-disc-menu-runtime.sh)

The C++ DVD fixture used libdvdnav 6.1.1 to read the authored subpicture,
palette and highlight rectangles. Two Down inputs and activation opened
title 2, chapter 2. The folder and ISO produced byte-identical menu video,
palette and selected chapter data. The C++ BD-J fixture used libbluray 1.3.4
and Java 21 in a disposable image with VLC and libVLC removed. Right changed
the authored graphics plane and Enter opened playlist 2. Both representations
produced the same initial and selected menu planes and the same 40 transport
blocks. FFmpeg decoded the selected DVD chapter's green marker and a frame
from the selected BD-J playlist. [Native fixture checks](tests/Fixtures/DiscMenus/native/README.md)

In stock VLC 3.0.24, libbluray queued the title command while VLC drained the
menu playlist. Four folder and ISO runs measured 3.6–10.0 seconds before the
command executed. The pop-up seek played the selected scene, while VLC kept
reporting chapter and time zero. The proof image now polls libbluray for events
after a navigation command and updates the chapter from libbluray on a seek.
Chromium checks sample the rendered title and chapter markers alongside the
reported playback state. All four serial checks passed on the patched
release-worker-derived image. After activation, the selected title appeared in
406 ms from ISO and 463 ms from folder. The pop-up reached the third chapter and
reported 7–8 seconds across the runs. Stock VLC failed both ISO regression checks.
[Browser checks](tests/Fixtures/DiscMenus/browser/README.md) ·
[VLC patch](tests/Fixtures/DiscMenus/browser/vlc-bluray-navigation.patch)

A disposable image derived from the release worker also rendered DVD and BD-J
ISO menus in Chromium and started the selected titles. It used the Debian VLC
3.0.24 and libbluray 1.3.4 packages with Java 21. The container used a read-only
disc mount, dropped capabilities, and had no external network. In a separate BD-J
ISO run, a Landlock rule applied before player startup denied writes to the
mounted ISO and reads from a neighboring fixture. Chromium still rendered the
menu and played the selected title with the JVM temp directory inside the
player's scratch directory.

The supplied *Harry Potter and the Sorcerer's Stone* Disc 2 ISO was discovered
as one candidate in the movie library. The read-only DVD runtime displayed the
authored menu in Chromium. Right followed by Enter opened the interactive tour
as VLC title 34. The prototype had buffered about 16 seconds ahead of its playback
position. Chromium displayed the tour after a seek near the end of the buffer.
A shorter rerun displayed the tour without a manual seek. The four sampled
positions were 0.82–0.90 seconds behind the buffer end. Longer sessions still
need a transport check. Feature chapter selection and authored track changes
still need verification in Baander.
[Acceptance plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

The supplied *Harry Potter and the Sorcerer's Stone* Disc 1 ISO, DVD serial
`2C998052`, contains six titles. The 2 hour 32 minute feature is title 1 and
has 35 chapters. Chromium displayed the original Scene Selections menu from
VLC 3.0.24. In two runs, selecting “Facts and feathers” opened chapter 17 and
showed the feature. VLC reported title 1, zero-based chapter 16 and 3,819 seconds
on the first run, matching the native chapter table's start of 3,819.673 seconds.
The initial 640×480 capture clipped the right edge of the widescreen menu.
An 854×480 capture showed the full menu and preserved the authored highlights.
The feature switches to 4:3. Production playback needs to preserve the display
aspect ratio through that transition.
[Native chapter reader](packages/baander-disc-runtime/README.md) ·
[Acceptance plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

On a fresh run, the authored Languages menu applied Spanish subtitles to the
feature. VLC reported the Spanish subtitle track selected after Play Movie.
In a run that returned to the menu after chapter playback, Languages showed
its highlight over a black background in both VLC's native output and Chromium.
That return path and the track selection still need verification in Baander.
[Acceptance plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

In an isolated FFmpeg 8.1 build with DVD input enabled, seeking to the native
chapter 17 start at 3,819.673333 seconds on Harry Potter Disc 1 produced the same
first frame as explicitly opening chapter 17. DVD folder and ISO inputs also
produced the same decoded chapter 2 frame from the synthetic disc. FFmpeg's
Blu-ray protocol applied its 180-second automatic selection filter to explicit
playlist requests. With the filter moved into the automatic selection branch,
the short HDMV playlist decoded matching image and folder frames at 0, 4.2 and
8.2 seconds. Automatic selection still refused the short disc. Explicit
selection still refused a missing playlist. The probe reported MPEG-TS time
starting at 600 seconds. The selected title's playback needs a timeline that
starts at zero and takes its duration and chapters from the disc metadata.
[FFmpeg patch](docker/ffmpeg/disc/ffmpeg-8.1-explicit-bluray-playlist.patch) ·
[Fixture check](scripts/test-bluray-title-input.py)

Open work includes binding disc titles to Catalog Videos, selected-title playback
in the production worker, synchronized browser audio and video, menu session
ownership, and the Movie Details controls. The FFmpeg 8.1 binary in
`baander-worker:u37` rejected both `-h demuxer=dvdvideo` and `-h protocol=bluray`.
Two containers can read the same generated fixture through separate read-only
mounts. Parallel Chromium probes can still stall before the initial menu or
highlight appears.
[Worker image](Dockerfile) · [FFmpeg capability checks](docker/ffmpeg/expected-capabilities.txt)

Movie Details now offers a version menu when the movie has multiple available
videos. Play uses the selected Video ID and its saved position through the existing
Session request. The Catalog default remains selected until the viewer makes a choice.
The focused Movie Details and player overlay suite passed 26 tests. Type checking
and scoped ESLint passed.
[Movie Details](ui/web/src/features/catalog/pages/MovieDetailPage.tsx) ·
[Selection and resume checks](ui/web/src/features/catalog/pages/__tests__/MovieDetailPage.test.tsx)

## Account preference consolidation

Theme mood, accent color, player, audio, and layout preferences use user-scoped definitions backed by `user_settings`. The forward migration transfers saved choices and current revisions, keeps `preference_history`, and retires five dedicated tables. The signed-in preference endpoints keep their request and response contracts. They use the same revision check for a save or rollback, and live updates still go to the account that owns the preference. [Plan](docs/plans/2026-11-29-2209-refactor-consolidate-account-preferences-plan.md), [migration](migrations/Version20261129221500.php), [context guide](docs-book/part-2-developer-guide/contexts/user-preference.md#moving-preferences-onto-user-settings).

**Verification.** The backend container run passed 544 of 545 selected tests. The fresh-install inventory test still expected the old migration and table counts. The final 28-test rerun passed after the fixture update and covered fresh installation, a populated upgrade, migration collision rollback, definition validation, and repository isolation. The web live-update coverage suite passed 12 tests. PHPStan, Deptrac, Symfony container lint, PHP import formatting, and ESLint on the changed TypeScript files passed. [Fresh-install test](tests/Integration/InitialSchemaMigrationTest.php), [upgrade test](tests/Integration/AccountPreferenceConsolidationMigrationTest.php), [live-update integration test](tests/Integration/LiveUpdates/CommittedCaptureTest.php).

Audio, layout and player preference reads now return `204 No Content` before
the first save. The web app keeps its defaults and uses version zero for the
first edit. The backend checks passed 145 tests with 614 assertions. The focused
web run passed 539 tests across 22 files, including first-save versioning and
the EQ recovery offer. Chromium observed all three reads return empty 204
responses after signing in on a fresh preview. OpenAPI export, client generation,
TypeScript, scoped ESLint and PHPStan checks passed.
[Live-updates guide](docs-book/part-2-developer-guide/architecture/live-updates.md) ·
[Web regression checks](ui/web/tests/live-updates/preferences-consumers.test.tsx) ·
[Movie player tests](ui/web/tests/features/catalog/hooks/useBaanderPlayer.test.ts)

## Movies in Baander Web

Movies Home features a playable movie with artwork and offers Continue Watching,
Recently Added, Recently Watched, genre discovery, franchises, and personal
collections. Browse opens All Movies in a poster grid with a list option. The
URL holds the title query, genre, year, watched filter, sort, and page. Back
restores the browse position and selection. Movies search finds titles, people with eligible movie
credits, franchises, and the signed-in member's collections.
[Movies Home](ui/web/src/features/movies/pages/MoviesHomePage.tsx),
[All Movies](ui/web/src/features/catalog/pages/MoviesBrowsePage.tsx),
[Movies search](src/Catalog/Infrastructure/MovieSearchService.php),
[Sidebar defaults](src/UserPreference/Infrastructure/SidebarConfigAdapter.php).

Right-click and More share movie actions for playback, details, watched state,
Favorites, and personal collections. Members can create, rename, reorder, and
delete their collections. Franchises show eligible movies in release order.
Favorites reads Activity Love. That list and Recently Watched use the member's
library access and movie availability. The collection API checks ownership and detects stale ordering
before it applies a write.
[Movie actions](ui/web/src/features/movies/hooks/use-movie-item-actions.ts),
[Collections](src/Catalog/Infrastructure/PersonalMovieCollectionService.php),
[Activity Love](src/Activity/Infrastructure/Doctrine/MovieLove.php),
[Movie history](src/Catalog/Infrastructure/MemberMovieHistory.php),
[Movies plan](docs/plans/2026-11-30-1729-feat-web-movies-experience-plan.md).

### Verification

The focused backend run passed 185 tests with 4,188 assertions across four
lanes. It covered fresh installs, the default Movies navigation, route and
capture inventories, access checks, and movie state persistence. The Love
regressions also covered first playback, retries, and the general Activity
toggle. In a separate two-connection test, the first Love write waited behind
the first play and its retry preserved both in one Activity row. PHPStan,
Deptrac, Symfony container lint, and the OpenAPI specification check passed.
[Movie catalog integration](tests/Integration/MemberVideoCatalogReadTest.php),
[Member movie state](tests/Integration/MemberMovieFeaturesPersistenceTest.php),
[Collection persistence](tests/Integration/PersonalMovieCollectionPersistenceTest.php),
[Committed live updates](tests/Integration/LiveUpdates/CommittedCaptureTest.php),
[Navigation defaults](tests/Functional/Controller/SidebarConfigControllerTest.php).

The OpenAPI contract rerun passed two tests with 24 assertions. It checks
that all seven movie browse parameters are optional and that the native
export matches the published specification.
[OpenAPI contract tests](tests/Integration/OpenApiSpecTest.php).

The disposable PostgreSQL fixture held 1,200 movie rows, including 720 in the
accessible library. The title index returned 360 scoped results. The genre and
unwatched read returned 240 ordered candidates, including 24 on the second
page. `EXPLAIN (ANALYZE, BUFFERS)` measured 42.988 ms for this SQL read before
file availability checks. The owner-filtered collection lookup returned one
collection in 0.057 ms. Its membership join returned 240 rows in 2.965 ms,
with 144 in the accessible library. The data was rolled back after measurement.
The catalog reads check availability in batches and test stable paging beyond
the first batch.
[Catalog queries](src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php),
[Collection queries](src/Catalog/Infrastructure/Doctrine/Repository/PersonalMovieCollectionRepository.php),
[Batch-boundary coverage](tests/Integration/MemberVideoCatalogReadTest.php).

The focused web run passed 133 tests across 11 files. TypeScript, the
production build and generated-client checks passed. ESLint reported zero
errors and 11 existing warnings. The full web run passed 4,299 of 4,315 tests.
Its 16 failures all came from the playback hook suite and reproduced on the
base checkout.
[Browse tests](ui/web/src/features/catalog/pages/__tests__/MoviesBrowsePage.test.tsx),
[Destination tests](ui/web/src/features/movies/pages/__tests__/movie-destinations.test.tsx),
[Live coverage](ui/web/tests/live-updates/coverage.test.ts),
[Playback hook tests](ui/web/tests/features/catalog/hooks/useBaanderPlayer.test.ts).

Both Chromium scenarios passed on the fresh preview. The Movies scenario
resumed from Home, restored the filtered browse position, used the movie menus
with mouse, keyboard, and touch, and checked Favorites and collection privacy
with a second account. The encoded playback scenario released the first movie
before playing the next. Doctrine validated the mappings and schema on that
preview.
[Movies browser test](ui/web/tests/e2e/movies/movie-experience.spec.ts),
[Playback departure test](ui/web/tests/e2e/playback-destinations/movie-departure.spec.ts).

## Episodic viewing

TV Home shows resumable episodes and one Up Next entry per active series. Movies
Home shows resumable movies beside Recently Watched. The member API can return
both kinds of resume and rechecks library access and file availability on each
read. An unfinished episode keeps its series in Continue Watching. After completion,
Up Next follows the series order across seasons, skipping specials and unavailable
episodes. Clearing an earlier watched mark keeps the member's place. Operators
can change the 30-day inactivity window with `activity.up_next_expiry_days`.
[Implementation plan](docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md) ·
[Member API](src/Catalog/Interface/Controller/MemberViewingController.php)

The active destination offers a ten-second countdown at the first known credits.
When the start is unknown, it waits for playback to end. Each member can turn
off **Autoplay next episode** in Settings. Cancel keeps the current viewing open
for a closing scene. On an acknowledged advance, the server records completion
of the departing episode. Two episodes sharing a file switch on the same timeline
only when the player has a verified episode boundary.
[Playback command](src/Session/Application/Service/EpisodeAdvance.php) ·
[Episode countdown](ui/web/src/features/catalog/services/episode-countdown.ts)

### Verification

The migration and viewing-history checks passed 7 PostgreSQL tests with 82
assertions. These cover preservation of existing resumes, unique playable
attribution and Doctrine schema parity. The row reader passed 9 PostgreSQL
tests with 42 assertions. A member with no episode resumes needed one query
to check suppression with either 5 or 1,005 episodes in the catalog.
[Migration tests](tests/Integration/ViewingProgressPersistenceTest.php) ·
[Query measurements](docs/verification/episodic-viewing-query-plans.md)

The destination acknowledgement tests passed 14 database cases with 229
assertions, including rollback after writing watch history, replay, cancellation
during transfer and a late progress report. The isolated preview passed Doctrine
mapping and schema synchronization checks. The web suite passed 4,103 tests
across 349 files. TypeScript and generated-client verification passed. ESLint
reported 11 warnings and zero errors.
[Database acknowledgement tests](tests/Integration/PlaybackAdvanceTransactionTest.php)

The first-credit detector completed 46 placements without an execution failure.
Its held-out generated season scored 9/11 with no false starts on five negatives.
It found 6/8 starts in reused local television episodes. It abstained on all three
independently labeled *Caminandes* shorts and all three independently labeled
*Pioneer One* episodes. Named credit chapters can start a countdown. Chapterless
first-credit detection remains open for independent real-media qualification.
The playback API returns an unknown boundary for these unqualified markers.
[Detector measurements](docs/verification/outro-accuracy.md)

Chromium and Firefox each passed four autoplay scenarios on the worktree preview.
Both played through a cancelled countdown and advanced across a shared file on
original and transcoded delivery. During a transfer, the former destination's
expired command was rejected and the receiver advanced once. Both browsers
applied a preference changed on the other device and offered the unknown-boundary
countdown only at physical end.
[Browser scenarios](ui/web/tests/e2e/tv/episode-autoplay.spec.ts)

TV and Movies Home open resumed video in the receiving browser once the former
runner has stopped. Playback keeps its existing destination when that runner is
active. If access to the stopped video was revoked, the server transfers an empty
player before loading the newly authorized title. The Session and Media checks for
this handoff passed 230 tests with 1,323 assertions, including the two-device
revocation case. The updated row components passed five focused suites with
102 tests. In Chromium and Firefox, a second device resumed the episode at
its saved position. A movie resume opened from Movies Home with the keyboard.
Finishing an episode updated Up Next on the other device. Clearing the latest
watched mark put that episode back in Up Next.
[Cross-device row cases](ui/web/tests/e2e/tv/viewing-rows.spec.ts) ·
[Stopped-media transfer test](tests/Integration/PlaybackStoppedMediaTransferTest.php) ·
[Row component cases](ui/web/src/features/catalog/components/__tests__/ViewingRows.test.tsx)

Across the preview runs, 36 browser cases passed, 18 in each engine. These
included original and encoded playback, Skip Intro, movie departure, preview
seeking and transfer between destinations. After reload, fresh playback took
ownership only when the member pressed Play.
[Delivery cases](ui/web/tests/e2e/playback-destinations/video-delivery.spec.ts) ·
[Transfer case](ui/web/tests/e2e/playback-destinations/video-transfer.spec.ts)

The fresh-install test applied all 67 migrations, checked all four new tables and
verified that a refused rollback preserved the database. It passed 151 assertions.
The historical repair fixture passed four tests with 227 assertions. The resume
fixture passed 16 tests with 118 assertions, including concurrent writes, manual
clears and protection against late reports.
[Fresh-install test](tests/Integration/InitialSchemaMigrationTest.php) ·
[Historical repair test](tests/Integration/MemberInputBoundRepairMigrationTest.php) ·
[Resume tests](tests/Integration/VideoProgressUpsertTest.php)

The full `make ci` run executed 16,236 backend tests in 1,485 files. Seventeen
cases failed in that run. Fifteen passed after updating the three schema fixtures
above. The two password-change races passed 51 assertions after each child
process waited 25 seconds before connecting. The lock check starts its own
timeout when the child registers its database session. All 11 cases that share
the lock check passed 265 assertions. Application and tooling PHPStan, Deptrac,
import checks, Composer validation and normalization, and tooling architecture
and formatting passed.
[Backend test runner](docs-book/part-2-developer-guide/testing/backend-runners.md) ·
[Password-change race tests](tests/Integration/PasswordChangeSessionRevocationTest.php)

## Skip Intro for TV episodes

The [implementation plan](docs/plans/2026-11-28-2026-feat-skip-intro-plan.md)
passed document review on 2026-11-28. Analysis starts disabled in every TV
library. Once enabled, queued season jobs use a named Intro or Opening chapter
first and compare audio fingerprints across distinct episodes for the fallback.
The player seeks on the active episode file and viewing destination. Each member
can enable auto-skip. Admins can rerun a season, correct the boundaries or mark
an episode as having no intro. A rerun preserves a manual decision on the same
file revision.

### Detection checkpoint

A hit requires both boundaries within two seconds of the labels. The v3 detector
found 14 of 16 generated intros, with zero false skips on two no-intro pilots.
The named-chapter path scored 2/2 and fingerprint fallback 12/14. The two misses
had unique audio. A separate FFmpeg regression found 3/3 thirty-second themes
beginning at 2:00, 2:50 and 5:00, including an intro that crossed a window
boundary. The maximum boundary error was 1.08 seconds.

Two local Danish TV seasons supplied eight chapterless episodes. Their standalone
titles ranged from 1.85 to 5.5 seconds. The detector returned no segment on all
eight, for **0/8 hits**, zero incorrect intervals and zero extraction failures.
Every episode had a title. The matcher requires 15 seconds of recurring audio,
and the six-episode season contained a stronger recurring cue outside its title.
Accuracy on independently labeled longer television themes remains open.
[Accuracy report and reproduction](docs/verification/skip-intro-accuracy.md)

### Integration checkpoint

Across the CI-image runs, 16,121 distinct backend cases passed with 171,928
assertions. The count uses the latest result per test case. It includes the
native lane, the ordinary and database-backed lanes, and reruns of the affected
suites after correcting scheduler seeding and public API identifiers. The final
public-ID contract check passed 258 tests across ten files.

The web suite passed 4,060 tests across 346 files. TypeScript passed for the app
and worker, and ESLint reported zero errors and 11 warnings. The API acceptance
suite passed 7 tests and 60 assertions for edition selection, library grants,
admin corrections and shared-file playback. Two PostgreSQL races verified that a
placement move or file replacement fences an older generation (22 assertions).
Database mapping and schema synchronization passed in the isolated preview.
The mutation and OAuth authorization matrices passed 160 tests and 4,156
assertions. Route inventories and delegated-scope contracts passed 33 tests and
101 assertions. Application and tooling PHPStan passed, both dependency checks
reported zero violations, and import and tooling formatting passed.

Chromium and Firefox passed all eight browser cases with zero retries in 4.6
minutes on the final public-ID API. Each
browser exercised manual and automatic skipping on original and encoded
delivery. Each case verified both seeks in a shared file, continued playback and
the saved resume position.

The one-consumer drill analyzed 34 episode placements. On 2026-11-28 UTC,
generation 1 was active at 20:32:47.266. A scan in another library committed by
20:32:50.199, and playback advanced more than two seconds by 20:32:56.579 while
the generation was still active. Analysis completed by 20:33:33.792. All 42
process samples observed one ordinary consumer. The drill took 85.6 seconds
including setup and cleanup.

## TV series libraries, checkpoint 2026-11-28

TV and movie libraries scan shared media files, match titles through TMDB,
TheTVDB or local metadata, and expose available files to members. An admin can
review matches, choose an episode ordering and assign files. Members can resume
individual files and manage watched marks across browsers. The server setting
`activity.progress_clock_skew_seconds` defaults to zero. The
[published operator guide](https://baander.app/docs/operator-guide/media/video-matching/)
covers matching and playback progress.

### Verification

The merged release at `9fe714410` passed all 16,003 backend tests with 170,703
assertions, Composer validation and normalization, PHPStan, Deptrac, imports and
the tooling gates. The web suite passed 4,025 tests in 342 files. All six
Chromium and Firefox playback and admin cases passed with retries disabled.
The fresh database applied 62 migrations, and both fresh and upgraded preview
databases passed schema validation.

On November 28, the development controller initialized the persistent instance
at `455808baa`. It had no existing database registered. All 62 migrations
applied through `Version20261128160000`, and Doctrine validated the schema.
The Movies and Music scans processed 2 and 77 files respectively, with none
skipped. The catalog contained 2 movies, 5 albums and 77 songs.

The owner accepted the focused checks and merged release for U4, U5, U12–U16,
U22 and U23. The nine historical replays were cancelled. U19 and U11 did run.
Their failures were in tests corrected in `cb6ba9ba1` and verified on the
merged release. The public site served the guide from `b67344508` after all 378
website Chromium checks, 76 design-token tests and 35 renderer tests passed.
[Website CI](https://github.com/baander-app/baander/actions/runs/46170300921)
and [published deployment](https://vercel.com/martin-juuls-projects/baander/DSrgTPnhb93TSo3CkaEHT6mYYpFJ).

## Website section navigation, 2026-11-29

Manuals, reference pages, Typography and Bånder Audio Core show their existing
section links in a sticky right column at 1280 CSS pixels and wider. Narrower
layouts keep the inline controls. The highlight follows the reading position,
including when Back restores a scroll position. The links also work without
JavaScript. [Plan](docs/plans/2026-11-29-2033-feat-website-section-navigation-plan.md) ·
[Navigation template](ui/site/templates/section-navigation.php) ·
[Scroll tracking](ui/site/assets/section-navigation.js)

The generated site contains 1,503 section links across 300 pages. Both layouts
use the same destinations, and every fragment resolves to an element on its page.

The pinned Public website runner built `8501f1cde` and passed 387 of 391
Chromium checks, including the manual and Audio Core first-paint checks. The
Testing chapter count and Concepts search fixture were corrected in `ca8fb3ba3`.
Both corrected checks and all 13 section navigation cases passed on rerun. The
runner also passed 76 design-token tests, 35 rendering tests, the token drift
check and the website typecheck. PHP and JavaScript syntax checks and
`git diff --check` passed. [Website workflow](.github/workflows/website.yaml) ·
[Browser coverage](ui/site/tests/website.spec.ts)

The Equalizer page exceeded the font-arrival shift budget at 1440 and 390 CSS
pixels. Both checks produced identical scores with the stylesheet from
`984b795a4`. This remains part of the existing
[website font-arrival work](docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md#u29-website-font-arrival-stability).

Vercel published the site from `d4c58aa15` on 2026-11-29. The preview and live
site passed checks for the homepage, manual fragments, scroll highlighting,
mobile navigation, both themes, search and the 404 response. The live manual
source link identified the deployed revision, and HTTPS validated.
[Live site](https://baander.app) ·
[Vercel deployment](https://vercel.com/martin-juuls-projects/baander/ChMHck6ueqoz3LcX7yRbZcEDvS1j)

## Website design system section, 2026-11-27

The [public website](https://baander.app) publishes ten design-system pages from `ui/DESIGN.md`,
`ui/ICON-GUIDE.md` and generated tokens. One reader supplies the type roles to
both `/typography/` and `/design-system/type/`; the build rejects missing borrowed
sections, inconsistent roles and insufficient accent contrast. The section has
shared navigation and search indexing, and the site publishes all three SVG marks
with `favicon.svg` as its icon. Delivery and review span `3dac4f5`–`e18fbf6`.

Owner decisions: the application’s English strings follow the new Writing section;
a menu has at most three icons, including destructive actions; `/typography/`
stays. The adopted defaults retain all four duration tokens, name Lucide icons
without drawing them and keep both type presentations reading one source.

The reviewed tooling passed 218 tests with 1,990 assertions. The published
site passed the [November 28 website checks](#verification).

Open:

- `--duration-normal` and `--duration-slow` remain unused; removing them needs the
  owner’s consent.
- Five English errors in `ui/web/src/shared/i18n/locales/en/translation.json` need
  the Writing rule’s explanation and next action: `common.error`,
  `auth.stepUp.failed` (also missing its period), `auth.passwordMismatch`,
  `player.compatibility.audio_stream_unavailable` and `auth.consent.unsafeRedirect`.
  The file also mixes straight and curly apostrophes.
- `ui/ICON-GUIDE.md` still has `--` dashes, Title Case headings and rule 5’s “Check
  this guide”; its published text needs a prose pass.
- SVG marks inside `<img>` follow the theme’s `color-scheme` in Chromium. Firefox
  and Safari remain unchecked.

## Roadmap open items, 2026-11-26

The owner selected the Symfony and pipe-check leftovers and the security audit’s
behaviour, build and verification gaps. Delivery spans `61a1f0a37`–`db3abcdaa`;
individual commits retain their failing-first test evidence.

The November 26 work covered member input bounds, recommendation and playback
responses, session accounting, terminal output and pinned build inputs. The owner
confirmed the Forgejo runner at `f46c6148a` and FFmpeg at `7aa5172fb`. The
[plan](docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md) and the
[historical checkpoint](#completed-work-and-evidence) record each change and
its verification.

Verification: affected CI-image suites and static gates passed after integration;
initial-schema checks passed with 51 migrations and development/registry tooling
passed 429 tests with seven deliberate skips. Browser checks at `f2ca7146c` passed
encoded paths in Chromium and signed-original downloads in Chromium and Firefox.
They used the development gateway, not the preset gateway; signed originals became
attachments with a sandboxing CSP, left `about:blank` and ran no script.
Registry stop tests failed against both mutated server builds and passed with the
fix. The live collection suite passed 20 repeated, 40 shuffled and ten single-core
runs, followed by all 3,930 web tests. The merged release later passed all 16,003
backend tests and static gates; that result supersedes the pending backend run at
`bc19054f8`, not the unperformed deployment qualifications below.

Closed follow-ups: the two `LogAgentTest` archive failures used fixed November 20
fixtures that aged past retention. `c6c934ef8` supplies current timestamps; the later
merged backend suite and 122-test progress/log/publication checkpoint pass. The
Symfony limiter codec, hls.js repeated quality assignment, self-signed website
certificate, jsdom CSS injection, missing dev proxy volume, and disposable-drill
Compose/secrets defects have fixes recorded in `9e22148f9`, `f46c6148a`,
`79b1aa032`, `b7ce66a45`, `1500050d2` and `56b1d0ab4` respectively. A later complete
pass of the disposable database drill is still not recorded here.

Open:

- Verify the disposable database drill after `56b1d0ab4`; its subsequent runner
  failure was not diagnosed from the retained log.
- Read the failed Docker Hub login in manual Dependency advisories run
  `46038060179` (`bc19054f8`), with `DOCKERHUB_TOKEN` secret and
  `DOCKERHUB_USERNAME` repository variable. Rotate the token exposed in chat.
- Run the 8-video/12-audio worker load proof on a live deployment and the preset
  qualification in the libvirt guest when those environments are available.
- A member recommendation `POST` racing generation for the same user and key can
  still hit the unique index during ORM flush and answer `500`.
- Console show output using `horizontalTable()`, `definitionList()` and `text()`
  still needs escaping, including metadata match apply, song/album delete and user
  setting show. `TerminalText::literal()` covers it.
- OpenAPI operations other than `PATCH /api/playlists/{publicId}` omit the possible
  `409` `member_input_bound` for a stored over-bound row before repair.
- Registry load smoke failed twice in three full runner-image release runs with
  `lookup failed for load-057: HTTP 503`, but passed four isolated runs on both
  trees. The cause remains unknown.
- Development `down()` saves `quiescing` before `compose stop`; a failed stop can
  leave the preview requiring `recover`.
- `personal-state.test.tsx`’s idle-initial-session case fails with
  `vitest run tests/live-updates --sequence.shuffle --sequence.seed=4` on both
  trees; CI is unshuffled. Frontend coverage run `45653910522` also had four
  unexplained `waitFor` failures in three files. `LiveQueryCoordinator` still uses
  `Date.now()` for `lastPass`, `retryAt` and `wakeAt`; backward-clock refresh delay
  remains a suspected defect. The fixed HTTP admission clock issue does not prove
  those timers correct.

## Pipe-operator inspection check, 2026-11-26

Two PHPStan rules match PhpStorm’s three-to-ten-level nested calls and consecutive
assignments, and run in both configurations. The owner chose exact inspection
parity and named locals/helpers for multi-argument steps, never the quick fix.
The [Pipe Operator guide](docs-book/part-2-developer-guide/development/coding-conventions.md#pipe-operator)
records the fix and upgrade parity procedure.

At `d49e4d5c6`, PhpStorm 2026.3.0.1 (263.7307.352) and PHPStan agreed on 643 nested
calls in 402 files and one assignment chain. Conversion reached zero findings,
planted chains failed both configurations, and an AST round trip verified the
rewrites except the explicitly reviewed helpers. At `3935fa941`, ordinary/native
unit lanes passed 9,868/975 tests and the rules passed 25; the earlier stack and
tooling runs passed 2,454, 1,943 and 1,831 tests (nine tooling skips). Static gates
and review passed. `f1ed3352e` now tests that both configurations retain the tagged
rules extension.

Open: rerun parity after a PhpStorm or PHPStan upgrade. One ordinary lane at
`8661c86ad`, seed 138315351, crashed in `DiscoveryRegisterCommandTest`’s Symfony
`stty` probe with a Swoole hook active outside a coroutine. The rerun passed; the
earlier test leaving the hook active remains unidentified.

## Source installation and documentation

The bounded [installation record](docs-book/part-1-operator-guide/getting-started/installation.md#verified)
replaced the obsolete claim that the preset had never run. The opening’s library,
playback, queue, playlist, account and operator claims came from the baseline and
[From files to playback](docs-book/part-1-operator-guide/getting-started/understanding-baander.md#from-files-to-playback),
[user management](docs-book/part-1-operator-guide/administration/user-management.md)
and [installation prerequisites](docs-book/part-1-operator-guide/getting-started/installation.md#prerequisites).
The album-rediscovery opening is reader framing. The unchanged library screenshot
shows the web app; cgroup v2, PHP 8.5 and the IPv4-only qualification limit retain
the cited guide’s meaning.

## Security audit and review, November 2026

The November 20 authentication review and November 24 repository audit are
implemented. The [application threat model](docs-book/part-2-developer-guide/architecture/application-threat-model.md)
and [registry threat model](docs-book/part-2-developer-guide/architecture/registry-threat-model.md)
record the controls and their proving tests. The complete delivery, review and
owner-decision record is retained in
`git show 455808baa:ROADMAP.md`, under “Security audit, 2026-11-24” and
“Security review findings”. The original reports remain available with
`git show adb9526fa:SECURITY_FINDINGS.md` and
`git show 905d7da1e:SECURITY_FINDINGS.md`.

The [merged release](#verification) passed the full backend and static gates.
The encoded-path and original-download browser checks ran on the development
gateway at `f2ca7146c`. The [November backlog](#roadmap-open-items-2026-11-26)
tracks the deployment qualifications.

Owner decisions remain in force: DPoP refuses RSA proofs; passkey attestation
formats follow the setting; dependency updates stay within their ranges and Yarn
waits three days before admitting a release. Originals opened as pages download.
Only super admins clear rate limiters. Member-input caps, the 20-subscription limit,
the default six-session share and the 70-minute silent-session takeover threshold
remain as recorded. Copy starts consume the same share, and a low share reduces
automatic quality tiers rather than raising the setting's minimum. The preset is
the documented operator installation; production refuses unknown environments and
short Redis or PostgreSQL passwords. Discovery admits cleartext only for private or
loopback address literals or `.local` names. Refused pairing codes share one `404`.
The full numerical and deployment decisions are in the immutable record above.

### Remaining implementation and qualification

- **Deployment:** the preset qualification in the libvirt guest and the worker load
  proof with 8 video and 12 audio jobs remain unrun. The latter requires a live
  deployment. The owner skipped the preset run on November 26; preview browser
  results do not qualify its gateway, readiness or shutdown behaviour.
- **Preset operations:** offline OAuth-key rotation, database-password rotation,
  `APP_SECRET` rotation with webhook delivery held, and maintenance with PostgreSQL
  running while web and workers are stopped remain unavailable. Its 35-second
  stop grace ignores `WEB_DRAIN_SECONDS`. `DB_USERNAME=postgres` passes validation
  but fails after volume creation with internal variable names in the error.
  Worker containers created by `DeploymentContainerRecipe` retain the daemon's
  default log driver; web and worker environments repeat `REDIS_PASSWORD` although
  `REDIS_URL` carries it. See the
  [rotation guide](docs-book/part-1-operator-guide/maintenance/credential-rotation.md).
- **Development stack:** Redis still uses the `default` user with `requirepass`,
  and no command writes the eight log-collector variables required by its Compose
  file. The [Compose guide](docs-book/part-2-developer-guide/getting-started/compose-stack.md)
  records the gap. The checkout preview later passed schema validation and both browser engines
  during the [TV verification](#verification).
- **Browser checks:** the quiet rerun of
  `tests/e2e/settings/sign-in-conflict.spec.ts` remains unrecorded. The three admin
  cases in `tests/e2e/admin/admin.spec.ts` still target `/admin/monitor` and
  “Job Monitor”, while the app redirects to `/admin?tab=jobs`. The full backend
  release does not close these browser gaps.
- **Additional public origins:** the WebSocket handshake accepts `APP_URL` or
  `app.websocket.allowed_origins`, but does not derive its allowlist from
  `AUTH_EXTRA_ORIGINS`. The bundle configurator needs a runtime origin policy;
  its compile-time expression still receives the unresolved `csv:` placeholder.
- **Feature work:** no server-side LAN discovery responder exists. A responder and
  native clients should retain the desktop discovery bounds and origin rules.
  Binding personal-access pushes to an owner-held secret, a member-visible list
  of devices and app grants with revocation, and a web TOTP settings screen remain
  separate work. TOTP setup and disable are API-only.
- **Removal decision:** the deprecated `App\Media\Infrastructure\Converter\ImageConverter`
  has no callers. Read its history and obtain the owner's consent before removing it.
- **Other qualifications:** the 64 MiB IPRD catalogue cap has not been checked against
  the live catalogue. Recommendation creation racing generation can still return
  `500`; the [open-items entry](#roadmap-open-items-2026-11-26) retains that race.

### Residual risks

These are the remaining boundaries recorded by the audits, not new acceptance
claims. The immutable record above retains the original observations; the threat
models hold the current control descriptions.

- **Redis:** signed envelopes have no nonce or expiry; a Redis writer can replay
  them, move an authenticated cached value to another key, or alter limiter state
  and WebSocket tickets. Replay impact by message type is unassessed.
  `RedisSessionHandler` is outside the authenticated marshaller; no route starts a
  session today. A feature that does should wrap it in `MarshallingSessionHandler`.
  Undecodable envelopes lack failure-transport rows; codec-refused signed envelopes
  are retried then dropped with a critical log. Rotate `APP_SECRET` only after
  draining queues. The ACL command list is source-checked, not preset-qualified:
  it allows `EVAL`, but not `EVALSHA`, `SCRIPT`, `MULTI` or `EXEC`.
- **Operator and build privileges:** Docker-proxy container inspection exposes
  environments, including `APP_SECRET`. A future PostgreSQL extension install
  runs its script with `public` in `search_path`, and the application owns that
  schema. Forgejo fork routing depends on approval because edited workflows can
  select the socket runner; AGit approval coverage is unverified. The preset
  refuses committed test secrets, but the boot check does not yet do so. The
  registry's static OpenSSL lacks `-fcf-protection`, so CET is not enforced there.
- **Authentication races and policy:** pairing completion has no lock, and the
  same-code completion race is unproven. Credential changes take the user row lock
  without the issuance timeout. `VerifyEmailHandler` checks `isDisabled()` before
  locking; confirmation racing disable remains untested. TOTP enable attempts
  have only the generic per-account API limit. Role changes deliberately rely on
  the runtime's roughly one-second role refresh rather than closing sockets.
- **Source-only boundaries:** request-created coroutines find no security token,
  and none currently reads security state. FFmpeg and ffprobe input calls were
  found to use the input clause, but filter-opened files are outside that search.
  No audio rendition currently takes a video source under the audio-only whitelist.
  Member song paths are stripped by callers rather than centrally. Public 6to4 and
  Teredo answers remain admitted when their embedded IPv4 address is public, as
  the owner decided.

## Typed roles, permissions and scopes

Owner decision, 2026-11-22: plan a separate refactor of role, permission, OAuth-scope
and authentication-attribute strings into enums, with permission-path builders.
Settle the builders' scope in that plan. Keep `security.yaml` strings and test
that they agree with the enums.

## Person credits and catalog follow-ups

Concerts need Catalog targets before Person credits. Provider-wide filmographies
need visibility rules; further MusicBrainz recording, release and work relationships
need mapping and precedence rules. See [People and credits](docs-book/part-1-operator-guide/media/library-management.md#people-and-credits).
TV scanning and playback are delivered in the November 28 checkpoint above.

## Frontend build warnings

The app, HLS and Three bundles still warn about size. At `fc8d9305` they measured
2322.71, 578.15 and 742.80 kB minified respectively. HLS is one full-feature module;
Three loads with the visualizer. Splitting needs a measured benefit and smoke
coverage of the built application.

## Admin and terminal log viewers

Physical remote-host TLS deployment is unqualified. The two-node drill passed
eight authentication, outage and recovery checks on one Docker host; it does not
establish physical-host acceptance. See the
[operator guide](docs-book/part-1-operator-guide/operations/log-viewer.md).

## Forge-neutral CI

- Dual-forge acceptance requires all gates green on the same `master` revision,
  a pull request through each forge and a scheduled nightly on each.
- Forgejo acceptance remains deferred by the owner (2026-11-05). Inspect and cancel
  stale runs through the web UI; Forgejo 15's API exposes neither job logs nor
  cancellation. The owner confirmed current runner and FFmpeg images on 2026-11-26
  in the cleanup checkpoint above; the former instruction to rebuild the October
  runner is superseded.
- Unverified: Forgejo 15 workflow-token `permissions`, socket-launched containers'
  workspace mounts on hosted runners, and hosted backend memory and disk capacity.
- Media evidence limits: the frame observer's lag tolerance assumes the constant
  frame duration of its fixtures, has no separate lagged-rate ceiling beyond 60%
  coverage, and can misclassify variable-rate input. Copy lead after a throttle
  pause is unmeasured; FFmpeg's continuing read-rate clock may release a burst on
  resume. Native pause reaches the session on the next presence report, up to ten
  seconds later. Held-frame fixtures stall about ten seconds after the last packet.
- `uniq_transcode_jobs_owner_user_id_video_id_quality_tier_name` names three of its
  five columns. Whether `session.sessions` should retain capture from only
  `listening_sessions` and `devices`, despite reading four playback tables, is undecided.
- A cancelled Forgejo run may leave its BuildKit container. Coverage comments
  interpolate the stored baseline into `node -e` as code.
- Refactoring candidates: the 1,400-line `PublicationWorkflowTest` evaluator and
  tree linter. Missing `PackageStore` tests: constructor validation, restore into
  a nonempty target and save of a missing directory.

## System overview pages

- Mermaid helper tests cover the three original flowcharts; sequence-diagram font,
  marker and no-foreignObject assertions are absent. The manually maintained
  browser page list is not checked against every Mermaid page.
- Historical solutions retain the removed task transport and combined consumer.

## Interactive manual diagrams

- Browser coverage lacks two figures on one page (shared listener, hint IDs and pin
  release), an OS theme change without the toggle and wrapped sequence messages.
- `describeDiagram` is a test-only unmatched-edge hook; do not add further hooks.
- Diagram SVG embeds its own font subset, outside page font slicing; non-Latin
  labels are untested. The fast-duration fade uses browser-default easing; the
  design specifies ease-out for the app shell but no static-site rule.

## Small-host household deployment

The [superseded small-host plan](https://github.com/baander-app/baander/blob/455808baa77b566085aebcd40b00c511413be954/docs/plans/2026-11-02-1819-feat-small-host-household-deployment-plan.md)
and [capability plan](docs/plans/2026-11-07-1804-feat-capability-and-size-deployment-settings-plan.md)
retain the 4 GB qualification. No host size is qualified. The owner deferred the
run on 2026-11-12; [System Requirements](docs-book/part-1-operator-guide/getting-started/system-requirements.md)
still carries the November 3 household-profile measurements.

- Rebuild application, worker, operator and database images from the current tree;
  the last database image lacked `baander-pooler-credentials`. The stopped attempt's
  images at `fa240b3d0` predate the merge. The existing QEMU guest is at
  `~/.cache/baander-household-vm/`; use `-m 4096` without libvirtd.
- Run three comparable repetitions of one-player, restart, recovery and replacement
  scenarios on 4 GiB with swap off, then the insufficient-memory case on 3 GiB.
  Follow KTD8 before reducing sizes; publish measured values in
  `deploy/preset/example-4gb-remux.json` and System Requirements. The agreed profile
  is 2,000 songs, 50 movies, 250 TV episodes and 1–2 streams with normal background work.
- 8 and 16 GB qualification is deferred. ARM64 and Raspberry Pi are outside the plan.
- Harness gaps: replacement does not check fixture borrowers; recovery fails if web
  or workers restart during the database outage. `Qualification.php` recovery and
  replacement logic is a refactoring candidate.
- Source installation now uses the rendered 16 GB PostgreSQL profile with 35
  connections; verify direct host tools fit its four direct connections.
- `make docs` is shadowed by `docs/` and needs a running preview; declare it phony
  or document `php scripts/build-website.php`.
- Two unanswered stats requests under load remain unexplained; the harness retries
  and records them. After a PostgreSQL crash workers stay stopped until operator
  reconciliation. Browser playback and worker-container suites have not qualified
  the profile.

## Configurable media capacity

- At the owner-selected eight software slots the reference host sustains about two
  1080p libx264 encodes. Operators using software video must lower the slots.
- The 8-video/12-audio drill and hardware NVENC, QSV and AMF checks are unrun;
  NVIDIA runtime acceptance of the device-request shape is untested.
- Existing Debian 13 volumes need `REINDEX` and collation-version refresh. Later
  PGroonga checks covered the persistent instance only.
- Execution ownership renews on the application pool (up to 120-second wait) against
  a 15-second lease; long transactions can outlast it. The control pool's one-second
  authority timeout is unproven above 8 + 12 slots.
- The application role is a pooler `admin_users` member and can pause or stop it;
  development checks need only `stats_users`.
- A racing progress write can prevent recording an encode failure. Warm-up predicts
  about 40% host cost per 1080p stream against about 21% measured for full encodes.
- Functional tests bypass transaction pooling; only worker drills expose those
  incompatibilities. `HostCpus` and the boot-row fingerprint constraint lack direct
  tests. Development compose sets no `oom_score_adj`.

## Playback destinations and notifications

The [confirmed plan](docs/plans/2026-11-01-1840-feat-playback-destinations-and-notifications-plan.md)
retains receiver grants, the local companion, AirPlay/Chromecast/DLNA adapters,
physical qualification, Cast registration and hosting for local and remote servers.
The companion must not claim or acknowledge browser endpoints: browser music and
video execution is independent of it.

Available hardware is Linux, iPhone 13 and Apple TV 4K; no Android device or suitable
Chromecast/DLNA receiver is identified. AirPlay hardware acceptance is outstanding.
Queue authorization checks tracks individually; assess a bounded Catalog batch
contract without weakening per-item checks. Safari automatic local recovery is
unavailable; ordinary playback remains. A first reload failed to resume despite
correct duration; the instrumented reload/tab-close/crash rerun passed but did not
explain the intermittent failure.

## Equalizer profiles and output assignments

- [x] Signed-in listeners can use the same named EQ profile across devices, assign it to an output, hear saved edits in active sessions, and import or export its processing settings. The [implementation plan](docs/plans/2026-11-29-1700-feat-equalizer-profiles-and-output-assignments-plan.md) covers first-load recovery and cross-device playback in eight units.
- Planning checkpoint, 2026-11-29. Six document reviewers returned no findings. The plan preserves the twelve requirements and seven acceptance examples. The [profile API](src/UserPreference/Interface/Controller/EqDeviceProfileController.php), [web selector](ui/web/src/features/equalizer/components/ProfileSelector.tsx) and [parametric editor](ui/web/src/features/equalizer/components/PEQPanel.tsx) establish the planning baseline.
- U1. A shared versioned snapshot records both EQ modes and the full processing chain. Historical settings retain their stored fields. The [contract fixtures](tests/Fixtures/Equalizer/snapshots.json) passed in PHP (2 tests, 12 assertions) and the web decoder.
- U2. The player applies ordered parametric filters and preamp. Thirteen [native browser response tests](ui/web/tests/e2e/audio-graph/parametric-eq.spec.ts) exercised rendered audio, including shelf Q at 44.1 and 48 kHz.
- U3. Profile writes return the saved revision and UTC timestamp. Assignments bind an account’s playback device and output to its profile. Four [PostgreSQL integration cases](tests/Integration/EqDeviceProfileWriteTest.php) passed with 27 assertions, including competing writes, recovery replay and owner constraints. Fresh and repeat migrations passed.
- U4. The [player reconciler](ui/web/src/features/equalizer/components/EqProfileReconciler.tsx) applies saved revisions while the panel is closed, retains local drafts and restores the account’s working preferences. Six focused suites passed 63 tests.
- U5. A listener can bind a named output or a confirmed browser audio route. Assigned physical routes can be restored after reload. The [output selection tests](ui/web/src/features/equalizer/services/__tests__/output-selection.test.ts) and related suites passed 33 tests.
- U6. First signed-in load offers unmatched browser settings as a new profile and retains the source until the listener decides. The [recovery tests](ui/web/src/features/equalizer/eq-recovery.test.ts) and prompt suite exercise ownership, retry and deferral.
- U7. Complete Bånder documents round-trip the saved chain. AutoEq and Equalizer APO correction text carries preamp and supported filters. The [exchange tests](ui/web/src/features/equalizer/profile-exchange.test.ts) and controls suite passed 19 tests.
- U8. The [signed-in browser suite](ui/web/tests/e2e/equalizer) passed 14 cases in one run with retries disabled. It exercised three installations, measured the receiving playback graph before and after reload, and verified recovery through deferral and a failed upload. The generated client created two assignments, deleted one, retained the profile and received 404 for another account’s resources.
- The [physical output check](docs-book/part-2-developer-guide/testing/equalizer-qualification.md) passed 11 checkpoints on Linux with Chrome for Testing 156. USB headphones restored their −3 dB profile and the Dell HDMI output restored its −9 dB profile, including automatic HDMI restoration after reload. The default-only browser restored a manually named output. The run recorded native graph gain and the active PipeWire route.
- Web verification on 2026-11-29 passed 4,284 tests in 365 Vitest files and all 69 browser audio-graph cases. TypeScript passed. ESLint reported zero errors and eleven warnings. The [exported API](openapi.json) regenerated cleanly, and the documentation build produced 310 pages. Eleven review lenses returned no outstanding code findings after the fixes. A follow-up review caught a saved-theme mount race. Its regression test and the signed-in recovery browser case passed after the correction.
- At revision `1c9a69cc5`, PHPStan, Deptrac, import checks and tooling checks passed. The ordinary backend lane passed 10,541 tests with 60,141 assertions. All six disposable PostgreSQL stacks applied 73 migrations and completed a second run at the latest version. The native lane passed 1,008 of 1,009 tests. In the [ranged-response cancellation case](tests/Unit/Shared/Infrastructure/Http/StreamedResponseProcessorTest.php), curl reported an empty reply when the test expected a partial transfer. All five cases in that file passed on an isolated CI-image retry (54 assertions).
- The database audits caught six assignment constraint or index names, the recovery receipt’s historical profile ID, and the fresh-install test’s expected rollback refusal and migration count. Revision `ca73e01e8` uses the full column names in the migration and Doctrine mappings. The corrected [catalog tests](tests/Integration/DatabaseNamingConventionTest.php), migration, referential integrity, profile write and assignment API suites passed all 53 tests with 681 assertions in a fresh CI stack.
- The [OpenAPI integration test](tests/Integration/OpenApiSpecTest.php) verifies the legacy working settings and the versioned snapshot as the two alternatives for saving audio preferences. It checks that their shared fields have identical constraints. At revision `bab5790a9` the corrected case passed with 45 assertions in the CI image.
- [ ] Obtain a single passing `make ci` run with full coverage. The integrated run reached its 60-minute limit with two PostgreSQL workers unfinished. A separate four-worker CI run executed all 1,794 tests assigned to those workers without coverage. Its only failure was the audio-preference OpenAPI assertion corrected above. Comparing the two result manifests with discovery accounted for all 16,389 backend cases, with zero missing or unexpected cases. Every reported failure passed a focused rerun. The timed-out run produced no complete coverage report.
- [ ] Restore a passing run of the broader [live-updates browser suite](ui/web/tests/e2e/live-updates). The suite passed seven of fourteen cases on its first run. Three of the seven failed cases passed on an isolated retry. The capacity test missed a worker diagnostic sample and took 11.51 s to produce 10,000 captures against a 10.10 s limit. The 10,000-album Timeline completed its 200-page walk and timed out during fixture cleanup. Exact-run cleanup subsequently reported zero surviving rows and zero pending changes in the fixture scopes. The record-play and owned-audio recovery cases also failed on the retry. Earlier failures of both cases on master are recorded under Quiet live-update status. In an isolated comparison on the pre-feature revision `4cb7f81d4`, the capacity producer took 11.85 s and missed the same worker diagnostics. The Timeline rendered all 10,000 albums and completed its 200 serial reads before the 90 s cleanup deadline expired.

## Bånder Audio Core in the server transcoder

- Decide public distribution of `ffmpeg-baander-static`: fdk-aac requires
  `--enable-nonfree`, and FFmpeg marks that build nonredistributable. The owner
  allowed public GHCR on 2026-11-07 before this was raised. Making it private uses
  workflow-token pulls; dropping fdk-aac removes the `fdk_aac` setting position.
- Hardware NVENC/QSV remains unqualified; compiled components alone are insufficient.
  Recheck stream-copy pacing at the FFmpeg major change and the unverified claim
  that FFmpeg 8 `-shortest` buffers ten seconds; see the
  [pacing solution](docs/solutions/performance-issues/pace-a-stream-copy-with-a-read-rate-burst-counted-from-the-seek-boundary.md).
- Recorded findings: NVENC HDR emits unavailable `tonemap_cuda`; the serial-audio
  slot test failed once under load but passes alone; the dated default-branch
  Dependabot count was 178 (3 critical, 78 high), requiring a fresh inventory.
- Decisions remain on default decoding when ffprobe cannot identify the source,
  libbac's unspecified 7/8-channel layout without container metadata, MPEG Surround
  decoder-delay trimming/draining, and unused per-segment encoders reading the live
  setting rather than the session's. The November 26 owner confirmation supersedes
  the former request to check whether Forgejo's FFmpeg image exists.

## Learning and plan maintenance

A shared durable-consumer heartbeat can hide one consumer's outage; the October 31
learnings refresh recorded this limitation without changing runtime behavior.

## OAuth pushed authorization requests and auth hardening

The [PAR plan](docs/plans/2026-11-19-1148-feat-oauth-pushed-authorization-requests-plan.md)
and [hardening plan](docs/plans/2026-11-19-2119-fix-auth-security-hardening-plan.md)
retain final-revision acceptance: browser CSP, step-up registration and web TOTP
login were untested when the preview could not start. A delegated token cannot
revoke itself through first-party `/oauth/revoke`; third-party RFC 7009 revocation
is separate work. Coverage did not finish within 3,600 seconds, despite the
3,950-test noncoverage stack pass at `3473a20c3`; see the
[coverage investigation](docs/solutions/developer-experience/coverage-runs-push-the-stack-lanes-past-the-backend-budget.md).
The November 28 full release pass does not establish coverage-budget acceptance.

## Web dependency refresh

The [maintenance guide](docs-book/part-2-developer-guide/contributing/contributing.md#javascript-dependency-maintenance)
requires explicit online advisory and patch inspection. The October 31 checkpoint
kept TypeScript 6.0.3 in web/shared for typescript-eslint's below-6.1 requirement;
site/player use 7.0.2. Nine site resolutions reduced 44 advisories to 22 and removed
the critical finding; further fixes need incompatible transitive releases. Web lint
retained moderate minimatch (fix requires v11). Three upstream dash.js peer warnings
remain, with the tested DASH path passing. These are dated inventory results.

## PHP dependency and runtime refresh

The owner ended the upgrade on 2026-10-31 with partial qualification; these limits
are not authorization to expand it. Unconfigured-session defects remain deferred,
and readonly proxy support unselected. The unchanged checker reported seven Swoole
fork findings and one Redis limiter evidence gap; review the fork and Composer
interpretation in [the inventory](packages/swoole-bundle/upstream-review.json) and
[collector](packages/baander-dev-dependencies/src/Php/ComposerEvidence.php).

- reli-prof 0.12.0 blocks newer Monolog, Webmozart Assert, Amp, Parallel and
  MonologBundle; versions and solver evidence are in the
  [dependency guide](docs-book/part-2-developer-guide/getting-started/php-dependencies.md).
- TSDuck qualification is owner-accepted blocked work: declared `tspyphp*` bridge
  functions exist neither in upstream v3.43-4549, the Docker build nor repository
  history. The PHP 8.5/FFI/PHPUnit 13 probe fails, not skips. A C++ bridge and CI
  integration require separately scoped work; no native callback/lifetime pass exists.
- Six operator-dependent tooling cases and registry thread/fuzz/container/backup
  modes remain separately unqualified. Registry release/sanitizer passed on the
  recorded derivative; the owner interrupted the thread gate.
- Historical 10,966-test results and the merge at `7aa0172fb` are not final upgrade
  acceptance. The current November 28 backend result is above; it does not imply
  AAC, media-matrix or operator/registry qualification.

## Cohesive live updates

Recorded limits: warm memory exceeded cold baselines despite reclamation; the
finite run proves no indefinite stability. Metadata conflict/deletion and
preference conflicts have component/hook proofs, not browser conflict tests. The
10,000-album Timeline has no covers and measures no image fanout. An earlier
scan-worker pair's exit remains unexplained despite later healthy workers and scan.

## Quiet live-update status

The watcher without freshness tracking has helper coverage only; label absence was
checked only while connecting. A stalled projection failed to return to current
within 30 seconds, even though the old label assertion would pass. Use a preview
with reliable stall degradation to distinguish stale refresh from environment
failure. Record-play and owned-audio cases also failed on `master`, without a cause.
The admin bell's separate relative-time helper lacks a date fallback after 30 days;
consolidating it changes old rows.

## Website feature pages

The feature-page plan's picture review by the owner is outstanding at
[the site](https://baander.app/features/). The November 28 website release supersedes
the request to check old GitHub revision `464fad883`; Forgejo acceptance remains
separate. The capture contact sheet is not evidence of the committed pictures.

- The lyrics panel reads LRCLIB output, not scanned `.lrc` lyrics. The owner decided
  on 2026-11-18 to expose stored lyrics, keeping README and library documentation:
  plan the application change, then the lyrics page, scene and pictures.
- Recorded player gaps: no shuffle/repeat controls or state despite S/R keys;
  crossfade preference has no control; player cover request answers 403.
- Playlist gaps: no remove/reorder; album add takes only its first track; numbering
  starts at zero; creation does not refresh the page; collaborators display public
  IDs; the share switch thumb overhangs.
- Library gaps: five of fifteen sample albums list tracks out of order; Recently
  Added sorts by title; album double-click fails with the side panel closed.
- Destination rename does not change the registered browser name. Admin gaps:
  clipped AAC select, seven cells in six columns, overprecise job durations and
  library types offered without implemented scanners. TV scanning is now delivered.
- Documentation mismatches: login has no passkey control; video device transfer
  lacks maintained documentation despite its browser test; radio sync uses only
  subscribed countries and the app never calls refresh; ingestion already queues
  the cover extraction described as a separate post-scan step.
- Capture gaps: intermittent login timeout; playlist-create scene untested in final
  form; hardcoded browser names; unavailable WebKit; `INSTANCE` fixture execution
  is not tied to browser `--base-url`. The font-arrival precondition once failed in
  eleven runs. The old plan's ten-page count omits its lyrics follow-up.
- Copy follow-ups: describe radio subscriptions; link radio/account entries to
  documents supporting their full claims; move or replace the fourth equalizer
  slide's device-profile claim, shown only by the first slide's picture.

## Website reference pages and fold-out menu

The package inventory page is excluded until a per-package snapshot is refreshed
with shipped images and Debian copyright-text license declarations have a rule.
Strategy and Concepts publish their source, including the competitor table and
maintenance note. Other intermittent layout shifts remain unexplained; the header
first-paint defect passed its recorded correction checks.

## Presentation register and homepage hero

Hero text, search description and social-card paraphrases are synchronized by hand
without a comparison test. Bånder Audio Core and docs-book introductions may receive
the register on request; feature pages already use it.

## docs-book rewrite

Four Prometheus gauges and the notification events `AlbumCreated`,
`TranscodeJobCompleted` and `TranscodeJobFailed` are never emitted.
`app:album:duplicates` requires a library UUID no command prints. Open policy and
verification questions: playback snapshots expose UUIDs despite public-ID payloads;
Electron CI uses Node 24 while pages say 26; the database-rotation
`pooler-credentials` procedure is source-derived and undrilled.

## docs-book rewrite follow-ups

A failing transcode steer after the party commit prevents its broadcast.
`PlaybackStateChanged` writes an outbox row on each host control, with no durable
consumer. `HW_BITRATE_MULTIPLIER` reaches diagnostics and `SegmentEncoder`, but the
uncalled `applyBitrateMultiplier()` never applies it.

## Party invitations

The plan excludes invite/join library checks, invitation discovery/decline, revoked
socket notices, invitation caps/events and a console command.

- Uninvited joins take a lock and two queries, unlike unknown IDs; equal answers
  have distinguishable timing and a known ID can briefly queue on the lock.
- Worker death after revoke/leave commit can leave other workers' sockets in the
  room; deleted membership still prevents re-entry. A failed room listener closes
  the room and returns an error after the committed change.
- End reads its host unlocked; a concurrently demoted host can end the party.
  Host-user deletion cascades without an end event or room close: decide whether
  deletion ends the party or transfers it before fixing the Auth path.
- Ended-party retention is undefined. Deleting an invitee between lookup and insert
  produces a foreign-key 500. Join maps all `NotFoundException` instances to hidden
  party; none other than the party exception is currently thrown.
- Source tracing bounds stale ORM state to one coroutine/message, not a worker's
  lifetime; this was not run. A historical `AudioTranscodeStreamTest` format case
  failed on `master` without investigation.

## Notification pane well

The owner accepted rest-state pixel differences on 2026-11-17: mood-switch partial
repaints explain most variation, but 11 pixels differ without a switch and the cause
is unknown. No CI job runs the preview-dependent `tests/e2e/styling` specs.

## Styling specs and sign-in settings conflict

- The owner retained as a product question the narrow-screen playing-track overlay
  that steals focus and closes a popover after sign-in.
- Volume snaps back until the session reports the new value; duration is unmeasured.
  Visualizer calibration, admin tabs and appearance-matrix failures predate the work
  and lack attribution.
- Recovery's managed restart broke the preview's release preparation until
  `make preview-up`; its delivery-outage case did start the repaired interruption.
- If preferences never receive an initial read, for example while live updates stay
  unready, the track retains the panel tab and volume changes are unsaved.
- WebKit lacked `libicu74`, `libxml2` and `libflite1`; no handoff pass or
  preview-backed container route is recorded.

## Cohesive operator manual

Documentation checks did not deploy, scan user media, rotate secrets, replace
workers or restore data. Worker credentials cannot provision private Discogs tokens
for queued enrichment. Coordinated app restoration, actual registry backup
RPO/RTO and whole-host capacity remain unqualified. The rewritten source bootstrap
is source-verified only.

## Local development workflow

In linked worktrees, up to three `ApplicationInventoryTest` cases fail when a
marker misses its window. `RepositoryConfiguration::local` reads the primary
checkout's `dev.local.json`, slowing configuration loading. Both
`testInterruptedCollection…` cases fail consistently;
`testShellRecoversUncertainCreationWhenCollectorIsInterrupted` fails intermittently.
All three pass in a standalone clone and with `CI=1`.
Controller tooling installed by the last `make dev-up` can lag deployed images:
the November 13 update to `60fc26b63` used an old `DeploymentProfile` argument order
and wedged the instance before migrations. Recovery required `make dev-recover`
and current `make dev-up`. A controller generation that updates with `master`, or
versioned profile requests rejected with a reason, remains needed.

## Playback investigation and evidence limits

The [subtitle playback plan](docs/plans/2026-11-29-1136-feat-subtitle-playback-and-qualification-plan.md) was reviewed on 2026-11-29. Its nine implementation units cover all twelve confirmed requirements. Browser qualification requires caption-menu selection and timed, visible output on HLS and DASH. Receiver fallback requires physical AirPlay, Chromecast and DLNA playback. The table records qualified Cinema configurations and the outstanding Safari, native-menu and receiver checks.

The [subtitle fixture verifier](tests/Fixtures/Transcode/Subtitles/verify.py) passed 32 timed FFmpeg samples and two negative controls against the tracks in `7b2cad922`. ASS and SSA use an attached font. PGS and VobSub carry distinct bitmap colors. The scoped inventory suite passed 391 tests with 1,627 assertions at `e94a7e694`. It covers adjacent sidecars, embedded tracks and fonts, language flags, and replacement of a selected asset before rescan. A same-size, in-place video rewrite that preserves file identity and timestamps within one second still requires a rescan.

At `df27a8bab`, the [asset preparation and delivery tests](tests/Unit/Transcode/Infrastructure/Subtitle/) and signed HLS checks passed 43 tests with 303 assertions. They cover a cold request followed by a ready response, cache reuse, a source replaced during preparation, and rejection of a stale grant. The inventory run including MP4 track names passed 392 tests with 1,632 assertions. At `1b8f4a414`, [encoder tests](tests/Unit/Transcode/Infrastructure/FFmpeg/SubtitleBurnInTest.php) decoded the actual output for SubRip, attached-font ASS, PGS and VobSub at the initial position, after seeking and with a one-second delay. Hardware-profile cases exercised software fallback. Cold admission checks passed 11 tests with 53 assertions.

At `991647543`, the account and series preference unit suite passed 99 tests with 313 assertions. The preference resolver restores English SDH after a temporary ordinary-English choice. The HTTP and PostgreSQL suites passed 12 tests with 75 assertions, including a competing write on two connections, rollback and stale resets. At `0448a3873`, seven web player suites passed 368 tests, covering source-time cues, paused libass rendering, native offsets and playback rollback. The generated client in `6ca0f9830` passed the regeneration check. The full web suite passed 4,131 tests across 353 files, and the production build emitted the libass worker and WASM assets. Receiver-command checks at `196c36b1d` passed 74 web tests and five Session tests with 27 assertions. The command signal reaches asset loading and signing at `f0c6e8194`. Four affected web suites passed 330 tests. The CI image passed full PHPStan, both dependency checks, import checks and tooling format and analysis. AirPlay, Chromecast and DLNA still need physical results.

The signed Matroska HLS checks passed on Chromium 156.0.8078.80 with hls.js 1.7.4, both at startup (`ec6e8b459`) and after a six-second seek (`b14e3303a`). The [adaptive playback runner](scripts/test-transcode-adaptive-browser.sh) checks active cue timing on that path. The CI image passed 50 worker and message-routing tests with 359 assertions at `1e0b08534`, including a four-second source origin. At `fdcaed876`, the capture inventory passed six tests with 1,979 assertions. Two PostgreSQL tests with 461 assertions checked that committed series preference changes reach only the owning member, including deletion and rollback.

At `701083a15` the web suite passed 4,152 tests across 354 files. TypeScript, API client regeneration, the production build and its manifest check passed. This revision hands native caption selection to the catalog when the inventory arrives after the video starts. At `f51002e5b`, 47 CI-image tests with 341 assertions covered signed assets, HLS, inventory and confined sidecar reads, including a nested sidecar and a symlink pointing outside its library. The scoped PHPStan check passed.

The web suite passed 4,156 tests across 355 files before the HLS ownership correction. At `fbc3a5266`, hls.js stops loading and removes its own subtitle tracks when Cinema takes over. The full web suite then passed 4,158 tests across 355 files. The two [HLS adapter](ui/web/src/features/catalog/hooks/hls-playback.ts) suites passed 34 tests covering inventory at startup and inventory arriving after playback began. TypeScript, the production build and its manifest check passed. The worker image matched the checkout's PHP, migrations, worker fixtures and 501 assets referenced by the web manifest. At `27409bae2`, PostgreSQL stored all 21 supported rejection reasons and preserved existing command records. The two focused [storage tests](tests/Integration/PlaybackStoreContractTest.php) passed 24 assertions. The [fresh-schema suite](tests/Integration/InitialSchemaMigrationTest.php) passed 26 tests with 509 assertions, including rerunning the migrations and applying a later migration.

At `048d77149`, opening Settings after a keyboard seek no longer repeats the seek. The timeline still commits an unfinished pointer drag on blur. The [timeline regression tests](ui/web/src/features/catalog/components/__tests__/CinemaTimeline.test.tsx) cover both gestures. The web suite passed 4,160 tests across 356 files. TypeScript, the production build and its manifest check passed, and the generated API client matched the checkout.

The [deployment continuity drill](scripts/test-two-command-deployment-container.sh) passed all eight [Chromium browser phases](ui/web/tests/e2e/two-command/browser.mjs) on 156.0.8078.80 with product `048d77149`, harness `d1c24223f` and worker image `sha256:f7638b48e2929bddbd9b0325d3e08434327b0e5000dda79b55e487911a5d9590`. Four playback requests converged on one session. Each of its three embedded text tracks returned a retry response while cold, then served the timed WebVTT cues. Tampered signatures returned 403. Cinema retained Forced or Off across source seeks and across signed-URL renewal while paused and playing. Neither renewal submitted a source seek. The browser recorded 22 subtitle observations across the lifecycle. Web replacement, worker recovery, completion and replay passed. All three retired subtitle URLs returned 404 with their bytes still present. The drill exited 0 and verified cleanup with no surviving managed resources.

On 2026-11-29, `make ci` passed its static checks and ran 16,345 backend tests with 172,970 assertions across eight lanes. Nine cases failed on four test expectations. The run exited 2 and did not publish merged coverage. All nine cases passed after the test corrections. The reruns covered the PostgreSQL partial index (7 tests, 171 assertions at `4043f701e`), the OpenAPI capability list (1 test, 87 assertions at `bc536ac86`), message codec registration (1 test, 63 assertions at `5146ef425`) and signed delivery (190 tests, 8,157 assertions at `746e6f1cd`). The last suite verifies that an unavailable owner still gets HTTP 409 and cannot read the stream. The standalone codec suites also passed 53 tests with 194 assertions.

The first complete Cinema matrix finished on 2026-11-29 at 13:43:37 UTC against product `15300cc2c0d47cce50d3b097ef0435396a177fdb` and worker image `sha256:8c4f5f905fa497b29ec17282546dd84ae4ba544e07323f0a59d9b6552aedfb3f`. Chromium 156.0.8078.4 and Firefox 157 each have passing evidence for 13 standard matrix cases and one separate three-track sidecar flow. Chromium passed 12 cases in one batch and two in a rerun after the screenshot timing was corrected. Firefox reran six cases that exercised the changed renderer and the sidecar flow. Seven unaffected Firefox results carried forward. Owned fixture and browser manifests were empty after cleanup.

The HLS ownership rerun finished at 15:08:44 UTC with product `fbc3a5266` and worker image `sha256:91d21d6658beb4ba69180f419b71d69b0eaca0f4a52777d5d815440379800413`. Chromium passed all seven HLS cases in 6.1 minutes and Firefox passed all seven in 7.1 minutes. Each run covered the six embedded formats and the three-track sidecar flow. All 14 passed on the first attempt with zero uncaught page errors. On both engines, the SRT fixture exposed nine catalog tracks, one per track element. Only the selected track was showing at source seconds 2, 4 and 2 after seeking. Normal and explicit Normal produced identical pixels. Large increased the visible glyph area on both engines. Browser and fixture cleanup completed. [Chromium SRT with Cinema controls](docs/verification/subtitles/hls-ownership-chromium-srt.png) · [Firefox ASS with its attached font](docs/verification/subtitles/hls-ownership-firefox-ass.png)

| Check | Chromium 156.0.8078.4 | Firefox 157 | Evidence and limits |
| --- | --- | --- | --- |
| SRT, WebVTT, ASS, SSA, PGS and VobSub over HLS | 6/6 passed | 6/6 passed | Paused, playing and Off in [Chromium](docs/verification/subtitles/chromium-hls-final-viewer.png) and [Firefox](docs/verification/subtitles/firefox-hls-final-viewer.png) |
| Same six formats over DASH | 6/6 passed | 6/6 passed | MPD playback in [Chromium](docs/verification/subtitles/chromium-dash-final-viewer.png) and [Firefox](docs/verification/subtitles/firefox-dash-final-viewer.png) |
| Original MP4 with native text | 1/1 passed | 1/1 passed | Zero producer jobs. [Normal, Large, playing and Off](docs/verification/subtitles/original-mp4-final-viewer.png) |
| Indexed SRT, WebVTT and ASS sidecars | 1/1 flow passed | 1/1 flow passed | Signed `x` keys and source-time cues on the same copy producer. [Three distinct marks and Off](docs/verification/subtitles/sidecars-final-captures.png) |
| Remembered series choice | 1/1 scenario passed | 1/1 scenario passed | [Selection and persistence across episodes and devices](docs-book/part-2-developer-guide/testing/subtitles.md#complete-the-browser-checks) |
| Browser-native caption menu | Open | Open | No shipped route exposes the native controls |
| Safari native HLS | — | — | Open. Requires a real Safari result |
| Physical AirPlay, Chromecast and DLNA | — | — | Open. Requires visible burn-in on each receiver family |

The matrix uses the real caption menu and decoded frames. It checks cue entry, Off, clearance at source second 4 and seek return to second 2. Paused screenshots show the controls above and below the picture. Playing screenshots retain the controls in their ordinary visible or faded state. Native SRT also retains strict idle-state evidence. The [Normal/Large comparison](docs/verification/subtitles/native-text-large-final-viewer.png) keeps viewport, source time and video geometry fixed and includes the full player. Text and client-rendered ASS/SSA retain the copy producer; PGS and VobSub select video encoding for their own tracks. The corrected-renderer runs reported no page errors.

At `d0b929453`, the libass WASM worker renders the subtitles and the player draws them on its HTML canvas. The Firefox cases passed with the correct glyphs and no uncaught page errors. The final harness file digests were `6ca463489438` for the matrix, `d0a20b15d4ff` for the capture helper and `e6d80a5442d9` for the sidecar spec.

Earlier Chromium HLS captures show [SRT](docs/verification/subtitles/chromium-hls-srt-on.png)/[Off](docs/verification/subtitles/chromium-hls-srt-off.png), [WebVTT](docs/verification/subtitles/chromium-hls-webvtt-on.png), [ASS](docs/verification/subtitles/chromium-hls-ass-on.png), [SSA](docs/verification/subtitles/chromium-hls-ssa-on.png), [PGS](docs/verification/subtitles/chromium-hls-pgs-on.png) and [VobSub](docs/verification/subtitles/chromium-hls-vobsub-on.png). Other captures show [DASH/original native text](docs/verification/subtitles/chromium-dash-and-original-native-text.png) and [DASH styled/bitmap timing](docs/verification/subtitles/chromium-dash-styled-and-bitmap.png). The initial SRT pass followed `0dfbd68f9`. The early crops hid the controls to isolate subtitle pixels. The final captures show the picture as the viewer saw it.

The [series-choice browser case](ui/web/tests/e2e/playback-destinations/series-subtitle-choices.spec.ts) passed on Chromium 156.0.8078.4 in 2.9 minutes after the fresh-load correction in `32a3df050`. Firefox 157 passed the same case in 2.3 minutes on the isolated preview at `15edf5157`. Fixture and browser cleanup completed on both engines. English SDH remained at version 1 through the `s3` → ordinary-English `s2` → restored-SDH `s4` sequence across episodes and browser contexts. Explicit Off persisted at version 2. Another series used the member's French default and selected Off. Another member retained source-default `s2`, then selected Off after enabling forced-only with no forced track. The API and player agreed. The [retained result table](docs-book/part-2-developer-guide/testing/subtitles.md#complete-the-browser-checks) records the selected keys and saved versions. The [Session regression suite](tests/Unit/Session/) passed 236 tests with 1,325 assertions, covering fresh loads after Stop or endpoint release while preserving live continuation and explicit choices.

The [coordinated video runtime](ui/web/src/features/catalog/components/VideoPlaybackRuntime.tsx) mounts the Cinema controls for every shipped web route. Qualification of the browser’s own caption menu remains open because no route exposes its native controls. The [qualification guide](docs-book/part-2-developer-guide/testing/subtitles.md) tracks this separately from visible Cinema captions and Safari native HLS.

A lost admission response can strand an allocated producer without a browser
session ID. Reconcile by Playback client-session identity; cancellation must target
the former admission and preserve a successor. See
[playback controls](docs-book/part-2-developer-guide/development/video-playback-controls.md#audio-tracks-and-timing).

The historical 24.64-second native frame versus 24.60 callback mismatch did not
recur with diagnostics and remains unexplained; it selects no tolerance change or
new implementation. [Sparse playback](docs-book/part-2-developer-guide/testing/adaptive-playback.md#sparse-movie-playback)
retains the evidence. Qualification boundaries, not automatically selected work:

- Safari/native HLS, untested DASH browser/subtitle configurations, full live
  FFmpeg DASH EOF, formal CMAF, interactive audio switching and browser-native
  caption-menu/pixel behavior are unqualified. The native pressure observer still
  assumes the old HLS muxer.
- Variable-rate gaps, discontinuities, other origins, containers, hardware and
  untested browser/format combinations are outside measured cases. A
  [selected endpoint](docs-book/part-2-developer-guide/testing/movie-endpoint-playback.md#selected-video-endpoint-playback)
  is qualified only for calibrated metadata; missing/stale metadata is estimated.
  Existing checks do not establish general cache or performance acceptance.
- BT.2020 SDR and PQ/HLG software checks do not certify general HDR playback,
  complete vectors, display gamut or Dolby Vision. See the
  [media testing guide](docs-book/part-2-developer-guide/testing/media-and-playback.md).
- Native codec acceptance depends on the release path: reference tests omit
  34-band/phase decoding, listening and HE-AAC IPC/bridge acceptance. The 6% HE-AAC
  CBR gate did not establish the original 5% target. These gaps do not select unused
  work or reopen intentional codec design decisions.
- Broader scan, transcode and producer transaction boundaries remain in their
  guides; directory publication does not complete the event-producer audit.

## Movie transcode recovery

The November 29 change targets 15-minute movie seeks, manual quality changes
and PGS burn-in toggles. The worker reduces preroll when packets cover the
shorter interval. The player preserves the latest control intent and buffers
up to six contiguous seconds before resuming a restored encoded position.
[Reviewed plan](docs/plans/2026-11-29-2110-fix-movie-transcode-recovery-plan.md)

- Native publication for the reported movie reached the seek target in 20.133 s,
  down from 50.665 s, and in 20.900 s with PGS, down from 44.569 s. Separate
  fixture spot checks covered cold and warm NVMe and HDD. Chromium on the older
  worker displayed the target at 17.157 s and then waited 4.177 s for its first
  refill. [Measurements and conditions](docs/verification/movie-transcode-recovery.md)
- Focused checks passed 203 worker and command tests with 1,606 assertions, 47
  native media tests with 5,362 assertions and 101 player hook tests. Web typecheck
  and lint, CI-image PHPStan and architecture checks, and local tooling checks passed.
- The older player suite now provides buffered media and waits for metadata on
  restored attachments. The 16 failures reproduced before the fixture update.
  Both player suites passed all 336 tests, and the full web run passed 4,317 tests
  across 372 files. [Player test fixture](ui/web/tests/features/catalog/hooks/useBaanderPlayer.test.ts)
- Open checks include the refreshed worker in Chromium and Firefox, live playback
  with one video slot, repeated browser timings on NVMe and HDD, and the remaining
  CI-image checks. A matched Plex comparison requires an equivalent local setup.
  The disposable one-slot runner checks each container's effective profile and
  uses the preview's picture and audio observer. Its focused selection and
  checkpoint tests passed. [Browser runners](docs-book/part-2-developer-guide/testing/adaptive-playback.md#long-movie-controls)

## Registry release acceptance

[Registry release acceptance](relay/README.md#release-acceptance) retains whole-host
budgets; container limits or brief local smoke cannot satisfy them.

- Supply five target hosts or an agreed equivalent for the optimized 1-CPU/512-MiB
  whole-host profile, including snapshots, compaction, catch-up and backup upload.
  Sanitizer workers may be larger.
- Choose a stable runner and accepted performance baseline before enforcing
  regressions above 10%.
- Reserve a 24-hour workload; compare equivalent post-warmup quiescent windows and
  fail sustained RSS growth above 1 MiB/hour or 10% of baseline.
- Obtain the actual S3-compatible destination; qualify encrypted/versioned
  five-minute backups and isolated restoration with five-minute RPO and 30-minute
  RTO. Disposable TLS upload and offline restore do not qualify that destination.
- Access to `de`, `ca`, `sg`, `au`, `fi` is unavailable (owner confirmed 2026-10-04).
  Qualify five voters, volume-preserving rolling upgrades/bootstrap guards, no
  acknowledged-data loss after two-voter failure and leader recovery in 30 seconds.
- The default-branch nightly is locally verified, but hosted activation and a
  scheduled run remain unverified. Follow the
  [nightly procedure](relay/README.md#nightly-qualification-and-retained-diagnostics).

## Application release acceptance

- Rehearse backup restoration before migration rollout under the
  [upgrade guide](docs-book/part-1-operator-guide/maintenance/upgrading.md); this does
  not reopen qualified fresh-install/migration behavior.
- Resolve notice, provenance and embedded-dependency gaps before release-image
  redistribution. Keep evidence in the
  [application review](third_party/inventory/application-review.md), follow the
  [collection procedure](dev-docs/application-packaged-inventory.md) per artifact
  and preserve [THIRD_PARTY.md](THIRD_PARTY.md) boundaries. Registry inventory is separate.
- Qualify reproducibility and reference vectors only for the active codec/DSP paths
  selected for release. [DSP guidance](packages/dsp/README.md) defines evidence;
  browser graphs certify no native codec and unused modules create no release task.
- Record first-production-release evidence. There are no production deployments;
  remove the temporary [AGENTS.md](AGENTS.md) policy only on the owner's explicit
  first-release announcement, not a tag, build or preparation.

## Deferred scope

`ui/rn`, including Android/Android TV, remains owner-deferred (2026-10-05); no
feature/API/tooling reconciliation or CI lane resumes without the owner's decision.
The separate `ui/android` app was owner-removed on 2026-10-26. Essentia stays outside
scope under [AGENTS.md](AGENTS.md).

## Earlier acceptance and limits

These are recorded constraints and potential follow-ups, not blanket authorization
to resume old work. Later checkpoints take precedence over their dated failures.

### Geist and Noto typography

First-paint measurement is missing; stylesheet measurement was 456 kB raw/157 kB
compressed, including about 412 kB of font rules. Styling failures are collected
[above](#styling-specs-and-sign-in-settings-conflict). Considered but not selected:
combine song title/language maps; add content language to radio genre chips; address
possible WebKit caret centering with 2.0 line-height inside a 2rem field.

### Website typography page

Korean samples need native-speaker review. Geist's Latin slice lacks `↗`, so the
header takes it from Noto Sans SC.

### Website layout stability

Fallback scaling cannot match every line: inline-code prose and full-width headings
can wrap differently; medium fallback is 1.5–2.4% narrow. Linux Chromium full hinting
can gain a line. Diagram pages and Firefox are outside the shift measurements.

### Source-installation documentation

The recorded check used a named checkout volume, controller container for PHP,
disposable self-signed TLS and internal networks. It did not qualify literal host
PHP, external providers, other media workflows or hardware. The
[installation guide](docs-book/part-1-operator-guide/getting-started/installation.md)
has the current procedure; history retains adaptations and counts.

### AAC codec gap closure against the fdk-aac upstream

The [codec comparison](packages/baander-audio-core/docs/codec-comparison.md),
[Apple probe](packages/baander-audio-core/docs/apple-aac-probe.md),
[reference comparison](packages/baander-audio-core/docs/reference-comparison.md) and
[codec README](packages/baander-audio-core/docs/README.md) retain detailed figures.

- LD-SBR windows/grid, RVLC escape tables and HCR rules were written without
  standards tables and only round-trip internally; low-delay DRC is absent.
  ELD/LD-SBR, RVLC and HCR interoperability is unrun.
- USAC harmonic transposition, PVC and inter-TES lack reference streams;
  stereoConfigIndex 2 is construction-verified only.
- MPEG Surround TTT mode 0 and centre-subtraction 2/3 are construction-only because
  libxaac breaks there. Differences above about 48 dB cannot match its fixed-point
  weights. Object type 30 has only in-band comparison (at least 40 dB); SBR input,
  low-delay spatial/temporal paths and ELD lengths other than 512 lack streams.
  7.1 trees, HRTF/binaural and 3D are refused. No third-party encoder stream was run.
- Planned xHE-AAC exclusions: LPD, live loudness leveling, 8:3/4:1 SBR, MPS 212
  residual/phase coding and USAC surround input. One-pass figures cannot enter their
  own fixed-configuration stream. Metering handles six channels, not 6.1/7.1.
  FFmpeg LATM rejects USAC; the gate uses MP4.
- Night gain stops at -31.875 dB and cannot hold -1 dBTP near/below -47 LUFS. FDK
  loses configuration-boundary frames in chunked input but decodes frame-by-frame.
  Corrupt-speech synthesis stays finite but can peak near 1e13. Ten-minute libFuzzer
  runs per harness lack the local clang runtime.
- Quality/speed follow-ups: afterburner speed (36× versus FDK 83×/Apple 79×),
  xHE-AAC at 24–32 kbit/s, Apple TVBR/sparse tonal quality (0.17–0.19 PEAQ ahead at
  128–160 kbit/s), TVBR scale (quality 50 about 230 kbit/s), conflicting PEAQ/ViSQOL
  above 192 kbit/s, Apple coupled-stereo SBR/additional sinusoids, xHE-AAC rate
  accounting/low band and decoder loudness default.
- Listening, ISO conformance and speech/44.1-kHz/multichannel/low-delay comparisons
  remain unrun across tiers.

### Development controller image identities

Changed applied migrations and pruned operator images can require a data reset,
with owner approval. The old `preview-fd790a887b6899cb` had five rewritten migrations.
There is no reset command; the owner-approved November 11 reset removed volumes,
networks and the instance state directory manually.

### Movie playback on growing presentations

- A crash/offline tab retains ownership until 30-second registration expiry and
  “Play here anyway.” Siblings encoding below playback speed are not offered;
  each join replaces one attachment.
- Inferred end reasons can label a cancelled, still-shared job expired and restart
  it. EOF restoration holds 250 ms with a one-second backstop because hls.js EOF is
  not visible to the hook.
- Historical Chromium proof released before registration; Firefox bound the proof
  to the change. Registration now also releases the reloaded page in all engines.
- Same-user incarnation IDs can disclose/mark that incarnation's commands shown,
  blocking settlement. The player hook has over 1,100 lines and about twenty manual
  restart resets. Finished sessions wait for the 24-hour cache sweep, not job cleanup.

### Releasing a browser runner that went away

Hidden-tab throttling can age a close proof past 60 seconds, requiring the override
following 30-second expiry. Crashes/kills/discarded mobile pages send no report.
Chromium covers close and override; only two of five Firefox cases passed (close
released in 74 ms; navigation did not within eight seconds). Server logging is the recorded next step to
distinguish an unsent from a lost keepalive request. Duplicated tabs and BFCache have
unit/PostgreSQL coverage but no browser spec.

### bAAC exact arithmetic

Same-compiler stream checks need a second Linux compiler to detect regressions.
Published speed/decoder figures used fast-math; missing FDK/libxaac prevented a
rerun. MSVC/other toolchains lack these flags; other C libraries are unverified.

### Master CI repair

The November 28 full release pass supersedes the earlier unreported full-backend
result. Coverage-budget acceptance remains under [OAuth](#oauth-pushed-authorization-requests-and-auth-hardening),
registry load-smoke intermittency under the November 26 cleanup, and dual-forge
acceptance under [Forge-neutral CI](#forge-neutral-ci). Random test-order seeds can
still expose order dependencies.

### Playback session entities

- Eleven `schema_filter` tables and existing DBAL stores remain unaudited against
  the ORM rule; this neither approves them nor selects conversion. DQL cost with
  production `cache.system` is unmeasured; the in-memory-cache control benchmark
  costs two more statements and 1.26× time, within its 1.5 bound.
- The November 11 source-only cascade audit found 51 joins (39 CASCADE, 12 SET NULL)
  in 33 files, no mapping cascade/orphanRemoval or listener-added association.
  No reachable failure had all three conditions: managed child, ORM parent delete,
  later writing flush. Three near-boundaries lack regression coverage: image pruning
  depends on uninitialized owners; album/movie deletion omits some child detachment;
  self-deleting users already hold managed tokens. Tests and long-running workers
  were not fully traced. Reconcile later album-merge fixes before selecting changes.
- The media-control gate was unrun at that checkpoint. `register()`,
  `saveTransfer()` and `insertCommand()` require `lockSession()`'s account lock;
  only the coordinator calls them, docblocks state it, and tests do not enforce it.
  Overlapping cleanup can count a job another run deleted.

### bAAC lossless mode

The owner accepted the November 12 size-gate failure: 37/38 gates, all streams
bit-exact; 96-kHz/24-bit piano is 9,821,712 bytes versus FLAC's 9,795,735 (0.27%
larger). Damaged-frame search can spend its budget and skip the next frame.

- Better compression needs its own plan, a fourth fresh held-out set and new run.
  Server lossless rendition and wrapper FLAC support are separate plans; the wrapper
  decides C-struct versioning. FLAC fragmented MP4, Electron bridge and browser
  acceptance belong to the delivery feature.
- ARM/MSVC speed is unmeasured; MSVC writes Rice codes without AVX2. Harness
  selftests lack CI/numpy. Until `audio-core-v0.2.0` publishes, installs build from
  source and `aac-native-v0.2.0` remains held.

### Bånder Audio Core rename

- Recheck release/prebuild remote state before rerunning: on November 14 the release
  was absent after Linux/Windows/macOS x64 success and unassigned macOS ARM64 in
  run 43478502093. Four prebuilds, SHA256SUMS and clean desktop fetch remain unqualified.
- macOS/NEON, Windows binding and changed-cache-key CI acceptance were not recorded;
  only immutable install ran after the final binding change. Forgejo remains deferred.
- Move benchmark work from `/home/martin/dev/baander-baac-lossless` into
  `packages/baander-audio-core/bench/`: copy `work/heldout/runs.json`, run
  `./rename_ledger.py work/heldout/runs.json` then `./setup-refs.sh` without
  `--lossless-only`. Do not inspect the fourth set first.
- Later artifact checks cover search/themes/narrow layouts, not manual visual
  acceptance after the rename.

### Scan artist credits, song lengths and lyrics outcomes

Owner decision, November 14: keep a multi-artist tag whole during scanning and split
it during matching. A byte-change retag, including ReplayGain, replaces hand credits.

- Separate deferred work: album identity across directories (`app:album:merge`
  handles duplicates); catalog-wide hash identity for files in multiple libraries;
  non-ASCII genre slugs and Unicode-normalization artist duplicates (none seen in
  real libraries); forced-sync rename/wrong-ID path (unreachable today).
- Import-handler/`PreparedSong` size is a refactoring candidate. Enrichers do not
  share import genre locks; concurrent slug creation can fail and album enrichment
  logs/continues. Locking needs a separately scoped transaction around its flush.
- Recheck the postgres-remediation Doctrine reference's dated version list.

### Matching follow-ups

- Old queued lyrics jobs without the queued flag fail decoding on upgrade and hold
  songs a day; running bulk fetches are lost until later. Held match requests keep
  due times and run within an hour.
- Unchanged-count review albums are not resubmitted: “Ten Thousand Fists” needs
  manual match selection among tied 14-track editions. The LRCLIB pause has seen no
  real 429; HTTP-date Retry-After falls back to 5/15 seconds and may retry early.
  Clearing `lyrics:lrclib:pause` is the only early release.
- Match leases are not renewed: after 15 minutes a second worker repeats provider
  requests, although locking/recheck prevents another write. No preview album merge
  was possible; real-matcher `AlbumMergeTest` covered fourteen tests.
- Worker keepalive can interrupt webhook backoff and Discogs/Spotify/TMDB waits;
  those adapter paths were unreachable by workers in the recorded tree. A regression
  test against MusicBrainz's former interruptible sleep is missing.
- Refactoring candidates: shared provider User-Agent, duplicated candidate ranking,
  `nextRequestDueAt()`'s requested-row scan and LRCLIB sleep closure versus
  `SleeperInterface`. 4 GB acceptance remains above; review-bound albums can keep
  matches below 100 at the two-hour deadline without naming the album.

### Matching leftovers

- A pre-merge play write can overwrite the folded count or lose the source album;
  a concurrent target favorite can fail with unmapped 23505.
- Artist sync requeues fully locked empty fields unnecessarily; six fields are
  repeated in handler/helper/query. Import-only credited artists fill on the next
  admin sync. An outage postpones all later fills by 5/15/60 minutes; nonlookup
  redirects count as outages and retry three times. Cancelled fills await their due
  times; unsent requeues can remain marked a day. In-memory and Redis stores lack
  shared contract cases. Merged release/recording IDs still report as outages.
- Separate deferred work: stale-copy album/cover edits, unlocked repair of known
  songs, stale `credits` marks on artist deletion, one failed request ending an
  import's other matches, dangling favorites after outright deletion, and movie
  deletion gaps formerly shared by album deletion.
- Refactoring candidates: eight-argument `ArtistCreditInput` lock helper, four merge
  adapter loops, artist/lyrics job records and the two match-writer text helpers.
- The concurrent-import solution's point 2 cites a removed assigner; refresh it with
  learnings. The worker runtime inventory had fifteen broken links before this work.

### PGroonga cleanup race

`PgroongaLeftovers::clear()` lacks `lock_timeout`; uncancellable lock holders can
stall to the lane budget. Its guard exempts an entire file after one helper call,
including later cleanup. `pgroonga_list_broken_indexes()` is untested on broken 4.1.0
indexes; 4.0.5 raised “object isn't found.” Deferred separately: template databases
instead of about 500 migrations/run, production PostgreSQL settings in test stacks,
a current-image check for local `baander-database:latest`, and upstream collision
reporting.

### Lyrics effect toggle and song browser panes

The pane fix lacks a layout-capable browser test; jsdom cannot cover it. Its dated
checkpoint ran neither web build nor Firefox/Safari.

## Completed work and evidence

The [November 28 roadmap](https://github.com/baander-app/baander/blob/455808baa77b566085aebcd40b00c511413be954/ROADMAP.md)
preserves every delivery, suite count, exception and earlier archive reference.
The commands below open the roadmap, list the plans and read the TV series plan.

```sh
git show 455808baa77b566085aebcd40b00c511413be954:ROADMAP.md
git ls-tree -r --name-only 455808baa77b566085aebcd40b00c511413be954 docs/plans/
git show 455808baa77b566085aebcd40b00c511413be954:docs/plans/2026-11-27-1827-feat-tv-series-libraries-plan.md
```

The cleanup retired the security audit, pipe-operator inspection, TV series
libraries and website design system plans. The older two-command worker design
and small-host household profile were superseded. The worker qualification
limits and the 4 GB household qualification remain open. Twelve plans remain
in `docs/plans/`, including both deferred React Native plans. All six archived
blobs are readable at the pinned revision. The 59 local roadmap links and six
incoming fragment links resolve.

The same revision records the Symfony 8.1.12 update and ownership drill, the
VAPID fix and the README introduction.
