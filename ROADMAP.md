# Baander roadmap

## Resume here

Choose work from the [retained plans](docs/plans/) and the open items below.
The [night disc playback checkpoint](#disc-playback-checkpoint-2026-12-02-night)
records the work merged after the evening checkpoint and the remaining disc work.
The [disc security review](#disc-security-review-december-2026) of 2026-12-02 records
three reviewers' findings on `d97f1e6bb`, their proposed fixes and the owner's open
decisions; no fix has been made in response to it.
The [post-quantum secret safety checkpoint](#post-quantum-secret-safety-checkpoint-2026-12-03)
records HMAC access tokens, the 256-bit secret floor and the registry's post-quantum
changes on `feat/post-quantum-secret-safety`, with the checks still owed.
The [xxh3 digest checkpoint](#non-security-digests-on-xxh3-2026-12-12) of 2026-12-12
leaves three older checkouts to move onto `master` before their next preview.
The [watch parties and jams checkpoints](#watch-parties-and-jams-2026-12-12) track
the party plan's units as they land on `master`.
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

### Disc playback checkpoint (2026-12-02, night)

Master `d3d549d2a` carries the commits below on top of the
[evening checkpoint](#disc-playback-checkpoint-2026-12-02-evening). At 19:50 the
owner asked to merge each verified piece into master, continue down the remaining
work, and take the recommended option on decisions that do not go against the
project. This list of remaining work replaces the evening list. The
[disc security review](#disc-security-review-december-2026) and the
[trimmed Java runtime checkpoint](#trimmed-java-runtime-checkpoint-2026-12-02) are
separate work.

| Commit | Change |
| --- | --- |
| `b6a5264d1` | [Learning](docs/solutions/performance-issues/doctrine-rewrites-a-jsonb-array-field-on-every-flush-when-its-keys-come-back-reordered.md): Doctrine rewrites a `jsonb` array field on every flush when its keys come back reordered. |
| `d4263b4ec` | 6K, 8K, 10K and 12K tiers from one tier list (`QualityTier::NAMES`); each worker measures its hardware encoder's largest frame at start; `POST /api/transcode/sessions/` refuses a tier that does not fit the source or is not qualified (422 `requested_quality_unavailable`). |
| `7c2f7d62d` | CI repairs: the DASH check's dash.js field, the proof Dockerfile's base default, `ReferencePagesTest`'s partial, Mailpit read through cURL, the Safari baseline's CSP header, the equalizer page copy, and diagnostics for the PID 1 drain drill. |
| `6ff74e0d1` | A failed disc title is probed again after 24 h or when its disc's revision changes; a disc ingest locks its movies' rows (`FOR NO KEY UPDATE`, ID order) while judging their discs. |
| `c5649d6f2` | Disc menus: the session reads runtime output while it arrives, encodes the first presentation and then the menu, and reuses encodes from a content-keyed cache (1 GiB, least recently used first); a Blu-ray menu's scratch is capped at 1 GiB. |
| `abb520d90` | FFmpeg and ffprobe on a disc input run under `baander-disc-menu confine`, a Landlock domain that reads only the pinned backup path and system paths and writes only the job's output directories. |
| `7e6f85150` | A playback transfer whose state read gets no answer stays pending, is read again after 1 s, and fails after 30 s without an answer. |
| `ffb7b7dc0` | Session create accepts `source`; signing refuses an unencodable Source with 422; `debug:hw-transcode` shows the measured encode frame. |
| `99c1e9c3c` | The transcode cache sweep runs daily at 04:30 UTC; the 24 h idle rule also ends finished sessions; VAAPI encodes upload software-decoded frames and keep the sample aspect ratio. |
| `e236837ca`, `030e32d8c` | The scheduler example creates the messenger sweep job; the cleanup page names the jobs it removes; [learning](docs/solutions/best-practices/a-browser-check-closed-without-leaving-its-page-stays-the-playback-runner.md) on browser checks that close without leaving the page. |
| `0d86a16d5`, `79f353bd5` | Python-free tooling: nine fixture scripts ported to PHP, and the Blu-ray fixture generator rewritten in Node with its own UDF 2.50 image writer. |
| `589813b2a` | A hardware encoder qualifies by decoding its own test encode; each accelerator tries HEVC, then H.264; signing refuses a permanently unavailable named tier with 422. |
| `310a66309` | A start waits once for all its tiers; the web player retries a start that gets no answer for up to 90 s and falls back to Auto when a chosen quality is unavailable. |
| `e699f2f9f` | libsvtav1 encodes with VBR and `maxsection-pct=150`; Quick Sync uses the look-ahead options FFmpeg 8.1 has; encoder options are checked against the image's FFmpeg. |
| `a3af85f8d` | The disc menu runtimes keep every cell chunk within 1 MiB. |
| `24368f4e4` | Software encoders qualify by the same round trip as hardware encoders; every call site passes each encoder's own rate control; the declared AV1 level follows Annex A. |
| `0e2425cd0` | An unanswered lease reply is retried inside the confirmed window instead of revoking; wider lease and heartbeat windows; the updater retries an unconfirmed retirement up to 3 times. |
| `29a83b3c8` | A prepared Play seeks as soon as its start answers; a resumed encode starts in the cursor's segment; the first ready waits for a 6 s runway. |
| `2e0a79c94` | Copy-source verification reads on through a seek, pause or resume, and a cancellation during it ends as cancelled; before, a seek during verification failed the copy with an empty reason. |
| `91eeb4d7d` | A failed run releases its claim under its latest revision; an empty failure reason names the exception and line; a media child's output reaches the container log. |
| `8dee11a61`, `8e910fc0f`, `3a6b0f2a1` | CI repairs from the first full run: PHPStan scope, the signed delivery test's startup, the live Swoole master PID, the details page's Play waiting for the registration; every JavaScript project updated within its ranges. |
| `2ac8d1f2b` | Blu-ray direct stream at the Source quality: the title's H.264 or HEVC video is stream-copied and its audio converted to AAC. |
| `acfa91a8d` | Blu-ray titles are entered at disc entry points read from the EP map, so encode and copy seeks take milliseconds instead of minutes. |
| `7a8fa3884`, `d3d549d2a` | A/V sync checked on the browser's timeline for B-frame copies and encodes; a copy whose audio starts after the video converts and pads it. |

The lead ran these checks; each commit message gives the scope of its runs:

- Backend: each batch passed its focused unit and database runs, the largest
  3,859 and 220 unit tests (`d4263b4ec`) and 76 and 81 database tests
  (`6ff74e0d1`, `c5649d6f2`). PHPStan on the changed PHP, Deptrac and the import
  check were clean on every batch.
- Runtime: `make check` for `abb520d90`, as uid 33 without capabilities, printed
  the metadata arithmetic, source confinement, confined media command (Landlock
  ABI 11), menu and Blu-ray menu checks as passed.
- Tooling: `ReferencePagesTest` passed 14 tests and `BuildInputsTest` 26 in the CI
  image; `PythonBoundaryTest` still fails.
- Web: 1,443 tests on `d4263b4ec` and 1,386 on `ffb7b7dc0`, with typecheck and
  ESLint.
- Preview on `b6a5264d1`: the rescan placed Disc 1 as 1 version and 3 extras and
  Disc 2 as a bonus disc with 25 extras. A headless Play of *Kampen Om
  Næsbygaard* reached playing after 9.9 s at 1920×1080. Harry Potter played once
  (22.8 s) and failed twice with "The destination did not answer the playback
  request"; a worker traced both failures to the previous check's browser, which
  closed without a close report and stayed the session's runner for its 30 s
  presence lease. The check scripts now leave the page before closing.

Workers reported, not rerun by the lead: the RX 9070 measured 8192×4320 for
`hevc_vaapi` and `av1_vaapi`; Disc 1's menu was ready after 10.1–12.8 s before
`c5649d6f2`, 5.2–6.4 s with a cold cache and 0.3–0.4 s with a warm one; a confined
probe and confined CPU and VAAPI encodes of Disc 1 succeeded, and a member swapped
for a symlink was refused under confinement; before `99c1e9c3c` every VAAPI encode
of a DVD failed on the RX 9070, and after it `h264_vaapi` encoded Disc 1 at Source
and 720p with the right aspect ratio.

Decisions on 2026-12-02 (night): each worker probes its encoder's frame (owner);
under the owner's standing instruction the lead took the recommended options: a
failed title waits 24 h or a revision change; the check scripts, not the server's
presence lease, change for closed browsers; signing answers 422 for a named tier
that is permanently unavailable; the encoder qualification decodes its own test
encode; the ten Python files are ported to PHP instead of excepted from
`PythonBoundaryTest`; the reworded equalizer copy keeps its claims.

Later the same night: the preview refreshed to `99c1e9c3c` played *Kampen* (13.0 s
to first picture) and Harry Potter twice (21.3 s and 20.6 s) through the confine
launcher, all passing. GitHub's `Public website` workflow passed on `e236837ca`, its
first pass since 2026-11-28; every full `CI` run was cancelled by the next push.
From about 20:47 to 23:05 the owner's persistent instance was down. A worker traced
it on 2026-12-03: the updater retired the workers while activating `7c2f7d62d`, the
retirement's `recover` ended `operation_unconfirmed` (the cause was not recorded;
probably a 10 s Docker command deadline at load 31–40), and the updater blocked
until an explicit recovery. The preview's workers exited at 20:34 for a different
reason: a lease reply that got no answer revoked their authority for good. The
lead checked that no migration lay between the last ready revision (`d4263b4ec`)
and the target (`7c2f7d62d`), ran `make dev-recover`, and the instance became ready
again, updating to `589813b2a` by 23:11. `0e2425cd0` fixes both paths.

On the preview refreshed to `29a83b3c8` (00:40 CET), Harry Potter reached first
picture 10.7 s and 10.0 s after load and played 12 s continuously each time, against
21.3 s and 20.6 s on `99c1e9c3c`. *Kampen Om Næsbygaard* failed twice: "The video
could not be converted for playback.", with the refresh signing answering 410
`failed`. A worker traced it to a defect from `faf4619a6` that `29a83b3c8` exposed: the
player's early seek reached the worker while it still verified the copy source, and
the seek's exception escaped as a failure. On the preview refreshed to `2e0a79c94`
(01:25 CET), three Plays of *Kampen* reached first picture after 7.4 s each at
1920×1080 and Harry Potter after 8.4 s, each playing 12 s continuously.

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
3. **CI on master.** The first full GitHub `CI` run after the repairs (47009092749
   on `9cf000a11`, 2026-12-03) failed five steps; `8dee11a61` (application PHPStan
   over the tooling fixture scripts, `SignedDeliveryFirewallTest`'s mocked startup,
   the API server's stale Swoole master PID) and `3a6b0f2a1` (the details page's Play
   racing the playback registration in Firefox, a mirrored hook test) address them;
   no GitHub run has confirmed it yet. The scheduled Dependency advisories run failed
   on JavaScript advisories and image drift, addressed by `8e910fc0f`, which records
   policy exceptions for tar, minimatch and glob advisories whose fixes no dependent
   accepts. Its Docker Hub login has failed with "incorrect username or password" on
   every run since the secret was set on 2026-11-27: the owner needs to check
   `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN`. `bluray_fixture_check.py` in
   `packages/baander-disc-runtime/tests` is Python outside the scanned roots.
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
   Manager call libbluray's start-up needs from Java 24 on. The
   [disc security review](#disc-security-review-december-2026) checked that
   report and corrects its counts and its date.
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
[Fixture check](scripts/test-bluray-title-input.php)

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

## Post-quantum secret safety checkpoint (2026-12-03)

A quantum computer breaks public-key cryptography, not Argon2id or 256-bit
symmetric keys. Branch `feat/post-quantum-secret-safety`, 22 commits on master's
`be871cd09`, changes the sites Baander controls: access
tokens carry an HMAC-SHA-256 tag by default, production secrets must hold 256 bits
and the preset generates them, and the registry prefers hybrid key exchange and
encrypts backups only to post-quantum keys. Every other site has a verdict in the
cryptographic inventory. The commits were rebased onto `7a8fa3884` on the
afternoon of 2026-12-03, and the ids of the lead's earlier runs no longer exist,
so the checks below name the units their tree held.
[Plan](docs/plans/2026-12-02-1854-feat-post-quantum-secret-safety-plan.md) ·
[Cryptographic inventory](docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md) ·
[Secret floor](CONCEPTS.md#secret-floor) ·
[Access token signing mode](CONCEPTS.md#access-token-signing-mode)

| Unit | Commit | Change |
| --- | --- | --- |
| U1 | `2571eefa4` docs(architecture): add the cryptographic inventory | One page lists every site that hashes, encrypts, signs or exchanges keys, with a verdict; both threat models cite it. |
| | `c5a464170` test(auth): reset the per-address limiter a pushed authorization request charges | Fixes an order dependence in the Auth functional tests that also failed on `d97f1e6bb`. |
| U9 | `79d46cb9f` refactor(auth): give each algorithm list one owner and refuse what nothing verifies | The server metadata reads the DPoP and client-assertion lists from the verifiers; a passkey identifier without a verifier stops the container build; an inline JWK Set an administrator gives holds only EC, OKP or RSA keys. |
| U2 | `da5f0d0d4` feat(security): measure production secrets in bits and raise the password floor | `Baander\Core\Secrets` requires 64 hexadecimal digits or base64 of 32 bytes, and 32 characters for a database or Redis password; committed test values replaced. |
| U1 | `bcac970fd` docs(architecture): bring the inventory in step with the algorithm lists | Rows for DPoP, client authentication and passkeys follow U9; ML-DSA sizes measured. |
| U4 | `a72e1b86a` feat(auth): tag access tokens with HMAC-SHA-256 by default and validate them in Baander | HS256 by default, RS256 behind `OAUTH_ACCESS_TOKEN_SIGNING=rsa`; Baander's validator replaces League's; the key set is empty in HMAC mode. |
| U3 | `92f61dac2` feat(deployment): generate the preset's secrets for a new installation | The preset generates and keeps the five secrets a configuration leaves out; with a database volume and nothing kept it refuses a missing `APP_SECRET`, TOTP key or `DB_PASSWORD` by name. |
| U10 | `26b6042f1` feat(qualification): check the image's TLS groups and tell operators what the proxy must offer | Operator guide on `X25519MLKEM768` at the reverse proxy; the worker qualification checks the image's groups; the development gateway logs version and group. |
| U13 | `878ecae41` feat(registry): refuse an enrollment key below 256 bits | Same encodings as U2; one trailing line feed is not counted. |
| U7 | `c822562f1` feat(registry): set the key-exchange groups, with the hybrid group first | OpenSSL 3.5.9's default list with the hybrid group mandatory and first; no classical group dropped. |
| U8 | `cdeaea14f` feat(registry): encrypt backups only to post-quantum age recipients | Only `age1pq1` and `age1tagpq1` recipients; anything else fails the attempt before a snapshot is requested. |
| U12 | `e6e36d48c` build(registry): move the backup image to Debian 13 for its OpenSSL 3.5 | The backup and backup-gate images move to the pinned `debian:trixie-slim`, whose curl offers the hybrid group. |
| U5 | `c199ea328` feat(auth): generate, rotate and health-check the access token key of either mode | Key generation, the rotation bundle (manifest version 2) and the health checks follow the mode; every signing key signs and verifies once when built. |
| U6, U11 | `9100b8253` feat(deployment): follow the access token signing mode in the preset, tooling and tests | Preset, development bootstrap, CI image and fixtures follow the mode; existing instances move to HMAC at their next start; `CONCEPTS.md` entries. |
| | `db11eab96` test(worker): lengthen the heartbeat bootstrap test's passwords to the floor | Fixture passwords below the U2 floor. |
| | `8e54af713` refactor: simplify the secret floor, generator and registry runner after review | Behaviour unchanged. |
| | `00be50e06` feat(registry): refuse a database password below 256 bits | The enrollment key's rule, now in `relay/cpp/core.cpp`, also judges the database password; the 256-byte bound stays. |
| | `15ffc4720` fix(security): apply the code review of the secret floor, the preset and the registry | First review's fixes: example passwords, a handshake check of PHP's curl in the image, retired secrets and the TOTP length at boot, kept files with a control character, missing tests. |
| U11 | `7473527be` docs(architecture): record the landed registry verdicts in the cryptographic inventory | Final registry verdicts. |
| | `f7b22d71c` refactor: simplify the token mode's bootstrap and its parity tests after review | Behaviour unchanged. |
| | `542d85408` fix(auth): refuse the committed access token secret in production | Second review's fix: the prod environment refuses an HMAC secret `Secrets::committed()` lists. |

Owner decisions. The plan's Key Decisions were the owner's on 2026-12-02: HMAC
tokens by default with RSA behind a setting and no ML-DSA, hybrid key exchange
preferred with nothing refused, post-quantum age keys required, the 256-bit floor
with generated secrets, and the 256-bit enrollment key. Around midnight of
2026-12-02/03 the owner answered "Apply the 256-bit rule (Recommended)" for the
registry database password, "Length only, as built (Recommended)" for service
passwords, which replaces the URL-safe alphabet of the plan's KTD7, and "Switch
existing instances too (Recommended)" for existing instances, the persistent one
included. On 2026-12-03 the owner wrote "when done, merge to master and push both
remotes" and, at about 12:30, "merge in when finished, i will not be here to
babysit you, so be autonomous".

The lead decided, without asking, four changes that narrow what is accepted: the
key-type refusal covers only inline sets an administrator gives, while a set fetched
from `jwks_uri` may still carry an unknown type, which is passed over (the plan said
refused at registration); the preset refuses to fall back to a kept secret when a
supplied value is removed and the last saved configuration ran on another value
(the first review called it unrequested); and, from that review, the boot check
refuses the four retired test secrets and the TOTP key must decode to exactly 32
bytes, as its cipher already required. The lead also kept the API and voter images
on Debian 12 and dropped the branch's own fix of the Swoole master PID race at the
rebase, because master's `8dee11a61` fixes the same race.

The lead ran these checks:

- `make ci` on the branch at the commit now `15ffc4720` (`9a6b7ce6f` on master's
  `7a8fa3884`, before the final rebase), in the CI image `baander-ci-pq-u6`, passed: composer
  validate and normalize, PHPStan in both configurations without errors, Deptrac
  and the tooling architecture check with 0 violations, imports 0 of 5745, tooling
  format 0 of 575, and the backend coordinator's four lanes OK (1046, 11388, 2509
  and 2600 tests). On the same tree the web runtime drill passed and the web
  shutdown drill passed with all 29 PASS lines.
- After `15ffc4720`, targeted runs only: on `7473527be` every local link resolved
  and the website build made 311 pages; on `f7b22d71c` `DevelopmentBootstrapTest`
  OK (22 tests, 152 assertions), `DevelopmentRuntimeTest` OK (21 tests, 209
  assertions) and `tests/Unit/Auth/Infrastructure/Security/OAuth` OK (352 tests,
  1487 assertions); on `542d85408` `OAuthProductionConfigurationTest` OK (4 tests,
  49 assertions) and `AccessTokenSigningTest` OK (12 tests, 234 assertions).
- Before the rebase, in the CI image. The tree with U5: the Auth, command, health,
  interface, listener and drain unit tests OK (2460 tests, 13167 assertions);
  `tests/Functional/Auth` OK (158 tests, 1602 assertions) and OK (94 tests, 1035
  assertions) in HMAC mode and the same counts with
  `BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`; the rotation, firewall, production
  configuration, grant path and `TwoCommandOriginTest` integration tests OK (53
  tests, 464 assertions) and OK (54 tests, 923 assertions); PHPStan without errors,
  imports 0 of 5729, Deptrac 0 violations. The tree with U4: `tests/Unit/Auth` OK
  (1721 tests, 6624 assertions) and `tests/Functional/Auth` OK (154 tests, 1507
  assertions) and OK (94 tests, 1035 assertions). The tree with U9:
  `tests/Unit/Auth` OK (1653 tests, 6354 assertions).
- Before the rebase, host PHP: for U2 `packages/baander-core/tests` OK (48 tests,
  73 assertions), `tests/Unit/Shared/Infrastructure/Security` OK (71 tests, 263
  assertions) and `packages/baander-deployment/tests` OK (117 tests, 1072
  assertions); for the first review's fixes the same suites OK (51 tests, 76
  assertions; 74 tests, 272 assertions; 158 tests, 1325 assertions),
  `WorkerDrillTest` OK (17 tests, 92 assertions) and "PASS: backup CLI boundary
  contract (134 checks)".
- Registry, before the rebase, in the relay's images, on `d97f1e6bb` with U7, U8,
  U12 and U13: the release qualification printed "100% tests passed, 0 tests
  failed out of 41" and "Registry release qualification passed." on its second
  run, after a first run whose load smoke failed with "lookup failed for
  load-053: HTTP 503"; the static, backup and container gates passed. The backup
  driver, on `d97f1e6bb` with U8 and U12, printed "backup: verified 116 packages and 254 components" and "PASS: curl
  completed an X25519MLKEM768-only handshake with its default groups and failed it
  when restricted to X25519". With the database password change added, the release
  qualification printed the same ctest line twice and both load smokes failed at a
  host load of about 7.5; static, backup and container gates passed.
- On `d97f1e6bb` the two Auth limiter tests in reverse order failed (29 tests, 1
  failure, 'Limiter "oauth_par_ip" was already in use'); with `c5a464170` OK (29
  tests, 259 assertions).

The two `ce-code-review` runs both ended "Ready with fixes". The first covered the
units outside the token checkpoint; its fixes are `15ffc4720`. The second covered
U4 to U6, reported no P0 to P2 finding and no way past the validator (`alg: none`,
RS256 at an HMAC server and HS256 under the public key text at an RSA server
refused); its fix is `542d85408`.

Workers reported, not rerun by the lead: the failing runs before each change and
the mutants named in the commit messages; 33 parity tests passing on League's
validator before it was replaced; the web server refusing a missing and a
32-hexadecimal-digit secret file; `tests/Functional/Auth` and the 23
production-kernel integration test files passing in both modes; a disposable
preset deployment that issued HS256 with an empty key set, kept its secret on a
second start, issued RS256 with a key id in RSA mode, and added a secret to a
volume holding only the pair; an earlier disposable deployment, before the
fallback refusal, that reached running in 197 s with no secret configured; a
drilled rotation of the preset's database password; age 1.3.2 encrypting to
`age1tagpq1` with no plugin; nginx 1.30.8 logging `TLSv1.3` and
`X25519MLKEM768`; the negotiated groups from the pinned OpenSSL tool; the
sanitize qualification passing; and the new handshake check run against a worker
image and against the same image with its OpenSSL defaults limited to classical
groups.

The registry release qualification on the final registry sources (lead, 2026-12-03,
host load about 6) printed "100% tests passed, 0 tests failed out of 41" and "Registry
release qualification passed.", load smoke included.

The preview built from this branch (lead, 2026-12-03) published an empty key set
(`{"keys":[]}`), so it ran in HMAC mode. A browser signed in to it: the first login
request got the nonce challenge (400) and the second returned 200, and every
authenticated API call after it returned 200. The development gateway logged each of
these requests with `"tls":"TLSv1.3","group":"X25519MLKEM768"`.

Not run or not verified:

- `make ci` and the web drills on `7473527be`, `f7b22d71c` and `542d85408`, and on
  the branch after its final rebase onto master's `be871cd09`, whose new commits touch
  no file of this branch other than `ROADMAP.md`.
- `scripts/test-worker-production-container.sh` to its end on a current worker
  image, and the web image's production qualification.
- The container lanes the secret floor listed beyond `make ci` and the two web
  drills, and the latency of token checks in both modes, which the lead plans next.
- By the lead: the registry's sanitize, thread and fuzz modes and `--nodes 5`. By
  anyone: a deployment with the fallback refusal, decryption by a hardware-held age
  key, a real storage provider, and the registry's own client against a real voter
  in a test.
- GitHub CI has not run this work.
- The worker who wrote this record checked that the branch changes no file under
  `ui/rn`, `ui/shared/dpop` or `ui/shared/crypto`.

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
5. **The API and voter images stay on Debian 12** while the backup image moved to
   Debian 13, because the plan named only the backup image. Their TLS does not
   depend on Debian's OpenSSL: the registry links its own OpenSSL 3.5.9 and
   rqlited is a Go binary.
6. **The voter image's rqlited was probed once, by a worker, with no test.** The
   cluster contract asserts the group against the release binary only, because the
   container gate's network has no OpenSSL 3.5 tool.
7. **Drills this host cannot run.** The worker-operator drill needs PHP's posix
   extension, which the host lacks; a worker reports the same for the two-command
   drill.
8. **The development database drill fails** with "target migration was not applied
   in the isolated rehearsal", the same way on the commit before U6 (worker
   report).
9. **RSA mode runs in no CI job.** The Auth suites run in it only by hand, with
   `BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`.
10. **The second review's residual risks:** the mode literals `hmac` and `rsa`
    appear in about ten places beside the enum; six components each know a mode's
    key files; RSA and HMAC key generation is duplicated between
    `GenerateKeysCommand` and the rotation bundle; the validator is typed on the
    abstract class; and whoever holds the signing key can name any user with any
    live token id, as before this work.
11. **Worker retirement was once not confirmed under load.** The first database
    password drill stopped with "Worker recover was not confirmed" at a host load
    of about 34 (worker report); `scripts/test-worker-retirement-container.sh`
    needs a run on a quiet host.
12. **The owner has not reviewed the four narrowing decisions** above; the lead
    took them under the instruction to work autonomously.
13. **The plan's deferred follow-ups**, each confirmed in the code: the pushed
    authorization request identifier is stored unhashed; Web Push still accepts
    the legacy `aesgcm` encoding when a client names it (the plan's wording that
    subscriptions without an encoding get it is wrong: `contentEncoding` is
    required); `RedisClientFactory` parses only `redis://` while worker validation
    accepts `rediss://`; CI signs and attests no image; the registry's rclone is
    built with `tlssha1=1`; ML-DSA certificates for the registry wait on an
    end-to-end test with rqlite; and `compose.test.yaml` defaults to the floating
    `redis/redis-stack-server:edge`.

## Log agent cycle cost, measured 2026-12-05

The owner asked to cut the CPU and I/O of `bin/log-agent.php`, whose
collector loop woke four times a second. Profiling with a scratch harness
(fake Docker daemon on a unix socket, three file roots with two boots
each, 8 containers with 6 admitted, 100k seeded index rows) attributed
the cost: the collector's per-tick `LogIndex::sources()` read ran a
`SELECT DISTINCT channel` scan over every retained log row, measured
9.5 ms per call at 100k rows and growing linearly with retention, and its
channel and coverage results were discarded; the Docker path re-verified
the daemon identity and re-inspected every container each cycle (17
requests per tick); and every `source()` call re-stamped `lastAttemptAt`,
rewriting every source row every cycle.

Master `293bffca7` changes the cycle: `tick()` reads source rows through
a new `LogIndex::sourceItems()` (0.16 ms at the same 100k rows) that
skips the channel scan and coverage rollup, `AgentProtocol`'s `/entries`
validation and `querySnapshot` use it too, the daemon identity is
re-verified once a minute (a failed check is never cached), container
inspects are cached until a lifecycle event for the id, a 300 s TTL or a
final collection retires them, source rows are rewritten only when
something other than the liveness timestamps moves (those refresh at most
every 30 s), unchanged archives keep their member list by
inode/size/mtime/ctime signature, and the loop sleeps one second per
cycle, sliced into 100 ms waits that a pending retirement checkpoint
interrupts (`CheckpointExchange::pending`) so the bounded final-collection
deadline is not spent sleeping. A steady cycle now issues only the
container list, the event window and one log read per container, and
writes no index rows. The owner chose the one-second interval.

Measured with the harness above, on this checkout before and after: tick
median 15.8 ms before and 3.2 ms after at 100k rows; the Docker-only
tick 2.8 ms before and 1.0 ms after; steady ticks wrote 0 index bytes
over 30 cycles after, where before every source row was rewritten each
cycle. The harness was not kept; these numbers are the copy. A new
integration test (`testSteadyCyclesSkipRedundantDaemonReadsAndIndexWrites`)
pins the steady cycle: no identity re-verification, no re-inspect, no
index writes across three cycles, and a container start event retiring
the cached inspect so a new generation is observed.

Master `384f74cf6` closes the one rewrite the first pass left: the docker
collector source carries the events resume cursor in its payload, and
the cursor advances every cycle, so that row was still rewritten once per
second (observed on the updated persistent instance, two reads seconds
apart showing its `lastAttemptAt` advance). The cursor now refreshes on
the 30 s cadence; a restarted agent resumes the events window from a
cursor up to 30 s stale and re-scans it idempotently, and the integration
test asserts no index writes even across a second boundary.

Live numbers, this host, 2026-12-05: the persistent instance auto-updated
to `1506a5836`, so its agent runs the new code (1.18 % CPU on a mostly
idle instance; the row-rewrite observation above led to `384f74cf6`).
Read-only diagnostics on its index: 95,573 retained rows, 185 sources,
84,887 rows with a non-NULL channel — so the old code's per-tick read cost
8.6 ms there (7.6 ms full `DISTINCT channel` scan, measured in the
container, plus 1.0 ms payload read), about 3.5 % of a core spent four
times a second on a result the collector discarded. Two preview
instances from other worktrees still ran the old code at 17.62 % and
67.20 % CPU with 362 GB and 514 GB of block writes over roughly two
hours; most of that volume is real log ingestion, not the per-tick waste
this change removes. They pick up the fix when their worktrees update.

Checks run in this session, on the committed trees:
`vendor/bin/phpunit tests/Integration/LogAgentTest.php`, 17 tests, 16
pass, 1 error that is the nginx-binary proxy test, which errors the same
way on unmodified master because this host has no nginx;
`vendor/bin/phpunit` over `tests/Unit/Shared/Infrastructure/LogViewer`
and `tests/Unit/Shared/Application/LogViewer`, 64 tests, 273 assertions,
OK (one earlier run of the same suite failed once at
`CoroutineSqlExecutorTest`'s subprocess probe and passed on rerun); the
containerized `make phpstan` gate on `293bffca7`'s changed paths, no
errors (the Docker daemon is reachable through its default context,
`unix:///var/run/docker.sock`; the active `rancher-desktop` context's
socket is stale); `LogAgentTest` in the CI image, 17 tests, 189
assertions, OK, including the nginx proxy test — once for `293bffca7`
(image built from it with `--target ci`, checkout embedded) and once for
`384f74cf6` (this tree archived into the same image); local
`php ./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` on the
changed paths, no errors; `composer check:imports`, 0 fixable files. Not
verified: the full `make ci` pipeline. Collection against a real Docker
daemon has now run: the persistent instance's agent, updated
automatically, plus the fake socket daemons of the harness and tests.

### SSD write rework checkpoint (2026-12-05, evening)

The owner set the SSD policy — be much friendlier to SSDs, which wear on
writes; deployments with 8 GB or more reserve 500 MB of in-memory
logging, smaller ones leave it off — and, watching the fixed agent still
flush at ~12 MB/s per ingestion window, asked to improve the compression
or reduce the size written. The
[plan](docs/plans/2026-12-05-1550-fix-log-agent-idle-cost-plan.md) breaks
the rework into units; all six are landed on master and pushed to both
remotes.

- **U0, `5fff23aa8` — bounded compaction.** The byte-cap treadmill
  ground at cap: measured 59 MB/s locally and 95 MB/s live, never
  converging. `pruneToSize` now removes proportional bounded passes
  (at most 256 rows, sized from the overshoot), frees pages before
  deleting retained records, truncates the WAL through fast-failing
  checkpoints, merges full-text segments smallest-first with sign
  logic, and the retention sweep compacts once a minute. The seeded
  300 MB index at a 256 MB cap converged: 0.1–0.4 MB and 2–6 ms per
  cycle where it never converged before.
- **U1/U2, `325ca3237` — heartbeat and trims.** One heartbeat row per
  30 s instead of rewriting every source row each cycle; the spool poll
  250 ms; the prune sweep gated to 60 s; origins checked with
  `is_readable`.
- **U3, `c0c9ead28` — listing-gated discovery.** Directory walks
  remember listings and re-walk only when a listing changes; the
  file-side cycle measured 8.9 ms to 7.6 ms at 102 files, the remainder
  being per-file tail reading, which is the product's latency guarantee.
- **U6, `0a342f5de` — row-only records.** The `payload` column
  duplicated the whole record JSON — measured 1363 bytes average against
  868 for every real column combined, 61 percent of stored record text.
  Records are now the columns themselves, reconstructed at read; the
  same seeded 303 MB holds 105,001 records where the payload schema
  held 55,001 — 1.9x. A stale-schema index rebuilds fresh from the
  sources.
- **U5, `fa1013587` — RAM-first retention, the owner's direction.** A
  `:memory:` tier inside `LogIndex` receives every record; the disk
  store sees a record only through the retention sweep's spill — one
  bounded transaction per sweep moving the oldest records with their
  mirrored checkpoints. Sizing follows `/proc/meminfo` (visible in
  containers, this host reports 65.7 GB): 8 GB or more reserves
  500 MB, less turns the tier off, `memoryRetentionBytes` pins it. The
  merged query walk carries one position in `(timestamp, id)`
  coordinates, which a record keeps when it spills: a harness walk
  over 20,000 records across 10 spills delivered every record exactly
  once (40 pages, no duplicates, no losses) — after a probe caught the
  first exhaustion rule losing 348 records to a truncated tail. The
  owner chose the one-process shape the merged query forced: the
  collector runs as a coroutine-scheduled timer in the HTTP worker
  (`5929a5a0f` names the fork boundary the runtime box crosses), so
  the read protocol answers from the shared index and collection reads
  yield to requests. This host's `/proc/self/io` does not attribute
  buffered writes to a process (a 10 MB fwrite control registered
  zero), so the harness evidence is file sizes: the disk index stays
  at its 0.2 MB schema floor while thousands of records sit in the
  tier; a sweep over budget lands one ~35 MB batch per ~2000 records.
- **U4, `7cc9db781` — streamed Docker collection.** Each admitted
  container holds one followed `/logs` stream whose silent window costs
  one short-timed read; the event window is one followed stream; the
  container list runs once a minute. The steady-cycle test pins three
  cycles at one request per endpoint, with records arriving through
  held streams without new requests. Streaming exposed a gap the
  bounded window hid — `DockerRecords` held each stream's newest line
  for a possible exception continuation and only an EOF flushed it, so
  a follower's last record would have waited forever; each drain window
  now settles that line, exactly as the bounded EOF once did.

Live operations at the owner's request: the two preview instances' log
agents were stopped mid-grind (measured 70 and 112 MB/s of writes
against their capped indexes); the persistent instance auto-updated to
the fixed code and idled near 2 MB/s of genuine ingestion, and has
since picked up every unit through its updater. Live on the evening's
code: its index file is 245 KB against the 586 MB the old code had
grown it to, with the agent holding about 278 MB in RAM for the tier —
records reach the SSD only through a sweep's spill.

Checks across these units, on the committed trees:
`tests/Unit/Shared/Infrastructure/LogViewer/LogIndexTest.php`, 19 tests,
101 assertions, OK; the LogViewer unit directories, 72 tests, 305
assertions, OK; `tests/Integration/LogAgentTest.php`, 18 tests, 152
assertions, 1 error — the nginx-binary proxy test, environmental on
this host and present before the rework; the containerized PHPStan and
`composer check:imports` gates on every changed path, no errors. The
CI-image run closes it: an image built from `7cc9db781` with
`php scripts/build-application.php --target ci --tag baander-ci:logagent-u4`
(embedded checkout), then
`BAANDER_TEST_IMAGE=baander-ci:logagent-u4 bash scripts/test-backend-container.sh tests/Integration/LogAgentTest.php`,
ran the full suite in the container and passed — OK, 18 tests, 198
assertions, including the nginx-binary proxy test. Not verified: the
full `make ci` pipeline, and no real dockerd has been driven by the
streamed collector beyond the persistent instance's own daemon.

### Worker idle cost checkpoint (2026-12-05, night)

The owner reported `app:worker` taking a few percent of CPU and I/O now
and then, guessed the scheduler, and asked to offload it from the disk
and trim its cycles. The measured idle profile, on the live persistent
pair and the preview instance's seven-hour pair: each supervisor burned
about 2.6 percent of a core waking every 10 ms, rewriting the peer
heartbeat file on every tick into a disk-backed Docker volume — about
20 KB/s of sustained SSD writes, 1.7 GB per day per pair; the native
execution manager spun at one kilohertz for 1.2 percent; the media
worker asked PostgreSQL about eighty times per second (the preview
project's pooler idled at 6.14 percent CPU, its postgres at 2.24). The
scheduler child, the owner's first guess, measured 0.2 percent with
read-only claims at idle and stays. The
[plan](docs/plans/2026-12-05-2100-fix-worker-idle-cost-plan.md) carried
five units; all five are landed on master and pushed to both remotes.

- **U0, `12a4eaa4d` — heartbeat change-or-cadence.** The heartbeat
  writes when epoch, readiness or draining changes, or on a one-second
  cadence — one sixth of the six-second staleness bound, so a peer-loss
  verdict still needs a supervisor stall beyond five seconds. The
  observer-stall probe test moved its cadence write past the interval,
  and a new test pins the gate both ways.
- **U1, `d201917ef` — native daemon blocks at idle.** The select wait
  covers the listen socket, peer reads and peer writes, bounded by the
  nearest peer deadline; the millisecond cadence remains only while
  commands run, whose output streaming is the product path.
- **U2, `bcbc2265b` — media worker asks on cadence.** The three pending
  queries share a 250 ms gate that a freed slot resets to immediate
  (child exit or menu park, observed as a drop in live slot occupancy);
  the authority check runs at one second. The serial-generations test
  caught the first any-free-slot flip design at 40 of 65 launches before
  the occupancy drop fixed it.
- **U3, `6c95a35f7` — supervisor tick at 50 ms.** The peer-read cache
  the plan first carried was cancelled: it would have swallowed the
  byte-level race the observer-stall probe pins, and after U0 the read
  is four page-cache syscalls per tick. The plan records the
  cancellation and the tick trim carries the unit.
- **U4, `060c9d665` — the IPC store on tmpfs, the owner's decision.**
  The deployment lifecycle creates the shared per-boot volume with the
  local driver's tmpfs options (16 MB cap); the volume keeps its name,
  sharing and ledger cleanup, and the `ipc-initialize` container still
  sets owner and mode. Media and log volumes stay disk-backed. The
  daemon accepts the options (proven by a manual create), and the store
  went live the same night: the persistent instance's next boot created
  the store on exactly these options and its release operator admitted
  it, the heartbeat file's one-second writes landing on the tmpfs
  mount.

Live on the fully updated pair, measured per ten seconds of `/proc`
tick deltas: the supervisors at 2 and 1 ticks where the old code burned
28 and 25 (about 0.2 percent each), the native daemon at 1 tick where it
burned 12, the media worker at 2 ticks where it burned 7 — the 250 ms
cadence it was designed for — and the heartbeat file's mtime advancing
once per second instead of every ten milliseconds. The pair's
steady-state block writes measured over a settled minute: about 0.17
KB/s on the execution unit and zero on the control unit, where the old
code ground at about 20 KB/s; the pair's first minutes still write
megabytes of Symfony kernel cache warmup, which belongs to boot, not
idle. The preview instance's worker pair was stopped at the owner's
request during the work and returns on this code when its worktree
updates.

The tmpfs store's first live activation went through three defects in
the amendments around it, each named by the failed boot's operator log
and fixed the same night. The first containment amendment had demanded
the tmpfs options for every verification, retirement included, so
every boot created before the switch — the preview pairs — could never
retire; `8649eb938` splits the paths: admission demands exactly the
tmpfs-backed store, retirement accepts the legacy plain store too. The
release the failed refresh had retained could not confirm any boot at
all: its pinned operator predates the role split and rejects driver
options on every volume, while its own lifecycle creates the
tmpfs-backed store, and an operator pinned by image ID cannot be
re-tagged into correctness, so only a fresh release could leave it.
That fresh release, built from `8649eb938`, then failed the same
admission: the check compared the decoded driver options with strict
identity, but the daemon serializes them through `{{json .Options}}` as
a Go map with sorted keys, so the operator rejected its own lifecycle's
correctly created store; `f669012f8` compares both sides in canonical
sorted-key form, and the suite's fixtures now carry the daemon's
serialization order — they had mirrored the constant's creation order,
which is why the tests passed while the live volume was refused. The
interrupted boots were reconciled by hand into the state the tooling's
own completion writes — orphaned creation claims cancelled, boots
retired, their containers and volumes removed — after which the update
confirmed a new boot (boot `39f8a2af`, 2026-12-05 22:16 CET): the pair
Up on the tmpfs-backed store, its heartbeat mtime advancing once per
second, supervisors at 2 and 3 ticks per ten seconds in the boot's
first minutes against the 2 and 1 settled above.

Checks on the committed trees: WorkerPeerHandshakeTest,
WorkerSupervisorRunnerTest and LeaseAuthorityTest together OK, 71 tests,
288 assertions; the Transcode Worker unit directory OK, 46 tests, 220
assertions; the whole baander-deployment package suite OK, 174 tests,
1365 assertions; the tooling fixer and both PHPStan configurations clean
on the changed paths. The CI image built from `060c9d665`
(`baander-ci:worker-idle`) ran the two suites the host CLI cannot:
NativeExecutionDaemonTest OK, 27 tests, 698 assertions — the
select-blocked daemon's full submit, signal, timeout, overflow and
fencing lifecycle — and MessengerAdmissionLifecycleTest OK, 5 tests,
180 assertions. The containment amendments' own checks:
DockerWorkerContainmentTest OK, 90 tests, 201 assertions on the trees
of `8649eb938` and `f669012f8`, PHPStan clean on the changed paths,
and the daemon's serialized options for the failed boot's live volume
compare admitted under the canonical form. Not verified: the full
`make ci` pipeline.

## Preset ladder measurements, 2026-12-05

The [preset ladder plan](docs/plans/2026-12-05-2145-preset-ladder-and-requirements-plan.md)
carries six units toward example presets at every doubling step from 1
to 64 GB and fresh, dated requirements numbers. This entry records the
campaign's progress; U1 through U4 have landed and U5 and U6 are open. The owner set this host's test ceiling at 48 GB of its
62.7 GiB and chose to defer the top-end claim: the 64 GB step's
qualification — its household memory leg and the control-pool drill
above the default slots — waits for a larger host, and the campaign
qualifies the 1, 4 and 16 GB anchors on this host and the 1 GiB x86
VM.

### U2 - the seven-step example ladder

Eight new example presets join the six: the 1 and 2 GB pairs, the
32 GB pair and the 64 GB pair, with per-size Redis memory — 32 MiB at
the two smallest sizes as the owner chose, 256 at 32 GB and 384 at
64 GB. The owner set the two gaps the plan text left open: the
2 GB `transcode` example is audio-only like the 1 GB (zero video
slots — a video encode's ~650 MiB peak does not fit 2 GiB beside the
services), and its Redis memory is 32 MiB. The 4, 8 and 16 GB files
keep their values untouched, and the 64 GB `transcode` slots (16
video, 24 audio) sit well inside the pooler-derived maximums, which
leave 275 pooled client connections for media jobs at that size. The
starting-point table in `deployment-profiles.md` lists all seven steps
with the qualification wording updated to match: the 1 GB `remux`
floor claim pending on x86 first, the 1 and 2 GB `transcode` points
audio-only, the 64 GB point guidance until a larger host exists. The
site's comparison table carries fourteen columns from the same size
constants, and the page's pin test moved its negative case to a 3 GB
file that is not a ladder step. Checks: PresetDeploymentTest OK, 96
tests, 936 assertions — every example renders its capability, profile
and pooler sizes; WorkerLifecycleTest OK, 21 tests, 140 assertions;
ReferencePagesTest OK, 14 tests, 35 assertions; PHPStan on the changed
paths reports no errors; the import gate is clean. The docs prose
audits' deltas trace to the new table rows and qualification
paragraph.

### The preset generator (the owner's direction, 2026-12-05)

The owner asked for a generator that takes arguments, and chose its
shape: a `generate` subcommand on `scripts/deploy-preset.php`, a
sizing model of the seven steps plus interpolation for any
whole-gigabyte size between them, and the fourteen shipped examples
pinned as its output. `Generator` in the deployment package holds the
ladder as the one source of truth — every example file is its
byte-for-byte output at its step, a test pins all fourteen, and any
other size takes each setting's linear interpolation between the
bracketing steps, rounded half away from zero, then passes the same
validation a hand-written preset does. The command takes `--size`,
`--capability`, `--name`, `--origin`, `--address`, `--port` and
`--output` (an absolute path, written through the atomic file
writer, which refuses a directory owned by another user); without
`--output` it prints. Checks: PresetGeneratorTest OK, 7 tests, 42
assertions — the fourteen-file pin, the 12 and 3 GB interpolation
rows, a between-steps preset's pooler bounds, the command writing a
step preset identical to its shipped example, and its two refusals;
the preset, deployment and website suites together OK, 117 tests,
1013 assertions; PHPStan clean under both configurations on the
changed paths; the import gate and the tooling fixer clean; the
README and starting-point docs moved to the generate flow with
audited prose.

### U3 - the PHP heap becomes a size-derived knob

The profile gains `phpHeapMiB`, bounded 128 to 512 MiB, and an unset
profile keeps the 256 MiB default — a profile serialized before the
field joined still parses and does not move. The preset renderer
derives the heap from the size's shared buffers: 128 MiB at or below
64 MiB (the 1 and 2 GB steps), 512 MiB at 512 MiB and above (the 32
and 64 GB steps), the default between; the in-image profile program
receives it, and the runtime block, web's memory limit and every
worker-side PHP role's `--memory-limit` follow the one profile field.
The dev stack's default settings pin it at 256 so development
instances do not move. The docs state the derivation and bounds beside
the PostgreSQL settings. Checks: DeploymentProfileTest OK, 52 tests,
122 assertions — the default, both bound rejections, the pre-field
form parsing, and the process-memory sum; the deployment package's
four suites OK, 138 tests, 1224 assertions, the shipped-example render
asserting each step's derived heap and the profileSettings pin gaining
the field; DevelopmentWorkersTest OK, 66 tests, 226 assertions after
its fixture profile gained the field — the canned image profile
predating it was the run's only failure; the worker runtime and
supervisor suites OK, 47 tests, 206 assertions; the unit manifest
suites OK, 145 tests, 204 assertions; PHPStan clean under both
configurations; the import gate and tooling fixer clean. The
functional console suite cannot boot this host's kernel — an untouched
functional test fails the same way — so it runs in the CI image.

### U1 - the requirements page's idle-footprint section

A new section between Memory and CPU states the deployment's idle cost
with its host, image and date: on the reference host (16 cores,
62.7 GiB), release built from `78557d4c1`, 5 December 2026, the
worker pair's nine processes idle under one percent of a single core —
each supervisor about two 10-millisecond ticks per ten seconds, the
native daemon select-blocked at none, the media manager at its 250 ms
database cadence — with the heartbeat writing once per second to the
16 MB tmpfs-backed IPC store, control-unit disk writes zero over a
quiet minute and the execution unit at about 0.17 KB/s, its disk-backed
log volume's share. The log agent's paragraph states the 500 MB
in-memory reservation rule with this host's measured 257 MB held and
0.4 MB index floor, and cites the same day's 1.2 percent idle CPU from
the log agent entry; the Memory estimate now carries the 500 MB line
for 8 GiB+ hosts. The security paragraph cites the 2026-12-03 entry's
4.3 ms median request with its 2.6 ms of security work.

One plan number did not survive verification: the plan's U1 carried
"the log agent's idle writes at about 0.17 KB/s with the tier off" —
that figure is the worker pair's execution-unit log-volume rate,
re-measured the same night at exactly 0.17 KB/s; the section
attributes it to the worker pair and states the tier-off mechanism
instead of the number. The log agent's tier-off idle write rate
remains unmeasured; measuring it needs a tier-off host, which this
host is not. The measurements ran after the instance's automatic
updater had confirmed a fresh boot on the amended containment code,
so they describe the tmpfs-era pair. Checks: no test pins the
requirements page (verified by search); the page's prose audit
against its HEAD baseline reports four deltas, each traced to the new
section — its heading and structure, one mechanism word, and the new
dated numbers.

### U4 - December encoder costs on the own FFmpeg 8.1 image

The requirements page's two cost tables, their supporting notes and the
Memory estimate, and the developer page's recorded runs, now state the
7 December 2026 measurements: the same reference host (Ryzen 7 5800X3D,
16 threads, other heavy work paused), the project's own FFmpeg 8.1 worker
image, no unit or container limits. Three drills ran strictly in
sequence with fresh evidence directories and produced full receipts.

Software, per job: `libx264` costs 1.43 CPU-s per output second alone
(1.81×, 512 MiB peak) and 2.28–2.35 with eight at once (0.79–0.83×);
`libx265` in its production shape, six pool threads with two frame
threads, costs 3.13 alone (1.70×, 635 MiB — the six-thread peak the
November table had to extrapolate) and 4.64–4.77 with eight (0.38–0.40×),
and three concurrent HEVC encodes already run at 0.94–0.97×. Eight
encodes of either codec average about fifteen of the host's sixteen
logical CPUs. The copy's 2.0× speed is the commanded input pace
(`-readrate 2.0`), not a CPU bound; the PHP job child peaked at 118 MiB
for video and 83 MiB for audio, moving the Memory estimate to about
7.5 GiB at the default 8 + 12. The developer page keeps the November
film-content sweep as a dated origin note for the six-pool-thread
setting.

Hardware, RX 9070 XT through VAAPI, concurrency steps 1 to 24: the video
engine read fully busy at every step and bounds the aggregate at
9.5–9.9× real time for H.264 and 14–16× for HEVC; device VRAM grows
just over 1 GiB per stream and levels near 12.8 GiB above twelve. H.264
stays real time through 8 streams (1.18×) and misses at 10 (0.94×), as
in November. HEVC's boundary moved: 14 now runs at 1.15× and sixteen at
exactly 1.00×, so the drill's largest real-time concurrency is 16, and
the hardware video default of 12 keeps a 20 percent margin.

The campaign needed one fixture fix, committed as `a698d3bf0`: the
qualification drill created its own pair's IPC volume plain, which the
tmpfs-era containment refuses, so the drill's provisioning now creates
the store with the same tmpfs driver options the deployment lifecycle
uses. Checks: both software drills and the hardware drill completed with
exit 0 and full receipts — per-phase, per-process CPU, speed, RSS,
threads and service cgroups for the software pair, eighteen step records
for the hardware sweep; the whole baander-dev-qualification suite OK,
583 tests, 9197 assertions, on the drill-fix tree before the campaign;
the docs prose audits against HEAD baselines report every delta traced
to a receipt value or a removed November record, and `git diff --check`
is clean. The drill-fix commit and this one stayed local through the
campaign so the instance's automatic rebuild could not contaminate the
measurements; both push with this entry.

### U5 - household memory at the 4 and 16 GB anchors, 8 December 2026

The household scenario ran at 4 and 16 GB in libvirt/KVM guests on the
reference host (Debian 12, kernel 6.1.0-58, 4 vCPUs host-passthrough, no
memory balloon, no swap, Docker Engine 29.10.1), one deployment per guest,
on application and worker images built from `e217e6edf`. Both legs ran
`remux`: the 4 GB starting point in a 4 GiB guest, and the 16 GB process
values (4 web workers, 10 database slots, an ordinary-consumer limit of 4,
8 copy slots) in a 16 GiB guest. Correction, 2026-12-10: like every
managed preset, the deployment wrote the default autoscaling profile
(minimum and maximum 1), so it ran one ordinary consumer; the limit of 4
only caps the count. The requirements page's pre-pooler table is
replaced by these figures, stated as measurements rather than a claim,
and its "Not yet established" list now names the 1 GB failure, the 4 GB
claim's remaining runs and the deferred 64 GB top end.

The first attempt at both sizes started cleanly and finished the
`original-overlap` maintenance in about 2,025 s, but its reports failed on
the harness's expectation of three metadata jobs: a normal metadata sync
queues one job per library plus the artist and person syncs, five for
three libraries. The harness fix (`2dec74c7d`) checks that count. The
rerun then needed two relaunches: a saved run state cannot be prepared
again, and a new run under the old deployment name is refused because the
earlier run's retained volumes stay owned by it, so the rerun used fresh
state directories and the deployment names `baander-u5-4gb-run3` and
`baander-u5-16gb-run3`.

The rerun's every step returned 0: `start` (46 minutes), `original-overlap`,
`fresh-copy-overlap` and `stop`. In both playback scenarios at both sizes
two players progressed for 1,800 s with 0 stalls, the scan and metadata
work completed at 2,027–2,035 s, no container was OOM-killed and swap did
not grow. Peaks in MiB, kernel `memory.peak` per container over the
deployment's run, 4 GB / 16 GB: web 1,310 / 1,449, PostgreSQL 470 / 601,
Redis 36 / 33, gateway 11 / 9, control unit 684 / 674, execution unit
775 / 647; the largest simultaneous sum without the harness's observer,
2,904 / 3,207. Host memory in use peaked at 2,638 of 3,915 and 3,151 of
15,993, leaving at least 1,277 and 12,842 available. Memory pressure
(`some`, avg10) peaked at 2.32 during the 4 GB cold start and 1.26–1.28
under playback; 1.39 and 0 at 16 GB.

Every run report still reads `failed`, with the same six evidence
failures in all three scenarios at both sizes; none is a workload
failure:

- **No `memory.swap.peak` on kernel 6.1.** The counter arrived in Linux
  6.5. Every one of the 2,046 samples per playback run lists it missing
  for each container, which fails the telemetry and cgroup-counter
  checks, and each operator and helper receipt carries
  `shutdown-measurement-invalid` because its bootstrap could not read it.
  Four of the six failures trace here.
- **Fixtures retained.** The legs ended with `stop`, not
  `stop --cleanup`, so `fixturesRemoved` is false by construction.
- **Worker units exit 1 on stop.** Both worker containers died with
  status 1 within 11 s of `stop`; at 16 GB the SIGTERM shows one second
  before the exit. The evidence expects 0 or 143. The log agent's first
  checkpoint exec in the same stop also failed with status 1, and its
  container died with 255 and restarted. The worker and log-agent logs
  are on the guests' retained log volumes; the guests were down when this
  was recorded and those logs are not yet read.

The 1 GB leg did not reach the workload. In the 1 GiB guest, `start`
failed when worker readiness was not confirmed; the cold-start samples
show 0 MiB available and memory pressure peaking at 98.99 (`some`) and
85.94 (`full`). The [one-gigabyte worker footprint plan](docs/plans/2026-12-08-1727-fix-one-gigabyte-worker-footprint-plan.md)
carries the work to fit it.

Open: passing evidence at 4 and 16 GB (a kernel with `memory.swap.peak`
in the guests, or a decision on the counter's absence; the worker exit
status on stop; a `--cleanup` stop), then the three repetitions and the
recovery, replacement and insufficient-memory runs the claims require.
Checks: `qualify-deployment.php report` on both run states and the 1 GB
state (exit 0, figures above); the prose audit of the requirements page
against its pre-edit copy reports two deltas, the observer's measured
128 MiB limit and a paragraph split; `git diff --check` is clean.

## PECL build scratch on tmpfs, 2026-12-12

At 19:24 CET two image builds on the host's default builder failed together: the
persistent instance's production build and a preview's dev-runtime build ran the
PECL step of `builder-php` at the same time. That step and the Xdebug step in `dev`
mounted `/tmp/pecl` as a BuildKit cache mount with the default id and the default
`shared` sharing mode, so every build on one builder used the same directory. Each
build deleted and re-extracted its source trees there and compiled inside them,
and each failed in `configure` or `make` on files the other had removed. The step
had been cached until a `docker builder prune --all` at 18:35 that afternoon. Any
change that invalidates its cache, such as a change to an earlier layer of
`builder-php`, exposes the race again whenever two sessions build at once. The
[plan](docs/plans/2026-12-12-2006-fix-pecl-build-scratch-tmpfs-plan.md) records the
decision; the owner chose tmpfs over `sharing=locked`, which would make concurrent
builds wait for each other.

### Per-build tmpfs (`50de4f5bd`)

Both steps now mount `/tmp/pecl` as tmpfs, private to the RUN, and no longer clear
what earlier builds left there. Nothing in the directory was reused between
builds. The comment lines above the APT, PHP core extension and liburing steps,
which described cache mounts those steps never had, are gone, and the header says
BuildKit is required for RUN mounts. The changed mounts change those steps' cache
keys, so the first build on each builder after this commit runs `builder-php` from
the PECL step on and `dev` from the Xdebug step on.

Checks run on the change, all on the daemon's default builder:

- A scratch Dockerfile whose step writes a holder file into `/tmp/pecl`, waits
  20 s and counts holders, built twice at once: with a cache mount one build
  counted 2 holders and failed; with tmpfs both counted 1 and exited 0, their
  steps overlapping for the same 20 s.
- Two concurrent `builder-php` builds of a copy of the Dockerfile with a per-build
  argument before the PECL step: both exited 0, their PECL steps ran side by side
  from 20:12:36 to 20:14:25 CET, and `/tmp/pecl` held 33 MB at the end of each.
- `php scripts/build-application.php --target dev`: the PECL step ran (94.0 s) and
  the Xdebug step ran (14.8 s); `php -m` in the image lists imagick, igbinary,
  redis, mailparse, inotify, excimer, yaml, uv and xdebug, and `/tmp/pecl` is
  absent. The `builder-php` image holds build evidence for all eight PECL
  extensions and no `/tmp/pecl`.
- The dependency tooling suite with `ApplicationBuildContractTest`: 131 tests, one
  failure. `BuildInputsTest` reports the unpinned `presetGateway` and `presetRedis`
  images, an open item since `90dbac6fb`, and lists the same two violations on the
  previous Dockerfile.
  `scripts/check-php-dependencies.php --local-only` exits 2 with the same findings
  and gaps as on the previous Dockerfile.
- A lite `ce-code-review` returned no findings; `git diff --check` is clean.

GitHub CI run 49063154645 on `d6b0bad53`, a later `master` that contains this
change, built the `ci`, `worker` and `production` targets ("Build CI image",
"Build production worker image" and "Build production image" succeeded), and its
`quality-gate`, backend shard and runtime drill jobs passed. The run failed in
`tooling-runner-image`: `ProcessRunnerTest` raised a `JsonException` in the
pcntl-free tooling image, outside this change. The job output does not show whether
the PECL and Xdebug steps ran or came from the BuildKit cache. Not verified: a
`dev-operator` build. Builds from trees without this commit still share the old
cache mount with each other until they move onto `master`.

Open:

- `scripts/check-php-dependencies.php --local-only` reports the gap
  "Dockerfile runtime-php: Runtime declaration must have exactly one supported
  match." `LocalEvidence` requires exactly one `FROM php:` line, and since
  `2ea76dc13` (2026-12-05) the Dockerfile has two, in `builder-libbluray` and
  `base`, both on the same pinned image. Whether identical repeated declarations
  should pass is a decision for the dependency tooling.
  Resolved by `210086be7` (2026-12-12): a `php-base` stage holds the one `FROM php:`
  line, and `check:php-dependencies:local` now records "Dockerfile runtime-php" as
  evidence, with no gap.

## Watch parties and jams, 2026-12-12

The [watch parties and jams plan](docs/plans/2026-12-12-1322-feat-party-experience-plan.md)
lands on `master` unit by unit. Its Definition of Done lists the evidence the feature
still owes. Each checkpoint below names its commit and the checks run on it, in the CI
image `baander-ci-party:local` built from `4ddcfe744`.

### Party model checkpoint (`c9a3ce6ee`)

The party model was replaced in place. A party has a kind (watch party or jam), a
positioned queue, one participation row per user and party, bars, join requests and the
fields of the server-held timeline. Migration `Version20261212140000` deletes existing
parties, and a partial unique index allows one live participation per user. Deleting a
host's account or a queued video sets the reference to null instead of deleting the
party. Host-job steering is gone: `PlaybackSynchronizer`, `PlaybackPositionChanged`
with its Transcode listener, and the transcode-job checks.

- Full backend suite: the ordinary lane passed 11658 tests, the native lane 1065 and
  stack-1 2620. Stack-2 failed two tests in `InitialSchemaMigrationTest` (the
  migration's `down()` was irreversible, and the migration and table counts were
  stale). After the fix, that test file and `PartyOwnershipPersistenceTest` passed 34
  and 28 tests. The full suite was not rerun after the fix.
- Red run: with the live index removed and the video and host keys set to cascade,
  `PartyOwnershipPersistenceTest` failed 6 of its 34 tests.
- PHPStan reported no errors on the 114 changed PHP files, `composer check:imports`
  found nothing to fix, Deptrac reported 0 violations and the OpenAPI check matched.
  In `ui/web`, the typecheck passed and the party-session readers' tests passed (336
  tests in 11 files).

Open until later units land: creating or joining a party while live in another answers
HTTP 500 until joining asks the user to leave first; socket frames still name the
position `wallClockPosition`; the party documentation describes the old model.

### Party settings and refusal codes checkpoint (U2)

Parties have six settings in the "Parties" group: the switch, the largest party size
(default 50), the number of parties that may run at once (default 10) and the transcode
slots per party (default 4) for super admins; "count party playback in history" for
each user; and "May host parties", which only super admins change. Creating a party
checks the switch, the hosting permission and, under an advisory lock, the running
count. Joining checks the switch and the size limit. Every refusal carries one stable
code in the HTTP error body (`details.reason`, status 409) and in the socket's `error`
frame.

- Unit and static-rule suites: 11694 and 1046 tests passed. The 12 changed or
  affected functional and integration files, including the creation race test, passed
  59 and 117 tests.
- PHPStan reported no errors on the changed PHP files; the import check, Deptrac
  and the OpenAPI check passed; the regenerated client was identical and the web
  typecheck passed.

Open: the guest rule waits for guest accounts, and the switch check for join requests
and queue additions waits for those commands. The capture coverage test was fixed in
`28949f9b0` after the party migration's `down()` repeated the baseline's party keys.

### Party timeline checkpoint (U3, `57cc601ad`)

Each party has one timeline on its row. Every command, report and read takes a turn: it
locks the row, settles what fell due at the database instant, applies the change and
saves only what changed. The host steers, or everyone while shared control is on; a
pause or seek from a member without control steps that member out. Items wait up to
10 s for following members to load. Countdowns run 10 s in a watch party and 3 s in a
jam. Wait for everyone holds for at most 30 s. A 60 s presence lease marks a member
away, and the host role passes to the earliest-joined member who may host. Request IDs
replay. The socket speaks `party.command`, `party.step`, `party.return`, `party.report`
and `party.time`; native apps get the same over HTTP. The party docs describe the new
protocol.

- Full backend suite before the last fix: the unit lanes passed 11714 and 1083 tests,
  and each database lane failed one test. Both failures showed that every party read
  wrote the row; the turn now saves the party only when it changed. After the fix the
  10 party functional and integration files passed 35 and 148 tests, and
  `tests/Unit/Party` passed 246 tests.
- PHPStan, the import check, Deptrac and the OpenAPI check passed; the regenerated
  client was identical; the web typecheck passed, and 297 web tests passed.
- Not run after the fix: the complete suite.

Deviation from the plan: for music the target position adds the reported output
latency instead of subtracting it, because a sample leaves the element that long
before it is heard (`1848d759b`, the web party clock and sync engine: 45 tests, the
typecheck and ESLint passed). It still needs a measurement in a browser.

Resolved by `43e0dd0a7`: the revisioned room broadcast and the reconciler that settles
deadlines without a request.

### Guest accounts checkpoint (U12, `b7692499e`)

A super admin creates a guest account (display name, expiry of a day, a week, a month or
never, optional libraries) and sends a one-time setup link, valid 24 h and stored as a
SHA-256 hash. The friend sets a passkey, or a password with an email address that stays
pending until verified; one transaction spends the token, writes the credential and
signs them in. Reissuing a link resets a guest's credentials. A job disables expired
guests every minute. Guests never host parties. Email and password are now nullable.
Admin routes and `app:user:guest:*` commands match.

- Full backend suite on top of the party timeline: the native lane passed 1083 tests
  and one database lane 2652. The other two lanes each failed one test outside this
  change, `MediaControlObservationTest` and `LogAgentTest`, which passed when rerun
  alone (13 and 19 tests).
- PHPStan, the import check, Deptrac and the OpenAPI check passed; the merged client
  regenerated identically; the web typecheck passed and 249 web tests passed.

Open:
- The TOTP label is the user ID for a guest without an email.
- A passkey-only guest cannot step up, because step-up checks a password.

Resolved by `8c0b61984`: the stale save in `DisableUserHandler`, and expired guests now
leave their parties.

### Live party delivery checkpoint (U4, `43e0dd0a7`)

Every socket in a party's room receives `party.state`, with the party's revision, after
each turn that changes what members see; it replaces `party.playback_state`, which carried
no revision. A member taken out of a party gets a `party.notice` naming the reason before
their sockets leave, and members get `party_ended` before an ended party's room empties.
`PartyRoomReconciler` runs every second in HTTP worker 0: it removes the sockets of users
who are no longer live members, settles parties whose deadline has passed, and sends
revisions it has not sent, so console commands, scheduler jobs and deadlines reach members
without a request.

- The unit and static-rule suites passed 11747 and 1055 tests. The party functional tests
  passed 28 and 114 tests, and the other tests that drive the changed party code 44 and 19.
  PHPStan, the import check and Deptrac passed.
- The reconciler has not run inside a running Swoole server; unit tests drive its timer
  and the functional test drives its ticks and wiring.

Resolved by `8bf847fec`: host transfer, the revoke of a live member and removal are timeline
turns, so the revision advances and the room gets their `party.state`.

### Account departure checkpoint (U9, `8c0b61984`)

Deleting or disabling an account, a guest's expiry included, takes the user out of their
party in the same transaction, with the reason "account deleted" or "access ended"; the
host role passes on and the tail rule applies as after any leave. Auth calls every
service tagged with the new Shared `AccountDepartureParticipantInterface` under the user's
row lock, and the party room reconciler delivers the change once it commits.
`DisableUserHandler` now disables the user as read under the row lock, so a concurrent
edit is no longer overwritten.

- The unit and static-rule suites passed 11750 and 1055 tests. 23 functional and
  integration files covering parties, admin user management, guests and the disable race
  passed 201 and 128 tests. PHPStan, the import check and Deptrac passed.

Open:
- A deletion's `SET NULL` cascade on `party_items.added_by` can deadlock with a party turn
  that updates that item and inserts a row naming the deleted user; PostgreSQL aborts one
  of them. This predates account departure.

Resolved by `8bf847fec`: a join or create locks the joining user's row `FOR SHARE` before the
party's row, so one that waited for a disable or delete refuses the account.

### Party history checkpoint (U8, `243ef080a`)

A movie, episode or song that a party plays to its end enters the history of each member
who followed it, counts party playback in history, and has it in their own libraries: a
watched mark for a video, which clears its resume positions, and a play for a song. The
timeline records `PartyItemCompleted` in the turn's transaction; Activity writes the history
on outbox replay, so a replayed event writes once. Party playback never records a resume
position: a member's own progress report for the party's current item is dropped, and
`POST /api/activity/play` answers `204` without recording for the current song of the
caller's party. That answer is new; the worker proposed it, and under the standing
instruction to take the recommended option it was accepted over a changed `201` body or a
web-only skip, because it adds an answer without changing the existing ones.

- The unit and static-rule suites passed 11763 and 1055 tests. 15 party, activity and
  history functional and integration files passed 50 and 154 tests. PHPStan, the import
  check, Deptrac, the OpenAPI check and the web typecheck passed, and the client
  regenerated identically.
- Not verified: the web UI, the query plan of `WatchableTitleLookup::forVideo()`, and a
  party replay racing a hand-set mark of the same title.

### Queue and starting parties checkpoint (U5, `3a344e8eb`)

A party starts from a kind-matching item (a video, an episode, a song or an album) or from
the caller's current playback, and both check the creator's own library visibility instead
of the removed host playback check. A party started from an episode queues the following
episodes once. Members add items they can see to an up-next queue of at most 500 items
(`party_queue_full` past that); an album expands into its songs; the host moves and removes
items and skips with the existing command. Each item keeps a display snapshot for the
recap. Every queue change is a timeline turn, and `party.state` carries the queue.

- The unit and static-rule suites passed 11779 and 1056 tests. 25 party, schema, scope and
  activity functional and integration files passed 201 and 182 tests. PHPStan, the import
  check, Deptrac, the OpenAPI check and the web typecheck passed, and the client
  regenerated identically.

Open:
- `party.state` carries the whole queue, up to 500 items, on every push.
- An add replayed after its media became invisible answers 404 rather than the stored
  revision.

Resolved by `ee1490e4f`: the following episodes are the series' next episodes in order,
including those the host has already watched. Checks: 8 party, episode-lookup, autoplay and
viewing functional and integration files passed 40 and 31 tests, and the Catalog, Party and
Session unit tests passed 1880; PHPStan, the import check and Deptrac passed.

Resolved by `8bf847fec`: creating a party while live in another one refuses with
`party_in_another_party` instead of answering 500.

### Membership checkpoint (U6, `8bf847fec`)

Joining follows one rule set from the link, an invitation or an admitted request. A join
refuses an ended party, a bar, an uninvited caller, a party switched off, a full party and
a caller live in another party, each as 409 with its reason. Someone the link does not
admit asks to join, and the host admits (which issues an invitation) or declines. The host
removes members, which bars them; host transfer, revoke and removal are timeline turns.
People search finds accounts to invite, a preview shows the party behind a link, and the
caller lists their invitations. Notification gains the `party` category: in the app and by
push for a new account, not by email. The operator notification category table gains its
missing `admin_operations` row, and the context map's Party block lists Party's current
types.

- The unit and static-rule suites passed 11845 and 1059 tests. 29 party, notification,
  scope, schema and account-departure functional and integration files passed 214 and 196
  tests; the two admin user tests that count seeded preferences, outside that set, were
  updated to 16 rows and passed in the notification run below. PHPStan, the import check, Deptrac, the OpenAPI check and the web typecheck
  passed, and the client regenerated identically.
- Not verified: a browser or preview run, and the full functional suite.

Open:
- The web notification client does not know the `party` category yet; the plan's
  entry-points unit gained the step.

Resolved by `4bcc85f16`: email and push delivery treated a channel with no stored preference
as enabled while the preference list showed the seeded default, so accounts seeded before
the `party` category got party invitations by email. `NotificationCategory::enabledByDefault()`
now decides the seed, the list and the delivery fallback. Checks: the unit and static-rule
suites passed 11846 and 1059 tests, and 18 notification functional and integration files
passed 111 and 79 tests; PHPStan and the import check passed.

Resolved by `645e5c79c`: the producer runtime fixture expected 12 seeded notification
preferences per new user; the party category makes 16, and the CI step "Producer
transaction rollback and recovery" failed until then.

### Party playback grant checkpoint (U7, `73f0c3563`)

A member plays the party's current or queued item from libraries they cannot see, and
nothing else. Every playback route (signing, transcode session creation, the delivery
decision, track, original, completed and live delivery, playback information, the timeline
preview and subtitle assets) consults `PartyPlaybackGrantPortInterface` only after the
caller's own libraries refuse, and a passing grant opens only the libraries that hold the
granted item. Signed URLs carry the party inside their HMAC, and live delivery re-checks the
grant on every fetch. Transcode sessions and jobs record their party and item, and a party
never holds more transcode slots than `party.max_transcode_slots`, counted under a party
advisory lock. Members read an item's display and artwork through the party.

- The unit and static-rule suites passed 11849 and 1059 tests. 72 Transcode, Media, party,
  stream firewall, session fixture, schema and scope functional and integration files
  passed 653, 453 and 2 tests. PHPStan, the import check, Deptrac, the OpenAPI check and
  the web typecheck passed.
- The worker reported the grant path's median latency at 3.011 ms against 3.145 ms for the
  unchanged path over 60 interleaved requests each; not repeated.
- Not verified: the slot refusal as an HTTP 409 body (the functional environment has no
  worker capability snapshot), slot admission for stream copies, and an automatic
  multi-tier start through the HTTP route.

Open:
- After an account departure the member's transcode sessions keep running until they idle
  out; the grant re-check refuses their fetches meanwhile.

Resolved by `73f0c3563`: a sign request for an item that is neither the party's current
nor a queued item is refused with the party named.

### Web party client core checkpoint (U13, `7791ef72b`)

The web app reads the account's party on every socket open, follows its room, samples the
party clock and keeps the latest party state in a store that is never persisted and is
cleared on sign-out. `useParty` exposes it; `PartyRuntime` in the app shell runs it, so
every signed-in tab reads the party list once per socket open.

- The typecheck and lint passed (lint's 11 warnings are in untouched files). The party,
  live coverage and descriptor tests passed 155, and the full web suite passed 4645 tests.
- Not verified: a browser run against a live server.

Open:
- A refusal cannot be matched to the command that caused it, because the server's `error`
  carries no request ID.

### Party recap and purge checkpoint (U10, `e9fc6603a`)

After a party ends, everyone who took part reads its recap for 30 days, whether they
stayed to the end or left before, unless they were removed. The recap lists the played
and skipped items with the titles and adders' names they recorded. A jam's recap saves as
a private playlist of the songs the saver sees in their own libraries, and the rest are
reported unavailable. A daily scheduled job, and `app:party:purge`, delete ended parties
30 days after their end with every row that belongs to them.

- The unit and static-rule suites passed 11880 and 1059 tests on this commit with the
  super-admin controls on top. 46 party, playlist, scheduler, schema, scope and
  OpenAPI functional and integration files passed 346 and 358 tests on the same tree.
  PHPStan, the import check, Deptrac, the OpenAPI check and the web typecheck passed.
- Not verified: a purge that runs during a party turn; the recap and save routes in a
  browser.

### Super-admin party controls checkpoint (U11, `5f6e2900c`)

A super admin lists the running parties with their hosts, current items, members and
transcode slots in use, shows one, ends any party and removes any member and keeps them
out, through `/api/admin/parties` or `app:party:list`, `app:party:show`, `app:party:end`
and `app:party:member:remove`, without joining or appearing in the party. Ordinary
administrators get 403.

- Same suite runs as the recap checkpoint above: unit 11880 and 1059 tests, functional and
  integration 346 and 358 tests; PHPStan, the import check, Deptrac, the OpenAPI check
  and the web typecheck passed on the merged tree.

Open:
- The acting super admin is recorded only in the log, not in the database.

Resolved by `4e60f21f2`: the other members are told that an administrator removed someone or
ended the party.

### Party member view checkpoint (`9f3396a83`)

Each member in the party's state carries their display name, and the reader's own entry
names the device that plays the party for them. A voluntary leave tells every socket of
the account `left`, and a join or a new party tells the account's sockets outside the
party's room `joined`, so another open tab can follow.

- The unit and static-rule suites ran on this commit: the ordinary lane passed 11883 tests,
  and the native lane failed 1 of 1060. `MediaWorkerRunnerTest::testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations`
  saw 57 of the 65 child launches it waits for within its 10-second deadline, while other
  sessions ran a Chromium drill and a tooling suite on the host. The file passed alone
  afterwards (13 tests). The same 46 functional and integration files as above passed 349
  and 359 tests. PHPStan, the import check, Deptrac, the OpenAPI check, the web typecheck
  and the party web tests (67) passed.

Open:
- `MediaWorkerRunnerTest::testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations`
  depends on host load: it launches 65 PHP children against a 10-second deadline.

Resolved by `9f3396a83`: `party.state` names a member's following device and display
name, and a voluntary leave or a join from another device reaches the account's other
tabs.

### Administrator notice checkpoint (U11, `4e60f21f2`)

After a super admin removes a member, the other members' leave event carries
`removed_by_administrator`; after a super admin ends a party, every member gets
`party_ended_by_administrator`, from the API and the console alike, and the link preview,
the admin read and `app:party:show` say an administrator ended it. No frame, preview or
notice names the administrator. `party_sessions.ended_by_administrator` records the end.

- The unit and static-rule suites ran on this commit: the ordinary lane passed 11891 tests,
  and the native lane failed 1 of 1060, the load-dependent `MediaWorkerRunnerTest` case
  (63 of 65 launches), which passed alone afterwards (13 tests). 47 party, playlist,
  scheduler, schema, naming, scope and OpenAPI functional and integration files passed 357
  and 354 tests. PHPStan, the import check, Deptrac, the OpenAPI check and the web
  typecheck passed; the admin, party and live-update web tests passed 635.

### Admin party, guest and hosting screens checkpoint (U19, `5170509ad`)

Super admins get a Parties page (running parties, End and Remove with confirmation), a
Create guest dialog whose setup link shows once, guest badges with Extend and New setup
link, and a "May host parties" toggle per user. Ordinary administrators see none of it.
Accounts without an email address no longer break the user dialogs.

- The web typecheck, lint (11 warnings, none in this commit's files), generate:check and
  the full web suite (4669 tests in 398 files) passed on this commit.
- Not verified: the pages in a browser; the typography census in WebKit, which cannot
  launch on this host.

Open:
- No live topic carries parties, so the Parties page samples every 5 s while visible.
- The user list does not carry `party.may_host`; the row menu reads it when it opens.

### Party panel checkpoint (U15, `8d61af7cf`)

The party lives in the context panel, or a bottom sheet below 1024px: members with their
sync state, the queue with its countdown, join requests and host controls, the recap with
Save as playlist, and a polite live region for joins, leaves, requests and countdowns. The
shared sortable list's keyboard reordering works again.

- The web typecheck, lint (12 warnings, one new: the virtualizer warning in
  `PartyQueue.tsx`), generate:check and the full web suite (4698 tests in 402 files)
  passed on this commit.
- Not verified: the panel in a browser; the typography census in WebKit.

Open:
- The party chip is not yet mounted on the footer console or the video controls; the
  entry-point and stage units mount it. Resolved by `c36e1a48e` (the stage's controls) and
  `6f37abd45` (the footer console).

### Party playback controller checkpoint (U14, `52701b234`)

A member's tab plays the party's item in step with the party clock in the music and video
players; personal playback stands down and comes back where it was after the member
leaves. A local pause or seek steps the member out, Back to the party re-seeks, another
following device makes this tab stand down with Play here, and a refused stream start
reports `no_stream`.

- The web typecheck, lint (12 warnings, none in this commit's files), generate:check and
  the full web suite (4724 tests in 403 files) passed on this commit.
- Held: the HLS seek precision measurement needs a preview instance; the adaptive seek
  lead is untested against real HLS.
- Not verified: playback in a browser against a running server.

Open:
- A guest outside a video's libraries cannot read their subtitle preference (404), so they
  start party videos with subtitles off; a `party` parameter on that read is not built.

Resolved by `7516624b2`: the server accepts the sync health `no_stream`.

### Party history setting checkpoint (U18, `c42c2a073`)

Settings has a Party section with "Count party playback in history" (`party.count_in_history`).
The video viewing reporter no longer reads the party list before each report, because a tab
that plays the party records no viewing; episode autoplay is off while this tab plays the
party.

- The web typecheck, lint (12 warnings, none in this commit's files), generate:check and
  the full web suite (4727 tests in 404 files) passed on this commit before the rebase onto
  `2e969cfb8`, whose commits touch no web, server or schema file.
- Not verified: the settings page in a browser.

### No-stream sync health checkpoint (U14, `7516624b2`)

A member whose stream start the server refuses with `party_no_stream_free` reports
`no_stream`, and every member's row shows them without a stream until their player reports
again. `no_stream` never starts or extends a buffering hold. Migration
`Version20261213050000` widens `chk_party_participants_sync_health`; its `down()` clears a
stored `no_stream` to NULL.

- The unit and static-rule suites ran on this commit: the ordinary lane passed 11892 tests,
  and the native lane failed 1 of 1060, `StreamedResponseProcessorTest`'s ranged-file cut
  (curl exit 52 against 18, under load from a parallel web run), which passed alone
  afterwards (5 tests). 47 party and schema functional and integration files passed 358 and
  355 tests. PHPStan, the import check, Deptrac and the OpenAPI check passed.
- Not verified: the player's report against a running server.

Open:
- `StreamedResponseProcessorTest::testARangedFileResponseCutMidLoopIsShorterThanItsContentLength`
  depends on timing: it failed once under a parallel web run and passed alone.

### Guest setup page checkpoint (U20, `899cf681a`)

`/guest-setup` reads the token from the address fragment, shows the guest's name, offers a
passkey first and a password with an email address second, and lands on
`/party/invitations`. Used, expired and invalid links show their message; a signed-in
visitor is asked to sign out first. The auth store's `completeGuestSetup` starts the session
with the same steps as login, which now shares them.

- The web typecheck, lint (12 warnings, none in this commit's files) and the full web suite
  (4749 tests in 406 files) passed on this commit, and generate:check passed once the
  client change before it was committed.
- Not verified: setup with a real passkey or password in a browser.

Open:
- The web login page has no passkey sign-in, so a guest who chose a passkey cannot sign in
  again on the web after their session ends (the same gap as "login has no passkey
  control").

### Live-updates census timeout (`9dba9094b`)

GitHub's frontend-quality job on `b6be89a95` timed out the census that parses every source
file (5623 ms against the 5 s default); that test now allows 30 s. The census file passed
13 tests here.

### Watch-party stage checkpoint (U16, `c36e1a48e`)

A watch party plays on a stage in the main area beside the party panel and keeps playing as
a small picture at the top of the panel while the member browses; one video host moves
between them, so the video never reloads. Closing the stage steps the member out. Full
screen covers the page with the panel inside it, the phone sheet peeks under the stage, the
cinema overlay opens only for personal playback, and the operating system's media controls
show the party item.

- The web typecheck, lint (12 warnings, none in this commit's files) and generate:check
  passed on this commit. In the full web suite 4761 tests passed and 1 failed: the radio
  `StationBrowser` case "shows the last station of a country with more stations than one
  page holds" timed out at 5451 ms under the suite's load and passed alone (1298 ms); it
  imports nothing this commit changed.
- Not verified in a browser: the peek layout, full screen with the panel, the media
  controls.

Open:
- The radio `StationBrowser` test above runs close to vitest's 5 s limit under the full
  suite's load. Resolved by `c9e8ec7d4`: alone it took 2794 ms and 3023 ms, at its own 3 s wait
  for the last of 501 rows, so the wait now allows 15 s and the test 20 s; the full web suite
  then passed 4844 tests.

### Party entry points checkpoint (U17, `6f37abd45`)

Parties start from the song, album, movie and episode menus and from Invite people in the
music bar and the movie player; Add to party appears while following a party of the item's
kind. `/party/:publicId` handles every viewer status, including Ask to join with a live
pending state, and asks before leaving another party; `/party/invitations` lists pending
invitations. Every refusal code maps to a message. Guests never see Start actions.

- After the last change the web typecheck, lint (12 warnings, none in this commit's files)
  and the full web suite (4834 tests in 413 files) passed; the guest menu test failed with
  the guest rule removed.
- Not verified: the pages, menus and buttons in a browser, at any width.

Open:
- A party notification's Join opens `/party/invitations`, not the party: the notification
  resource does not return the party yet. The plan's entry-points unit gained the step, and
  a worker builds it. Resolved by `326de7ce8`: the notification list returns `party`, and Join
  opens the party's link. On that commit the notification, party invitation, join-request and
  OpenAPI tests passed in all three runner lanes, PHPStan, the import check, Deptrac and the
  OpenAPI check passed, and the full web suite passed 4835 tests in 413 files; the Join was not
  checked in a browser.
- Invite people is not offered while a disc-menu title plays, because the party would play
  the video file by ID instead of the disc session.

### Party web simplification (`2ef2caa51`)

The pass at the end of the party web phase reviewed the web code the party plan added, for reuse,
quality, efficiency, test value and comments. It applied five behaviour-preserving changes: one
hook for a party request's pending and failed state (four copies before), `partyRefusal` reading
the reason through `apiErrorReason`, a countdown that renders once a second instead of four
times, `radix-ui`'s `VisuallyHidden` in place of a styled copy, and an effect dependency in the
announcer.

- After the change the web typecheck exited 0, lint printed 0 errors and 12 warnings (none in the
  changed files), and vitest on the party, layout and catalog component tests passed 513 tests
  in 53 files. The full web suite and a browser were not run.

Open:
- The guest setup page decodes WebAuthn registration options the way the passkey settings hook
  does; one helper in `webauthn-utils.ts` could serve both. Resolved by `afe90541e`:
  `creationOptionsFromJSON` serves both, its new test failed with the user ID left undecoded,
  and the typecheck and the full web suite (4844 tests) passed; no real authenticator was used.
- Five components copy text to the clipboard with their own copied and failed state; a shared
  hook could serve them. Resolved by `e1f539cb7`: `useClipboardCopy` serves all six copies, its
  test failed with the ownership guard removed, and the full web suite (4878 tests) passed.

### Standing rooms on the server (U22, `6e8cc69c3`)

A user who may host parties creates a named room with a permanent link; only the owner starts
parties in it, one at a time (`party_room_busy` refuses a second start). People invited to an
earlier party in the room join later parties straight from the link, and everyone else asks to
join. The owner renames and deletes rooms and forgets remembered people; recaps of a room's
parties stay readable while the room exists. Super admins list and delete rooms over HTTP and
with `app:party:room:list` and `app:party:room:delete`.

- On the integrated tree: the OpenAPI check matched, PHPStan on the changed PHP found no errors,
  the import check and Deptrac found nothing, the unit and static-rule suites printed
  OK (11898 tests) and OK (1061 tests), 49 party, schema and OpenAPI functional files printed
  OK (350 tests) and OK (374 tests), and the web typecheck, lint (12 warnings, none in these files)
  and the full web suite (4837 tests in 414 files) passed. The worker reported the red run and two
  mutation checks; those were not rerun.
- Not verified: the migration's `down()`; room screens, which the web unit builds.

### Party refusal codes read from disk (`e1e7ba445`)

The web test comparing party refusal codes with the server's enum imported the PHP file with
`?raw`. Vite's `server.fs.allow` covers only `ui/web`, so the import worked only while Vite's
import analysis marked it safe; once Vitest's module cache held the test, a changed enum failed
with "Denied ID" and the file collected no tests. The comparison moved to
`ui/web/tests/party/refusal-codes.test.ts`, which reads the enum with `node:fs`. Reproduced with a
one-line change to the enum, cleared by moving `ui/web/node_modules/.vitest-cache` aside; the moved
test failed with the room code removed from the web list and passed after a warm run and a changed
enum.

### Lint rule for imports Vite access-checks (`74d75e8f6`)

`baander/asset-import-in-root` reports a `?raw`, `?url` or `?inline` import, an SVG or WebAssembly
import, or an `import.meta.glob` loading them, that resolves outside `ui/web`; the message names the
`node:fs` read that replaced the refusal test's import. Its tests printed "Tests 12 passed (12)"
with the existing rule's, `yarn lint` on the tree printed the same 12 warnings as before and no
error, and in a throwaway copy holding the old import and a `?raw` glob of server files ESLint
printed 2 errors.

### Party screens in a browser, 2026-12-13

On this worktree's preview, in Chromium at 1280 and 390 px: the admin parties page and the
invitations page with nothing to show, the party link page for an unknown party, the Party
history setting, the Create guest dialog, and the guest setup page with no token and with an
invalid one. None showed a layout defect. Not covered: the stage, the panel with members and
anything else that needs a running party; a pass meant to check the fallback font loaded the
web font anyway, so the fallback font is unchecked.

### Standing rooms in the web app (U23, `0ee5bcdf8`)

Party rooms, at `/party/rooms` from the sidebar footer, let a user who may host create, rename,
delete and share rooms and forget the people a room remembers. Menus that start parties offer
Start in a room to an owner of rooms. A room's link waits for the next party, reading the room
every 5 seconds while visible and on window focus, then offers the running party's own standing,
and lists the past parties whose recap the user reads. The party panel names its room, and the
admin Parties page shows each party's room and lists and deletes rooms. The party session
resource gains `roomId` and `roomName`, and a room's past parties say whether a super admin ended
them, so their recap opens with the right heading.

- On the integrated tree: PHPStan, the import check, Deptrac and the OpenAPI check passed, the
  unit and static-rule suites printed OK (11898 tests) and OK (1061 tests), 49 party, schema and
  OpenAPI functional files printed OK (350 tests) and OK (375 tests), and the web typecheck,
  ESLint (no errors) and the full web suite (4874 tests in 420 files) passed. With the room page
  reverted to the worker's version, its tests failed 2 of 8 on the recap flag and the room
  not-found message. The worker reported red runs for each new web test; those were not rerun.
- Not verified: any room screen in a browser, and a production build.

Open:
- The room link preview names no owner, so the room page reads the user's room list to tell
  whether they own the room: one more read for users who may host.
- Nothing pushes a party's start in a room to people outside the party; the room page reads the
  room every 5 seconds while visible.
- The rooms page copies a room's link with its own copied and failed state, a sixth copy beside
  the five the shared clipboard hook would serve. Resolved by `e1f539cb7`.

### Defects the party browser tests found, 2026-12-13

The party browser tests, still being written, failed on three product defects; each fix carries a
test that failed on the old code. A peer session's report of a flaky party socket test is fixed
beside them.

- Passkey registration (`fa89a9250`). The web sent the credential as padded standard base64, and
  the server's WebAuthn library decodes it with `Base64UrlSafe::decodeNoPadding`, which refuses
  padding and the `+` and `/` alphabet. Registrations failed with `passkey_registration_failed`
  in settings and in guest setup. The helpers now encode unpadded base64url and decode it padded
  or not. With btoa's output put back, the helper tests failed 2 of 10.
- Refused demand reads (`ed77a9e6a`). The live query coordinator refuses a read made before the
  live authority is ready and leaves the retry to its refresh pass, which skipped every query that
  refreshes on demand. A party link opened with a full page load stayed on "Opening the party…".
  A query now records a refused read and the pass retries it whatever its family's policy.
  Against the old coordinator, the new admission test failed.
- Host transfer to a user who may not host (`ef13479e2`). The route answered 422 without a
  reason, so the member row showed its generic failure. It now answers 409 with
  `party_may_not_host` and "The new host may not host parties. Choose another member." With the
  old throw put back, the handler test and `PartyHostActionsTest` failed.
- Socket broadcast order (`1796c5583`). The registry lists a room's members in its table's hash
  order, so three `PartyLiveRoomWiringTest` assertions that required socket 1 before socket 2
  could fail; one did on GitHub run 49071018087. Those frames are now compared without order. It
  was not reproduced here.
- On the tree with all four: the full web suite (4874 tests in 421 files), typecheck and ESLint
  (no errors) passed before the two server commits, which change no web code; then PHPStan, the
  import check, the unit and static-rule suites (OK, 11898 and 1061 tests) and the 49 party,
  schema and OpenAPI functional files (OK, 350 and 375 tests) passed, and the generated client
  matched `openapi.json`.
- Not verified: any of the three in a browser; the browser tests rerun after integration.

### Party code review, 2026-12-13

A full `ce-code-review` covered the 800 files the party commits touched, diffed against a commit
that holds `77ce620d8`'s tree with those files set back to their pre-party versions, since the
commit range also holds other sessions' work. Twelve reviewers ran (correctness, security,
adversarial, project standards, testing, maintainability, performance, API contract, data
migration, reliability, frontend races and the learnings check); the cross-model pass is off in
this checkout. The browser tests and sync docs (U21) were not in the diff. An independent validator
confirmed all four primary findings, and each fix carries a test:

- Guest expiry sweep (`9d9aaf33e`). One guest whose disable failed stopped the sweep, and the query
  returns the longest expired first, so a guest failing every run kept the later ones enabled. Each
  guest now fails on its own and the run still fails afterwards.
- Host transfer to an away member (`93f28b1c3`). The transfer answered success and the turn's settle
  passed the role straight on. It is now refused with 422; the member row disables "Make host" for
  an away member.
- Held personal start (`aa8d37681`). Any party update closed the "start your own playback?" question
  in standby and elsewhere modes; it now stays open until the member answers or leaves.
- Stale docs (`c9659cd0e`). Eight pages still described the deleted party position event and
  classes.
- `c999f47b4` ties `SteerPartyRequest::ACTIONS` to `PartyAction` with a test and corrects the
  `PartyOverviewReads` docblock.

Decided without the owner, taking the recommended option under the standing autonomy instruction:
the away refusal stays, which adds a 422 cause to the transfer route; and any host's invitations
and removals keep changing a party room's remembered list, as the "Remembered invitee" concept
says, rather than the owner's alone.

Verification, on the tree with the four fixes: PHPStan on the changed PHP, the import check (0
of 6094 files to fix), the OpenAPI check, the unit and static-rule suites (OK, 11901 and 1061
tests), 53 party, guest and OpenAPI functional files (OK, 351 and 402 tests), web typecheck and
ESLint `--quiet` (exit 0), and the party and player web tests (559 tests in 30 files). The review's
report step reported that each new fix test failed or errored against the old code; not rerun
here. `c999f47b4` was checked on its own: PHPStan on its two files, and its test, which failed with
an action removed from the constant.

Open items from the review, deferred as separate work:

- Guest expiry is enforced only by the minute sweep; sign-in, token refresh and setup links do not
  read `guest_expires_at`, so an expired guest keeps access while the Scheduler is stopped.
  Deferred: it changes the shared authentication checks.
- An account departure stops counting the member's encode at once but leaves it running until the
  idle-session expiry, so a party can briefly run more encodes than `party.max_transcode_slots`.
- Party link and room link previews take the party's row lock in a full turn, and no rate limiter
  guards those routes; contention is not measured.
- Party socket errors carry a `reason` only for party refusals and never echo the request ID. The
  web app sends party commands over HTTP, so only future native clients on the socket path are
  affected; changing it changes the socket protocol and needs the owner.
- A member with no following device renews no lease and shows as away after 60 s. Every web join
  and start claims a device at once, so only other clients reach this.
- The player package's `PartySyncBus` (with `BaanderPlayer.joinParty`) speaks a protocol no server
  speaks since the rewrite; removing it narrows a capability and needs the owner.
- `PartyPlaybackGrantTest` gates the suite on a wall-clock latency comparison.
- Not yet confirmed: that a player reload reuses its transcode request ID for slot accounting, and
  that code outside the migrations tolerates the now nullable `users.email` and `users.password`.

## Non-security digests on xxh3, 2026-12-12

Baander's PHP now hashes with xxh3 wherever a digest needs no cryptographic
property, following the
[plan](docs/plans/2026-12-11-1940-perf-xxh3-non-security-digests-plan.md). The rule
is written in the [cryptographic inventory](docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests)
and the [coding conventions](docs-book/part-2-developer-guide/development/coding-conventions.md):
SHA-256 stays where a protocol, an outside format, another language or a committed
record fixes the algorithm, where the input holds a secret or a token, and where an
outside party shapes the input and a collision would let one item stand in for
another. Everything else uses xxh128 (32 hex characters) for values that name or key
an item among others and 64-bit xxh3 (16 hex characters) for values compared only
with the same item's earlier digest. On 2026-12-11 PHP 8.5.13 hashed 64 KiB in memory
at 1.5 GB/s with SHA-256 and at 23.8 GB/s with xxh3.

Three API formats changed: the playlist revision and the live authorization
fingerprint are 16 hex characters, and subtitle track keys are `x` and 32 hex
characters; the OpenAPI document, request validators, route requirements, firewall
patterns, the generated web client and the web parsers changed with them. The webhook
`Idempotency-Key` is 32 hex characters. The CHECK constraints of five migrations were
edited in place. The development tooling's state scope and preview id moved to
xxh128, so every development instance starts fresh once.

The code review of the whole feature (run `20261212-093203-399d7ab8`, nine reviewers)
found no P0 or P1 issue. Its adversarial lens showed that the inventory's exemption
for a digest that "also binds a value no outside party can know or choose" fails when
both colliding inputs share that value: with the default secret from PHP's bundled
`xxhash.h`, two 1,024-byte inputs that differ in 2 bytes had equal `xxh3` and
`xxh128` digests in PHP 8.5.13, also behind a shared random 37-byte prefix. The rule
now requires a value that differs between the two items, and managed artwork names,
whose only other input is the shared library id, keep SHA-256 (`e9b27c928`).
Subtitle track keys keep xxh128 because a sidecar matches only the video in its own
directory whose name it extends.

The first `make ci` stopped at `check:tooling-architecture` with eight deptrac
violations. Two came from this branch: `BackendComparisonTest` called the CLI
layer's `BackendTestRunner`, and it now writes its fixture digests with
`hash_file('xxh3', …)` (`1f1bc6df6`). The other six were on master, where the
qualification fixtures used `Acceptance\MediaClient`; master moved the client into
the shared fixtures layer in `82df0304f`, and the rebase carried the evidence
digest's xxh3 change to its new path.

Checks:

- `make ci` on the tree rebased onto `c1eb77f59`, with `vendor` installed fresh from
  its lock; the later rebase onto `3f72fb379` added only documentation. `composer
  validate` passed with warnings and the manifest was already normalized; PHPStan
  `[OK] No errors`; Deptrac `Violations 0`; `check:imports` 0 of 5807; tooling
  Deptrac `Violations 0`; `check:tooling-format` 0 of 589; tooling PHPStan `[OK] No
  errors`. The backend runner selected 17878 tests in four lanes: ordinary OK (11677
  tests, 77625 assertions), native OK (1064 tests, 32908 assertions), stack-1 OK
  (2610 tests, 49178 assertions), and stack-2 failed one of 2527 tests.
- That failure,
  `PooledServiceResetCoverageTest::testTokenStoragesAndAuthorizationCheckerArePooledWithTheirResetMethods`,
  failed the same way on a clean `origin/master` (`3f72fb379`). Master's PHP
  dependency update, recorded under the
  [one-gigabyte worker footprint](#one-gigabyte-worker-footprint-2026-12-10), did not
  run the whole Integration suite. Symfony 8.1.14 tags `security.token_storage` with
  only the optional `disableUsageTracking` reset and `security.untracked_token_storage`
  with `reset()`, which clears the token. Swoole-bundle replaces each pooled service
  with a per-coroutine proxy, so the outer storage reaches the pooled inner one and
  the token is still cleared when a coroutine releases it. The test now expects
  8.1.14's tags (`95e65cadd`) and passed alone (OK (4 tests, 5 assertions)); the
  backend suite was not rerun as a whole after it.
- The tooling suite on the same tree, in the CI image under umask 022: `Tests:
  2195, Assertions: 18772, Failures: 1, Skipped: 7.` The failure is
  `BuildInputsTest::testEveryRepositoryBuildInputIsPinned`, on the unpinned preset
  gateway and Redis images that the dependency update's entry already lists as open;
  this branch does not touch them.
- `packages/baander-dev-environment/tests` after the state scope and preview id
  change, in the CI image under umask 022 and before the last rebase: OK, but some
  tests were skipped (Tests: 385, Assertions: 1935, Skipped: 6).
- After the review fix: the importer and audio rendition unit tests OK (7 tests, 33
  assertions); PHPStan, the import check and `git diff --check` clean.
- The 269 remaining SHA-256 and SHA-1 calls in `src`, `packages`, `scripts`, `bin`
  and `tests` match the audited list on the tree rebased onto `c1eb77f59`: the
  restored artwork digest is the only addition, and the DPoP `ath` digest moved with
  `MediaClient`.
- Web, with `vendor` and `node_modules` installed fresh from master's locks:
  typecheck exit 0; `yarn test` 387 test files and 4577 tests passed;
  `yarn generate:check` exit 0; the OpenAPI export left `openapi.json` unchanged.
- The 389 relative links in the 10 changed Markdown files resolve.
- The subtitle sidecars browser spec on a branch preview on 2026-12-11 passed in
  Firefox. In Chromium it failed twice at line 93: after `k`, Home and two
  ArrowRight presses on the seek slider, `aria-valuenow` was "4" and then "3"
  instead of "2". In that spec the branch changes only the track key pattern
  (`{64}` to `{32}`), and its web changes do not touch seeking. That worktree's
  `node_modules` then held `@radix-ui/react-slider` 1.6.1, older than the lock's
  1.6.3; whether the preview's bundle used it was not checked. Not run on master.

The persistent instance was reset with the owner's approval. Its recorded Docker
executable no longer existed, so the published launcher's `down` exited 127; its
five containers were stopped by name, its timer was already disabled and its 14
volumes are kept. Its state moved to `development-retired/` under the development
state root. It mounted the owner's Videos and Music folders read-only as Movies
(`/media/movies`) and Music (`/media/music`). The previews `cfb561dbd1d7f491` and
`1c2a177426c96a0d` were removed with `make preview-remove` from their own
checkouts, once the owner confirmed their sessions were done. `docker compose down`
removed the old gateway project, and its network was removed. Afterwards no
development timer, gateway container or preview remained, and the state root held
only `controller`, `gateway` and `host-setup`.

The owner approved deleting the 234 qualification states written before the change,
including other sessions' evidence: 232 state directories and 2 copies in evidence
bundles, 14 GB, none left. A seed written before the change would have failed
`prepare --from` at its overlay manifest or dataset digest check (read from
`prepareFrom`, not run), so the next qualification run prepares a new seed.

`make dev-up` from `3a3d77f18` recreated the persistent instance under the new scope
`40208d80a03b` in eight minutes: web and workers ready, the update timer enabled,
and the Movies and Music libraries created and mounted read-only from the owner's
Videos and Music folders, not yet scanned. Its updater has since followed `master`
to `28949f9b0`. With the owner's approval, the old scope's 5 containers, 14 volumes,
private network, 76 release image tags, 2 systemd unit files and the 5.7 GB
moved-aside state were then deleted, and none remain. The owner also approved
deleting `development-reset-archive/` (15 GB), which held the database checkpoints,
builds and `env.json` secrets of the instances reset on 1 and 3 December.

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
- `docker exec` runs local tooling checks under umask 0000, unlike CI's `docker run`
  ([solution](docs/solutions/developer-experience/docker-exec-runs-tooling-checks-under-umask-0000.md)).
  The exec paths in `StaticCheck`, `Runtime` and `StackIsolation` should run under
  umask 022. Resolved by `ffd946c66` (2026-12-12): they now do.
- `bin/worker-media-job.php` has two PHPStan errors (an `is_string` that always holds
  and an `if` that is always false); `bin/` is outside the configured paths, and the
  errors predate this change.
- The next baander.app deploy needs the screenshot check for diagrams: website block
  ids seed the Mermaid renderer and changed with xxh128.
- Three checkouts predate this checkpoint and must move onto `master` before their
  next `make preview-up`, because pre-change code rewrites the shared gateway record
  to the old scope and competes for `127.0.0.1:443`: the main checkout (`master` at
  `c1eb77f59`), `baander-audit` (detached at `e4383d044`) and the
  `brainstorm-playback-waiting-feedback` worktree (`1772c21d8`).
- A worktree that hard-links `vendor`, `scripts/vendor`, `relay/vendor` or
  `node_modules` from the main checkout runs against that checkout's last install,
  not its own lock files
  ([solution](docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md)).
  Proposed guard, not built, at the owner's choice: the backend runner refuses when
  `vendor/composer/installed.json` differs from `composer.lock`, next to the
  "Install Composer dependencies first." check in `StaticCheck`, and the web test
  setup compares key installed packages with `ui/web/yarn.lock`. With the owner's
  approval, the main checkout's `ui/web/node_modules` (installed 2026-12-03,
  `@radix-ui/react-slider` 1.6.1) was reinstalled from its lock on 2026-12-12 (1.6.3),
  and `MoviePlayerOverlay.test.tsx` then passed there (33 tests). Yarn's install first
  failed on a root-owned `node_modules/.vite/deps` that a container had written on
  2026-11-04; it was moved out and deleted.
- After a Docker restart, the development gateway can fail to start with "failed to
  set up container networking: Address already in use". `Gateway::configure()` pins
  the gateway to its network's base+2 address, but `Gateway::ownedNetwork()` creates
  that network without `--subnet` or `--ip-range`, so Docker hands the same address
  to the first other container that joins it. The gateway's restart policy is `no`,
  so it does not come back with Docker, and an instance nginx started before it takes
  base+2. It happened on 2026-12-12 when containers were restarted by hand after
  Docker's data root moved to `/mnt/fast/docker`. Stopping nginx, starting the gateway
  and starting nginx again recovered it. The gateway cannot move to another address,
  because `docker/dev/frontend.conf.template` admits only `${GATEWAY_ADDRESS}`.
  Proposed fix, not built, at the owner's choice:
  create the network with an explicit `--subnet` and an `--ip-range` that leaves the
  pinned address outside Docker's dynamic pool, as the deployment presets do through
  `EdgeSubnet::dynamicRange`, and recreate existing gateway networks. Not checked:
  whether the development environment's own start order can hit this without a
  manual restart.
- "Independent web and worker media ownership in Chromium" failed on GitHub at the
  web-restart resume in runs 48999875019 (dd596fa88) and 49015889539 (61083f217),
  after five passes in a row before this checkpoint landed. The cause is a player start
  race that is older than the digest change. When a remote play carried a subtitle with
  an expected revision, the subtitle choice could settle while the player's first start
  was still signing. With no snapshot yet, the choice cleared the shared delivery and
  began a second start. The first start's sign returned before the second start's
  negotiation answered, so the first start read `delivery.kind` from the cleared
  variable and threw. That failed the player, and the runner acknowledged the prepare
  as rejected without a reason. 7bad4499a makes each start attach with the delivery it
  negotiated. In both failing runs the signed subtitle asset request reached the web
  server's router only after the first delivery answered, which opened that window; in
  the last passing run it was routed while the delivery ran. Open: why the request now
  waits for the delivery is not established. Checks: a new
  `useBaanderPlayer` test that holds the first sign and the second negotiation failed
  without the fix (player state `error`) and passes with it; `useBaanderPlayer.test.ts`
  136 passed; `yarn typecheck` and eslint on the two changed files exit 0. A local
  Chromium drill with client controls, on a worker image built from 8f27a8764, failed
  at the same resume without the fix, with the same request order as on GitHub, and
  passed every phase with it, the same order showing at that resume. Not run locally:
  the Firefox drill and the full web test suite. GitHub run 49053994813 (b6be89a95), the
  first with the fix, passed the Chromium step in 500 s and the Firefox step in 510 s
  (step results read with `gh run view`). The watch-party session reported the new
  test passing and the full web suite passing 4724 tests on 1373d4511, after its party
  playback controller landed in the same file; not rerun here.

## Test-suite running time, 2026-12-12

On GitHub the `quality-gate` job of `ci.yaml` takes about four hours (runs
48905100046 and 48953720595), because its checks run one after another in one job.
The other jobs of the workflow finish within 30 minutes. The
[plan](docs/plans/2026-12-12-1939-perf-test-suite-running-time-plan.md) shortens the
whole test suite without losing coverage; this section records what has landed.

### BuildKit cache saved after the image build (`5473df2f5`)

The master-only BuildKit cache saves sat after every check in `quality-gate`, so
they ran only when every check passed. The only `buildkit-cache-backend-*` entry on
GitHub dated from 2026-11-17. The CI image build in run 48953720595 reused no cached
step, and its TSDuck stage took 1,171 s of the 1,491 s build. The saves now follow
the cache swap directly, with their master-only conditions and the default
`success()` status, so a failed build saves nothing.
`PublicationWorkflowTest::testBuildKitCacheIsSavedStraightAfterASuccessfulImageBuild`
holds that position, and the
[CI guide](docs-book/part-2-developer-guide/contributing/continuous-integration.md#caches-and-coverage-baselines)
describes it.

Checks run on the change, in the local CI image `baander-ci-perf:local`
(made from `0ae9d6c34`; the backend coordinator copies the current checkout in):
the new test failed before the move and passed after it; `PublicationWorkflowTest`
through `scripts/test-backend-container.sh`: OK (115 tests, 3,049 assertions);
`PythonBoundaryTest` with the changed `ci.yaml` mounted: OK (8 tests, 8 assertions);
`make phpstan` on the changed test: no errors; `composer check:imports`: 0 of 5,827
files to fix. A lite `ce-code-review` returned no findings. A real CI run has not
verified the effect yet: the first `master` run after the push saves a fresh cache,
and the build time of the run after it shows whether the layers are reused. A failed
cache upload on Forgejo now fails before the checks, so that run skips the steps
that need every earlier step to pass.

### Phase A: checks that never reached their suites (`522262b7d`..`abe861859`)

Three checks in `quality-gate` failed on `master` for reasons outside what they test,
so their own suites never ran:

- **Backend coverage budget** (`522262b7d`). In run 48953720595 the "PHPUnit with
  coverage" step ended with "Backend exit 124; elapsed 3656.2s": with coverage the
  two database lanes need longer than the default hour. CI now sets
  `BAANDER_TEST_TIMEOUT=5400`, the value `make phpunit` already uses, and
  `PublicationWorkflowTest` requires at least 5,400 s on every backend coverage step.
- **PHP tooling regressions.** In run 48953720595 the step ended 13 s after it
  started, when `check:php-dependencies:local` exited 2; none of the tooling
  architecture, format, PHPUnit or PHPStan commands ran. The four findings and the
  gap behind it are fixed: one `php-base` stage holds the Dockerfile's single
  `FROM php:` line (`210086be7`); the fork inventory records the current
  `ApiServer` and `ServerStopCommand` hashes and their changed behaviour
  (`7505a8757`); the `presetGateway` and `presetRedis` images are pinned by digest
  to the same images as `nginx` and `developmentRedis` (`505fa8680`, with a
  `PresetGeneratorTest` case for each pair); and the dependency checks run in their
  own "Dependency checks" step, so a failing one leaves the tooling suite to run
  (`6a2ab349c`). `QualificationMaintenancePollTest` back-dates its cold-start marker,
  so its timeline no longer depends on host speed (`c4b05ddec`).
- **Web server drain on stop (PID 1)** (`66c2cf01b`). Runs 48905100046 and
  48953720595 failed it because `app:serve` could not read
  `config/secrets/oauth/access-token.secret`: with the checkout baked into the image,
  the drill copied only `storage/` to the web container, and `.dockerignore` keeps
  `config/secrets/` out of the image. The copy now includes `config/secrets`.

`abe861859` moves the `nginx:stable-alpine` pin from nginx 1.30.8 to 1.30.9
(`sha256:f0727776…`), after Dependency advisories run 49019849902 reported the tag
had moved; Docker Hub lists the new index's amd64 image as `1.30.9-alpine`'s.

Checks run on these commits before the rebase onto `4009c4012`, in the local CI
image `baander-ci-perf-u1:local` (built from this Dockerfile change on `785bcc760`)
with the tree mounted: `check:js-dependencies:local` and
`check:php-dependencies:local` exited 0, the latter with no finding or gap, also
after the nginx move; `check:tooling-architecture` and `check:tooling-format`
exited 0; the tooling suite passed (2,194 tests, 18,782 assertions, 7 skipped, in
59:08), its `registry-python-subject` group passed (2 tests), and tooling PHPStan
reported no errors; `PresetGeneratorTest` OK (8 tests), `QualificationMaintenancePollTest`
OK (5 tests), `PublicationWorkflowTest` OK (121 tests, 3,089 assertions); `make
phpstan` on that test: no errors; `check:imports`: 0 of 5,839 files to fix. The drain
drill (`BAANDER_TEST_CHECKOUT_IN_IMAGE=1`) failed with "app:serve did not answer
/live." before its fix and exited 0 with 29 PASS lines after it.
After the rebase, a CI image built from the rebased tree, which also carries
`7b10d7039`'s tmpfs PECL scratch, built (`baander-ci-perf-a:local`). In it
`check:php-dependencies:local` and `check:js-dependencies:local` exited 0 with no
finding or gap; `ApplicationBuildContractTest` OK (20 tests), the dependency tooling
tests OK (111 tests), `PresetGeneratorTest` OK (8 tests) and `PublicationWorkflowTest`
OK (121 tests); the drain drill exited 0 with 29 PASS lines. The full tooling suite
was not rerun after the rebase, and no forge has run these commits yet. The digest
drift check was not rerun after the nginx move: Docker Hub answered 429 Too Many
Requests to this host.

Open:

- Record the first `master` run in which "PHP tooling regressions" reaches PHPUnit,
  and whether "Web server drain on stop (PID 1)" and "PHPUnit with coverage" pass
  there.
- A local `--image-drift` run on 2026-12-12 found four more pins whose tags have
  moved: `buildpack-deps:trixie` (`docker/ffmpeg/Dockerfile:2`), `docker:cli`
  (`.github/workflows/runner.yaml:27`), `nginx:alpine` and `nginx:alpine3.24`
  (`docker/nginx/Dockerfile` and `Dockerfile.test`). Each needs its new image
  reviewed before its pin moves; the next Dependency advisories run reports them.

### Phase C: duplicate runs and the slow tooling suite (`84c5f3be2`..`88133daa3`)

- **Descendant grace** (`84c5f3be2`). `RunningProcess::pump()` waited its 250 ms
  descendant grace after every process-group child exited, even with no member of
  the group left. It now scans `/proc/*/stat` for a live member and skips the wait
  when there is none; without procfs the grace applies as before. The serial PHP
  tooling suite took 19:08 on the phase C tree, against 59:08 in the phase A check
  (both local, under different host load).
- **Production image probes** (`9bc053848`). The four worker-image steps ran the
  same five probes. With `BAANDER_TEST_PRODUCTION_PROBE_RECEIPT`, which CI sets, the
  first step records the probed image id and later steps with that image skip them.
  On this host the probes took about 9 s.
- **Frontend checks once** (`cad801908`). `frontend.yaml` repeated the frontend
  checks of `ci.yaml`. Its other steps moved into `frontend-quality`, and the
  workflow is removed.
- **`make ci`** (`ffd946c66`). Its eight static checks run in one container on one
  check image, which the backend suite then reuses, and the image is removed
  afterwards. `docker exec` in the backend runtime and stack isolation runs under
  umask 022.
- **Duplicate tooling runs** (`5b2e65d39`). The development step's `--filter
  Development` rerun and the "Backend runner regressions" step are removed: the
  tooling suite's 2,208 tests include all 437 that the filter selected and both
  files that step ran.
- **Database drill readiness** (`88133daa3`). The drill's `pg_isready` used the Unix
  socket, which the image entrypoint's socket-only initialisation server also
  answers; once here the next `psql` met "the database system is shutting down". It
  now probes 127.0.0.1, like the repository's other readiness waits.

Checks before the rebase onto `061032c09`, in `baander-ci-perf-a:local` (built from
`d478f0f52`) with the tree mounted: the PHP tooling suite passed (2,208 tests, 18,849
assertions, 7 skipped, in 19:08), its `registry-python-subject` group passed (2
tests), and tooling PHPStan, architecture, format and `check:imports` passed;
`PublicationWorkflowTest` OK (129 tests, 2,969 assertions); `make phpstan` on the two
changed tests outside the tooling configuration: no errors. The production worker
lifecycle drill, against a worker image built from `d478f0f52`, exited 0 twice with
one receipt; the second run printed "Production image probes skipped". The
development step (`--components-only`, `BAANDER_TEST_DOCKER_SOCKET_PATH` set as in
CI) exited 0 once after the readiness fix; one pass does not show the race is gone.
`BAANDER_TEST_PROCESSES=4 make ci PHPUNIT_OPTIONS='--random-seed 1'` ran end to end
on these commits before the rebase, in 42:46: every static check passed in one
container, and the backend suite selected 18,029 tests in 1,607 files and exited 0
in 2,404.8 s, with line coverage 89.38% (70,245/78,587). No check image from that
run remained afterwards. This run is phase B's reference.
After the rebase onto `061032c09`, in a CI image built from the rebased tree
(`baander-ci-perf-c:local`): the drain drill exited 0 with 29 PASS lines;
`PublicationWorkflowTest` OK (129 tests); the process tests (60), `WorkerDrillTest`
(33), `BackendStaticCheckTest` (14), `StaticCheckStagingStatusTest` (4) and
`ToolingInitializationCleanupTest` (4) passed. The full tooling suite and `make ci`
were not rerun after the rebase.

First forge run of phases A and C, GitHub run 49036587761 on `e148d5f12`, and the
two fixes it led to:

- **Desktop checks before the web install** (`8f27a8764`). Merging `frontend.yaml`
  into `frontend-quality` put "Desktop security checks" before the step that ran
  `yarn install` in `ui/web`. The desktop renderer typecheck reads `../web/src` and
  `../web/node_modules`, so `corepack yarn tsc` failed on every web import. An
  "Install web dependencies" step now runs first, and a `PublicationWorkflowTest`
  case keeps that order. `corepack yarn tsc` in `ui/electron` exits 0 locally with
  `ui/web` installed.
- **Group leader threads** (`d9e287e91`). The descendant grace change treated a
  process-group leader in state Z as exited. A multithreaded leader such as the Go
  docker CLI can be in state Z while its other threads still exit, and `waitpid`
  cannot reap it until they are gone; PHP then reported exit code -1. Four
  quality-gate steps failed with "docker exited with status -1", and the two backend
  runner steps with an empty "Cannot prove saved Compose resource absence:"; the
  watch-party session traced registry-container-quality's empty "Cannot inspect
  owned image:" to the same cause. The leader now counts as ended only when it is in
  state Z and has at most one thread, and no result is built while `proc_get_status`
  still reports it running. A process test with an FFI child, whose main thread
  calls `pthread_exit` while a second thread sleeps, failed 10 of 10 runs before the
  fix and passed 20 of 20 after it.
  The PHP tooling suite passed with the fix (2,230 tests, 20,908 assertions, 7
  skipped, in 16:33), in a CI image built from `8f27a8764` with the tree mounted.
  Before the fix, the failing quality-gate steps (Messenger without Swoole, the
  development step and the production worker lifecycle drill) passed locally on
  `8f27a8764`; one run each on this host did not hit the race.

Open:

- Record the first forge run with `8f27a8764` and `d9e287e91`. GitHub run
  49049158762 on `8f27a8764` predates the process fix.
- Run 49036587761 also failed the development database drill and a worker
  lifecycle redis check with errors its log does not tie to the process fix; check
  them on the next run.
- The other three worker-image steps have not run locally with the receipt.

### Phase B: backend coordinator (`477d81c2f`..`a2154ad8e`)

- **Coverage cache once** (`477d81c2f`). Every coverage lane warmed php-code-coverage's
  static-analysis cache and seeded every unloaded filter file as uncovered, about
  4.6 s per test file in the pre-change baseline. Discovery now warms the cache once
  with Xdebug off; lanes run with `includeUncoveredFiles=false`, and finalize seeds the
  unloaded files once into `run/uncovered.cov`. In the seed-1 run below, the stack
  lanes spent 0.68 to 1.12 s per file outside their tests.
- **Weighted stack lanes and shards** (`ab12cadd2`). Stack lanes are filled heaviest file
  first from `scripts/backend-test-weights.json`, which
  `scripts/generate-backend-test-weights.php` builds from a run's JUnit reports.
  `BAANDER_TEST_LANES` selects lanes, which makes the run a backend shard;
  `BAANDER_TEST_RUN_ID` pins the run id, and `scripts/merge-backend-shards.php` joins
  passing shards of one run and finalizes them. `make ci` refuses
  `BAANDER_TEST_LANES`.
- **Slow integration tests** (`b994f9bbe`). `OpenApiSpecTest` renders the document once,
  `OAuthProductionConfigurationTest` reuses one RSA key, and `RefreshTokenGraceTest`'s
  children and the stack lanes' setup run with `XDEBUG_MODE=off`. The worker that
  wrote the change reported `OpenApiSpecTest` at 52.4 s against 468.7 s; not rerun.
- **Weights** (`7d52fff5b`) regenerated from the seed-1 run with the shared cache:
  492 files, 5,616.3 s, at 0.8 s of overhead per file.
- **Two tests that broke `MediaControlObservationTest`** (`9e373510f`, `a2154ad8e`). The
  observation fixture rejects any process in its container whose command line passes
  64 KiB, and two tests in the same ordinary lane started such processes: an ffmpeg
  call with a 65,536-byte `-metadata` argument and `xargs touch` with 131,072-byte
  command lines. The comment now comes from an `ffmetadata` file and xargs runs with
  `-s 32768`. Every seed-2 ordinary lane failed on this before the `xargs` fix.
- Simplification (`4aee92a35`): named `finalizeRun()`, one suffix constant, shared
  status helpers, an unused `merge()` parameter and four restating comments removed.

Checks, all in `baander-ci-perf-a:local` (built from `d478f0f52`) with
`BAANDER_TEST_PROCESSES=4`, before the rebase onto ``d62a1e6f0``. The reference is
phase C's `make ci` on `0a7c2feec` with seed 1: 18,029 tests, 2,404.8 s, lines 89.38%
(70,245/78,587).

| Run | Commit | Seed | Result | Elapsed | Stack lanes |
|---|---|---|---|---|---|
| Candidate 1 | U6 commit (first weights) | 1 | exit 0, 18,045 tests | 1,719.4 s | 1,274.0–1,592.6 s |
| Candidate 2 | weights commit | 1 | exit 0, 18,045 tests | 1,689.9 s | 1,467.5–1,523.9 s |
| Seed 2 | weights commit | 2 | exit 1 (ordinary, native) | 1,619.7 s | 1,421.4–1,480.9 s |
| Seed-2 shards | simplification and `xargs` commits | 2 | three shards, merge exit 0 | 1,709.6 s (slowest shard) | 1,473.3–1,632.7 s |

The 16 added tests are this phase's `BackendTestRunnerTest` cases; no test was removed.
Coverage against the reference: candidates 1 and 2 have the same denominators (3,254
files, 2,719 classes, 13,199 methods, 78,587 statements) and the same executable lines.
Covered lines differ on single lines that each run covered alone:
`PublishedPresentationReader.php:115` (reference), `DiscMenuSessionRun.php:678` and
`:682` (candidate 1), `FlysystemStorage.php:144` (candidate 2). None of those files
changed since the baseline; they are counted as timing-dependent.
The seed-2 shards ran under one run id, two at a time on this host: `stack-2,stack-3,stack-4`
on the simplification commit, then `ordinary` and `native,stack-1` on the `xargs` commit.
`scripts/merge-backend-shards.php` joined them in 31 s. The merged run has the same
18,045 test identities as candidate 2 and the same coverage, covered line for covered
line (70,245).
After the rebase onto `d62a1e6f0`: `BackendCoordinatorTest`, `BackendComparisonTest` and
`BackendTestRunnerTest` OK (117 tests, 2,809 assertions, `XDEBUG_MODE=coverage`);
tooling PHPStan, the tooling format check, the tooling architecture check and
`check:imports` passed on the changed files; the two fixed tests,
`MediaControlObservationTest` and `PublicationWorkflowTest` OK (180 tests); `make
phpstan` on the seven changed application tests: no errors. The backend suite was not
rerun after the rebase.

Open:

- The native lane failed on a different timing-bound test in two of three seed-2 runs:
  `LeasedWorkerRuntimeTest::testUnconfirmedRenewalIsRetriedWithinTheConfirmedDeadline`
  (its five-second wait) and
  `StreamedResponseProcessorTest::testARangedFileResponseCutMidLoopIsShorterThanItsContentLength`
  (curl exit 52 instead of 18: the abort came before any byte). Both passed in the
  other runs. No seed-2 run was made on the code before this phase.
- Outside the lanes, a run spends about 25 s in discovery, 55 s in finalize (each
  lane's `.cov` is loaded three times) and 60 s tearing down stacks. The simplify
  review's proposals for these were not taken.
- No forge has run phase B.
- GitHub runs 48999875019 and 49015889539, on trees before phase A, failed "Independent
  web and worker media ownership in Chromium": the browser checkpoint waited 30 s for a
  `<video>` element. The xxh3 session traced this to a player start race and fixed it in
  `7bad4499a` (its section above has the evidence); not rerun here.
- The watch-party session reported that, on a loaded host,
  `MediaWorkerRunnerTest::testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations`
  saw 57 of 65 child launches inside its 10 s deadline in the native lane, and passed
  when run alone. It joins the timing-bound native-lane tests above; not rerun here.

### Phase D: toolchain stage in the Dockerfile (`108a521bc`)

The two apt layers that every compiling stage shares moved from `base` into a new
`toolchain` stage. `builder-php`, `builder-swoole` and `builder-tsduck` start from
`toolchain`. `base` starts from it too and adds FFmpeg, its runtime packages and the
rebuilt libbluray, so an FFmpeg or libbluray change no longer rebuilds the three
builders. `ApplicationBuildContractTest` pins the stage parents.

Verification: the new contract test failed against the previous Dockerfile; with the
change, `ApplicationBuildContractTest` and `PythonBoundaryTest` OK (29 tests, 182
assertions), `BuildInputsTest` OK (26 tests, 69 assertions),
`check:php-dependencies:local` exit 0. Two local builds of the `ci` target differed
only in the `FFMPEG_IMAGE` argument (the catalog's image, then the same image under a
local tag). Build A took 611 s. Build B took 113 s: `toolchain`, the three builders and
`builder-libbluray` were `CACHED`, and the six `base` steps rebuilt from the
`FFMPEG_IMAGE` guard on. No CI run has built it yet.

### Phase E, first landing: the build job hands the images to the quality gate (`47c6564ff`)

A `build` job now builds the CI and worker images once. It saves and restores the
BuildKit cache and resolves `baander-postgres:latest` to a digest. It packs both
images into one `docker save | zstd` archive, kept for a day. `quality-gate` needs
`build`. It loads the archive unless its daemon already has the images, tests against
the resolved digest, and runs every check, including those after a failed check, only
when the images arrived. `CI_IMAGE` lost its attempt number. A Forgejo-only `cleanup`
job removes the run's images, and each of the three jobs first removes `baander-ci`
and `baander-tooling` images older than a day on its own daemon. The checks are
unchanged. Plan item R9 now lets a shard merge read successful outputs of earlier
attempts (`849a622ed`), the wording the document review proposed.

Verification: `PublicationWorkflowTest` OK (134 tests, 3,277 assertions), with four new
tests for the handoff, the download composite, the stale-image sweep (run against a
fake `docker`) and the cleanup job; `make phpstan` on it: no errors; `check:imports`
clean. A five-reviewer `ce-simplify-code` pass led to one comment fix and four comment
deletions.

Open:

- No forge has run the new graph. The first run of each forge records the archive size,
  the upload and load times, and whether `quality-gate` found the images on its daemon
  or downloaded them. A `gh run rerun --job` of `quality-gate` then answers whether a
  re-run attempt can download an attempt-1 artifact, and a "re-run all jobs" shows
  that the fixed-name uploads overwrite.
- The head-of-`master` guard for the `master`-only writes, the split of the checks into
  parallel jobs with the `production-image` job, and the backend shard jobs (U14) remain.
- GitHub run 49049158762 on `8f27a8764`, which predates the process fix `d9e287e91`, had
  failed seven `quality-gate` steps by 03:00 CET, the Xdebug runtime contract among
  them; its logs were not read yet. The next GitHub run carries both the process fix
  and this landing.

### Phase E, second landing: parallel check jobs and backend shards (`cd9397ae7`..`a1eac84ac`)

`quality-gate`'s image checks now run as ten jobs in parallel (`1ea547a7f`). Each
needs only `build` and receives the CI images the way `quality-gate` did.
`production-image` has no `needs`: it builds the published image cold, without the
BuildKit cache, and verifies its packaged inventory while the checks run.
`build-and-push` builds nothing. It waits for every check, receives the image that
`production-image` handed on and pushes it. The `latest` move, the BuildKit cache save
and the coverage baseline store run only while `git ls-remote` shows the run's commit
at the head of `master`. A Forgejo-only `cleanup` job removes the run's images.

The backend suite with coverage runs as the three-shard `backend-shard` matrix
(`dc1c399a7`): `ordinary,native`, `stack-1,stack-2` and `stack-3,stack-4`, four
workers each, under one seed and run id drawn by `build`. Passing shards hand their
`timing.json` and `run/` files to `quality-gate`, which now merges them. It runs
unless the run was cancelled, and it fails unless every shard passed.

The code review fixes (`1c8fe77fc`) bind publication to the image `production-image`
checked. `CI_IMAGE` names the run attempt again. `production-image` records the image
ID before `docker save` and hands on the tag and the ID as job outputs.
`build-and-push` fails before any push unless the image it holds has that ID. The
`cleanup` job removes every attempt's images of the run on its daemon, and `build-and-push` removes
the registry tags it created on a Forgejo daemon. The shard evidence and
`backend-verification` uploads leave out the Docker transport snapshot, and
`frontend-quality` and `dsp-quality` got a 30-minute timeout. The worker operator
drill and the two-command browser checkpoint (`cd9397ae7`), and the web runtime, web
shutdown and development database drills (`a1eac84ac`), now end their resource
names in four random bytes instead of the PID: concurrent jobs on one daemon each
have their own PID namespace and can share a PID.

Verification:

- `PublicationWorkflowTest` OK (139 tests, 5,450 assertions); against the `ci.yaml`
  before `1c8fe77fc`, 6 of them failed, the changed and new tests.
  `PythonBoundaryTest` OK (8 tests); `make phpstan` on the test file: no errors;
  `check:imports`: 0 of 6,056 files to fix. For `a1eac84ac`: tooling PHPStan on the
  three files reported no errors, `check:tooling-format` found 0 of 592 files to fix,
  and the matching tooling tests passed (32 tests). The drills themselves did not run.
- An image built with `buildx --load` and a provenance attestation kept its image ID
  through `docker save` and `docker load` on this host (Docker 29.9.2, containerd image
  store), which the ID comparison in `build-and-push` relies on.
- Local shard run under the CI assignment: seed 3, run id
  `ae1dd177676eb1ddd0095249010ee272`, four workers per shard, all three shards at once
  on this 16-core host, on the branch before its rebase onto `1373d4511`.
  `ordinary,native` passed in 943 s and `stack-1,stack-2` in 2,053 s. In
  `stack-3,stack-4`, stack-3 passed in 1,732 s, but stack-4 failed one test after
  1,799 s:
  `WorkerDeploymentLeaseTest::testRenewalCannotResurrectLeaseThatExpiresWhileWaitingForUnchangedRow`
  hit the PostgreSQL lock timeout (`SQLSTATE[55P03]`). That shard alone, re-run with
  the same seed and run id, passed in 1,749 s. `scripts/merge-backend-shards.php`
  merged the three passing shards with exit 0: 18,336 tests in 1,623 files, lines
  89.54% (71,992 of 80,395).
- GitHub run 49053994813 on `b6be89a95`, the first landing: `build` took 22.4 min,
  1,069 s of it the CI image build. The archive of 943,781,803 bytes was packed in
  11 s and uploaded in 6 s. `quality-gate` downloaded it in 13 s and loaded it in
  30 s. The Xdebug runtime contract passed, and so did the media ownership drills in
  Chromium (500 s) and Firefox (510 s) and the production worker lifecycle (48 s). At
  04:25 CET the run was still in the PHP tooling regressions step.
- `ce-simplify-code` (five reviewers): eight comment findings applied, the rest
  skipped because they would rewrite the contract test. `ce-code-review` (seven
  reviewers; the cross-model pass is off in this checkout's configuration): "Ready
  with fixes", three P2 findings, all in the production handoff. All three, three of
  its testing gaps and the two missing timeouts are fixed in `1c8fe77fc`.

Open:

- No forge has run the split graph. The first run records per-job times and whether
  the run meets the 70-minute target. It also shows whether the image ID comparison
  holds on GitHub's daemon and whether a re-run of single jobs can download an earlier
  attempt's artifacts. This session cannot read Forgejo runs: it has no API token.
  GitHub has run it since (runs 49063154645, 49066286906 and 49071018087, in the next
  section), and "Confirm the production image" passed on GitHub's daemon. Forgejo runs
  and single-job re-runs are still unread.
- Compare the merged coverage of the first GitHub run with a local merged run of the
  same commit (`scripts/compare-backend-runs.php`). Done for run 49063154645 in the next
  section: equal except two lines that random public IDs cover, covered in every run
  since `f15bf891b`.
- The stack shards set the backend time: 2,053 s locally against 943 s for
  `ordinary,native`. Retune the assignment from the first GitHub run. Resolved by
  `cf941bdfd`: six shards with eight workers.
- `WorkerDeploymentLeaseTest::testRenewalCannotResurrectLeaseThatExpiresWhileWaitingForUnchangedRow`
  held the row lock for 1.2 s against a 1.5 s lock timeout and failed once under
  three concurrent shards. Fixed in `28a31d3eb`: a 10 s statement and 5 s lock timeout.
  The file passed through the backend runner (8 tests, 63 assertions). With the
  locker's hold raised to 1.7 s, the old timeouts reproduced the `SQLSTATE[55P03]`
  lock timeout and the new ones passed.
- In run 49053994813, `frontend-quality` failed on one web test that took 5,623 ms
  against a 5,000 ms limit: `tests/live-updates/coverage.test.ts`, "classifies every
  current query owner and direct reader exactly once"; the other 4,645 passed. The
  watch-party session gave that test 30 s in `9dba9094b`.
- Every GitHub check job builds the movie player again, about 28 s each.
- `frontend-quality` saves its coverage baseline and Yarn cache without the
  head-of-`master` check.
- `build-and-push` no longer frees host disk on GitHub; whether it needs to with one
  image to load is unmeasured. Resolved: in run 49066286906 it passed in 1.6 min
  without freeing disk.
- On Forgejo the pull-only check jobs log in with `REGISTRY_TOKEN`, so the push token
  reaches more containers than before the split.
- While `master` moves during a run, `latest` and the coverage baseline wait for a run
  that finishes at the head.

### Phase E, the first GitHub runs and six backend shards (`0d2b552d9`..`f15bf891b`)

GitHub run 49063154645 on `d6b0bad53` was the first run of the split graph. It took
44.3 min from its creation to the end of its last job, inside the 70-minute target.
`build` took 9.4 min, the three backend shards 16.1, 26.4 and 28.5 min, and
`quality-gate` 5.2 min, 2 min 39 s of it freeing host disk. Off the critical path,
`registry-container-quality` took 25.0 min, `production-image` 22.1 min and
`tooling-regressions` 21.4 min. Every job passed except `tooling-runner-image`, so
`build-and-push` was skipped. The merged coverage: lines 89.55%, methods 80.70%,
classes 64.78%.

`tooling-runner-image` failed one `ProcessRunnerTest` case: the child fixture for a
thread-group leader that exits first called `pcntl_signal`, and the tooling image does
not load pcntl. Since `0d2b552d9` the child ignores SIGTERM through libc's `signal()`
over FFI. GitHub run 49066286906 on `0d2b552d9` passed every job. It took 41.9 min
from the first job's start to the end of `build-and-push`, and 49.1 min from its
creation, 7 min of it queued. `build` took 7.2 min, the shards 15.3, 29.9 and
26.4 min, `quality-gate` 3.1 min and `build-and-push` 1.6 min. "Confirm the production
image" passed on GitHub's daemon. `master` had moved during the run, so the head check
skipped the `latest` move and the baseline store.

The "Free host disk on GitHub" steps took 1.4 to 3.4 min per job in run 49063154645;
afterwards `quality-gate`'s 145 GB disk had 110 GB available. Since `9b2770f51` they
delete the hosted toolchains only when `df` reports less than 40 GiB available. In run
49071018087 on `9b2770f51`, `build` and `production-image` reported 83 GB available of
145 GB and deleted nothing. All 16 cleanup steps took at most 1 s, and no job ran out
of disk. Its jobs ran 34.3 min from the first start to the end of
`quality-gate`, after 41 min queued. Three jobs failed on tests:

- `backend-shard (1, ordinary,native)`: the native lane failed
  `LeasedWorkerRuntimeTest::testUnconfirmedRenewalIsRetriedWithinTheConfirmedDeadline`
  (database-error-once case), "Runtime did not reach the expected state within five
  seconds", beside the ordinary lane's four processes.
- `backend-shard (2, stack-1,stack-2)`: `PartyLiveRoomWiringTest` asserted the order of
  member events sent to two sockets. Reported to the watch-party session, which fixed it
  in `1796c5583`.
- `worker-chromium`: the independent web and worker media ownership drill timed out
  with "Timed out waiting for native pause to commit".

`cf941bdfd` runs the backend as six shards with `BAANDER_TEST_PROCESSES=8`:
`ordinary`, `native`, `stack-1,stack-2`, `stack-3,stack-4`, `stack-5,stack-6` and
`stack-7,stack-8`. Each stack shard still runs two lanes on its own runner, each lane
with about half the files it held with four workers; the native lane's process and
timing tests get a runner of their own.

GitHub run 49084019310 on `2041dd3d8`, the first with six shards, passed every job. It
took 29.1 min from the first job's start to the end of `build-and-push`, and 51.5 min
from its creation, 22.4 min of it queued. `build` took 5.1 min. The shards took 7.0 min
(`ordinary`), 10.9 min (`native`), 13.6, 12.5, 15.9 and 17.2 min (the four stack
pairs), against 28.5 and 29.9 min for the slowest of three shards in the earlier runs.
`quality-gate` merged them in 2.5 min ("Backend merge exit 0; slowest shard 889.4s";
lines 89.59%, methods 80.79%, classes 64.91%). The backend path ended 25.0 min after
the first job's start. `build-and-push` then waited for `registry-container-quality`,
now the longest job at 27.4 min; `production-image` took 22.0 min and
`tooling-regressions` 20.8 min. `master` had moved, so the head check skipped the
`latest` move and the baseline store.

The local coverage reference for run 49063154645 hit two races in tests, both fixed:

- `5961639a3`: `StreamedResponseProcessorTest` cut a ranged file response right after
  the stream registered, before curl had any body bytes, so curl exited 52 instead of
  18. The test now waits for the first body bytes. Beside 24 busy loops in the CI
  container, the old test failed 30 of 30 runs and the new one passed 30 of 30.
- `b48e2d8b2`: the eviction rebuild case of `AudioRenditionCacheTest` opened the cache
  with a 10 ms start wait, which a loaded host can spend before the second poll finds
  the rebuilt generation. It now waits up to 5 s. With a 20 ms delay added to the
  test's reset callback, the old test failed both data cases with "the encode did not
  start in time" and the new one passed (2 tests, 16 assertions); the delay is not
  committed.

The coverage comparison for run 49063154645 passes on the test identities and finds two
covered lines that depend on chance. A local merged run of `d6b0bad53` with the same
seed, 56585, and eight workers ran the same 18,346 test identities in 1,623 files as
the CI run's three shards. `scripts/compare-backend-runs.php` found the same 80,415
executable statements, 3,366 files, 2,817 classes and 13,557 methods. The covered sets
differed in exactly two lines, `src/Library/Application/Service/LibraryLookup.php`
lines 46 and 47, which only the CI run covered: the `catch` that returns `null` when an
identifier is neither a known public ID nor a valid slug. Three tests reach it only by
chance. They request a library by a random public ID, and a public ID draws 21
characters from `[0-9a-zA-Z_-]`, which fails the slug pattern only when it holds an
underscore or a leading, trailing or doubled hyphen. In CI those tests were
`LibraryAdministrationTest::testLibraryErrorsAreReportedInTheUsersLanguageElseTheAcceptLanguageElseEnglish`,
`CatalogReadFirewallTest::testMembershipRevocationImmediatelyHidesCatalogAndLibraryReads`
and `ApiLanguageTest::testInterleavedRequestsOfADanishAndAThaiUserEachGetTheirOwnLanguage`.
Since `f15bf891b` a unit case in `LibraryLookupTest` covers both lines in every run.

The local reference took four attempts on this 16-core host, each lost to one test under
load: the range cut and the eviction start wait above, then
`WorkerDeploymentLeaseTest::testRenewalCannotResurrectLeaseThatExpiresWhileWaitingForUnchangedRow`
with the PostgreSQL lock timeout (`SQLSTATE[55P03]`, with the 5 s lock timeout of
`28a31d3eb`), then `LogAgentTest::testDockerInventoryFramesReplayAndOwnerAdmission`
with "Final Docker collection has more history to collect". The merged reference
combines the native lane (586.6 s), the ordinary lane alone (143.0 s), seven stack lanes
from eight single-lane shards run side by side and stack-1 run once more alone, all
under one run id; `scripts/merge-backend-shards.php` exited 0.

Verification:

- `0d2b552d9`: the old child without pcntl failed with "Call to undefined function
  pcntl_signal()"; the new child exited 0 and ignored SIGTERM. `ProcessRunnerTest` OK
  (29 tests, 136 assertions), with and without pcntl loaded. Tooling PHPStan: no
  errors; `check:tooling-format`: 0 of 592 files to fix; `check:imports`: 0 of 6,057.
- `9b2770f51`: `PublicationWorkflowTest` OK (139 tests, 5,520 assertions); against the
  previous `ci.yaml` its cleanup test failed with "build keeps the toolchains at 40 GiB
  free". It runs each job's cleanup script against a fake `df` and `find`: 40 GiB
  available keeps the toolchains, one KiB less deletes, a non-numeric value deletes.
  The real script under the CI image's `/bin/sh` printed "At least 40 GiB free; nothing
  deleted." `ce-code-review` (lite): ready to merge, one P3 comment fix applied.
- `5961639a3`: beside 24 busy loops, the old test failed 30 of 30 runs ("Failed
  asserting that 52 is identical to 18") and the new one passed 30 of 30; unloaded, OK
  (5 tests, 54 assertions).
- `cf941bdfd`: `PublicationWorkflowTest` OK (139 tests, 5,583 assertions). With eight
  workers and only the old three shards, the shard coverage test failed (Tests: 1,
  Assertions: 8, Failures: 1). `PythonBoundaryTest` OK (8 tests).
- `b48e2d8b2`: with a 20 ms sleep added to the reset callback, the old test failed both
  data cases and the new one passed; the file passed without the sleep (23 tests, 79
  assertions).
- `f15bf891b`: `LibraryLookupTest` OK (6 tests, 14 assertions), with `LibraryLookup`
  at 10 of 10 lines; without the new case the file covers 8 of 10.
- `make phpstan` on every changed test file: no errors; `check:imports`: 0 of 6,093
  files to fix.
- Not measured: the six-shard layout on Forgejo, whose runs this session cannot read.

Open:

- `WorkerDeploymentLeaseTest`'s lock timeout failed once in the local reference with
  ten lanes and their database stacks on one host, and passed when its lane ran again.
- `LogAgentTest::testDockerInventoryFramesReplayAndOwnerAdmission` failed once there too,
  with "Final Docker collection has more history to collect". Resolved by
  `96a314ce7`: the final collection drains 140 backlog records of 128 KiB, about
  18 MB, through the normalizer and the full-text index, and that CPU-bound drain
  outlasted the test's 10 s deadline. Timed in the CI image, reading took 0.01 to 0.16 s
  per window and handling the records 1.0 to 1.6 s. The drain took 3.7 to 18.9 s
  without added load and 39.3 and 51.6 s beside 48 busy loops on this 16-core host. With
  those loops the old test failed 20 of 20 runs; the deadline is now 120 s.
- In run 49071018087, `LeasedWorkerRuntimeTest`'s database-error-once case failed in
  the native lane, and the `worker-chromium` media ownership drill timed out waiting
  for a native pause to commit. Neither has been reproduced: the leased runtime case
  passed 10 of 10 runs beside 48 busy loops on this host. Since `cf941bdfd` the native
  lane no longer shares a runner with the ordinary lane.

## One-gigabyte worker footprint, 2026-12-10

The [one-gigabyte worker footprint plan](docs/plans/2026-12-08-1727-fix-one-gigabyte-worker-footprint-plan.md)
works on branch `fix/one-gigabyte-worker-footprint`. Its first four units
reached master at `134de63d6`:

| Unit | Commit | Change |
| --- | --- | --- |
| U1 | `573a2b974` | A one-shot step compiles the Symfony container once per start into the deployment's `kernel-cache` volume; web and both worker units mount it, and the kernel refuses a cache built for another application build. |
| U2, U3 | `bb89449a9`, `e7cb90d52` | The supervisor (`bin/worker-supervisor.php`) and the autoscaler boot without the kernel; a role that exits 0 with no descendants restarts instead of draining its unit. |
| U3b | `eb140b230` | A retirement drain exits 0 with cause `retirement_requested`; the lease helper answers `retiring` for a boot whose retirement was requested. Owner decision, 2026-12-10. |
| Plan | `a14bfb1c8` | The owner's three cuts for the 1 GB layout (no autoscaler at a fixed consumer count, one consumer for both queues, media inside `control-loops`) and four fixes from the plan's review. |
| Fix | `134de63d6` | The faked IPC volume in `DockerDeploymentCreateTest` and `RegisteredDeploymentStartTest` reports its tmpfs options; on master `90dbac6fb` those two classes failed 14 tests on the IPC check. |

Each commit message lists its own checks. Run today in the CI image
`baander-app:ci-1gb-e7cb90d52`:

- The backend validation on `e7cb90d52` plus the U3b changes as they stood
  at 17:12 (`eb140b230` was committed at 17:24): ordinary lane OK (11,469
  tests), native lane OK (1,047), and the two stack lanes 2,604 and 2,511
  tests with 14 failures and errors, all in the two test classes the fix
  commit repairs.
- With the fix, on `134de63d6`'s tree: OK (39 tests, 397 assertions) and
  OK (14 tests, 219 assertions).
- `WorkerLeaseAgentTest` on `a14bfb1c8`: OK (17 tests, 109 assertions).

The worker-command drill (`scripts/test-worker-command-container.sh`) passed
on `134de63d6` (18:46-18:53, exit 0): topology rejection, supervisor claim,
projection, transport handoff, pre-XACK crash recovery, replay and lifecycle.
Its lifecycle step runs the new `retire` scenario beside `scheduler`, `term`
and `expiry`; there both units exit 0 with `retirement_requested`. The
container retirement drill (`scripts/test-worker-retirement-container.sh`)
also passed on `134de63d6` (19:00, exit 0): wrong-owner and restart-policy
rejection, and retirement of a running deployment with restart prevention.

`e605f883b` (every worker child carries `BAANDER_WORKER_ROLES`) reached
master after `WorkerRolesTest` and `WorkerSupervisorRunnerTest` passed on the
host (24 tests, 202 assertions), with PHPStan and the import check clean on
its six files.

### U8 step 1: the worker pair after U1-U3b

Images `baander-{app,worker,operator}:qualify-eb140b230`, guests on Debian 12
with kernel 6.1 and no swap.

The 1 GB leg (1,024 MiB guest) still fails `start`: worker readiness was not
confirmed. The operator reported "Worker lease is not active and unexpired",
and the control unit's cause was `management_failed`, raised when the peer
heartbeat had been silent for 6 s. Host memory in use peaked at 1,004,969,984
bytes, memory pressure at 51.98 (`some`) and 44.6 (`full`), and available
memory fell to 1 MiB in one sample. Nothing was OOM-killed during `start`;
during the following `stop --cleanup`, three PHP processes with
`oom_score_adj` 900 and one root PHP process holding 444 MiB of anonymous
memory were. Without the worker pair the services held 316 MiB PSS: web 102,
PostgreSQL 151, log agent 41, pooler 8, Redis 8, gateway 4, proxy 2.

The 4 GB guest started on the same images. The idle worker pair, sampled
after `start` and again 120 s later with the same result:

| Unit | Process | PSS (MiB) |
| --- | --- | --- |
| control | supervisor | 39 |
| control | relay | 62 |
| control | scheduler | 50 |
| control | media | 54 |
| control | autoscaler | 37 |
| control | total | 245 |
| execution | supervisor | 38 |
| execution | native | 37 |
| execution | async consumer | 105 |
| execution | scheduled consumer | 91 |
| execution | total | 272 |

The pair holds 517 MiB, 217 MiB above the plan's allowance of about 300 MiB.
Each supervisor dropped from 228 MiB, measured on the persistent instance at
`4ec20fca0`, to 38-39 MiB. An estimate from these figures, not a measurement:
removing the autoscaler saves 37 MiB, folding the scheduled consumer saves up
to 91, and one `control-loops` process in place of the relay, scheduler and
media (166 MiB together) saves about 100, which would bring the pair near
290 MiB. U8 measures the result.

The first `stop --cleanup` of the 4 GB run failed with "Unknown image deployment
worker layout.": the harness ran from a checkout that held uncommitted U4 code,
which requires a field this run's stored image profile lacks. The cleanup was
rerun from a worktree at `a14bfb1c8` and succeeded.

### Guests on Debian 13

The three qualification guests moved in place from Debian 12 to Debian 13
(kernel 6.12.121, Docker 29.10.1); `memory.swap.peak` now exists. The guests
reach the internet only through the host, so apt ran through a reverse SOCKS
tunnel over SSH.

**The 4 and 16 GB baselines on Debian 13, 2026-12-10.** The first attempt
(18:57, images `e217e6edf`, harness `2dec74c7d`) completed `start` in 48 min
at both sizes, against 46 min on 8 December, but both playback scenarios
failed at once: the harness worktree had no `node_modules`, so the browser
driver could not load `playwright-core`. The rerun, with the main checkout's
`node_modules` linked in (lockfiles identical at `2dec74c7d`), returned 0 at
every step at both sizes: `start` (46 min, 19:56-20:42), `original-overlap`,
`fresh-copy-overlap`, `stop --cleanup`, `report` and the fixture's
`stop --cleanup`. In both playback scenarios two players ran for 1,800 s and
the browser summary reads `passed`; no container was OOM-killed and swap did
not grow. Kernel `memory.peak` per container over the run, in MiB, 4 GB /
16 GB, with 8 December in parentheses: web 1,251 (1,310) / 1,464 (1,449),
PostgreSQL 507 (470) / 548 (601), Redis 28 (36) / 26 (33), gateway 10 (11) /
7 (9), control unit 665 (684) / 674 (674), execution unit 711 (775) / 653
(647). Host memory in use peaked at 2,664 and 3,231 (2,638 and 3,151),
leaving at least 1,258 and 12,768 available. Memory pressure (`some`,
avg10) peaked at 0.77 and 0.80 during the cold start (2.32 and 1.39), and at
0.18-0.32 and 0 under playback (1.26-1.28 and 0).

Every run report still reads `failed`, now with two evidence failures in
each scenario at both sizes instead of six; none is a workload failure.
Kernel 6.12 has `memory.swap.peak`, which removes the four failures its
absence caused, and the `--cleanup` stop sets `fixturesRemoved`. The two
left:

- **Required telemetry is missing.** 3.6-4.7 % of samples list a
  `process:<pid>/exe` entry as missing (4 GB: 114 of 2,764 in the cold
  start, 94 of 2,043 and 95 of 2,056 under playback; 16 GB: 104 of 2,753,
  73 of 2,041 and 96 of 2,049).
- **Shutdown evidence.** `normalExit` is false: on `stop` the 4 GB control
  unit exited 1 in the second the execution unit took SIGTERM and exited 0;
  at 16 GB both worker units exited 1; the log agent exited 255 at both
  sizes.

Causes, found on 2026-12-11. The missing entries are runc init processes.
The 16 GB guest's kernel log holds 38 denials of the observer's reads
between 20:00 and 20:10 on 2026-12-10, each `apparmor="DENIED"
operation="ptrace" profile="docker-default"` with `peer="runc"`, so
`a488d3dd9` runs the observer unconfined. In the 16 GB U8 rerun on that
harness, none of the first 2,004 samples listed a missing entry. U3b's
retirement drain removes the worker units' status 1. The log agent's 255 is
plan unit U3c, fixed in `b1cfa33f7`.

**The U8 legs on images `b1cfa33f7`, 2026-12-11.** The images and the
harness are built from the same commit on `feat/u5-integration`, which holds
every unit of the one-gigabyte plan so far.

At 1 GB `start` failed twice: the leg itself (09:59-10:03 CET) and a
measurement run that repeated it (10:13-10:18). Nothing was OOM-killed and
the log agent survived both. In the leg, available memory fell from about
260 MiB to 0 within 12 s of the worker pair's start and memory pressure
(`full`, avg10) peaked at 41.8. PostgreSQL then ended transactions on
`transaction_timeout`, the execution unit stopped on `authority_lost`, and
readiness was never confirmed. The measurement worker sampled every process
every 0.5 s (its figures, not rerun): the worker pair held about 214 MiB PSS,
under the plan's 290 MiB estimate. Within 3 s three short-lived PHP
processes added about 121 MiB on top of it: the operator's readiness
container, the web image's health check and the readiness `docker exec` into
the control unit. The shortfall at the low point was about 105-120 MiB, of
which the harness observer held about 42. The plan's stop condition applied;
the owner chose five further levers, which the plan amendment states:
readiness without PHP spawns, trimmed PHP heaps, the web health check over
HTTP, a check of PostgreSQL's backend memory, and the log agent without
OPcache.

At 4 and 16 GB `start` passed, and the cold-start report reads `passed` at
both sizes, the first passing qualification reports on Debian 13: no sample
lists missing telemetry and every container exited normally at stop. Kernel
`memory.peak` per container over the cold start, in MiB, 4 GB / 16 GB, with
10 December in parentheses: web 999 (1,251) / 1,058 (1,464), PostgreSQL 472
(507) / 478 (548), Redis 28 (28) / 26 (26), gateway 6 (10) / 7 (7), control
unit 240 (665) / 240 (674), execution unit 501 (711) / 323 (653). Host memory
in use peaked at 1,769 and 1,949 (2,664 and 3,231); memory pressure (`some`,
avg10) at 0.48 and 0.66 (0.77 and 0.80). Both playback scenarios failed at
both sizes before any playback: the browser driver met a blank page where
the login form should be and timed out after 180 s, and `fresh-copy-overlap`
then refused to start.

**The 4 and 16 GB legs on images `344bef533`, 2026-12-11.** The blank page
had one cause: the `b1cfa33f7` images carried no web frontend. They were
built from a clean worktree without building `ui/web`, and the application
image copies the compiled frontend from `public/` and compiles none, so
every page served an empty shell that loaded no script. The 10 December
baseline image had a frontend only because its build context held a stale
one. `6bb3090e2` makes `prepare` refuse an application image without a
complete frontend build. `344bef533` builds the frontend in the CI job that
publishes the production image, which had the same gap. The `344bef533`
images were built after a fresh `yarn install --immutable` and build in the
source worktree.

Both legs passed (12:10-14:09 CET). At each size the cold start,
`original-overlap` and `fresh-copy-overlap`, each with two players, read
`passed` with no failures and no OOM kill. Kernel `memory.peak` per
container over the whole leg, in MiB, 4 GB / 16 GB: web 952 / 1,226,
PostgreSQL 538 / 592, control unit 428 / 394, execution unit 620 / 422,
observer 60 / 60, Redis 27 / 28, gateway 9 / 10. The control and execution
peaks came in `fresh-copy-overlap`; at the end of the cold start the
control unit read 240 / 240 and the execution unit 522 / 324. Host memory
in use peaked in `fresh-copy-overlap` at 2,107 of 3,921 MiB and 3,029 of
15,999 MiB; the lowest available memory was 1,814 and 12,971 MiB.

Earlier the same day, on images `246150b71`: the 16 GB `start` failed when a
library's generated public ID began with a dash and the console read it as
an option (`34c0113c1` puts positional arguments after `--`), and the 4 GB
`start` failed when one harness `docker compose exec` probe hung for 15 s,
once in 193 polls, while PostgreSQL and Redis logged nothing unusual.

### The five 1 GB levers, U9-U14, 2026-12-11

The owner chose five levers for the 1 GB layout on 2026-12-11 (plan units
U9-U14). The plan's three open decisions, OD1-OD3, were taken as Option A
each under the owner's delegation and await the owner's review.

| Unit | Commit | Change |
| --- | --- | --- |
| U12 | `1340fb4d6` | A preset's migrations connect to PostgreSQL directly; the application keeps the pooler. |
| U9 | `0fe0359b9` | Readiness comes from each supervisor's own record under `/run/baander-worker/<boot id>/`, read with `docker container cp`, instead of a PHP process started in each unit. |
| U14 | `a55e412cf` | The qualification observer records each process's PSS, parent and command every 0.5 s and polls maintenance without starting PHP; each run receipt lists the statements PostgreSQL compiled with JIT. |
| Drill | `e34056f4c`, `400c1931e` | The autoscaling sampler accepts the 565 s run the drill asks for; the verifier runs with 512M. |
| U13, U11 | `e398bdfab` | Generated role inis load only the extensions each kernel-free process needs; web's health check is an HTTP request instead of a console command. |
| U10 | `3568ccd37` | The supervisors, the native manager, the autoscaler and the lease agent start from their role inis; resident processes collect cycles and release the allocator's caches after bootstrap. |
| Simplify | `d205a3b3e` | ce-simplify-code pass over U9-U14. |
| Review | `eed2492b3` | One readiness record layout, `Baander\Core\WorkerReadinessFile`; rejection tests; an interrupted readiness wait ends instead of polling on; role inis regenerated in the dev, ci and dev-runtime stages. |
| Harness | `cddbfdea4` | The browser driver ends its measurement window on the samples' own clock. |
| Policy | `903c553a1` | The tooling source policy passes: an exception for the role-list read, and the autoscaler fixture resolves its path through `ApplicationLayout`. |
| CI | `e86823467` | The last `.reli` references go; `scripts/test-docker-context.sh` passes again. |

Each commit message lists its checks. On `cddbfdea4`'s tree: `make
phpstan` on the branch's 31 changed application files and the full
tooling PHPStan with no errors; `composer check:imports` 0 of 5,797 files
and `check:tooling-format` 0 of 589 fixable. The tooling source policy
reported two findings there, which `903c553a1` fixes (exit 0). Package
tests: `baander-core` OK (82 tests), `baander-deployment` OK (198),
`baander-dev-ci` OK (165), `baander-dev-environment` OK (380, 6 skipped),
`baander-images` OK (101); `baander-dev-qualification` had one failure,
under host load and with its name not kept, and passed on `903c553a1`
(640 tests, 2 skipped). Backend lanes in `baander-app:u10-ci` over the
changed backend tests: ordinary OK (1,142 tests), native OK (228), stack-1
OK (19), stack-2 OK (19).

**The 4 and 16 GB legs on images `cddbfdea4`, 17:37-19:38 CET.** Both
passed. At each size the cold start, `original-overlap` and
`fresh-copy-overlap`, each with two players, read `passed` with no
failures and no OOM kill. Kernel `memory.peak` per container over the
whole leg, in MiB, 4 GB / 16 GB: web 1,365 / 1,202, PostgreSQL 501 / 566,
control unit 377 / 379, execution unit 391 / 396, observer 17 / 18, Redis
28 / 27, gateway 8 / 8. At the end of the cold start the control unit read
223 / 223 and the execution unit 304 / 297. Host memory in use peaked in
`fresh-copy-overlap` at 1,969 of 3,921 MiB and 3,061 of 15,999 MiB; the
lowest available memory was 1,952 and 12,938 MiB. `pg_stat_statements`
listed no statement with `jit_functions > 0` in any of the six runs, so
U12 leaves JIT as it is.

Against the `344bef533` legs, at the end of the cold start (median of the
last 120 samples), the worker pair's summed process RSS fell from 334 to
310 MiB in the control unit and from 398 to 350 MiB in the execution unit
at 4 GB, and from 333 to 310 and 396 to 350 MiB at 16 GB. The `344bef533`
runs recorded no PSS or command line per process, so the comparison is RSS
per unit. The 4 GB web unit's `memory.current` read 1,141 MiB against 593
while its processes' RSS stayed at 328 against 327: the difference is page
cache.

An earlier pair of legs on images `3568ccd37` (U9-U14 before the review
fixes) passed at 16 GB. At 4 GB, `fresh-copy-overlap` failed only on
`incomplete-measurement-window`: both slots measured 1,799.9997 s of a
1,800 s window while every playback check passed. A Node timer fired just
before its target and ended the window early; `cddbfdea4` fixes the driver.

**The 1 GB leg on images `3568ccd37`, 15:32-16:34 CET.** `start` did not
finish. The worker pair's containers started at 15:39:04 and both exited
with status 1 at 15:39:38, neither OOM-killed. The execution unit's
supervisor stopped on "Worker peer heartbeat lost"
(`WorkerPeerHandshake.php:117`) and the control unit's on "Worker peer is
draining" (`:120`). The observer's raw stream shows why the heartbeat went
stale. Before the pair started the guest had about 285 MiB available.
While its containers started (15:39:04-15:39:29) that fell to 56-97 MiB;
the pair's five processes held about 190 MiB PSS. At 15:39:30 the harness's
`app:user:create` console process started (54-64 MiB PSS). The observer
then missed samples for 3.8 s, and at 15:39:36 available memory read 6 MiB
with `full` memory pressure at 33.61 (avg10). The outbox stayed at 408
pending messages for the rest of the run; `start` was stopped at 16:33 and
both `stop --cleanup` steps returned 0. The report has no processed
samples, since `start` never finished; these figures come from the run's
`host-raw.jsonl`.

At the 15:39:36 sample the processes held 706 MiB PSS in all. The largest:
dockerd 82, containerd 46, the web unit's three `app:serve` processes 108
and the console 56, `control-loops` 55, the execution unit's consumer 54,
the two supervisors 29 each, three PostgreSQL backends 90, the log agent
21. The pair now fits the plan's allowance of about 300 MiB; what runs
beside it does not fit in 1 GB.

**The autoscaling drill.** It last passed on `400c1931e` (U9, U12-U14), in
both layouts: split in 1,708 s and compact in 1,677 s, exit 0 each. The
speedups over one consumer, for the two compared runs, were 1.74 and 1.72
at two consumers and 2.50 and 2.45 at four in the split layout, and 1.78
and 1.78, and 2.60 and 2.60 in the compact layout, against minimums of
1.15 and 1.4. A run on `e86823467`, which adds U10 and the review fixes,
was stopped at 19:52 in its split layout so that the branch could land
sooner, by the owner's choice, and reran after the push (19:54-20:50 CET):
split exited 0 after 1,695 s and compact after 1,693 s, with speedups of
1.74 and 1.74 at two consumers and 2.40 and 2.50 at four in the split
layout, and 1.79 and 1.79, and 2.63 and 2.64 in the compact layout.

**The 1 GB claim, withdrawn.** The round planned at 20:00 (U15-U18 in
`acb713d24`) concluded from the `3568ccd37` samples that web's process
count, PostgreSQL's server connections and HTTP provisioning cannot
plausibly carry the whole 1 GB leg: about 26 MiB of growth room at best,
against about 165 MiB more PostgreSQL memory during maintenance at the
4 GB figures, with Docker's daemons and shims at 184.6 MiB outside
Baander's control. At about 20:50 the owner withdrew the 1 GB claim
(OD7 Option A): the 1 and 2 GB starting points stay as unqualified
examples, no size below 4 GB carries a claim, and the Raspberry Pi 3 B+
claim of the preset-ladder plan lapses. U15, U17 and U18 do not start;
U16, the harness provisioning over HTTP, proceeds for the 4 and 16 GB
legs.

**The lease agent's late reply.** By the owner's choice at about 20:00
(11 December), `LeaseAgentProcess::poll` now counts a helper reply that
finished before its deadline but was first polled after it, as when the
supervisor's loop stalls; only a helper still running at the deadline is
stopped and read as a timeout. `LeaseAuthority` dates a grant from the
request's start, so a late poll cannot extend authority. This reverses
the rule `WorkerLeaseAgentTest` pinned since `c8bdedeeb`. Checks on
`8e76def62` plus the change, before the merge of `origin/master` (web
and plan files only): `make phpstan` on the three files OK; import
check 0 of 3; backend lanes on `tests/Unit/Shared/Infrastructure/Worker/`
and `WorkerLeaseAgentTest` in a CI image built from the branch: ordinary
OK (826 tests, 5992 assertions), native OK (94, 369), stack-1 OK (18,
111), with both new tests among them.

**U16, the harness provisions over HTTP.** The qualification harness runs
only the operator's two bootstrap consoles in web (`app:auth:setup-clients`,
and `app:user:create --role super-admin` with the password on stdin), then
signs in with DPoP and creates the fixture accounts, libraries and grants and
requests the scans and the metadata sync through the admin API (OD4 Option
A). The cold start waits for catalog ingestion and signs in again before the
sync; a scenario requests the scans and the sync together before its players
start, and the recovery outage follows the players' readiness, so it meets
queued scan, ingestion and metadata work, as the console path's did (owner's
choice on 11 December, after the review). HTTPS origins are checked against the
invoking machine's system trust store, with no certificate authority setting
(owner's choice, the same day). A ce-code-review (correctness, security, testing,
maintainability, reliability, project standards) found no P0 or P1; its
ordering-test gap, the access token outliving the ingestion wait, the
null-CA TLS path and two smaller tests were fixed. Checks on the branch:
QualificationMaintenancePollTest OK (5 tests, 53 assertions),
QualificationApplicationTest OK (18, 285), DevelopmentAcceptanceTest OK (9,
2041), tooling PHPStan OK, source policy exit 0, tooling format 0 of 589,
imports 0 of 5797; the whole package suite before the fixes OK (648 tests, 2
skipped), and after them, as the implementing worker reported, OK (653, 2
skipped). The worker's live check against a preview signed in and ran each
admin request with the expected answers.

U16 also broke `composer check:tooling-architecture`, which I did not run on
it: the qualification fixtures' `Application` and `Qualification` depended on
`Acceptance\MediaClient`, six violations. `MediaClient` now lives in the
shared fixtures layer as `Fixtures\MediaClient`, which the qualification
fixtures may use, and `Acceptance` may depend on that layer.

**The 4 and 16 GB legs on images `bb3865d4e`, 23:13-01:18 CET (11-12
December).** The first legs with the harness provisioning over HTTP; both
passed. At each size the cold start, `original-overlap` and
`fresh-copy-overlap`, each with two players, read `passed` with no failures
and no OOM kill. Every receipt records the scan and metadata requests through
the admin API: 5 metadata jobs dispatched (3 libraries plus the artist and
person syncs) and 3 library syncs found finished; no receipt carries a
console's exit. Kernel `memory.peak` per container over the whole leg, in
MiB, 4 GB / 16 GB: execution unit 1,239 / 1,217, PostgreSQL 518 / 554, control
unit 389 / 377, web 349 / 362, observer 18 / 18, Redis 28 / 28, gateway 10 /
7. Host memory in use peaked in `fresh-copy-overlap` at 2,014 of 3,921 MiB and
3,034 of 15,999 MiB; the lowest available memory was 1,907 and 12,966 MiB.
`pg_stat_statements` listed no statement with `jit_functions > 0` in any of
the six runs.

Against the `cddbfdea4` legs, the largest container moved from web (1,365 /
1,202 MiB) to the execution unit, but not its process memory. In the 4 GB
runs the execution unit's processes' summed PSS peaked at 284-330 MiB, as on
`cddbfdea4` (287-330), while its `memory.current` peaked at 1,203-1,227
against 303-390; web's peaked at 212-339 against 1,198-1,301. The scan now
runs as queued work in the worker pair instead of inside web's
`app:library:scan` console, so the cache from reading the media files is
charged to the execution unit; the cgroups' file counters were not sampled,
so that reading is inferred from the PSS. At
the end of the cold start (median of the last 120 samples) the worker pair's
summed RSS read 310 MiB in the control unit and 351 MiB in the execution unit
at both sizes, against 310 and 350. Host memory in use peaked 45-81 MiB higher
at 4 GB and between 27 MiB lower and 76 MiB higher at 16 GB.

**The shared development gateway reaches Docker through the caller's
target.** `Gateway::configure` saves the configuring instance's Docker target
in the gateway's record, including that instance's transport snapshot
directory; when that instance was removed, its snapshot went with its state
and every later route change and gateway start refused with "Docker transport
snapshot is missing". On 12 December the record named the snapshot of a
removed preview, so `make preview-remove` failed for the U16 preview. The
gateway now builds its client from the calling instance's target, after
checking that it reaches the same daemon; the record serves only that check.
`Gateway::start` takes the instance for the same reason. Checks: the new
`DevelopmentHostTest` case failed before the change with that message and
passes after it; `DevelopmentHostTest` OK (15 tests, 47 assertions); the
whole `baander-dev-environment` package OK (381 tests, 1927 assertions, 6
skipped) before a final test-only pipe rewrite; tooling PHPStan OK;
php-cs-fixer 0 of 3; `check:imports` 0 of 5801. Not verified end to end: the
U16 preview's state, volumes and route were already gone when the fixed
`preview-remove` ran.

**PHP dependencies, full update within the constraints.** The scheduled
advisory check failed on `guzzlehttp/guzzle` 8.6.0 (GHSA-q8xj-qg45-4pvq,
response header lines misread as separate headers, fixed in 8.6.4). A full
update inside the existing constraints moved 84 root lock entries and added 4,
with no major version and no constraint change: guzzle to 8.7.0, 43 Symfony
components to 8.1.14, PHPStan 2.3.7 to 2.4.0, PHPUnit 13.4.8 to 13.5.2,
php-code-coverage 14.6.1, swagger-php 7.15.0, monolog 3.13.0, monolog-bundle
4.1.0, webmozart/assert 2.6.0 and web-token/jwt-library 4.3.1 among them; the
scripts lock moved `league/commonmark` to 2.10.12 and the TSDuck lock four
development packages. Before it, `composer audit --locked` on the root lock
listed 20 advisories against 6 packages, all of which moved. Both Composer
patches still apply. Symfony's Redis transport now defaults its `serializer`
option to none instead of PHP; Baander does not set it, so messages a
development Redis queued before the update do not decode after it.

The new tools needed code changes: PHPStan 2.4.0 proves five null checks
redundant (removed), misreads a loop in a test fixture, a test loop and a mock property (rewritten),
and runs out of memory on a `max()` in the qualification configuration check
(rewritten as two comparisons); PHPUnit 13.5 deprecates `--random-order-seed`,
so the backend runner and its guide take `--random-seed`, the name the runner
passes through; php-code-coverage 14.6's driver needs `granularity()` in two
test doubles; swagger-php deprecated `OperationIdTemplates`, whose work
`OperationIds` now does. `config/reference.php` is regenerated.

Checks on the updated tree, run by the lead after its rebase onto
`82df0304f`: the advisory check in the updated CI image exit 0 (no advisory on
any owned lock); `check:tooling-architecture` and the application Deptrac 0
violations; tooling PHPStan OK; `check:imports` 0 of 5801;
`check:tooling-format` 0 of 589; QualificationTest OK (44 tests, 193
assertions), QualificationApplicationTest OK (18, 285),
DevelopmentAcceptanceTest OK (9, 2041), WorkerMediaCostTest OK (12, 53). As
the implementing worker reported, on the tree before that rebase: the whole
application PHPStan OK; `lint:container` OK; the OpenAPI drift check OK; the
Unit suite OK (11,619 tests ordinary, 1,031 native); StaticAnalysisRules OK
(31); twelve Integration and Functional classes on the touched paths OK (79
and 16); the messaging lane OK (178 tests, 2587 assertions). Not run: the whole
Integration and Functional suites, the online full dependency check, and the
PhpStorm pipe-inspection agreement check the coding conventions ask for after
a PHPStan upgrade (PhpStorm was not reachable).

The messaging lane had exited 1 since `8e0c41a07`: two Redis Messenger tests
skip without `REDIS_TEST_ADMIN_DSN`, which the lane's fixture never set, and
the lane fails on skipped tests; the fixture now sets it, as the worker found
and fixed.

Open, found by that worker and not caused by the update: `BuildInputsTest`
fails on the unpinned `nginx:stable-alpine` and `redis:7-alpine` defaults from
`90dbac6fb`, and `check-php-dependencies.php --local-only` reports them with
two swoole-bundle fork-source mismatches; `DevelopmentBrowserCleanupTest`
fails only under `check-backend-container.php`'s `docker exec` (the directory
permits writes by another user) and passes under `docker run`. The
`php-dependencies.md` table of stable-release blockers (2026-11-24) is stale:
monolog, webmozart/assert and monolog-bundle moved once `4ad22dd15` removed
the profiler that held them.

Open:

- GitHub's Public website job fails one font-stability test, 390 px on
  `/features/console/` (lines in the fallback faces differ from Geist), in runs on
  `1f46277b1` and `6e31f9995`. Frontend CI on `1f46277b1` failed one timing
  assertion, `tests/e2e/audio-graph/playback.spec.ts:91` (paused at 1.32 s against
  1.25 ± 0.05).
- `stop --cleanup` leaves each run's `docker-proxy`, `log-index`, `logs`,
  `postgres-socket` and `kernel-cache` volumes in the guest: it removes only
  the configuration's volume list and the configuration volumes.
- `WebWorkflowTest::testFailedContainerStartCleansOnlyOwnedResourcesAndRetainsFailureStatus`
  fails when `DOCKER_HOST` is set in the environment and passes without it.
- Every managed preset writes the default autoscaling profile (minimum and
  maximum 1; `ImageProfile`'s in-image program), so preset deployments run
  one ordinary consumer at every size and `ordinaryConsumers` (2-4 from
  8 GB) only caps the count. Owner, 2026-12-10: keep 1/1 in the footprint
  plan so the 4 and 16 GB legs stay comparable with their baselines, and
  decide separately, with its own measurements, whether the larger presets
  scale from 1 up to `ordinaryConsumers`.
- The 8 December run states (`*-run3-state` at 4 and 16 GB, `1gb-run-state`)
  record the Docker CLI as `/opt/rancher-desktop/resources/resources/linux/bin/docker`,
  which this host no longer has: `stop --cleanup` exits 127 before reaching
  Docker, so those runs' volumes stay in the guests.

## Registry relay images on Debian 13, 2026-12-10

`ec1c3399b` moves the registry relay's API and voter images to the pinned
`debian:trixie-slim` base the backup image has used since 2026-12-02, and drops
the ten bookworm-only entries from the relay's Debian resolution file. The
registry relay is separate from every installation, so the deployment presets
and qualification guests do not include it.

The agent that made the change reported these passing, on its own worktree at
`90dbac6fb` before the rebase: `scripts/test-registry-container.sh`,
`scripts/test-registry-backup.sh`, the registry tooling suite on the host
(82 tests, 1 skipped for the missing clang-tidy-19) and the pin and notice
check (371 components). The committer checked that no bookworm base digest
remains in the tree.

Open: the native registry jobs (release, sanitize, thread, fuzz, nightly), the
full clang-tidy static check and the tooling suite in the CI image have not run
on the trixie base.

## Play history and recommendation input, 2026-12-10

The activity history listed movies the member had loved but never played,
first and counted in its total, because Love creates an activity row with no
play time and the query ordered by `lastPlayedAt DESC`. The history and its
`meta.total` now list played activities only; Love stays stored. The
collaborative-filtering input read `song_id IS NOT NULL OR movie_id IS NOT
NULL AND play_count > 0`, so every song row passed whatever its play count and
a played movie reached it under the key `""`; it now reads played songs only.
This replaces the Codex movies worktrees, whose changes were reviewed and
judged no better than master; their patches are kept outside the repository.

The committer ran the ten activity, recommendation and OpenAPI test files in
the CI image `baander-app:ci-1gb-e7cb90d52`: OK (47 tests, 3,382 assertions) and
OK (66 tests, 389 assertions); PHPStan and the import check were clean on the
eight changed PHP files. The agent that wrote the fix reported each new or
changed test failing before it, the OpenAPI export check, and web typecheck
and lint passing.

## JavaScript dependency update, 2026-12-10

Every in-scope JavaScript project (web and its player package, site, electron,
shared, audio-core) is updated to the newest versions its ranges admit, with
`package.json` ranges unchanged. The agent that made the update reported 24 of
the 147 in-scope Dependabot alerts fixed by the new locks, and each project's
install, tests, lint and builds passing apart from failures that also occur on
master. The committer ran the advisory check (exit 0) and the movie overlay
test (19 passed).

The advisories the current ranges cannot fix have policy exceptions in
`packages/baander-dev-dependencies/resources/javascript-dependencies.json`,
each naming its blocker: three tar advisories (node-gyp 12.4.0,
app-builder-lib 26.18.1, `@mapbox/node-pre-gyp` 2.0.3 and the pins inside
vercel 65.9.0 hold tar 7), one glob advisory (exact pins of `@vercel/nft` and
`@electron/asar`) and three css-what advisories (no svgo release accepts
css-what 8). Owner decision, 2026-12-10.

Open:

- From 2026-12-12 07:56 CET, run `corepack yarn up -R node-gyp` in `ui/web` and
  in `ui/web/packages/baander-player`. node-gyp 13.2.0 accepts tar 8, but the
  three-day Yarn age gate holds it back until then. That removes tar 7 from
  both projects and, by the update agent's count, 44 more alerts; then drop
  `ui/web` and the player package from the tar exceptions. Owner decision,
  2026-12-10.
- `BuildInputsTest::testEveryRepositoryBuildInputIsPinned` fails on master
  since `90dbac6fb`: the image catalog's `presetGateway` (`nginx:stable-alpine`)
  and `presetRedis` (`redis:7-alpine`) entries are not pinned by digest. The
  committer saw the failure in the dependency tooling suite (111 tests, one
  failure); the update agent reported the same failure on clean `cf19409f6`.
  Resolved by `505fa8680` (2026-12-12): both entries are pinned by digest, and the
  tooling suite passed with no failure (2,194 tests, 7 skipped).

## Developer documentation moved into the manual, 2026-12-10

`dev-docs/` is gone. What still describes the code now lives in the developer
guide, `docs-book/part-2-developer-guide/`:

| Former page | Now |
| --- | --- |
| `workflow-packages.md` | [Workflow Tooling](docs-book/part-2-developer-guide/getting-started/workflow-tooling.md); its dependency-checker section merged into [PHP Dependency Maintenance](docs-book/part-2-developer-guide/getting-started/php-dependencies.md#checker-environment-and-budgets) |
| `phpstorm.md`, `xdebug.md` | [PhpStorm and Xdebug](docs-book/part-2-developer-guide/getting-started/phpstorm.md), rewritten against the `dev` image, `docker/dev/` and the preview workflow |
| `context-map.md` | [Context Map](docs-book/part-2-developer-guide/architecture/context-map.md) |
| `architecture.md` | a corrected [technology table](docs-book/part-2-developer-guide/architecture/overview.md#technology-stack) in the overview; its other sections repeated existing pages |
| `worker-runtime-inventory.md` | [Worker Runtime](docs-book/part-2-developer-guide/architecture/worker-runtime.md) for present behaviour; the dated records in [`docs/verification/worker-runtime-history.md`](docs/verification/worker-runtime-history.md) |
| `application-packaged-inventory.md` | [Application Packaged Inventory](docs-book/part-2-developer-guide/contributing/packaged-inventory.md) |
| `getting-started.md`, `feature-pipeline.md`, `agent-skills-audit.md`, `docker/*.ini` | removed: the Quick Start, `AGENTS.md` and `docker/dev/` replace the first, second and last; the skills audit was a finished October record |

Links from the package READMEs, `THIRD_PARTY.md`, the third-party review and the
`documentation-maintainer`, `architecture-review` and `prose-fix` skills follow
the move. Three stale passages next to it are corrected: the workload count in
the messaging test guide (29 workloads and 27 default routes in
`config/packages/messenger.php`), the operator guide's statement that scheduled
console commands run as native children (`BoundedScheduledConsoleExecutor`
starts them with `proc_open` from the scheduler consumer), and a `make exec`
example whose `XDEBUG_MODE=off` prefix `--command-env` would run as the program.

Two worker agents wrote the Worker Runtime and PhpStorm pages from source at
`cf19409f6` and reported every relative link resolving. The committer checked
the workload counts, the restart policy and the `compact` layout description
against source, and the Xdebug facts against the `Dockerfile` and `Makefile`.
The committer ran `php scripts/build-website.php`, which resolves every link and
heading anchor in the book, the prose-fix audit on the moved pages, and
`git diff --check`.

Open, found during the move and not fixed here:

- `WorkerSupervisorRunner::definitions()` does not read `workerLayout`, so a
  `compact` profile starts the `split` children against child ceilings sized for
  `compact`. This is read from code and not run; the one-gigabyte footprint
  plan's U4 adds the compact processes.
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

The owner asked whether Baander is safe against automated attacks and whether its security
can be made fast. This entry measures what each security layer adds to an API request and to
a stream request on master `2aa4f9067`, in both access token modes, HMAC (HS256) and RSA
(RS256). The layers are the access token check, DPoP, the revocation lookup, the rate
limiters and the stream URL signature. No product code changed. The harness ran outside
the repository and was not kept, so this entry copies the numbers in full.

In short, the signature checks cost almost nothing in either mode. An authenticated API
request spends about 2.6 ms of its 4.3 ms median in security work, and about 1.9 ms of that
is seven sequential PostgreSQL reads. Every check can stay, and those reads can be merged.

### Conditions

| Item | Value |
| --- | --- |
| Image | `baander-ci-pq-u6:local`: PHP 8.5.13 ZTS, OpenSSL 3.5.9, Swoole 6.2.4. The image's own checkout is older than master, so the worktree's checkout was copied in and its autoloader optimized (`composer dump-autoload --optimize`, development packages kept). |
| PHP settings | As in the release image: `php.ini-production`, Xdebug not loaded, `zend.assertions=-1`, the image's opcache settings (JIT off), `memory_limit=512M`. |
| Server | `app:serve` with `APP_ENV=prod` and `APP_DEBUG=0`; 4 HTTP workers, 2 reactors, `dispatch_mode` 2. The environment and secrets follow the web runtime drill (`RuntimeWorkflow::startApp`, `FixtureSecrets`), and mail goes to `null://`. |
| Services | Disposable PostgreSQL (`baander-database:build-044c703b53b0`) and Redis (the drills' pinned `redis/redis-stack-server` image) on an internal Docker network. |
| Data | 200,000 seeded `oauth_access_tokens` rows (a tenth revoked, a third expired) plus the sign-ins, after `ANALYZE`. The revocation read is an index scan on `uniq_oauth_access_tokens_token_id` with 0.022 ms execution. 8 users, all admins with library access, and one generated 5-second FLAC track of 69,949 bytes. |
| Host | 16 cores, shared with another session. Load averages of 3.4 to 7.2 during the runs; each table names its own. |
| Client | Runs inside the app container on one keep-alive connection, one request at a time, discarding 30 warm-up cycles. Each DPoP proof (ES256, fresh `jti`) is made before its request's clock starts. Every answer's status was checked: 200 for `/live` and `/api/auth/me`, 206 for streams. |

The whole harness ran twice, each time in a newly built environment. The tables give the
second run (load 3.7 to 6.3). The first run timed requests to the last byte only; those
medians agree with the second run's within 4 %. Its component medians agree within 20 % for
the computation rows, while the database and Redis rows differ by up to 40 % with load.

### Whole requests

Each mode ran four rounds, alternating HMAC and RSA. A round is 400 cycles of the four
requests interleaved, so each cell has 1,600 samples, in microseconds. The stream requests
are reported to the first byte: their last byte waits on a TCP delay that has nothing to do
with security (see below).

| Request | HMAC median | HMAC p95 | RSA median | RSA p95 |
| --- | ---: | ---: | ---: | ---: |
| `GET /live` (public floor, outside the `/api` firewall), to last byte | 1,008 | 1,452 | 1,018 | 1,549 |
| `GET /api/auth/me`, DPoP-bound token and proof, to last byte | 4,286 | 5,504 | 4,500 | 6,225 |
| `GET /api/stream/original/track` with `sig`/`exp`/`owner`, `Range: bytes=0-1`, to first byte | 3,673 | 4,534 | 3,682 | 4,672 |
| The same stream with a DPoP-bound token instead of a signature, to first byte | 6,621 | 8,415 | 6,812 | 10,013 |

RSA costs about 200 µs more per authenticated request. The RSA minus HMAC difference of
`/api/auth/me` medians was 218, 150, 105 and 385 µs in the four rounds of this run, and 200,
204, 859 and 126 µs in the first run. The 859 µs is the first run's third round, whose load
peaked. RSA round 2 of this run had a p95 of 15 ms on every request kind, `/live` included,
which points to host load. That round raises the pooled RSA p95 and p99.

### Round trips per request

A PostgreSQL statement log (`log_min_duration_statement=0`) and Redis `MONITOR` were
captured during one request of each kind, after warm-up. The counts were the same in both
modes and in both runs:

| Request | PostgreSQL statements | Redis round trips |
| --- | --- | --- |
| `/live` | 0 | 0 |
| `/api/auth/me` | 8. The revocation lookup loads the token row and, with it, its user and client (3). Then come `currentIssuance` (1), the token metadata for the fingerprint binding (1), `isFirstPartyClient` (1), the user by public id (1) and the `diagnostics.spans_enabled` setting (1). | 6. The rate limiter makes 2 `EVAL`s, each sending its whole script, and the DPoP jti check makes 1 `SET NX EX`. The pool sends a `PING` before each of these 3. |
| Signed stream | 7, all for the media access check and the track lookup | 0 |
| DPoP stream | 15: the 8 of `/api/auth/me` plus the 7 of the signed stream | 2 (`PING`, `SET NX EX`); the route is exempt from the API limiter |

### Components

Each row times the product class doing its own work: `AccessTokenSigningKey`,
`DpopAwareBearerTokenValidator`, `DpopProofValidator`, the Doctrine repositories,
`RedisClientFactory`, `RedisRateLimiterFactory` over `RedisRateLimiterStoreFactory`, and
`HmacStreamAuthAdapter`. Where a stand-in replaces a dependency, the row says so. Each row
has 5,000 iterations after 500 warm-up iterations. Figures are microseconds; the load was
4.26 to 5.46 during the HMAC set and 5.46 to 5.30 during the RSA set.

| Component | HMAC median | HMAC p95 | RSA median | RSA p95 |
| --- | ---: | ---: | ---: | ---: |
| Access token parse alone | 11 | 11 | 13 | 13 |
| Access token parse and signature (`verified`) | 13 | 14 | 144 | 161 |
| The validator call, with the revocation lookup stubbed out | 20 | 24 | 161 | 191 |
| The validator call with the real revocation lookup | 832 | 973 | 1,018 | 1,190 |
| RSA verify with the PEM parsed per call, as the signer does | | | 65 | 90 |
| RSA verify with the key parsed once | | | 22 | 23 |
| PSR-7 conversion of the request in `OAuth2Authenticator` | 15 | 26 | 16 | 17 |
| Revocation lookup `isAccessTokenRevoked` (ORM, 3 statements) | 794 | 934 | 783 | 896 |
| The same predicate as one DBAL row read | 135 | 152 | 116 | 147 |
| `currentIssuance` | 213 | 268 | 204 | 273 |
| Token metadata `findByTokenId` on a signed-in token, which has a row | 456 | 578 | 453 | 562 |
| Token metadata `findByTokenId` on a seeded token, which has none | 329 | 435 | 317 | 408 |
| `isFirstPartyClient` | 140 | 192 | 132 | 150 |
| User `findByPublicId` | 294 | 354 | 251 | 315 |
| `SELECT 1` round trip | 57 | 86 | 63 | 72 |
| DPoP ES256 proof, with the replay store stubbed out | 263 | 345 | 241 | 269 |
| DPoP ES256 proof with the Redis replay store | 362 | 471 | 366 | 470 |
| ES256 signature alone (`JwkPublicKeyConverter::verify`) | 241 | 304 | 200 | 243 |
| ES256 `openssl_verify` with the PEM parsed per call | 152 | 199 | 128 | 142 |
| ES256 `openssl_verify` with the key parsed once | 76 | 100 | 70 | 76 |
| DPoP EdDSA proof, with the replay store stubbed out | 89 | 129 | 77 | 87 |
| JWK thumbprint (computed twice per proof) | 1 | 2 | 1 | 2 |
| jti `isReplay` through the pool (`PING` and `SET NX EX`) | 86 | 138 | 61 | 104 |
| Redis `PING` on a held connection | 25 | 31 | 24 | 38 |
| `authenticated_api` consume (sliding window; 0 of 5,000 refused) | 278 | 352 | 299 | 381 |
| `anonymous_api` consume (not on these requests) | 281 | 351 | 297 | 380 |
| Stream URL signature check | 1.3 | 1.4 | 1.3 | 2.4 |

### What each layer costs per request

The layer rows below add up component medians. The two measured rows come from the
whole-request table.

| Layer | `/api/auth/me` HMAC | `/api/auth/me` RSA | DPoP stream | Signed stream |
| --- | ---: | ---: | ---: | ---: |
| Token signature, parse, claim checks, PSR-7 conversion | ~35 µs | ~175 µs | as `/api/auth/me` | 0 |
| Revocation lookup | ~790 µs | ~790 µs | ~790 µs | 0 |
| Other token-bound reads: issuance epoch, fingerprint binding, first-party client | ~800 µs | ~790 µs | ~800 µs | 0 |
| User load, which any authentication needs | ~290 µs | ~250 µs | ~270 µs | 0 |
| DPoP: ES256 proof, jti in Redis, second token parse | ~375 µs | ~375 µs | ~375 µs | 0 |
| API rate limit (`authenticated_api`) | ~280 µs | ~300 µs | 0 (route exempt) | 0 (route exempt) |
| Stream URL signature | 0 | 0 | 0 | ~1 µs |
| **Sum of the security layers** | **~2.6 ms** | **~2.7 ms** | **~2.3 ms** (HMAC) | **~0** |
| Measured: `/api/auth/me` minus `/live` | 3.3 ms | 3.5 ms | | |
| Measured: DPoP stream minus signed stream, to first byte | | | 2.9 ms (HMAC), 3.1 ms (RSA) | |

The measured differences exceed the sums by 0.6 to 0.8 ms. That remainder is work the
components do not time: the firewall's own machinery, the security token, the settings read
and the per-request INFO log lines. For `/api/auth/me` it also includes the controller.

A wall-clock sampling profile confirms the ranking. It ran reli-prof 0.12 inside the first
run's disposable app container against its four HTTP workers, 10 s per request kind. The
database and Redis waits show inside the calling frames. These are the shares of the samples
inside `HttpKernel::handle` for `/api/auth/me`:

| Frame | HMAC | RSA |
| --- | ---: | ---: |
| `OAuth2Authenticator::authenticate`, all of it | 55.4 % | 56.9 % |
| of which `isAccessTokenRevoked` | 24.2 % | 23.3 % |
| of which token metadata (fingerprint binding) | 15.7 % | 14.4 % |
| of which `currentIssuance` | 7.8 % | 7.3 % |
| of which `isFirstPartyClient` | 5.2 % | 4.7 % |
| of which `AccessTokenSigningKey::verified` | 0.7 % | 5.6 % |
| User load | 8.0 % | 7.2 % |
| DPoP binding listener | 12.9 % | 13.0 % |
| API rate limiter | 11.0 % | 10.6 % |
| Redis checkout `PING`s, inside the DPoP and rate limiter rows | 4.6 % | 4.6 % |

In the signed stream's profile the signature check holds 0.1 % of the samples and the
controller 86.6 %. The profile counts only the time inside the kernel, so its shares run
higher than the components' share of the whole request.

### Found while measuring: a 2-byte range answer waits 40 ms on a reused connection

The swoole-bundle settings leave `open_tcp_nodelay` unset, and the server reports it as
`false`. Over one reused connection, a signed `Range: bytes=0-1` answer reached curl's first
byte after 3.7 ms and its last byte after 44.0 ms (median of 60). A 64 KiB range and the
whole 69,949-byte file finished in 3.6 and 3.5 ms. A new connection per 2-byte request took
4.4 ms. In a disposable copy of `config/packages/swoole.yaml` with
`open_tcp_nodelay: true`, the 2-byte answer finished in 3.6 ms and the other two were
unchanged. The repository was not changed.

The likely mechanism is Nagle's algorithm: the server holds the small body behind the
headers until the client's delayed ACK arrives. Safari opens playback with `bytes=0-1`, so each Safari playback start
probably pays the 40 ms. The release nginx configuration keeps upstream connections alive
(`keepalive 64`, `proxy_http_version 1.1`), so the proxy hop reuses connections the same way.
The delay was measured only with curl over loopback, not through nginx.

### Recommendations, by latency saved, keeping every check

1. **Read the token's state in one query.** The authenticator makes seven sequential reads
   of rows keyed by the same `jti` and user, about 1.9 ms per request. The revocation lookup
   alone makes three, because the ORM's `findOneBy` also loads the token's user and client.
   One indexed read can return everything those checks use: revoked, expiry, credential
   epoch and grant, the fingerprint, the first-party flag, and the user's disabled and
   verified state. Every check would then run as today against one row. This would save an
   estimated 1.5 ms per authenticated request, a third of `/api/auth/me`; the estimate is
   from the components, not measured. The smallest first step is a scalar read in
   `isAccessTokenRevoked`. In the component bench that took 794 µs down to 135 µs, so it
   would save about 0.65 ms with nothing else changed.
2. **Trim the Redis work around the rate limiter and the jti check.** Three of the API
   request's six Redis round trips are `PING`s. `RedisClientFactory` has sent one before
   every borrow of an idle connection since the initial commit; its docblock gives pool
   health as the reason, and `docs/solutions/` has no entry on it. Each limiter consume also
   makes two `EVAL`s that send the whole script, and it builds Symfony's limiter from
   configuration again, which comes to about 290 µs against 25 µs for one round trip. Two
   changes could save an estimated 100 to 200 µs per request: check a connection only after
   it has been idle for more than about a second, and evaluate the limiter in one script
   instead of a read and a commit. Without the `PING`, a connection that died during a
   Redis restart is found by its first failing command, which answers 503, unless the pool
   reconnects and retries. The Redis restart case of the web runtime drill has to keep
   passing. `EVALSHA` is not an option: the preset's Redis ACL grants `EVAL` but not
   `EVALSHA` (threat model, "A Redis writer").
3. **Keep parsed keys.** In RSA mode the signer parses the public key's PEM on every
   request. `verified` takes 144 µs, while `openssl_verify` with the key parsed once takes
   22 µs, so keeping the parsed key in the signing key object saves about 120 µs. For DPoP,
   `JwkPublicKeyConverter::verify` takes 200 to 241 µs for ES256, and `openssl_verify` with
   a parsed key takes 70 to 76 µs. A small per-worker cache of parsed proof keys, keyed by
   thumbprint, would save an estimated 100 µs. The signature is still checked on every
   proof. Separately, having the first-party clients make Ed25519 proofs would cut the proof
   from 241 to 263 µs down to 77 to 89 µs. Both algorithms are already accepted, so that is
   a client change.

Fixing the 2-byte range delay (`open_tcp_nodelay: true`) sits outside the security layers,
but it saves about 40 ms on each such answer on a reused connection, which is more than all
three items above combined.

Small costs not worth a change on their own: `DpopBindingListener` parses the access token
a second time (11 µs), each proof's JWK thumbprint is computed twice (1 µs each), and the
stream URL signature check takes 1.3 µs.

### Options that would weaken a check (for the owner to decide)

None of these is recommended here. Each trades a protection named in the
[application threat model](docs-book/part-2-developer-guide/architecture/application-threat-model.md)
for latency.

- **Caching the revocation verdict** per worker for a few seconds would save most of the
  lookup's 0.8 ms. A logged-out, revoked or disabled account's token would keep working for
  that window. Today logout, revocation and disabling take effect on the next request; this
  weakens "Access-token or DPoP replay" and "Sign-in racing an account disable".
- **Skipping the DPoP `jti` replay check on safe methods** would save about 60 to 85 µs. A
  captured proof could then be replayed within its 60-second window ("Access-token or DPoP
  replay").
- **Exempting more routes from `authenticated_api`** would save about 290 µs per request on
  those routes, and they would lose the per-user request budget.
- **RSA and HMAC.** HMAC is already the default. RSA adds about 200 µs per authenticated
  request and exists so that third parties can verify tokens; choosing between them changes
  no check.

### Not measured

- Throughput and latency under concurrent load; every request here ran alone on one
  connection.
- The TLS reverse proxy hop, including the 2-byte range delay through nginx.
- The release image itself; this used the CI image with production PHP settings and the
  development Composer packages present.
- Sign-in, refresh and token issuance: Argon2id, and the live-query capture triggers on
  `oauth_access_tokens` inserts. With the triggers active, a bulk seed of 200,000 rows ran
  for over four minutes before it was stopped, so the seed skips triggers.
- HLS segment and manifest requests. They pass the same signature check, which the component
  bench timed, but were not timed as whole requests.
- An EdDSA proof inside a whole request; the clients used ES256.
- PostgreSQL or Redis on another host, where each of the 7 to 8 sequential round trips costs
  more than on one Docker bridge.
- The RSA profile of the signed stream; its stack conversion failed.

### Method kept

The harness is not in the repository. Repeating the measurement means starting a
production kernel as the web runtime drill does, under the conditions above, timing the
four requests interleaved on one keep-alive connection, and timing each component in a
loop in the same image.

## Disc security review, December 2026

**Fixes landed on 2026-12-03** for the units of the
[fix plan](docs/plans/2026-12-03-0921-fix-disc-security-review-findings-plan.md) that wait on no owner
decision. `8243dfee9` refuses, in the runtime's system-call filter, the calls on other
processes, shared and grow-down memory, memfd, SysV, inotify, fanotify and fallocate, and
refuses zero-width overlay objects, with a BD-J probe disc that proves the refusals from
disc code (N2; N6's watch part; N4's memory part; S3's preallocation part; N11).
`8edab7ea5` streams the size walk of disc-written trees and removes them with coreutils,
keeps a failed removal inside its session and its sweep unit, deletes replaced overlay and
presentation files two states back after 15 seconds, and scrubs runtime text (S1; S2,
bounded; S3's path-limit part; S9; S13; N5's text part). The rest waits on decisions D1 to
D8 in the plan: the security manager, child processes, runtime bounds, the disk budget,
libbluray and the decryption libraries.

On 2026-12-02 the owner asked for a security review of the disc playback code added
since the [audit of 2026-11-24](#security-audit-and-review-november-2026), with the
findings and proposed fixes recorded here. Three read-only reviewers examined commit
`d97f1e6bb` that day and each wrote a report: one on the native disc menu runtime,
BD-J and the worker image, one on the PHP sessions, endpoints and worker handling,
and one on libbluray. The reports themselves are not kept, so this section carries
their evidence. Every finding describes the tree at `d97f1e6bb`. No fix has been
made in response to the review, and the
[open decisions](#open-decisions-for-the-owner) are unanswered. Master has moved
since: four later commits change code that findings describe and were not compared
with them ([later commits](#not-covered-and-not-verified)). The code behind the two
high findings in Baander's own runtime, N1 and N2, is unchanged at `ffb7b7dc0`.

Each report's method limits what its rows claim.

- **Native reviewer.** Read the code and ran probe discs against the worker image
  built from the reviewed commit: a container without network or mounts, as
  `www-data`, under a 2–3 GiB memory cap. The host had kernel 7.3.4 (Landlock ABI
  11), Docker 29.9.2 with its built-in seccomp profile, and SELinux enabled. The disc
  was the project's synthetic BD-J fixture with its JAR replaced by a probe Xlet; a
  second copy carried dummy `AACS/Unit_Key_RO.inf` and `BDSVM/00000.svm` files.
  "Reproduced" in an N row means a run in that container.
- **Sessions reviewer.** Read the code and ran five tests on the development host
  (PHP 8.5.12, `libdvdread.so.8.2.0`, FFmpeg 8.1.3), two of them with classes loaded
  from the checkout. The CI image, the runtime, the JVM and the application were not
  run, and no request went to a running instance.
- **libbluray reviewer.** Read upstream's history, Debian's source and Baander's
  calls into the library, cherry-picked the fixes in a scratch clone and listed the
  packages of the worker image. Nothing was built, no test input was crafted and no
  libbluray code was executed, so every libbluray row is a reading of the code.
- **Lead.** Read the lines the tables attribute to the lead and checked three
  upstream commits against upstream's tags and Debian's 1.3.4-1 source. The lead ran
  none of the reproductions. Everything else is the reviewers' work.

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

The native report has 12 findings (2 high, 3 medium, 7 low) and the sessions report
13 (3 medium, 10 low). N11 is recorded with L4, the same defect read from libbluray's
side, which leaves 24 rows in the findings table. The libbluray report rates the 28
missing C fixes one by one, "for Baander, not a CVSS score". Every severity is its
reviewer's own.

| Severity | Runtime, image and sessions | libbluray | Count |
| --- | --- | --- | --- |
| High | N1, N2 | L1 | 3 |
| Medium | N3, N4, N5, S1, S2, S3 | L4 (with N11), L8, L9, L10 | 10 |
| Low to medium | | L5, L11, L12, L13, L14 | 5 |
| Low | N6, N7, N8, N9, N10, N12, S4 to S13 | L2, L3, L6, L7, L15, L16, L20, L21 | 24 |
| Informational | | L17, L18, L19, L22, L23 | 5 |
| Not reachable as Baander calls the library | | L24 to L28 | 5 |
| Not rated by its reviewer | | The two open CVEs, libudfread 1.1.2 and FFmpeg's missing confinement; the two BD-J visibility changes are rated as without security effect | |

### Findings in the runtime, the image and the sessions

"Input and effect" gives the reviewer's account of the defect, and "Established" says
how far it was tested and by whom. In an S row, "read" covers what the sessions
report calls confirmed: the whole path was read, and tested only where a test is
named.

| Id | Severity | Where | Attacker | Input and effect | Established | Proposed fix |
| --- | --- | --- | --- | --- | --- | --- |
| N1 | High | `bluray_menu.cpp:1134-1137`; libbluray `src/libbluray/bdj/java/org/videolan/Libbluray.java:135-158` and `:392`; `_create_jvm` in libbluray's `src/libbluray/bdj/bdj.c` | Author of a Blu-ray backup with a BD-J title | A backup whose `BDMV/JAR/*.jar` carries its own Xlet, with a shared object in the backup or written by the Xlet into the scratch. No Java security manager is in force. On Java 18 and later `System.setSecurityManager` throws unless the JVM starts with `-Djava.security.manager=allow`. libbluray's reflection workaround stores the manager in a field, but `System.getSecurityManager()` returns `null` whenever the property is not `allow`, and neither libbluray nor the runtime passes the property. The Xlet runs with no restriction beyond the OS confinement, and `System.load` maps native code into the runtime. N2 to N6 are then reachable from a disc image alone, without a memory-safety defect in any library. | Reproduced by the native reviewer in the worker image (`JAVA_VERSION="21.0.13.1"`): `getSecurityManager -> null`, `stat /etc/shadow -> true`, `write /proc/self/fd/5 -> written`, `System.load of a library on the disc -> LOADED`, `System.loadLibrary(jsound) -> LOADED`, `setSecurityManager(null) -> CLEARED, now null`. The OS confinement still refused reading `/etc/passwd`, `Runtime.exec`, `socket(AF_INET)`, `socket(AF_UNIX)`, `kill` and listing a directory outside the grants. The lead read that the `JAVA_TOOL_OPTIONS` value at `bluray_menu.cpp:1134-1137` holds heap, code-cache and metaspace limits and two directory properties, and no `java.security.manager` option. The libbluray reviewer inferred the opposite without a run ([disagreement 1](#where-the-reports-disagree)). | Add `-Djava.security.manager=allow` to the options at `bluray_menu.cpp:1134` so libbluray's `BDJSecurityManager` takes effect on Java 21, and keep the OS confinement as the boundary, because the manager is deprecated and gone in Java 24. The native reviewer tried the option through `_JAVA_OPTIONS`: the manager was `org.videolan.BDJSecurityManager`; `System.load`, `System.loadLibrary`, the `/etc/shadow` stat, the write to `/proc/self/fd/5` and `setSecurityManager(null)` were refused; and one drive of three keys on the project's BD-J fixture gave the same messages with and without it (1 ready, 2 cell, 2 overlay, exit 0, no security exception). That is one drive, not the fixture check. |
| N2 | High | `confinement.h:100-165` (the deny list in `filter_syscalls`); claim at `README.md:39-47` | Author of a disc. Any BD-J disc through N1; a DVD or HDMV disc only with a memory-safety defect in libdvdread, libdvdnav, libbluray or libudfread, because the probe, the DVD runtime and the narrowed HDMV runtime use the same filter | Native code in the runtime calls `prlimit64`, `sched_setaffinity` or `setpriority` on another process. The kernel lets a process change the resource limits, CPU affinity and priority of any process with the same uid; Landlock has no hook for these calls and the filter does not name them. `RLIMIT_CPU` set to 0 makes the kernel send `SIGKILL` itself, also to a PID namespace's first process. The disc ends, starves or cripples every process of the worker's user in the container: the worker supervisor at PID 1 (the comment at `Dockerfile:704-705` says nothing sits above it and `restart=no`), the media job and running FFmpeg transcodes. `RLIMIT_NOFILE`, `RLIMIT_AS` and `RLIMIT_FSIZE` of other processes can be lowered the same way. | Reproduced by the native reviewer: `prlimit64 read succeeded for 34 pids`, `sched_setaffinity(victim, cpu0) -> 0`, `setpriority(victim, 19) -> 0`, `prlimit64(victim, RLIMIT_CPU, {0,0}) -> 0`, `victim exit status: 137`. Aimed at the container's first process, the container exited with code 137 and `OOMKilled=false` before its own 15-second loop ended. `sched_setscheduler`, `sched_setattr`, `sched_setparam` and `ioprio_set` use the same same-owner permission and were not run. The lead read that the filter is a deny list that allows every other system call, so `prlimit64` and the scheduler calls pass. | In `filter_syscalls`, refuse `prlimit64`, `sched_setaffinity`, `sched_setscheduler`, `sched_setattr`, `sched_setparam`, `setpriority` and `ioprio_set` when the target argument is neither 0 nor the runtime's own pid, with a confinement check per call as the signal checks have. |
| N3 | Medium | `confinement.h:100-165` (no rule for `fork`, `vfork`, `clone`, `clone3`, `setsid` or `prctl`); `bluray_menu.cpp:1093-1094` and `menu.cpp:682-683` (`PR_SET_PDEATHSIG`); `DiscMenuRuntimeProcess.php:214` (stop by pid; the libbluray reviewer cites `:208-214`); claim at `README.md:125-127` | As N2: native code in the runtime | The runtime forks. A forked child does not inherit the parent-death signal, and the process can clear its own. The parent stops the runtime by pid, which does not reach a child in its own session. A process then stays in the worker container after the session ended and after the scratch was removed, until the container restarts. It keeps the runtime's Landlock domain and filter, so it keeps using CPU and memory, keeps the inotify watches of N6, keeps the runtime's output pipe open (the parent's `exited()` at `DiscMenuRuntimeProcess.php:163` waits for end of file on it) and can call everything N2 lists. On kernels with Landlock ABI 3 to 5, which have no signal scoping, the `tgkill` rule allows the pid captured at start (`confinement.h:90`, `:160-164`), so a child that outlives the runtime may signal whichever process later receives that pid. | Reproduced by the native reviewer: `prctl(PR_SET_PDEATHSIG, 0)` returned 0; `fork() -> 48`, `orphan 48 started (session 48)`, and after the runtime had exited on `stop`, `orphan 48 exits, parent now 1`. The `tgkill` point was read, not run: no such kernel was available. The libbluray reviewer reached the same conclusion from the code and from `prctl` semantics, without a run. In the sessions reviewer's S5 test with a stand-in child, eight writers that outlived the kill of their parent kept `stop()` from returning within 10 seconds. The lead read that the filter lets `fork` and `prctl` pass and that `bluray_menu.cpp:1093-1094` sets the parent-death signal once at start. | Refuse `fork`, `vfork` and `clone` without `CLONE_THREAD` in the filter and answer `clone3` with `ENOSYS`, so glibc falls back to `clone`, whose flags the filter can read; the JVM needs only threads. The libbluray reviewer also names killing the runtime's whole process group. |
| N4 | Medium | `bluray_confinement.h:72-84` (`RLIMIT_FSIZE` is the only limit set); `bluray_menu.cpp:1119`, `:1134-1137` (heap, code cache and metaspace bounds only); `README.md:280-287` | Author of a BD-J disc. Java alone suffices, and the security manager of N1 would not stop it: under it the probe still started a thread | An Xlet starts threads or allocates off-heap. Inside the runtime the limits read `Max processes unlimited`, `Max address space unlimited`, `Max cpu time unlimited`. On the worker the load takes every core from running transcodes for as long as the session lives. The heap is capped, but thread stacks (2 MiB each, from libbluray's `-Xss2048k`), direct buffers, mapped scratch files and, with native code, plain `malloc` are not. The session gives its video slot back while a reported title plays (`DiscMenuSessionRun::parkWhilePlaying`) and the JVM keeps running, so the load is then outside the slot accounting (S4). The scratch total is recorded as S3 and the shape of the scratch tree as S1. | Threads and limits reproduced by the native reviewer: a probe Xlet started 300 spinning threads, and seconds later the runtime showed 164 threads and 186 % CPU in a container with two CPUs. Memory was read, not run. The libbluray reviewer read the same absence of an address-space, process-count or CPU limit. | Give the BD-J runtime per-process bounds of its own before confinement: an address-space or memory limit sized for the JVM, a thread ceiling and a lowered priority. The native reviewer calls these limits on one helper, not container ceilings, and leaves their sizes to the owner ([decision 4](#open-decisions-for-the-owner)). |
| N5 | Medium | `bluray_menu.cpp:1127-1128` (the protocol descriptor is a `dup` of standard output, kept at descriptor 5); `protocol.h:32-53`; `DiscMenuRuntimeProcess.php:358-391`; `DiscMenuSessionRun.php:230-247` | Author of a BD-J disc. Java alone is enough as shipped | Disc Java code reopens the protocol pipe through `/proc/self/fd/5`, because a pipe is not a file Landlock mediates; native code writes to the descriptor directly. Well-formed forged messages reach the parent between the runtime's own, so the native budgets (1 MiB chunks, 256 MiB presentation, 1 GiB navigation) do not bound what a BD-J session sends. On the parent's side, as the native reviewer read it: `cell` messages are appended to `cell-<n>.mpg` for any `n` with no cap on count or session bytes (`DiscMenuSessionRun::appendCell`), and a forged `title` hands playback to any playlist key of the backup. The forged `error` text is S9 and the error tail is S13. | Reproduced by the native reviewer. After the runtime's own `ready` the parent's stream carried `{"type":"error","message":"forged by native code on the disc"}` and `{"type":"error","message":"forged by disc Java code through fd 5"}`. The header validation in `DiscMenuRuntimeProcess::decode` held for every field that reviewer read. The parent-side consequences were read, not run, and handed to the sessions reviewer, whose report has no finding on a cap for cells or session bytes. The libbluray reviewer inferred the same reach within the validated protocol: "any cells, any PNG bytes after the signature, any playlist number of the same disc". | Treat the stream as hostile input in the parent: cap cells and bytes per session, and handle `error` text and the error tail as untrusted wherever they are logged or shown. Allowing the security manager (N1) closes the Java-only route, not the native one. |
| S1 | Medium | `DiscMenuExecutor.php:98-100`; `DiscMenuFiles.php:72` and `:96`; `bin/worker-media-job.php:238-250`; `MediaWorkerRunner.php:274-300`; `SweepTranscodeCacheHandler.php:117` and `:126` | Author of a Blu-ray backup with BD-J titles. Any member who opens that disc's menu triggers it, knowingly or not | The session's scratch directory, `disc-menu-scratch/<session>`, is writable by the disc's Java code (`bluray_confinement.h:27-29`, `bluray_menu.cpp:1106-1150`), which reaches it as `/proc/self/fd/N`. Disc code creates nested directories whose path is under 4,096 bytes through the descriptor and over 4,096 bytes through the real path PHP uses, or a directory with mode 0: the filter denies the `chmod` family (`confinement.h:118-125`) but not a `mkdir` mode argument. `Filesystem::remove()` then throws from the executor's `finally`, the job script exits 1, `MediaWorkerRunner::reap()` throws, and the runner ends with every running video and audio job. The directory stays on disk under a session ID nothing reuses, so every later run of `app:transcode:cache-sweep` throws at `:117` or `:126` before it sweeps anything and the transcode cache is no longer bounded. Any member repeats the stop by opening the same disc again. | The sessions reviewer read the PHP path and ran its two calls on the host as uid 1000: `Filesystem::remove()` threw `IOException` for a tree deeper than the path limit and for a mode-0 directory, and `RecursiveDirectoryIterator` threw `UnexpectedValueException` for the mode-0 directory. The disc-side trigger is plausible and not run: it was not tried against the runtime, and that reviewer read neither libbluray's BD-J file rules nor what the supervisor does after the runner ends. The native reviewer read the same cleanup risk for a tree made by native code, not run. The lead read the `finally` without a catch at `DiscMenuExecutor.php:98-100` and the throw of "Media child exited unexpectedly; deployment containment is required." at `MediaWorkerRunner.php:298-299`, and did not trace the path between the two. | Catch removal failures in the executor's `finally` and in the sweep, per unit, and make `DiscMenuFiles::remove()` delete from a directory handle downwards, restoring owner permissions as it goes, so path length and modes cannot stop it. |
| S2 | Medium | `DiscMenuSessionRun.php:308-313`, `:250-258`, `:360-363`, `:496-500`; `SweepTranscodeCacheHandler.php:116-124`; `DiscMenuSessionStore.php:260`; `config/packages/auth.yaml:293` | Signed-in user who may play any disc backup. No crafted disc is needed | `POST /api/disc-menus`, then `POST /api/disc-menus/{id}/input?requestId=<client>` with `{"kind":"key","key":"down"}` and `"up"` in turn at up to 30 a second, and a read each minute. Every overlay message writes a new `overlay-N.png` and, when the button has an activated image, an `action-N.png`. A new presentation list drops the array, not the `presentation-N.mp4` files, and the only deletions in the class are of cells. The sweep skips a session in use, and the store ends only a menu without input for 600 seconds. One or two PNG files per input stay in `disc-menus/<session>` while input continues: up to 5 million files a day from one user, at up to 2 MiB per image (`DiscMenuRuntimeProcess.php:28`). Converted-media storage or its inodes fill, and then every transcode fails for every user. | Read by the sessions reviewer, not run; sizes per overlay were not measured. The lead read that `DiscMenuSessionRun.php:308-313` writes a new file for every overlay revision and removes none there. | Delete the overlay, action and presentation files a newer published state replaces, keeping the previous revision for a fetch in flight, and fail a session whose directory passes a byte budget. |
| S3, with the disk part of N4 | Medium | `DiscMenuFiles.php:56-68` (the native reviewer cites `:112-115` for the location); `DiscMenuExecutor.php:65`; `bluray_confinement.h:72-77` (the other two reviewers cite `:72-84`) | Author of a Blu-ray backup with BD-J titles | Disc Java code writes files into its persistent or temporary directory while the menu is open. Each file is capped at 256 MiB and the number of files is not, and nothing measures the scratch during a session: `DiscMenuFiles::bytes()` has one caller, the sweep. The scratch lies below the converted-media base path, so the disc fills that storage for as long as the session lives, which is at least the 60 seconds of client silence and normally the 10 minutes of menu idle time. Transcodes and other menus fail for every user until the session ends and the scratch is removed (S1 for when it is not). The runtime's README and the commit message of `a987fe915` already say "the scratch total is still unbounded". | Plausible, not run. The sessions reviewer read the PHP side and did not trace the write path through libbluray's BD-J storage rules. The native reviewer read that libbluray's manager permits writes below the persistent and binding-unit roots by a string-prefix test (libbluray `BDJSecurityManager.java:322-350`) and measured the per-file limit in the runtime (268435456/268435456). The libbluray reviewer read the same per-file cap. The lead read that `DiscMenuFiles.php:56-68` creates the scratch directory with mode 0700 and sets no size limit there. | Sessions reviewer: measure the session's directories on the renew tick (every two seconds) and fail the session past a budget, or mount the scratch root as a size-limited tmpfs. Native reviewer: a scratch total that ends the session when exceeded ([decision 6](#open-decisions-for-the-owner)). |
| N6 | Low | `confinement.h:186-193` and `bluray_confinement.h:20-25` (Landlock handles opens, not `stat`, `readlink` or watches); `confinement.h:100-165` (no rule for `inotify_*` or `fanotify_*`) | Author of a disc: Java alone for `stat`, native code for inotify, because the JDK's watch service needs `socketpair`, which the filter refuses | Disc code sees the existence, size, owner and modification time of any path and the target of any symbolic link. With native code, an inotify watch on any directory the worker's user may read reports the names of files as they are created, opened or deleted there. On a server this shows which files in other libraries are being played and the names of the application's temporary files. The disc has no network, so it needs a way out: the overlay image shown to the viewer, or the forged messages of N5. | Reproduced by the native reviewer: `stat /etc/shadow exists=true length=634`, `/proc/1/cmdline exists=true` (a pid oracle), `inotify_add_watch(/tmp/work/watched) -> 1` on a directory inside the test container, then `orphan 48 saw file name 'private-file-name.txt' (mask 100)`, while opening the same directory for a listing was refused. | Refuse `inotify_init`, `inotify_init1`, `inotify_add_watch` and `fanotify_init` in the filter. The `stat` oracle cannot be filtered by path; record it as residual in the threat model unless the runtime gets a private mount namespace ([decision 12](#open-decisions-for-the-owner)). |
| N7, with the libbluray reviewer's view | Low (native reviewer; the libbluray reviewer gives no rating) | `Dockerfile:109-114` (the libbluray reviewer cites `:113`); `bluray_menu.cpp:126-131`, `:1123`, `:1149`, `:1154`; libbluray `disc/aacs.c:91-117`, `disc/dec.c:176-186` and `:216` | Author of a Blu-ray backup with an `AACS/` directory | `libaacs0 0.11.1-4+b1` and `libbdplus0 0.2.0-4+b1` are in the image, and nothing in the repository asks for them: `libbluray2` recommends `libaacs0`, which recommends `libbdplus0`, and the FFmpeg runtime package list is installed without `--no-install-recommends`. libbluray loads libaacs with `dlopen` when a backup holds an AACS marker file and hands it the disc's AACS files; libbdplus is loaded but not initialised without a volume ID from libaacs. The runtime's first Landlock layer grants reads in `/usr/lib/<multiarch>` and is in force before `bd_open_disc`; the narrowing layer comes after it. So two libraries the feature has no use for, since encrypted backups are refused, parse the disc's AACS files in the worker. FFmpeg links the same `libbluray.so.2` and can load them too; the probe cannot, because its single layer denies the library directory. libaacs has an open CVE-2026-133306 (stack overflow in `aacs_resolve_path`, Debian urgency "unimportant"). | Reproduced by the native reviewer, who found both packages marked automatically installed in the worker and the production image: for a folder with `AACS/Unit_Key_RO.inf` and `BDSVM/00000.svm`, `LD_DEBUG=files` showed `calling init: /lib/x86_64-linux-gnu/libbdplus.so.0` and `…/libaacs.so.0` inside the confined runtime, followed by `Disc menu failed: the backup is encrypted`. The libbluray reviewer saw both packages with `dpkg-query` in the worker image and read the loading code and the Debian tracker entry. Neither reviewer read libaacs or libbdplus source or looked for a defect in them, and whether the CVE is reachable from a backup is not known. | Install that package list with `--no-install-recommends`, or purge both packages after it, and let an image gate fail when either library is present. The libbluray reviewer notes that this removes a capability in principle, so it is listed as [decision 3](#open-decisions-for-the-owner). |
| N8 | Low | `Makefile:4-5`, `:33`, `:37-38` (`CFLAGS ?= -O2`, `CXXFLAGS ?= -O2`, no `LDFLAGS`); `Dockerfile:124-125` passes none | None on its own | Both helpers are built without hardening flags. They hand stack buffers to the disc libraries (`menu.cpp:167`, `bluray_menu.cpp:339`, `:1032`, `probe.c:189`), so a write past one of them by a library defect would meet no canary, and a corrupted GOT entry stays usable. | Reproduced by the native reviewer with `readelf` on `/usr/bin/baander-disc-menu` and `/usr/bin/baander-disc-probe` in the image: position-independent executable and non-executable stack, yes; `GNU_RELRO` present but no `BIND_NOW`; no `__stack_chk_fail` import; no `*_chk` imports; no IBT or shadow-stack note. | Default the Makefile to Debian's hardening set (`-fstack-protector-strong -D_FORTIFY_SOURCE=3 -fstack-clash-protection -fcf-protection -D_GLIBCXX_ASSERTIONS` and `-Wl,-z,relro,-z,now`) and check the installed binaries for it in the image build. |
| N9 | Low | `bluray_menu.cpp:1026` (evaluated before the phase test at `:1027`) and `:1033-1043`; `DiscMenuSessionRun.php:426-432`; libbluray `bluray.c:2013-2016` | First part: a session member. Second part: the author of a disc | First: a member sends `popup N S` while no playlist has started, for example on a BD-J disc that shows graphics only. `info_->clip_count` is evaluated before the phase test while `info_` is still null, and the parent forwards any command its grammar accepts in any state. The runtime crashes and the member's own session fails. Second: a disc whose long title has an interactive graphics stream without a pop-up and a play item that ends in an infinite still before the last one. libbluray then returns 0 bytes with a `STILL_TIME` event on every call, the read-ahead loop never reaches one of its ends, and the runtime spins on one core and reads no commands, `stop` included, until the parent kills it. Both stay within one session. | First part reproduced by the native reviewer: `SIGSEGV … si_addr: 0x0000000000000010`, `Problematic frame: C [baander-disc-menu+0x1e48a]`, exit status 134. Second part plausible, not run. The forwarding in any state was handed to the sessions reviewer, whose report records the command grammar as sound and says nothing about state. | Test `info_` before line 1026 and bound the loop by empty reads, as `step()` does with `EmptyReadLimit`. |
| N10 | Low | `bluray_menu.cpp:346-361`; compare `menu.cpp:173`, where the DVD runtime counts every call; libbluray `bluray.c:3645-3655` | Author of an HDMV disc | Movie objects jump between titles in a cycle without playing a playlist. `bytes_` grows only with data and any event resets `emptyReads_`; libbluray's own live-lock check counts only loops that yield no event, and each title jump yields one. The runtime stays in its running phase on one core, sends nothing and never fails, for as long as the client keeps the session alive. It holds one video slot, so the cost is that slot. By design rather than defect, the budgets reset after every timed still (`bluray_menu.cpp:832`, `menu.cpp:362`), so they bound one navigation, not a session. | Plausible. The native reviewer read both code bases and did not execute it, because it needs an authored movie object file. That reviewer asked for the libbluray reviewer's view; the libbluray report does not address it. | Count calls that return an event toward the navigation budget in `step()`. |
| N12 | Low | `README.md:283-284`, `:123-125`, `:125-127`, `:39-41`; `tests/bluray_fixture_check.py:355`; `DiscMenuRuntimeProcess.php:104`; `NativeDiscProbe.php:28` | For the second statement, someone who can swap a directory of the library for a link. None for the others | README statements the code does not match. First, "cap its heap at 512 MiB": libbluray passes `-Xms256M -Xmx256M` in its own arguments, which are read after `JAVA_TOOL_OPTIONS` and win, and the fixture check only looks for the string `-Xmx512m`. The cap is tighter than documented, so this is a documentation and test defect, not a weakness. Second, "The worker starts it in the scoped form, with an absolute library root and a backup path relative to it": the parent passes `dirname($backupPath)` and `basename($backupPath)`, so `RESOLVE_BENEATH` holds the open inside the backup's parent directory and the components above it are resolved freely. The parent resolves the real path inside the library first (`LibraryDiscBackups::resolve`), which leaves a window between that check and the runtime's open. The metadata reader gets the real library root. Third, "it exits when its parent process does" and "the helper cannot signal a process outside its Landlock domain" hold for the runtime's own code and not for code a disc runs in it (N2, N3). | First statement measured by the native reviewer in the Xlet: `Runtime.maxMemory() = 259522560`. The others were read. | Pass the library root and the relative path, as the README says. The report names no fix for the other statements beyond calling the first a documentation and test defect. |
| S4 | Low | `MediaWorkerRunner.php:206-208`, `:260-266`; `DiscMenuSessionRun.php:138-148`; `DiscMenuSessionStore.php:260`; `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php:48-59` | Signed-in user | Open a menu under six different `requestId` values, start a title in each, and read each session once a minute; the title itself need not be played. A `park` line frees the slot while the child stays in `$children`, `freeSlot()` counts only held slots, and the idle limit applies to `menu` only. Six PHP job children and six runtimes stay alive without a slot and without a time limit, per user. Live runtimes on a worker are bounded by users times the share, not by its video slots, which is the bound the project sizes hosts by. | Read by the sessions reviewer. Memory per runtime was not measured and the host's behaviour under that pressure was not traced; the report's figure of `-Xmx512m` per JVM conflicts with N12's measurement ([disagreement 2](#where-the-reports-disagree)). The native reviewer made the same point from the runtime's side (N4). | Cap parked disc menu children per worker in the deployment profile, and end a parked session after a bounded time so a menu call reopens it ([decision 5](#open-decisions-for-the-owner)). |
| S5 | Low | `DiscMenuRuntimeProcess.php:261-267`, `:269-276`, `:139-160`, `:194-227`, `:283`; `bluray_menu.cpp:1128` | Author of a Blu-ray backup with BD-J titles | Disc Java code prints from several threads without pause. `drainErrors()` and `discardOutput()` read until a read comes back empty; only `drainOutput()` has a byte budget. While a drain runs, the session loop does nothing else: no lease renewal, no input, no stop check, and `stop()` reaches its 2-second kill only between drains. The PHP child spins on one core for the length of the drain, and a drain longer than the 15-second lease fails the session while its child still holds the slot. | The sessions reviewer tested the loop on the host with a stand-in shell child, not the runtime. With one writer the longest `read()` was 0.02 s. With 4, 8 and 12 parallel writers on a 16-core host the longest single `read()` in a 12-second sample was 4.5 s, 3.1 s and 5.2 s, against the 0.05 s the loop asks for; no call passed the lease. Whether a JVM reaches these write rates was not tested. The report says the case where writers outlive the kill "needs a runtime that forks"; N3 reproduced a fork. | Give `drainErrors()` and `discardOutput()` a per-call byte budget, as `drainOutput()` has. |
| S6 | Low | `DiscMenuSessionRun.php:250-285`, `:503`; `DiscMenuSessionStore.php:317-339`; `DiscMenuRuntimeProcess.php:394-411`; `menu.cpp:57`, `:173`, `:258-283` | Author of a DVD | A menu domain chains thousands of short program chains by post commands. The runtime closes a presentation at each chain change and stops only at 160,000 read events per navigation; PHP bounds a message's cells at 4,096 but not the number of messages. With N presentations the session row's jsonb state is rewritten N times at a size that grows with N, the push relay sends the growing state to the watching socket on its 50 ms tick, and each presentation is queued for an FFmpeg encode. Ten thousand presentations mean gigabytes of row rewrites and WAL from one menu open. | Plausible. The sessions reviewer read the missing bound in PHP; how many presentations libdvdnav yields for such a disc was not run. | Fail the session when a navigation passes a small presentation count, such as 64 ([decision 7](#open-decisions-for-the-owner)). |
| S7 | Low | `src/Library/Infrastructure/LibraryDiscBackups.php:67-86`; `src/Library/Infrastructure/Scanner/DiscFolderMembers.php:56-75`; `src/Catalog/Infrastructure/VideoService.php:87-93`; `src/Catalog/Infrastructure/VideoPlaybackInformationService.php:27`; `src/Media/Application/Service/DeliveryDecisionService.php:86`; `src/Media/Interface/Controller/OriginalMediaController.php:100`; `DiscMenuSessions.php:61`; `src/Auth/Infrastructure/Security/ApiRateLimitListener.php:64`; `src/Transcode/Infrastructure/Subtitle/SubtitleAssetDelivery.php:44-58` | Author of a folder backup with very many entries, for instance a `BDMV` tree padded with a million empty files, and a signed-in user who may play it | `GET /api/videos/{publicId}/playback-information` for a title of that backup, repeated within the generic limit of 30 a second. A signed subtitle asset URL of such a title has no generic limit, because `subtitle_asset_file` is exempt, and its delivery resolves the source at the start of each request and again after preparation. `resolve()` lists every directory of the tree and takes the real path of every entry, inside a web worker, on every source lookup of a disc title. A large enough tree holds a worker for seconds per request, and a few requests a second hold them all. For an ordinary backup of a few thousand files the walk is an added cost on each of these requests. | The sessions reviewer read the per-request walk. Its duration, and whether it yields to other coroutines, were not measured. The subtitle route needs a disc title whose subtitle key resolves and signs; that step was not traced. | Cache the verdict per backup against the tree's change (the scan's observation or the newest directory mtime) for a short time, and bound the entries walked. |
| S8 | Low | `DiscMenuSessionStore.php:54-83`; `src/Transcode/Infrastructure/Doctrine/TranscodeForeignKeys.php:15-16` | Signed-in user | `POST /api/disc-menus` repeated with one `requestId`. Each open closes the previous session and inserts a new row, under the generic limit of 1,800 a minute only. No statement in `src`, `config`, `bin`, `scripts` or `packages` deletes from `disc_menu_sessions`; only the cascades of the foreign keys remove rows. That is up to 2.6 million rows a day per user, each kept with its last state and its last 32 inputs, in a table with four indexes. Ordinary use grows it too. | Read by the sessions reviewer. | Delete final sessions older than a day in the scheduled cache sweep. |
| S9 | Low | `DiscMenuSessionRun.php:231-235`; `DiscMenuExecutor.php:89-90`, `:126`; `src/Transcode/Infrastructure/Doctrine/Entity/DiscMenuSessionEntity.php:55`; `DiscMenuRuntimeProcess.php:379` | As the sessions reviewer rated it: a runtime that a crafted disc has taken over, because the shipped runtime builds its messages from C strings, which cannot carry a NUL. N5 reproduced a write to the same stream by disc Java code ([disagreement 5](#where-the-reports-disagree)) | `{"type":"error","message":"\u0000"}` on the runtime's output. The parent checks only that the message is a string, copies up to 200 characters of it into the failure and stores it in a jsonb column. PostgreSQL refuses `\u0000` in jsonb, so `finish()` throws inside `fail()` and the exception leaves the child as in S1: the media worker stops. A session still `preparing` keeps its status, so a restarted worker claims it and stops again while the player keeps reading. | The sessions reviewer read the PHP side. The jsonb refusal is PostgreSQL's documented behaviour and was not run. | Store a fixed message for runtime errors, or strip control characters from the copied text, and catch a failing `finish()` in `fail()` so the lease lapses instead. |
| S10 | Low | `DiscMenuSessions.php:57`, `:78-122`; `DiscMenuExecutor.php:108-116` | Signed-in user whose library access an administrator removes | The user keeps sending input and reads to a session opened before the removal. Playback access is checked at open; the read, input, presentation and overlay paths check owner and playback client only; the worker checks the library scope once, at claim. The user keeps navigating the disc's menus and fetching their video and overlays for as long as input continues. Starting a title is still refused, because the transcode start checks access. | Read by the sessions reviewer. | Check the owner's library scope for the session's video in `renew()` or on each read, and fail the session when it no longer holds. |
| S11 | Low | `NativeDiscProbe.php:57-83`; `probe.c:19`; `ProcessExecutor.php:186`, `:210`; `src/Catalog/Application/Service/MovieDiscIngest.php:423-438`, `:150-180` | Author of a disc | A Blu-ray folder or image with thousands of small playlists. PHP accepts every title the probe lists. The probe allows 100,000; the 1 MiB output bound leaves several thousand, and a disc past it is skipped. One backup makes thousands of FFprobe runs in the ingest handler, thousands of Video rows, and an extra on the movie for every title of 30 seconds or more that probes. A title whose probe failed is probed again by each later ingest of the backup. | Read by the sessions reviewer; how often a backup is ingested again was not traced. | Bind at most a fixed number of titles per backup, longest first, and record a failed probe against the disc revision so it is not repeated ([decision 7](#open-decisions-for-the-owner)). |
| S12 | Low | `src/Transcode/Domain/ValueObject/QualityTier.php:116-139`, `:142-148`, `:178-181`; `src/Transcode/Infrastructure/Auth/AuthorizedPlayback.php:319`; `src/Transcode/Application/DTO/RequestedQuality.php:40-45` | Signed-in user, once a library holds a source far wider than its height's tier | `POST /api/stream/sign` with `"qualityTier": "source"` for a 5120x1440 file, or for a crafted 8192x360 file. The source quality qualifies through the smallest tier at least as tall as the frame, and any source frame of at least 2 by 2 is accepted. The start is admitted as 1440p, or as 360p, and encodes 7.4 or 2.9 million pixels a frame: twice the 1440p tier, or twelve times the 360p tier the stream budget qualified. The encode still takes one slot. Width and height reach FFmpeg as integers. | The sessions reviewer read the arithmetic; the encode was not run. | Qualify the source quality through the smallest tier whose pixel count covers the frame's, not its height ([decision 9](#open-decisions-for-the-owner)). |
| S13 | Low | `DiscMenuExecutor.php:120-125`, `:82-85` | Author of a disc, and a signed-in user who opens its menu repeatedly | A disc whose runtime writes at least 64 KiB of error output and then fails, and `POST /api/disc-menus` for it in a loop. About 64 KiB of disc-chosen text per failed session reaches the worker's log at `warning`, as often as a worker can start a session. Worker containers keep the Docker daemon's default log driver, which the threat model lists as a residual. | Plausible; the sessions reviewer did not measure the rate. The native reviewer read the same sink from the runtime's side: the logged tail is whatever the disc's Java code printed (N5). | Log the last 4 KiB, and keep the full tail at `debug`. |

### libbluray 1.3.4 and its missing fixes

The worker image built from `d97f1e6bb` holds Debian trixie's `libbluray2 1:1.3.4-1+b2`,
`libbluray-bdj 1:1.3.4-1` and `libudfread0 1.1.2-1+b2`, and the menu runtime, the probe
and FFmpeg all link the same `libbluray.so.2`. The reviewer established this with
`dpkg-query -W` and `ldd` in a throwaway container of that image (`7ecdfc02cc69`)
without network. The BD-J archives are Debian's 1.3.4 ones
(`/usr/share/java/libbluray-j2se-1.3.4.jar`, `libbluray-awt-j2se-1.3.4.jar`) and the
Java runtime is 21.0.13. Debian's source is upstream 1.3.4 with one documentation
patch: the reviewer matched the `.dsc` SHA-256 values and found only the generated
`bluray-version.h` in a `diff -rq` of `src/` against `git archive 1.3.4`, and the lead
read that Debian's 1.3.4-1 source carries the one patch
`0001-Do-not-download-image-from-the-web.patch`.

Upstream has 134 commits between tag `1.3.4` (`bb5bc108`, 2022-11-04) and `1.5.2`
(`9a9f9c7c`, 2026-12-01). The reviewer read the diff of every one that touches `src/`
and counted a fix when its diff changes memory safety, integer handling, bounds,
parser robustness or BD-J access.

- **30 fixes are missing** from the shipped library: 28 in the C code and 2 BD-J
  constructor-visibility changes. "Missing" rests on the source identity above and on
  each fix cherry-picking onto tag `1.3.4` with a non-empty diff and no conflict. For
  each row with a line reference the reviewer also read the unguarded code.
- **23 of the 28 C fixes reach the menu runtime**, 12 FFmpeg's `bluray:` input (L8 to
  L14 and L17 to L21) and 10 the probe (the same without L13 and L14). 5 are not
  reachable as Baander calls the library.
- **One is a heap write** (L1), reachable only in the menu runtime. The rest are
  out-of-bounds reads, null dereferences, undefined behaviour, a leak and allocation
  limits.
- **Debian carries none of them as a patch.** Trixie and bookworm have `1:1.3.4-1`,
  forky and sid `1:1.5.0-3` (sid also `1:1.4.1-2`), with no trixie-backports,
  -security or -updates version. Sid's `1:1.5.0-3` carries only the documentation
  patch, so no Debian release has the 1.5.1 or 1.5.2 fixes.
- **The lead checked three of them** in upstream's history: `864cd2f6` (L1) and
  `3357d079` (L8) are first contained in tag 1.5.1 and `6ce447b7` (L4) in 1.5.2, and
  none is in tag 1.3.4. In Debian's source the lead read that `_join_fragments` in
  libbluray `src/libbluray/decoders/graphics_processor.c` copies `p2->len - data_pos`
  bytes with unsigned arithmetic and no check that `p2->len` exceeds `data_pos`, which
  is what `864cd2f6` guards.

The attacker in every row is the author of a Blu-ray backup, as a folder or an ISO.
No row was triggered: exploitability is the reviewer's reading of the code. The
proposed fix for all rows is one of the
[options](#libbluray-options-and-recommendation) below. Each process reaches the
library at a different moment:

| Process | Started by | libbluray calls | What reaches the defects | Trigger |
| --- | --- | --- | --- | --- |
| `baander-disc-probe` (P) | `NativeDiscProbe.php:27-31`, 10 s timeout | `bd_open`, `bd_get_disc_info`, `bd_get_titles(TITLES_ALL, 0)`, `bd_get_title_info(i, 0)` for every playlist | Every `.mpls` and `.clpi` is parsed; an ISO goes through libudfread | A library scan, with no viewer action. Inferred: the scan path was not traced |
| FFmpeg `bluray:` (F) | Native execution daemon, `NativeExecutionDaemon.php:326-327` | `bd_open`, `bd_get_disc_info`, `bd_select_playlist`, `bd_select_angle(0)`, `bd_read`, `bd_seek`, `bd_get_title_size` | One playlist and its clips; seeks. No graphics decoding, no HDMV VM, no BD-J | Playing or transcoding a title of the backup |
| `baander-disc-menu` (M) | `DiscMenuRuntimeProcess.php:111-117` | `bd_open_disc`, `bd_register_overlay_proc`, `bd_register_argb_overlay_proc`, `bd_play`, `bd_read_ext`, `bd_user_input`, `bd_mouse_select`, `bd_menu_call`, `bd_seek`, `bd_seek_time`, `bd_get_playlist_info(…, 0)` | Everything above plus IG decoding, the HDMV VM and BD-J | Opening the disc's menu |

The L numbers are the reviewer's own row numbers; the rows are sorted by severity.
Dates are author dates.

| Id | Upstream commit | Date | What it fixes | Unguarded code in the shipped 1.3.4 | Reaches | Severity for Baander |
| --- | --- | --- | --- | --- | --- | --- |
| L1 | `864cd2f6` graphics_processor: Fix OOB write on invalid input | 2026-08-05 | A second segment fragment shorter than its header makes `p2->len - data_pos` wrap; `memcpy` then copies about 4 GiB onto the heap | `decoders/graphics_processor.c:113` (length), `:128` (`memcpy`), `:182` (unconditional call) | M only: the IG stream of a clip, through `bd_read_ext` → `gc_decode_ts` (`bluray.c:2047`) and the IG sub-path preload (`bluray.c:2345`) | High. The only write: heap corruption whose outcome beyond a crash was not determined. The reviewer infers two shapes. A second fragment shorter than its header (six bytes suffice) makes the copy run about 4 GiB until it faults. When both fragments are short and their lengths sum to one less than the header, `realloc` is called with size 0, which in glibc frees the buffer, and the error path keeps the stale pointer (`:115-125`), so the buffer is used and freed again. The second shape needs stale bytes in the unzeroed PES buffer (`m2ts_demux.c:98`, `:192`) to pass the sequence test; whether a disc can arrange that was not established |
| L4 | `6ce447b7` graphics_controller: check the cropping rectangle | 2026-11-20 | Crop rectangle taken from the stream unchecked | `decoders/graphics_controller.c:619-631`; `decoders/rle.c:91-93` walks `crop_y` lines with no end | M: composition objects of IG page effects (`graphics_controller.c:1343`, `:1369`) | Medium. Heap read of unbounded length, ending in a crash or in an image handed to Baander's decoder. N11 is the same defect read at Baander's end (below the table) |
| L8 | `3357d079` _fill_mark(): sanitize clip_ref | 2026-08-06 | A playlist mark's play item reference indexes the clip list unchecked | `bdnav/navigation.c:549`; read unchecked at `bdnav/mpls_parse.c:725`; reused at `navigation.c:842`, `:884` | M, P, F at every playlist open. In M the stored reference is used again when HDMV or BD-J seeks to a mark (`bluray.c:3545`, `:3562`, `:1254`), which makes an out-of-range clip the current clip | Medium. Heap read at open in all three; crash with marks and no play items. Inferred: in M the stray clip pointer is then dereferenced further |
| L9 | `c185c9b0` _parse_ep_map_stream(): clamp ref_ep_fine_id | 2026-08-05 | 18-bit fine-table index stored unchecked | `bdnav/clpi_parse.c:340`; used at `:476`, `:501`, `:560` | M, P, F | Medium. Heap read up to 2^18 entries past the table |
| L10 | `f69ecfc3` clpi_lookup_spn(): empty ep_fine table | 2026-08-05 | Fine table used when empty | `clpi_parse.c:458-476` | M, P, F | Medium. Heap read |
| L5 | `ad31fd1f` _decode_rle(): end runs with their line | 2026-11-20 | Runs may cross line ends; only the pixel total was checked | `decoders/pg_decode.c:139-180` | M | Low to medium. Feeds L4. Baander's own decoder refuses a crossing run (`bluray_overlay.h:136`) |
| L11 | `9be605a5` clpi_find_stc_spn(): lower bound for stc_id | 2026-08-05 | Negative index into the STC sequence | `clpi_parse.c:429-430` | M, P, F | Low to medium. Read before the table |
| L12 | `45f95490` clpi_lookup_spn(): negative map index | 2026-08-06 | Index -1 | `clpi_parse.c:527-528`, `:538` | M, P, F | Low to medium |
| L13 | `734e1bb8` clpi_access_point(): no stream entry | 2026-08-05 | `entry[0]` of an empty table | `clpi_parse.c:556` | M, F (seeks, position queries) | Low to medium. Null dereference |
| L14 | `8f311271` clpi_access_point(): negative map index | 2026-08-06 | Index -1 | `clpi_parse.c:590`, `:628` | M, F | Low to medium |
| L2 | `b30174dd` graphics_processor: skip too short segments | 2026-08-05 | Sequence descriptor read without a length check | `graphics_processor.c:164`, `:179` | M | Low. Stale bytes inside the buffer's own allocation |
| L3 | `bf835c49` m2ts_demux: buffer overread when parsing PTS/DTS | 2026-08-05 | PTS and DTS read without checking the PES header length | `decoders/m2ts_demux.c:183`, `:186` | M (the demuxer is called only from `graphics_processor.c:629`) | Low. A few bytes past a 188-byte packet |
| L6 | `9bf4df65` _decode_rle(): signed integer overflow | 2026-08-06 | `width * height` in `int` | `pg_decode.c:125-127` | M | Low |
| L7 | `70ba7d4b` _decode_rle(): limit initial allocation | 2026-08-06 | Allocation sized by declared dimensions | `pg_decode.c:127-132` | M | Low. Up to about 2 GiB requested |
| L15 | `ad0c4472` Use correct angle | 2026-08-06 | A play item's clip array indexed with the title's angle | `navigation.c:552` | M, when the disc changes the angle (BD-J `selectAngle`, or the HDMV register write at `hdmv/hdmv_vm.c:730` restored at `bluray.c:3113`) | Low. One byte read past the array |
| L16 | `d6ff1bb2` Check for empty playlist | 2026-01-20 | Searches index an empty clip list | `navigation.c:930`, `:1043-1046` | M; whether a disc can line it up was not determined. Not P. Not F: `_open_playlist` fails first (`bluray.c:2457`, `:619`) | Low. Crash |
| L20 | `ea2abbbb` mpls_parse: NULL dereference in subpath cleanup | 2026-08-04 | Only after a failed `calloc` | `mpls_parse.c:679-687` | M, P, F | Low |
| L21 | `71c5324e` mpls_parse: Fix leak (DV streams in STN) | 2025-12-24 | Leak per playlist parse | Allocated at `mpls_parse.c:390-403`, not freed in `_clean_stn` (`:413-435`) | M, P, F | Low |
| L17 | `3626f53c` Fix possible integer overflow | 2026-01-20 | 32-bit wrap of file offsets in three parsers | `clpi_parse.c:345`, `mpls_parse.c:899`, `extdata_parse.c:62` | M, P, F | Informational. A seek to a wrapped offset in the same file |
| L18 | `676f5e00` extension data start address type | 2026-01-20 | Signed type for an unsigned field | `extdata_parse.c:30`, `:38`, `:50` | M, P, F | Informational |
| L19 | `9adf622c` bits: failed seek/read in refill, with its refactor `fe78b158` | 2026-08-06 | Read result used as a size unchecked | `util/bits.c:224`, `:251` | M, P, F (every metadata parse) | Informational. The reviewer found no over-read (correction 2 below) |
| L22 | `4d5c25e7` hdmv_vm: integer overflow in GOTO | 2026-01-19 | `pc = dst - 1` | `hdmv/hdmv_vm.c:1086`; `pc` is `uint32_t` (`:52`) | M | Informational. Defined unsigned wrap |
| L23 | `c43cb8be` hdmv_vm: avoid UB in shifts | 2026-08-04 | Shift counts of 32 or more | `hdmv_vm.c:1172-1175` | M | Informational |
| L24 | `28bc30ad` nav_mark_search(): range check | 2026-08-06 | Off by one | `navigation.c:878` | None: the caller checks first (`bluray.c:1862-1863`) | Not reachable |
| L25 | `8491b2a2` nav_chapter_search(): range check | 2026-08-06 | Off by one | `navigation.c:836` | None: callers check first (`bluray.c:1774-1775`, `:1801-1802`) | Not reachable |
| L26 | `e47acdb7` nav_title_open(): angle range | 2026-08-06 | Angle argument unchecked | `navigation.c:746` | None: every caller passes 0 (`bluray.c:2507`, `:2522`, `:2563`, `:3530`; Baander's `bluray_menu.cpp:521` and `probe.c:491`; BD-J native `:206`) | Not reachable |
| L27 | `eb96f039` sound_parse: 64-bit offsets | 2026-08-04 | 32-bit wrap | `bdnav/sound_parse.c:200` | None: `sound_get` is called only from `bd_get_sound_effect` (`bluray.c:3869`), which nothing calls | Not reachable |
| L28 | `166ffc08` bits: check bs_read() bits count | 2026-08-06 | Count above 32 | `util/bits.c:171-229` | None: every caller passes a literal of 32 or less, except the splitting helper at `decoders/ig_decode.c:270` | Not reachable |

- **L4 and N11, the crop rectangle from both ends.** The native reviewer's N11 (Low,
  plausible, read on both sides and not reproduced) is where Baander reads the result:
  `IndexedPlane::draw` at `bluray_overlay.h:125-144` reads `height` rows from `runs`
  (`bluray_menu.cpp:295`). For an interactive-graphics effect whose composition object
  sets the crop flag with `crop_x == crop_y == 0` and `crop_w == object->width`, the
  callback receives `h = crop_h` from the disc together with the uncropped bitmap, and
  nothing compares `crop_h` with the object's height (libbluray
  `decoders/graphics_controller.c:599-637` and `:1343`; `pg_decode.c`,
  `pg_decode_composition_object`). A zero-width object has the same shape, because
  `_decode_rle` accepts any number of end-of-line elements. The attacker is the author
  of an HDMV menu page with an effect sequence whose crop height exceeds its object.
  `draw` reads run-length elements beyond the object's heap allocation until one fails
  its row check, then reports invalid graphics and the session ends; a read that runs
  off a mapping would crash the runtime instead. Both reviewers judge disclosure of
  heap content through the overlay unlikely, because stray bytes reach the plane only
  while they happen to form valid rows. The libbluray report does not mention N11. It
  records that reviewer's own reading of `bluray_overlay.h:125-144` against
  `graphics_controller.c:619-630`, which confirmed two observations of the earlier
  triage: the loop has no element count, and with a width of 0 a zero-length run
  always ends a row. Neither reading was tested.
  Proposed fixes: the native reviewer asks for a patch that clamps the crop rectangle
  to the object before the callback; the libbluray reviewer recommends the upstream
  fix, which drops composition objects with a bad crop rectangle, and a `width > 0`
  requirement in `IndexedPlane::draw`.
- **Two BD-J changes, missing and without security effect for Baander.** `5bf465d4`
  (2026-08-04, EventManager: make constructor protected; disc code could construct its
  own `EventManager`) and `64bcf07f` (2026-08-04, NPTRate: make constructor
  package-private; API conformance). They are missing because the 1.3.4 jar is
  Debian's, and they are reached by a BD-J title. The reviewer rates both "None": all
  Xlets of a disc come from the same author.
- **Commits the reviewer looked at and did not count.** `448f8960` (BD-J, 2026-10-06)
  runs a JAR whose signature cannot be verified as an unsigned application instead of
  refusing it; it loosens behaviour and is not a fix. `d4eedb2b` adds a length check
  before a `memcmp`; upstream says "There was no buffer overread (buffer is always 256
  bytes or larger)", so the reviewer keeps it in the patch series and out of the 28;
  counting it gives 29 C commits. `e106dd9c` ("Fix filesystem hooking in Java 25")
  applies to Baander's Java: `java.io.File` names the field `FS` in 21.0.13 already
  (OpenJDK `jdk-21.0.13-ga`, `File.java:155`), so 1.3.4's lookup of `fs` fails
  (`bdj/java/java/io/BDFileSystem.java`, `init0`) and logs an error. The reviewer does
  not count it on an inference: the wrapper is installed anyway by libbluray's patched
  `DefaultFileSystem`, and access checks sit in `BDJSecurityManager`, not in the hook.
  N1 reproduced that this manager is not in force. Counting both gives 32 missing
  commits instead of 30. `a15ed91b` (`DSMCCObject.unload`) is functional, and
  `0cceceea` enlarges `BD_ARGB_BUFFER` for a plane 1.5.0 introduces. Also functional:
  `ea3e318b`, `1398cc90`, `955a0e56`, `a5bcac55`, `5a652116`, `f3c13c6e`, `46135354`,
  `dc73a3d0`, `99145eab`, `4c785b60`.
- **Two open CVEs that 1.5.2 does not fix.** The Debian security tracker lists both as
  "undetermined" for bookworm, trixie, forky and sid, and
  `git log 1.5.1..1.5.2 -- src/libbluray/bdnav/clpi_parse.c` is empty. CVE-2026-112282:
  `clpi_access_point()` with an empty fine table. At 1.5.2 the function checks only
  the stream count (`clpi_parse.c:572-582`) and the 1.5.1 clamp skips an empty table;
  the shipped 1.3.4 has it at `clpi_parse.c:556-560`; it reaches M and F.
  CVE-2026-112283: `_parse_extent_start_points()` allocates and fills `num_point`
  32-bit entries from a 32-bit count (1.5.2 `clpi_parse.c:656-674`, shipped 1.3.4
  `:639`); it reaches M, P and F and exhausts memory and CPU. Whether a fix exists
  outside the public repository was not determined.
- **libudfread 1.1.2 parses every ISO before libbluray sees a file**, in all three
  consumers. Upstream hardened it in August 2026, after its last tag (1.2.0); the
  ChangeLog at `b0bc695` calls that work 1.3.0 and it is untagged. The reviewer read
  these in 1.1.2: a self-referencing allocation extent loops forever and can grow the
  descriptor array each pass (`src/udfread.c:880-913`; fixed by `b83d45d`); the
  descriptor count is added in 32 bits before `realloc` (`src/ecma167.c:365`;
  `42f133a`, which upstream calls an OOB write, though the reviewer infers that
  reaching the wrap needs about 2^32 descriptors of 12 bytes, so memory runs out first
  on ordinary hosts); a Volume Descriptor Pointer loop has no bound
  (`src/udfread.c:412-415`; `78a0896`); a zero extent length starts a runaway scan
  (`src/udfread.c:1062`; `c9c260f`); and the directory cache is not thread safe
  (`2d55d71`), which matters once BD-J threads open files. libbluray 1.5.2 pins its
  bundled libudfread at `139a219` (2025-09-02), before that work, and Debian has
  `1.1.2-1` in trixie, `1.2.0-3` in forky and `1.2.0-4` in sid, so no released
  combination has it. The reviewer read 13 of about 25 candidate diffs.
- **The decryption libraries** `libaacs0` and `libbdplus0` are N7.
- **FFmpeg runs without Landlock or seccomp, as the reviewer read it.** It reaches L8
  to L14 and L17 to L21, the two CVEs, libudfread and libaacs. The reviewer read that
  every caller of `FFmpegArguments::videoSourceClause` hands its command to the native
  execution client, or to a plain `proc_open` (`ProcessExecutor.php:130`) where no
  client is configured, which is no more confined. The daemon starts FFmpeg with
  `proc_open`, with `PATH`, `LANG`, `LC_ALL` and standard input from `/dev/null`,
  behind `setsid`, `nice` and `choom` (`NativeExecutionDaemon.php:326-327`,
  `:448-449`). A search of `src`, `scripts`, `bin` and `packages/baander-deployment`
  for Landlock, seccomp, capability and security-option settings found only the
  container flags `--cap-drop ALL --security-opt no-new-privileges`
  (`DeploymentContainerRecipe.php:194`) and their inspection
  (`DockerWorkerContainment.php:132-137`). The execution container's
  environment holds `APP_SECRET`, `DATABASE_URL`, `REDIS_URL` and the other runtime
  secrets (`docs-book/part-1-operator-guide/workers/worker-deployment.md:244-290`).
  Inferred and not tested: code running in FFmpeg could read another process's
  environment through `/proc`, read whatever `www-data` can read, and open connections
  on the worker network. Through libbluray the reviewer found reads, crashes and
  exhaustion, and no write except the libudfread one that needs tens of gigabytes, and
  infers that the realistic outcome is a failed or hung transcode. FFmpeg decodes
  every file of every library in the same unconfined process; the reviewer notes that
  as a separate piece of work.
- **The probe** has a single Landlock layer (read within the backup), the same seccomp
  filter (`confinement.h:180-213`), three environment variables
  (`NativeDiscProbe.php:30`) and a 10 s timeout. It reaches only reads, crashes and the
  libudfread loops, and a crash or timeout makes it return no metadata for that
  backup. It runs through `ProcessExecutor::exec` with a replaced environment
  (`ProcessExecutor.php:48-60`, `:130`); in which process and container was not
  determined.

### Corrections to the earlier libbluray triage

Item 4 of the [Trimmed Java runtime checkpoint](#trimmed-java-runtime-checkpoint-2026-12-02)
carries the counts of an earlier triage: 30 of 31 security-relevant fixes missing, 25
of them in code the menu runtime reaches. The reviewer assembled the fix list from the
diffs before opening that triage, then compared.

Confirmed: the 134 commits and the same 28 C commits; 30 fixes missing; the runtime
reaching 25 (23 C and 2 BD-J), the probe 10 and FFmpeg 12; `864cd2f6` as the most
serious; no Debian patch, for trixie by source identity and for sid by the same single
patch on 1.5.0; the two CVEs open at tag 1.5.2; and unchanged signatures for the
functions Baander and FFmpeg call, for the declarations the reviewer diffed in
`bluray.h` (`bd_select_stream` changes its return type and nobody calls it). 1.5.2
needs libudfread 1.2.0 or newer (`meson.build:198`) and trixie has 1.1.2, but Meson
builds the `contrib/libudfread` subproject when the system has none, so trixie's
version does not block a build that supplies that source. The soname and the build
system change: 1.3.4 is libtool 6:3:4, `libbluray.so.2` (`libbluray.so.2.4.3` in the
image); 1.4.0 is `3.0.0`, 1.4.1 `3.1.0` and 1.5.0 to 1.5.2 `4.0.0`; autotools were
removed in `a3230e67`.

Corrected:

1. **"30 of 31".** The 31st commit, `448f8960`, is not a security fix; it relaxes JAR
   handling. The count is 30 missing fixes: 28 in C and 2 BD-J visibility changes
   without security effect here. Of the 28, the reviewer rates 5 as informational
   (L17, L18, L19, L22, L23).
2. **The outcome of `9adf622c`.** The triage inferred a read past the reader's 32 KiB
   buffer after a failed read. The reviewer read the opposite: a failed read returns
   -1, `bs->size` becomes `SIZE_MAX`, `bb_init` sets `p_end = p_start - 1`
   (`util/bits.c:38-44`), and `bb_read` stops at `bb->p >= bb->p_end` (`:189`). That
   relies on pointer wrap-around, which is undefined behaviour, but the reviewer found
   no over-read.
3. **Readable paths.** The triage lists the Java runtime's `/etc` configuration among
   the granted reads. At `d97f1e6bb` it is not granted: `javaRuntimeReads()`
   (`bluray_menu.cpp:126-140`) lists `/opt/baander/java`, `/usr/lib/<multiarch>`,
   `/etc/ld.so.cache`, `/etc/fonts`, `/usr/share/fontconfig`, `/usr/share/fonts`,
   `/var/cache/fontconfig` and the libbluray archives.
4. **Heap bytes in an overlay image.** Possible in principle, small in practice (see
   L4 and N11).

Item 4 also dates 1.3.4 to December 2022; the reviewer gives the tag as `bb5bc108`,
2022-11-04. Not rechecked: the triage's "Behaviour changes to re-qualify" list, its
struct-by-struct API comparison and its reading of the user-operation mask code in
1.5.2.

### libbluray options and recommendation

Feasibility as the reviewer checked it: trixie has meson 1.7.0-1, ninja 1.12.1-1 and
ant 1.10.15-1; 1.5.2 needs Meson 0.60 or newer and, for the archives, ant and a JDK
(`src/libbluray/bdj/meson.build:6-10`); the 1.3.4 tarball ships a generated `configure`
with `--disable-bdjava-jar`; and the archive name carries the version
(`bdj/bdj.c:57`), so a patched 1.3.4 keeps loading Debian's
`libbluray-j2se-1.3.4.jar`.

| Option | Closes | Needs and costs | Leaves open |
| --- | --- | --- | --- |
| A. Build libbluray 1.5.2 in a builder stage, in place of the Debian package | All 28 C fixes and the 2 BD-J ones | A Meson build pinned by commit; libudfread 1.2.0 or newer from source, as the bundled subproject or as its own stage; the BD-J archives built with ant and the JDK the Java stage already has, installed under `/usr/share/java` because the Landlock list names that path (`bluray_menu.cpp:132-137`); the runtime and probe rebuilt; FFmpeg rebuilt against `libbluray.so.4`, with `docker/ffmpeg/Dockerfile:227` and `docker/ffmpeg/runtime-packages.txt` changed; third-party notices updated. Behaviour changes to re-qualify against the fixtures and real discs: 1.4.1 adds user-operation restriction levels; 1.5.2 ends button commands after a link command, skips the rest of a clip after its OUT time, stops initialising "present" applications and starts the JVM with `-Xrs`; 1.5.2 also runs JARs with unverifiable signatures as unsigned (`448f8960`), so more discs start and more disc code runs | Both CVEs; libudfread's 2026 hardening, unless libudfread is built from its untagged master; future releases still have to be followed by hand |
| B. Carry the fixes as patches on 1.3.4 | The 28 C fixes. The 2 BD-J changes can stay out: they need the archives rebuilt and bring nothing here | One builder stage that builds the 1.3.4 tarball with the series (autotools, `--disable-bdjava-jar`, Debian's `libudfread-dev`, `libxml2-dev`, `libfreetype-dev`, `libfontconfig-dev`), or a rebuilt Debian source package with the series in `debian/patches`. The result replaces `libbluray.so.2` for all three consumers. It keeps the soname, the ABI, Debian's 1.3.4 archives, the FFmpeg binary as built and the runtime's behaviour, except that `ad31fd1f` normalises line ends in decoded images (upstream: conforming images do not change) and `6ce447b7` drops composition objects with a bad crop rectangle. Evidence that it is cheap: the 28 fixes plus `fe78b158`, `d4eedb2b` and the cosmetic `d9b92792` apply to tag 1.3.4 in upstream order with no conflict, and the C-only cumulative diff is 13 files, +203/-62. Not compiled and not run | Both CVEs, unless two small local checks are added (an empty-table guard in `clpi_access_point` like `f69ecfc3`'s, and a bound on `num_point`); libudfread 1.1.2; every later upstream fix needs a manual backport |
| C. Keep the Debian package and tighten confinement | No defect; it bounds the consequences | Menu runtime: address-space, process and CPU limits; a seccomp allow list in place of the deny list; a cap on the scratch as a whole; killing the runtime's whole process group or denying `fork`, so that no descendant outlives the session. The reviewer calls an allow list under a JVM laborious to get right. FFmpeg: a launcher that applies Landlock (read the source, write the output, no network) before `exec`. Hardware encoders need device `ioctl`s, so the filter cannot be the runtime's. The reviewer calls this valuable well beyond discs and a project of its own | Every defect. The write stays reachable, and so do the crashes |
| D. Stop installing `libaacs0` and `libbdplus0` | Two parsers, which the reviewer calls unmaintained, that attacker-supplied AACS files reach in FFmpeg and in the layer-1 runtime (N7) | `--no-install-recommends` at `Dockerfile:113`; the FFmpeg image's own install at `docker/ffmpeg/Dockerfile:314` already has it. With libaacs present, FFmpeg's `bluray:` input could in principle decrypt an AACS backup if an operator supplied a key file. The README says encrypted backups are refused, the reviewer found no documented use, and whether anyone relies on it was not determined. The flag also drops any other recommended package of that list, so the image's package set should be diffed | The libbluray defects |
| E. Wait for Debian | Nothing | None | The reviewer sees no sign of movement: the CVEs are "undetermined", sid sits at 1.5.0 without the 1.5.1 fixes, and trixie would need a security upload of a 2022 release |

The report's text says 35 commits were cherry-picked onto tag `1.3.4` with no
conflict and names 31 of them for option B. The reviewer's series list accounts for
the difference: the 28 fixes, `fe78b158`, `d4eedb2b`, `d9b92792` and four BD-J commits
(`a15ed91b`, `5bf465d4`, `64bcf07f`, `e106dd9c`).

The reviewer recommends option B now: build libbluray 1.3.4 with the 28 C fixes, and
with `fe78b158` and `d4eedb2b`, in a builder stage, and use that library for the
runtime, the probe and FFmpeg. The reviewer would add the two small checks for the
open CVEs to the same series and a `width > 0` requirement to `IndexedPlane::draw`,
and verify with `make check` including the `BLURAY_FIXTURES` drives and the FFmpeg
disc capability gate. Then, as separate work: option A when the menu runtime can be
re-qualified against 1.5.x, which replaces the patch series with a pin (given the
pre-release policy the owner may prefer to go there directly, at the price of the
FFmpeg rebuild and the behaviour changes); libudfread built from upstream with the
August 2026 hardening, or 1.1.2 patched, since neither option A nor B covers it; and
confining FFmpeg.

### Where the reports disagree

The three reports were written separately. Where they contradict each other or rest
on different premises, both statements stand here and none has been resolved.

1. **Whether a Java security manager is in force.** The libbluray reviewer inferred
   that it is: libbluray 1.3.4 refuses to start BD-J without its security manager and,
   on Java 18 and newer, installs it through a reflection workaround (libbluray
   `bdj/java/org/videolan/Libbluray.java:135-158`, `:392-395`); the method it calls,
   `System.implSetSecurityManager`, exists in OpenJDK `jdk-21.0.13-ga`
   (`System.java:437`); and the repository's BD-J fixture drive needs BD-J to start.
   That reviewer did not run it and lists it as not verified. The native reviewer ran
   it and got `getSecurityManager -> null` (N1). The libbluray report's reason for not
   counting `e106dd9c` leans on the same manager. Both reports name Landlock and
   seccomp, not the manager, as the boundary.
2. **How much heap a BD-J runtime gets.** S4 quotes `-Xmx512m`, 128 MiB of metaspace
   and 64 MiB of code cache from `bluray_menu.cpp:1134-1137`. The native reviewer
   measured `Runtime.maxMemory() = 259522560` in the Xlet, because libbluray's own
   `-Xms256M -Xmx256M` are read after `JAVA_TOOL_OPTIONS` and win (N12). S4's memory
   per runtime was not measured.
3. **What a compromised menu runtime reaches.** The libbluray reviewer concludes that
   the confinement "holds against a full compromise of that process for files,
   network, credentials and signals", that it affects other sessions "Not by signal.
   By resources, yes", and that "a compromise of the menu runtime costs that session,
   and resources shared with others". The native reviewer reproduced the end of
   another process and of the container's first process through `prlimit64` (N2), and
   reads of file metadata and file names outside the grants (N6). The two agree on
   the rest: neither found a read of file contents outside the grants or network
   access, and both read that the runtime's environment holds no credentials.
4. **How severe the crop rectangle is.** The libbluray reviewer rates L4 Medium, for
   the library's own unbounded heap read. The native reviewer rates N11 Low and
   plausible, for the read in Baander's `draw`. N11 asks for the libbluray reviewer's
   confirmation; the libbluray report was not written in answer to it.
5. **Who can reach S9, and the kill case of S5.** S9 names a runtime that a crafted
   disc has taken over, because the shipped runtime cannot send a NUL. N5 reproduced
   disc Java code writing well-formed messages onto the protocol stream as shipped.
   S5 says the case in which `stop()` did not return within 10 seconds needs a
   runtime that forks; N3 reproduced a fork. Nobody ran either combination, and
   neither S rating was revisited.
6. **Whether a presentation is bounded.** The sessions report, under the web client,
   says "A presentation blob has no client-side size cap; the server's
   per-presentation capture limit bounds it", and names no line for that limit. N5
   says the native budgets, the 256 MiB presentation among them, do not bound what a
   BD-J session sends, and that the parent appends cells with no cap on count or
   session bytes.

### Checked and found sound

The native reviewer found no critical defect: no read of file contents outside the
grants, no network access and no code execution outside the runtime's Landlock
domain. For code a disc runs inside the Blu-ray runtime, these were contained when
measured with the probe disc: reading file contents outside the backup, the scratch,
the Java runtime, the multiarch library directory and the font and linker-cache
files; writing, creating or removing anything outside the scratch; links, sockets,
FIFOs and device nodes anywhere; mode, owner, time and xattr changes; executing any
file; any
socket, `io_uring`, `ptrace`, `process_vm_*` and every `ioctl`; `kill`, `tkill`,
`rt_sigqueueinfo`, `rt_tgsigqueueinfo`, `pidfd_send_signal`, `tgkill` outside the
process and `F_SETOWN`/`F_SETSIG`; raising `RLIMIT_FSIZE` again; and credentials,
since the environment holds `PATH`, `JAVA_TOOL_OPTIONS` and `XDG_CACHE_HOME` only. New
user namespaces were refused in that test only because Docker's own profile refused
`unshare`: outside the calls the deny list names, the filter is as strong as the
container runtime's profile. The libbluray reviewer names what that leaves to the
kernel (`unshare`, `bpf`, `keyctl`, `perf_event_open`, SysV IPC and others) and read
that worker containers are created with `--cap-drop ALL --security-opt
no-new-privileges` and no seccomp option (`DeploymentContainerRecipe.php:194`), so
that Docker's default profile should apply on top; that is inferred, not verified.
The native reviewer read these and found them sound:

- **Descriptors and environment.** `close_range(3, UINT_MAX)` runs before the source
  is opened (`probe.c:577`, `menu.cpp:684`, `bluray_menu.cpp:1095`), and the parent
  passes `PATH` only (`DiscMenuRuntimeProcess.php:116`), so libbluray's environment
  switches (`LIBAACS_PATH`, `LIBBDPLUS_PATH`, `BDJ_JVM_DEBUG`, `BD_DEBUG_FILE`) and
  `JAVA_HOME` are out of reach.
- **Source pinning and fail-closed order.** `openat2` with
  `RESOLVE_BENEATH | RESOLVE_NO_MAGICLINKS`, an `O_PATH` descriptor, the Landlock rule
  on that inode and opens through `/proc/self/fd` (`confinement.h:30-48`, `:180-208`).
  Landlock below ABI 3, a failed rule, a failed `restrict_self` or a failed filter
  stops the helper before a disc library is called.
- **Filter program.** Architecture check with `KILL_PROCESS`, the x32 range refused,
  and the jump offsets of the `fcntl` and `tgkill` blocks verified by hand
  (`confinement.h:91-166`).
- **Scratch.** Opened with `O_NOFOLLOW`, owner and mode checked
  (`bluray_menu.cpp:1106-1112`). The grant has no `MAKE_SYM` and no `REFER`, so disc
  code cannot plant a symbolic or hard link to a file outside for the parent's
  cleanup to follow.
- **Baander's own parsers and `probe.c`.** `spu.h`, `forEachPrivateStream`,
  `overlay.h`, `menu_protocol.h`, `bluray_overlay.h` (`fitsPlane` on every draw and
  wipe, planes at most 4096×4096, 63 button areas) and the title, stream and clip
  indexes in `bluray_menu.cpp`. Every table index in `probe.c` is checked against the
  count libdvdread allocated; its 64-bit products can wrap for an absurd cell length
  into a wrong number that the parent's ordering check rejects.
- **Command input and output budgets.** 128-byte lines, bounded `sscanf` widths and
  coordinates checked before the cast (`bluray_menu.cpp:892-944`). For a runtime that
  runs its own code: 1 MiB chunks, 2 MiB overlays, 96 MiB (DVD) and 256 MiB (Blu-ray)
  presentations, 160,000 blocks or 1 GiB per navigation.
- **Image.** Both helpers and the Java runtime are owned by root and not writable by
  `www-data`; the Java launcher directory is removed; the gate script takes no input
  from a disc; the package's tests are removed from the production stages
  (`Dockerfile:697`).

The sessions reviewer found no path by which one user reads or drives another user's
session, and no disc-derived or user-derived value that reaches a shell, an FFmpeg
option position or SQL text. One user's start can end another user's menu only under
the 70-minute slot rule the
[threat model](docs-book/part-2-developer-guide/architecture/application-threat-model.md)
already accepts. Read and found sound:

- **Session binding and WebSocket.** Every store call a player reaches filters on
  session ID, owner and playback client (`DiscMenuSessionStore.php:85-105`,
  `:149-192`); worker writes are fenced by the claim token and a live lease.
  `disc_menu.watch` reads the session with the connection's user and the given client
  before it registers a watch
  (`src/Transcode/Infrastructure/Swoole/DiscMenuPushRelay.php:96-112`).
- **Input, arguments and environment.** The command is built from enumerations and
  bounded integers and matched against the grammar before it is written
  (`DiscMenuRuntimeProcess.php:43-45`, `:168-178`). The runtime starts from an
  argument array with `PATH` only (`:111-117`).
- **FFmpeg command lines.** A disc title's number comes from the stored binding, never
  from the request; `-title`, `-chapter_start` and `-playlist` take integers; inputs
  are absolute paths after `-i`. The menu encode's `concat` list is written by PHP
  from its own session paths. With the host's FFmpeg 8.1.3, a nested script naming
  `/etc/hostname` or `../outside.mpg` was refused as "Unsafe file name" and one naming
  a sibling file was opened. The image's FFmpeg build was not tested.
- **Protocol reader.** Header size, payload sizes, field types and ranges, title keys,
  language codes, button counts and coordinates are checked before use
  (`DiscMenuRuntimeProcess.php:300-485`); file names are built from the session UUID
  and integers.
- **Library confinement and access.** The scan and every resolution walk the
  `VIDEO_TS` or `BDMV` tree and refuse a member whose real path leaves it. A test with
  the host's libdvdread showed that it reads files inside the `VIDEO_TS` path Baander
  passes and not a file of the same name beside it; the image's build was not tested.
  `AuthorizedPlayback::assertAccess()` admits a disc title through the backup's
  library, and the menu worker checks the owner's scope again at claim. All seven disc
  menu routes need the `library` scope
  (`src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php:260-266`).
- **Probe output.** `NativeDiscProbe::readMetadata()` checks structure, keys and
  timelines, and output past 1 MiB skips the disc. Output that fails the checks throws
  out of the scan instead of skipping the disc; the reviewer found no disc input that
  reaches this, because the shipped probe upholds the checks.
- **Responses, logging and the web client.** File responses are `private, no-store`
  with fixed types. The disc call sites log no secret; the log formatters were not
  read. The web client rests on a search of seven files, not a full read, and no HTML
  sink was found.
- **Discovery.** The three commits in `src/Discovery` since 2026-11-24 are the audit's
  pairing and limiter fixes, not disc work.

The libbluray reviewer read the menu runtime's confinement and found these in the
code, with the behaviour not tested: the parent passes only `PATH`; every descriptor
above standard error is closed; the order is parent-death signal, file-size limit,
Landlock and seccomp, and only then `bd_init`, so no thread exists before confinement
(`bluray_menu.cpp:1094`, `:1095`, `:1119`, `:1123`, `:1140`); a first Landlock layer
with reads within the backup and the listed runtime paths and read and write within
the session scratch (`bluray_confinement.h:90-98`), with the execute right handled and
granted nowhere (`:20-32`); and a second layer for a backup without BD-J, reads within
the backup only (`:102-106`). The backup chooses the layer: one that declares a BD-J
title keeps the first layer, and its HDMV titles still feed the graphics decoders.
That reviewer found no route from the runtime to the database or Redis credentials;
the `prlimit64` reach of N2 is disagreement 3.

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

  The lead read four places at `ffb7b7dc0` and tested none of them.
  `packages/baander-disc-runtime/src/confinement.h` has not changed since
  `d97f1e6bb`, and the `JAVA_TOOL_OPTIONS` value in `bluray_menu.cpp` is the same, so
  N1, N2 and N3 describe that commit too. `DiscMenuFiles::remove()` removes each
  session directory through the new `WorkerOwnedTree::remove()` in place of Symfony's
  `Filesystem::remove()`, and `DiscMenuExecutor` passes
  `DiscMenuSessionRun::SCRATCH_LIMIT_BYTES` to the session run. `DiscMenuSessionRun`
  still writes one file for each overlay revision and removes none (S2).
- **Disc libraries nobody reviewed.** libdvdread 6.1.3 and libdvdnav 6.1.1, on which
  the DVD runtime and the metadata reader depend, and the libaacs and libbdplus
  source. libudfread 1.1.2 was screened only: 13 of about 25 candidate diffs.
- **FFmpeg.** The libbluray reviewer read that FFmpeg runs with no Landlock rule and
  no seccomp filter. Nobody reviewed FFmpeg's disc inputs (`docker/ffmpeg/`), its
  decoders, or a design for confining it; the native and sessions reviewers put its
  confinement outside their scope.
- **Nothing ran against libbluray.** The patch series is unbuilt and no defect was
  triggered. Whether L1 goes beyond a crash, glibc's `realloc(ptr, 0)` behaviour
  (stated from its documentation) and whether a disc can line up L16 were not
  established.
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

### Decisions answered, 2026-12-03, and the fix plan's outcome

The owner answered the six decision gates on 2026-12-03; the answers and the plan
they released are recorded in
`docs/plans/2026-12-03-0921-fix-disc-security-review-findings-plan.md`. The
units landed in three commits: the earlier units in `8243dfee9` and `8edab7ea5`,
the PHP session bounds in `5593a95db`, the runtime filter, manager and limits in
`03b6318cc`, and the rebuilt library and its gates in `2ea76dc13`. The
qualification below ran against the worker image built from the final commit,
`sha256:bda7df29b6729e537b9ee65c4a98b5f3e3a6aa4eb46f31c0b0942eba27b672f2`.

1. **BD-J and the security manager (N1), answered as the manager property.**
   The runtime passes `-Djava.security.manager=allow`, so libbluray's
   `BDJSecurityManager` governs disc Java on Java 21 with a 256 MiB heap. The
   BD-J probe drive against the final image reports
   `security-manager: org.videolan.BDJSecurityManager`,
   `max-memory: 259522560`, and every probe refused:
   `shadow-exists`, `passwd-read`, `exec`, `fd5-write`, `system-load`,
   `load-library-jsound` and `set-security-manager-null` each with its
   refusal. No real BD-J title has run under the manager.
2. **Which libbluray (L1, L4, L8, L9, L10), answered as the 1.3.4 rebuild
   with the series and two local guards.** The images ship
   `1:1.3.4-1+baander1`: Debian's 1.3.4 source with 31 upstream commits and
   two local guards, one refusing an empty entry-point fine table in
   `clpi_access_point`, one bounding the extent start point count by the clip
   data. `docker/libbluray/check/run-check.sh` compiles the patched tree with
   AddressSanitizer and UndefinedBehaviorSanitizer and walks five crafted
   inputs; in this qualification they fail on the pristine 1.3.4 tree in the
   functions the review named and pass on the patched tree. The worker, ci
   and production targets build with the disc-library gate passing in-image,
   the packaged inventories hold the rebuild beside `libaacs0` and
   `libbdplus0`, and the production worker qualification runs the gate inside
   the shipped image. The two local guards are compiled in every build; no
   crafted input walks their code paths.
3. **`libaacs0` and `libbdplus0` (N7), answered as keep and name.** Both stay
   installed and are named in the FFmpeg runtime package list, and the gate
   asserts both are installed.
4. **Bounds on one Blu-ray runtime (N4), answered as 2 GiB data, 256 threads
   and the native command niceness.** `RLIMIT_DATA` is set soft and hard
   before confinement and the niceness is raised before the filter can refuse
   it; the drive asserts `data size: 2147483648/2147483648` and `niceness: 10`
   from `/proc`, the probe's thread key raises the count by 300, and the
   session fails above the 256-thread ceiling read on the renewal tick. The
   probe fixture's peak data size, 1014200 kB, sits 2.07 times below the
   limit - a margin measured on one synthetic disc.
5. **Disk budgets (S2, S3, N5's part), answered as the 4 GiB session-directory
   budget.** The renewal tick measures the session directory with the
   worker-owned walk, counting every entry as at least one block, and each
   appended cell is checked against the last measurement, so a flood fails at
   the append that crosses the bound. The executor's tests cover the budget,
   the cell check and the thread ceiling end to end against the stand-in
   runtime; the forged-message rule of N5 shows in the drive as
   `forged messages: 0`.
6. **Descendant processes (N3), answered as the filter refuses them.**
   `fork` and `vfork` are denied, `clone` passes only with `CLONE_THREAD`,
   `clone3` answers `ENOSYS`, and `prctl` refuses only `PR_SET_PDEATHSIG`.
   The confinement test proves each refusal under both Landlock layers - with
   a ready pipe holding the middle process until the child has armed its
   death signal, a fix this qualification forced after a loaded build lost
   the fork-ordering window in 171 to 231 of 4000 measured forks - and the
   kernel's parent-death walk was probed on this host's kernel to drop the
   planned zombie-first-thread check.

**The qualification, 2026-12-05.** The worker image built from the final commit
passed the four-fixture drive - HDMV, pop-up, BD-J and the probe, from folders
and images - with the probe reporting the manager in force, its six refusals,
the 300-thread key, `forged messages: 0`, the 2 GiB data limit and niceness 10
from `/proc`, and the peaks under the limits. In a preview built from the same
commit, with the fixtures as the only media mount, the probe disc's menu opened
through the player; the thread key ended the session with the thread message at
the first input, both session directories were gone after each failure and the
worker's roles stayed up; the write key wrote 4380 KiB into the scratch's
persistent root and stopped at the Xlet's own 64-file cap, so the scratch
bound's failing path stays covered by the stand-in tests; a member whose six
transcode sessions fill the share gets the menu open refused, as the share
rule documents; and the BD-J menu opened under six active transcodes with its
first overlay 1450 ms after the open.

**Left open, not the plan's gates:** the parked-menu cap (S4); the caps on
presentations per navigation (S6), entries walked per folder backup (S7) and
titles bound per backup (S11); source quality admission by pixel count (S12);
FFmpeg's own confinement, which the review kept outside scope; libudfread
1.1.2, which the rebuild still links and whose loops the record reads; the
`stat` oracle (N6), recorded as a residual in the threat model; and N10, which
the native reviewer asked the libbluray reviewer to take and neither took.
Not run by anyone: a real disc, a fuzzer, any AArch64 build, and a production
deployment - the standing pre-release policy holds.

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

The [subtitle fixture verifier](https://github.com/baander-app/baander/blob/548ceea87cd7e2c19f30a9bc5bb7e3a28881f64b/tests/Fixtures/Transcode/Subtitles/verify.py) passed 32 timed FFmpeg samples and two negative controls against the tracks in `7b2cad922`. ASS and SSA use an attached font. PGS and VobSub carry distinct bitmap colors. The scoped inventory suite passed 391 tests with 1,627 assertions at `e94a7e694`. It covers adjacent sidecars, embedded tracks and fonts, language flags, and replacement of a selected asset before rescan. A same-size, in-place video rewrite that preserves file identity and timestamps within one second still requires a rescan.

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

## Website release, 2026-12-07

The owner asked for a new release of the public website. Nothing was pending on
a branch, so the release ships `master` as it stood and lands one commit on the
way: the removal of the reli-prof profiling sidecar (`4ad22dd15`), which the
owner called dead. The published site moves from `d4c58aa15` (29 November) to
`4ad22dd15`, so its manuals now carry the December requirements page — the idle
footprint section, the seven-step preset table, the heap derivation and the
December encoder cost tables — beside the disc-menu, access-token and log-agent
documentation that landed since. The removal deletes the `bin/reli` wrapper and
its MCP bridge, the Makefile's `prof-up` to `prof-flamegraph` targets, the
Compose file's optional profiler service (host PID namespace, `SYS_PTRACE`,
unconfined AppArmor), the agent skill, `dev-docs/profiling.md` and the `.reli`
capture entries; `composer remove` took `reliforp/reli-prof` out of the dev
dependencies, and the five packages its manifest had pinned keep their locked
versions until a later full update moves them.

Preflight stopped on two uncommitted paths from another session (`M
.gitignore`, an untracked `.php-cs-fixer.dist.php`); the owner chose to proceed,
and the release left both untouched. The gate range is `2ea76dc13..4ad22dd15`:
the published range reaches back to `d4c58aa15`, but its only whitespace
violations are the email-format patches `2ea76dc13` added under
`docker/libbluray/`, which no gate in this release edits. Gates: `git diff
--check` clean over that range; `php -l` over 44 files; PHPStan under the
application configuration over the 22 changed application files and under the
tooling configuration over the 20 changed tooling files, both with no errors.
The gate script's single file list also named `config/reference.php`, which
neither configuration analyses and whose 41 type-alias findings predate the
range (the range changed one documentation line there), so the two
configurations ran over their own scopes instead. `composer check:imports` was
clean; the backend container suite ran the 14 changed test files, 390 tests in
three lanes, exit 0; and for the site, 41 render tests, the typecheck, the
build of 311 manual pages and 401 Chromium checks passed. Not run: the gates
over `d4c58aa15..2ea76dc13`, which landed with their own checks, and `make ci`.

Vercel published `4ad22dd15` to production on 2026-12-07 as deployment
`4Cw2uxCqjGPXA1p4GxkByj5Pz9FZ`. The live checks answered 200 on the homepage,
features, manuals, developer guide, `/bac/`, `/concepts/`, `/typography/`,
`/design-system/`, `sitemap.xml` and `robots.txt`, and 404 on a missing page;
the manual source links name `4ad22dd15` and the social card answers 200 as
`image/png`. [Live site](https://baander.app) ·
[Vercel deployment](https://vercel.com/martin-juuls-projects/baander/4Cw2uxCqjGPXA1p4GxkByj5Pz9FZ)

CI runs started on both remotes for `4ad22dd15` and were not awaited. The
GitHub pushes reported 216 Dependabot alerts on the default branch (2
critical, 150 high) at the release push and 239 (2 critical, 170 high, 55
moderate, 12 low) at the record's push two minutes later; a dependency update
is its own work item.

## Website release, 2026-12-10

The owner asked for a website release once the developer documentation had moved
into the manual. The release lands `cf19409f6..587c3f673` on `master` from the
branch `worktree-dev-docs-merge`, as two fast-forwards. `be0a2a445` moves
`dev-docs/` into the developer guide (see
[Developer documentation moved into the manual](#developer-documentation-moved-into-the-manual-2026-12-10)).
`587c3f673` replaces the generation comments that two of the moved pages carried;
the site escapes raw HTML, so it printed them as text above the page titles. The
published site moves from `4ad22dd15` (2026-12-07) to `587c3f673`. Six of the 22
commits before this release also change site sources, among them `bb89449a9`,
which edits the console feature page.

The preflight script did not run. The main checkout held another session's
uncommitted `.gitignore` change and an untracked `.php-cs-fixer.dist.php`, so the
release ran from the branch's worktree and pushed `HEAD:master`; both remotes
stood at `cf19409f6` before the first push. The gates on `be0a2a445` covered
`cf19409f6..be0a2a445` (38 files, no PHP): `git diff --check` was clean, the 41
render tests and the typecheck passed, the build produced 316 manual pages, and
399 of 401 Chromium checks passed. The two failures were at 390 px. The
homepage's font-swap check passed on a targeted rerun. The fallback-wrapping check
on `/features/console/` failed again, and fails the same way on a build of
`cf19409f6`, so it predates this release; the owner chose to deploy with it open.
For `587c3f673` only the website build ran (316 pages); the Chromium suite did not.

Vercel published `be0a2a445` (deployment `4nDpdJEZZTxGimRYTrdU3AVNUwiT`) and then
`587c3f673` (deployment `DJPNXmgFdhSx5aaqLW7uH2jcqn34`) to production. After each,
the live checks answered 200 on the homepage, features, manuals, developer guide,
`/bac/`, `/concepts/`, `/typography/`, `/design-system/`, `sitemap.xml` and
`robots.txt`, and 404 on a missing page; the manual source links named the
deployed commit, and the social card answered 200 as `image/png`. Screenshots of
the five new manual pages at 1280 and 390 px, in Geist and with the font files
blocked, all answered 200 without horizontal overflow, and no escaped comment
remains on the live PhpStorm and Context Map pages.
[Live site](https://baander.app) ·
[Vercel deployment](https://vercel.com/martin-juuls-projects/baander/DJPNXmgFdhSx5aaqLW7uH2jcqn34)

CI runs started on both remotes for `be0a2a445` and `587c3f673` and were not
awaited. The GitHub pushes reported 239 Dependabot alerts on the default branch
(2 critical, 170 high, 55 moderate, 12 low).

Open: `/features/console/` fails the 390 px fallback-wrapping check, which passed
in the 2026-12-07 release at `4ad22dd15`. The likely cause, not confirmed, is
`bb89449a9`, which changed one sentence in that page's limits list (`app:worker`
to `app:serve`). The same commit removed the `app:worker` command, so the page's
count of 153 commands may be one too high; the commands were not counted.

## Website release, 2026-12-11

The owner asked for the public website to be built and deployed. Nothing was
pending on a branch, so the release ships `master` as it stood at `093fd98c2`, and
the published site moves from `587c3f673` (2026-12-10) to that commit. Twelve
commits in that range change website sources, all but one of them in the manuals
or `CONCEPTS.md`. The system requirements and deployment profile pages describe
worker layouts, control loops, the fixed-count brake and the 1 GB levers
(`8e76def62`) and then withdraw the 1 GB claim (`004c13614`). The worker pages and
the developer guide's worker runtime page describe each supervisor's readiness
record and the role ini each process starts from (`0fe0359b9`, `3568ccd37`,
`eed2492b3`). The installation, upgrade and credential rotation pages state that a
preset's migrations connect to PostgreSQL directly (`1340fb4d6`). The remaining
commit, the full JavaScript dependency update (`e7a186af3`), changes the site's
`yarn.lock`.

The release ran from a worktree on freshly fetched `master`. The main checkout was
one commit behind both remotes and held another session's uncommitted `.gitignore`
and `.idea/phpunit.xml` changes and an untracked `.php-cs-fixer.dist.php`; the
release left all three untouched. Only the website gates ran, on `093fd98c2`: the
41 render tests and the typecheck passed, the build produced 316 manual pages, and
400 of 401 Chromium checks passed. The one failure is the open 390 px
fallback-wrapping check on `/features/console/`: in the fallback faces two blocks
are 155 and 106 px tall, against 128 and 79 px in Geist, one line more each. The
2026-12-10 release saw this check fail on `be0a2a445` and `cf19409f6`; its Chromium
suite did not run on `587c3f673`, and no file under `ui/site/features/` changed
between `587c3f673` and `093fd98c2`. Not run: `git diff --check`, the PHP and
backend gates over the range, `make ci`, and screenshots of the changed manual
pages.

Vercel published `093fd98c2` to production on 2026-12-11 as deployment
`6XpYD4s7iUfNok6ryVQZtsvzhT4j`. The live checks answered 200 on the homepage,
features, manuals, developer guide, `/bac/`, `/concepts/`, `/typography/`,
`/design-system/`, `sitemap.xml` and `robots.txt`, and 404 on a missing page; the
manual source links name `093fd98c2`, and the social card answers 200 as
`image/png`. [Live site](https://baander.app) ·
[Vercel deployment](https://vercel.com/martin-juuls-projects/baander/6XpYD4s7iUfNok6ryVQZtsvzhT4j)

Two more commits that change website sources reached `master` during the release:
`7ed7a446a` defines the preparation stage in `CONCEPTS.md` and adds it to the
`app:transcode-session-show` page, and `d656cfba8` extends the developer guide's
video playback controls page. The owner chose a second deploy with the build alone,
so the render tests, the typecheck and the Chromium suite did not run on it. Vercel
published `7bc70f22f`, the head of `master` on both remotes at the time, as deployment
`7kWLGPbde3aLTV5QnTzHJxKgBkjA`; the build produced 316 manual pages. The live checks
returned the same answers as after the first deploy, and the manual source links
name `7bc70f22f`.
[Vercel deployment](https://vercel.com/martin-juuls-projects/baander/7kWLGPbde3aLTV5QnTzHJxKgBkjA)

Open: the `/features/console/` fallback-wrapping failure at 390 px, recorded in
the 2026-12-10 release, still fails.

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

## Preview removal and dangling preview volumes, 2026-12-08

The development tool gains `remove` (`php scripts/dev-environment.php remove
--instance ID`, `make preview-remove`), landed as `40ed412f9`. It deletes a
preview and its data: it refuses the persistent instance and any instance whose
saved Compose project is not its own, brings the preview down through the
existing down path, settles resource-ledger receipts through
`ResourceLedger::recover` before any volume goes, runs `compose down
--volumes`, removes the volumes named with the instance's own project prefix and
its owner-labelled private network, and then deletes the state directory. A code
review of six lenses (correctness, adversarial, reliability, testing,
maintainability, project standards) found that removal left the private network
behind; the commit fixes and tests that, and the review ruled out project prefix
collisions between instances. Checks on the committed tree: the
`packages/baander-dev-environment/tests/` suite ran 379 tests with 1,913
assertions, 6 skipped and no failures (PHPUnit exits 1 on its two configuration
deprecations under `failOnPhpunitDeprecation`); PHPStan under the tooling
configuration over the eight changed PHP files, `composer check:imports`, the
tooling fixer and `git diff --check` were clean.

The owner approved removing the dangling preview volumes and chose to remove all
15 registered previews, including the four of other sessions' live worktrees
(`3372fbb7d2620e45`, `5541ab44edee3f5d`, `c8deaf6f0597a487`,
`ea3c8c3a2ac95574`). Each `remove` exited 0 and deleted its state directory; 14
of them held 15 or 16 volumes each and `588a093fbbc61f64` held none. Docker
went from 252 volumes to 35: the persistent instance's 14, unchanged before and
after, plus the 18 `baander-tests-*` volumes and `baander_postgres_data`,
`baander_phpstorm_helpers_PS-261.24374.185` and `bin2`, which were not approved
for removal and remain. No `baander-preview-*` network remains, and the state
root now registers only the persistent instance.

The persistent instance was found at `phase = quiescing` with no running
revision after a host reboot. `make dev-up` marked it blocked, and
`make dev-recover INSTANCE=persistent` then failed deleting the retired worker
boot's `baander-worker-controller` tag: that tag was the only name of operator
image `8b9512e7189f`, which the instance's `log-agent` container still ran, so
Docker refused (`must be forced`). A second tag,
`baander-operator:persistent-f0b866fd6`, let the deletion untag instead; the
next recovery reached `phase = ready` at `f0b866fd6` with the updater enabled.
The retirement path should not depend on that extra tag; that defect is open.

## Playback waiting feedback

The [playback waiting feedback plan](docs/plans/2026-12-11-1940-feat-playback-waiting-feedback-plan.md)
adds a waiting screen and a server-reported preparation stage to the web video
player. Delivered so far: the shared spinner and the waiting-line text
(`ed0997089`), and the preparation stage on the stream signing answer, the
session resource and the busy 503 answers (`7ed7a446a`, with the session-creation
503 description in the commit after it).

The server stage was checked on the integrated tree with image
`baander-ci-waiting:local`: `test-backend-container.sh --testsuite Unit --filter
Transcode` passed in both lanes (OK, 2,175 and 206 tests);
`test-functional-container.sh` on the stage response, OpenAPI spec, slot stage,
startup unavailable, ownership persistence and share persistence tests passed in
both lanes (OK, 73 and 25 tests); PHPStan on the changed PHP and
`composer check:imports` were clean. The implementing worker reported the whole
Unit and StaticAnalysisRules suites (11,650 and 1,030 tests) and Deptrac clean on
its base `7a0ae1bd7`; not rerun. No stage has been observed against a running
media worker yet; the browser checks cover that.

The player's waiting state followed in `d656cfba8` and `e6eacd5ff`. One waiting
value in the video presentation store covers skips, starts, quality, audio and
subtitle changes and stalls, from the input to the first frame at the target. The
player carries the server's preparation stage into that value. In a transcode
session, a seek command now answers once the session has accepted it and the player
has read the accepted generation back. A transfer's prepare step still answers only
once the target can play. On the integrated tree, the full `yarn vitest run` in
`ui/web` passed 4,524 tests and failed 1, `yarn typecheck` exited 0, and `yarn lint`
reported 0 errors. The failing test is the `MoviePlayerOverlay` test "keeps labels
and disabled states on the bounded controls while volume is unsupported"; the
worker reported the same failure on its parent commit, and GitHub's frontend test
job passed at `5346a612e`, so it is open as a host-specific failure for the
waiting-screen work to resolve. The worker reported 549 passing tests in the 15
touched test files and mutation runs on each wiring point of the hook; not rerun.
No browser has run the waiting state yet.

The player now opens at Play with the title's artwork (`57270bf6b`), and the
waiting screen covers it until the picture plays (`9c5995a3f`). Integration added
three commits. A Play the viewer leaves before the player takes it over now ends its
wait (`5088cb5b8`). The page and overlay tests follow the player opening at Play
(`1e109cc48`). Start Over begins its wait at once, and the movie card type carries
the backdrop (`435cf75af`). On the integrated tree, the full `yarn vitest run`
passed 4,565 tests and failed 1, `yarn typecheck` exited 0, and `yarn lint` reported
0 errors. The failure is the `MoviePlayerOverlay` volume test named above. Its cause
is this host's shared `node_modules`, which holds `@radix-ui/react-slider` 1.6.1
while `yarn.lock` pins 1.6.3; GitHub's frontend test job passed at `ff1114b69` and
`e6eacd5ff`. The implementing worker reported its failing-first runs and a mutation
run on the screen's endpoint condition; not rerun.

Integration also settled three behaviours the plan does not state:

- On a tab with a playback endpoint, the screen also shows a Play's start wait that
  no player has taken over while the session names no active destination and no
  transfer. Before the load reaches the session no transfer exists, so the plan's
  rule (the active destination or the transfer target) would show nothing at Play.
- A Play clicked before the page's registration answer begins its wait when that
  answer arrives.
- During a skip or start wait, the disc menu and pop-up menu read the wait's target
  as the position.

Open at that checkpoint: Skip Intro began no wait at input (resolved in `7f1c97c02`,
below). An episode the player advances to on its own shows black, because
the successor answer carries no still. Series extras have no backdrop to show. The
host's `node_modules` needs a `yarn install` to match `yarn.lock`.

### Play-to-picture baseline (2026-12-11)

Measured before any waiting-screen code, on revision `ed0997089` plus the
uncommitted timing spec, against this worktree's preview
(`preview-1c2a177426c96a0d`), with
`ui/web/tests/e2e/playback-destinations/playback-timing.spec.ts`, three repeats
per browser (`--repeat-each=3 --retries=0`); all six tests passed in Chromium and
in Firefox. Play to picture is the Play click to the first `playing` event; skip to
picture is the `pointerup` of a timeline drag to the first presented frame at the
target, from `requestVideoFrameCallback` in both browsers.

| Browser | Delivery and fixture | Play to picture (ms) | Skip to picture (ms) |
|---|---|---|---|
| Chromium | copy, 180 s H.264 Matroska (`departure`), 180p | 5033, 4611, 4498 | 1307, 1360, 1215 (2 s to 150 s) |
| Chromium | encoded, 960 s 4K HEVC (`movieTranscodeRecovery`), Auto quality, 360p | 7122, 8226, 7351 | 8406, 7803, 7074 (3 s to 603 s) |
| Firefox | copy, as above | 4357, 4431, 4845 | 1301, 1317, 1292 (3 s to 150 s) |
| Firefox | encoded, as above | 6510, 7123, 7278 | 7352, 7626, 7109 (2 s to 602 s) |

Every skip painted its first frame at the target (within 0.42 s in Firefox's copy
runs). The copy skip covers about 148 s rather than the plan's 10 minutes, because
the longest copy fixture is 180 s, and it takes about 1.3 s, above the 0.5 s spinner
threshold the plan calibrates in its browser-check unit.

The first `make preview-up` failed with "The shared gateway belongs to another
Docker target": the gateway record named the Rancher Desktop CLI
(`/opt/rancher-desktop/resources/resources/linux/bin/docker`), which no longer
exists, while Docker now runs from `/usr/bin/docker` against the same daemon (same
daemon ID). The owner chose to repoint only the gateway record; its previous
contents are kept as `state.json.bak-20261211-rancher-path` beside it. Open: the
persistent instance's record still names the removed CLI, so its lifecycle commands
may refuse until that record is repointed too.

### Code review and browser checks (2026-12-11 and 2026-12-12)

`ce-code-review` ran over the work's 70 files against base `7a0ae1bd7`, with seven
reviewers and one validator, and returned "Not ready". Three commits applied its
findings:

- `a863782ba`: the subtitle exception names its preparation stage, so the busy-answer
  listener no longer writes `preparing_subtitles` by hand. PHPStan on both files was
  clean, the listener's unit tests passed (OK, 11 tests, 51 assertions),
  `composer check:imports` found 0 of 5,801 files to fix, and Deptrac reported 0
  violations.
- `7f1c97c02`: Skip Intro begins its skip wait at the click. A seek-intro intent that
  the session refuses before sending it (`PlaybackIntentRefused`) ends that wait
  without an error.
- `bade66c42`: a skip whose transcode session expires before it accepts the seek
  ends its wait once the replacement session plays. Against the previous hook, the
  new test's skip to 0 failed with the wait still shown and its skip to 150 passed;
  with the change both pass.

On that tree, `vitest run` over `src/features/catalog`, `session`, `player`,
`movies`, `tv` and `tests/features/catalog` passed 1,876 tests and failed 1, the
host-only `MoviePlayerOverlay` volume test named above. Typecheck exited 0 and ESLint
reported 0 errors.

On 2026-12-12 the owner settled two points the checks raised. The waiting screen also
covers an audio track or offset change, which rebuilds the stream as a quality
change does. The spinner keeps its 0.5 s threshold, although copy skips on the
preview show it; the plan's R1, R5, AE1 and KTD8 now say so.

A worker agent wrote `ui/web/tests/e2e/playback-destinations/playback-waiting.spec.ts`
(`cea2449e2`) and ran it against `bade66c42` with `--retries=0`. Its results, not
rerun here except where stated:

| Scenario | Chromium | Firefox |
|---|---|---|
| Copy skip: time and placeholder move within 100 ms | 19–31 ms | 23–25 ms |
| Copy skip shows no spinner | fails: spinner in 6 of 6 skips | fails: 4 of 4 |
| Long skip: the line matches the signing answer's stage | 0 mismatches in 8 and 8 checks | 0 in 10 |
| Three right-arrow presses during a wait | no frame from an earlier target | same |
| Busy start: starting line, then the slot line | lines correct; Play to screen 214 ms | lines correct; 297 ms |
| Pause during a wait | fails: the pause is lost | fails |
| Quality change keeps the captured frame | frame correct; screen after 197–309 ms | frame correct; 368 ms |
| Skip Intro: time and placeholder move within 100 ms | 24 ms | 30 ms |

The ten copy skips waited 1.3 to 2.8 s, and the spinner appeared in each at 502 to
539 ms. The busy start ran while four other members' 4K encodes held every slot; the
worker measured 67 ms from Play to the screen without that load. It also found that
a quality change's time readout fell back to the old source's start in Chromium
while the element was emptied.

`1548acaaf` fixes the pause, the readout and the change's start point. While a wait
shows, the play/pause control reads the session's desired state, because the waiting
player reports itself paused. A change begins its wait at the input, with the cursor
as the wait's target. On that tree the same `vitest run` passed 1,879 tests and
failed 1 (the volume test); typecheck exited 0 and ESLint reported 0 errors. Against
that source on the worktree preview, the encoded scenario ran twice in Chromium and
once in Firefox. The pause during a wait held in all three runs: the picture arrived
paused at the target and the session held `paused`. The quality change showed the
captured frame and ended at the new picture in Firefox and in the second Chromium
run. In the first Chromium run the change failed 1.75 s after the input with "The
play() request was interrupted by a call to pause()".

The worker reran the timing spec at `bade66c42` (`--repeat-each=3 --retries=0`, six
tests passed in each browser) while the host's load average was between 19 and 45:

| Browser | Delivery and fixture | Play to picture (ms) | Skip to picture (ms) |
|---|---|---|---|
| Chromium | copy, 180 s H.264 | 4425, 4402, 4651 | 1196, 1160, 1504 |
| Chromium | encoded, 960 s 4K HEVC, 360p | 8237, 8200, 8714 | 8274, 7631, 7572 |
| Firefox | copy, 180 s H.264 | 4531, 5166, 5338 | 1407, 2206, 2128 |
| Firefox | encoded, 960 s 4K HEVC, 360p | 8366, 8263, 8105 | 8479, 7196, 7264 |

The plan changes what the viewer sees during a wait, not its length, and these runs
were not made under the baseline's load, so the two tables are not a speed
comparison.

`make ci` with image `baander-ci-waiting:local`, on this work's tree before its
rebase onto `5cb21bb1b`, passed `composer validate`, PHPStan, Deptrac and
`composer check:imports` (0 of 5,801 files to fix), then stopped at `composer check:tooling-architecture`. That step's Deptrac
configuration reports 6 violations in `packages/baander-dev-qualification`: the
qualification fixtures' `Application` and `Qualification` classes depend on
`Acceptance\MediaClient`. The violations come from the qualification commits
`b06d7de2f` and `bb3865d4e`, and this work touches none of that package. The three
steps after it, run separately on the same tree, passed:
`composer check:tooling-format` (0 of 589 files to fix), the tooling PHPStan (no
errors) and `make phpunit` (17,845 tests selected in 1,596 files; all four lanes
exited 0, in 3,990.5 s).

Open:

- `make ci` fails at `composer check:tooling-architecture` on the qualification
  package's 6 violations named above.
- A quality, subtitle or audio change misses R1's 100 ms: 124.5 and 100.9 ms in
  Chromium and 360 ms in Firefox after `1548acaaf`. Beginning the wait at the input
  did not close the gap. The time between the option's release and the render that
  mounts the screen has not been profiled.
- The play/pause failure of the first Chromium run, seen once in two runs of a
  quality change after a paused wait was resumed.
- The busy start's acknowledgement under load (214 and 297 ms).
- Not covered by a browser check: a skip that waits past 20 s and ends at its target,
  a wait past 30 s that shows the longer line and then the error with Retry (AE8), a
  disc title without a preview (AE5), artwork and still at a start (AE6), and a
  superseded skip whose stage must not show for the newer target (AE4).
- The manual skip check on a 4K HEVC title from the media library was not done; the
  browser runs used the 960 s 4K HEVC fixture.
- Remove the inert subtitle readiness gate in
  `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`:
  `$subtitleQueue` is never filled, so the gate always passes (the plan's deferred
  item).
