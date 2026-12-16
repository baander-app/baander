# Baander roadmap

## Resume here

Choose work from the [retained plans](docs/plans/) and the open items below. Each
section lists only what is still open. Delivered work and its evidence are in git
history: the commits, the plans, and the roadmap as it stood before the prunings of
2026-12-13 (`git show 0c908102d:ROADMAP.md`) and 2026-12-14
(`git show af78d8652:ROADMAP.md`, and `git show 1c0f1a7e6:ROADMAP.md` for the
roadmap batch of that day). `git show b5820dcdd:ROADMAP.md` holds the full record of
roadmap batches two to four.

Next, in this order (2026-12-16, 18:30 CET: master `64d3d09d2`; CI run 49832069922 on
`e78e83615` passed, and run 49852262924 on `398d70e8e` failed two timing-bound checks
that batch six did not change; see [Master CI](#master-ci)):

1. The [test runner consolidation](#test-runner-consolidation): U1 to U10 and U12
   landed, with the phase review's fixes. U11 holds: the replay of 2026-12-16 put the
   saving at 2.6% over the newest 50 runs and 13.9% over the six whose base follows the
   consolidation, and the first scheduled full run failed one test that had failed
   before, which batch six fixed. U11 waits for a passing scheduled full run, and a
   third replay follows once the newest 50 runs all have a base that follows the
   consolidation.
2. The sixth batch ([plan](docs/plans/2026-12-16-1640-fix-roadmap-batch-six-plan.md))
   has landed. A lease helper's reply settles in the tick that reaps the helper (U1,
   `86bceaf59`; [Master CI](#master-ci)). Unit tests pin an artist merge's third
   failed attempt and its rethrow of another key (U2, `bb2991ffc`) and the
   `/checkpoint` wait's read after its deadline (U3, `c70bf581d`), the two paths
   batch five's review named. Email verification refuses an account disabled while it
   waited (U4, `df544bc96`), and a pairing code completes once (U5, `398d70e8e`); see
   the [security residuals](#residual-risks). The web workflow tests no longer
   inherit the caller's Docker target (U6, `b0e15d14b`). Open from the simplify
   review: the race helpers U4 added in `tests/Fixtures/Auth/SessionRequestRaces.php`
   repeat the child-request, lock-wait and sign-in code that
   `PasswordChangeSessionRevocationTest` and `GuestSetupRedemptionTest` each keep;
   moving those two tests onto the trait is a refactor of its own, because their
   passwords, sign-in signatures and kernels differ. The slot-stage gap in
   [playback waiting feedback](#playback-waiting-feedback) stays open with its
   diagnosis. The batch's code review (eight reviewers, `e78e83615..398d70e8e`) found
   no defect. `64d3d09d2` applies the one hardening it named: a pairing session's lock
   now refuses to run outside a transaction. Its other residuals are recorded: no test
   pins U1's second status read ([Master CI](#master-ci)), and a repeated pairing
   completion is not bound to its caller ([security residuals](#residual-risks)).
   Greptile was retired the same day ([record](#greptile-retired-2026-12-16)).
3. The fifth batch ([plan](docs/plans/2026-12-16-1205-fix-roadmap-batch-five-plan.md))
   has landed. Published-media coverage compares a cursor in whole ticks, so a paused
   seek a float step below a segment's end waits for the next segment (U1, `bb1e383f4`;
   the `worker-firefox` entry in [Master CI](#master-ci)). An artist merge retries a
   move that meets a duplicate the target gained while it ran (U2, `f81adc241`; the
   [November backlog](#roadmap-open-items-2026-11-26)). The log-agent tests tick until
   the state they assert, and the agent writes its final checkpoint answer atomically
   (U3 `0baa10cb2`, U4 `b5820dcdd`; [Master CI](#master-ci)). The replay ran again (U5,
   item 1); U6 did not start, because the share is under a tenth and no scheduled run
   has passed. The feature review (six reviewers, `f8a3e460d..b5820dcdd`) found no
   defect and named two untested paths, the `/checkpoint` handler's read after its wait
   loop and an artist merge's third failed attempt and its rethrow of any other
   constraint violation; batch six tested both (item 2).
4. Batches two to four ([two](docs/plans/2026-12-15-1214-fix-roadmap-batch-two-plan.md),
   [three](docs/plans/2026-12-15-1811-fix-roadmap-batch-three-plan.md),
   [four](docs/plans/2026-12-15-2123-fix-roadmap-batch-four-plan.md)) have landed with
   their reviews' findings applied. Open from batch four: no test runs the Blu-ray
   runtime through the end of a timed still or reaches the read budget's two call sites
   in its navigator; both need a Blu-ray fixture that answers with a finite still or
   with events only, and authoring one needs tsMuxeR, Disc Forge Studio and the HD
   Cookbook sources, which no host or image here has.
5. Moving the Forgejo FFmpeg tag is set aside: the owner said on 2026-12-16 to ignore
   Forgejo. See [Master CI](#master-ci).
6. `registry-backup-quality` has a BuildKit cache and `production-image`'s time is
   explained (a cold build by design, kept); the first `master` run with the cache
   shows its saving. See
   [Test-suite running time](#test-suite-running-time-2026-12-12).

[Master CI](#master-ci) lists the checks failing on `master`. The
[night disc playback checkpoint](#disc-playback-checkpoint-2026-12-02-night) lists the
remaining disc work, and the [disc security review](#disc-security-review-december-2026)
the findings its fix plan left open. [Watch parties and jams](#watch-parties-and-jams)
and [playback waiting feedback](#playback-waiting-feedback) hold what their delivered
plans left open. The [November backlog](#roadmap-open-items-2026-11-26) covers selected
repairs. [Registry acceptance](#registry-release-acceptance) and
[application acceptance](#application-release-acceptance) describe the evidence needed
for release. [Deferred scope](#deferred-scope) records work the owner has set aside.

The [testing guide](docs-book/part-2-developer-guide/testing/README.md) covers
verification, [CONCEPTS.md](CONCEPTS.md) defines project terms, and
[AGENTS.md](AGENTS.md) records standing decisions.

## Master CI

GitHub CI runs 49784411772 on `cb68a716d` and 49797595806 on `bb1e383f4` (2026-12-16)
passed every job (29 passed, 1 skipped); the first built `production-image` with both
TSDuck hardware SDKs pinned. The two runs after them each failed one test. Batch six
reproduced and fixed the first failure; the second was not reproduced. Run 49832069922
on `e78e83615` passed. Run 49852262924 on `398d70e8e` failed two checks that batch six
did not change (the second and third entries below); the run on `0cd2f68a5` was
cancelled when the next push superseded it.

- The first scheduled full run, 49819746871 on `bb1e383f4` (cron 03:17 UTC, started
  14:27 UTC), failed
  `LeasedWorkerRuntimeTest::testUnconfirmedRenewalIsRetriedWithinTheConfirmedDeadline`
  at its `database-error-once` case in `backend-shard (2, native)` (1098 tests, 1
  failure): "Runtime did not reach the expected state within five seconds." It was that
  test's third such failure. `LeaseAgentProcess::poll` recorded a timeout, then called
  `requestStop`, which reads the child's status again and reaps a helper that exited
  in between; `poll` still answered from its first read, so the reply settled one tick
  after the test's await. `86bceaf59` polls again after `requestStop` and settles the
  reply in that call. The runtime worker reported that, with a 20 ms sleep before
  `requestStop`, the case failed 50 of 50 before the change and passed 50 of 50 with
  it, and that the final code passed 100 of 100 with its native-lane container held to
  a quarter of a CPU. No test pins the window itself: `WorkerChildProcess` is final and
  `LeaseAgentProcess::start` creates it, so no fake child can exit between the two
  status reads, and a change that dropped the second read would show only as this
  failure again (batch six's code review).
- Run 49852262924 on `398d70e8e` failed
  `DrainCoordinatorTest::testAtTheWindowEndAStalledStreamIsReset` in
  `backend-shard (2, native)` (1106 tests, 1 failure): the server stopped 5.46 seconds
  after SIGTERM, and the test allows less than 5.0. Not reproduced.
- The same run's `web-runtime-drills` failed in the web runtime workflow: "The health
  monitor did not report PostgreSQL unhealthy while it was stopped." Not reproduced.
- Run 49822643091 on `b5820dcdd` failed
  `PartyDeletionLockOrderTest::testTwoDeletionsWhoseUsersQueuedTheItemsPlayingInEachOthersPartiesBothCommit`
  in lane `stack-1`: the test saw the first deletion wait on a relation lock where it
  expects the invitation row it holds, and both deletions then committed. No race test
  of batch five ran in that serial lane. A lock that autovacuum takes to truncate a
  table the test's schema does not copy, which resolves to `public`, would explain it;
  not verified. The test's probe now names a wait on no row with its relation,
  requested mode and blocking sessions; the file's five tests passed with it.

Earlier, two runs each had one job time out (exit 124) that passed on the other:
`worker-chromium` in run 49336102320 on `1c0f1a7e6` and `browser-playback` in run
49337546368 on `9e0c10f23`; neither was reproduced.

GitHub CI run 49631792472 on `4f8ea46d5` failed one test in `backend-shard (3,
stack-1,stack-2)`, lane `stack-1`:
`LogAgentTest::testARestartAfterAPartialSpillResumesAtTheLastContainerRecordOnDisk`
collected 1418 of 1500 lines in its setup, which assumes one collector cycle reads the
whole stream. A non-final cycle reads a container's stream for at most a second
(`Collector.php`), and the next cycle continues the same session. Run 49610134271 on
`6dafdb7a7`, which holds the same test, passed. Batch four's log worker reproduced it:
with the test's container limited to 25% or 35% of a CPU after its migrations, the
unchanged test failed every run (880 to 1351 of 1500 lines), and lines were deferred to
the next cycle, not lost. U7 makes both partial-spill tests tick one collector in a
bounded loop, the setup until the checkpoint reaches the total and the restart until it
holds every line. The worker then saw the whole file pass 20 runs in a row at 35%; the
lead's run without a limit passed (41 tests). Under the same harness at 25%, two other
tests failed once each in the worker's runs:
`testAStreamThatEndedWithoutRecordsReconnectsUncertain` (1 of 20 runs) and
`testIndependentAgentServesAuthenticatedReadsAndBoundedLocalCheckpointThenStopsOnSigterm`
("Final log collection incomplete.", 1 of 6 runs). Batch five's log worker traced
the first to the collector's 50 ms read window per tick: its fake daemon writes headers,
body and close in separate steps, so a throttled runner splits one session across ticks
and the missing-boundary note arrives a tick late; no record is lost. With the fake
daemon's body delayed 0.2 s, that test and three siblings failed on each of 3 runs: the
partial-spill rotation and the gateway exclusion tests at their single tick, and the
first catch-up larger than the tier, which needed 78 to 80 ticks for its 20 reconnects
against its bound of 40. The four now tick until the state they assert (at most 20
ticks, 120 for the catch-up) and assert the same notes and records; with the delay they
passed 3 of 3 runs, and the whole file passed 20 of 20 runs at 25% of a CPU. For the
second, `CheckpointExchange::process()` wrote the final collection's answer in place
while the agent's `/checkpoint` handler polled it from another coroutine with Swoole's
file hook on, and `result()` throws on a partly written file, which the handler answers
with 422. A mechanism test that polls while the answer is written counted 23 unreadable
reads in 200 before the change; 300 checkpoint requests under the CPU quota got no 422,
so the failure itself was not reproduced. The answer is now written to a temporary file
and renamed into place, the handler reads it once more after its wait loop, a request
file that is not valid JSON is removed instead of failing every collection cycle, and
the CLI's stderr line names the HTTP status and the agent's error, or the transport
error. The agent test passed 20 of 20 runs at a quota of 2500 per 10000. No test reaches
the handler's read after its wait loop.

GitHub CI run 49652217511 on `3989f2648` failed three jobs:

- `backend-shard (1, ordinary)`: `PgroongaCleanupConventionTest` found U6's second
  `ANALYZE disc_menu_sessions` in `DiscMenuSessionStoreTest` unreviewed. The test's list
  now counts both; the table has no PGroonga index.
- `production-image`: TSDuck's build compiles its VATek plugin with the flags of
  `scripts/vatek-config.sh --cflags --download`, which asks the GitHub API, without a
  token, for the latest `vatek_sdk_2` release and downloads its Linux tarball. This
  time the headers were missing (`vatek_sdk_device.h: No such file or directory`). The
  latest release is still v3.12.1 of 2024-10-29 and the job passed on `4f8ea46d5` an
  hour before, so the lookup most likely failed on the API's limit for anonymous
  requests; not verified. The owner chose a checksum pin on 2026-12-16: the
  `builder-tsduck` stage downloads `VATek-Linux-x86_64-3.12.1.tgz` (3,784,345 bytes;
  GitHub publishes no digest for it) by its release URL, checks its SHA-256
  (`VATEK_SDK_SHA256` in the Dockerfile) and links it as `bin/vatek/bin-tarball`, so
  `vatek-config.sh` expands it without asking the API, and the build evidence records
  its version and digest. A local `builder-tsduck` stage build printed the checksum's
  `OK`, then `vatek-config.sh` expanded the pinned tarball without downloading
  anything, and the VATek plugin sources and the `tsvatek` tool compiled. The owner
  then approved the same pin for the Dektec SDK, which `dtapi-config.sh` took from
  whichever `LinuxSDK` tarball dektec.com's SDK page linked first:
  `LinuxSDK_v2026.12.0.tar.gz` (53,715,359 bytes) is checked against
  `DEKTEC_SDK_SHA256` and linked as `bin/dektec-tarball`. A stage build printed both
  checksums' `OK`, both scripts expanded their tarball without downloading, and
  `tsdektec` and `tsvatek` compiled. `TSDUCK_HARDWARE_SDKS=false` builds TSDuck without
  either plugin and downloads neither SDK (a stage build took
  `NODTAPI=true NOVATEK=true` and exited 0). If a vendor stops serving its pinned file, the build
  fails at that download.
- `worker-firefox`: the two-command drill timed out in `final-seek-paused`
  (`ui/web/tests/e2e/two-command/browser.mjs`). Firefox 157 stayed `seeking` at ready
  state 1 with no decoded frame, the local target 8.333 s exactly at the end of the
  buffered range [6.03, 8.333]. Fixed in batch five by `bb1e383f4`: coverage rounds a
  cursor to whole ticks, so a cursor a float step below a segment's end belongs to the
  next segment and a paused copy holds only once that segment exists. The
  [learning](docs/solutions/runtime-errors/a-paused-seek-a-float-step-below-a-segment-end-holds-the-copy-one-segment-short.md)
  holds the cause, the tests that failed before the change and the drill evidence.

Run 49688432700 on `d9f098301`, with the convention fix, passed all 30 jobs,
`production-image` and `worker-firefox` included.

`a9f65cbab` moves the catalog's `ffmpeg` role to the image GitHub's image workflow run
49277740272 pushed from `c5547b134`
(`sha256:27bb92d40054b39cba0a5c05a1c7d3e13716ac896335dc45f796c22b7adec5c0`), after a
worker's component diff found the FFmpeg build unchanged; its commit message holds the
diff. Open: `ci.yaml` still points Forgejo at its registry copy tagged `7aa5172fb`, an
image from 2026-11-26 that predates the disc title inputs (`bb802d650`, `6651f3146`),
so Forgejo's CI runs an older FFmpeg than GitHub's. Moving the tag needs a check that
Forgejo's registry holds a copy built from `c5547b134` or later. This host cannot read
that registry: `registry.baander.app` answers 404 from Vercel, and the LAN registry at
`192.168.50.151:3000` refuses anonymous pulls.

## Disc backup streaming and menus

Baander will render the authored DVD, HDMV and BD-J menus with its own navigation
adapter. VLC trials supply comparison captures. The built worker's package
inventory contained no VLC or libVLC packages. The Baander developer reviews
menu artwork, highlights and navigation in the browser preview before release.
[Implementation plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)

### Disc playback checkpoint (2026-12-02, night)

Master `d3d549d2a` carries the disc work of the night of 2026-12-02. The list
below is the remaining disc work; it replaced the lists of the earlier disc
checkpoints. The [disc security review](#disc-security-review-december-2026) and
the [trimmed Java runtime checkpoint](#trimmed-java-runtime-checkpoint-2026-12-02)
are separate work.

Remaining work:

1. **Copy failures.** `91eeb4d7d` releases a failed run's claim under its latest
   revision, names the exception in an empty failure reason, and sends a media
   child's output to the container log. A run that ends because it lost its lease or
   was asked to stop skips the failure record, and a revision that moved after the
   last refresh would still leave its claim held until the lease expires; this was
   not reproduced. Each media child now adds its boot deprecation lines to the
   control container's log. (The 854×641 picture seen on the preview is the 480p
   tier, 854×480 with a 4:3 shape; the earlier 640×480 was the 360p tier, reached
   because the earlier checks held playback for 5 s instead of 12 s.)
2. **Browser checks.** Not yet seen in a browser: the Source quality, tiers above
   4K and the signing retry.
3. **CI on master.** Closed by batch three's `a012f55a2`: `PythonBoundaryTest`
   walks every package and names `bluray_fixture_check.py` as a hand-run exception
   whose only caller is the package's `bluray-fixture-check` rule.
4. **Encoders.** `hevc_vaapi` on the RX 9070 (Mesa 25.0.7) writes init-segment
   parameter sets that differ from the stream's; qualification rejects it, so this
   host encodes `h264_vaapi` and offers no tier above 4K. DVD closed captions make
   `hevc_vaapi` run at about 0.15× real time; turning off the A/53 caption SEI would
   drop captions from HEVC output and needs the owner. Quick Sync and NVENC have not
   run on real hardware. `SegmentEncoder::encodeSegment` and `encodeInit`, and the
   `FFmpegPortInterface` methods behind them, have no production caller; removing
   them changes a port contract and needs the owner.
5. **Play-to-picture.** A DVD resume took 8.4 s and a copy resume 7.4 s on the preview. A copy start spends about
   2.2 s hashing the source before any media command, which the copy rule requires.
6. **Worker resilience.** An execution unit whose observes go unanswered can admit
   for up to 7.9 s after its last confirmed observe, and a dead peer is detected
   after 6 s. The updater does not recover a blocked attempt across ticks, by the
   documented rule. Not run under real load or in the qualification suites.
7. **Closed browsers.** A page that closes without a close report stays the
   session's runner for up to 30 s, and a Play from another tab in that window
   fails after 20 s.
8. **Blu-ray.** No real Blu-ray disc has run. `2ac8d1f2b` stream-copies a Blu-ray
   title's H.264 or HEVC video at the Source quality and converts only its audio;
   Auto and named tiers keep encoding until a real disc is measured. `acfa91a8d`
   enters Blu-ray titles at disc entry points: on a 401 MB, 25 Mbps test title a
   seek to 60 s gave the first copy segment in 241 ms and the first 720p encode
   segment in 2.1 s, against 173.5 s and 349.8 s with the time seek (the worker's
   measurements), and a copy no longer lists every keyframe first. A disc gains
   entry points at its next scan with a worker image built from `acfa91a8d` or
   later; multi-clock playlists keep the slow seek. A disc copy is checked against
   its scan-time identity only; re-reading the title table at play time needs
   `baander-disc-probe` admitted by native execution. The 83 ms video delay seen on
   B-frame copies is an artefact of FFmpeg's MP4 demuxer: Chromium, Firefox and
   hls.js render the flash and beep of a sync fixture within a frame
   (`7a8fa3884`). A copy whose audio started after the video played that audio
   early in Chromium; `d3d549d2a` converts and pads such audio, so a late-starting
   surround AAC source copied at Source plays in stereo. A copy from an MKV source
   after a time seek starts one GOP early behind an edit list; the cause was not
   investigated.
9. **Confinement limits.** A hard link inside a backup to another file on the
   same filesystem stays readable, and `/proc/<pid>/cmdline` of other processes
   is readable inside the domain.
10. **Menu startup.** The first picture still waits for one whole encode (1.5–2.4 s
    on Disc 1); since the reorder, an intro is ready later; BD-J startup was not
    measured.
11. **Coverage.** The worker job test has no real-runtime case, and the scratch cap
    ran only against the fake runtime.
12. **Commit claims guard.** It judges a check by its latest run and cannot tell a
    stale run or a different artifact.

### Trimmed Java runtime checkpoint (2026-12-02)

The worker image no longer installs Debian's JRE for BD-J menus. It carries a
Java 21 runtime linked from the seven modules libbluray's classes need, and a
BD-J session that shows nothing now leaves the runtime's error output in the
worker log.
[Plan](docs/plans/2026-12-02-1850-build-trimmed-bdj-java-runtime-plan.md) ·
[Menu runtime](packages/baander-disc-runtime/README.md) ·
[Notices](THIRD_PARTY.md)

Open after this checkpoint:

1. **BD-J runs in no image build and no CI job.** The fixtures are untracked and
   need a host toolchain. The module gate is the only automated check on the
   runtime's contents.
2. **The linked runtime, the disc binaries and the project FFmpeg carry no build
   evidence.** Binding the runtime needs an evidence step that runs in the
   worker stage.
3. **libbluray is 1.3.4 from December 2022.** A newer libbluray is the
   precondition for any Java version after 21: the JDK removed the Security
   Manager call libbluray's start-up needs from Java 24 on.
4. **BD-J text falls back on font packages that no Dockerfile line declares.**

## Episodic viewing

TV Home shows resumable episodes and one Up Next entry per active series, and the
active destination offers a ten-second countdown at the first known credits.
[Implementation plan](docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md)

The first-credit detector completed 46 placements without an execution failure.
Its held-out generated season scored 9/11 with no false starts on five negatives.
It found 6/8 starts in reused local television episodes. It abstained on all three
independently labeled *Caminandes* shorts and all three independently labeled
*Pioneer One* episodes. Named credit chapters can start a countdown. Chapterless
first-credit detection remains open for independent real-media qualification.
The playback API returns an unknown boundary for these unqualified markers.
[Detector measurements](docs/verification/outro-accuracy.md)

## Skip Intro for TV episodes

Analysis uses a named Intro or Opening chapter first and compares audio
fingerprints across distinct episodes for the fallback.
[Implementation plan](docs/plans/2026-11-28-2026-feat-skip-intro-plan.md)

Two local Danish TV seasons supplied eight chapterless episodes. Their standalone
titles ranged from 1.85 to 5.5 seconds. The detector returned no segment on all
eight, for **0/8 hits**, zero incorrect intervals and zero extraction failures.
Every episode had a title. The matcher requires 15 seconds of recurring audio,
and the six-episode season contained a stronger recurring cue outside its title.
Accuracy on independently labeled longer television themes remains open.
[Accuracy report and reproduction](docs/verification/skip-intro-accuracy.md)

## Website design system section, 2026-11-27

The [public website](https://baander.app) publishes ten design-system pages from `ui/DESIGN.md`,
`ui/ICON-GUIDE.md` and generated tokens.

Owner decisions: the application’s English strings follow the new Writing section;
a menu has at most three icons, including destructive actions; `/typography/`
stays. The adopted defaults retain all four duration tokens, name Lucide icons
without drawing them and keep both type presentations reading one source.

Open:

- `--duration-normal` and `--duration-slow` remain unused; removing them needs the
  owner’s consent.
- The 2026-12-14 rewrite of `ui/ICON-GUIDE.md` reads rule 4’s “Only add icons when
  space is a genuine luxury” as “Add icons only where space is genuinely scarce”,
  which matches the table’s compact-chrome row; the owner may want to confirm that
  reading.
- SVG marks inside `<img>` follow the theme’s `color-scheme` in Chromium. Firefox
  and Safari remain unchecked.

## Roadmap open items, 2026-11-26

The owner selected the Symfony and pipe-check leftovers and the security audit’s
behaviour, build and verification gaps. Delivery spans `61a1f0a37`–`db3abcdaa`;
individual commits retain their failing-first test evidence.
[Plan](docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md)

Open:

- Rotate the Docker Hub token (`DOCKERHUB_TOKEN`) exposed in chat.
- Run the 8-video/12-audio worker load proof on a live deployment and the preset
  qualification in the libvirt guest when those environments are available.
- Artist merge race, fixed in batch five (2026-12-16). `ArtistRecommendationMerge`
  (at each end) and `ArtistFavoriteMerge` run their `DELETE … EXISTS` and `UPDATE` under
  a savepoint and run both again, up to three times, when the update fails on the unique
  key it moves rows onto. A duplicate another session committed under the target while
  the update waited is then visible to the delete, so the target's row stays and the
  merge completes. `ArtistMergeRaceTest` holds the target's row uncommitted in the test
  session while a child process merges: its two recommendation cases (source end and
  target end) and its favorite case failed with SQLSTATE 23505 before the change and
  pass after. Still open, none reproduced: rows stored under the source's key that commit
  after the move keep naming the deleted artist, because recommendations and favorites
  have no foreign key to artists; a member who favorites the target while the merge's
  moved favorite is in flight gets the unique-key error from `AddFavoriteHandler`'s
  insert; and `AlbumFavoriteMerge` moves favorites in one `DELETE … RETURNING` and
  `INSERT … ON CONFLICT` statement, whose insert takes a key-share lock on each moved
  favorite's user while the statement holds that user's deleted rows (the order that
  deadlocks with account deletion), and a delete by ID that waited on a moved favorite
  deletes nothing. No test reaches a merge's third failed attempt or its rethrow of any
  other constraint violation.
- The `console` log handler writes warnings through the console formatter with
  Monolog's line formatter (dev) and JSON formatter (prod) instead of Symfony's
  `ConsoleFormatter`. A stored path in a warning, such as `DirectoryScanner`'s
  disc-folder warning during an inline `app:library:scan`, reaches the formatter
  unescaped: `<href=…>` becomes a link and U+0080–U+009F pass raw. The same JSON
  lines are the container log stream, so the fix needs its own decision on the log
  format.
- Registry load smoke failed twice in three full runner-image release runs with
  `lookup failed for load-057: HTTP 503`, but passed four isolated runs on both
  trees. The cause remains unknown.
- Frontend coverage run `45653910522` had four unexplained `waitFor` failures in
  three files. CI runs the suite unshuffled, where the personal-state principal
  leak fixed in batch three is harmless, so that leak does not explain them.

Batch three ([plan](docs/plans/2026-12-15-1811-fix-roadmap-batch-three-plan.md),
2026-12-15) closed two items without code:

- The OpenAPI `409` `member_input_bound` item. `migrations/Version20261126212434.php`
  repairs every over-bound row, then validates every member-input bound, and its
  `down()` throws; every install path migrates before serving, and the repair
  (`61a1f0a37`) is an ancestor of the `409` conversion (`d2ecc26bb`). A validated
  check admits no stored row over its bound, so no other operation can answer that
  `409`; it stays documented on `PATCH /api/playlists/{publicId}` as defence in
  depth. Considered and not built: documenting it on the other bounded writes, and
  a `409` instead of the logged `500` for a bound violation on the writes outside the
  transaction port (`RecordPlayHandler`, the sidebar, radio session and push
  repositories), which only a validation defect could reach.
- The database drill after `56b1d0ab4`. GitHub's `development-safety` job printed
  the drill's PASS line in run 49520506280 on `f78b05e76`, which contains
  `56b1d0ab4`, in run 49589465950 on `7507502f5`, and in run 49592203522 on
  `5a416cac7`, where the job starts it as
  `php scripts/test.php run dev-environment --components-only` (passed, exit 0, in
  114.3 s).
  The runner failure the entry named was never diagnosed from its log, and the drill
  was not run on this host. Item 7 of the
  [post-quantum checkpoint](#post-quantum-secret-safety-checkpoint-2026-12-03) stays
  open.

Fixed in batch three:

- U1: a member's recommendation `POST` that meets a generated row under its key
  answers `409` `recommendation_exists` instead of `500`. `CreateRecommendationHandler`
  keeps the member lock and the cap count, then writes through
  `insertUnlessStored()`, the `ON CONFLICT DO NOTHING` insert generation runs use,
  so `uniq_recommendations_source_target_name_user_id` decides between the two
  writers. The functional race test stores a generator row inside the member's
  transaction just before the insert, and answered `500` before the change. It runs
  on one connection: a row another session committed, or one still in flight, rests
  on PostgreSQL's documented `ON CONFLICT DO NOTHING` behaviour under READ
  COMMITTED, which no committed test runs.
- U5: the personal-state suite takes a fresh principal per test, so a test no longer
  inherits the retirement handoff a previous test's coordinator left for the same
  principal. Shuffle seeds 4, 7 and 1234 failed on `5a416cac7`.
- U6: `LiveQueryCoordinator` times its passes, retries, samples and wakes on
  `performance.now()` through an injectable `now`, with a guard on each stamp for a
  clock that moves backward. With 60 s wall-clock steps under fake timers, the
  worker measured a hinted refresh at 60.4 s before and 0.4 s after, a retry at
  61 s and 1 s, another family's hint behind a 16 s backoff at 10.3 s and 0.1 s, and
  the next sample at 64.1 s and 4.1 s. No browser or real-device clock step was run.
- U4: a development `down` saves `stopping` before it stops anything, so a down that
  fails or is killed is finished by another `down`, or followed by `up`, without
  `recover`; a down of an interrupted activation still saves and ends at `blocked`.
  The worker's new tests failed first (10 failures in 52 tests). The package suite
  passes in the CI image (415 tests, 6 skipped), and a real preview went up, down,
  up and down again, reporting `ready`, `stopped`, `ready` with web and workers
  ready.
- U2: console output escapes stored text. `TerminalText::clean()` scrubs invalid
  UTF-8 first; `AdminCommandSupport` writes C1 controls as `\u00XX` in JSON and
  escapes its empty-list message, confirmation question and failure lines; every
  formatter sink the plan named goes through `literal()` or `literalRows()`, and
  stored names in success blocks and exception messages go through `clean()`. The
  worker's new tests failed first (15 failures and 1 error in 199 unit tests, and a
  library show test that rendered a stored name as an OSC 8 link).
- U3: `ConsoleOutputEscapingRule` fails PHPStan when console code passes formatter
  output an unescaped value, puts `literal()` in a block message, writes anything
  but constants, `clean()`, `clip()` or Unicode-escaping JSON raw, writes a
  non-constant value plain, or escapes twice. Its first run over `src` reported 134
  findings, all fixed at their sinks with no baseline, among them
  `app:metadata:match:apply`'s result list. The rule's fixtures and the HEAD copies
  of five commands U2 fixed reported every defect before the fixes. With both units,
  the rule package passes (36 tests), `php scripts/test.php run unit` passes (12064
  ordinary and 1067 native tests), the library administration functional tests pass
  (17 tests), and PHPStan, the import check and deptrac are clean.
- U7: `PythonBoundaryTest` scans every directory under `packages/`, each package's
  `Makefile` included, instead of a hand-written list. Its hand-run exceptions are
  the disc runtime's Blu-ray fixture check, called only by that `Makefile`'s
  `bluray-fixture-check` rule, audio-core's `bench/`, and
  `tools/cldfb_design.py`, narrower than the plan's whole `tools/`, which also holds
  the shipped CLI and fuzz sources. The plan expected `tsduck-php-ffi` to mention
  Python only in comments; `Symbols.php` names TSDuck's Python binding sources
  inside its C declarations, a string the test reads, so it is listed with the
  upstream Python references, where inline Python still fails. Reverting the
  package prefix, the `Makefile` acceptance or the fixture check's caller each
  failed two of the test's 21 cases. In the CI image the boundary test passes (21 tests), the `baander-dev-ci` tooling suite passes (369 tests), and tooling PHPStan, the tooling format and architecture checks and the import check are clean.

## Pipe-operator inspection check, 2026-11-26

Two PHPStan rules match PhpStorm’s three-to-ten-level nested calls and consecutive
assignments, and run in both configurations. The owner chose exact inspection
parity and named locals/helpers for multi-argument steps, never the quick fix.
The [Pipe Operator guide](docs-book/part-2-developer-guide/development/coding-conventions.md#pipe-operator)
records the fix and upgrade parity procedure.

Open: rerun parity after a PhpStorm or PHPStan upgrade. One ordinary lane at
`8661c86ad`, seed 138315351, crashed in `DiscoveryRegisterCommandTest`’s Symfony
`stty` probe with a Swoole hook active outside a coroutine. The rerun passed; the
earlier test leaving the hook active remains unidentified.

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
  records the gap.
- **Browser checks:** the quiet rerun of
  `tests/e2e/settings/sign-in-conflict.spec.ts` remains unrecorded. The full backend
  release does not close this browser gap.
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
  the live catalogue.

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
- **Authentication races and policy:** a verification of the current address that
  waited on a disable verified it and answered 200, and two completions of one
  pairing code both completed it with two `discovery.pairing_completed` events; both
  reproduced, and both are fixed. `df544bc96` verifies and confirms on the user as
  read under its row lock and refuses an account whose access ended meanwhile; a
  pending-address confirmation that races a disable keeps its documented 401
  `credentials_changed` with the link usable. `398d70e8e` locks the pairing session
  `FOR NO KEY UPDATE` and checks and completes it in one transaction, so the second
  completion answers as a repeat and a session deleted or expired while it waited
  answers 404. Still open: email verification locks the token row and then the user
  row, while account deletion and a password reset that discards a pending address
  take them the other way round, so each can deadlock with a verification that
  writes the user. PostgreSQL then ends one side and that request answers 500.
  These cycles predate the fix, and reversing the order would deadlock with
  `ChangeOwnEmailHandler` instead. A repeated completion answers 200 with the server
  URL to any signed-in account that presents the code, and `PairingCompleted` names
  no account or device. This predates batch six and exposes nothing while the answer
  carries only the server URL, but completion must be bound to the completing account
  or device before native-app pairing issues a credential from it (batch six's code
  review). Credential changes take the user row lock without
  the issuance timeout. TOTP enable attempts have only the generic per-account API
  limit. Role changes deliberately rely on the runtime's roughly one-second role
  refresh rather than closing sockets.
- **Source-only boundaries:** request-created coroutines find no security token,
  and none currently reads security state. FFmpeg and ffprobe input calls were
  found to use the input clause, but filter-opened files are outside that search.
  No audio rendition currently takes a video source under the audio-only whitelist.
  Member song paths are stripped by callers rather than centrally. Public 6to4 and
  Teredo answers remain admitted when their embedded IPv4 address is public, as
  the owner decided.

## Post-quantum secret safety checkpoint (2026-12-03)

A quantum computer breaks public-key cryptography, not Argon2id or 256-bit
symmetric keys. The branch `feat/post-quantum-secret-safety`, now on `master`,
changes the sites Baander controls: access tokens carry an HMAC-SHA-256 tag by
default, production secrets must hold 256 bits and the preset generates them, and
the registry prefers hybrid key exchange and encrypts backups only to post-quantum
keys. Every other site has a verdict in the cryptographic inventory.
[Plan](docs/plans/2026-12-02-1854-feat-post-quantum-secret-safety-plan.md) ·
[Cryptographic inventory](docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md) ·
[Secret floor](CONCEPTS.md#secret-floor) ·
[Access token signing mode](CONCEPTS.md#access-token-signing-mode)

The lead decided, without asking, four changes that narrow what is accepted: the
key-type refusal covers only inline sets an administrator gives, while a set fetched
from `jwks_uri` may still carry an unknown type, which is passed over (the plan said
refused at registration); the preset refuses to fall back to a kept secret when a
supplied value is removed and the last saved configuration ran on another value
(the first review called it unrequested); and, from that review, the boot check
refuses the four retired test secrets and the TOTP key must decode to exactly 32
bytes, as its cipher already required.

Not run or not verified:

- The container lanes the secret floor listed beyond `make ci` and the two web
  drills.
- By the lead: the registry's `--nodes 5`. By anyone: a deployment with the
  fallback refusal, decryption by a hardware-held age key, a real storage provider,
  and the registry's own client against a real voter in a test.

Open after this checkpoint:

1. **The registry's load smoke fails under host load.** It ended with "Registry
   workload generated an unbounded request backlog." or "Normal latency exceeded
   release threshold." twice for the lead at a load of about 7.5, and once with an
   HTTP 503; a worker saw the backlog failure on the unchanged binary as well. It
   needs a run on a quiet host.
2. **"Graceful drain lost committed response."** Two workers each saw the HTTP
   contract fail with it once, the second at a load of 8.6; a rerun passed both
   times. Not reproduced.
3. **The registry logs one generic start-up refusal.** `relay/cpp/server.cpp`
   prints "Registry startup configuration or TLS initialization failed." for a
   weak key, a weak password and a missing group alike.
4. **The enrollment issuer has no floor.** `relay/tools/issue_enrollment.py` still
   accepts any key of 32 to 4096 bytes.
5. **The voter image's rqlited was probed once, by a worker, with no test.** The
   cluster contract asserts the group against the release binary only, because the
   container gate's network has no OpenSSL 3.5 tool.
6. **Drills this host cannot run.** The worker-operator drill needs PHP's posix
   extension, which the host lacks; a worker reports the same for the two-command
   drill.
7. **The development database drill fails** with "target migration was not applied
   in the isolated rehearsal", the same way on the commit before U6 (worker
   report). The rehearsal migrates inside the selected app image
   (`BAANDER_DATABASE_APP_IMAGE`, else `BAANDER_TEST_IMAGE`, else
   `baander-development-app:qualification`) and reads the target migration from the
   tree's `migrations/`. CI sets `BAANDER_TEST_IMAGE` to the image built for the
   commit, and its runs pass. A local image older than the tree is a likely cause,
   not verified.
8. **RSA mode runs in no CI job.** The Auth suites run in it only by hand, with
   `BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`.
9. **The second review's residual risks:** the mode literals `hmac` and `rsa`
    appear in about ten places beside the enum; six components each know a mode's
    key files; RSA and HMAC key generation is duplicated between
    `GenerateKeysCommand` and the rotation bundle; the validator is typed on the
    abstract class; and whoever holds the signing key can name any user with any
    live token id, as before this work.
10. **The owner has not reviewed the four narrowing decisions** above; the lead
    took them under the instruction to work autonomously.
11. **The plan's deferred follow-ups**, each confirmed in the code: the pushed
    authorization request identifier is stored unhashed; Web Push still accepts
    the legacy `aesgcm` encoding when a client names it (the plan's wording that
    subscriptions without an encoding get it is wrong: `contentEncoding` is
    required); `RedisClientFactory` parses only `redis://` while worker validation
    accepts `rediss://`; CI signs and attests no image; the registry's rclone is
    built with `tlssha1=1`; ML-DSA certificates for the registry wait on an
    end-to-end test with rqlite; and the development stack's `docker-compose.yml`
    runs the floating `redis/redis-stack-server:edge`.

## Preset ladder measurements, 2026-12-05

The [preset ladder plan](docs/plans/2026-12-05-2145-preset-ladder-and-requirements-plan.md)
carries six units toward example presets at every doubling step from 1
to 64 GB and fresh, dated requirements numbers. This entry records the
campaign's progress; U1 through U4 have landed and U5 and U6 are open. The owner
set this host's test ceiling at 48 GB of its 62.7 GiB and chose to defer the
top-end claim: the 64 GB step's qualification — its household memory leg and the
control-pool drill above the default slots — waits for a larger host. On
2026-12-11 the owner withdrew the 1 GB claim; see the
[one-gigabyte worker footprint](#one-gigabyte-worker-footprint-2026-12-10).

Open: the three repetitions and the recovery, replacement and insufficient-memory
runs the claims require. The 4 and 16 GB legs passed on the Debian 13 guests on
11 and 12 December, once on each of the images `344bef533`, `cddbfdea4` and
`bb3865d4e`.

The log agent's tier-off idle write rate remains unmeasured; measuring it needs a
tier-off host, which this host is not.

## Build and tooling, not verified since landing

- The tmpfs PECL scratch (`50de4f5bd`) has not run in a `dev-operator` build.
- `.worktreeinclude` copies `.env` and `.claude/settings.json` into worktrees that
  subagents create with worktree isolation. Worktrees made by `claude --worktree` or
  the EnterWorktree tool were not checked. Dependency directories are still
  hard-linked by hand, as AGENTS.md describes.

## Greptile retired, 2026-12-16

The owner retired Greptile on 2026-12-16 because its reviews were slow and added
little. Checkpoints land on their tests, static gates and `ce-code-review` alone. The
landing step is gone from AGENTS.md, and the `.greptile/` rules, which restated
AGENTS.md and `.agents/rules/`, are deleted. The record of the review setup, its probe
and its test environment is in `git show e78e83615:ROADMAP.md`.

One point from its reviews stays open: the PHPStan rule for block messages lets an
unchecked value through, and Symfony escapes markup there but not terminal controls.
The batch three plan rejected requiring `TerminalText::clean()` on every non-constant
block message, because that adds about 110 findings, mostly operator arguments and IDs.
The check is revisited if a block message built from stored text turns up unescaped.

At the owner's request the same day, the `greptile` CLI was uninstalled through Volta;
its login directory `~/.greptile` and the `greptile-cli` skill in `~/.claude/skills`
and `~/.agents/skills` were deleted; and the merged `greptile-env` worktree was
removed with its branch and its ignored `config/secrets/oauth/` directory. Left for
the owner: the repository connection and the test environment (TREX) on Greptile's
dashboard.

## Test runner consolidation

Owner decision, 2026-12-14: replace the `test-*` entry points in `scripts/` with one
command over the existing dev packages rather than write a new runner. Of the 114
files at the top of `scripts/`, 78 are `test-*` scripts (41 shell, 37 PHP, 2,046
lines together). They start container stacks, previews, worker deployments and
browser drills through `bin/env` and the `baander-dev-*` packages; one calls
`vendor/bin/phpunit` directly.

The proposed shape: one Symfony Console command in `baander-dev-ci` (for example
`scripts/test <suite>`); a suite registry that records each suite's image, stack,
browser, environment, timeout and artifact directory; Make targets and workflows
calling that command; and the `test-*` files removed, not kept as aliases. `scripts/`
keeps only the tools people run by hand.

Targeted runs (owner question, 2026-12-14): select CI jobs from the diff against the
last green `master`, running everything when shared inputs change and in a scheduled
full run. Until then, `ci.yaml` skips only pushes that change nothing but the roadmap,
plans, solutions or model-behavior notes.

Plan: [test runner consolidation and targeted CI runs](docs/plans/2026-12-15-1157-refactor-test-runner-consolidation-plan.md)
(2026-12-15), reviewed by `ce-doc-review` (coherence, feasibility, scope, adversarial).
It differs from the proposal above in two places:
- `scripts/test.php` with hand-parsed arguments replaces the Console command: Symfony
  Console is not in `scripts/vendor` and has never run on the runner image's PHP,
  which lacks iconv, intl, pcntl and posix.
- Paths are claimed per CI job, not per suite.

Phase A (U1 to U8) replaces the entry points. Phase B (U9 to U12) adds `select`, a
daily full run and selection in `ci.yaml`. Run duration stays bounded below by
`production-image` (30.9 min in run 49520506280). U9 starts with a replay over recent
`master` runs that measures the job-minutes selection would save, and the plan stops
before workflow selection if that is under a tenth.

Landed: U10, the daily 03:17 UTC and manual full run that publishes no image
(`8f76e4043`; its first scheduled run on GitHub, 49819746871 on 2026-12-16, started
about 11 hours after its slot and failed one test, see [Master CI](#master-ci);
Forgejo's handling of the `ci-full-<run id>` group is not yet seen); U1, `scripts/test.php` (`list`, `run`,
`hook`, `child`) over the suite catalog in
`packages/baander-configuration/resources/test-suites.json`, beside the old
`scripts/test-*` files, which nothing calls it in place of yet. U1's catalog adds a
fixed or absent budget for suites whose time limit is their own, and lists for CI
jobs and budget overrides; `scripts/test.php` is gated by the tooling PHPStan
configuration, which covers `scripts/`, not by `make phpstan`. U2 adds presets (a
base suite with arguments, default arguments and environment) for unit, functional,
dev-worker-source, two-command-deployment, movie-endpoint-browser and
movie-recovery-browser, and `dev-environment` as a chain suite; the old wrappers
stay until CI moves (U6). It found `scripts/test-movie-recovery-browser.php` broken
since `ce95a24cb` (2026-12-06): the profile it writes lacks `phpHeapMiB` and
`workerLayout`, so `DrillProfile` refuses it with exit 2, and CI never runs it. The
preset reads a committed profile instead; U5 edits the old wrapper and U8 removes
it. U3 moves the logic of five test scripts into `baander-dev-qualification`
(`DatabaseDrill`, `XdebugDrill`, `HostCheck`, `BlurayTitleInput`, and
`BrowserCheckpoint::main`), deletes the five `.php` files, and turns their `.sh`
callers into one-line handovers to `scripts/test.php`; the chain's database part
now runs in process. The worker compared each moved caller with the old script
(exit codes and output) and ran the database drill and the chain against real
Docker; not covered: a real browser phase of the checkpoint hook, which the
GitHub worker browser jobs run, and the Blu-ray check against the disc-capable
FFmpeg. U4 adds a `shell` entry kind for drills that stay in bash (a script below
the root, no driver, no budget, optional switches a preset may set) and moves the
adaptive and publication browser drills, the DSP analysis gate and the disc menu
runtime check out of `scripts/`; their old files delegate, except
`scripts/test-dsp-analysis.sh`, which runs its drill itself because the dsp-quality
jobs install no `scripts/vendor` until U6 moves them. The worker compared each
moved drill with the old file (exit codes, output, cleanup after SIGINT and SIGTERM)
and ran the DSP gate and both browser drills for real; not run: the disc menu
runtime check, which needs libbluray's development files. U5 turns the scripts that
drills start as checkpoints or children into catalog hooks and a child
(`worker-control-capacity-checkpoint`, `worker-media-control-checkpoint`,
`worker-autoscaling-checkpoint`, `live-capacity-fixture`, `websocket-proxy`,
`worker-operator-child`), looked up by id so an unknown id fails when the
configuration is built; the movie presets name `two-command-browser`. The worker
compared each hook and the child with the old script (exit codes and output) and ran
the WebSocket proxy suite both ways; only CI exercises the live-capacity suite, the
capacity checkpoints and the worker browser checkpoints, which need the application
image. U9 adds job records to the catalog (each selectable `ci.yaml` job's claimed
paths, with the CI-wide shared inputs and an ignore list that equals `ci.yaml`'s
`paths-ignore`, which now also skips `docs/**` and the `.agents` subtrees no job
reads) and `php scripts/test.php select`, which finds the green base through the
forge's runs API (GitHub or Forgejo) and names each job `run` or `skip` with a
reason; a scheduled or manual run selects everything, and any failure in the
workflow format selects everything. The backend jobs do not claim `ui/web/src`,
though the CI image's `public/build` comes from it: `build` always runs and checks
the manifest, and the daily full run covers the rest (kept under the autonomy
instruction). The worker's replay over the newest 50 GitHub `master` push runs
(49113067647 to 49581575975) put the saving at 5.1% of check-job minutes (342 of
6,733): 29 of the 50 runs would have diffed against `f78b05e76`, the last green
run, and 42 would have run everything because this consolidation keeps changing
shared inputs (`ci.yaml`, the catalog, `deptrac-tooling.yaml`, `baander-dev-ci`).
Under a tenth, the plan's stop condition held U11 for the owner. Batch five ran the
replay again on 2026-12-16 after its landings (`php scripts/test.php select --replay
50`, run by the lead): runs 49526697964 to 49822643091 would have saved 187 of 7,230
check-job minutes (2.6%). 44 of the 50 diffed against a base older than `a012f55a2`,
the consolidation's last change to a shared input (34 against `f78b05e76`, 10 against
`6dafdb7a7`), and ran everything because the diff held consolidation files. Of the six
whose base contains `a012f55a2` (49776169091 to 49822643091), three would have run
everything because `Dockerfile` or `docker/dev/nginx.conf.template` changed, and three
would each have skipped `frontend-quality`, `dsp-quality` and the six registry jobs:
187 of 1,347 minutes (13.9%) by the per-run figures. Under the plan's decision flow,
U11 stays held, and the recommended step, taken under the owner's standing
instruction, is a third replay once the newest 50 push runs all have a base that
contains `a012f55a2`. U11 also still needs a passing scheduled full run. Not verified:
the Forgejo runs API shape (tested against a stub only) and any CI run of `select`.

Checks at landing, run by the lead in the CI image (workers' parity runs are in the
commit messages): U10 `8f76e4043`, `tests/Unit/Shared/Infrastructure/Ci` 185 OK and
PHPStan clean. U1 `e2f9ca4f4`, the dev-ci `Suites` and configuration tooling tests 80
OK. U2 `2998995e6`, dev-ci and configuration 290 OK, dev-environment 399 OK (6
skipped), `WorkerDrillTest` 35 OK. U3 `a34a40f03`, the dev-qualification, dev-ci and
configuration suites exit 0, dev-environment 399 OK (6 skipped), and the Xdebug
container checks passed. U4 `cf9cdca0c`, dev-ci and configuration 313 OK,
dev-qualification 682 OK. U5 `42eb29001`, dev-ci and configuration 320 OK,
dev-qualification 686 OK, and `run websocket-proxy-logs` with 9 PASS lines. U9,
the `Ci` workflow tests 186 OK, dev-ci and configuration 396 OK, and `select` on
three real ranges (two that change only ignored paths, one web fix). For each unit,
tooling PHPStan, tooling architecture (0 violations), tooling format and the import
check were clean, and from U3 on the source policy check too.

The phase review of U10 and U1 to U5 (seven reviewers, a validator) found no P0 or
P1. Its two P2 findings, both reproduced twice: a shell drill is killed after the
120 s cleanup grace before its trap runs (an interrupt during the adaptive drill's
`timeout`-bounded browser step leaves its containers), and the dev-environment chain
absorbs a signal that arrives during the database part's cleanup, runs the
worker-source part, and with `--components-only` exits 0. Also a lost assertion that
the browser hook receives the `complete` phase, display-only catalog budgets that
repeat driver literals, unread hook and child fields, and the disc menu drill
resolving relative paths against the root. Their fixes: the browser drills run each
`timeout`-bounded step in the background and wait for it, so a trap fires at once and
cleanup kills the step; `run` returns 128 plus the signal when a drill or a driver ends
with 0 after one; the dev-environment chain stops between parts once a signal arrived;
the final drill's test runs the real browser hook and checks it receives `complete`;
hook and child entries hold only summary, driver and php; the two listed suites'
drivers read their budgets from the catalog; and a shell drill starts in the caller's
directory, which the command passes to it explicitly because the CI image's
thread-safe PHP moves only a virtual directory on `chdir()`. The worker showed each
P2 test failing first (137 without cleanup, and 0 after a signal); the lead's
container run failed the directory test before the explicit directory and passed
after. A signal during a browser drill's `docker create` arrived before the drill set
its flag, so cleanup left that container; each drill now sets the flag before the
create, removes both names with `docker rm -f`, which tolerates a missing container,
and copies evidence only from a started container. In the worker's harness run with
a fake `docker`, an interrupted create left its container and exited 1 before the
change, and exited 130 or 143 with none left after.

U6 moves every caller to the command: `ci.yaml`, `dsp-analysis.yaml` and
`registry-nightly.yaml` start suites only as `php scripts/test.php run <id>`, keeping
each step's `timeout` and environment (the movie endpoint step gains the `timeout
300` its wrapper held; dsp-quality and `dsp-analysis.yaml` install `scripts/vendor`).
The Makefile gains `make test SUITE=<id> ARGS=...` and `make test-list`, and
`phpunit`, `paratest` and `ci` go through `run backend`. Six package tests, the PHP
dependency proofs and the release gates follow. `SuiteWorkflowTest` ties each
`ci.yaml` job to the catalog's `ci` field in both directions. The commit-claims hook
credits a run's summary line as a test run, and as a browser check for suites whose
catalog entry lists browsers; a suite run with no summary line counts as not run,
and old `test-backend` runs still count until U8. The GitHub run of the landing is
the first real run of several switched jobs; Forgejo is not verified.

U7 moves the documentation to the command: the testing guide gains "Listing and
Running Suites" (`list`, `run` with presets, `make test`, the summary line, the exit
codes, `hook` and `child`, and `select`), and 25 other developer-guide pages, the
relay, patches and two package READMEs, comments in seven test and fixture files,
the hooks README (the summary-line rule) and the developers page's figure name
suites instead of `scripts/test-*` files. `docs/verification/worker-runtime-history.md`
keeps the old names as a historical record, which U8's check exempts. The
transcode investigation of 2026-10-22 has its reproduction recipe updated.

U12 has the release skill's `gates.sh` take its catalog suites from `select`. A suite
of a selected job runs locally, once with its default arguments, when it starts no
image that CI builds from the commit (`application`, `postgres`, `proxy`) and the
host meets every requirement its catalog entry names; every other suite, and every
selected job without a suite, is printed as left to CI. The catalog now lists the
`application` image for the two transcode browser drills and `dev-database`, whose
drivers need `BAANDER_TEST_IMAGE`. The worker ran the gates over
`87cc029cc..1c3e5ea1d` (exit 0: `docker-context` and `container-startup` ran, 19
suites and 5 jobs were left to CI). The requirement probes in `gates.sh` are a
hand-kept copy of the catalog's requirement names and `ci.yaml`'s built roles.

U8 removes the 73 `scripts/test-*` files, so every suite starts through
`php scripts/test.php`. The commit-claims hook no longer takes a `test-backend`
command for a test run. Two package tests that started old files now start
`run worker-operator` and `run dev-xdebug`, and three tests that used old paths as
sample values use other paths. `SuiteWorkflowTest` drops its old-path check, and the
catalog drops two claims on deleted paths. Three solution notes now give the suite
command where they gave an old one; their past-tense accounts keep the old names.
`EntryPointsTest` guards the result: `scripts/` holds no `test-*` file, and no file
names a `scripts/test-` path except `ROADMAP.md`, `docs/plans/`, `docs/solutions/`,
`docs/model-behavior/` and `docs/verification/worker-runtime-history.md`. It reads
the tracked files where git can list them and walks the tree otherwise; the CI
image carries no `docs/`, so CI checks only the files the image holds. The worker
ran, in the CI image `baander-ci-roadmap:local`: the tooling suites of
`baander-dev-ci`, `baander-configuration` and `baander-dev-qualification` (OK, 1096
tests, 13776 assertions), `tests/Unit/Shared/Infrastructure/Ci` through
`run backend` (OK, 191 tests, 6331 assertions), the 27 hook tests (OK),
`check:tooling-architecture`, `check:tooling-source-policy`, `check:tooling-format`,
`check:imports`, tooling PHPStan and `make phpstan` on `SuiteWorkflowTest.php`, all
clean. The other packages' tooling suites and the full backend suites were not run
locally.

## Log agent in-memory tier bound, 2026-12-13

The log agent's in-memory record tier refuses records once it holds its budget
(`6ef45afc6..03f27282a`); the
[learning](docs/solutions/performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md)
records the diagnosis. Each retention sweep now runs `prune()`, `compact()` and
`pruneToSize()` independently and rethrows the first failure (batch two's U14). The
tier's time retention runs even when the disk prune throws, and `compact()` spills
only while the disk index is within its budget, so a full tier waits and is
readmitted once the disk has room. A final collection runs no storage maintenance;
the next regular cycle reports any failure. Not added: a full-text merge in
`pruneToSize()`, since with independent steps a loose overshoot (1/17 of the
budget) came under budget within two sweeps on the CI image's SQLite 3.46.1, as
the worker measured. `LogIndexTest`'s merge tests pass in the CI image. Not
verified: a running agent carrying the fix, and the merge on the production
image's SQLite.

The spill now measures the tier's live pages (used pages less the empty schema's),
as the insert-time refusal does, so a sweep spills only while the tier is over its
budget (U15). `page_count` stays the footprint measure. It levels off above budget
plus schema by the post-spill merge's rewrite, at most one 2048-page pass: 21% of a
32 MiB budget and 2.6% of 128 MiB on SQLite 3.46.1, as the worker measured.

The spill copies records in arrival order and, for each source, carries the
checkpoint of its last spilled record, or its leading checkpoint once the tier holds
none of that source's records (U16). A tier-only `record_checkpoints` table,
cleared by an `AFTER DELETE` trigger, holds each record's checkpoint, and a
restarted tier seeds its source rows from disk, so a restart reads again every
record that had not spilled, up to the tier budget. This answers the one-off report
of disk checkpoints dated after the last spilled record. Not verified: a running
agent across a restart.

A container stream that ends cleanly now reconnects inside the same agent process
without replaying its boundary window, when the session's final checkpoint sits at
its last timestamp (U17); a session that throws, and any restart, keep the uncertain
replay path, and every settled drain now verifies the boundary, so rotation is still
reported. This changes a guarantee the 2026-12-05 idle-cost plan (`7cc9db781`) had
listed as one to ask about; batch two's R17 asked for it, and it was taken under the
owner's 2026-12-15 instruction, for the owner's review.

The group's code review found that U16's restart claim above did not hold for
Docker: a record's checkpoint was its batch watermark, which fell back to 1970 when a
chunk ended mid-frame, so a restart after a partial spill re-read the container's
whole retained log as duplicates, or after a rotation lost the unspilled records
without reporting the missing boundary; a first catch-up larger than the tier's free
room restarted from the same point every tick. Since the review fixes a Docker
checkpoint is the earliest timestamp still unstored, taken from the incomplete
frame's own prefix, with per-timestamp boundary counts, so a restart resumes at the
last container record on disk and a first catch-up advances across refusals. A file
checkpoint keeps its prefix-hash length. R14 is amended: a sweep spills past seven
eighths of the budget down to three quarters, the tier refuses only past its full
budget, and a final collection may overshoot by at most 64 MiB before it reports a
collection gap. Gateway and missing-boundary issues are noted once per session, the
boundary check waits for dockerd's first record, and storage maintenance names each
distinct failure. Not verified: real dockerd timing, whether 64 MiB covers real
final collections, and the production image's SQLite.

## Watch parties and jams

The [watch parties and jams plan](docs/plans/2026-12-12-1322-feat-party-experience-plan.md)
landed on `master` from `c9a3ce6ee` to `84603ee68`; the open items of the November
invitation model are folded in below. GitHub CI run 49137061603 on `af78d8652` passed the backend shards and
every job except `frontend-quality`, whose one failure is under
[Master CI](#master-ci). Still owed for the plan's Definition of Done: the
typography census on the final result and the manual iOS background check.

Taken without the owner under the autonomy instruction, for the owner's review: a host
transfer to an away member is refused with 422; any host's invitations and removals
change a party room's remembered list; `POST /api/activity/play` answers `204` without
recording for the current song of the caller's party.

Open on the server:

- An expired guest's open sockets, signed media URLs and disc menu sessions end
  only at the minute sweep, though a party join over such a socket is refused from
  the expiry; the sign-in, token, password reset, email verification
  and WebSocket ticket gates refuse the guest from its expiry. `TokenPairIssuer`
  rechecks only the credential epoch, so a guest that expires between its gate and
  the insert still gets tokens; the sweep ends them.
- Account deletion against party writes (batch two's U8): `PartyDeletionLockOrderTest`
  reproduced two deadlocks on master, an administrator's removal from an ended party
  beside the deletion of the party's host (40P01 locking a `users` tuple) and the
  purge beside a deletion (40P01 deleting a `party_invitations` tuple). The turn cycle
  this entry used to name did not deadlock: the turn takes FOR KEY SHARE on the user
  before it saves items. Crossed deletions take turns on the super admin removal
  lock. A deletion now locks, in ID order, every party that names the user (hosted,
  in an owned room, or through an item, participation, invitation, bar, join request
  or event) before it writes, and clears `added_by` and `host_user_id` itself; the
  purge selects its batch with SKIP LOCKED. Not reproduced by a test: the cycle
  between the purge and the deletion's cascade over two purged parties, which the
  wider lock set is there to prevent. `PartyDeletionLockCoverageTest` compares every
  foreign key from a party table to `users` in the catalogue with the paths the
  deletion locks and proves each path; `PartyDeletionLockOrderTest` proves the ID
  order through `pg_locks`. A failure ending one of a disabled user's parties is
  logged and the user's other parties still end. Each guard failed with its fix or
  branch removed (the worker's runs).
- Account deletion against the media worker: `AccountDeletionTranscodeLockTest`
  reproduced a deadlock on `4c635f7fe`. A worker in `withOwnership()` holds a
  runtime row FOR UPDATE and then updates its job or session; the `users` cascade
  deletes the sessions and jobs before their runtime rows, so the deletion failed
  with 40P01 in the cascade's runtime-row delete, in both cases. After the party
  locks and before any write, the deletion now locks the user's runtime rows (in
  session ID order), then its sessions and jobs (in ID order), through Shared's
  `AccountDeletionCascadeLockInterface` (Transcode's `TranscodeAccountDeletionLock`),
  and waits for the worker at the runtime row. A NOWAIT case pins which rows it
  takes and failed with two branches removed; a catalogue guard lists the cascade
  paths into the transcode tables. The same test then reproduced a deadlock with the
  user's own disc menu open, which locks the menu it replaces and inserts a new one
  under the `users` key (40P01 deleting a `disc_menu_sessions` tuple, both menu
  shapes); the deletion now locks the user's disc menus too, merged with the runtime
  rows in session ID order, as the open locks them. The catalogue guard lists every
  foreign key into the transcode and disc menu tables; `party_sessions.transcode_job_id`
  was dropped by `Version20261212140000`. Not covered: a start by the departing user
  that commits between the lock and the user row's DELETE, and `recordReads`'
  multi-row UPDATE against the cascade's multi-row DELETE.
- Party link and room link previews read the party without its row lock and write
  nothing (`PartyTimelines::observe()`, batch two's U9); `PartyPreviewLockTest` shows
  both answer while another transaction holds the row FOR UPDATE under a 500 ms
  `lock_timeout`. The observation reads members, then the queue, then the party, so
  an administrator's end that commits between its reads shows as the administrator's;
  a lease renewal that commits between them can still be missed, which matters only
  when abandonment falls due inside that window. No route-specific rate limiter guards them; they count against the
  generic per-user API budget.
- Party socket errors carry a `reason` only for party refusals and never echo the
  request ID, so a refusal cannot be matched to its command. The web app sends party
  commands over HTTP, so only future native clients on the socket are affected;
  changing the socket protocol needs the owner.
- `party.state` carries the whole queue, up to 500 items, on every push.
- A replayed add answers its stored revision before the parties-on, party and
  visibility checks (batch two's U10, `PartyQueueTest`); a replay that races its own
  first add still answers 404 if the media becomes invisible inside that window.
- The acting super admin of an administrator end or removal is recorded only in the
  log.
- Since batch two's U26 the six step-up requests accept a `passkey` assertion in
  place of `currentPassword` and `totpCode`, from options that
  `POST /api/auth/passkey/step-up/options` issues (bound to the user, listing the
  user's passkeys, user verification required, 300 s, single use), so a
  passkey-only guest can step up on the server. Since U27 the web app's step-up
  dialog offers it: the password form first with a "Use a passkey instead" switch
  when the account has a passkey, and only the passkey proof for an account whose
  profile says `hasPassword: false` (a delegated token's profile leaves the field
  out, as it does `totpEnabled`). The group's code review led to these changes. An
  account without a password cannot remove its last passkey (409
  `last_sign_in_method`, checked before step-up and again under the account's row
  lock; the web app disables that delete); this narrows a capability and was taken
  under the owner's 2026-12-15 instruction, for the owner's review. The five step-up
  routes declare their 503 with `Retry-After`. The signature counter never moves
  backwards (`GREATEST`). The six requests share their step-up constraints. The
  review's untested paths now have tests. The Web group's review led to these: the
  step-up dialog offers a passkey only where WebAuthn can run (a secure context
  outside the desktop app), and a passwordless account elsewhere is told so; a
  dialog unmounted during the passkey prompt makes no change; focus follows a proof
  switch; a refused passkey and `no_passkey` get their own messages; the profile is
  read again after a passwordless account sets a password; the passkey e2e specs wait
  for the options response and load through the retrying helper.
  The same unit fixed `PasskeyRepository::markUsed()`, which never saved the
  signature counter, so the cloned-authenticator check compared against the
  registration value.
- A member with no following device renews no lease and shows as away after 60 s.
  Every web join and start claims a device at once, so only other clients reach this.
- Not built: a way for an invitee to decline an invitation, and a cap on invitations
  per party.
- `WebSocketController::handlePartyJoin` still tests for the base `NotFoundException`,
  because Deptrac keeps `PartyNotFoundException` out of the Shared controller.
  `PartyJoinNotFoundTest` (batch two's U11) pins that a join's only not-found causes,
  an unknown party and a party deleted between its lookup and its lock, are exactly
  `PartyNotFoundException`, and that no refusal is a `NotFoundException`. A returning
  member whose participation row is gone joins again as a new joiner on the
  invitation they still hold; it was never a not-found cause.

Open in the web app:

- A guest outside a video's libraries cannot read their subtitle preference (404) and
  starts party videos with subtitles off; a `party` parameter on that read is not
  built.
- Invite people is not offered while a disc-menu title plays, because the party would
  play the video file by ID instead of the disc session.
- No live topic carries parties: the admin Parties page and a room's link page read
  every 5 s while visible. The room link preview names no owner, so the room page
  reads the user's room list to tell whether they own it. The user list does not
  carry `party.may_host`; the row menu reads it when it opens.

Sync and browser checks:

- In a failed Firefox attempt the wait-for-everyone hold ended after 16.2 s instead of
  30 s. The timeline ends a hold once no following member reports `buffering`, and the
  attempt kept no record of the starved member's reports. The spec should attach the
  recorder's reports when it fails.
- Recovery after a stall once took 6.7 s in Chromium against the 5 s bound, and one
  Firefox jam run came within 0.03 s of the drift bound; both are candidates for
  calibrating the music constants in `party-sync-constants.ts` before tightening any
  bound. The music target adds the reported output latency (`1848d759b`), which no
  browser has measured.
- In one Firefox attempt a member drifted to −8.4 s after another member was refused a
  stream, while its page signed a stream about once a second; not diagnosed.
- 22 existing browser specs (live updates, playback destinations, styling and TV)
  failed on the browser-test worker's preview with and without the party changes; not
  investigated.
- Not run: the 10-minute end of a party whose members are all away, in a browser;
  Safari and WebKit; the manual iOS background check. The browser specs, fixture
  changes and docs (U21) were not in the party code review.
- Not verified: the query plan of `WatchableTitleLookup::forVideo()`; a party replay
  racing a hand-set mark of the same title; a purge during a party turn; the slot
  refusal as an HTTP 409 body, slot admission for stream copies and an automatic
  multi-tier start through the HTTP route; that a player reload reuses its transcode
  request ID for slot accounting; that code outside the migrations tolerates the
  nullable `users.email` and `users.password`; the swoole bundle's entity-manager
  clear in a live server. No test races an end against a host transfer, kills a
  worker, or drives `PartyPlaybackEndListener`'s failure path.
- `PartyPlaybackGrantTest` gates the suite on a wall-clock latency comparison.
- `MediaWorkerRunnerTest::testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations`
  launches 65 PHP children against a 10-second deadline and fails under host load.
- `AudioTranscodeStreamTest::testEachSupportedFormatProducesItsCodec` failed on
  `master` in a local CI run before 2026-11-28; it was not rerun and the cause was not
  investigated.

## Non-security digests on xxh3, 2026-12-12

Baander's PHP hashes with xxh3 wherever a digest needs no cryptographic property,
following the [plan](docs/plans/2026-12-11-1940-perf-xxh3-non-security-digests-plan.md)
and the rule in the
[cryptographic inventory](docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests).

Open:

- The library file identity (`MusicScanner`, `MovieScanner`) is a 64-bit xxh3 of the
  whole file and identifies a catalog item across libraries, over bytes an outside
  party writes. The adversarial reviewer reasoned, without running it, that the same
  lane construction gives a same-length second preimage of a known file in constant
  work. Changing it needs its own design for deduplication and rescans; no change is
  decided.
- The OAuth client key set cache key (`ClientKeySetProvider`) is xxh128 because the
  server assigns both its inputs; a flow that lets a client choose its `client_id`,
  such as dynamic registration, moves it under the third question.
- The next baander.app deploy needs the screenshot check for diagrams: website block
  ids seed the Mermaid renderer and changed with xxh128.
- A worktree that hard-links `vendor`, `scripts/vendor`, `relay/vendor` or
  `node_modules` from the main checkout runs against that checkout's last install,
  not its own lock files
  ([solution](docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md)).
  Proposed guard, not built: the backend runner refuses when
  `vendor/composer/installed.json` differs from `composer.lock`, next to the
  "Install Composer dependencies first." check in `StaticCheck`, and the web test
  setup compares key installed packages with `ui/web/yarn.lock`.
- The development gateway's network now keeps the gateway's base+2 address out of
  Docker's pool (batch two's U18 and U19): `Gateway::configure()` recreates a network
  without the gateway on host 1 and the IP range on the upper half, under the gateway
  lock, after checking that only this state root's gateway and instance nginx
  containers are attached, then restarts the gateway if it was running and
  reconnects each nginx with its aliases. The first real migration ran on
  2026-12-15 at 13:41 CET through `make preview-up` on this checkout: before,
  `baander-development-gateway-40208d80a03b` had subnet `172.19.0.0/16`, gateway
  `172.19.0.1` and no IP range, with the running gateway at `.2` and three stopped
  nginx containers attached; after, the same subnet and gateway with IP range
  `172.19.128.0/17`, the gateway running at `.2`, the three stopped nginx still
  attached and the new preview's nginx at `172.19.128.0`. The 82 volumes from before
  were all still present; the 16 added were the new preview's. The preview answered
  200. The persistent instance's nginx was stopped throughout and stays attached.
  After the Gateway group's review the restore runs on its own executor, bounded by
  the cleanup budget and ignoring cancellation: before, a Ctrl-C or a lapsed budget
  during the recreate left the gateway down and every frontend detached. If `network
  rm` ran and the network is gone, the restore creates it again with the reserved
  subnet and range first; a frontend whose disconnect did not return rejoins only if
  `container inspect` shows it off the network. `DevelopmentHostTest` covers a real
  SIGINT during the recreate and the restart, right after `network rm` and during
  the first disconnect, a lapsed budget, a failed gateway `up` and a failed
  reconnect, against the fake daemon only; no run against a real daemon.
- `7bad4499a` fixed a player start race behind the "Independent web and worker media
  ownership in Chromium" failures. Why the signed subtitle asset request in those
  runs reached the router only after the first delivery answered is not established.
- The subtitle sidecars browser spec failed twice in Chromium at line 93 on a branch
  preview on 2026-12-11 (`aria-valuenow` "4" and "3" instead of "2" after `k`, Home and
  two ArrowRight presses); that worktree's `node_modules` held `@radix-ui/react-slider`
  1.6.1, older than the lock's 1.6.3. Not run on `master`.

## Test-suite running time, 2026-12-12

The [plan](docs/plans/2026-12-12-1939-perf-test-suite-running-time-plan.md) cut a
GitHub CI run's job time from about four hours to about half an hour: run 49084019310 on
`2041dd3d8`, the first with six backend shards, passed every job in 29.1 min from the
first job's start to the end of `build-and-push`.

Open:

- U7's ParaTest run of the tooling suite has not landed: `composer test:tooling` still
  runs PHPUnit serially, and `tooling-regressions` took 20.8 min in that run.
- Forgejo: no run of the split graph has been read (this session has no Forgejo API
  token), and no single-job re-run on either forge, which would show whether a re-run
  can download an earlier attempt's artifacts. On Forgejo the pull-only check jobs log
  in with `REGISTRY_TOKEN`, so the push token reaches more containers than before the
  split.
- Every GitHub check job builds the movie player again, about 28 s each.
- `f78b05e76` moved the encrypted backup qualification into `registry-backup-quality`.
  In run 49520506280 `registry-container-quality` took 8.1 min and
  `registry-backup-quality` 25.3 min, against 27.4 min for the combined job in run
  49337546368: on its own runner the backup job builds its three images without the
  container job's layer cache (18 min as a step there). The backup job built its four
  images in 13.1 min (API 4.9, voter 1.9, backup 1.9, contract 4.3) and ran the
  encrypted and cadence gates in 11.2 min; run 49526697964 built them in 8.9 min. The
  job now has a GitHub-only BuildKit cache, `buildkit-cache-registry-<relay tree
  hash>`, one local cache per image, which only a passing `master` run without an
  exact hit exports and saves; Forgejo skips it. No CI run has used it yet: its size,
  restore time and saving are unmeasured. `registry-container-quality` builds the
  same API and voter images and could restore the same entry.
- `production-image` did not get slower at `f78b05e76`. In the 24 passing runs from
  49066286906 to 49526697964, all on runner image 20261129.15.1, its build step took
  926 to 1687 s and followed the runner's speed: the six builds over 1580 s ran where
  the web frontend step took 42 to 45 s, the two fastest where it took 28 s. The step
  builds the production target cold by design (`PublicationWorkflowTest` refuses a
  cache a check job can write); the `build` job's worker build, which holds every
  production layer, takes 23 to 45 s from the warm cache. Kept cold, the recommended
  option, taken under the owner's autonomy instruction: it lengthens a run by at most
  about 4 to 5 min, on slow runners. The job keeps no build log when the build passes,
  so its stage times are unknown; a `--log` and an artifact upload would show them.
  The `build` job's comment that GitHub's hosted Docker lacks the containerd image
  store is out of date: the registry backup job's log shows that store on
  ubuntu-26.04.
- `frontend-quality` saves its coverage baseline and Yarn cache without the
  head-of-`master` check. While `master` moves during a run, `latest` and the coverage
  baseline wait for a run that finishes at the head.
- Docker Hub's unauthenticated pull limit failed the worker operator lifecycle and
  standalone worker outage drills in run 49088829026; CI logs in only to `ghcr.io`. A
  read-only Docker Hub login, which needs a repository secret, or a pull-through
  mirror would lift the limit; neither is decided.
- Outside the lanes a backend run spends about 25 s in discovery, 55 s in finalize
  (each lane's `.cov` is loaded three times) and 60 s tearing down stacks; the
  simplify review's proposals for these were not taken.
- Timing-bound tests that failed under load and passed alone, none reproduced:
  `WorkerDeploymentLeaseTest::testRenewalCannotResurrectLeaseThatExpiresWhileWaitingForUnchangedRow`
  (lock timeout with ten local lanes) and the media ownership drill's "Timed out
  waiting for native pause to commit" in `worker-chromium` (run 49071018087). The
  renewal test that failed the same way is fixed (see [Master CI](#master-ci)).

## One-gigabyte worker footprint, 2026-12-10

On 2026-12-11 the owner withdrew the 1 GB claim of the
[footprint plan](docs/plans/2026-12-08-1727-fix-one-gigabyte-worker-footprint-plan.md)
(OD7 Option A): the 1 and 2 GB starting points stay as unqualified examples, no size
below 4 GB carries a claim, the Raspberry Pi 3 B+ claim of the preset-ladder plan
lapses, and U15, U17 and U18 do not start. OD1-OD3 were taken as Option A under the
owner's delegation and await the owner's review.

Open:

- Not run after the full PHP dependency update (PHPStan 2.3.7 to 2.4.0 among it): the
  online full dependency check, and the PhpStorm pipe-inspection agreement check the
  coding conventions ask for after a PHPStan upgrade.
- `predis/predis` 3.8.1, `sebastian/comparator` 8.4.1 and `web-auth/webauthn-lib`
  5.3.19 are newer than the locks with nothing holding them back (the stable-release
  blockers table in
  `docs-book/part-2-developer-guide/getting-started/php-dependencies.md`), so the
  next full update within the constraints takes them.
- The shared development gateway reaches Docker through the calling instance's target
  since `5cb21bb1b`; not verified end to end.
- `stop --cleanup` leaves each run's `docker-proxy`, `log-index`, `logs`,
  `postgres-socket` and `kernel-cache` volumes in the guest: it removes only the
  configuration's volume list and the configuration volumes.
- Since `b0e15d14b` the web workflow tests remove `DOCKER_HOST`, `DOCKER_CONTEXT`,
  `BAANDER_TEST_DOCKER_CONTEXT`, `BAANDER_DOCKER_EXECUTABLE` and
  `BAANDER_TOOLING_TARGET_FILE` from their children's environment, and pass with each
  set. A Docker setting in the primary checkout's `dev.local.json` would still reach
  those children; that file holds none today.
- Every managed preset writes the default autoscaling profile (minimum and maximum 1;
  `ImageProfile`'s in-image program), so preset deployments run one ordinary consumer
  at every size and `ordinaryConsumers` (2-4 from 8 GB) only caps the count. Owner,
  2026-12-10: keep 1/1 so the 4 and 16 GB legs stay comparable with their baselines,
  and decide separately, with its own measurements, whether the larger presets scale
  from 1 up to `ordinaryConsumers`.
- The 8 December run states (`*-run3-state` at 4 and 16 GB, `1gb-run-state`) record the
  Docker CLI as `/opt/rancher-desktop/resources/resources/linux/bin/docker`, which this
  host no longer has: `stop --cleanup` exits 127 before reaching Docker, so those runs'
  volumes stay in the guests.

## Developer documentation moved into the manual, 2026-12-10

`dev-docs/` is gone. What still describes the code now lives in the developer
guide, `docs-book/part-2-developer-guide/`.

Open, found during the move and not fixed here:

- The `dev` target sets `ENV XDEBUG_CONFIG=main`, which Xdebug's documentation
  treats as a step-debugging trigger. Not tested.
- No build copies `docker/dev/xdebug-osx.ini`. The preview's `app` service has no
  `host-gateway` mapping, so `host.docker.internal` does not resolve there on
  Docker Engine for Linux. The tracked `.idea/runConfigurations/Dev_Server.xml`
  names the container `baander-app` instead of a service and does not reach a
  preview. The `builder-swoole` stage comment in the `Dockerfile` still mentions
  io_uring, which its `configure` call does not enable.
- The PhpStorm page's menu paths, shortcuts and IDE behaviour were not checked in
  an IDE.

## Security layer latency, measured 2026-12-03

The [measurement](docs/verification/security-layer-latency.md) found that an
authenticated API request spends about 2.6 ms of its 4.3 ms median in security work,
about 1.9 ms of it in seven sequential PostgreSQL reads, and that every check can
stay. Its recommendations, as far as they are open:

1. Read the token's state in one query, an estimated 1.5 ms per authenticated request.
   Only the scalar read in `isAccessTokenRevoked` is built (794 µs down to 135 µs in
   the component bench); the rest of the query and a new measurement are open.
2. Trim the Redis work around the rate limiter and the jti check: send the pool's
   `PING` only after about a second idle, and evaluate the limiter in one script
   instead of a read and a commit, an estimated 100 to 200 µs. `EVALSHA` is not an
   option under the preset's Redis ACL.
3. Keep parsed DPoP proof keys in a per-worker cache keyed by thumbprint, about
   100 µs. The parsed RSA public key is already kept; its saving was not measured
   again.
4. Measure the 2-byte range answer again through nginx now that `open_tcp_nodelay` is
   on. Safari sends that request to start playback; it waited about 40 ms on a reused
   connection, measured only with curl over loopback.

The record also lists the options that would weaken a check, for the owner to decide.

## Disc security review, December 2026

On 2026-12-02 the owner asked for a security review of the disc playback code added
since the [audit of 2026-11-24](#security-audit-and-review-november-2026). Three
read-only reviewers examined commit `d97f1e6bb` that day: one on the native disc
menu runtime, BD-J and the worker image, one on the PHP sessions, endpoints and
worker handling, and one on libbluray. The owner answered the six decision gates on
2026-12-03; the answers and the plan they released are in
`docs/plans/2026-12-03-0921-fix-disc-security-review-findings-plan.md`, and the
fixes landed in `8243dfee9`, `8edab7ea5`, `5593a95db`, `03b6318cc` and `2ea76dc13`.
The review's full record, with every finding, the libbluray triage and the
qualification of the fixes, is in `git show 0c908102d:ROADMAP.md`.

S4 is closed by batch two's U21 and U22: an open Blu-ray pop-up idles out after the
menu's 600 s without input, counted from the member's last input (so a pop-up the
disc opens by itself after ten quiet minutes fails at the next renewal), and a
`content` session fails after six hours without input. Each media worker keeps at
most four disc menu children without a slot and tells the longest-parked one `end`
over its slot channel; that child fails its session and removes its files. The
video slot maximum reserves the parked children's 8 pooled connections: 142 video
slots at the 16 GB size instead of 145, and 134 instead of 137 beside 12 audio
slots. The cap is a fixed constant, not a profile setting. After the Disc group's
review the runner grants a waiting menu its slot before it applies the cap, so a menu
that asked for a slot is no longer ended when another parks (the review's probe, now
a regression test). An ended child holds its pooled connections until it exits: while
more than four children lack a slot, the runner keeps one video slot from new jobs
for each child beyond the cap, which keeps the connections within the reserve. No
measurement against PgBouncer.

S7 is closed by batch two's U20 and U23: each process reuses a backup's walk
verdict, a refusal included, for 60 s, and the walk stops at the first entry past
100,000, counting the Blu-ray `CERTIFICATE` tree too, and reads directories lazily.
Such a folder is refused at scan with a warning and at play with "A disc backup
holds more than 100000 entries." The scan no longer descends into a folder backup it
refuses, so ordinary files inside one (an .mkv, sidecars) are no longer indexed. One lookup lists at most 100,000 entries, at most
once a minute per process. No test walks the real 100,000; the tests use a smaller
limit through the same parameter.

S11 is accepted as a cost, not capped (batch two's U24, under the recommended answer
to OQ3). Blu-ray playlists are numbered 00000 to 99999 (`DiscTitle::MAX_NUMBER`), and
the probe refuses a disc that lists more than 100,000 titles (`MAX_TITLES` in
`probe.c`), so a cap at the format's ceiling would change nothing; a lower cap that
keeps the longest titles would drop titles a menu can reach on discs that ship
decoy playlists. A crafted backup therefore still costs one ffprobe run and one
Video row for each title the probe lists, as many as fit the probe's 1 MiB output
bound (`NativeExecutionProtocol::OUTPUT_BYTES`), and one movie extra for each
playable linear title of 30 s or more. Those probes run when a title is first bound
or the disc's revision changes; a failed probe is retried only after 24 hours or a
changed revision (`MovieDiscIngest::PROBE_RETRY_SECONDS`, since `6ff74e0d1`).

S12 is closed by batch two's U25, under the recommended answer to OQ4: the source
quality qualifies through the smallest tier whose pixel count, with the margin of
`EncoderProfile::COMMON_FRAME` (4096x2304) over 4K, covers the frame's, so 5120x1440
qualifies through 4K and 8192x360 through 1440p, and the latter is refused with 422
`requested_quality_unavailable` under a policy that stops at 720p. DCI 4096x2160
stays on 4K. The declared codec level comes from the smallest tier whose own frame
holds the pixels, because the margin admits frames above the reference tier's HEVC
level (1360x768 on 720p, 2048x1152 on 1080p). A PAL frame (720x576) now takes the
480p tier's bitrates scaled by pixel count, 1.416 Mbps where the 720p tier's gave
1.26 Mbps. After the Disc group's review the declared HEVC level also respects
H.265's per-dimension bound, Sqrt(8 x MaxLumaPs) (Rec. ITU-T H.265 (V11), A.4.1,
Tables A.8 and A.9): 2880x320 declares level 4, not 3.1. A source no tier holds
declares the lowest of levels 7, 7.1 and 7.2 whose Main tier holds its picture, its
rates at 30 fps and its buffer (15360x8640: 7.1, as its 356 Mbit buffer passes level
7's 240 Mbit), else level 8.5; `VideoProcessingRules::codecRfc6381()` declares the
same for HEVC above the ladder. No encode ran at the new frames, and x265's own
signalled level was not compared.

**Left open, not the plan's gates:** FFmpeg's own confinement, which the review kept outside scope; libudfread
1.1.2, which the rebuild still links and whose loops the record reads; the
`stat` oracle (N6), recorded as a residual in the threat model. N10, which the
native reviewer asked the libbluray reviewer to take and neither took, was closed
by the fourth batch (see the next section).
Not run by anyone: a real disc, a fuzzer, any AArch64 build, and a production
deployment - the standing pre-release policy holds.

### Findings in the runtime, the image and the sessions

The fix plan's scope table left N8, N9 and the scoped form of N12 to separate work.
The [fourth batch](docs/plans/2026-12-15-2123-fix-roadmap-batch-four-plan.md) closed
them, and N10 with them:

- N8, `f4fb6205d`: both helpers build with Debian's hardening set, and `make check`
  fails a helper that lacks `GNU_RELRO`, immediate binding, `__stack_chk_fail` or a
  fortified `__*_chk` import.
- N9 and N10, `503e1b766`: a `popup` before any playlist is answered `ignored`
  instead of reading `info_` while it is null. A libbluray call that returns no data
  charges 6,144 bytes, so the pop-up read-ahead stops after 64 MiB of such calls
  (10,923) and a navigation that returns only events fails after 1 GiB of them
  (174,763) with the existing read-budget error.
- N12's scoped form, `015fdb8b4`: the worker starts the menu runtime with the
  canonical library root and the canonical backup path relative to it (`.` for the
  root), both from `LibraryDiscBackups::resolve()`, so `RESOLVE_BENEATH` holds the
  open inside the library rather than inside the backup's parent directory.
- N6: the threat model's BD-J row records the `stat` oracle as a residual, with the
  other path calls that Landlock leaves unmediated and the filter allows (`access`,
  `faccessat2`, `readlink` and the path-based xattr reads). The filter refuses the
  directory watches N6 also named.

Two limits remained from the fixed findings:

- The cache sweep, `3989f2648`: it deleted only final sessions, so an open
  session whose worker died and whose player never returns kept its row. The daily
  sweep now first fails each `menu` or `content` session whose worker's lease lapsed,
  as the player's next read would, and deletes it a day later with the other final
  sessions; a session still preparing is unchanged.
- The Blu-ray timed still, `fa2b34276`: the runtime ended a timed still without the
  `navigate` message the DVD runtime sends, so a chain of timed stills shared one
  presentation list and its files went only at the next navigation. It now sends
  `navigate` with reason `still`, each still starts a list of its own, and the
  parent's `timedStillShown` workaround is gone.

The findings follow as the reviewers recorded them, the closed ones included.

"Input and effect" gives the reviewer's account of the defect, and "Established" says
how far it was tested and by whom. In an S row, "read" covers what the sessions
report calls confirmed: the whole path was read, and tested only where a test is
named.

Line numbers are those of `d97f1e6bb`. The reports name most files without a
directory; this table gives the directories in the tree of that commit. Other files
carry their path where they are cited. `Dockerfile` is the one at the repository
root. A libbluray file is marked as such, and its name and line numbers are the
reviewer's, in Debian's 1.3.4 source unless a tag is named.

| Files cited without a directory | Directory |
| --- | --- |
| `confinement.h`, `bluray_confinement.h`, `bluray_menu.cpp`, `menu.cpp`, `probe.c`, `bluray_overlay.h`, `protocol.h`, `spu.h`, `overlay.h`, `menu_protocol.h` | `packages/baander-disc-runtime/src/` |
| `README.md`, `Makefile`, `tests/bluray_fixture_check.py` | `packages/baander-disc-runtime/` |
| `DiscMenuExecutor.php`, `DiscMenuRuntimeProcess.php`, `DiscMenuSessionRun.php` | `src/Transcode/Infrastructure/DiscMenu/` |
| `DiscMenuSessionStore.php` | `src/Transcode/Infrastructure/Doctrine/` |
| `DiscMenuFiles.php` | `src/Transcode/Infrastructure/Storage/` |
| `MediaWorkerRunner.php` | `src/Transcode/Infrastructure/Worker/` |
| `SweepTranscodeCacheHandler.php` | `src/Transcode/Application/CommandHandler/` |
| `DiscMenuSessions.php` | `src/Transcode/Application/Service/` |
| `NativeDiscProbe.php` | `src/Transcode/Infrastructure/Disc/` |
| `ProcessExecutor.php` | `src/Transcode/Infrastructure/FFmpeg/` |
| `NativeExecutionDaemon.php`, `DeploymentContainerRecipe.php`, `DockerWorkerContainment.php` | `src/Shared/Infrastructure/Worker/` |

| Id | Severity | Where | Attacker | Input and effect | Established | Proposed fix |
| --- | --- | --- | --- | --- | --- | --- |
| N6 | Low | `confinement.h:186-193` and `bluray_confinement.h:20-25` (Landlock handles opens, not `stat`, `readlink` or watches); `confinement.h:100-165` (no rule for `inotify_*` or `fanotify_*`) | Author of a disc: Java alone for `stat`, native code for inotify, because the JDK's watch service needs `socketpair`, which the filter refuses | Disc code sees the existence, size, owner and modification time of any path and the target of any symbolic link. With native code, an inotify watch on any directory the worker's user may read reports the names of files as they are created, opened or deleted there. On a server this shows which files in other libraries are being played and the names of the application's temporary files. The disc has no network, so it needs a way out: the overlay image shown to the viewer, or the forged messages of N5. | Reproduced by the native reviewer: `stat /etc/shadow exists=true length=634`, `/proc/1/cmdline exists=true` (a pid oracle), `inotify_add_watch(/tmp/work/watched) -> 1` on a directory inside the test container, then `orphan 48 saw file name 'private-file-name.txt' (mask 100)`, while opening the same directory for a listing was refused. | Refuse `inotify_init`, `inotify_init1`, `inotify_add_watch` and `fanotify_init` in the filter. The `stat` oracle cannot be filtered by path; record it as residual in the threat model unless the runtime gets a private mount namespace. |
| N8 | Low | `Makefile:4-5`, `:33`, `:37-38` (`CFLAGS ?= -O2`, `CXXFLAGS ?= -O2`, no `LDFLAGS`); `Dockerfile:124-125` passes none | None on its own | Both helpers are built without hardening flags. They hand stack buffers to the disc libraries (`menu.cpp:167`, `bluray_menu.cpp:339`, `:1032`, `probe.c:189`), so a write past one of them by a library defect would meet no canary, and a corrupted GOT entry stays usable. | Reproduced by the native reviewer with `readelf` on `/usr/bin/baander-disc-menu` and `/usr/bin/baander-disc-probe` in the image: position-independent executable and non-executable stack, yes; `GNU_RELRO` present but no `BIND_NOW`; no `__stack_chk_fail` import; no `*_chk` imports; no IBT or shadow-stack note. | Default the Makefile to Debian's hardening set (`-fstack-protector-strong -D_FORTIFY_SOURCE=3 -fstack-clash-protection -fcf-protection -D_GLIBCXX_ASSERTIONS` and `-Wl,-z,relro,-z,now`) and check the installed binaries for it in the image build. |
| N9 | Low | `bluray_menu.cpp:1026` (evaluated before the phase test at `:1027`) and `:1033-1043`; `DiscMenuSessionRun.php:426-432`; libbluray `bluray.c:2013-2016` | First part: a session member. Second part: the author of a disc | First: a member sends `popup N S` while no playlist has started, for example on a BD-J disc that shows graphics only. `info_->clip_count` is evaluated before the phase test while `info_` is still null, and the parent forwards any command its grammar accepts in any state. The runtime crashes and the member's own session fails. Second: a disc whose long title has an interactive graphics stream without a pop-up and a play item that ends in an infinite still before the last one. libbluray then returns 0 bytes with a `STILL_TIME` event on every call, the read-ahead loop never reaches one of its ends, and the runtime spins on one core and reads no commands, `stop` included, until the parent kills it. Both stay within one session. | First part reproduced by the native reviewer: `SIGSEGV … si_addr: 0x0000000000000010`, `Problematic frame: C [baander-disc-menu+0x1e48a]`, exit status 134. Second part plausible, not run. The forwarding in any state was handed to the sessions reviewer, whose report records the command grammar as sound and says nothing about state. | Test `info_` before line 1026 and bound the loop by empty reads, as `step()` does with `EmptyReadLimit`. |
| N10 | Low | `bluray_menu.cpp:346-361`; compare `menu.cpp:173`, where the DVD runtime counts every call; libbluray `bluray.c:3645-3655` | Author of an HDMV disc | Movie objects jump between titles in a cycle without playing a playlist. `bytes_` grows only with data and any event resets `emptyReads_`; libbluray's own live-lock check counts only loops that yield no event, and each title jump yields one. The runtime stays in its running phase on one core, sends nothing and never fails, for as long as the client keeps the session alive. It holds one video slot, so the cost is that slot. By design rather than defect, the budgets reset after every timed still (`bluray_menu.cpp:832`, `menu.cpp:362`), so they bound one navigation, not a session. | Plausible. The native reviewer read both code bases and did not execute it, because it needs an authored movie object file. That reviewer asked for the libbluray reviewer's view; the libbluray report does not address it. | Count calls that return an event toward the navigation budget in `step()`. |
| N12 | Low | `README.md:283-284`, `:123-125`, `:125-127`, `:39-41`; `tests/bluray_fixture_check.py:355`; `DiscMenuRuntimeProcess.php:104`; `NativeDiscProbe.php:28` | For the second statement, someone who can swap a directory of the library for a link. None for the others | README statements the code does not match. First, "cap its heap at 512 MiB": libbluray passes `-Xms256M -Xmx256M` in its own arguments, which are read after `JAVA_TOOL_OPTIONS` and win, and the fixture check only looks for the string `-Xmx512m`. The cap is tighter than documented, so this is a documentation and test defect, not a weakness. Second, "The worker starts it in the scoped form, with an absolute library root and a backup path relative to it": the parent passes `dirname($backupPath)` and `basename($backupPath)`, so `RESOLVE_BENEATH` holds the open inside the backup's parent directory and the components above it are resolved freely. The parent resolves the real path inside the library first (`LibraryDiscBackups::resolve`), which leaves a window between that check and the runtime's open. The metadata reader gets the real library root. Third, "it exits when its parent process does" and "the helper cannot signal a process outside its Landlock domain" hold for the runtime's own code and not for code a disc runs in it (N2, N3). | First statement measured by the native reviewer in the Xlet: `Runtime.maxMemory() = 259522560`. The others were read. | Pass the library root and the relative path, as the README says. The report names no fix for the other statements beyond calling the first a documentation and test defect. |
| S4 | Low | `MediaWorkerRunner.php:206-208`, `:260-266`; `DiscMenuSessionRun.php:138-148`; `DiscMenuSessionStore.php:260`; `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php:48-59` | Signed-in user | Open a menu under six different `requestId` values, start a title in each, and read each session once a minute; the title itself need not be played. A `park` line frees the slot while the child stays in `$children`, `freeSlot()` counts only held slots, and the idle limit applies to `menu` only. Six PHP job children and six runtimes stay alive without a slot and without a time limit, per user. Live runtimes on a worker are bounded by users times the share, not by its video slots, which is the bound the project sizes hosts by. | Read by the sessions reviewer. Memory per runtime was not measured and the host's behaviour under that pressure was not traced; the report's figure of `-Xmx512m` per JVM conflicts with N12's measurement. The native reviewer made the same point from the runtime's side (N4). | Cap parked disc menu children per worker in the deployment profile, and end a parked session after a bounded time so a menu call reopens it. |
| S7 | Low | `src/Library/Infrastructure/LibraryDiscBackups.php:67-86`; `src/Library/Infrastructure/Scanner/DiscFolderMembers.php:56-75`; `src/Catalog/Infrastructure/VideoService.php:87-93`; `src/Catalog/Infrastructure/VideoPlaybackInformationService.php:27`; `src/Media/Application/Service/DeliveryDecisionService.php:86`; `src/Media/Interface/Controller/OriginalMediaController.php:100`; `DiscMenuSessions.php:61`; `src/Auth/Infrastructure/Security/ApiRateLimitListener.php:64`; `src/Transcode/Infrastructure/Subtitle/SubtitleAssetDelivery.php:44-58` | Author of a folder backup with very many entries, for instance a `BDMV` tree padded with a million empty files, and a signed-in user who may play it | `GET /api/videos/{publicId}/playback-information` for a title of that backup, repeated within the generic limit of 30 a second. A signed subtitle asset URL of such a title has no generic limit, because `subtitle_asset_file` is exempt, and its delivery resolves the source at the start of each request and again after preparation. `resolve()` lists every directory of the tree and takes the real path of every entry, inside a web worker, on every source lookup of a disc title. A large enough tree holds a worker for seconds per request, and a few requests a second hold them all. For an ordinary backup of a few thousand files the walk is an added cost on each of these requests. | The sessions reviewer read the per-request walk. Its duration, and whether it yields to other coroutines, were not measured. The subtitle route needs a disc title whose subtitle key resolves and signs; that step was not traced. | Cache the verdict per backup against the tree's change (the scan's observation or the newest directory mtime) for a short time, and bound the entries walked. |
| S11 | Low | `NativeDiscProbe.php:57-83`; `probe.c:19`; `ProcessExecutor.php:186`, `:210`; `src/Catalog/Application/Service/MovieDiscIngest.php:423-438`, `:150-180` | Author of a disc | A Blu-ray folder or image with thousands of small playlists. PHP accepts every title the probe lists. The probe allows 100,000; the 1 MiB output bound leaves several thousand, and a disc past it is skipped. One backup makes thousands of FFprobe runs in the ingest handler, thousands of Video rows, and an extra on the movie for every title of 30 seconds or more that probes. A title whose probe failed is probed again by each later ingest of the backup. | Read by the sessions reviewer; how often a backup is ingested again was not traced. | Bind at most a fixed number of titles per backup, longest first, and record a failed probe against the disc revision so it is not repeated. |
| S12 | Low | `src/Transcode/Domain/ValueObject/QualityTier.php:116-139`, `:142-148`, `:178-181`; `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php:319`; `src/Transcode/Application/DTO/RequestedQuality.php:40-45` | Signed-in user, once a library holds a source far wider than its height's tier | `POST /api/stream/sign` with `"qualityTier": "source"` for a 5120x1440 file, or for a crafted 8192x360 file. The source quality qualifies through the smallest tier at least as tall as the frame, and any source frame of at least 2 by 2 is accepted. The start is admitted as 1440p, or as 360p, and encodes 7.4 or 2.9 million pixels a frame: twice the 1440p tier, or twelve times the 360p tier the stream budget qualified. The encode still takes one slot. Width and height reach FFmpeg as integers. | The sessions reviewer read the arithmetic; the encode was not run. | Qualify the source quality through the smallest tier whose pixel count covers the frame's, not its height. |

### Not covered and not verified

- **Later commits on master.** The reviewers read `d97f1e6bb`, and the line numbers
  here are that commit's. Four commits made on master later the same evening change
  code that findings describe. Their subjects and messages were read for this record;
  their code was not compared with any finding, so none is recorded as a fix.
  `6ff74e0d1` probes a failed disc title again only after 24 hours or a changed source
  revision (S11). `c5649d6f2` measures a Blu-ray menu session's scratch on each lease
  renewal and fails the session above 1 GiB, and its message says
  `DiscMenuFiles::remove()` and `bytes()` no longer throw on a directory the runtime
  left without read or execute permission (S3, S1). `abb520d90` runs FFmpeg and
  ffprobe on disc titles under a Landlock launcher (the FFmpeg reading above, option
  C and decision 10). `ffb7b7dc0` refuses a Source the worker's encoder cannot take
  with 422 (the admission S12 describes).
- **Disc libraries nobody reviewed.** libdvdread 6.1.3 and libdvdnav 6.1.1, on which
  the DVD runtime and the metadata reader depend, and the libaacs and libbdplus
  source. libudfread 1.1.2 was screened only: 13 of about 25 candidate diffs.
- **FFmpeg.** The libbluray reviewer read that FFmpeg runs with no Landlock rule and
  no seccomp filter. Nobody reviewed FFmpeg's disc inputs (`docker/ffmpeg/`), its
  decoders, or a design for confining it; the native and sessions reviewers put its
  confinement outside their scope.
- **Handed over and not picked up.** The libbluray report does not address N10, which
  the native reviewer asked to have shown to that reviewer. The sessions report has
  no finding on a cap for cells or session bytes, or on `popup` being forwarded in any
  state. The libbluray reviewer left open how long a spinning runtime or FFmpeg is
  allowed to run; the other two reports give no limit for FFmpeg.
- **Not traced.** The path from the executor's exception to the runner's (the lead);
  what the worker supervisor does after the media runner ends; in which process and
  container the probe runs, and that it runs on a scan without viewer action; how
  often a backup is ingested again; the subtitle-key step of S7.
- **Not run.** The lead ran none of the reproductions. No reviewer ran the runtime
  package's own tests, a real disc or a fuzzer. The sessions reviewer ran neither the
  runtime nor the application, so its sizes, rates and memory figures are from reading
  unless a test is named.
- **Platforms.** AArch64; kernels without Landlock ABI 6 (the `tgkill` point of N3 is
  from reading); container runtimes other than Docker with its built-in profile;
  hosts without SELinux. Not verified: that Docker's default seccomp profile is in
  effect in the worker containers; the Landlock ABI of deployment hosts; whether the
  worker uses SysV or POSIX IPC that the runtime could reach. Core dumps:
  `RLIMIT_CORE` is unlimited in the runtime, and where a dump of an aborted JVM goes
  was not tested.
- **Kernel behaviour the libbluray reviewer relied on.** Landlock's ptrace
  restriction, that Landlock does not govern executable mappings, and whether
  `memfd_create` with `execveat` passes Landlock's execute rule.
- **PHP code outside the sessions review.** `DiscBackupObservedHandler`,
  `ScanLibraryHandler`, `FilesDiscoveredHandler`, the decoding of the disc backup event
  payload, `DiscBackupObservation::reconcile()` and the disc-related console commands
  (`MovieScanner` was read for the probe call only); the subtitle asset feature except
  where a disc title's stream reaches the burn-in filter; the web client's quality
  menu; whether WebSocket ticket issuance is limited by scope for delegated tokens;
  the three share cases the earlier code review left unproven; `ui/electron`, the
  generated API client and `openapi.json` beyond the route list.
- **Upstream.** Whether upstream holds fixes for the two CVEs outside the public
  repository, and whether its 1.5.2 release tarball bundles libudfread.

## Typed roles, permissions and scopes

Owner decision, 2026-11-22: plan a separate refactor of role, permission, OAuth-scope
and authentication-attribute strings into enums, with permission-path builders.
Settle the builders' scope in that plan. Keep `security.yaml` strings and test
that they agree with the enums.

## Person credits and catalog follow-ups

Concerts need Catalog targets before Person credits. Provider-wide filmographies
need visibility rules; further MusicBrainz recording, release and work relationships
need mapping and precedence rules. See [People and credits](docs-book/part-1-operator-guide/media/library-management.md#people-and-credits).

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
  cancellation.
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

Signed-in listeners can use the same named EQ profile across devices and assign
it to an output.
[Implementation plan](docs/plans/2026-11-29-1700-feat-equalizer-profiles-and-output-assignments-plan.md)

- [ ] Obtain a single passing `make ci` run with full coverage. The integrated run reached its 60-minute limit with two PostgreSQL workers unfinished. A separate four-worker CI run executed all 1,794 tests assigned to those workers without coverage. Comparing the two result manifests with discovery accounted for all 16,389 backend cases, with zero missing or unexpected cases. Every reported failure passed a focused rerun. The timed-out run produced no complete coverage report.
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
  setting rather than the session's.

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

- TSDuck qualification is owner-accepted blocked work: declared `tspyphp*` bridge
  functions exist neither in upstream v3.43-4549, the Docker build nor repository
  history. The PHP 8.5/FFI/PHPUnit 13 probe fails, not skips. A C++ bridge and CI
  integration require separately scoped work; no native callback/lifetime pass exists.
- Six operator-dependent tooling cases and registry thread/fuzz/container/backup
  modes remain separately unqualified. Registry release/sanitizer passed on the
  recorded derivative; the owner interrupted the thread gate.
- Historical 10,966-test results and the merge at `7aa0172fb` are not final upgrade
  acceptance.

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
- Documentation mismatches: video device transfer lacks maintained documentation
  despite its browser test; radio sync uses only subscribed countries and the app
  never calls refresh; ingestion already queues the cover extraction described as a
  separate post-scan step.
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

`HW_BITRATE_MULTIPLIER` reaches diagnostics and `SegmentEncoder`, but the
uncalled `applyBitrateMultiplier()` never applies it.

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

A same-size, in-place video rewrite that preserves file identity and timestamps
within one second still requires a rescan.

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
- Installations use Baander's official registry relay by default (owner,
  2026-12-10). The registry relay is never part of an installation or its
  deployment profiles; Baander hosts the official one, and only super admins
  host their own. No default registry address exists in the application or
  client code yet, and the operator guide does not state the default; update
  the [deployment topology](docs-book/part-1-operator-guide/getting-started/deployment-topology.md#the-optional-registry)
  once the default exists.

## Application release acceptance

- Rehearse backup restoration before migration rollout under the
  [upgrade guide](docs-book/part-1-operator-guide/maintenance/upgrading.md); this does
  not reopen qualified fresh-install/migration behavior.
- Resolve notice, provenance and embedded-dependency gaps before release-image
  redistribution. Keep evidence in the
  [application review](third_party/inventory/application-review.md), follow the
  [collection procedure](docs-book/part-2-developer-guide/contributing/packaged-inventory.md) per artifact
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

Coverage-budget acceptance remains under [OAuth](#oauth-pushed-authorization-requests-and-auth-hardening),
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
  learnings.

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

## Preview removal and dangling preview volumes, 2026-12-08

Retiring a worker boot deletes its `baander-worker-controller` tag, and Docker refuses
(`must be forced`) when that tag is the only name of an operator image a running
container still uses, as the persistent instance's `log-agent` did after a host reboot
on 2026-12-08. A second tag on the image let the recovery reach `phase = ready`; the
retirement path should not depend on that extra tag.

## Playback waiting feedback

The [playback waiting feedback plan](docs/plans/2026-12-11-1940-feat-playback-waiting-feedback-plan.md)
is delivered: the waiting screen, the server-reported preparation stage, Retry on the
player's error, and the stream release on page departure in Chromium and Firefox. A
reload ends the stream (owner decision, 2026-12-13).

Open:

- The two-command drill copies only the log of the replacement web container, so the
  server's record of the reloads, including Chromium's release, is lost; Chromium's
  release there is inferred from the new session starting within about 5 s.
- The Chromium busy start meets the 100 ms acknowledgement only on a quiet host: it
  took 116 ms at a load average of 22 and 121 ms at 28.
- Departures other than `page.goto` (a link, a typed URL, closing the tab, a reload)
  and a real network loss without a close frame were not tried with the Firefox fix.
- In 3 of 17 trials before the fix, a debug worker saw Chromium drop a keepalive
  `fetch` that the page had issued; once it was the close report. The cause is
  unknown.
- The server answers a start's 503 without the slot stage when the admission deadline
  passes while `everyVideoSlotOccupied()` is false. In the busy start that happened
  while other holders were still starting. The viewer then reads "Starting the
  video…" during a slot wait. Batch six's reading of the code, not confirmed by a run:
  the slots the database count misses are held by media worker children that no row
  records, ones launched for a pending admission and not yet claimed, and ones whose
  admission was refused while they ran. The waiting-feedback plan's rule, which the
  owner approved, names the slot wait only when every video slot is occupied, so
  closing the gap needs a slot record the media worker keeps or a change to that rule.
- Rerun the quality change after a resumed paused wait in a browser.
- Not covered by a browser check: a disc title without a preview (no disc fixture),
  and the still of an episode the player advanced to. The TV fixture's autoplay
  advances only inside the one file that holds its first two episodes, so the episode
  it advances to never gets a start of its own; the check needs a fixture episode in a
  separate file after them.
- From the code review, not fixed:
  - Back after Retry may wait behind the retried start when the failed tab is still
    the active destination, because the load's abandon signal reaches only a transfer.
    The detail page's Play has the same gap.
  - A disc title retried after a failure may play its default audio track, as the
    menu's audio choice is applied once per title sequence.
  - A play interrupted by an `AbortError` with nothing playing again leaves its play
    command to its command timeout.
- The manual skip check on a 4K HEVC title from the media library.
- The persistent instance's gateway record named the removed Rancher Desktop CLI on
  2026-12-11; not rechecked since.
- `TranscodeProcessPool::extractSubtitles()` has no production caller since the
  subtitle readiness gate, which nothing filled, was removed on 2026-12-14; it stays
  for movie subtitle extraction.
