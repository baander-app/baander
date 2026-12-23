# Baander roadmap

This file lists open work: what comes next, what waits on the owner, the checks that
fail on `master`, and each area's open items. When work lands, remove the items it
closes and narrow the ones it leaves open; the commit messages and the
[plans](docs/plans/) hold the delivery evidence. The roadmap as it stood before the
pruning of 2026-12-16 is `git show 7b91099f8:ROADMAP.md`, which names the earlier
records. [CONCEPTS.md](CONCEPTS.md) defines project terms, [AGENTS.md](AGENTS.md)
holds the standing decisions, and the
[testing guide](docs-book/part-2-developer-guide/testing/README.md) covers
verification.

## Next

In this order (2026-12-23):

1. Offline downloads with quality control
   ([plan](docs/plans/2026-12-16-2020-feat-offline-downloads-plan.md)): U20, the
   calibration and measurements, then U21, which ends the plan. The quality levels are
   set. The finished files of the software encoders, the start and yield times and the
   Dolby Vision conversion are still to be measured.
   Open beside them: a run of the desktop client against a real server for the subtitles,
   tags, covers and background fetching that converted downloads have gained.
2. U11 of the [test runner
   consolidation](docs/plans/2026-12-15-1157-refactor-test-runner-consolidation-plan.md),
   job selection in `ci.yaml`. It waits for a passing scheduled full run and for a third
   replay (`php scripts/test.php select --replay 50`) once the newest 50 push runs all
   have a base that contains `a012f55a2`. The replay of 2026-12-16 put the saving at
   2.6% of check-job minutes, and at 13.9% over the six runs whose base already
   contained it; the plan stops below a tenth.

After these, take work from the area sections. [Owner decisions](#owner-decisions)
names what waits on the owner.

## Owner decisions

The owner answered the open decisions and reviews on 2026-12-16; the answers that call
for work are in their area sections, marked "owner, 2026-12-16". Waiting on the owner:

- Rotate the Docker Hub token (`DOCKERHUB_TOKEN`) exposed in chat.
- Keep or remove `FFmpegAdapter::analyzeAudioLoudness`, `encodeAudioInitSegment`,
  `encodeAudioSegment` and `extractSubtitleTrack`, the transcode storage port's audio
  and track resolvers, and two-pass measured loudness
  (`TranscodeJob::setMeasuredLoudness` and its column). None has had a caller since
  the initial commit or `cf08da0ce`; batch eight kept them, because removing a
  capability needs the owner.
- Whether the build-time Docker Hub images (`php`, `node`, `composer`,
  `moby/buildkit`, `debian`) and Forgejo's own pulls get `ghcr.io` copies too. Batch
  eight copies only the drills' images; none of the others has failed on the limit.
- Whether the start of a development or preview instance also removes the log directories
  of old worker boots, as a preset start does: those without a change for 14 days, except
  each service's two newest. Nothing removes them now, and the persistent instance's logs
  are the owner's data. `ComposeRuntime::prepare()` would run
  `LogCollection::pruneBootsProgram()` on the logs volume.
- Review the feature pages' pictures at [baander.app/features](https://baander.app/features/).
- Review the five answers the audio decoding defaults plan took under the autonomy
  instruction (2026-12-17), each option (a) in its Open Questions: the next request
  reopens a refused rendition; the encoder's front-centre 7.1 mode stays; fdk-aac's
  channel cap is lifted by a backport to FFmpeg n8.1 instead of FFmpeg 9; `aac_latm`
  sources decode through FFmpeg's decoder under `libfdk_aac`; and Bånder's fdk-aac patch
  names configuration 7 `7.1`.
- Review two choices offline downloads U22 took under the autonomy instruction
  (2026-12-17): the library probe records a source's Dolby Vision profile, which
  reverses KTD5's "library probe unchanged", because a profile 5 stream carries no PQ
  tags and otherwise reads as SDR HEVC; and the tone-map path enters the chunk
  parameter hash and the sample identity but not the stored encoder pin.
- Review two choices offline downloads U11 took under the autonomy instruction
  (2026-12-17): a retry after the source changed creates a new download instead of
  pinning the old one again; and a download whose reservation exceeds the whole storage
  limit is created and fails at once with `server_storage_full` (201), so the client
  sees it and its reason.
- Whether the four 201 answers that are still flat move into the `data` envelope, after
  which `ApiResponsesTrait::created()` goes: playlist creation, adding a song to a
  playlist, transcode session creation and the discovery pairing code. Each body
  matches its schema today, and clients read them flat: the web's
  `AddToPlaylistDialog.tsx:128` and baander-player's `AIOrchestrator.ts:200`.

## Master CI

The last run that passed every job is 51356649266 on `4c3b6b527` (2026-12-23). Open:

- Forgejo: `ci.yaml` names Forgejo's own copy of the FFmpeg image by the tag
  `7aa5172fb…`, which is older than `libvvenc`. It has to name a later one, once
  `ffmpeg.yaml` has published it there.
- `registry.opensuse.org` deletes Tumbleweed images after about three months, so the
  digest that `qt-client-quality` and `qt-release.yaml` pin has to be renewed or mirrored
  before March 2027.
- GitHub cancels a macOS job that finds no runner, as it did both macOS jobs of the Client
  core workflow in run 51345124436, so its run counts as failed although no check did.

Open from earlier runs:

- `web-runtime-drills` (run 49852262924 on `398d70e8e`): "The health monitor did not
  report PostgreSQL unhealthy while it was stopped." `e32931ec7` bounds the connect that
  caused it at 10 s. The hold never occurred in 24 local runs, so only CI runs without
  the failure confirm the fix; runs 49895830430, 50025639622, 50554944593,
  51345125417 and 51356649266 passed the job.
- The CI failures of the lock-wait tests in runs 49822643091 and 50025639622 have no
  verified cause, because neither run recorded its blocker.

Seen before and not reproduced:

- `SegmentEncoderSparseMediaTest`, the H.264 paced publication case, in run 50554944593.
  It passed in two local runs.
- A segmentation fault (exit 139) of the PHP process that ran `AccessTokenSigningTest`
  with Xdebug coverage, in `backend-shard (4)` of run 51449460768. The file passed once
  locally with the same seed and coverage.
- A timeout (exit 124) in `worker-chromium` (run 49336102320) and in
  `browser-playback` (run 49337546368).
- The media ownership drill's "Timed out waiting for native pause to commit" in
  `worker-chromium` (run 49071018087).
- `WorkerDeploymentLeaseTest::testRenewalCannotResurrectLeaseThatExpiresWhileWaitingForUnchangedRow`:
  a lock timeout with ten local lanes.
- `MediaWorkerRunnerTest::testSerialAudioJobsReuseOneSlotWithIncreasingLaunchGenerations`
  launches 65 PHP children against a 10-second deadline and fails under host load.
- `AudioTranscodeStreamTest::testEachSupportedFormatProducesItsCodec` failed in a local
  CI run before 2026-11-28; not rerun.
- Frontend coverage run 45653910522: four `waitFor` failures in three files. CI runs
  the suite unshuffled, so the principal leak fixed in batch three does not explain
  them.
- `DiscoveryRegisterCommandTest` crashed in Symfony's `stty` probe with a Swoole hook
  active outside a coroutine (an ordinary lane at `8661c86ad`, seed 138315351). The
  earlier test that left the hook active is unidentified.
- The registry's load smoke: `lookup failed for load-057: HTTP 503` in two of three
  full runner-image release runs (four isolated runs passed) and, for `load-033`, in
  GitHub run 51259638383, and "Registry workload generated an unbounded request
  backlog." or "Normal latency exceeded release threshold." at a host load of about 7.5.
  It needs a run on a quiet host.
- "Graceful drain lost committed response" in the registry's HTTP contract, twice, the
  second at a load of 8.6; reruns passed.
- `useBaanderPlayer.test.ts` "restores a playing cursor in the last second through the
  landing, without playing from it" (expected 29 to be 'play') failed once in a local
  run of 127 web test files beside other workers' suites; it passed alone.

## Security and authentication

The November 2026 reviews are implemented; the
[application threat model](docs-book/part-2-developer-guide/architecture/application-threat-model.md)
and [registry threat model](docs-book/part-2-developer-guide/architecture/registry-threat-model.md)
record the controls and their tests. The full record is in
`git show 455808baa:ROADMAP.md`.

Owner decisions in force: DPoP refuses RSA proofs; passkey attestation formats follow
the setting; dependency updates stay within their ranges and Yarn waits three days
before admitting a release. Originals opened as pages download. Only super admins
clear rate limiters. Member-input caps, the 20-subscription limit, the default
six-session share and the 70-minute silent-session takeover threshold stay as
recorded; copy starts consume the same share, and a low share reduces automatic
quality tiers rather than raising the setting's minimum. The preset is the documented
operator installation; production refuses unknown environments and short Redis or
PostgreSQL passwords. Discovery admits cleartext only for private or loopback address
literals or `.local` names. Refused pairing codes share one `404`. Public 6to4 and
Teredo answers stay admitted when their embedded IPv4 address is public.

Open:

- **Additional public origins.** The WebSocket handshake accepts `APP_URL` or
  `app.websocket.allowed_origins` but does not derive its allowlist from
  `AUTH_EXTRA_ORIGINS`. The bundle configurator needs a runtime origin policy; its
  compile-time expression still receives the unresolved `csv:` placeholder.
- **Features.** No server-side LAN discovery responder exists, so the search in the
  Qt desktop client (`BAANDER_DISCOVER`, UDP port 41234) finds nothing. A
  responder should answer within the clients' bounds and origin rules. Also separate work:
  binding personal-access pushes to an owner-held secret, and a web TOTP settings screen
  (TOTP setup and disable are API-only).
- **Typed roles, permissions and scopes.** Owner decision, 2026-11-22: plan a separate
  refactor of role, permission, OAuth-scope and authentication-attribute strings into
  enums, with permission-path builders whose scope the plan settles. Keep the
  `security.yaml` strings and test that they agree with the enums.
- **OAuth acceptance.** The [PAR
  plan](docs/plans/2026-11-19-1148-feat-oauth-pushed-authorization-requests-plan.md) and
  [hardening plan](docs/plans/2026-11-19-2119-fix-auth-security-hardening-plan.md) lack
  final-revision acceptance: browser CSP, step-up registration and web TOTP sign-in were
  untested when the preview could not start. Third-party RFC 7009 revocation is separate
  work.
- **Post-quantum follow-ups.** The pushed authorization request identifier is stored
  unhashed. Web Push accepts the legacy `aesgcm` encoding when a client names it.
  `RedisClientFactory` parses only `redis://`, while worker validation accepts
  `rediss://`. CI signs and attests no image. The access-token mode literals `hmac` and
  `rsa` appear in about ten places beside the enum; six components each know a mode's
  key files; RSA and HMAC key generation is duplicated between `GenerateKeysCommand`
  and the rotation bundle; the validator is typed on the abstract class. Whoever holds
  the signing key can name any user with any live token id.
- **Post-quantum, not verified.** The container lanes the secret floor listed beyond
  `make ci` and the two web drills; a deployment with the fallback refusal; decryption
  by a hardware-held age key; a real storage provider.
- **IPRD catalogue cap.** The 64 MiB cap has not been checked against the live
  catalogue.

### Residual risks

Boundaries the audits recorded; the threat models hold the current controls.

- **Redis.** Signed envelopes have no nonce or expiry, so a Redis writer can replay
  them, move an authenticated cached value to another key, or alter limiter state and
  WebSocket tickets; replay impact by message type is unassessed. `RedisSessionHandler`
  is outside the authenticated marshaller; no route starts a session today, and a
  feature that does should wrap it in `MarshallingSessionHandler`. Undecodable
  envelopes get no failure-transport rows; codec-refused signed envelopes are retried,
  then dropped with a critical log. Rotate `APP_SECRET` only after draining queues. The
  ACL command list is checked against the source, not a preset: it allows `EVAL` but
  not `EVALSHA`, `SCRIPT`, `MULTI` or `EXEC`.
- **Operator and build privileges.** Docker-proxy container inspection exposes
  environments, `APP_SECRET` included. A future PostgreSQL extension install runs its
  script with `public` in `search_path`, and the application owns that schema. Forgejo
  fork routing depends on approval because edited workflows can select the socket
  runner; AGit approval coverage is unverified. The preset refuses committed test
  secrets, but the boot check does not. The registry's static OpenSSL lacks
  `-fcf-protection`, so CET is not enforced there.
- **Authentication races and policy.** Two accounts racing for one address: a
  pending-address confirmation and an operator change check `existsWithEmail` before
  they write, so another account that takes the address in between makes the flush
  fail on `uniq_users_email`, which answers 500 instead of the documented 400 or 409.
  Locking one user's row cannot order writers of two accounts; it needs an
  address-keyed lock. `MarkEmailVerifiedHandler` saves a copy read before any lock, so
  racing a verification it can record a second `EmailVerified`, which nothing consumes.
  A password reset request for a real account now takes the user's row lock before it
  answers, so its timing differs from an unknown address's by more than before; the
  per-address throttle limits the samples, and a fixed response floor like
  `RegisterUserHandler`'s would close it. Issuance's `persistWithTokens` closures get
  no locked copy of the user, so a closure could save a copy read before the lock. A
  repeated pairing completion answers 200 with the server URL to any signed-in account that
  presents the code, and `PairingCompleted` names no account or device: completion
  must be bound to the completing account or device before native-app pairing issues a
  credential from it. Credential changes take the user row lock without the issuance
  timeout. TOTP enable attempts have only the generic per-account API limit. Role
  changes rely on the runtime's roughly one-second role refresh rather than closing
  sockets, by design.
- **Source-only boundaries.** Request-created coroutines find no security token, and
  none reads security state today. FFmpeg and ffprobe input calls use the input clause,
  but files a filter opens were outside that search. No audio rendition takes a video
  source under the audio-only whitelist. Member song paths are stripped by callers
  rather than centrally.

### Security layer latency

The [measurement of 2026-12-03](docs/verification/security-layer-latency.md) found that
an authenticated API request spends about 2.6 ms of its 4.3 ms median in security
work, 1.9 ms of it in seven sequential PostgreSQL reads. The owner decided on
2026-12-16 to keep every check, so none of the record's weakening options is pursued.
Open recommendations:

1. Read the token's state in one query, an estimated 1.5 ms per request. Only the
   scalar read in `isAccessTokenRevoked` is built (794 µs down to 135 µs in the
   component bench); the rest of the query and a new measurement are open.
2. Trim the Redis work around the rate limiter and the jti check: send the pool's
   `PING` only after about a second idle, and evaluate the limiter in one script
   instead of a read and a commit, an estimated 100 to 200 µs. `EVALSHA` is not
   allowed under the preset's Redis ACL.
3. Keep parsed DPoP proof keys in a per-worker cache keyed by thumbprint, about
   100 µs.
4. Measure the 2-byte range answer again through nginx with `open_tcp_nodelay` on.
   Safari sends that request to start playback; it waited about 40 ms on a reused
   connection, measured only with curl over loopback.

## Watch parties and jams

The [plan](docs/plans/2026-12-12-1322-feat-party-experience-plan.md) landed on
2026-12-13. Still owed for its Definition of Done: the manual iOS background check.

Server:

- An expired guest's open sockets, signed media URLs and disc menu sessions end only
  at the minute sweep, though a party join over such a socket is refused from the
  expiry.
- Account deletion against party writes: no test reproduces the cycle between the purge
  and a deletion's cascade over two purged parties, which the deletion's wider lock set
  is there to prevent.
- Account deletion against the media worker: not covered are a start by the departing
  user that commits between the deletion's lock and the user row's DELETE, and
  `recordReads`' multi-row UPDATE against the cascade's multi-row DELETE.
- Party and room link previews read the party without its row lock. The observation
  reads members, then the queue, then the party, so an administrator's end that commits
  between the reads shows as the administrator's, and a lease renewal that commits
  between them can be missed, which matters only when abandonment falls due in that
  window. No route-specific rate limiter guards them; they count against the generic
  per-user API budget.
- `party.state` carries the whole queue, up to 500 items, on every push.
- A replay that races its own first add answers 404 if the media becomes invisible
  inside that window.
- The acting super admin of an administrator end or removal is recorded only in the
  log.
- A member with no following device renews no lease and shows as away after 60 s. The web
  app and the Qt client claim a device as soon as they join or start a party.
- Not built: a way for an invitee to decline an invitation, and a cap on invitations
  per party.
- `WebSocketController::handlePartyJoin` tests for the base `NotFoundException`,
  because Deptrac keeps `PartyNotFoundException` out of the Shared controller.
  `PartyJoinNotFoundTest` pins that a join's only not-found causes, an unknown party
  and a party deleted between its lookup and its lock, raise `PartyNotFoundException`,
  and that no refusal is a `NotFoundException`.

Web app:

- A guest outside a video's libraries cannot read their subtitle preference (404) and
  starts party videos with subtitles off; a `party` parameter on that read is not
  built.
- Invite people is not offered while a disc-menu title plays, because the party would
  play the video file by ID instead of the disc session.
- No live topic carries parties: the admin Parties page and a room's link page read
  every 5 s while visible. The room link preview carries the owner's name but not their
  ID, so the room page reads the user's room list to tell whether they own it. The user
  list does not carry `party.may_host`; the row menu reads it when it opens.

Sync and browser checks:

- In a failed Firefox attempt the wait-for-everyone hold ended after 16.2 s instead of
  30 s, and the attempt kept no record of the starved member's reports. The spec should
  attach the recorder's reports when it fails.
- Recovery after a stall once took 6.7 s in Chromium against the 5 s bound, and one
  Firefox jam run came within 0.03 s of the drift bound: calibrate the music constants
  in `party-sync-constants.ts` before tightening any bound. No browser has measured the
  reported output latency the music target adds.
- In one Firefox attempt a member drifted to −8.4 s after another member was refused a
  stream, while its page signed a stream about once a second; not diagnosed.
- 22 browser specs (live updates, playback destinations, styling and TV) failed on the
  browser-test worker's preview with and without the party changes; not investigated.
- Not run: the 10-minute end of a party whose members are all away, in a browser;
  Safari and WebKit; the manual iOS background check. The browser specs, fixture
  changes and docs were not in the party code review.
- Not verified: the query plan of `WatchableTitleLookup::forVideo()`; a party replay
  racing a hand-set mark of the same title; a purge during a party turn; the slot
  refusal as an HTTP 409 body; slot admission for stream copies and an automatic
  multi-tier start through the HTTP route; that a player reload reuses its transcode
  request ID for slot accounting; that code outside the migrations tolerates the
  nullable `users.email` and `users.password`; the Swoole bundle's entity-manager clear
  in a live server. No test races an end against a host transfer, kills a worker, or
  drives `PartyPlaybackEndListener`'s failure path.

## Episodic viewing

TV Home shows resumable episodes and one Up Next entry per active series, and the
active destination offers a ten-second countdown at the first known credits
([plan](docs/plans/2026-11-28-2235-feat-episodic-viewing-plan.md)). Named credit
chapters can start a countdown. Chapterless first-credit detection needs independent
real-media qualification, and until then the playback API returns an unknown boundary
for its markers: it scored 9/11 on a held-out generated season with no false starts on
five negatives and found 6/8 starts in reused local episodes, but abstained on all
three independently labeled *Caminandes* shorts and all three *Pioneer One* episodes
([measurements](docs/verification/outro-accuracy.md)).

## Skip Intro for TV episodes

Analysis uses a named Intro or Opening chapter first and compares audio fingerprints
across episodes for the fallback
([plan](docs/plans/2026-11-28-2026-feat-skip-intro-plan.md)). Open: accuracy on
independently labeled longer television themes. On eight chapterless episodes from two
Danish seasons, with titles of 1.85 to 5.5 s, the detector returned no segment (0/8):
the matcher requires 15 s of recurring audio
([report](docs/verification/skip-intro-accuracy.md)).

## Disc backups and menus

Baander renders the authored DVD, HDMV and BD-J menus with its own navigation adapter;
VLC trials supply only comparison captures, and no image carries VLC or libVLC. The
Baander developer reviews menu artwork, highlights and navigation in the browser
preview before release
([plan](docs/plans/2026-11-30-2029-feat-disc-backup-streaming-plan.md)).

### Disc playback checkpoint (2026-12-02, night)

1. **Copy failures.** A run that ends because it lost its lease or was asked to stop
   skips the failure record, and a revision that moved after the last refresh would
   leave its claim held until the lease expires; not reproduced.
2. **Browser checks.** Not yet seen in a browser: the Source quality, tiers above 4K
   and the signing retry.
3. **Encoders.** `hevc_vaapi` on the RX 9070 (Mesa 25.0.7) writes init-segment
   parameter sets that differ from the stream's; qualification rejects it, so this host
   encodes `h264_vaapi` and offers no tier above 4K. Download qualification rejects it
   on this host too. Quick Sync and NVENC have not run
   on real hardware. DVD closed captions make `hevc_vaapi` run at about 0.15× real
   time; the owner chose on 2026-12-16 to keep the A/53 caption SEI, so revisit this
   only when a host's HEVC hardware encoder passes qualification.
4. **Play-to-picture.** A DVD resume took 8.4 s and a copy resume 7.4 s on the
   preview. A copy start spends about 2.2 s hashing the source before any media
   command, which the copy rule requires.
5. **Worker resilience.** An execution unit whose observes go unanswered can admit for
   up to 7.9 s after its last confirmed observe, and a dead peer is detected after 6 s.
   The updater does not recover a blocked attempt across ticks, by the documented rule.
   Not run under real load or in the qualification suites.
6. **Closed browsers.** A page that closes without a close report stays the session's
   runner for up to 30 s, and a Play from another tab in that window fails after 20 s.
7. **Blu-ray.** No real Blu-ray disc has run. Auto and named tiers keep encoding a
   Blu-ray title's video until a real disc is measured; only Source stream-copies it.
   Multi-clock playlists keep the slow time seek. A disc copy is checked against its
   scan-time identity only; re-reading the title table at play time needs
   `baander-disc-probe` admitted by native execution. A copy from an MKV source after a
   time seek starts one GOP early behind an edit list; not investigated. A surround
   AAC source whose audio starts after its video, copied at Source, plays in stereo,
   because such audio is converted and padded. No test runs the Blu-ray runtime
   through the end of a timed still or reaches the read budget's two call sites in its
   navigator: both need a fixture that answers with a finite still or with events only,
   and authoring one needs tsMuxeR, Disc Forge Studio and the HD Cookbook sources,
   which no host or image here has.
8. **Confinement limits.** A hard link inside a backup to another file on the same
   filesystem stays readable, and `/proc/<pid>/cmdline` of other processes is readable
   inside the domain.
9. **Menu startup.** The first picture waits for one whole encode (1.5–2.4 s on Disc
   1); an intro is ready later since the reorder; BD-J startup was not measured.
10. **Coverage.** The worker job test has no real-runtime case, and the scratch cap ran
    only against the fake runtime.

### Java runtime for BD-J

The worker image carries a trimmed Java 21 runtime for BD-J menus
([menu runtime](packages/baander-disc-runtime/README.md); its plan is
`git show 9b382b06b:docs/plans/2026-12-02-1850-build-trimmed-bdj-java-runtime-plan.md`).

1. BD-J runs in no image build and no CI job. The fixtures are untracked and need a
   host toolchain; the module gate is the only automated check on the runtime's
   contents.
2. The linked runtime, the disc binaries and the project FFmpeg carry no build
   evidence. Binding the runtime needs an evidence step in the worker stage.
3. libbluray is 1.3.4 from December 2022. A newer libbluray is the precondition for
   any Java after 21: the JDK removed the Security Manager call libbluray's start-up
   needs from Java 24 on.
4. BD-J text falls back on font packages that no Dockerfile line declares.

### Disc security review leftovers

The December 2026 review and its fixes are recorded in `git show 0c908102d:ROADMAP.md`
and `git show 7b91099f8:ROADMAP.md`.

- **Unreviewed.** FFmpeg runs disc titles with no Landlock rule and no seccomp filter;
  nobody reviewed its disc inputs (`docker/ffmpeg/`), its decoders, or a design for
  confining it, nor how long a spinning runtime or FFmpeg may run. libdvdread 6.1.3,
  libdvdnav 6.1.1, libaacs and libbdplus were not reviewed; libudfread 1.1.2, which the
  rebuild still links, was screened on 13 of about 25 candidate diffs. Whether upstream
  holds fixes for the two CVEs outside the public libbluray repository, and whether its
  1.5.2 release tarball bundles libudfread, is unknown.
- **Not run.** A real disc, a fuzzer, an AArch64 build of the disc runtime or the worker
  image (only the FFmpeg image has built on ARM64). Not measured: the parked menu
  children's connection reserve against PgBouncer. No test walks the real 100,000-entry
  backup limit (the tests use a smaller limit through the same parameter). No encode ran
  at the frames the source-quality rule now admits, and x265's own signalled level was
  not compared with the declared one.
- **Not compared.** `c5649d6f2` (a Blu-ray menu session's scratch cap, and
  `DiscMenuFiles::remove()` and `bytes()` on an unreadable directory) was not checked
  against findings S1 and S3.
- **Not traced.** The path from the executor's exception to the runner's; what the
  worker supervisor does after the media runner ends; in which process and container
  the probe runs, and that it runs on a scan without viewer action; how often a backup
  is ingested again; the subtitle-key step of a disc title's signed subtitle asset.
- **PHP outside the sessions review.** `DiscBackupObservedHandler`,
  `ScanLibraryHandler`, `FilesDiscoveredHandler`, the disc backup event payload's
  decoding, `DiscBackupObservation::reconcile()`, the disc console commands, the
  subtitle asset feature beyond burn-in, the web client's quality menu, whether
  WebSocket ticket issuance is limited by scope for delegated tokens, three share cases
  an earlier code review left unproven, and the generated client and
  `openapi.json` beyond the route list.
- **Platforms and kernel.** Kernels without Landlock ABI 6, container runtimes other
  than Docker with its built-in profile, and hosts without SELinux are untested. Not
  verified: that Docker's default seccomp profile is in effect in the worker
  containers, the Landlock ABI of deployment hosts, whether the worker uses SysV or
  POSIX IPC the runtime could reach, where a dump of an aborted JVM goes
  (`RLIMIT_CORE` is unlimited), Landlock's ptrace restriction, that Landlock does not
  govern executable mappings, and whether `memfd_create` with `execveat` passes
  Landlock's execute rule.

## Playback and transcoding

### Playback waiting feedback

Open from the plan (`git show
9b382b06b:docs/plans/2026-12-11-1940-feat-playback-waiting-feedback-plan.md`). A reload
ends the stream (owner decision, 2026-12-13).

- **Slot record, open edges.** The stageless 503 was never reproduced on a live
  instance, before or after the slot record (`bd68226c9`). `oldestSlotHolder` may choose
  a session that holds no slot, such as a lapsed accepted row waiting for re-admission,
  and ending it frees nothing for the start. The runner still launches a child for a
  pending row past its deadline, which is refused at its claim but holds a slot until it
  exits, so a client that retries at once can meet its own previous children; refusing
  stale rows before the launch is a change of its own.
- The two-command drill copies only the log of the replacement web container, so the
  server's record of the reloads is lost; Chromium's release there is inferred from
  the new session starting within about 5 s.
- The Chromium busy start meets the 100 ms acknowledgement only on a quiet host: it
  took 116 ms at a load average of 22 and 121 ms at 28.
- Departures other than `page.goto` (a link, a typed URL, closing the tab, a reload)
  and a real network loss without a close frame were not tried with the Firefox fix.
- In 3 of 17 trials before the fix, Chromium dropped a keepalive `fetch` the page had
  issued, once the close report; the cause is unknown.
- Rerun the quality change after a resumed paused wait in a browser.
- Not covered by a browser check: a disc title without a preview (no disc fixture),
  and the still of an episode the player advanced to, which needs a fixture episode in
  a separate file after the first two.
- From the code review: Back after Retry may wait behind the retried start when the
  failed tab is still the active destination, because the load's abandon signal
  reaches only a transfer, and the detail page's Play has the same gap. A disc title
  retried after a failure may play its default audio track. A play interrupted by an
  `AbortError` with nothing playing again leaves its play command to its command
  timeout.
- The manual skip check on a 4K HEVC title from the media library.

### Movie playback

- **Transcode recovery** ([plan](docs/plans/2026-11-29-2110-fix-movie-transcode-recovery-plan.md)).
  Open: the refreshed worker in Chromium and Firefox, live playback with one video
  slot, repeated browser timings on NVMe and HDD, and the remaining CI-image checks. A
  matched Plex comparison needs an equivalent local setup.
- **Growing presentations.** A crashed or offline tab keeps ownership until the
  30-second registration expiry and "Play here anyway". Siblings encoding below playback
  speed are not offered; each join replaces one attachment. Inferred end reasons can
  label a cancelled, still-shared job expired and restart it. EOF restoration holds 250
  ms with a one-second backstop because hls.js EOF is not visible to the hook. Same-user
  incarnation IDs can mark that incarnation's commands shown, blocking settlement. The
  player hook has over 3,200 lines and many manual restart resets. Finished sessions
  wait for the 24-hour cache sweep, not job cleanup.
- **A browser runner that went away.** Hidden-tab throttling can age a close proof past
  60 s, which then needs the override after the 30-second expiry. Crashes, kills and
  discarded mobile pages send no report. Only two of five Firefox cases passed (a close
  released in 74 ms; a navigation did not within eight seconds); server logging is the
  next step to tell an unsent keepalive request from a lost one. Duplicated tabs and
  BFCache have unit and PostgreSQL coverage but no browser spec.
- **Lost admission.** A lost admission response can strand an allocated producer
  without a browser session ID. Reconcile by the Playback client-session identity;
  cancellation must target the former admission and keep a successor
  ([playback controls](docs-book/part-2-developer-guide/development/video-playback-controls.md#audio-tracks-and-timing)).
- **Rescans.** A same-size, in-place video rewrite that keeps file identity and
  timestamps within one second still needs a rescan.
- `TranscodeProcessPool::extractSubtitles()` has no production caller since the
  subtitle readiness gate was removed on 2026-12-14; it stays for movie subtitle
  extraction.

### Subtitle and playback qualification

The [subtitle plan](docs/plans/2026-11-29-1136-feat-subtitle-playback-and-qualification-plan.md)
qualified the Cinema matrix in Chromium 156 and Firefox 157
([guide](docs-book/part-2-developer-guide/testing/subtitles.md)). Open:

- The browser's own caption menu: no shipped route exposes the native controls.
- Safari native HLS: needs a real Safari result.
- Physical AirPlay, Chromecast and DLNA: needs visible burn-in on each receiver family.
  The Cast sender and the companion request only the original file, so they must first
  request HLS with the selected subtitle.
- Qualification boundaries, not selected work: untested DASH browser and subtitle
  configurations, full live FFmpeg DASH EOF, formal CMAF, interactive audio switching,
  and the native pressure observer, which still assumes the old HLS muxer. Variable-rate
  gaps, discontinuities, other origins, containers, hardware and untested
  browser/format pairs are outside the measured cases; a
  [selected endpoint](docs-book/part-2-developer-guide/testing/movie-endpoint-playback.md#selected-video-endpoint-playback)
  is qualified only for calibrated metadata. BT.2020 SDR and PQ/HLG software checks do
  not certify general HDR playback, display gamut or Dolby Vision. The 24.64-second
  native frame against the 24.60 callback did not recur and stays unexplained.

### Media capacity and hardware

- **Bitrate per codec.** H.266 landed (`46f822ab3`) without the bitrate factor planned
  with it. Tier bitrates are one table for every codec, so H.264, AV1 and H.266 output
  gets HEVC-sized bitrates. Add a measured factor per codec and implementation to the
  encoder profile, with the environment value as an override. `HW_BITRATE_MULTIPLIER`
  scales only hardware stream encodes; the HLS and DASH manifests' `BANDWIDTH`, the HEVC
  level check and the transcode admission's target bitrate still read the table rates.
- At the owner-selected eight software slots the reference host sustains about two 1080p
  libx264 encodes; operators using software video must lower the slots. The figure
  predates libx264's six threads (`68a240fe9`); rerun the capacity drill.
- Not run: the 8-video/12-audio worker load proof (it needs a live deployment) and
  the hardware NVENC, QSV and AMF checks; NVIDIA runtime acceptance of the
  device-request shape is untested. NVENC HDR tone-maps through the hybrid software
  chain (download, software tonemap, `hwupload_cuda`), unrun on NVIDIA hardware. The
  same chain's QSV, AMF and VideoToolbox shapes (`e8b3415c2`) come from reading FFmpeg
  8.1's source; only VAAPI ran, on an RX 9070.
- **AMF streams.** The AMF profile decodes and scales through VAAPI, but `h264_amf` and
  `hevc_amf` take no VAAPI surfaces, so every AMF stream fails, SDR included
  ("Impossible to convert between the formats supported by the filter
  'Parsed_scale_vaapi_0' and the filter 'auto_scale_0'"). The worker image also has no
  AMF runtime (`libamfrt64.so.1`). Found on 2026-12-17 beside the VAAPI tone-map fix.
- Execution ownership renews on the application pool (up to a 120-second wait) against
  a 15-second lease, so a long transaction can outlast it. The control pool's
  one-second authority timeout is unproven above 8 + 12 slots.
- The application role is a member of the pooler's `admin_users` and can pause or stop
  it; development checks need only `stats_users`.
- A racing progress write can prevent recording an encode failure. Warm-up predicts
  about 40% host cost per 1080p stream against about 21% measured for full encodes.
- Functional tests bypass transaction pooling, so only worker drills expose its
  incompatibilities. `HostCpus` has no direct test. Development Compose sets no
  `oom_score_adj`.
- Existing Debian 13 volumes need `REINDEX` and a collation-version refresh; later
  PGroonga checks covered the persistent instance only.
- Recheck stream-copy pacing at the next FFmpeg major version, and the unverified claim
  that FFmpeg 8's `-shortest` buffers ten seconds
  ([pacing solution](docs/solutions/performance-issues/pace-a-stream-copy-with-a-read-rate-burst-counted-from-the-seek-boundary.md)).
- GitHub reported 171 Dependabot alerts on the default branch on 2026-12-22 (2 critical,
  107 high, 52 moderate, 10 low); they need an inventory by package and reachability.

### Offline downloads

- **Hardware.** Downloads encode on hardware only where it has been measured: `h264_vaapi`
  and `av1_vaapi` on Mesa's `radeonsi` (an RX 9070 XT). NVENC, Quick Sync, AMF,
  VideoToolbox, VAAPI on Intel, and NVIDIA's and Intel's Vulkan drivers need a run of
  `scripts/download-calibration/` on such hardware. On Mesa 25.0.7 `hevc_vaapi` passes no
  download check.
- **Turned videos.** The library stores a video's coded width and height without its
  rotation (`VideoFileIngest`), so the choices for a phone video filmed upright name its
  sizes with the sides swapped. Its download is upright, but it is fitted into the
  tier's landscape frame.
- **Variable frame rate in VVC.** libvvenc takes no time base finer than the frame
  rate, so frames off the beat lose their exact times. The other encoders keep them.
- **Disc audio.** A disc title that is entered inside a group of pictures has its audio
  converted although the choice said it would be copied.
- **Disc titles that jump.** FFmpeg's DVD demuxer ends at a title's first jump back and
  reports no error. Of nine titles of 130 to 1200 seconds on the owner's two discs, six
  quizzes and galleries gave 0 to 74 seconds. A download of such a title now fails with
  `encode_failed`, but the choices still offer it. Live playback ends there too, without a
  message: title 21 of the second disc stops after 20.9 of 391 seconds.
- **Subtitle files beside a video** that are not UTF-8 fail to convert, in playback and in
  downloads. In playback, the prepared subtitles of one video stop at 64 MiB together and
  one extraction at 120 s, which a very large file on a slow disk exceeds.
- **Burned-in subtitles in streams**, read from the code and not reproduced: a track whose
  first cue lies before the container's start time is shifted, a PGS canvas of another
  size than the picture is drawn unscaled, and text is drawn at the peak of an HDR picture
  before the tone map. Downloads handle all three.
- **Order of the queue.** Downloads are admitted strictly in order, so one that fits the
  storage limit but not the disk holds back the smaller ones behind it.
- **Lists.** The member's and the administrator's download lists have no pages.
- **Web download pages.** `ui/web/src/features/downloads/` still holds the pages and the
  offline player that only the retired Electron app could show. They need a decision:
  remove them, or give the browser downloads of its own.
- **Transfer address.** The address of a file carries its token, and nginx writes the
  request line of a failed request to its error log. The access log leaves the query out.
- **Memory.** `ChunkPlanner` holds a source's packet times in lists: 73 MiB for a million
  packets, and 286 MiB when each is a keyframe.

### Playback destinations and notifications

The
[plan](docs/plans/2026-11-01-1840-feat-playback-destinations-and-notifications-plan.md)
keeps the sender gaps listed below, Cast registration, CI and packaging, and physical
qualification with receiver burn-in. The companion must not claim or acknowledge browser
endpoints: browser music and video run independently of it. Available hardware is Linux,
an iPhone 13 and an Apple TV 4K; no Android device or suitable Chromecast or DLNA
receiver is identified, and AirPlay hardware acceptance is outstanding.

- **Subsonic-compatible API** ([operator
  guide](docs-book/part-1-operator-guide/media/subsonic-api.md)). Open: playlist and
  queue management, API-key authentication, and qualification with real client
  applications and AirPlay, Chromecast or DLNA receivers.
- **Receiver casting** ([qualification
  guide](docs-book/part-2-developer-guide/casting-qualification.md)). Open in the code,
  found by reading and not by a run:
  - Neither sender falls back to HLS or a rendition when the receiver cannot play the
    original file.
  - The browser Cast sender casts one item, without its queue, and the web app offers
    only "Stop casting": no pause, seek or volume.
  - The sender reads receiver errors from a field the receiver does not set.
  - The companion advances its queue for songs only.
  - `packages/baander-cast-companion` and `ui/cast-receiver` have no CI job, the
    companion image has not been built or run, and `THIRD_PARTY.md` leaves out its Go
    dependencies.
  - `VITE_CAST_RECEIVER_APP_ID` needs a custom web build.

  Open outside the code: Cast Developer Console registration, and physical DLNA,
  Chromecast and AirPlay qualification with burn-in on receiver hardware.
- Queue authorization checks tracks one by one; assess a bounded Catalog batch
  contract that keeps the per-item checks.
- Safari has no automatic local recovery; ordinary playback works. A first reload once
  failed to resume despite the correct duration; the instrumented rerun passed without
  explaining it.

## Catalog, library and matching

- **Artist merges.** Recommendations have no foreign key to artists, so rows stored
  under the source's key that commit after the move keep naming the deleted artist. A
  pre-merge play write can overwrite the folded count or lose the source album. Merges
  and account deletion now take a member's plays and loves in one order; three cases
  stay unverified: rows inserted after those lock statements fall outside the locks, the
  recommendation and `watched_marks` moves take no such order, and an item deletion
  takes a member's plays and loves in index-scan order while account deletion locks them
  in ID order. An album deletion removes its songs in one cascading statement, so
  whether it locks a love before a play depends on the order of the referential-action
  triggers. `ArtistMergeRaceTest` covers a love of the merge's target; no race test sets
  a love of the artist that a merge or deletion removes. `LoveSetRaceTest` covers that
  case for albums, which takes the same lock.
- **Library file identity.** `MusicScanner` and `MovieScanner` identify a catalog item
  across libraries by a 64-bit xxh3 of the whole file, over bytes an outside party
  writes; a reviewer reasoned, without running it, that it admits a same-length second
  preimage of a known file in constant work. Changing it needs its own design for
  deduplication and rescans. The OAuth client key set cache key (`ClientKeySetProvider`)
  is xxh128 because the server assigns both inputs; a flow that lets a client choose its
  `client_id` must revisit it.
- **Person credits.** Concerts need Catalog targets before Person credits.
  Provider-wide filmographies need visibility rules, and further MusicBrainz recording,
  release and work relationships need mapping and precedence rules
  ([people and credits](docs-book/part-1-operator-guide/media/library-management.md#people-and-credits)).
- **Lyrics.** The owner decided on 2026-11-18 to expose stored `.lrc` lyrics. Subsonic's
  `getLyrics` returns them; the panel still reads only LRCLIB output. Plan that change,
  then the website's lyrics page, scene and pictures.
- **Matching.** Old queued lyrics jobs without the queued flag fail decoding on upgrade
  and hold songs a day; running bulk fetches are lost until later. Unchanged-count
  review albums are not resubmitted ("Ten Thousand Fists" needs a manual choice among
  tied 14-track editions). The LRCLIB pause has seen no real 429, and an HTTP-date
  `Retry-After` falls back to 5/15 s and may retry early; clearing
  `lyrics:lrclib:pause` is the only early release. Match
  leases are not renewed, so after 15 minutes a second worker repeats provider
  requests. Worker keepalive can interrupt webhook backoff and Discogs, Spotify and TMDB
  waits; a regression test against MusicBrainz's former interruptible sleep is missing.
  Review-bound albums can keep matches below 100 at the two-hour deadline without naming
  the album.
- **Artist sync.** It requeues fully locked empty fields; six fields are repeated in
  handler, helper and query. Import-only credited artists fill on the next admin sync.
  An outage postpones all later fills by 5/15/60 minutes; non-lookup redirects count as
  outages and retry three times, and merged release and recording IDs report as
  outages. Cancelled fills wait for their due times; unsent requeues can stay marked a
  day. The in-memory and Redis stores share no contract cases.
- **Imports.** Enrichers do not share the import's genre locks, so concurrent slug
  creation can fail, and album enrichment logs and continues; locking needs a scoped
  transaction around its flush.
- **Persistence audit.** Eleven `schema_filter` tables and the existing DBAL stores are
  unaudited against the ORM rule; DQL cost with the production `cache.system` is
  unmeasured. Three cascade near-boundaries have no regression test: image pruning
  depends on uninitialized owners, album and movie deletion omit some child detachment,
  and self-deleting users already hold managed tokens. `register()`, `saveTransfer()`
  and `insertCommand()` need `lockSession()`'s account lock, which only docblocks
  state. Overlapping cleanup can count a job another run deleted. Reconcile the later
  album-merge fixes before selecting changes from the cascade audit.
- **Separate deferred work.** Album identity across directories (`app:album:merge`
  handles duplicates); catalog-wide hash identity for files in several libraries;
  non-ASCII genre slugs and Unicode-normalization artist duplicates (none seen in real
  libraries); the forced-sync rename and wrong-ID path (unreachable today); stale-copy
  album and cover edits; unlocked repair of known songs; stale `credits` marks on artist
  deletion; one failed request ending an import's other matches; movie deletion gaps,
  uploaded posters and backdrops left behind included (`MovieArtworkStore`).
- **Refactoring candidates.** The import handler and `PreparedSong`; a shared provider
  User-Agent; duplicated candidate ranking; `nextRequestDueAt()`'s requested-row scan;
  the LRCLIB sleep closure against `SleeperInterface`; the eight-argument
  `ArtistCreditInput` lock helper; the four merge adapter loops; the artist and lyrics
  job records; the two match-writer text helpers.

## Workers, logs and runtime

- **Log agent, not verified.** The in-memory tier has run on the persistent instance since
  2026-12-23, at about 0.3% of a CPU and 1 MB written in six minutes. Not checked: a restart
  with a full tier, a search in the app for a record that is only in the tier, real dockerd
  timing, and whether 64 MiB covers real final collections.
- **Log agent without the in-memory tier.** On hosts with less than 8 GiB each record is a
  commit of its own and costs about 109 KB of writes. A small tier there would batch them.
- **An idle preview logs all the time.** `DoctrineLiveChangeProjector::project()` runs about
  four times a second, and a development kernel logs each of its six statements at debug
  level: about 25 records a second, each about 14 KB of writes in the log agent's index,
  which comes to about 30 GB a day for a running preview. The persistent instance does not log
  them.
- **Warnings logged twice.** `messenger:consume` and the `app:serve` master process may
  write each warning twice to the container stream, once through `stdout` and once
  through `console`. Inferred from the configuration; no preview checked them.
- **Health checks behind PgBouncer.** A Swoole worker's PostgreSQL I/O does not yield
  (the coroutine hooks cover only curl and `proc_open`), so worker 0's health check
  blocks its other requests and timers while it waits. In a deployment the web server
  reaches PostgreSQL through PgBouncer, whose local connect succeeds, so during an
  outage the check's `SELECT 1` waits in PgBouncer's queue for up to its
  `query_wait_timeout` (two minutes by default for application clients). The 10 s
  `tcp_user_timeout` from `e32931ec7` bounds only direct connections.
- **Consumer heartbeat.** A shared durable-consumer heartbeat can hide one consumer's
  outage.
- **Scan workers.** An earlier scan-worker pair's exit is unexplained, though later
  workers and scans were healthy.
- **Operator image retirement.** Retiring a worker boot deletes its
  `baander-worker-controller` tag, and Docker refuses (`must be forced`) when that tag
  is the only name of an operator image a running container still uses, as the
  persistent instance's `log-agent` did after a reboot on 2026-12-08. The retirement
  path should not depend on a second tag.
- **Lease helper window.** No test pins the second status read of
  `LeaseAgentProcess::poll`: `WorkerChildProcess` is final and
  `LeaseAgentProcess::start` creates it, so no fake child can exit between the two
  reads.
- **Remote log viewing.** Physical remote-host TLS deployment of the
  [log viewer](docs-book/part-1-operator-guide/operations/log-viewer.md) is
  unqualified; the two-node drill ran on one Docker host.

## Deployment and host sizes

- **Preset ladder** ([plan](docs/plans/2026-12-05-2145-preset-ladder-and-requirements-plan.md)).
  U5 and U6 are open: the three repetitions and the recovery, replacement and
  insufficient-memory runs each claim requires. The 4 and 16 GB legs passed once on
  each of three images (11 and 12 December). The host's test ceiling is 48 GB; the
  64 GB step waits for a larger host.
- **Household profile** ([capability plan](docs/plans/2026-11-07-1804-feat-capability-and-size-deployment-settings-plan.md)).
  No host size is qualified. Run three comparable repetitions of the one-player,
  restart, recovery and replacement scenarios on 4 GiB with swap off, then the
  insufficient-memory case on 3 GiB; follow KTD8 before reducing sizes, and publish the
  values in `deploy/preset/example-4gb-remux.json` and
  [System Requirements](docs-book/part-1-operator-guide/getting-started/system-requirements.md).
  The agreed profile is 2,000 songs, 50 movies, 250 TV episodes and one or two streams
  with normal background work. The harness's replacement does not check fixture
  borrowers, and recovery fails if web or workers restart during the database outage.
  Two unanswered stats requests under load are unexplained. After a PostgreSQL crash,
  workers stay stopped until operator reconciliation. Browser playback and
  worker-container suites have not qualified the profile.
- **Preset consumers** (owner, 2026-12-16: measure first). Every managed preset runs
  one ordinary consumer (minimum and maximum 1), and `ordinaryConsumers` (2 to 4 from
  8 GB) only caps the count. Run the 16 GB leg with autoscaling up to
  `ordinaryConsumers` beside the 1/1 baseline and bring the owner the throughput and
  memory figures.
- **Preset qualification.** The libvirt guest run is unrun (the owner skipped it on
  2026-11-26); preview browser results do not qualify its gateway, readiness or
  shutdown.
- **Preset operations** ([rotation guide](docs-book/part-1-operator-guide/maintenance/credential-rotation.md)).
  Unavailable: offline OAuth-key rotation, database-password rotation, `APP_SECRET`
  rotation with webhook delivery held, and maintenance with PostgreSQL running while
  web and workers are stopped. `DB_USERNAME=postgres` passes validation but fails after volume
  creation, naming internal variables. Worker containers created by
  `DeploymentContainerRecipe` keep the daemon's default log driver. Web and worker
  environments repeat `REDIS_PASSWORD`, which `REDIS_URL` already carries.
- **Guest runs.** `stop --cleanup` leaves each run's `docker-proxy`, `log-index`,
  `logs`, `postgres-socket` and `kernel-cache` volumes in the guest. The 8 December run
  states (`*-run3-state` at 4 and 16 GB, `1gb-run-state`) name the removed Rancher
  Desktop Docker CLI, so their `stop --cleanup` exits 127 and their volumes stay.
- **Source installation.** It uses the rendered 16 GB PostgreSQL profile with 35
  connections; check that direct host tools fit its four direct connections. Its build
  and deployment tools run on the host's PHP 8.5 with Swoole, which a deployment host
  cannot be expected to have (owner, 2026-12-23): run `deploy-preset.php` from the
  operator image, as the worker controller already runs.
- **Turnkey Compose.** The Compose file and the one-command installer have run with
  local images only
  ([record](docs-book/part-1-operator-guide/getting-started/installation.md#turnkey-docker-compose-2026-12-20)).
  Open: pull the published images (the catalog FFmpeg digest and the Forgejo FFmpeg tag
  still lack `libvvenc`); fetch `install.sh` and the Compose file over the network;
  build and run the ARM64 images; exercise the hardware options through the turnkey
  environment; sign in with a browser; run an upgrade, a backup and a restore.

## Native Qt client

The [10-foot mode plan](docs/plans/2026-12-17-1919-feat-qt-client-10-foot-mode-plan.md)
stays open for its hardware checks. Open:

- Apple TV app: planned in Swift and SwiftUI on the client core, with its own adapters
  for networking, Keychain and `AVPlayer`. It is for a household, like the Qt client's TV
  mode: a member picker, pairing by code and optional PINs (owner, 2026-12-23). It has no
  plan yet; its player adapter comes first, because the core's player interface has only
  met libmpv. The Swift package's `MediaPlaying` covers what every player does. Following
  items, equalizer, outputs, choice of tracks, subtitles, chapters and HDR reports are
  still missing there. Songs that the server encodes arrive as Opus in Ogg, and whether
  `AVPlayer` plays those is not checked. The Kotlin and C# bindings of the core's C interface
  wait for an app that needs them.
- Not met outside the tests, for the features that came with the desktop mode and
  with the client core:
  - Between people and devices: a film party, requests to join, handing over the host role,
    removing a member, a new order of the party's queue, stepping out and back in; a send
    between two real devices; taking over playback on a sound card in use; pairing a
    companion; disc menus and the household rules against a real server.
  - Screen and sound: HDR in full screen on an HDR screen, the film window on X11, a switch
    between desktop and TV mode during a film, an output that is unplugged, hardware media
    keys, the tray and native file dialogs.
  - The computer and its network: one that really sleeps, a proxy that ends idle
    connections, a server address that redirects, keys in the macOS Keychain and in the
    Windows store.
- Passkeys: the client has no platform WebAuthn, so an account that has only a passkey needs
  the web app.
- Bånder Audio Core: the client should use the codec library properly (owner, 2026-12-23).
  Not started. A plan first has to record what the client takes from the library today and
  what it should take over.
- `baander://` links only raise the window. No client reads what a link names yet, so what
  one should open is undecided.
- Box qualification (U26): run `baander-qualify` on the TV box with the TV and receiver
  attached, as the [TV box guide](docs-book/part-1-operator-guide/tv-box/README.md)
  describes. HDR output, hardware decoding, passthrough, bit-perfect audio, CEC,
  gamepad, TPM and kiosk boot have not run on real hardware.
- The macOS and Windows packages have not been built, signed, notarized or run on those
  systems: the release workflow has never run, and CI compiles the client on Linux only.
  There the player's check of certificates depends on a file with the system's
  roots that the client writes.

## Development environment and tooling

- **Linked worktrees.** Up to three `ApplicationInventoryTest` cases fail when a marker
  misses its window. Both `testInterruptedCollection…` cases fail every time and
  `testShellRecoversUncertainCreationWhenCollectorIsInterrupted` now and then; all three
  pass in a standalone clone and with `CI=1`. `RepositoryConfiguration::local` reads
  the primary checkout's `dev.local.json`, which slows configuration loading, and a
  Docker setting there would reach the web workflow tests' children.
- **Hard-linked dependencies.** A worktree that hard-links `vendor`, `scripts/vendor`,
  `relay/vendor` or `node_modules` runs against the main checkout's last install, not
  its own lock files
  ([solution](docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md)).
  Proposed guard: the backend runner refuses when `vendor/composer/installed.json`
  differs from `composer.lock`, beside `StaticCheck`'s "Install Composer dependencies
  first." check, and the web test setup compares key installed packages with
  `ui/web/yarn.lock`.
- **Controller tooling.** Tooling installed by the last `make dev-up` can lag deployed
  images: on 2026-11-13 an old `DeploymentProfile` argument order wedged the instance
  before migrations. A controller generation that updates with `master`, or versioned
  profile requests refused with a reason, is needed.
- **Pruned worker containers.** `make dev-recover` cannot retire a worker boot whose two
  containers left the daemon before their retirement was recorded, as after a
  `docker system prune --all` while an activation stops the workers: the worker operator
  verifies a container's isolation first, and Docker no longer knows the container. The
  same check stops `make preview-remove`, although it deletes the database that holds the
  records. On 2026-12-23 the owner approved adding the two retirement records by hand for
  `baander.test`, and recovery then finished; a preview needed the same records before it
  could be removed. A supported way, for example a command that confirms the daemon and
  the absent container IDs and asks before it records them, is missing.
- **Gateway.** The restore after an interrupted network recreate is covered against
  the fake daemon only. The shared gateway reaches Docker through the calling
  instance's target, not verified end to end. The persistent instance's gateway record
  named the removed Rancher Desktop CLI on 2026-12-11; not rechecked.
- **Development stack.** Redis uses the `default` user with `requirepass`, and no
  command writes the eight log-collector variables its Compose file needs
  ([Compose guide](docs-book/part-2-developer-guide/getting-started/compose-stack.md)).
  `docker-compose.yml` runs the floating `redis/redis-stack-server:edge`.
- **Drills this host cannot run.** The worker-operator and two-command drills need
  PHP's posix extension, which the host lacks.
- **Xdebug and IDE.** The `dev` target sets `ENV XDEBUG_CONFIG=main`, which Xdebug
  treats as a step-debugging trigger; not tested. No build copies
  `docker/dev/xdebug-osx.ini`. The preview's `app` service has no `host-gateway`
  mapping, so `host.docker.internal` does not resolve there on Linux. The tracked
  `.idea/runConfigurations/Dev_Server.xml` names the container `baander-app` instead of
  a service. The PhpStorm page's menu paths and shortcuts were not checked in an IDE.
  The `builder-swoole` stage comment still mentions io_uring, which its `configure`
  call does not enable.
- **Not run since landing.** A `dev-operator` image build since the tmpfs PECL scratch
  (`50de4f5bd`). `.worktreeinclude` in worktrees made by `claude --worktree` or the
  EnterWorktree tool.

## Tests and CI

- **Test runner.** Not verified: the Forgejo runs API shape (tested against a stub
  only), any CI run of `select`, and Forgejo's handling of the full run's
  `ci-full-<run id>` group. The requirement probes in the release skill's `gates.sh` are
  a hand-kept copy of the catalog's requirement names and `ci.yaml`'s built roles. The
  CI image carries no `docs/`, so `EntryPointsTest` checks there only the files the
  image holds.
- **Coverage budget.** No passing `make ci` run with full coverage exists: the
  integrated run hit its 60-minute limit with two PostgreSQL workers unfinished
  ([investigation](docs/solutions/developer-experience/coverage-runs-push-the-stack-lanes-past-the-backend-budget.md)).
- **Running time.** `composer test:tooling` still runs PHPUnit serially
  (`tooling-regressions` takes about 21 min). Every GitHub check job builds the movie
  player again, about 28 s each. `registry-container-quality` builds the same API and
  voter images as `registry-backup-quality` and could restore its BuildKit cache entry
  (the backup job took 13.4 min with an exact hit in run 49857952674, against 25.3 min
  before the cache). `production-image` keeps no build log on success, so its stage
  times are unknown; a `--log` and an artifact upload would show them. Outside the lanes
  a backend run spends about 25 s in discovery, 55 s in finalize (each lane's `.cov` is
  loaded three times) and 60 s tearing down stacks.
- **Docker Hub pulls.** Forgejo still pulls the drills' images from Docker Hub; GitHub's
  check jobs use the `ghcr.io/baander-app/mirror-*` copies.
- **Baselines.** `frontend-quality` saves its coverage baseline and Yarn cache without
  the head-of-`master` check.
- **Forgejo.** No run of the split graph has been read, and no single-job re-run on
  either forge, which would show whether a re-run can download an earlier attempt's
  artifacts. Forgejo's pull-only check jobs log in with `REGISTRY_TOKEN`, so the push
  token reaches more containers than before the split. A cancelled Forgejo run may
  leave its BuildKit container.
- **Test gaps.** `PartyPlaybackGrantTest` gates its suite on a wall-clock latency
  comparison. The Auth suites run in RSA token mode only by hand
  (`BAANDER_TEST_ACCESS_TOKEN_SIGNING=rsa`). Random test-order seeds can still expose
  order dependencies. `scripts/test.php` has no `--repeat`, so a flake loop needs a
  temporary `#[Repeat]`. `pgroonga_list_broken_indexes()` is untested on broken 4.1.0 indexes (4.0.5 raised "object isn't found"). Missing
  `PackageStore` tests: constructor validation, restore into a nonempty target and save
  of a missing directory.
- **Race helpers.** `tests/Fixtures/Auth/SessionRequestRaces.php` repeats the
  child-request, lock-wait and sign-in code that `PasswordChangeSessionRevocationTest`
  and `GuestSetupRedemptionTest` each keep; moving them onto the trait is a refactor of
  its own, because their passwords, sign-in signatures and kernels differ.
- **Static checks.** The PHPStan rule for console block messages lets an unchecked
  value through, and Symfony escapes markup there but not terminal controls; requiring
  `TerminalText::clean()` on every non-constant block message adds about 110 findings,
  so revisit it if a block message built from stored text turns up unescaped. Rerun
  the PhpStorm pipe-inspection agreement after any PhpStorm or PHPStan upgrade; it has
  not run since PHPStan 2.4.0.
- **Commit claims guard.** It judges a check by its latest run and cannot tell a stale
  run or a different artifact.
- **Media evidence limits.** The frame observer's lag tolerance assumes its fixtures'
  constant frame duration, has no separate lagged-rate ceiling beyond 60% coverage, and
  can misclassify variable-rate input. Copy lead after a throttle pause is unmeasured.
  Native pause reaches the session on the next presence report, up to ten seconds
  later. Held-frame fixtures stall about ten seconds after the last packet.
- **Schema naming.** `uniq_transcode_jobs_owner_user_id_video_id_quality_tier_name`
  names three of its five columns. Whether `session.sessions` should capture from only
  `listening_sessions` and `devices`, though it reads four playback tables, is
  undecided.
- **Refactoring candidates.** The 1,400-line `PublicationWorkflowTest` evaluator and
  tree linter; `Qualification.php`'s recovery and replacement logic.
- **Test databases, deferred.** Template databases instead of building the schema for
  each test that needs all of it, production PostgreSQL settings in test stacks, a
  current-image check for the local `baander-database:latest`, and upstream collision
  reporting.

## Web app and website

- **Live updates.** Restore a passing run of the
  [live-updates browser suite](ui/web/tests/e2e/live-updates): seven of fourteen cases
  failed on its last recorded run; the capacity case took 11.51 s for 10,000 captures
  against a 10.10 s limit and missed a worker diagnostic sample, the 10,000-album
  Timeline timed out in fixture cleanup, and the record-play and owned-audio recovery
  cases failed on `master` too, without a cause. A stalled projection did not return to
  current within 30 seconds; use a preview with reliable stall degradation to tell a
  stale refresh from an environment failure. The watcher without freshness tracking has
  helper coverage only. Warm memory exceeded cold baselines; metadata, deletion and
  preference conflicts have no browser conflict tests; the 10,000-album Timeline
  measures no image fanout.
- **Browser checks.** The quiet rerun of `tests/e2e/settings/sign-in-conflict.spec.ts`
  is unrecorded. No CI job runs the preview-dependent `tests/e2e/styling` specs; 11
  pixels of the notification pane differ at rest without a mood switch, cause unknown.
  The subtitle sidecars spec failed twice in Chromium at line 93 on a branch preview
  whose `node_modules` held an older `@radix-ui/react-slider`; not run on `master`. Why
  the signed subtitle asset request reached the router only after the first delivery
  answered, in the runs `7bad4499a` fixed, is not established. WebKit lacked
  `libicu74`, `libxml2` and `libflite1`. The lyrics pane fix needs a layout-capable
  browser test. Visualizer calibration, admin tab and appearance-matrix failures
  predate the styling work and have no attribution. The quiet live-update label's
  absence was checked only while connecting.
- **Context panel focus, open edges.** Automatic opens leave focus alone
  (`9101eaee4`), but an overlay opened without focus covers the main content while
  focus stays behind it (WCAG 2.2 SC 2.4.11), the risk the owner accepted. The
  URL-parameter effect in `use-context-panel-selection.ts` checks `/albums/` and
  `/artists/` while the detail routes are `/music/albums/…` and `/music/artists/…`, so
  it fires only during the redirect; whether a detail page selects its item needs a
  product choice. The selection-store effect still asks for focus, so a movie that
  `use-movie-browse-origin.ts` restores on back navigation while the narrow panel is
  open would move focus to the close button (unreproduced). `PartyAnnouncer` opens the
  modal `PartySheet` by itself when a party ends, which takes focus on a narrow screen.
- **App behaviour.** Volume snaps back until the session reports the new value. If
  preferences never get an initial read, the track keeps the panel tab and volume
  changes are unsaved. The admin bell's relative-time helper has no date fallback after
  30 days; consolidating it changes old rows.
- **Gaps the feature pages found.** Player: no shuffle or repeat controls or state
  despite the S and R keys, and no crossfade control. Playlists: no remove or reorder,
  an album add takes only its first track, numbering starts at zero, creation does not
  refresh the page, collaborators show public IDs, and the share switch thumb overhangs.
  Library: five of fifteen sample albums list tracks out of order, and album
  double-click fails with the side panel closed. Destination rename does not change the
  registered browser name. Admin: a clipped AAC select, seven cells in six columns,
  overprecise job durations, and library types offered without scanners.
- **Website.** SVG marks inside `<img>` are unchecked in Firefox and Safari. The package
  inventory page waits for a per-package snapshot refreshed with the shipped images and
  a rule for Debian copyright-text license declarations. Hero text, search description
  and social-card paraphrases are synchronized by hand with no comparison test. Korean
  typography samples need native-speaker review. The shift measurements, including the
  check that splits each page's HTML, cover Chromium at 1440 and 390 pixels only, not
  diagram pages, Firefox or WebKit. First paint is unmeasured. Locally, the fonts test
  fails when Docker adds or removes a network interface during a page load: Chromium
  aborts the font requests with `net::ERR_NETWORK_CHANGED`, and the site suite does not
  retry the load as `ui/web/tests/e2e/auth/passkey-fixtures.ts` does.
- **Feature-page copy.** Describe radio subscriptions; link the radio and account
  entries to documents that support their full claims; move or replace the fourth
  equalizer slide's device-profile claim. Documentation mismatches: radio sync uses only
  subscribed countries and the web app never calls refresh; ingestion already queues the
  cover extraction described as a post-scan step. Capture gaps: an intermittent sign-in
  timeout, the playlist-create scene untested in final form, hardcoded browser names, no
  WebKit, and `INSTANCE` fixture execution not tied to the browser `--base-url`; the
  font-arrival precondition once failed in eleven runs.
- **Diagrams.** Mermaid helper tests cover the three original flowcharts, not sequence
  diagrams' fonts and markers; the browser page list is not checked against every
  Mermaid page. Browser coverage lacks two figures on one page, an OS theme change
  without the toggle, and wrapped sequence messages. Diagram SVG embeds its own font
  subset, and non-Latin labels are untested. The fast-duration fade uses the
  browser's default easing; the design specifies ease-out for the app shell but has no
  rule for the static site. `describeDiagram` is a test-only unmatched-edge hook; add
  no further hooks.
- **Bundle size.** The app, HLS and Three bundles warn about size (2322.71, 578.15 and
  742.80 kB minified at `fc8d9305`). Splitting needs a measured benefit and smoke
  coverage of the built application.

## Documentation

- Four Prometheus gauges are documented but never emitted. The events `AlbumCreated`,
  `TranscodeJobCompleted` and `TranscodeJobFailed` have notification categories, but no
  code raises them.
- `app:album:duplicates` requires a library UUID that no command prints.
- **Response envelope audit** (owner, 2026-12-16: a separate contract audit). The 201
  audit fixed the radio star and subscribe answers, and the schemas of login, passkey
  login, webhook creation, the transcode session controls and the accent colour. Open:
  - About 29 operations answer 200 with a `data`-wrapped body while their schema shows
    it flat (a heuristic count over the controllers). A static check of each
    controller's return statement against its schema would keep them aligned.
  - The schemas of `GET /api/webhooks/` and `PUT /api/webhooks/{id}` leave out
    `category_filter`, `created_at` and `updated_at`.
  - `DELETE /api/radio/starred/{id}` for a station that is not starred answers 500
    (`StarredStationService::unstar` throws a plain `RuntimeException`); only 204 and
    401 are documented.
  - Two concurrent duplicate star or subscribe requests both pass the existence check,
    and the second insert's unique violation answers 500; a sequential duplicate
    answers 409.
- Open policy questions: playback snapshots expose UUIDs despite public-ID payloads;
  the database-rotation `pooler-credentials` procedure is source-derived and undrilled.
- The operator manual's checks did not deploy, scan user media, rotate secrets,
  replace workers or restore data. Worker credentials cannot provision private Discogs
  tokens for queued enrichment. Coordinated app restoration, the registry backup's
  actual RPO and RTO, and whole-host capacity are unqualified. The rewritten source
  bootstrap is verified against the source only, and the source-installation check of
  record qualified no literal host PHP, external providers, other media workflows or
  hardware.
- The concurrent-import solution's point 2 cites a removed assigner; historical
  solutions still describe the removed task transport and combined consumer.

## Dependencies

- The advisory run of 2026-12-22 (51052467985) fails on advisories for `twig/twig` and
  `league/commonmark` (Composer), and on newer digests for
  `buildpack-deps:trixie`, `debian:trixie-slim`, `php:8.5.14-zts-trixie`,
  `php:8.5.14-zts-alpine3.24` and `postgres:18-trixie`. The online full dependency check
  has not run since the update of 2026-12-17.
- The upgrade checker reports seven Swoole fork findings and one Redis limiter
  evidence gap; review the fork and the Composer reading in
  [the inventory](packages/swoole-bundle/upstream-review.json). Unconfigured-session
  defects stay deferred, and readonly proxy support unselected.
- TSDuck qualification is blocked, and the owner has accepted that: the declared
  `tspyphp*` bridge functions exist nowhere (upstream v3.43-4549, the Docker build,
  history), and the PHP 8.5 FFI probe fails rather than skips. A C++ bridge and its CI
  need their own scope.
- Six operator-dependent tooling cases are separately unqualified.
- Web dependencies follow the [maintenance
  guide](docs-book/part-2-developer-guide/contributing/contributing.md#javascript-dependency-maintenance);
  the last inventory left site advisories that need incompatible transitive releases,
  which policy exceptions cover, and three dash.js peer warnings.

## Audio Core and codecs

Detailed figures live in the
[codec documentation](packages/baander-audio-core/docs/README.md). These are recorded
limits and follow-ups, not authorization to resume old work.

- **AAC.** LD-SBR windows and grid, RVLC escape tables and HCR rules were written
  without standards tables and only round-trip internally; low-delay DRC is absent, and
  ELD, LD-SBR, RVLC and HCR interoperability is unrun. USAC harmonic transposition, PVC
  and inter-TES lack reference streams. MPEG Surround TTT mode 0 and centre-subtraction
  2/3 are construction-only. Listening, ISO conformance and speech, 44.1 kHz,
  multichannel and low-delay comparisons are unrun. Quality and speed follow-ups:
  afterburner speed (36× against FDK's 83×), xHE-AAC at 24–32 kbit/s, Apple TVBR and
  sparse tonal quality, TVBR scale, decoder loudness default. Ten-minute libFuzzer runs
  per harness lack the local clang runtime. The full list of codec limits is under "AAC
  codec gap closure against the fdk-aac upstream" in `git show 7b91099f8:ROADMAP.md`.
- **bAAC exact arithmetic.** Same-compiler stream checks need a second Linux compiler.
  The published speed and decoder figures used fast-math, and a rerun lacked FDK and
  libxaac. MSVC, other toolchains and other C libraries are unverified.
- **bAAC lossless.** Damaged-frame search can spend its budget and skip the next
  frame. The harness selftests have no CI or numpy. Better compression needs its own
  plan and a fourth held-out set. Server lossless renditions and wrapper FLAC support
  are separate plans. ARM and MSVC speed is unmeasured. No test runs the lossless mode on
  Windows: CI only compiles the library there, with Visual C++.
- **Rename.** Changed-cache-key CI is unqualified, and no manual visual acceptance followed
  the rename of the library.
- **Decoding defaults** (owner, 2026-12-17: the [decision
  note](docs/verification/audio-decoding-defaults.md)'s recommended options). Open in
  the [plan](docs/plans/2026-12-17-1938-feat-audio-decoding-defaults-plan.md): Audio
  Core reports each channel's speaker and `libbac` labels frames from it (U2, U3);
  `libbac` trims and drains the surround delay (U4); `libbac_latm`, and `aac_latm`
  sources through the selected implementation (U5, U13; forcing `libbac` decodes them to
  silence); `libfdk_aac` decodes 8 channels instead of folding them to 5.1 (U6); 5.1
  output as configuration 6 (U8); the FFmpeg image build and pin (U9); one decoder rule
  that offline downloads also follow (U12); the docs (U14). Open beside it: under the
  `ffmpeg` setting, an AAC rendition of a source that is neither stereo nor 5.1 (6.1,
  for example) still carries a PCE that fdk-aac refuses with error 5.
- **Equalizer profiles** ([plan](docs/plans/2026-11-29-1700-feat-equalizer-profiles-and-output-assignments-plan.md)):
  acceptance waits on the coverage run and the live-updates suite under
  [Tests and CI](#tests-and-ci) and [Web app and website](#web-app-and-website).

## Registry relay

- **Default relay.** Installations use Baander's official registry relay by default
  (owner, 2026-12-10); only super admins host their own. No default registry address
  exists in the application or client code yet; update the
  [deployment topology](docs-book/part-1-operator-guide/getting-started/deployment-topology.md#the-optional-registry)
  once it does.
- **Start-up and enrollment.** `relay/cpp/server.cpp` prints one generic refusal for a
  weak key, a weak password and a missing group alike. `relay/tools/issue_enrollment.py`
  accepts any key of 32 to 4096 bytes.
- **Not verified.** The voter image's rqlited was probed once, with no test. The cluster
  contract asserts the key-exchange group against the release binary only, with the
  `openssl` tool as client, so no test asserts the group the registry's own client
  negotiates with a real voter. ML-DSA certificates wait on an end-to-end test with
  rqlite. The registry's rclone is built with `tlssha1=1`.

## Registry release acceptance

[Registry release acceptance](relay/README.md#release-acceptance) keeps whole-host
budgets; container limits or a brief local smoke cannot meet them.

- Supply five target hosts, or an agreed equivalent, for the optimized 1-CPU, 512-MiB
  whole-host profile, with snapshots, compaction, catch-up and backup upload.
  Sanitizer workers may be larger.
- Choose a stable runner and an accepted performance baseline before enforcing
  regressions above 10%.
- Reserve a 24-hour workload; compare equivalent post-warmup quiescent windows and
  fail sustained RSS growth above 1 MiB an hour or 10% of the baseline.
- Obtain the actual S3-compatible destination; qualify encrypted, versioned
  five-minute backups and isolated restoration with a five-minute RPO and a 30-minute
  RTO.
- Access to `de`, `ca`, `sg`, `au` and `fi` is unavailable (owner, 2026-10-04).
  Qualify five voters, volume-preserving rolling upgrades and bootstrap guards, no loss
  of acknowledged data after a two-voter failure, and leader recovery within 30
  seconds.

## Application release acceptance

- Rehearse backup restoration before migration rollout under the
  [upgrade guide](docs-book/part-1-operator-guide/maintenance/upgrading.md); this does
  not reopen the qualified fresh-install and migration behaviour.
- Resolve the notice, provenance and embedded-dependency gaps before release images
  are redistributed. Keep the evidence in the
  [application review](third_party/inventory/application-review.md), follow the
  [collection procedure](docs-book/part-2-developer-guide/contributing/packaged-inventory.md)
  per artifact, and keep [THIRD_PARTY.md](THIRD_PARTY.md)'s boundaries. The registry's
  inventory is separate.
- Qualify reproducibility and reference vectors only for the codec and DSP paths
  selected for release; [DSP guidance](packages/dsp/README.md) defines the evidence.
- Record the first production release's evidence. There are no production
  deployments; remove the temporary [AGENTS.md](AGENTS.md) policy only on the owner's
  explicit first-release announcement, not a tag, build or preparation.

## Deferred scope

- `ui/rn`, Android and Android TV included, is owner-deferred (2026-10-05): no
  feature, API or tooling reconciliation or CI lane resumes without the owner. The
  separate `ui/android` app was removed on 2026-10-26. Essentia is out of scope under
  [AGENTS.md](AGENTS.md).
- Forgejo acceptance is deferred (owner, 2026-11-05), and on 2026-12-16 the owner said
  to ignore Forgejo. Set aside with it: `ci.yaml` points Forgejo at the FFmpeg image
  tagged `7aa5172fb` (2026-11-26), which predates the disc title inputs and `libvvenc`.
  Dual-forge acceptance needs all gates green on one `master` revision, a pull request
  through each forge and a scheduled nightly on each. Unverified: Forgejo 15's
  workflow-token `permissions`, workspace mounts of socket-launched containers on hosted
  runners, and hosted backend memory and disk.
- Host sizes: the 1 GB claim was withdrawn on 2026-12-11, so no size below 4 GB carries
  a claim; the 8 and 16 GB household qualification is deferred; ARM64 and Raspberry Pi
  hardware qualification is outside the plans; the ARM64 images are open under
  [Deployment and host sizes](#deployment-and-host-sizes).
