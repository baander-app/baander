# Baander roadmap

## Resume here

Choose work from the [retained plans](docs/plans/) and the open items below.
The [night disc playback checkpoint](#disc-playback-checkpoint-2026-12-02-night)
lists the remaining disc work. The
[disc security review](#disc-security-review-december-2026) lists the findings its
fix plan left open. The
[post-quantum secret safety checkpoint](#post-quantum-secret-safety-checkpoint-2026-12-03)
lists the checks and follow-ups still owed now that the work is on `master`.
The [watch parties and jams checkpoints](#watch-parties-and-jams-2026-12-12) track
the party plan's units as they land on `master`, and the
[test-suite running time](#test-suite-running-time-2026-12-12) and
[playback waiting feedback](#playback-waiting-feedback) entries track work in
progress. The [November backlog](#roadmap-open-items-2026-11-26) covers selected
repairs. [Movie transcode recovery](#movie-transcode-recovery) has open browser
checks. [Registry acceptance](#registry-release-acceptance) and
[application acceptance](#application-release-acceptance) describe the evidence
needed for release. [Deferred scope](#deferred-scope) records work the owner
has set aside.

The [testing guide](docs-book/part-2-developer-guide/testing/README.md) covers
verification, [CONCEPTS.md](CONCEPTS.md) defines project terms, and
[AGENTS.md](AGENTS.md) records standing decisions. Delivered work and its evidence
are in git history: the commits, the plans, and the roadmap as it stood before the
pruning of 2026-12-13 (`git show 0c908102d:ROADMAP.md`).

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
3. **CI on master.** `bluray_fixture_check.py` in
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
[Plan](docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md)

Open:

- Verify the disposable database drill after `56b1d0ab4`; its subsequent runner
  failure was not diagnosed from the retained log.
- Rotate the Docker Hub token (`DOCKERHUB_TOKEN`) exposed in chat.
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
   report).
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
    end-to-end test with rqlite; and `compose.test.yaml` defaults to the floating
    `redis/redis-stack-server:edge`.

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

## PECL build scratch on tmpfs, 2026-12-12

Both PECL steps mount `/tmp/pecl` as tmpfs, private to the RUN, since `50de4f5bd`,
so concurrent builds on one builder no longer share their source trees.
[Plan](docs/plans/2026-12-12-2006-fix-pecl-build-scratch-tmpfs-plan.md)

Not verified: a `dev-operator` build. Builds from trees without this commit still
share the old cache mount with each other until they move onto `master`.

## Claude Code worktree setup, 2026-12-13

`.worktreeinclude` names two gitignored files that Claude Code copies into each
worktree it creates: `.env`, without which `make preview-up` stops, and
`.claude/settings.json`, which registers the commit-claims-guard hook and enables the
project's plugins. A subagent started with worktree isolation while the file was in
place reported both files in its worktree, byte-identical (`cmp`) to the main
checkout's copies.

Not verified: worktrees created by `claude --worktree` or the EnterWorktree tool.
Dependency directories are still hard-linked by hand, as AGENTS.md describes.

## Log agent in-memory tier bound, 2026-12-13

The log agent's in-memory record tier now refuses records once it holds its
budget, 500 MB on hosts with 8 GiB or more. Before, nothing checked the budget
when a record arrived. The tier's only drain, the retention sweep's spill, ran
after `prune()`, which threw on every sweep while the on-disk index was over its
1 GiB budget. A preview's agent grew from 838 MB to 7094 MB in 45 minutes of
browser-test playback, and another session reported its preview agent at 17.8 GB
when the host ran out of memory at 12:53 CET. The
[learning](docs/solutions/performance-issues/an-in-memory-sqlite-tier-drained-only-after-a-throwing-prune-grows-without-bound.md)
records the diagnosis and the measurements.

- A refused record pauses its source; the collector re-reads from the source's
  checkpoint after the next spill.
- A negative FTS5 merge after each spill and tier prune frees the full-text pages
  that deleted rows leave behind, so a spill makes room for new records again.
- A retiring container's final collection writes past the budget, bounded by its
  deadline and the file reader's 8 MiB read size.

Checks on the landed code, 2026-12-13: the host's
`tests/Unit/Shared/Infrastructure/LogViewer` passed (65 tests, 265 assertions),
`tests/Integration/LogAgentTest.php` passed in the CI image (20 tests, 218
assertions), and PHPStan on the four changed PHP files and `composer check:imports`
reported no errors. Three of the five new tests failed before their fixes; the code
review reported the two merge tests failing before the merge, not rerun. Not verified: no
running agent has carried the fix yet; previews run it after `make preview-up`. The
2048-page merge was measured only on the host's SQLite 3.54.1, not on the CI or
production image's.

Open:

- While `prune()` keeps throwing, the spill still never runs, so the tier stays
  full and collection stays paused until the disk index can be reclaimed. Memory
  is bounded; intake is not restored.
- A refusal marks the source `gap`, and later updates keep that status.
- The collector's `Log collector cycle failed.` line does not name the exception.
- The spill measures the tier by `page_count`, a high-water mark, so once that
  passes the budget every sweep spills.
- Records may go missing around a spill: some on-disk checkpoints were dated
  after the last spilled record. This was seen once and not reproduced.
- No collector-level test drives the per-container or per-file refusal.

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
- `PartyPlaybackGrantTest` gates the suite on a wall-clock latency comparison.
- Not yet confirmed: that a player reload reuses its transcode request ID for slot accounting, and
  that code outside the migrations tolerates the now nullable `users.email` and `users.password`.

### Party browser tests and sync measurements (U21), 2026-12-13

Seven browser specs in `ui/web/tests/e2e/party` cover a watch party's sync, a seek, a stall, stepping
out, wait for everyone and an away host; a three-member jam that restores the personal queue paused;
a guest from the setup link to in-sync playback, by passkey in Chromium and by password in both
browsers; the refusals; a super admin's removal and end; and a join in an episode's last second.
`tests/Fixtures/LiveUpdates/capacity-fixture.php` gained the party operations they use and a party
cleanup, and its TV library now gets a valid slug. Its `projector` operation held the live projector's
advisory lock as a session lock through the preview's transaction-mode pooler, so the unlock could
run on another backend and the lock stayed held, stalling `query_change_inbox` and every later
fixture cleanup; it now holds a transaction lock on a dedicated connection. The pool-safe SQL
convention test scans the fixtures the browser tests start, and a learning in
`docs/solutions/best-practices/` records the lock. The CONCEPTS.md party entries and the party
documentation now match the code, including the operator page's Sync Accuracy section.

Run here against this worktree's preview at `e64970d86` plus these commits (the rebase onto `7aff1fa90`
during the run changed only `.worktreeinclude` and ROADMAP.md): the party specs passed,
"20 passed, 3 flaky (33.0m)", all 12 Chromium and all 11 Firefox tests. Three first attempts failed
and passed on retry: in Chromium the host's device did not load the first item within 30 s (join
refusals), and a member took 6686 ms to come back after the stall against the 5000 ms bound; in
Firefox the wait-for-everyone hold ended after 16.2 s. An earlier run on the same tree was stopped
for low host memory after six Chromium tests. Also run here: PHPStan on the fixture, the scanner and
its test ([OK] No errors), the import check (0 of 6095 files to fix), ESLint `--quiet` on the specs
and `capacity-fixtures.ts` (exit 0), the web typecheck (exit 0), the party, player and catalog
component web tests (866 tests in 61 files) and `PoolSafeSqlConventionTest` (OK, 38 tests, 242
assertions).

Measured from the server-stored reports in that run (steady windows of about 60 s; bound 0.5 s):

| Measure | Chromium | Firefox |
|---|---|---|
| Largest reported drift, any member | 0.100 s | 0.081 s |
| Largest difference between two members | 0.184 s | 0.162 s |
| Back within the bound after a join | 0.50–3.85 s | 0.83–3.65 s |
| After a seek (host, member) | 0.92 s, 1.88 s; 2.04 s, 2.01 s | 1.20 s, 1.22 s |
| After a stall's release | 6.69 s (failed), 1.16 s | 2.31 s |
| Late join: next episode in bound after its start | 0 s | 2.09 s |
| Wait for everyone hold | 30.0 s | 30.0 s (16.2 s on the failed attempt) |
| Member away after its device stopped reporting | 61.2 s | 61.3 s |

Each member's reported drift and the server's reading of the same report, taken when the report
arrives, differ by a median under 0.05 s; the server's reading of single reports reached
0.66 s, which reads as reports that arrived late on a loaded host rather than drift (an inference,
not measured). The constants in `party-sync-constants.ts` stayed as they were: tolerance 0.1 s,
reports every 2 s, video rate nudge 0.05 and seek boundary 0.75 s, music 0.03 and 0.65 s.

The browser-test worker reported, not rerun here: on its preview a paired rerun of the 26 existing
browser tests that failed in its full run, with its fixture and with the `e348bf6bc` fixture, found
none that failed only with its changes (22 failed both ways); the stalled-projection test passed
twice in a row after the lock fix with no lock and no inbox rows left; `CapacityFixtureTest` passed
(OK, 3 tests, 127 assertions); one Firefox jam run held 0.405–0.479 s steady drift and one Firefox
join took 5030 ms.

Open items:

- In the failed Firefox attempt the hold ended after 16.2 s. The timeline ends a hold once no
  following member reports `buffering`, and the attempt kept no record of the starved member's
  reports, so whether his player stopped reporting `buffering` while still short of data is not
  established. The spec should attach the recorder's reports when it fails.
- Recovery after a stall once took 6.7 s in Chromium against the 5 s bound, and one Firefox jam run
  (worker) came within 0.03 s of the drift bound; both are candidates for calibrating the music
  constants before tightening any bound.
- In one of the worker's Firefox attempts a member drifted to −8.4 s after another member was refused
  a stream, while its page signed a stream about once a second; not diagnosed. In this run the same
  member caught up from −0.38 s.
- 22 existing browser specs fail on the worker's preview with and without the party changes (live
  updates, playback destinations, styling and TV specs, listed in its report); not investigated.
- Not run: the 10-minute end of a party whose members are all away, in a browser; Safari and WebKit;
  the manual iOS background check.
- The U21 specs, fixture changes and docs were not in the party code review, which ran before them.

### Party plan close-out, 2026-12-13

- The owner decided on 2026-12-13 to remove the player package's `PartySyncBus`, which spoke a party
  protocol no server sends since the rewrite. Gone with it: `BaanderPlayer.joinParty`, the `party`
  feature flag, the `getWebSocketTicket` option only it used, the old party types and
  `SpatialAnnotation`, its unit test and its README and architecture lines. Checked here: the
  package's `tsc --noEmit` exited 0 and its unit tests passed (161 tests in 11 files); the web
  typecheck and ESLint `--quiet` on the package source exited 0.
- The "Party invitations" section closes the six items the plan names with their code, tests and
  commits; two items stay open there and two are obsolete. Its six host unit test files were run
  here (counts in that section).
- Owed before the plan's Definition of Done holds: `make ci`, the full backend suites, the web
  checks and the typography census on the final result (the GitHub run on the final head is the
  record), and the manual iOS background check, not run.

## Non-security digests on xxh3, 2026-12-12

Baander's PHP hashes with xxh3 wherever a digest needs no cryptographic property,
following the [plan](docs/plans/2026-12-11-1940-perf-xxh3-non-security-digests-plan.md).
The rule is written in the
[cryptographic inventory](docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md#integrity-digests)
and the [coding conventions](docs-book/part-2-developer-guide/development/coding-conventions.md).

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
- `bin/worker-media-job.php` has two PHPStan errors (an `is_string` that always holds
  and an `if` that is always false); `bin/` is outside the configured paths, and the
  errors predate this change.
- The next baander.app deploy needs the screenshot check for diagrams: website block
  ids seed the Mermaid renderer and changed with xxh128.
- A worktree that hard-links `vendor`, `scripts/vendor`, `relay/vendor` or
  `node_modules` from the main checkout runs against that checkout's last install,
  not its own lock files
  ([solution](docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md)).
  Proposed guard, not built, at the owner's choice: the backend runner refuses when
  `vendor/composer/installed.json` differs from `composer.lock`, next to the
  "Install Composer dependencies first." check in `StaticCheck`, and the web test
  setup compares key installed packages with `ui/web/yarn.lock`.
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
  waits for the delivery is not established.
- The subtitle sidecars browser spec on a branch preview on 2026-12-11 passed in
  Firefox. In Chromium it failed twice at line 93: after `k`, Home and two
  ArrowRight presses on the seek slider, `aria-valuenow` was "4" and then "3"
  instead of "2". In that spec the branch changes only the track key pattern
  (`{64}` to `{32}`), and its web changes do not touch seeking. That worktree's
  `node_modules` then held `@radix-ui/react-slider` 1.6.1, older than the lock's
  1.6.3; whether the preview's bundle used it was not checked. Not run on master.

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
- In run 49088829026 (`0c908102d`), the PID 1 drain drill failed its file response
  check: the drain window closed after 1.5 s, more than 0.3 s before the file response
  finished; the old message printed neither time. The window closes once
  `/proc/net/tcp` shows no unacknowledged byte of the connection, so the response's
  tail can still sit in the client's receive buffer, which the drill's client empties at
  2 MB/s. In the five GitHub runs before it the file finished 1.75 to 1.84 s after the
  stop and the window closed after 1.7 or 1.8 s. Resolved by `516d38e0e`: the check
  allows one second, two megabytes in that buffer, and its message prints both times.
- In the same run, the worker operator lifecycle and standalone worker outage drills
  failed while pulling their images: Docker Hub refused `docker:29.7.2-cli` and
  `redis:7-alpine` with "You have reached your unauthenticated pull rate limit". CI
  logs in only to `ghcr.io`, so every Docker Hub pull counts against the hosted
  runner's shared address. A Docker Hub login with a read-only token, which needs a
  repository secret, or a pull-through mirror would lift the limit; neither is decided.

## One-gigabyte worker footprint, 2026-12-10

The [one-gigabyte worker footprint plan](docs/plans/2026-12-08-1727-fix-one-gigabyte-worker-footprint-plan.md)
fits the worker pair to small hosts. On 2026-12-11 at about 20:50 the owner
withdrew the 1 GB claim (OD7 Option A): the 1 and 2 GB starting points stay as
unqualified examples, no size below 4 GB carries a claim, and the Raspberry Pi 3 B+
claim of the preset-ladder plan lapses. U15, U17 and U18 do not start.

The owner chose five levers for the 1 GB layout on 2026-12-11 (plan units
U9-U14). The plan's three open decisions, OD1-OD3, were taken as Option A
each under the owner's delegation and await the owner's review.

The shared development gateway reaches Docker through the calling instance's
target since `5cb21bb1b`. Not verified end to end: the U16 preview's state, volumes
and route were already gone when the fixed `preview-remove` ran.

After the full PHP dependency update within the constraints (PHPStan 2.3.7 to
2.4.0 among it), not run: the online full dependency check, and the PhpStorm
pipe-inspection agreement check the coding conventions ask for after a PHPStan
upgrade (PhpStorm was not reachable).

Open, found during that update and not caused by it:
`check-php-dependencies.php --local-only` reports two swoole-bundle fork-source
mismatches. The `php-dependencies.md` table of stable-release blockers (2026-11-24)
is stale: monolog, webmozart/assert and monolog-bundle moved once `4ad22dd15`
removed the profiler that held them.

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

## JavaScript dependency update, 2026-12-10

Every in-scope JavaScript project is updated to the newest versions its ranges
admit. The advisories the current ranges cannot fix have policy exceptions in
`packages/baander-dev-dependencies/resources/javascript-dependencies.json`.

Open:

- From 2026-12-12 07:56 CET, run `corepack yarn up -R node-gyp` in `ui/web` and
  in `ui/web/packages/baander-player`. node-gyp 13.2.0 accepts tar 8, but the
  three-day Yarn age gate holds it back until then. That removes tar 7 from
  both projects and, by the update agent's count, 44 more alerts; then drop
  `ui/web` and the player package from the tar exceptions. Owner decision,
  2026-12-10.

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

**Left open, not the plan's gates:** the parked-menu cap (S4); the caps on
presentations per navigation (S6), entries walked per folder backup (S7) and
titles bound per backup (S11); source quality admission by pixel count (S12);
FFmpeg's own confinement, which the review kept outside scope; libudfread
1.1.2, which the rebuild still links and whose loops the record reads; the
`stat` oracle (N6), recorded as a residual in the threat model; and N10, which
the native reviewer asked the libbluray reviewer to take and neither took.
Not run by anyone: a real disc, a fuzzer, any AArch64 build, and a production
deployment - the standing pre-release policy holds.

### Findings in the runtime, the image and the sessions

The fix plan's scope table also leaves N8, N9, the scoped form of N12, the drain
budgets of S5, S8 and S10 to separate work. The open findings follow as the
reviewers recorded them.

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
| S5 | Low | `DiscMenuRuntimeProcess.php:261-267`, `:269-276`, `:139-160`, `:194-227`, `:283`; `bluray_menu.cpp:1128` | Author of a Blu-ray backup with BD-J titles | Disc Java code prints from several threads without pause. `drainErrors()` and `discardOutput()` read until a read comes back empty; only `drainOutput()` has a byte budget. While a drain runs, the session loop does nothing else: no lease renewal, no input, no stop check, and `stop()` reaches its 2-second kill only between drains. The PHP child spins on one core for the length of the drain, and a drain longer than the 15-second lease fails the session while its child still holds the slot. | The sessions reviewer tested the loop on the host with a stand-in shell child, not the runtime. With one writer the longest `read()` was 0.02 s. With 4, 8 and 12 parallel writers on a 16-core host the longest single `read()` in a 12-second sample was 4.5 s, 3.1 s and 5.2 s, against the 0.05 s the loop asks for; no call passed the lease. Whether a JVM reaches these write rates was not tested. The report says the case where writers outlive the kill "needs a runtime that forks"; N3 reproduced a fork. | Give `drainErrors()` and `discardOutput()` a per-call byte budget, as `drainOutput()` has. |
| S6 | Low | `DiscMenuSessionRun.php:250-285`, `:503`; `DiscMenuSessionStore.php:317-339`; `DiscMenuRuntimeProcess.php:394-411`; `menu.cpp:57`, `:173`, `:258-283` | Author of a DVD | A menu domain chains thousands of short program chains by post commands. The runtime closes a presentation at each chain change and stops only at 160,000 read events per navigation; PHP bounds a message's cells at 4,096 but not the number of messages. With N presentations the session row's jsonb state is rewritten N times at a size that grows with N, the push relay sends the growing state to the watching socket on its 50 ms tick, and each presentation is queued for an FFmpeg encode. Ten thousand presentations mean gigabytes of row rewrites and WAL from one menu open. | Plausible. The sessions reviewer read the missing bound in PHP; how many presentations libdvdnav yields for such a disc was not run. | Fail the session when a navigation passes a small presentation count, such as 64. |
| S7 | Low | `src/Library/Infrastructure/LibraryDiscBackups.php:67-86`; `src/Library/Infrastructure/Scanner/DiscFolderMembers.php:56-75`; `src/Catalog/Infrastructure/VideoService.php:87-93`; `src/Catalog/Infrastructure/VideoPlaybackInformationService.php:27`; `src/Media/Application/Service/DeliveryDecisionService.php:86`; `src/Media/Interface/Controller/OriginalMediaController.php:100`; `DiscMenuSessions.php:61`; `src/Auth/Infrastructure/Security/ApiRateLimitListener.php:64`; `src/Transcode/Infrastructure/Subtitle/SubtitleAssetDelivery.php:44-58` | Author of a folder backup with very many entries, for instance a `BDMV` tree padded with a million empty files, and a signed-in user who may play it | `GET /api/videos/{publicId}/playback-information` for a title of that backup, repeated within the generic limit of 30 a second. A signed subtitle asset URL of such a title has no generic limit, because `subtitle_asset_file` is exempt, and its delivery resolves the source at the start of each request and again after preparation. `resolve()` lists every directory of the tree and takes the real path of every entry, inside a web worker, on every source lookup of a disc title. A large enough tree holds a worker for seconds per request, and a few requests a second hold them all. For an ordinary backup of a few thousand files the walk is an added cost on each of these requests. | The sessions reviewer read the per-request walk. Its duration, and whether it yields to other coroutines, were not measured. The subtitle route needs a disc title whose subtitle key resolves and signs; that step was not traced. | Cache the verdict per backup against the tree's change (the scan's observation or the newest directory mtime) for a short time, and bound the entries walked. |
| S8 | Low | `DiscMenuSessionStore.php:54-83`; `src/Transcode/Infrastructure/Doctrine/TranscodeForeignKeys.php:15-16` | Signed-in user | `POST /api/disc-menus` repeated with one `requestId`. Each open closes the previous session and inserts a new row, under the generic limit of 1,800 a minute only. No statement in `src`, `config`, `bin`, `scripts` or `packages` deletes from `disc_menu_sessions`; only the cascades of the foreign keys remove rows. That is up to 2.6 million rows a day per user, each kept with its last state and its last 32 inputs, in a table with four indexes. Ordinary use grows it too. | Read by the sessions reviewer. | Delete final sessions older than a day in the scheduled cache sweep. |
| S10 | Low | `DiscMenuSessions.php:57`, `:78-122`; `DiscMenuExecutor.php:108-116` | Signed-in user whose library access an administrator removes | The user keeps sending input and reads to a session opened before the removal. Playback access is checked at open; the read, input, presentation and overlay paths check owner and playback client only; the worker checks the library scope once, at claim. The user keeps navigating the disc's menus and fetching their video and overlays for as long as input continues. Starting a title is still refused, because the transcode start checks access. | Read by the sessions reviewer. | Check the owner's library scope for the session's video in `renew()` or on each read, and fail the session when it no longer holds. |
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

`HW_BITRATE_MULTIPLIER` reaches diagnostics and `SegmentEncoder`, but the
uncalled `applyBitrateMultiplier()` never applies it.

## Party invitations

The party rewrite replaced the November invitation model. A party now keeps its
invitations, bars and join requests in `PartyGuestList`, and `PartyRoomReconciler` brings
live rooms in line with the stored parties. Built since the old list of exclusions: the
caller's pending invitations (`GET /api/party/sessions/invitations`), a notice to a
removed member's sockets, invitation notifications (`PartyInvitationIssued`) and the
`app:party:*` commands. The party playback grant replaced library checks on join. Still
not built: a way for an invitee to decline an invitation, and a cap on invitations per
party.

Checked 2026-12-13 on the host (PHP 8.5.13), one file per run: `EndPartySessionHandlerTest`
OK (6 tests, 63 assertions), `PurgeEndedPartiesHandlerTest` OK (5, 11),
`PartyRoomReconcilerTest` OK (22, 42), `LivePartyRoomListenerTest` OK (19, 34),
`WebSocketControllerTest` OK (141, 4183) and `InvitePartyMemberHandlerTest` OK (13, 99). The
functional and integration tests named below were read but not run here. The integration
tests need `OUTBOX_TEST_DATABASE_URL`.

Closed:

- End under the party lock. `EndPartySessionHandler` ends the party in a timeline turn
  (`PartyTimelines::take`). The turn locks the row with
  `SyncedPartySessionRepository::lockByUuid` (`PESSIMISTIC_WRITE` with the refresh hint),
  and `PartyTimeline::end` checks the host on that locked row. End has taken the lock since
  `c9a3ce6ee` and runs as a turn since `57cc601ad`. Tests: `EndPartySessionHandlerTest`
  asserts that the lock is taken inside the transaction and that
  `testAMemberWhoIsNotTheHostIsForbiddenToEndThePartyAndItStaysActive` holds;
  `PartyJoinRaceTest::testAnEndWaitingOnAJoinEndsTheNewParticipationToo` shows in
  PostgreSQL that an end waits on the party's lock. No test races an end against a host
  transfer.
- Host deletion. Deleting or disabling an account takes the user out of their party
  inside Auth's transaction. `DeleteUserHandler` and `DisableUserHandler` call every
  `AccountDepartureParticipantInterface` under the user's row lock.
  `PartyAccountDeparture::depart` runs a leave turn, so the host role passes to the
  earliest-joined member who may host, or the tail rule applies.
  `fk_party_sessions_host_user_id` is `ON DELETE SET NULL`, so no cascade deletes the
  party. The room learns of the change from the committed revision through
  `PartyRoomReconciler`. Since `8c0b61984`. Tests: `PartyAccountDepartureTest`
  (`testDeletingTheHostsAccountHandsTheRoleOnAndKeepsTheParty`,
  `testDeletingTheLastMemberWhoMayHostWhilePlayingLeavesThePartyToPlayOutItsItem`,
  `testDeletingTheLastMemberWhoMayHostWhilePausedEndsTheParty`,
  `testDeletingTheLastMembersAccountEndsThePartyAndKeepsItForItsFormerMembers` and
  `testAFailingParticipantRollsTheDeletionBackWithThePartysLeave`),
  `PartyOwnershipPersistenceTest::testDeletingTheHostsAccountLeavesThePartyWithoutAHost`,
  and `PartyRoomReconcilerTest::testTheSocketsInTheRoomOfAPartyThatEndedAreToldWhyAndTheRoomEmpties`
  with the account-deleted case of
  `testASocketWhoseUserNoLongerTakesPartGetsTheNoticeForTheRecordedReasonAndLeavesTheRoom`.
- Invitee insert race. `PartyGuestList::named` locks the named user's row `FOR KEY SHARE`
  (`PartyUserLocks::holdForReference`) after the party's row and before any insert. An
  invite that waits on a deletion in flight answers `404 User not found.` Since
  `8bf847fec`. Tests:
  `PartyJoinRaceTest::testAnInviteeDeletedWhileTheInviteWaitsIsNotFoundAndGetsNoInvitation`
  (two PostgreSQL sessions, with the wait seen in `pg_locks`) and
  `InvitePartyMemberHandlerTest::testAnInviteeDeletedAfterTheLookupIsAnUnknownUser`.
- Ended-party retention. A recap stays readable for 30 days after its party ends. After
  that, `PurgeEndedPartiesHandler` deletes ended parties through
  `SyncedPartySessionRepository::purgeEnded`, 100 per batch, with a cancellation checkpoint
  before each batch. A seeded scheduled job runs it daily (`45 4 * * *`), and `app:party:purge` runs it on
  demand. A room's parties
  stay while the room exists. Since `e9fc6603a`. Tests:
  `PartyRecapTest::testThirtyDaysAfterItsEndARecapIsGoneAndThePurgeDeletesTheParty`,
  `PartyRecapTest::testTheScheduledJobAndTheConsoleCommandRunTheSamePurge`, and
  `PurgeEndedPartiesHandlerTest` for batching and cancellation.
- Join error mapping. Every refusal of an existing party carries its code, over HTTP as
  409 with `details.reason` and over the socket as `error.reason`. An uninvited user gets
  `party_not_invited`, not the answer for an unknown party.
  `WebSocketController::handlePartyJoin` sends the unknown-party frame for a
  `NotFoundException` cause and passes every other refusal through `partyRefusal()`. Codes
  since `2fdb55778`, `party_not_invited` since `8bf847fec`. Tests:
  `WebSocketControllerTest::testARefusedPartyJoinCarriesTheRefusalsCodeAndStaysOutOfTheRoom`,
  which covers every `PartyRefusal` case
  (`testEveryPartyRefusalHasACaseInTheSocketMappingTests` keeps the list complete);
  `WebSocketControllerTest::testPartyJoinOfAPartyTheHandlerHidesGetsTheFrameOfAnUnknownPartyAndStaysOutOfTheRoom`;
  `PartyLiveRoomWiringTest::testPartyJoinOverTheSocketAdmitsOnlyAMemberOrAnInvitedUserAndTellsEveryoneElseWhy`;
  and `PartySessionAccessTest::testAnUninvitedUsersJoinIsRefusedWithTheReasonAndChangesNothing`.
  Residual: the check still tests the base `NotFoundException`, because Deptrac keeps
  `PartyNotFoundException` out of the Shared controller. Today the join path throws no
  other not-found exception, and no test pins that.
- Steer ordering, also listed under "docs-book rewrite follow-ups", where its line goes
  too. `c9a3ce6ee` deleted host-job steering (`PlaybackSynchronizer`,
  `PlaybackPositionChanged` and its Transcode listener), and nothing in `src/` or `config/`
  names them now. The transcode work that a party change causes runs in
  `PartyPlaybackEndListener` (`73f0c3563`). That listener logs a failure instead of
  throwing, so the room listener still runs. No test drives its failure path.
- Worker death after a revoke or leave. The rooms live in the Swoole tables that every
  worker shares. Once a second, `PartyRoomReconciler` in HTTP worker 0 tells every socket
  whose user no longer takes live part why, then takes it out of the room. A restarted
  worker 0 starts its timer again. Since `43e0dd0a7`. Tests:
  `PartyRoomReconcilerTest::testASocketWhoseUserNoLongerTakesPartGetsTheNoticeForTheRecordedReasonAndLeavesTheRoom`,
  `PartyRoomReconcilerTest::testHttpWorkerZeroKeepsATimerUntilItStopsAndStartsItAgainOnTheNextStart`
  and
  `PartyLiveRoomWiringTest::testAMemberRemovedOutsideTheWebServerIsToldByTheNextReconcilerTickAndLeavesTheRoom`.
  No test kills a worker.

Open:

- A failed room listener still closes the room and returns an error after the change has
  committed, for a leave and for an end. When the party, the user's public ID or the
  participation cannot be read, `LivePartyRoomListener::onMemberLeft` closes the whole room
  and rethrows. `onSessionEnded` closes the room and rethrows a failed member read.
  `PartyTimelines::take` dispatches these events after the commit, so the caller gets an
  error for a change that is stored. After such a leave, reading the code (not run)
  suggests that the remaining members' sockets stay out of the room until they send
  `party.join` again: the web client sends it once per socket (`enterRoom` in
  `party-socket.ts`) or on Play here. Tests pin the close and rethrow:
  `LivePartyRoomListenerTest::testMissingSessionClosesRoomBeforePropagatingFailure`,
  `testUserProjectionOutageClosesRoomBeforePropagatingOriginalFailure` and
  `testAnEndedPartyWhoseMembersCannotBeReadStillEmptiesItsRoom`. Timeline changes and
  notices already log their failures and leave delivery to the reconciler.
- `AudioTranscodeStreamTest::testEachSupportedFormatProducesItsCodec` failed on `master`
  in a local CI run before 2026-11-28. It is a Media test, not a party test. The file is
  unchanged since `a98ad4c0b`, the test was not rerun, and the cause was not investigated.

Obsolete:

- Uninvited-join timing: the two answers are now meant to differ. An uninvited join gets
  409 `party_not_invited` and an unknown ID 404, and the link preview shows any signed-in
  user the host's name and the party's kind
  (`PartySessionAccessTest::testAnUninvitedUsersPreviewNamesTheHostAndTheKindAndOffersToAsk`).
  A join to a known party still waits on its row lock, as every turn does.
- Stale ORM state: every party message on the socket, including the state read, is a turn
  whose locked reads refresh the party, its participations and its items (`HINT_REFRESH`
  in `lockByUuid`, `PartyParticipantRepository` and `PartyItemRepository`). Bars and join
  requests are only inserted and deleted.
  `PartyMembershipSerializationTest::testALeaveDecidesOnTheHostACompetingTransferCommittedAfterTheSessionWasLoaded`
  and `testAJoinDecidesOnAParticipationACompetingRevokeEndedAfterItWasLoaded` show a turn
  deciding on the stored row while its entity manager still holds the stale one. The swoole
  bundle clears the entity manager when a coroutine releases it (`EntityManagerResetter`);
  that clear has still not been run in a live server.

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

## Website release, 2026-12-10

Vercel published `be0a2a445` and then `587c3f673` to production on 2026-12-10.
The owner chose to deploy with the 390 px fallback-wrapping check on
`/features/console/` failing, and the check still failed in the 2026-12-11
release of `093fd98c2`.

Open: `/features/console/` fails the 390 px fallback-wrapping check, which passed
in the 2026-12-07 release at `4ad22dd15`. The likely cause, not confirmed, is
`bb89449a9`, which changed one sentence in that page's limits list (`app:worker`
to `app:serve`). The same commit removed the `app:worker` command, so the page's
count of 153 commands may be one too high; the commands were not counted.

## Preview removal and dangling preview volumes, 2026-12-08

`make preview-remove` deletes a preview and its data.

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
player. The delivery record up to 2026-12-12 is in `git show 0c908102d:ROADMAP.md`.

### Checkpoint 2026-12-13

Landed:

- An episode the player advances to on its own opens on that episode's still, or on
  black when it has none, never on the first title's artwork. The two new overlay
  tests failed before the change.
- A `play()` that a pause or a new load interrupts is no playback failure. This was
  the "play() request was interrupted by a call to pause()" failure of a quality
  change after a resumed paused wait; the new hook test failed with that error before
  the fix. No browser has rerun that scenario since.
- `TvSeriesResource` carries an optional `backdropUrl`, and a series extra opens on
  the series backdrop, or on black without one.

On the tree rebased onto `0c908102d`: the player hook and overlay suites passed 179
tests, the TV feature tests passed 10, and `yarn typecheck` exited 0. The functional
runner on `TvReadControllerTest` and `MemberVideoCatalogReadTest` passed (OK, 6
tests, 69 assertions; OK, 6 tests, 208 assertions), PHPStan on the changed PHP
reported no errors, and the import check found 0 of 6,095 files to fix.

Two earlier open items are resolved. `composer check:tooling-architecture` exited 0
with 0 violations on `3115684e3`. The `MoviePlayerOverlay` volume test passes once
the worktree's `node_modules` matches `yarn.lock`.

New browser scenarios in `playback-waiting.spec.ts`, run before the rebase against
this worktree's preview, which serves the Vite development build:

| Scenario | Chromium | Firefox |
|---|---|---|
| Start with the movie backdrop: the screen shows it | 67 ms to the screen | 85 ms |
| A newer skip during a wait: the line names the new target | 40 ms | 35 ms |
| A skip held 22 s lands at its target | answered `applied` after 582 ms | 754 ms |
| A wait past 30 s shows the longer line, then the error | the error replaced the screen; no Retry | same |
| An episode without a still starts on black with the spinner | passed | passed |

The quality change's acknowledgement was profiled. On the development build the
option's `pointerup` spent 133 to 320 ms in event processing, and a V8 CPU profile puts
most of it in React's development rendering and its component-timing instrumentation.
The frame capture took 2 to 16 ms and started within 1 ms of the input. With a
production bundle served to the same preview, the waiting screen mounted 15 to 45 ms
after the input in Chromium and 39 to 77 ms in Firefox; the next paint followed 48 to
112 ms and 80 to 136 ms after the input, with the host's load average at 10 to 15. The
owner chose an opt-in production-bundle mode for the browser checks: the 100 ms checks
assert in that mode and only report on the development build.

Landed later the same day:

- The player's error offers Retry (R11), which starts the failed title again at the
  last position shown, behind a start wait. A failed player stays failed, so the
  personal load path mounts a new one for the same video, as the party path already
  did. A failure that no answer named now says "This video could not be played."
  instead of nothing; a refused control still names its own failure.
- `ce-code-review` ran over this day's code (seven reviewers, one validator) and
  returned "Ready to merge". Its one finding, an untested Retry load failure, got two
  overlay tests. Two of its residual risks were defects and are fixed: a player
  mounted again for the video it failed on kept the failed one's state, and the
  generic message also reached a refused control.
- The waiting browser checks run against a production bundle when
  `E2E_PRODUCTION_BUNDLE` names one, and assert the 100 ms checks only there. The
  long-wait check now ends in Retry. That step found that Retry briefly brought back
  the dismissed error, because the player hook kept its error while its video was
  gone; the hook now resets its state and error when its video changes.

On the tree with these commits, the full `yarn vitest run` in `ui/web` passed 4,894
tests in 422 files, `yarn typecheck` exited 0, and ESLint on the changed files, the
changed e2e files included, exited 0. The worker that wrote the production mode
reported these browser runs; not rerun here:

| Run | Chromium | Firefox |
|---|---|---|
| Retry, development build: acknowledged; picture at the target | 31 ms; 750 s, no alert | 30 ms; 750 s, no alert |
| Retry, production bundle: acknowledged; picture at the target | 8 ms; 750 s, no alert | 9 ms; 750 s, no alert |
| Production bundle, whole spec | 5 of 6 passed | 5 of 6 passed |
| Production bundle, quality change acknowledged | 51 ms | 95 ms |
| Production bundle, busy start acknowledged | 96 ms | 91 ms |

The worker's earlier production run, with the host's load average near 35, missed
100 ms three times: the quality change in Chromium (112 ms) and the busy start (186
and 197 ms).

The busy start's failure in production mode led to two fixes:

- The check closed each slot holder's browser context straight after the page left.
  That aborted the keepalive close report and stream release the page still had in
  flight: in one run nginx answered four of six close reports with 499. The holders
  now keep their contexts until the check's cleanup.
- A playing page that navigated away did not release its stream in Chromium. Chromium
  runs a window's `pagehide` listeners in the order they were added, ignoring the
  capture flag. So the playback session's listener ran first, and its disconnect tore
  down the player before the player's release listener ran. The server then held the
  page's video slots until it expired the sessions, about a minute later.
  `keepalive-request.ts` now adds one capture-phase listener when the module is
  evaluated, before the session's, and the player registers its release there through
  `onPageDeparture()`. In Chromium, a debug worker reported 3 of 17 releases delivered
  before the change and 10 of 10 after it (not rerun here). It also reported that one
  release cancels all of a page's rendition jobs.

A browser check now plays the TV fixture's trailer extra on its series backdrop.

The Firefox loss of the close report and the stream release is fixed as well. Firefox
closes the live socket a few hundred milliseconds after a navigation starts, before
`pagehide`. The playback session's `disconnect()` then discarded the prepared close
report and stopped the player, whose cleanup disposed the stream release. Now
`PlaybackCloseReporter.lose()` keeps the report of the registration being lost until
the page registers again, and `send()` falls back to it. A player stopped by a lost
session calls `release.keep()`: the release stays registered for page departure,
re-signs every 20 s, and gives way when a player of the page tracks a stream. A
viewer's stop still disposes it. The debug worker reported these counts from the
preview's nginx log (not rerun here):

- Firefox navigations: 14 of 14 close reports and 14 of 14 releases arrived, against
  0 of 5 and 1 of 5 before the fix; all three rendition jobs were cancelled each time.
- Chromium navigations: 6 of 6 of each.
- Six routed socket closes mid-play: no release was sent while the page stayed, the
  jobs kept running, the socket reconnected, and Play resumed the same session.

Checks run on this tree:
- The hook's release test failed against the old source and passes with the change.
- With the Firefox fix, the full `yarn vitest run` passed 4,897 tests in 421 files.
  `yarn typecheck` and ESLint on the changed files exited 0.
- Against a production bundle of this tree (the series extra ran before the Firefox
  fix, the busy start after it):

| Check | Chromium | Firefox |
|---|---|---|
| Series extra on its backdrop | passed, acknowledged in 29 ms | passed, acknowledged in 37 ms |
| Busy start | slot line shown, started after a 19.8 s wait; failed only the 100 ms check (121 ms, load average near 28) | passed: acknowledged in 95 ms, slot line shown, started after a 29.1 s wait |

Before the Firefox fix, the busy start in Firefox waited 124 s and gave up.

A reload ends the stream (owner decision, 2026-12-13). Once the Chromium fix made the
release arrive, GitHub CI's `worker-chromium` job failed on master at 46c0da77f and
6ef45afc6: the two-command drill expected a paused page to resume the same transcode
session after a reload, which held only while the release was lost. The reloaded page
now resumes at the recovered position on a new transcode session and execution,
usually on the same job, because the server retries the cancelled job for the tab's
request. The drill's remount and pending-start reloads assert that, and they also check
that no signing after Play names the departed session. A debug worker reported both
engines passing all eight phases locally, against a worker image built from eff8f5b91,
and a first Chromium run failing while it still expected a new job (not rerun here).
The code review of both departure fixes found no P0 to P2 findings. Its two P3s are
fixed: a kept release now ends when another account takes the page over, and a release
sent into the back/forward cache is not sent again.

Open:

- The two-command drill copies only the log of the replacement web container, so the
  server's record of the reloads, including Chromium's release, is lost; Chromium's
  release there is inferred from the new session starting within about 5 s.
- The Chromium busy start meets the 100 ms acknowledgement only on a quiet host: it
  took 116 ms at a load average of 22 and 121 ms at 28.
- Departures other than `page.goto` (a link, a typed URL, closing the tab, a reload)
  and a real network loss without a close frame were not tried with the Firefox fix.
- In 3 of 17 trials before the fix, the debug worker saw Chromium drop a keepalive
  `fetch` that the page had issued; once it was the close report. The cause is
  unknown.
- The server answers a start's 503 without the slot stage when the admission deadline
  passes while `everyVideoSlotOccupied()` is false. In the busy start that happened
  while other holders were still starting. The viewer then reads "Starting the
  video…" during a slot wait.
- Rerun the quality change after a resumed paused wait in a browser.
- Not covered by a browser check: a disc title without a preview (AE5; no disc
  fixture), and the still of an episode the player advanced to. The TV fixture's
  autoplay advances only inside the one file that holds its first two episodes, so the
  episode it advances to never gets a start of its own; the check needs a fixture
  episode in a separate file after them.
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
- Remove the inert subtitle readiness gate in
  `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`:
  `$subtitleQueue` is never filled, so the gate always passes (the plan's deferred
  item).
