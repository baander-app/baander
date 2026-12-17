---
title: Roadmap Batch Eight, December 2026 - Plan
type: fix
date: 2026-12-17
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Roadmap Batch Eight, December 2026 - Plan

## Goal Capsule

- **Objective:** The dead per-segment encoder path is gone, and hardware stream encodes apply `HW_BITRATE_MULTIPLIER` again. The unused `ImageConverter` is gone. On GitHub, CI pulls the Docker Hub images its drills use from copies on `ghcr.io`. Stored text that holds console markup or control characters reaches the console and the container log as literal text, in dev and in prod. Every party socket error frame names a stable reason and echoes the command's request ID. The media worker records the slots its children hold, so the 503's slot stage and the room-making count read what the worker holds. On a narrow screen the playing track opens the context panel without taking focus, so an open notification pane stays open.
- **Means:** removal by inventory, with a byte-identical stream argv at a multiplier of 1.0 (KTD2, KTD3); a digest-preserving copy in the `build` job and a per-job selection that falls back to Docker Hub (KTD4); escaping formatters registered per handler (KTD5); one error builder for every socket error frame (KTD6); a slot holder table the runner rewrites when its children change and the web count reads under the runner's lease (KTD7); a focus request that only user actions raise (KTD8). Five worker groups and the lead (Sequencing).
- **Authority:** AGENTS.md and the rules it names, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides neither.
- **Stop conditions:**
  - A change would remove or narrow a capability beyond the owner's decisions of 2026-12-16 (KD1 to KD7). `FFmpegAdapter`'s audio, loudness and subtitle methods, the audio and track storage resolvers and the measured loudness column stay (Open Question 1).
  - The socket change would alter an existing field, a `PartyRefusal` code or the text of a `message`, or make the non-member and unknown-party answers differ: stop. The owner approved additive fields only.
  - The slot change would alter when a session's `preparationStage` reads `awaiting_video_slot` on a signing or a session resource, end a session that today's rules keep, need a pooled connection the media manager does not hold today, or change `MediaSlotBounds`: stop and send the lead the reason.
  - `docker buildx imagetools create` gives a mirror digest that differs from the catalog's for an image: leave that image on Docker Hub, record it for U9, and do not fall back to `docker pull`, `tag` and `push`, which change the digest.
  - A change would touch a file under `docker/prod/`: stop. The user must name that file and the change.
  - Native-app groundwork stays: the party protocol, device pairing and the token grants keep every message and answer. `ui/rn` and Essentia stay untouched. VLC and libVLC stay out of every image.
  - Tests use generated fixtures; media libraries are the user's data.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, whose message carries the unit's checks and their results, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow).
- **Who finishes:** `ce-work` implements and verifies; `ce-simplify-code` runs when each group is done; `ce-code-review` runs over the batch before it is declared complete, and its justified findings are applied; the lead lands each unit and edits ROADMAP.md and CONCEPTS.md (U9).

---

## Product Contract

### Summary

Close the eighth roadmap batch: seven items the owner decided on 2026-12-16. The per-segment encoder path that lost its last caller in `cf08da0ce` goes, with its port methods, its fMP4 writer and its storage resolvers, and `SegmentEncoder` stops taking the two ports only that path used. The hardware bitrate multiplier moves into the stream command's rate control, so the worker command and both presentation identities scale together, and a value of 1.0 changes no argv. `ImageConverter` goes. CI on GitHub copies the operator helper, the fixture Redis, Mailpit and the proxy drill's nginx base to `ghcr.io` at their catalog digests and pulls them from there. The log formatters escape stored markup and control characters per handler. Socket error frames gain `reason` and `requestId`. The media worker keeps one row per child in a slot holder table, which the web side counts. The context panel takes focus only when a user opened it.

### Problem Frame

The owner's standing instruction is to work through ROADMAP.md autonomously and take the recommended option. Item 2 of ROADMAP.md's Next section lists batch eight; each area entry it links carries the owner's decision of 2026-12-16.

**Per-segment encoder path.** `cf08da0ce` (2026-10-17) deleted the Swoole task executor. It was the only caller of `SegmentEncoder::encodeInit`, `encodeSegment` and `buildAudioFilters` and of `FFmpegPortInterface::encodeInitSegment` and `encodeSegment`, and through them of `FMP4SegmentWriter`, `VideoProcessingRules::initSegmentFlags` and the storage port's `resolveInitSegmentPath` and `resolveSegmentPath`. The live path builds its command in `SegmentEncoder::buildStreamArgs`. The removed executor was also the only caller of `applyBitrateMultiplier`, so since that commit `HW_BITRATE_MULTIPLIER` changes nothing: hardware encodes run at the tier's table rates. The offline downloads plan (`docs/plans/2026-12-16-2020-feat-offline-downloads-plan.md`) builds its NVENC fix, its input clause extraction and its download job kind on this removal.

**Multiplier.** Every image ships `HW_BITRATE_MULTIPLIER=1.0` from `.env.example`, and `DeploymentRuntimeEnvironment::ALLOWED_KEYS` leaves the variable out, so an operator cannot set another value. A value of 0 or less makes the snapshot read return null, and every start then fails without a reason; INF makes the snapshot's `json_encode` throw at worker start (by reading). `HardwareTranscodeDiagnostics` prints sample commands in the removed per-segment shape with unscaled rates, beside the multiplier it reports. `TranscodeSessionSubscriber::complete` records the encoder's hardware flag, while admission recorded the burn-in profile's, so a software burn-in on a hardware worker enters the cost model as hardware.

**ImageConverter.** `src/Media/Infrastructure/Converter/ImageConverter.php` has had no caller since the initial commit; `ImageConversionAdapter` implements `ImageConversionPortInterface` through the package's `GdImageConverter`. The developer guide names `GdImageConverter` as the port's implementer and lists the old class as a legacy component.

**Docker Hub pulls.** In run 49088829026 the worker operator lifecycle drill and the standalone worker outage drill failed on Docker Hub's anonymous pull limit. Both failures pulled the `operatorHelper` role (`docker:29.7.2-cli@sha256:3f47…`) in `OperatorProvisioning::buildController()`. The `redis/` in one log path is the outage drill's Redis phase directory, not an image, and no CI drill pulls `redis:7-alpine`. The same run pulled `fixtureRedis` and `mailpit` anonymously in each of 16 job instances, 32 pulls per run, and the `web-runtime-drills` job builds `docker/nginx/Dockerfile.test` from `nginx:alpine3.24`. CI logs in only to `ghcr.io`. `ToolingConfiguration` already lets an environment variable override each image role.

**Console log escaping.** `ConsoleHandler::write()` writes the formatted record with `OUTPUT_NORMAL`, so Symfony's `OutputFormatter` interprets console markup in it, in dev and in prod. A stored path that holds `<href=…>` becomes an OSC 8 link on a decorated terminal, `<error>` becomes colour, and on an undecorated output both tags vanish. The prod JSON line goes through the same formatter: decorated, it no longer decodes; undecorated, its `context.path` loses the tags. `JsonFormatter` writes DEL and C1 characters raw, and the dev line formatter interpolates a stored path's raw ESC, OSC and C1 bytes into `dev.log` and the dev container stream. A research probe reproduced each case with host PHP against `vendor/` (Sources).

**Party socket errors.** `WebSocketController` sends about 45 kinds of `type: error` frame. Most carry only `message`; only `partyRefusal()` adds a `reason`, and only for a conflict that has one. No error frame says which command it answers, although `party.command`, `party.step` and `party.return` require a UUID `requestId` and `transcode.position` accepts one. `session.error` drops a conflict's `details.reason`. A native client has to parse English text to tell a retryable failure from a refusal.

**Slot stage.** The approved rule names `awaiting_video_slot` in a start's 503 when every video slot is occupied as its admission deadline passes; the start's own admissions do not count toward the slots (`TranscodeStartupWait::await` refuses the ones no worker accepted, then counts, so its accepted tiers count). `TranscodeSessionShareStore::occupiedVideoSlots()` derives the count from rows: accepted and ready executions, pending ones within their deadline, and disc menus that hold or wait for a slot. A slot that a media worker child holds after its row has left those predicates is missed:
- a child whose admission was refused, or whose deadline passed, while it booted a fresh kernel before its claim;
- a child whose execution was cancelled, completed or failed and has not exited;
- a disc menu child whose session closed or failed before the child's next renewal;
- video slots the runner withholds for slotless disc menu children beyond `MediaSlotBounds::PARKED_DISC_MENUS`;
- audio copies on a remux deployment's shared copy slots, which the count leaves out by design.
Batch six read that the misses explain an observed 503 without the stage; no run confirmed it. A child booting for a pending row within its deadline is counted today through the row. `makeRoomAmong` reads the same count to decide whether a start may end another member's silent session.

**Playing-track overlay.** Below 1024 px the context panel is an overlay. Its focus effect, keyed to `isOpen`, moves focus to the panel's close button whenever the panel opens, whoever opened it. The playing track opens the panel by itself after sign-in and on every track change while nothing is selected, and the artist page opens it on mount. The notification pane is a non-modal Radix popover, which closes on a focus move outside it, so the pane closes under the user.

### Key Decisions

Each decision is the owner's, of 2026-12-16, recorded in the ROADMAP.md area entry named.

- KD1. **`ImageConverter` goes** (Catalog). The JPEG and PNG output, the multi-preset call and the logged per-preset failure that only it offered go with it; nothing calls them. Governs R1.
- KD2. **The per-segment encoder path goes, and hardware encodes apply `HW_BITRATE_MULTIPLIER` again** (Media capacity and hardware). The owner weighed the planned H.266 support, whose per-codec bitrate factor on the encoder profile will take the environment value as an override. Governs R2, R3.
- KD3. **CI mirrors the drills' Docker Hub images to `ghcr.io` and pulls them from there** (Tests and CI). Governs R4.
- KD4. **Console logs escape stored text in both formatters** (Workers, logs and runtime): markup is shown literally, and C1 control characters become `\u00XX` text. Governs R5.
- KD5. **Party socket errors gain `reason` and the request ID, additively** (Watch parties). `message` and every existing field stay. Governs R6.
- KD6. **The media worker records its slots** (Playback waiting feedback), so the slot count the approved 503 rule reads is exact. The rule itself does not change. Governs R7.
- KD7. **The narrow-screen overlay does not take focus when it opens by itself** (Web app and website). Governs R8.

### Requirements

**Media**

- R1. `ImageConverter` is gone, and the developer guide names the class that implements the image conversion port.
- R2. No per-segment video encode method, port method, fMP4 writer or per-segment video storage resolver remains; the audio, loudness and subtitle methods and the audio and track resolvers stay (Open Question 1). At a multiplier of 1.0, every stream argv and every presentation fingerprint is byte-identical to today's.
- R3. A hardware stream encode scales its average rate, peak rate and buffer by the multiplier; a software encode and a burn-in's software fallback do not. The worker command, the worker's presentation identity and the web side's identity scale alike. A multiplier that is not a finite number above 0 stops the worker at start with a message that names it. The hardware diagnostics show the rates the stream command uses.

**CI**

- R4. On GitHub, CI pulls the operator helper, the fixture Redis, Mailpit and the proxy drill's nginx base from `ghcr.io` copies at the catalog digests. Forgejo and local runs keep pulling from Docker Hub. A copy that is missing or unreadable leaves that image on Docker Hub with a warning in the run, never a failed job.

**Logs and sockets**

- R5. A log record whose stored text holds console markup or control characters reaches the console in dev and prod with the markup shown as text and no raw ESC, DEL or C1 byte from the stored text. A prod console line decodes as JSON to the record's message and context. The dev line handlers write control characters as `\u00XX` text, and every prod JSON handler writes DEL and C1 as `\u00XX` escapes, with fields and key order unchanged.
- R6. Every `type: error` frame and every `session.error` frame carries a `reason` from a documented, stable vocabulary, and echoes `requestId` when the decoded command carried a UUID one. The rate-limit and invalid-JSON errors carry the reason only. The non-member and unknown-party answers stay identical to each other. The web client keeps today's behaviour.

**Playback**

- R7. The media worker records every child it runs, with its kind, its key and the slot it holds. The web side's video slot count reads those records while the writing worker holds its deployment lease, and derives a count from rows only for work that has no record. Each miss class in the Problem Frame counts for the 503's slot stage, and each except remux audio copies counts for room-making. A start whose deadline passes while a child of other work holds the last video slot names `awaiting_video_slot`, and the start's own refused admissions still do not count toward the slots, while its accepted tiers do. A session's `preparationStage` on a signing or a session resource reads as today.
- R8. On a narrow screen, a panel the playing track or a page mount opens takes no focus and leaves an open notification pane open. A panel the user opens moves focus to its close button, and Escape returns focus to where it was.

**Record**

- R9. ROADMAP.md drops the items this batch closes and narrows those it leaves open; CONCEPTS.md defines the slot holder; commit messages carry each unit's verification (AGENTS.md).

### Scope Boundaries

- Outside this batch, at the lead's request: the Favorites retirement, the offline downloads plan's own units (its U2, U7 and U8 build on this batch), the Docker Hub token rotation (an owner item), Forgejo, `docker/prod/`, `ui/rn` and Essentia.
- Considered and not built:
  - Scaling the declared HLS and DASH `BANDWIDTH` (1.05 times the peak rate, `TranscodeStreamingService`) and checking the HEVC level against a scaled buffer. Both matter only for a multiplier above 1.05 or 1.2 (Assumptions); every image ships 1.0, and no operator can set another value. The H.266 work, which makes the factor per codec, would reopen it; U9 records it.
  - Building the worker's `SegmentEncoder` with the snapshot's multiplier instead of the environment's. Both come from the same worker container's environment, and the job checks the snapshot's worker identity.
  - Committing mirror references to `tooling-defaults.json`. Local runs would need a `ghcr.io` login, and the nightly drift check would compare the mirror's tags instead of upstream's (`docs/solutions/developer-experience/docker-hub-rate-limits-pull-pinned-library-images-through-mirror-gcr-io.md`).
  - Copying by `docker pull`, `tag` and `push`. It pushes one platform's manifest, so the mirror digest differs from the catalog's.
  - Echoing `requestId` on the rate-limit error. The limit refuses a frame before decoding it by design (`testFramesOverTheRateLimitAreRefusedBeforeTheyAreDecoded`).
  - Escaping console markup in the file and stream handlers. Nothing runs `OutputFormatter` there, so the backslashes would stay in the log.
  - Estimating slots on the web side only. The owner chose a record; the downloads plan rejected a web-only count for preemption.
  - Writing the slot record per event, with each write fatal. A failed delete in `reap()` would stop `drain()` from waiting for the remaining children, and a database blip would drain the worker unit over an advisory count (KTD7).
  - Counting remux audio copies in `makeRoomAmong`. `TranscodeSessionShare::videoSlots()` leaves them out on purpose: no session holds them, so a start would end another member's silent session while short audio copies fill the copy slots. They count for the 503 stage only.
  - Telling a slotless disc menu child that waits for a grant apart from a parked one. Both have a row without a `client_id` and count alike in the withheld term. Grants run before admission and take any free slot, so a child waits only while every slot is taken and the count is already full.
  - Requesting focus at the user call sites of `setSelectedItem`. The Favorites retirement edits the context menus that call it.
- Deferred to Follow-Up Work:
  - `FFmpegAdapter::analyzeAudioLoudness`, `encodeAudioInitSegment`, `encodeAudioSegment` and `extractSubtitleTrack`, the storage port's audio and track resolvers, and two-pass measured loudness (`TranscodeJob::setMeasuredLoudness` and its column). None has had a caller since the initial commit or `cf08da0ce`, but each is a capability, and AGENTS.md asks before removing one (Open Question 1).
  - `oldestSlotHolder` may choose a session that holds no slot, such as a lapsed accepted row that waits for re-admission; ending it frees nothing for the start. Today's choice stays; U9 records it.
  - The runner launches a child for a pending row past its deadline only for the child to be refused at its claim. With the record, such a child holds a slot until it exits; a client that retries at once can meet its own previous children. A stale-row refuser is a change of its own; U9 records it.
  - The URL-parameter effect in `use-context-panel-selection.ts` checks `/albums/` and `/artists/`, while the detail routes are `/music/albums/…` and `/music/artists/…`, so it fires only during the redirect. Whether a detail page should select its item needs a product choice; U9 records it.
  - `PartyAnnouncer` opens the modal `PartySheet` by itself when a party ends, which takes focus on a narrow screen. A sibling case outside the owner's item; U9 records it.
  - An overlay opened without focus covers the main content while focus stays behind it (WCAG 2.2 SC 2.4.11). The owner's decision stands; U9 records the residual risk.
  - The build-time Docker Hub images (`php`, `node`, `composer`, `moby/buildkit`, `debian`) and Forgejo's own pulls. Not drills, and none failed (Open Question 2).
  - Whether `app:serve` and `messenger:consume` write each warning twice to the container stream, once through `stdout` and once through `console`. Inferred from the configuration, not run; U5 checks it in a preview, and U9 records what it shows.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **`ImageConverter` is deleted, and the media guide is corrected beside it.** The class, its row in `docs-book/part-2-developer-guide/contexts/media.md` and its sentence in `src/Media/README.md` go. The same table states that `ImageConversionAdapter` implements `ImageConversionPortInterface` and delegates to the package's `GdImageConverter`, and that `ImageDerivativeGenerator` depends on the port (`media.md:38`, `:99-100`). The README line sits in a generated section; the commit message names the reason for the hand edit, as the section's header asks.
- KTD2. **The per-segment path goes by inventory, and `SegmentEncoder` stops taking the ports only that path used.**
  - Removed: `SegmentEncoder::encodeInit`, `encodeSegment`, `buildAudioFilters` (orphaned since `cf08da0ce`) and the public `applyBitrateMultiplier`, with the stale docblock above `getEncoderProfile()` and the orphaned one at `:120-122`; `FFmpegPortInterface::encodeInitSegment` and `encodeSegment`; `FFmpegAdapter`'s two methods and its then-unread `$logger`, `$fmp4Writer` and `$encoderProfile`; `FMP4SegmentWriter`; `VideoProcessingRules::initSegmentFlags`; `TranscodeStoragePortInterface::resolveInitSegmentPath` and `resolveSegmentPath` with their implementations in `TranscodeFileStorage` and `SegmentFileResolver`; `SegmentFileResolver::resolveSegmentPathForRendition` and `segmentPrefix`, the old `v%d_a%d_<tier>_<n>.m4s` naming, which no sweep parses.
  - `SegmentEncoder`'s constructor becomes `(MediaExecutionPolicy $executionPolicy, EncoderProfile $encoderProfile = <software libx265>, float $bitrateMultiplier = 1.0, string $ffmpegPath = '/usr/bin/ffmpeg')`. After the removal only `forSubtitleBurnIn()` reads `$ffmpeg` and `$storage`, to pass them on. The 37 construction sites in 27 files change with it, and `EncodePresentationAdapter` drops its lazy `FFmpegPortInterface` and its `TranscodeStoragePortInterface`, which it injects only for this construction. `FFmpegPortInterface` and `FFmpegAdapter` then have no production consumer; their remaining four methods stay (Open Question 1).
  - Kept: `buildAudioFiltersForProfile`, `buildVideoFilters`, `buildStreamArgs`, `forSubtitleBurnIn` and `getEncoderProfile`; the live file names (`init-0.mp4`, `track-N-seg-NNNNN.m4s`) and the served `init.mp4` routes.
  - `config/services.yaml` loses the `FMP4SegmentWriter` definition and the two `FFmpegAdapter` arguments.
- KTD3. **The multiplier scales the rate control of a hardware stream encode, in one helper that the command and the diagnostics both call.**
  - A static `VideoProcessingRules::encodedTier(EncoderProfile $profile, QualityTier $tier, float $multiplier): QualityTier` returns the tier with its average rate, peak rate and buffer multiplied and rounded (the body of today's `applyBitrateMultiplier`) when the profile is hardware and the multiplier is not 1.0, and the tier itself otherwise. `buildStreamArgs` passes its result to `rateControlFlags` at the rate-control line, the only place it reads the tier's rates. That line sits outside the input clauses the downloads plan extracts.
  - The worker command, the worker-side identity (`TranscodeSessionSubscriber`) and the web side's identity (`EncodePresentationAdapter`, built from the snapshot's multiplier) all go through `buildStreamArgs`, so they agree by construction. Scaling at a caller would break the equality that completed-artifact reuse checks (`CompletedVideoArtifactAdapter`).
  - `forSubtitleBurnIn()` keeps returning a software `libx264` encoder at 1.0, so a hardware burn-in's fallback is never scaled.
  - `SegmentEncoder`'s constructor and `HardwareCapabilitiesProber` refuse a multiplier that is not finite or not above 0, with a message that names `HW_BITRATE_MULTIPLIER`. The prober runs at worker start, so a bad value stops the worker there instead of failing every start later. No image lets an operator set the value today, but a value of 0 or less already fails every start without a reason (Problem Frame), and once the multiplier applies again a bad value would reach the encoder's rate flags.
  - `HardwareTranscodeDiagnostics` prints, per tier, a test encode with the stream command's encoder flags and `encodedTier`'s rates to `-f null -`, instead of the per-segment init command. `debug-hw-transcode.md` says what the sample is.
  - `TranscodeSessionSubscriber::complete` records the hardware flag of the encoder that ran, the burn-in profile's when it applied, as admission does.
  - At 1.0 nothing changes: no argv, no fingerprint, no cached job. A hardware worker built with another value gets new fingerprints and therefore new jobs; its old artifacts stop being matched. That is the correct invalidation.
- KTD4. **CI copies each drill image once per digest in the `build` job, and each consumer job selects a copy only when it resolves to the catalog digest.**
  - Mirrored: the `operatorHelper`, `fixtureRedis` and `mailpit` roles, and the `FROM` image of `docker/nginx/Dockerfile.test`. A mirror reference keeps the source's tag and digest under a flat name, `ghcr.io/baander-app/mirror-<repository path with slashes as dashes>:<tag>@sha256:<digest>`. Flat names avoid nested packages, whose handling was not checked.
  - The mapping and the commands live in a new class, `packages/baander-dev-ci/src/Images/DrillImageMirror.php`, behind a thin `scripts/ci-image-mirror.php` with two operations:
    - `copy <registry/owner>`: for each image, `docker buildx imagetools inspect` the mirror reference; when it does not resolve, `docker buildx imagetools create --tag <mirror tag> <source by digest>`, then inspect again and compare the digest. A failure or a different digest prints a `::warning::` and exits 0.
    - `select <registry/owner>`: for each image whose mirror reference resolves to the catalog digest, print the override line for `$GITHUB_ENV`: `BAANDER_TEST_DOCKER_CLI_IMAGE`, `BAANDER_TEST_REDIS_IMAGE`, `BAANDER_TEST_MAILPIT_IMAGE`, and `BAANDER_CI_PROXY_BASE_CONTEXT` (`<FROM reference>=docker-image://<mirror reference>`). An image that does not resolve gets no line and a warning, so it stays on the catalog's Docker Hub reference.
  - `ci.yaml`, GitHub only:
    - `build` gains one step, "Mirror the drills' Docker Hub images", after the registry login, under the trusted-run guard and only when the job's `HAS_DOCKERHUB` is true (set as `dependency-advisories.yaml` sets it, since a step condition cannot read secrets). The step copies the job's Docker config into a temporary `DOCKER_CONFIG` directory, which keeps the `ghcr.io` login, logs in to Docker Hub there with the existing `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN`, runs `copy`, and deletes the directory before it ends. No later step of `build`, such as `yarn install` with its dependency scripts, can then read the token. A pull request that moves a catalog digest copies the new one before its consumer jobs start, since they all need `build`.
    - Every job in `IMAGE_CONSUMERS` gains "Select mirrored drill images" (`select … >> "$GITHUB_ENV"`) before "Pull fixture images", identical in all of them, as `testEveryCheckJobPreparesAndReceivesTheImagesAlike` requires. A fork pull request runs it without a login and selects only public copies.
    - The "WebSocket proxy credential logging" step passes `--build-context "$BAANDER_CI_PROXY_BASE_CONTEXT"` when it is set. A build context replaces a `FROM` only when keyed by the full `FROM` string, digest included (the solution doc above).
  - On Forgejo both steps are skipped, so its runs keep today's references. `tooling-defaults.json` stays on Docker Hub, so local runs need no login and the drift check keeps tracking upstream tags. The roles, their environment variables and `ToolingConfiguration` do not change.
  - `PublicationWorkflowTest::writeKind()` classifies a step by its `run` text, and `imagetools create` runs inside the PHP class, so the copy needs a kind of its own. A step whose `run` calls `ci-image-mirror.php copy` gets the kind `mirror`, matched before `docker login` as `ci-package-store.php save` is. `writesPackages()` counts it, and the trusted-run guard and fork-skip checks cover it. `testFullRunsKeepAGroupOfTheirOwnAndPublishNoImage` accepts the `mirror` step, with the Docker Hub login inside it, only in `build` and only on GitHub; every publish stays limited to `build-and-push` on a master push. The `build` job already holds `packages: write`.
  - New `ghcr.io` packages start private. Until an organization owner makes the four mirror packages public, trusted runs read them with the workflow token and fork runs fall back to Docker Hub (Definition of Done).
- KTD5. **Escaping formatters, registered per handler, in `src/Shared/Infrastructure/Logging/`.**
  - `EscapingLineFormatter` extends `LineFormatter` and writes C0 controls other than tab and newline, DEL and C1 as `\u00XX` text in the formatted line. Every dev handler uses it: `file`, `error`, `stdout`, `console` and `deprecation`.
  - `EscapingJsonFormatter` extends `JsonFormatter` and rewrites DEL and C1 to `\u00XX` after encoding, the technique of `AdminCommandSupport::prettyJson`. Raw DEL and C1 can only occur inside JSON strings, so the line stays valid and decodes to the same data. Every prod handler uses it. Fields, key order and the trailing newline do not change.
  - `ConsoleLineFormatter` and `ConsoleJsonFormatter` extend those two and pass the result through `OutputFormatter::escape()`. Only the `console` handler uses them, because only `ConsoleHandler` runs `OutputFormatter`. The bytes the console writes then equal the line the formatter built: markup shows as text, and a prod line decodes as JSON.
  - The classes take nothing from `src/Shared/Interface/`, which deptrac forbids Shared Infrastructure to depend on; the control escape is a small private helper of the line formatter. They are autowired by class name through the `App\` resource, so `config/services.yaml` does not change, and `monolog.yaml` names them as each handler's `formatter:`. The handler names stay, since `ProductionOAuthKernel` replaces handlers by id.
  - Escape, not strip: a stored path keeps every character, visibly. `TerminalText::clean()`, which strips, stays the console commands' own helper.
- KTD6. **One error builder for every socket error frame, with the payload passed in.**
  - A private `errorFrame(string $reason, string $message, ?array $payload = null): array` builds `['type' => 'error', 'message' => …, 'reason' => …]` and adds `requestId` when `$payload` is an array whose `requestId` is a string UUID. Each push site passes its decoded payload explicitly. There is no per-instance "current request" state, because one controller instance serves every connection of a worker. `session.error` frames get the same `reason` and echo.
  - The vocabulary, snake_case like `PartyRefusal`:

    | Cause | `reason` |
    |---|---|
    | rate limit (no echo) | `rate_limited` |
    | invalid JSON (no echo) | `invalid_json` |
    | no or empty `type`; a missing or malformed field (`sessionId`, `room`, a validation failure, a bad position, generation, progress or request ID) | `invalid_message` |
    | not authenticated | `not_authenticated` |
    | unknown `type` | `unknown_message_type` |
    | room join refused | `unknown_room`, `party_room_requires_party_join` |
    | room limit | `room_limit_reached` |
    | every "Invalid public identity" | `party_not_found` |
    | a conflict with a string `details.reason` | that reason, unchanged (the 14 `PartyRefusal` codes, `member_input_bound`, others) |
    | a refusal without a reason | `party_operation_refused` |
    | party catch-alls | `party_join_failed`, `party_leave_failed`, `party_operation_failed` |
    | party clock | `party_clock_unavailable` |
    | identity lookup failure | `identity_lookup_unavailable` |
    | unknown or unowned transcode session | `transcode_session_not_found` |
    | transcode position catch-all | `transcode_position_failed` |
    | `session.error`: a conflict with a reason | that reason, for example `playback_control_stale_revision` |
    | `session.error`: other refusals; failures | `playback_refused`; `playback_failed` |

  - Every "Invalid public identity" cause keeps one reason and one message, so the non-member and unknown-party answers stay byte-identical. `message` keeps today's text everywhere, the unknown type's included.
  - `disc_menu.watch_refused` is a refusal type, not an error frame; it does not change.
  - The web client's `party-socket.ts` `receive()` stores an error as a refusal only when its `reason` is a `PartyRefusal` code (`isPartyRefusal`). Today it stores any error with a string `reason`; without the narrowing, a new reason would overwrite a pending party refusal.
  - `docs-book/part-2-developer-guide/architecture/real-time-patterns.md` documents the vocabulary and the echo rule as the contract native clients build on.
- KTD7. **The media worker rewrites its slot holder rows whenever its children change, and the web count reads them under the worker's lease.**
  - Table `media_slot_holders`, one row per child of a live media worker runner:
    - the runner's identity: `namespace`, `boot_id`, `worker_id`, `launch_generation` and `lease_epoch`, with the types `worker_deployment_leases` and `MediaWorkerIdentity` use;
    - `holder_kind text`, with `chk_media_slot_holders_holder_kind` allowing `video`, `audio` and `disc-menu`, the kinds the runner launches;
    - `holder_key text`: the video job's ID, the audio runtime key or the disc menu session's ID, the key the runner passes to the child. One text column is a stated exception to typed keys: audio keys (`AudioRenditionInput::KEY_PATTERN`) are not UUIDs, and the table holds tens of rows;
    - `session_id uuid NULL`: for a video child, the session its admission named, from the pending snapshot;
    - `client_id text NULL` and `client_generation bigint NULL`: the native slot the child holds; null while a disc menu child is parked or waits for a grant. `nextGeneration` runs to `PHP_INT_MAX`, so the generation is `bigint`;
    - `launched_at timestamptz NOT NULL`, from the runner's memory;
    - primary key `media_slot_holders_pkey` on (`namespace`, `boot_id`, `launch_generation`, `holder_kind`, `holder_key`); `uniq_media_slot_holders_namespace_client_id` on (`namespace`, `client_id`) where `client_id` is not null. No foreign keys: job cleanup deletes runtime rows while a child may still run. A logged table: crash recovery must not empty it under running children.
    - A read-only Doctrine mapping entity declares the table, the partial unique index (`options: ['where' => …]`) and the check, as `TranscodeRuntimeEntity` does, so the schema comparison stays clean.
  - The runner writes through a new interface, `MediaSlotRecordInterface` in `src/Transcode/Infrastructure/Worker/`, implemented by `DoctrineMediaSlotRecord` on the default Doctrine connection, the media manager's counted connection (`MediaSlotBounds::CONTROL_ROLE_CONNECTIONS`). No new pooled client is needed, so `MediaSlotBounds` does not change. The record takes the runner's `MediaWorkerIdentity` from `MediaWorkerEnvironment::identity()`, which only a media-role process has, so `config/services.yaml` builds it by factory, as it builds `DoctrineMediaWorkerAuthority`.
    - `sync(list<holder>)` rewrites this launch's rows to the given set in one transaction: delete the rows that match the whole identity, insert the set. Transaction-mode PgBouncer serves it. Every statement matches the identity, so a late write of a dying runner cannot touch a successor's rows.
    - The runner marks its record stale on every launch, park, grant and reap, and syncs at the end of a step when it is stale. A launch is therefore recorded after `proc_open` succeeded, a grant after the channel write succeeded, and a reap after `proc_close`, one step (50 ms) after the event at most. The pending row covers a new child until then.
    - A failed sync logs a warning, keeps the record stale and is retried in later steps. Only a constraint violation, a logic error, throws. The count is advisory, so a database blip must not drain the unit, and `reap()` and `drain()` never wait on a write: `drain()` reaps every child first, then tries one sync of the empty set, and rows it cannot delete stop counting when the lease expires.
    - `prepare()` deletes the namespace's rows of other launches after `assertActive()`, guarded in SQL by this launch's active lease, and throws on failure, as its pending queries already do. The split worker calls it through `run()`; the compact worker calls it from `bin/worker-control-loops.php` and drains through `CooperativeLoopHost::drain()`. Both paths reach the runner's own methods.
  - The live rows are those whose `namespace`, `boot_id` and `lease_epoch` hold an active deployment lease that has not expired (`l.state = 'active' AND l.expires_at > transaction_timestamp()`), the lease alone. A boot's retirement request does not end its rows, because its children still hold their slots while they drain. A runner that died stops renewing at drain start, so its rows count for at most the 30 s control lease (`LeaseAuthority::CONTROL_TTL_SECONDS`).
  - `occupiedVideoSlots()` keeps its name and counts, in one statement over a `MATERIALIZED` set of live rows:
    1. live rows whose `client_id` is one of the profile's video client IDs and whose kind is in the room-making allow-list, `video` and `disc-menu`;
    2. `GREATEST(0, live slotless rows − MediaSlotBounds::PARKED_DISC_MENUS)`, the video slots the runner withholds (`MediaWorkerRunner::withheldVideoSlots()` over the same constant);
    3. today's derived rows (`OCCUPIES_SLOT`, and `DISC_MENU_HELD` with `DISC_MENU_OCCUPIES_SLOT`) whose key has no live row, by `NOT EXISTS`.
    A key with a live row counts by its row alone, so no work counts twice. The profile's video client IDs reach the query as a parameter.
  - `holds_slot` in `SELECT_HELD` and `SELECT_DISC_MENU`, and `oldestSlotHolder`'s filter, use the same expression: a live row on a video slot for that job and session or that menu, or, without a live row, today's predicate. `makeRoomAmong`'s `occupied` and its `freed` then read one definition, and `end()` still sends the cancel only when `holds_slot` is true.
  - A video live row belongs to the session of the job's runtime row when the live row's launch holds that row's claim (`worker_namespace`, `worker_boot_id` and `worker_launch_generation` match, and `holder_key` is the job), and to its own `session_id` otherwise. The distinction matters after a takeover: `TranscodeRuntimeState::admit` hands a refused job to a new session, and `claim` goes by job, so a child launched for the refused admission can claim the job for its successor. `holds_slot`, `oldestSlotHolder`'s filter and the slot wait use this attribution, so `end()` stops the encoder of the session it ends.
  - The slot wait for the 503 is a new store method behind `TranscodeSessionShare::everyVideoSlotOccupied()`, which takes the start's sessions that no worker accepted, the ones `refuse()` returns. It answers in one statement whether the slots are full without them: the same count with `audio` added to the allow-list (remux audio copies hold the shared copy slots there), minus the live rows attributed to one of those sessions and the derived rows whose `session_id` is one of them, compared to the video slots.
  - The start's accepted tiers count, as they do today: with two video slots, one held by another member and one by the start's accepted 360p tier, a 720p tier that misses its deadline names the stage. `TranscodeStartupWait::await()` keeps its order, the refusal first and then the one statement, so a session that a worker accepted as the deadline passed counts as accepted. A refused session's child that exits in between changes nothing, since its row is left out either way. The approved rule and its docblock ("its own admissions … do not count toward the slots") stay as they are; the admissions it names are the refused ones.
  - `TranscodeStreamingService::preparationStage` keeps deriving `awaiting_video_slot` from ownership; a signing and a session resource read as today.
  - The counted kinds are allow-lists in named constants, one per consumer, so a kind that is not listed, such as the downloads plan's `download`, is never counted.
- KTD8. **A focus request that only user actions raise.**
  - `useContextPanelStore` gains a non-persisted `focusRequest` counter. Every action that opens the panel raises it, except when called with `{ focus: false }`: `setSelectedItem`, `selectItemKeepingTab`, `setActiveTab`, `setOpen(true)` and `openParty`. The persisted fields do not change, so no preference write starts (`use-preference-bootstrap.tsx` saves on `mode` and `activeTab` only).
  - The playing-track effect in `use-context-panel-selection.ts` and `ArtistDetailPage`'s mount effect pass `{ focus: false }`. No other caller changes, the context menus included.
  - `ContextPanel`'s focus effect depends on `focusRequest` and `isOpen`. On a narrow screen with the panel open, a request it has not handled yet remembers what had focus and moves focus to the close button. An `isOpen` change without a request moves nothing. When `isOpen` turns false, focus goes back only if the panel took it.
  - An open call without `{ focus: false }` raises `focusRequest` even when the store's no-op guard leaves the item, the tab and `isOpen` as they are. A user action aimed at a panel that opened by itself, such as `q` on the tab it already shows, therefore moves focus in.
  - `c17916e0f`'s lesson holds: the selection is not deferred.

### High-Level Technical Design

The media worker's slot record and the counts the web side reads (KTD7):

```mermaid
flowchart LR
  subgraph Worker[Media worker runner]
    E[launch, park, grant, reap] --> St[record marked stale]
    St --> Sy[end of step: sync this launch's rows in one transaction]
    Sy -->|failed| St
  end
  subgraph DB[PostgreSQL]
    H[(media_slot_holders)]
    Dr[(transcode_runtime_state, disc_menu_sessions)]
    Ls[(worker_deployment_leases)]
  end
  Sy --> H
  subgraph Web[Web start]
    C[occupiedVideoSlots: video, disc-menu] --> M[makeRoomAmong]
    W[slot wait: video, disc-menu, audio; the start's unaccepted sessions left out] --> S[503 stage]
  end
  H -->|live rows: active, unexpired lease| C
  H --> W
  Ls --> C
  Ls --> W
  Dr -->|keys without a live row| C
  Dr --> W
```

| Child or work | `occupiedVideoSlots()` | slot wait |
|---|---|---|
| child holding a video client ID, kind `video` or `disc-menu` | 1, from its row | 1, unless its session is one of the start's unaccepted sessions |
| remux audio copy on a shared copy slot | 0 | 1 |
| slotless disc menu children (parked or waiting) | `max(0, n − 4)` together | the same |
| child that ended, was cancelled or refused, and has not been reaped | 1, from its row | 1, unless its session is one of the start's unaccepted sessions |
| row of a launch whose lease is not active or has expired | 0 | 0 |
| pending admission within its deadline, no child yet | 1, derived | 1, unless its session is one of the start's unaccepted sessions |
| accepted or ready execution without a live row (its worker lost the lease) | 1, derived, as today | the same |
| disc menu holding or waiting for a slot, without a live row | 1, derived, as today | 1 |

The 503 decision at the deadline (KTD7):

```mermaid
flowchart TB
  A[Polls end with sessions not accepted] --> B[Refuse own pending admissions]
  B --> C[One statement: work other than the start's unaccepted sessions, against the video slots]
  C --> D{Were the slots full?}
  D -->|yes| Y[503 with awaiting_video_slot]
  D -->|no| N[503 without a stage]
```

The mirror path on GitHub (KTD4):

| Job | Step | Effect |
|---|---|---|
| `build`, trusted runs | `copy`, with a Docker Hub login in a temporary config beside the job's `ghcr.io` login | each mirror exists at the catalog digest, or a warning |
| every consumer | `select` into `$GITHUB_ENV` | role overrides for the copies that resolve |
| every consumer | "Pull fixture images" | pulls the selected references |
| drill steps | `OperatorProvisioning`, the proxy build | pull the helper and the nginx base from the copies |
| Forgejo | both steps skipped | today's references |

### Interfaces for the offline downloads plan

The downloads plan's U2, U7 and U8 build on this batch. Once U2, U3 and U7 have landed, that plan may assume the following:

- **Removal.** `SegmentEncoder` has no `encodeInit`, `encodeSegment`, `buildAudioFilters` or `applyBitrateMultiplier`, and its constructor is `(MediaExecutionPolicy, EncoderProfile = software libx265, float $bitrateMultiplier = 1.0, string $ffmpegPath)`. `FFmpegPortInterface` has no init or segment method, `FMP4SegmentWriter` is gone, and the storage port has no `resolveInitSegmentPath` or `resolveSegmentPath`. U7's `SourceInputClauses` and its argv snapshot build on the new constructor.
- **Line references.** The removal shifts `SegmentEncoder`'s lines. The downloads plan's `buildVideoFilters :74-107`, `buildStreamArgs :181-327` and `forSubtitleBurnIn :55-60` go stale; the method names stay valid.
- **Multiplier.** It is applied only at `buildStreamArgs`' rate-control line, through `VideoProcessingRules::encodedTier`, outside the input clauses. A download builder that shares the input clauses and calls `rateControlFlags` with the table tier never sees it (the downloads plan's KTD8). Tone mapping stays in `buildVideoFilters`.
- **Slot record.**
  - `media_slot_holders.holder_kind` records each child's kind, and the runner's single launch path feeds the record, so a `download` child launched through `launch()` is recorded without a new write path.
  - The downloads plan's U8 adds `download` to `chk_media_slot_holders_holder_kind` in its own migration (`DROP` and `ADD CONSTRAINT`). It needs no change to the counts: both consumers count by allow-list, so a download-held video slot reads as free to `makeRoomAmong` (through `occupiedVideoSlots()`) and to the 503's slot wait (through `everyVideoSlotOccupied()`, which now takes the start's unaccepted sessions).
  - A live tier that waits for a yielding download has no row, and download rows are not counted, so a yield that misses the deadline answers 503 without the stage. That follows from KTD3 of the downloads plan.
  - The yield path (yield, child exit, reap, live launch) carries two syncs; U8's yield-to-claim measurement includes them.
- **Not provided:** the extraction of `SourceInputClauses`, the yield message on the slot channel, the pending row's flag and per-command niceness, all of them the downloads plan's own; the pending row's flag needs its own migration.

### Assumptions

Taken in place of questions to the owner, each with its reason:

- The drills' Docker Hub images are the images a drill job pulls at run time: the three roles and the proxy drill's nginx base. The build-time images are not drill images and did not fail.
- The copy logs in to Docker Hub with the existing `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN`, inside its own step only. An anonymous copy from a GitHub-hosted runner would meet the same limit. The token's pending rotation changes its value, not this use; like the drift check, the copy needs only a "Public Repo Read-only" token.
- Forgejo keeps Docker Hub. The owner named `ghcr.io`, the failures were on GitHub, and Forgejo runs on a LAN host with its own address.
- A copy problem never fails CI: the selection falls back to Docker Hub with a warning, which is no worse than today.
- The control escape covers every dev line handler and every prod JSON handler, not only the console handler. The owner's text names "the JSON lines" of the container stream, and the dev stream writes raw ESC today. DEL is escaped with C1, since JSON writes it raw too.
- `session.error` frames get `reason` and the echo too. The owner's decision names party socket errors; `session.error` comes from the same controller, carries the same `requestId` on transfer and control, and drops a conflict's reason today.
- `requestId` is echoed only when it is a UUID, the format every command that carries one requires; anything else is client text the server already rejects.
- The 503 rule keeps its documented form: the start's own refused admissions do not count toward the slots, and its accepted tiers do. The record makes the count of other work exact; changing the rule or the signing's derivation would change an API field's meaning, which AGENTS.md leaves to the owner.
- Remux audio copies count for the 503's slot wait and not for room-making (Considered and not built).
- The record is advisory: a failed sync is retried instead of draining the unit. Today a failed pending query drains it, which stays.
- The record's shape mirrors the runner's own slot state, the only exact source, so ce-plan's comparison of alternative shapes was skipped.
- The HEVC level thresholds (1080p above 1.2, 1440p above 1.25, 12K above 1.05) and the BANDWIDTH margin of 1.05 come from arithmetic on the tier constants, not from an encoder run.

### Risks & Dependencies

- U2 changes 37 construction sites in 27 files, test fixtures included (`tests/Fixtures/Worker/media-cost-hardware.php`); `composer check:imports` gates the unused imports the change leaves.
- U3 must leave every argv and fingerprint unchanged at 1.0. The 8K case at 1.0 in `SegmentEncoderStreamArgsTest` and `EncodePresentationIdentityTest` are the guards; the downloads plan's argv snapshot does not exist yet.
- U7's migration and Favorites U1's migration both add versions; the lead gives U7's its timestamp at landing so versions stay in order.
- What the record cannot say: a runner blocked in a database call, for up to PgBouncer's pool wait, or that closed admission for a heap recycle, keeps showing its exited children until its next sync. That overcount can name the stage, or end a silent session, only while no slot could be admitted anyway.
- U7's counts read `worker_deployment_leases` from the Transcode store. `DoctrineMediaWorkerAuthority` and the scheduler already read it; the query keeps the columns it relies on in one constant.
- U5 and Favorites U4 both edit `config/packages/monolog.yaml`; the second to land rebases.
- U4 changes `ci.yaml`, which selects every job (`selection.shared`), and its effect shows only on GitHub after landing. The first master run after U4 is its real check.
- U6 changes 11 exact payloads in `WebSocketControllerTest` and the exact answer in `PartyLiveRoomWiringTest`. The non-member and unknown-party tests stay byte-identical to each other.
- U8's Vitest case relies on jsdom delivering the `focusin` that Radix's dismissable layer listens for; the Playwright case confirms it in a browser.
- Workers' hard-linked `vendor` can lag their worktree's lock files (`docs/solutions/developer-experience/hard-linked-dependencies-lag-the-worktrees-lock-files.md`).

### Sequencing

| Group | Units | Owner and owned files |
|---|---|---|
| Lead | U1 and U4 first; U9 after the others | main checkout; `src/Media/Infrastructure/Converter/ImageConverter.php` and the media docs; `.github/workflows/ci.yaml`, `PublicationWorkflowTest.php`, `packages/baander-dev-ci/src/Images/`, `scripts/ci-image-mirror.php`; integration of the workers' `config/services.yaml` and `migrations/` hunks; `ROADMAP.md`, `CONCEPTS.md` |
| Encode | U2, then U3 | worker; `src/Transcode/Infrastructure/FFmpeg/`, `src/Transcode/Infrastructure/HLS/FMP4SegmentWriter.php`, `src/Transcode/Infrastructure/Storage/`, `EncodePresentationAdapter.php`, `FFmpegPortInterface.php`, `TranscodeStoragePortInterface.php`, `VideoProcessingRules.php`, `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`, the tests and fixtures that construct `SegmentEncoder`, the encoder docs |
| Slots | U7 | worker with the postgres specialist's profile; `src/Transcode/Infrastructure/Worker/`, `TranscodeSessionShareStore.php`, `TranscodeSessionSharePort.php`, `TranscodeSessionShare.php`, `TranscodeStartupWait.php`, the new entity, a migration draft, their tests, the worker runtime and transcode docs |
| Logs | U5 | worker; `src/Shared/Infrastructure/Logging/` (the new formatters), `config/packages/monolog.yaml`, their tests, the coding conventions page |
| Sockets | U6 | worker; `src/Shared/Interface/Controller/WebSocketController.php`, `ui/web/src/features/party/services/party-socket.ts`, their tests, the protocol docs |
| Overlay | U8 | worker; `ui/web/src/features/layout/` (store, hook, `ContextPanel.tsx`), `ArtistDetailPage.tsx`, the new Vitest and Playwright specs |

The five worker groups start together and land in the order they finish. Encode and Slots share no file: Encode owns `TranscodeSessionSubscriber.php`, Slots owns `TranscodeSessionShare*`. The lead lands U1 and U4 while they work, and messages the Favorites session before integrating `config/services.yaml` (U2, U7), `migrations/` (U7) and `monolog.yaml` (U5).

Shared hot spots per unit: U2 `config/services.yaml` and `tests/Fixtures/`; U4 `.github/workflows/ci.yaml`; U7 `migrations/` and `config/services.yaml`; U9 `ROADMAP.md` and `CONCEPTS.md`. U1, U3, U5, U6 and U8 touch none; U5 shares `monolog.yaml` with Favorites U4.

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Remove `ImageConverter` | `ImageConverter.php`, `contexts/media.md` | none |
| U2 | Remove the per-segment encoder path | `SegmentEncoder.php`, `FFmpegAdapter.php`, `FMP4SegmentWriter.php`, storage resolvers | none |
| U3 | Apply the hardware bitrate multiplier in the stream command | `VideoProcessingRules.php`, `SegmentEncoder.php`, `HardwareTranscodeDiagnostics.php` | U2 |
| U4 | Pull the drills' Docker Hub images from `ghcr.io` copies | `ci.yaml`, `DrillImageMirror.php`, `PublicationWorkflowTest.php` | none |
| U5 | Escape stored text in log formatters | `src/Shared/Infrastructure/Logging/`, `monolog.yaml` | none |
| U6 | Name a reason and echo the request ID in socket errors | `WebSocketController.php`, `party-socket.ts` | none |
| U7 | Record the media worker's slots and count them | `MediaWorkerRunner.php`, `TranscodeSessionShareStore.php`, `TranscodeStartupWait.php`, a migration | none |
| U8 | Keep the narrow overlay from taking focus | `context-panel-store.ts`, `ContextPanel.tsx`, `use-context-panel-selection.ts` | none |
| U9 | Roadmap and concepts record | `ROADMAP.md`, `CONCEPTS.md` | U1 to U8 |

### U1. Remove `ImageConverter`

**Goal:** the unused converter is gone, and the media guide names the port's real implementer.

**Requirements:** R1.

**Dependencies:** none.

**Files:**
- `src/Media/Infrastructure/Converter/ImageConverter.php` (deleted)
- `src/Media/README.md` (line 14, in the generated section; the commit message states why it was edited by hand)
- `docs-book/part-2-developer-guide/contexts/media.md` (`:38`, `:99-101`)

**Approach:** KTD1. Nothing registers, excludes or tests the class; the `App\` resource stops finding it, and the compiled container does not change. `docs/plans/2026-11-26-2023-fix-roadmap-open-items-plan.md` mentions it in a historical scope line and stays as it is.

**Test scenarios:** Test expectation: none -- the deletion of an unreferenced class and a documentation fix; the static gates and the Media unit tests are the check.

**Verification:** `make phpstan PHPSTAN_OPTIONS='--no-progress src/Media'`, `composer check:imports` and `composer deptrac` pass; `php scripts/test.php run unit tests/Unit/Media` passes; `git grep -nw ImageConverter -- src tests config packages docs-book` finds nothing.

### U2. Remove the per-segment encoder path

**Goal:** no per-segment encode code remains, and the live command is unchanged.

**Requirements:** R2.

**Dependencies:** none.

**Files:**
- `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php`
- `src/Transcode/Application/Port/FFmpegPortInterface.php`
- `src/Transcode/Infrastructure/FFmpeg/FFmpegAdapter.php`
- `src/Transcode/Infrastructure/HLS/FMP4SegmentWriter.php` (deleted)
- `src/Transcode/Domain/Service/VideoProcessingRules.php` (`initSegmentFlags`)
- `src/Transcode/Application/Port/TranscodeStoragePortInterface.php`, `src/Transcode/Infrastructure/Storage/TranscodeFileStorage.php`, `SegmentFileResolver.php`
- `src/Transcode/Infrastructure/Transcode/EncodePresentationAdapter.php`
- `config/services.yaml` (the `FMP4SegmentWriter` definition and two `FFmpegAdapter` arguments; the lead integrates)
- the 26 test and fixture files that construct `SegmentEncoder`, among them `tests/Fixtures/Worker/media-cost-hardware.php`, the transcode browser drills' `tests/Fixtures/Transcode/AdaptiveBrowserBootstrap.php` and `PublicationBrowserBootstrap.php`, `tests/Fixtures/Transcode/BlurayEncodeSeekTest.php` and `tests/Integration/Transcode/Infrastructure/Packaging/ProgressiveMediaPublicationTest.php`; and `EncodePresentationAdapterTest.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/FFmpegAdapterSegmentTest.php` and `tests/Unit/Transcode/Infrastructure/HLS/FMP4SegmentWriterTest.php` (deleted)
- `tests/Unit/Transcode/Infrastructure/FFmpeg/MediaExecutionBoundaryTest.php` (the 'video init' and 'video segment' rows; the adapter construction)
- `tests/Unit/Transcode/Infrastructure/Storage/TranscodeStorageBoundaryTest.php` (the generation-scope probes at `:54` and `:83` move to `resolveTrackInitSegmentPath`; the removed resolvers' rows go)
- `tests/Unit/Transcode/Domain/Service/VideoProcessingRulesTest.php` (`:166-176`)
- `tests/Unit/Transcode/Infrastructure/Swoole/TranscodeCommandSnapshotTest.php` (the two `applyBitrateMultiplier` tests move to U3; the stale comment at `:32`)
- `docs-book/part-2-developer-guide/contexts/transcode.md` (`:103`, `:235`, `:237`, `:280`)
- `docs/solutions/runtime-errors/svt-av1-refuses-a-peak-rate-outside-capped-crf.md`, `docs/solutions/best-practices/ffmpeg-major-upgrades-break-shortest-and-guessed-frame-rates.md`, `docs/solutions/best-practices/pace-held-frame-fixtures-by-generated-frames.md` (stale `SegmentEncoder.php` line citations become method names)

**Approach:** KTD2. Delete first, then let PHPStan and the import check find every dangling reference; the constructor change is mechanical. `applyBitrateMultiplier`'s body moves to U3's helper; until U3 lands, the multiplier has no effect, as today.

**Execution note:** before deleting, capture the stream argv and fingerprint of representative cases (software, NVENC, VAAPI, burn-in, disc) in a throwaway test, and run it again afterwards: they must not change. The throwaway stays out of the commit.

**Patterns to follow:** the removal inventory in KTD2; `cf08da0ce` for what the executor called.

**Test scenarios:**
- `SegmentEncoderStreamArgsTest`, `SegmentEncoderVaapiChainTest`, `SubtitleBurnInTest` and `EncodePresentationIdentityTest` pass unchanged.
- `TranscodeStorageBoundaryTest` still proves generation scoping, now through `resolveTrackInitSegmentPath`.
- `MediaExecutionBoundaryTest` keeps its rows for the methods that remain.
- `RemuxMediaContainerTest` still resolves one `SegmentEncoder` instance for the subscriber and the stream manager.
- The throwaway argv and fingerprint comparison shows no difference.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode`; `php scripts/test.php run functional tests/Integration/RemuxMediaContainerTest.php tests/Integration/Transcode/Infrastructure/Packaging/ProgressiveMediaPublicationTest.php`; `make phpstan PHPSTAN_OPTIONS='--no-progress src/Transcode tests/Unit/Transcode tests/Fixtures/Worker tests/Fixtures/Transcode tests/Integration/Transcode'`; `composer check:imports`; `composer deptrac`; `git grep -nE 'encodeInit|encodeSegment|FMP4SegmentWriter|resolveInitSegmentPath|resolveSegmentPath\b|initSegmentFlags' -- src tests config` finds nothing.

### U3. Apply the hardware bitrate multiplier in the stream command

**Goal:** hardware stream encodes run at the multiplied rates, with one source for the command, both identities and the diagnostics.

**Requirements:** R3.

**Dependencies:** U2 (same files; same worker).

**Files:**
- `src/Transcode/Domain/Service/VideoProcessingRules.php` (`encodedTier`)
- `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` (the rate-control line; constructor validation)
- `src/Transcode/Infrastructure/FFmpeg/HardwareCapabilitiesProber.php` (validation at worker start)
- `src/Transcode/Infrastructure/FFmpeg/HardwareTranscodeDiagnostics.php`
- `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php` (`complete` records the profile that ran)
- `tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderStreamArgsTest.php` (its helper gains a multiplier)
- `tests/Unit/Transcode/Infrastructure/FFmpeg/EncodePresentationIdentityTest.php`
- `tests/Unit/Transcode/Infrastructure/Swoole/TranscodeCommandSnapshotTest.php` (the two multiplier tests become argv-level tests, here or in the stream args test)
- `tests/Unit/Transcode/Infrastructure/FFmpeg/HardwareTranscodeDiagnosticsTest.php`
- a unit test of `TranscodeSessionSubscriber::complete`'s hardware flag, beside the subscriber's existing tests
- `tests/Unit/Transcode/Domain/Service/VideoProcessingRulesTest.php`
- `docs-book/part-1-operator-guide/commands/debug-hw-transcode.md` (`:15-18`), `docs-book/part-1-operator-guide/configuration/hardware-acceleration.md` (`:40`: the qualification clip runs at the table rates, not "the way a stream encode runs")

**Approach:** KTD3. The rate-control line reads `VideoProcessingRules::rateControlFlags($encoder, VideoProcessingRules::encodedTier($this->encoderProfile, $tier, $this->bitrateMultiplier))`.

**Execution note:** test-first. The hardware cases at 1.5 fail before the change with the table rates.

**Patterns to follow:** the 8K case in `SegmentEncoderStreamArgsTest` (`:260-286`); `EncodePresentationIdentityTest`'s helper (`:160-168`).

**Test scenarios:**
- `hevc_nvenc` at 1.5 on 1080p: `-b:v 7500000 -maxrate 11250000 -bufsize 15000000`. Fails today with 5000000, 7500000 and 10000000.
- `hevc_vaapi` at 1.5 scales the same way.
- `libx265` and `libsvtav1` at 1.5 keep the table rates.
- A hardware profile at 1.5 with a text burn-in uses `libx264` at the table rates.
- At 1.0, the 8K NVENC case still reads `56000000/84000000/112000000`.
- Identity: a hardware encoder at 1.5 and at 1.0 gives different fingerprints; software at 1.5 and at 1.0 the same; a hardware burn-in at 1.5 and at 1.0 the same.
- `encodedTier` rounds as `applyBitrateMultiplier` did, and returns the tier itself for software or 1.0.
- The constructor and the prober refuse 0, -1, `NAN` and `INF` with a message naming `HW_BITRATE_MULTIPLIER`.
- Diagnostics: a hardware snapshot at 1.5 prints the scaled rates, the stream command's encoder flags and `-f null -`, and no `-movflags` or `/tmp/init_`. A software snapshot prints the table rates.
- A software burn-in on a hardware worker records a software cost sample at completion.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg tests/Unit/Transcode/Domain tests/Unit/Transcode/Infrastructure/Swoole`; `php scripts/test.php run functional tests/Integration/RemuxMediaContainerTest.php`; `make phpstan PHPSTAN_OPTIONS='--no-progress src/Transcode tests/Unit/Transcode'`; `composer check:imports`. No hardware encoder runs in this check; the argv tests are the evidence.

### U4. Pull the drills' Docker Hub images from `ghcr.io` copies

**Goal:** CI on GitHub stops spending the anonymous Docker Hub limit on drill images.

**Requirements:** R4.

**Dependencies:** none.

**Files:**
- `packages/baander-dev-ci/src/Images/DrillImageMirror.php` (new)
- `packages/baander-dev-ci/tests/Images/DrillImageMirrorTest.php` (new)
- `scripts/ci-image-mirror.php` (new)
- `.github/workflows/ci.yaml` (`build`: `HAS_DOCKERHUB` and the copy step with its own Docker Hub login; every `IMAGE_CONSUMERS` job: the selection; `web-runtime-drills`: the build context)
- `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php` (`writeKind()`'s `mirror` kind; `testFullRunsKeepAGroupOfTheirOwnAndPublishNoImage`; `testCiPullsTheExternalFixtureImagesBeforeTheFixtureLanes`; a new test for the copy; `MERGE_SKIPS` if merges skip the selection as they skip the pull)
- `docs-book/part-2-developer-guide/contributing/continuous-integration.md` (the images and visibility table, the per-forge table, the GitHub bring-up: make the four mirror packages public; under the GitHub settings, the copy's use of the Docker Hub token, for which a "Public Repo Read-only" scope is enough)
- `docs/solutions/developer-experience/docker-hub-rate-limits-pull-pinned-library-images-through-mirror-gcr-io.md` (a line on the `ghcr.io` copies; its "do not commit a mirror reference" stands)

**Approach:** KTD4. `DrillImageMirror` reads the roles through `ToolingConfiguration::forRepository()` and the proxy base from the Dockerfile's single `FROM` line, and runs `docker` through the process package. Mirror names and the environment variables are data in the class. No PHP string literal may match `SourcePolicy`'s default-image rule, so the tests use `registry.baander.app/…` fixture names.

**Execution note:** the copy's digest check is the evidence that `imagetools create` keeps the index digest. Nobody has tried it here: planning made no Docker Hub request.

**Patterns to follow:** `BAANDER_FFMPEG_IMAGE`'s per-forge expression (`ci.yaml:42-46`) and its test (`PublicationWorkflowTest.php:797-813`); the existing "Pull fixture images" step; `scripts/ci-package-store.php` (a thin script over a package class).

**Test scenarios:**
- Mapping: a catalog reference `registry.baander.app/fixtures/cli:1.0@sha256:<a>` gives `ghcr.io/baander-app/mirror-fixtures-cli:1.0@sha256:<a>`; a reference without a tag keeps only the digest.
- `select` prints an override line for each image whose mirror resolves to the catalog digest, and none, with a warning, for one that does not resolve or resolves to another digest (a fake `docker`).
- `copy` creates only missing copies, compares the digest after the copy, and exits 0 with a warning when the copy or the comparison fails.
- `select` prints the proxy build context keyed by the full `FROM` string, digest included.
- Workflow: `build`'s `mirror` step runs only on GitHub, under the trusted-run guard and when `HAS_DOCKERHUB` is true, logs in to Docker Hub in a temporary `DOCKER_CONFIG` and removes it; no other step of `build` names `DOCKERHUB_TOKEN`; fork pull requests skip it; `testFullRunsKeepAGroupOfTheirOwnAndPublishNoImage` still allows publishes only in `build-and-push`; every consumer runs the selection before "Pull fixture images", identically; the proxy build passes the context when it is set.
- Workflow: Forgejo skips both steps.

**Verification:** `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist packages/baander-dev-ci/tests/Images/DrillImageMirrorTest.php`; `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`; `composer analyse:tooling`, `composer check:tooling-architecture`, `composer check:tooling-format`. After landing, the first GitHub master run shows four copies at the catalog digests and the drills pulling `ghcr.io` references; the lead checks it at the next checkpoint without blocking on it.

### U5. Escape stored text in log formatters

**Goal:** stored markup and control characters reach the console and the container log as visible text, and prod console lines stay valid JSON.

**Requirements:** R5.

**Dependencies:** none.

**Files:**
- `src/Shared/Infrastructure/Logging/EscapingLineFormatter.php`, `EscapingJsonFormatter.php`, `ConsoleLineFormatter.php`, `ConsoleJsonFormatter.php` (new)
- `config/packages/monolog.yaml` (each dev and prod handler's `formatter:`; Favorites U4 also edits this file)
- `tests/Unit/Shared/Infrastructure/Logging/EscapingFormattersTest.php` (new)
- `tests/Integration/ConsoleLogEscapingTest.php` (new)
- `docs-book/part-2-developer-guide/development/coding-conventions.md` ("Console Output": log records that reach the console)

**Approach:** KTD5. The prod kernel test follows `tests/Integration/ProductionLogLevelTest.php`: boot `Kernel('prod')` with a temporary cache, make `monolog.handler.console` public, give it a decorated `StreamOutput` on memory, and handle a warning whose context holds the probe path `/music/<href=https://baander.app/x>Disc</>/\u009b31mred \u0085<error>e</error> back\`.

**Execution note:** test-first. The kernel test fails today: the decorated line holds `\e]8;;` and does not decode.

**Patterns to follow:** `AdminCommandSupport::prettyJson` (the C1 rewrite); `TerminalTextTest` (cases of control and markup text); `docs/solutions/runtime-errors/console-json-output-needs-real-logging-handlers.md` (null-handler fixtures prove nothing about the real streams).

**Test scenarios:**
- Prod kernel, decorated and undecorated console output: no `\e]8;;`, no SGR sequence, no raw `C2 85` or `C2 9B`; the literal `<href=` and `<error>` are present; `json_decode` of the line equals the record's message and context.
- Unit, `ConsoleLineFormatter` through a real `ConsoleHandler` and a decorated `StreamOutput`: the tags show as text, ESC and C1 show as `\u001b`, `\u009b` and `\u0085`, and an existing `a\<b` round-trips.
- Unit, `EscapingJsonFormatter`: DEL and C1 become `\u007f` and `\u0085`; other non-ASCII text stays raw; key order and the newline are unchanged; the line decodes to the record.
- Unit, `EscapingLineFormatter`: a path interpolated by the PSR-3 processor, with ESC, OSC and C1 in it, is written with them as `\u00XX` text; tab and the line's newline stay.
- Config: every dev handler names `EscapingLineFormatter` or `ConsoleLineFormatter`, every prod handler `EscapingJsonFormatter` or `ConsoleJsonFormatter`, and the console handler the console variant (parsed from `monolog.yaml`).
- `ProductionLogLevelTest`, the `TerminalLogGuard` tests and `ProductionOAuthKernel`'s handler replacement pass unchanged.
- Preview check: `make preview-up` in the background without a timeout, then whether `app:serve` writes a warning once or twice to the container stream; the result goes to the lead for U9.

**Verification:** `php scripts/test.php run functional tests/Integration/ConsoleLogEscapingTest.php tests/Integration/ProductionLogLevelTest.php`; `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Logging`; `make phpstan PHPSTAN_OPTIONS='--no-progress src/Shared/Infrastructure/Logging tests/Unit/Shared/Infrastructure/Logging tests/Integration/ConsoleLogEscapingTest.php'`; `composer check:imports`; `composer deptrac`.

### U6. Name a reason and echo the request ID in socket errors

**Goal:** a native client can tell every socket error apart by a stable reason and match it to the command it answers.

**Requirements:** R6.

**Dependencies:** none.

**Files:**
- `src/Shared/Interface/Controller/WebSocketController.php`
- `tests/Unit/Shared/Interface/Controller/WebSocketControllerTest.php`
- `tests/Functional/Party/PartyLiveRoomWiringTest.php` (`ANSWER_FOR_AN_UNKNOWN_PARTY`)
- `ui/web/src/features/party/services/party-socket.ts` (`receive()`)
- `ui/web/src/features/party/__tests__/party-socket.test.ts` (`:365-376`)
- `docs-book/part-2-developer-guide/architecture/real-time-patterns.md` (`:52-84`: the message table, the `error` and `session.error` rows, the vocabulary and the echo rule)
- `docs-book/part-1-operator-guide/media/watch-parties.md` (`:240-255`), `docs-book/part-2-developer-guide/contexts/party.md` (`:357`, `:380`), `src/Party/README.md` (`:24`)

**Approach:** KTD6. Each push of an error array becomes a call of the builder, with the decoded payload where there is one.

**Execution note:** test-first. A vocabulary test fails today: frames carry no `reason`.

**Patterns to follow:** `testEveryPartyRefusalHasACaseInTheSocketMappingTests` (`WebSocketControllerTest.php:807`) for a completeness test; `transcode.position_ack`'s optional echo.

**Test scenarios:**
- Each row of KTD6's table: the frame carries the reason, today's `message`, and `requestId` exactly when the command carried a UUID one.
- Completeness: every reason the controller can send appears in the documented vocabulary list the test holds, and every `PartyRefusal` code passes through unchanged.
- The rate-limit error carries `rate_limited` and no `requestId`, and the frame is still refused before decoding.
- Invalid JSON carries `invalid_json` and no `requestId`; a payload with a non-UUID `requestId` gets no echo.
- A non-member's and an unknown party's answers are byte-identical, with `party_not_found` and the echo.
- `session.error` for a stale revision carries `playback_control_stale_revision` and the control's `requestId` (`PlaybackCoordinator` raises it only for `session.control`).
- Web: an error with a reason outside the party codes, such as `invalid_message`, does not replace a stored party refusal; an error with a `PartyRefusal` code still does.

**Verification:** `php scripts/test.php run unit tests/Unit/Shared/Interface/Controller/WebSocketControllerTest.php`; `php scripts/test.php run functional tests/Functional/Party/PartyLiveRoomWiringTest.php tests/Functional/Party/PartyJoinNotFoundTest.php`; `yarn --cwd ui/web vitest run src/features/party`; `yarn --cwd ui/web typecheck`; `yarn --cwd ui/web lint`; `make phpstan PHPSTAN_OPTIONS='--no-progress src/Shared/Interface/Controller tests/Unit/Shared/Interface/Controller'`; `composer check:imports`.

### U7. Record the media worker's slots and count them

**Goal:** the web side's video slot counts read what the media worker holds, and the 503 names the slot wait in each case the derived count missed.

**Requirements:** R7.

**Dependencies:** none.

**Files:**
- `migrations/Version<timestamp>.php` (new; the lead sets the timestamp at landing)
- `src/Transcode/Infrastructure/Doctrine/Entity/MediaSlotHolderEntity.php` (new, read-only mapping)
- `src/Transcode/Infrastructure/Worker/MediaSlotRecordInterface.php`, `DoctrineMediaSlotRecord.php` (new)
- `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php` (the stale mark, the sync at the end of a step, `prepare()`, `drain()`)
- `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php` (`occupiedVideoSlots()`, `holds_slot`, `oldestSlotHolder`, the slot wait)
- `src/Transcode/Application/Port/TranscodeSessionSharePort.php` (the slot-wait method beside `occupiedVideoSlots()`)
- `src/Transcode/Application/Service/TranscodeSessionShare.php` (`everyVideoSlotOccupied()` takes the sessions no worker accepted and answers the slot wait; the `videoSlots()` docblock)
- `src/Transcode/Application/Service/TranscodeStartupWait.php`
- `config/services.yaml` (the record's factory definition; the lead integrates)
- `tests/Unit/Transcode/Infrastructure/Worker/MediaWorkerRunnerTest.php`, `tests/Unit/Transcode/Application/Service/TranscodeStartupWaitTest.php`, `TranscodeSessionShareTest.php`, `tests/Unit/Transcode/FreeTranscodeSessionShare.php`
- the other constructions of `MediaWorkerRunner`: `StopSignalsTest`, `CooperativeLoopHostTest`
- `tests/Integration/MediaSlotRecordTest.php` (new), `tests/Integration/TranscodeSessionSharePersistenceTest.php`
- `docs-book/part-2-developer-guide/architecture/worker-runtime.md` ("Media Work"; "Shared state": the record, written by the media worker, read by the web server), `docs-book/part-2-developer-guide/contexts/transcode.md` (`:296-303`: the record, remux copies in the slot wait, the runner row)

**Approach:** KTD7. PostgreSQL work follows `.agents/skills/postgres-remediation/SKILL.md` and the naming page; anti-joins use `NOT EXISTS`. The lease condition and the allow-lists are named constants.

**Execution note:** test-first. Each miss-class test below fails before the change. Integration tests insert holder rows next to derived rows, so each class is shown without running a worker.

**Patterns to follow:** `TranscodeRuntimeEntity` (a read-only mapping of a table written by SQL); `DoctrineMediaWorkerAuthority` (the lease query and its factory definition); `TranscodeSessionSharePersistenceTest` (`:340-389`, the disc menu count); `MediaWorkerRunnerTest`'s fake child scripts; `docs/solutions/developer-experience/two-references-to-pg-locks-read-two-lock-table-snapshots.md` (one `MATERIALIZED` reference per snapshot).

**Test scenarios:**
- Miss classes, each failing first, one video slot unless stated:
  - a child of another start whose admission was refused holds the slot: `occupiedVideoSlots()` is 1, and a start's slot wait names `awaiting_video_slot`. Today 0 and no stage;
  - a child whose execution was cancelled, completed or failed and has not exited holds the slot: counted;
  - a disc menu child whose session closed holds the slot: counted;
  - five parked disc menu children: one slot withheld;
  - remux, two copy slots, an audio copy holds one and a video execution the other: the slot wait counts both, `occupiedVideoSlots()` counts one.
- Once only: a key with a live row and an accepted runtime row counts once; a lapsed accepted row with a live row counts once; an old child of another session for a re-admitted job counts once, as other work.
- Lease: rows of a launch whose lease expired, or is not active, do not count; rows of a retiring boot with an active lease still count.
- Own sessions: a start whose own refused child holds the only slot gets no stage, as today; a start whose own refused admission was the only work gets no stage.
- Accepted tiers: with two video slots, another member's child on one and the start's accepted 360p tier on the other, the start's 720p tier that misses its deadline names `awaiting_video_slot`, as today.
- A session that a worker accepts as the deadline passes counts as accepted, not as the start's refused work.
- Takeover: a child launched for an admission that was then refused claims the job for the session that took it over; `holds_slot` reads true for that session, and ending it sends the cancel.
- `holds_slot` and `oldestSlotHolder` agree with the count: a session with a live row on a video slot holds one; a disc menu whose child is parked does not.
- Withheld parity: for zero to six slotless children, the query's term equals what the runner withholds under `MediaSlotBounds::PARKED_DISC_MENUS`.
- Runner, with a fake record that can fail: a launch, park, grant or reap marks the record stale and the step ends with one sync of the current set; a failed sync is retried in the next step and does not throw; a constraint violation throws; `drain()` reaps every child even when the sync fails, then tries the empty set; a failed `proc_open` leaves nothing to sync; `prepare()` removes other launches' rows and throws when it cannot.
- `DatabaseNamingConventionTest` passes with the new table, and the schema comparison is clean.
- Existing: `TranscodeSessionSharePersistenceTest` (its derived assertions hold with no holder rows), `TranscodeStartupWaitTest`, `TranscodeSessionShareTest`, `MediaWorkerRunnerTest`, `StopSignalsTest` and `CooperativeLoopHostTest` pass.

**Verification:** `php scripts/test.php run functional tests/Integration/MediaSlotRecordTest.php tests/Integration/TranscodeSessionSharePersistenceTest.php tests/Integration/DatabaseNamingConventionTest.php`; `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/Worker tests/Unit/Transcode/Application/Service`; `make phpstan PHPSTAN_OPTIONS='--no-progress src/Transcode tests/Unit/Transcode tests/Integration/MediaSlotRecordTest.php'`; `composer check:imports`; `composer deptrac`. A preview attempt to reproduce the 503 without the stage, with one video slot and two quick starts, before and after the change; the commit message records the result, whether it reproduced or not. The media worker drill runs the code baked into the worker image, so it needs images built from the unit's tree (Verification Contract); the lead decides whether to run it before landing.

### U8. Keep the narrow overlay from taking focus

**Goal:** an automatic open leaves focus and an open notification pane where they are; a user open still moves focus in.

**Requirements:** R8.

**Dependencies:** none.

**Files:**
- `ui/web/src/features/layout/stores/context-panel-store.ts`
- `ui/web/src/features/layout/components/ContextPanel.tsx`
- `ui/web/src/features/layout/hooks/use-context-panel-selection.ts`
- `ui/web/src/features/catalog/pages/ArtistDetailPage.tsx` (`:134-138`)
- `ui/web/src/features/layout/components/__tests__/ContextPanel.narrow-focus.test.tsx` (new)
- `ui/web/tests/features/layout/stores/context-panel-store.test.ts`
- `ui/web/src/features/layout/hooks/__tests__/use-context-panel-selection.test.tsx`
- `ui/web/tests/e2e/playback-destinations/narrow-playing-panel.spec.ts` (new)
- `ui/web/tests/e2e/playback-destinations/sidebar-notifications.spec.ts` (its docblock describes the defect)

**Approach:** KTD8. The Vitest file reuses the setup of `sidebar-notifications.test.tsx` and `PartyView.test.tsx` (`setWindowWidth(390)`), with `<ContextPanel/>` and a host that calls `useContextPanelSelection()` in a `MemoryRouter`.

**Execution note:** test-first. The automatic-open case fails today: focus moves to the close button and the pane closes.

**Patterns to follow:** `settings/sign-in-conflict.spec.ts` (a first browser holds the listening session, a second signs in); `party/party-fixtures.ts` `SocketGate` (holding socket frames).

**Test scenarios:**
- At 390 px, with the pane opened by keyboard and "Mark all read" focused, a playing track that arrives with `layoutPreferencesRead` false opens the panel; focus stays on "Mark all read" and the pane stays open.
- The same with `layoutPreferencesRead` true and a second track.
- The artist page's mount opens the panel without moving focus.
- A user open (a button that calls `setActiveTab('queue')` or `setSelectedItem`) moves focus to the close button; Escape returns it to the button.
- `q` on a panel that opened by itself moves focus in.
- Closing a panel that opened by itself leaves focus where it is.
- At 1280 px nothing takes focus.
- Store: `{ focus: false }` opens without raising `focusRequest`; every other open raises it, also a `setSelectedItem` of the item already shown and a `setActiveTab` of the tab already active; `focusRequest` is not persisted.
- Closing a panel the user opened returns focus to where it was; a close and reopen without a request leaves focus alone.
- Playwright at 390 x 700: a first browser holds a session; the second signs in with the session's frames held, opens the bell pane, releases the frames, and sees the panel open with the pane still visible and focus inside the pane. `styling/controls.spec.ts` and `styling/browsing-playback.spec.ts` keep passing.

**Verification:** `yarn --cwd ui/web vitest run src/features/layout tests/features/layout`; `yarn --cwd ui/web test`; `yarn --cwd ui/web typecheck`; `yarn --cwd ui/web lint`; `make preview-up` in the background without a timeout, then `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless tests/e2e/playback-destinations/narrow-playing-panel.spec.ts tests/e2e/playback-destinations/sidebar-notifications.spec.ts tests/e2e/styling/controls.spec.ts tests/e2e/styling/browsing-playback.spec.ts tests/e2e/settings/sign-in-conflict.spec.ts`.

### U9. Roadmap and concepts record

**Goal:** ROADMAP.md lists only what stays open after the batch, and CONCEPTS.md names the slot holder.

**Requirements:** R9.

**Dependencies:** U1 to U8.

**Files:**
- `ROADMAP.md`
- `CONCEPTS.md`

**Approach:**
1. Next: remove batch eight, or narrow it to what a stop condition left open.
2. Catalog: remove "ImageConverter".
3. Media capacity and hardware: remove the per-segment entry; add the manifest bandwidth and the HEVC level check to the H.266 per-codec factor's entry.
4. Tests and CI: remove "Docker Hub pulls", or narrow it to an image whose copy kept another digest.
5. Workers, logs and runtime: remove "Console log escaping"; add U5's preview finding on double logging if it showed one.
6. Watch parties: remove "Party socket errors".
7. Playback waiting feedback: remove "Slot stage"; add the `oldestSlotHolder` choice and the stale pending launches (Deferred to Follow-Up Work).
8. Web app and website: remove "Playing-track overlay"; add the URL-parameter effect, the party sheet's automatic open and the residual focus risk.
9. Owner decisions: add Open Questions 1 and 2.
10. CONCEPTS.md: a "Media slot holder" entry (the media worker's record of a child and the slot it holds, read under the worker's deployment lease); "Media job slot" says the worker records its slots; "Preparation stage" says the 503's count includes slots that media worker children hold, and that the start's own refused admissions do not count.

**Test expectation:** none -- documentation; the prose-fix audit runs on the edit.

**Verification:** the prose-fix audit traces every removed claim to a landed unit or a stated narrowing.

---

## Verification Contract

Unit and functional runs take the worktree's checkout into the container, so `BAANDER_TEST_IMAGE=baander-ci-b7:local` serves them. No unit changes the `Dockerfile`, a lock file or a system package, so the CI image needs no rebuild. A drill that runs the application or worker image runs the code baked into it. For U7's media worker drill, build images from the unit's tree first:

```bash
php scripts/build-application.php --target ci --revision "$(git rev-parse HEAD)" --tag baander-ci-b8:local
php scripts/build-application.php --target worker --revision "$(git rev-parse HEAD)" --tag baander-ci-b8:local-worker
BAANDER_TEST_IMAGE=baander-ci-b8:local php scripts/test.php run worker-media-control
```

Whether `worker-media-control` reads the image's checkout or the worktree was not checked; the worker confirms it in the testing guide before relying on a run. A loop of one case uses a temporary `#[Repeat]` attribute; `scripts/test.php` has no repeat option.

| Units | Commands and evidence |
|---|---|
| U1 | `make phpstan PHPSTAN_OPTIONS='--no-progress src/Media'`; `composer check:imports`; `composer deptrac`; `php scripts/test.php run unit tests/Unit/Media` |
| U2 | `php scripts/test.php run unit tests/Unit/Transcode`; `php scripts/test.php run functional tests/Integration/RemuxMediaContainerTest.php tests/Integration/Transcode/Infrastructure/Packaging/ProgressiveMediaPublicationTest.php`; the PHPStan paths of U2, the transcode fixtures included; the throwaway argv and fingerprint comparison, before and after; the `git grep` of removed names |
| U3 | `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg tests/Unit/Transcode/Domain tests/Unit/Transcode/Infrastructure/Swoole` (the hardware cases failing before the change) |
| U4 | `vendor/bin/phpunit --configuration phpunit-tooling.xml.dist packages/baander-dev-ci/tests/Images/DrillImageMirrorTest.php`; `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`; after landing, the first GitHub master run's copy log and drill pulls |
| U5 | `php scripts/test.php run functional tests/Integration/ConsoleLogEscapingTest.php tests/Integration/ProductionLogLevelTest.php` (failing before the change); `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Logging`; the preview's double-logging check |
| U6 | `php scripts/test.php run unit tests/Unit/Shared/Interface/Controller/WebSocketControllerTest.php`; `php scripts/test.php run functional tests/Functional/Party/PartyLiveRoomWiringTest.php`; `yarn --cwd ui/web vitest run src/features/party` |
| U7 | `php scripts/test.php run functional tests/Integration/MediaSlotRecordTest.php tests/Integration/TranscodeSessionSharePersistenceTest.php tests/Integration/DatabaseNamingConventionTest.php` (the miss-class cases failing before the change); `php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/Worker tests/Unit/Transcode/Application/Service`; the preview reproduction attempt; optionally the media worker drill above |
| U8 | `yarn --cwd ui/web vitest run src/features/layout tests/features/layout` (the automatic-open case failing before the change); `yarn --cwd ui/web test`; the Playwright specs against the preview |
| PHP under `src/` and `tests/` | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'`; `composer check:imports`; `composer deptrac` |
| PHP under `packages/` and `scripts/` | `composer analyse:tooling`; `composer check:tooling-architecture`; `composer check:tooling-format` (`.php-cs-fixer.tooling.php`) |
| Web | `yarn --cwd ui/web typecheck`; `yarn --cwd ui/web lint` |
| U9 | the prose-fix audit against a saved copy of ROADMAP.md |

## Definition of Done

- U1 to U9 have landed on `master` and are pushed to both remotes. Each passed its verification above on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit message names the checks and their results.
- A unit that ended at a stop condition says so in its commit message, and U9 narrows its roadmap entry to the evidence.
- The first GitHub master run after U4 has been read, and the next checkpoint's report records the copy step's digests and the drills' pulls. Until an organization owner has made the four `mirror-*` packages public, the report names that as the owner's step.
- The offline downloads session has the commit range of U2, U3 and U7 and the stale line references (Interfaces for the offline downloads plan).
- Code, tests, comments and docblocks cite no plan ids; they state behaviour in plain words.
- No experiment remains in the diff: the throwaway argv comparison and any temporary `#[Repeat]` are gone.
- `ce-simplify-code` ran per group and `ce-code-review` over the batch; their justified findings are applied.
- `ce-compound` ran for each verified learning that qualifies: the slot record's counting and write-failure rules, and the console handler's interpretation of markup in prod JSON lines.

## Open Questions

None blocks a unit.

1. The per-segment path's neighbours: `FFmpegAdapter::analyzeAudioLoudness`, `encodeAudioInitSegment`, `encodeAudioSegment` and `extractSubtitleTrack`, the storage port's audio and track resolvers, and two-pass measured loudness with its `transcode_jobs` column. Options: (a) keep them and record the question in ROADMAP.md's Owner decisions; (b) remove them in a follow-up batch; (c) remove them in U2. Recommended: (a). Each is a capability; AGENTS.md asks before removing one, and the owner's decision named the per-segment path only.
2. Mirroring the build-time Docker Hub images and Forgejo's pulls. Options: (a) leave them and record them in ROADMAP.md; (b) extend U4 to them. Recommended: (a). None failed, and the build images are pinned `FROM` lines that a mirror would have to replace through build contexts in every image build.
3. Deferred to implementation: the names of the formatter classes, the store's slot-wait method and the runner's record interface; where the test of `TranscodeSessionSubscriber::complete` lives.

## Sources

- Encoder: `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` (constructor, `forSubtitleBurnIn`, `encodeInit` `:62-69`, `buildAudioFilters` `:120-132`, `buildStreamArgs` `:181-480` with the rate-control line at `:412`, `encodeSegment` `:482-510`, `applyBitrateMultiplier` `:512-532`), `FFmpegAdapter.php`, `src/Transcode/Infrastructure/HLS/FMP4SegmentWriter.php`, `src/Transcode/Infrastructure/Storage/SegmentFileResolver.php`, `TranscodeFileStorage.php`, `EncodePresentationAdapter.php`, `EncodePresentationIdentity.php`, `HardwareTranscodeDiagnostics.php`, `HardwareCapabilitiesProber.php`, `WorkerEncoderCapabilitiesSnapshotStore.php`, `DeploymentRuntimeEnvironment.php`, `.env.example:91`, `config/services.yaml:1446-1463`, `:1512-1516`; commit `cf08da0ce`.
- Images: `src/Media/Infrastructure/Converter/ImageConverter.php`, `ImageConversionAdapter.php`, `packages/baander-image-processing/src/GdImageConverter.php`, `config/services.yaml:939-940`.
- CI: run 49088829026, artifact `worker-runtime-drills-49088829026-1` (`cli-pull.log` in both failing drills); `packages/baander-dev-qualification/src/Fixtures/Worker/OperatorProvisioning.php:361-367`; `packages/baander-configuration/src/ToolingConfiguration.php:302-306`; `packages/baander-configuration/resources/tooling-defaults.json`; `.github/workflows/ci.yaml` (`:39-46`, `:133-137`, "Pull fixture images", `:2661`); `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php` (`:38-54`, `:797-813`, `:840-856`, `:1645-1670`, `:2070-2192`); `docs-book/part-2-developer-guide/contributing/continuous-integration.md:613-647`.
- Logs: `config/packages/monolog.yaml`, `vendor/symfony/monolog-bridge/Handler/ConsoleHandler.php:172-176`, `src/Shared/Interface/Console/TerminalText.php`, `AdminCommandSupport.php:87-93`, `deptrac.yaml:1513-1527`, `tests/Integration/ProductionLogLevelTest.php`; research probes outside the repository, run with host PHP 8.5.13 against monolog 3.13.0, monolog-bridge 8.1.10 and console 8.1.14.
- Sockets: `src/Shared/Interface/Controller/WebSocketController.php`, `PartyRefusal`, `PlaybackCoordinator.php:86`, `:154`, `:161`, `ui/web/src/features/party/services/party-socket.ts:391-395`, `PartyEntryPrompts.tsx:196-198`.
- Slots: `src/Transcode/Infrastructure/Worker/MediaWorkerRunner.php` (`launch`, `readSlotChannels`, `grantWaitingSlots`, `withheldVideoSlots`, `reap`, `drain`), `DoctrineMediaWorkerAuthority.php`, `MediaWorkerEnvironment.php`, `bin/worker-media-job.php`, `bin/worker-control-loops.php:46`, `CooperativeLoopHost.php`, `LeaseAuthority.php`, `src/Transcode/Infrastructure/Doctrine/TranscodeSessionShareStore.php`, `TranscodeRuntimeState.php` (`pending`, `claim`), `src/Transcode/Application/Service/TranscodeSessionShare.php`, `TranscodeStartupWait.php`, `TranscodeStreamingService::preparationStage`, `src/Shared/Application/DTO/MediaSlotBounds.php`; CONCEPTS.md "Media job slot" and "Preparation stage".
- Overlay: `ui/web/src/features/layout/components/ContextPanel.tsx`, `stores/context-panel-store.ts`, `hooks/use-context-panel-selection.ts`, `SidebarPinnedFooter.tsx`, `NotificationPopout.tsx`, `@radix-ui/react-popover` 1.3.3 (`PopoverContentNonModal`); commits `f64ec31a6`, `c17916e0f`, `d4a78bf9b`.
- Plans: `docs/plans/2026-12-16-2020-feat-offline-downloads-plan.md` (stop conditions, KTD3, KTD6, KTD8, U2, U7, U8); `docs/plans/2026-12-16-2119-feat-retire-favorites-for-love-plan.md` (U1, U4 and the context menus).
