---
title: Audio Decoding Defaults - Plan
type: feat
date: 2026-12-17
topic: audio-decoding-defaults
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Audio Decoding Defaults - Plan

## Goal Capsule

- **Objective:** an AAC source reaches the right speakers, on time and whole, whichever AAC implementation the operator selected. A rendition of a source whose audio codec Bånder cannot identify is refused with a reason the operator can read, and a later request tries it again.
- **Product authority:** the owner's three decisions of 2026-12-17 in `docs/verification/audio-decoding-defaults.md` (Key Decisions), and the `ROADMAP.md` item "Decoding defaults" under Audio Core and codecs, which lists those defaults and four defects found beside them.
- **Means:**
  - Bånder Audio Core reports each output channel's speaker, and `libbac` builds its layout from them (KTD1 to KTD3).
  - `libbac` trims and drains the surround decoder's delay (KTD4) and gains a LATM decoder (KTD5).
  - The image's `libfdk_aac` decoder stops folding 7 and 8 channels to 5.1 (KTD12).
  - One rule picks the forced decoder on every decoding path (KTD7).
  - The rendition worker probes twice and then refuses, and a refusal stays retryable (KTD8, KTD9).
  - One FFmpeg image build carries every image change, and one commit pins it (KTD11).
- **Authority:** AGENTS.md and the rules it names come first, then this plan's Product Contract, then its Key Technical Decisions. A unit overrides none of them.
- **Open blockers:** none. The lead decided the five Open Questions on 2026-12-17 under the autonomy instruction, each by its recommended option; the owner may still review them.
- **Stop conditions:**
  - A change would remove or narrow a capability, or change a documented API answer: record it under Open Questions and skip the change.
  - A change would touch a file under `docker/prod/`: stop. The user must name the file and the change.
  - After U2, a reference stream in `packages/baander-audio-core/tests/data` differs by one byte: stop and find the cause. U2 renames labels and adds a query, so no encoder output may move.
  - The GitHub FFmpeg run for the build push fails: no pin. Fix forward in a new build push.
  - `ui/rn` and Essentia stay untouched. Every fixture is synthetic and written by the scripts in `tests/Fixtures/Audio/DecodingDefaults/`. Media libraries are never read.
- **Execution profile:** no pull requests. Each unit lands on `master` as its own verified commit, whose message carries the unit's checks and their results, and is pushed to `origin` and `baander-github` (AGENTS.md, Workflow). The image units U1 to U6 reach `baander-github` in one push, so that one `ffmpeg.yaml` run builds them (KTD11).
- **Who finishes:**
  - `ce-work` implements and verifies.
  - `ce-simplify-code` runs after U6 and after U13.
  - `ce-code-review` runs over the whole feature before it is declared complete, and its justified findings are applied.
  - The lead owns U9 (the build push and the pin), the migration in U10, and the shared hot spots: `migrations/`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `ui/electron/yarn.lock`, `CONCEPTS.md`, `ROADMAP.md` and the three pin files.

---

## Product Contract

### Summary

The decoder reports where each channel belongs, so 7- and 8-channel sources reach the same speakers whichever of FFmpeg's decoders runs. `libbac` removes the 31.7 ms the MPEG Surround decoder adds at the start of a programme and gives back the 31.7 ms it holds at the end. A rendition whose source codec two probes cannot name is refused with Bånder's message instead of being decoded by a decoder the operator did not choose, and the next request tries it again. Downloads decode through the selected implementation like every other path, and LATM sources do under `bac` and `ffmpeg`; under `fdk_aac`, FFmpeg's own LATM decoder reads them. The stereo downmix keeps the speaker pairs it used to drop, and the `fdk_aac` setting decodes every coded channel.

### Problem Frame

The decision note measured three defaults left open by the code review of 2026-11-07, and found today's behaviour wrong in each:

- After a failed probe, a rendition decodes through FFmpeg's default decoder. The cache keeps that result under a key that ignores the decoder, so an MPEG Surround source stays 2 channels instead of 5.1 for good.
- `libbac` keeps FFmpeg's channel-count guess for 7 and 8 channels. 6.1 and 7.0 streams reach the wrong speakers. A 7.0 back-left channel drops out of stereo. The front-centre and top-front pairs land on the side speakers.
- `libbac` neither trims nor drains the surround decoder's 1,521 samples. A 5.1 programme plays 31.7 ms late and loses its last 31.7 ms.

The same measurements found four defects beside them:

- Downloads never force the selected decoder.
- `aac_latm` sources never get the selected implementation. Forcing `libbac` on one gives silence with exit 0.
- The 8-channel stereo `pan` drops every pair it does not name.
- The image's `libfdk_aac` folds 8 channels to 5.1 and fails on four PCE streams.

The fdk-aac research for this plan found a fifth (U8): FFmpeg 8.1's `aac` encoder writes Bånder's 5.1 output as a PCE stream in an element order fdk-aac rejects.

### Key Decisions

- **A source whose codec ffprobe cannot name is probed once more, then refused with Bånder's message.** Governs R1. (session-settled: user-approved — the note's option D, chosen over:
  - A, letting FFmpeg choose as today;
  - B, forcing the selected decoder;
  - C, refusing without a second probe;
  - E, letting FFmpeg choose and recording the decoder.

  A rendition cached under a key that ignores the decoder must not come from a decoder the setting did not select, and a second probe absorbs transient errors.)
- **The decoder reports each output channel's speaker.** `libbac` builds the exact layout and always overrides FFmpeg's guess, configuration 7 is named `7.1`, and the 8-channel downmix is keyed on the layout. Governs R4 to R7. (session-settled: user-approved — the note's option D, chosen over:
  - A, keeping the guess;
  - B, a layout by channel count;
  - C, a layout from the channel mode.

  Only the speakers can name 7.0 and tell configuration 7 from the front-centre PCE, and configuration 7 named `7.1` matches FFmpeg's decoder and encoder.)
- **`libbac` trims the surround delay at a decoder start and after every flush, never mid-stream, and drains it at the end.** Governs R8, R9. (session-settled: user-approved — the note's option E, chosen over:
  - A, neither;
  - B, drain only;
  - C, trim only;
  - D, trim at the start only, as FFmpeg's fdk-aac wrapper does.

  With E, a seek inside one decoder gives the same output a new process gives.)
- **A refused rendition stays retryable instead of failing under the implementation.** Governs R2. The decision note warns that the rendition cache key ignores the implementation, so a refusal recorded under one would be retried only after a setting change. The next request retries it (Q1, decided by the lead).
- **This plan fixes the measured defects that lie in Bånder's code or build.** Governs R10 to R14. AGENTS.md puts a verified defect beside the touched code into the plan's units.

### Requirements

**Unnamed codec**

- R1. The rendition worker probes once more when its ffprobe exits with an error or names no codec for the source's first audio stream. If the second probe names none either, the rendition is refused before any decode with Bånder's message. The message says that the source's audio codec could not be identified and how each probe ended.
- R2. A refused rendition records no AAC implementation and stays retryable: a later request starts a new attempt, whatever the setting. The request that was waiting when the refusal landed gets the refusal message, unless the two probes outlasted its start wait (KTD9).

**Channel layouts**

- R4. Bånder Audio Core's decoder reports the speaker of each output channel, or unknown for a channel it cannot place.
- R5. `libbac` labels every frame with the layout its decoder's speakers define, whatever layout the container or FFmpeg's guess put on the codec context. It never names a layout its decoder did not report.
- R6. A configuration 7 stream is reported as FFmpeg's `7.1`: its second front pair is the side pair. No channel moves.
- R7. Stereo output from an 8-channel source uses Bånder's ITU `pan` only when the source's layout is `7.1`. FFmpeg downmixes every other 8-channel source from the decoded frames' labels, so the front-centre and top-front pairs reach stereo output.

**Surround delay**

- R8. `libbac` drops the delay its decoder reports from the start of the output of a new decoder, and of a decoder flushed by a seek, and never later in the stream. The kept audio carries the timestamps it would have without that delay.
- R9. `libbac` gives back the held delay at the end of the stream, so the output has as many samples as the stream encodes.

**Defects beside them**

- R10. An offline download decodes an AAC source through the selected implementation, and keeps the channel count its probe planned.
- R11. An `aac_latm` source decodes through the selected implementation where the image has a LATM decoder for it. Bånder never forces a decoder registered for plain AAC on an `aac_latm` stream.
- R12. Renditions, DASH encodes, copy conversions and downloads choose the forced decoder for a source codec by one rule.
- R13. `libfdk_aac` decodes 7- and 8-channel streams with every coded channel instead of folding them to 5.1.
- R14. Bånder's 5.1 output is written as AAC channel configuration 6 under every implementation, never as a PCE.

**Delivery**

- R15. The GitHub FFmpeg workflow builds the image that carries the changed wrappers, and the application pins it by digest. The note's measurement script, run against the pinned image, shows the decided behaviour.

### Acceptance Examples

- AE1. Covers R1, R2. Given a WAVE file whose format tag ffprobe cannot name, when a rendition of it is requested, then two probes run, no FFmpeg decode runs, and the request fails with Bånder's message. A second request runs two probes again.
- AE2. Covers R5, R6. Given the note's six Bånder-written 7- and 8-channel files, when `libbac` decodes them, then every source channel lands in the channel its label names, and configuration 7's second pair is labelled SL SR.
- AE3. Covers R7. Given a `7.1(wide)` or `5.1.2(back)` source and a stereo profile, when the DASH encode runs, then the FLC FRC or TFL TFR pair is audible in both stereo channels.
- AE4. Covers R8, R9. Given `mps-525.aac`, when FFmpeg decodes it with `libbac`, then the first burst lands where Bånder Audio Core's own trimmed decode puts it, and the second burst is present. The sample count equals that decode's, and the first frame's timestamp is the stream's start.
- AE5. Covers R11. Given `mps-525-latm.wav` (the LOAS stream in a WAVE file with format tag 0x1602, the form in which a library holds LATM) and the `bac` setting, when a rendition decodes it, then the output is 5.1 and not silent.
- AE6. Covers R13. Given FFmpeg's configuration-7 `7.1` stream and Bånder's rear-surround stream, when `libfdk_aac` decodes them, then each decodes as `7.1` without a decode error, with every tone in the channel its label names.

### Scope Boundaries

- The delay case the note leaves open stays open: `libbac` does not trim a stream whose surround payload first appears after its start (R8), and it does not drain one either, because the drain gives back only what the trim took (KTD4). Such a stream loses its held tail, as it does today. DASH segments and downloads start a fresh decoder at an input seek; when the first frame after the seek lacks the surround configuration, that decode is this open case. U4 measures how often it is.
- Under `fdk_aac`, fdk-aac 2.0.3 appears not to decode MPEG Surround on AAC-LC and HE-AAC: its surround decoder advertises the low-delay and USAC capabilities but not `CAPF_MPS_STD` (`libSACdec/src/sac_dec_lib.cpp:1832`), and `libAACdec/src/aacdecoder_lib.cpp:528` turns surround off for other object types without it (read at the v2.0.3 tag, not measured). Such a source decodes as its stereo core. U6 measures it, and the operator guide states the result.
- Containers that carry a speaker layout, such as a QuickTime `chan` atom, are not tested. `libbac` overrides them like any other guess (R5).
- Three of the four PCE streams `libfdk_aac` refused were written by FFmpeg 8.1's `aac` encoder in an element order ISO/IEC 13818-7 forbids. They are malformed input, not an fdk-aac defect, and they stay refused (KTD12).
- Under `ffmpeg`, an AAC rendition of a source whose layout lies outside FFmpeg 8.1's non-PCE list (`aacenctab.h:46-55`) and has other than six channels still gets a PCE in the same malformed order. Measured on the host's 8.1.3 (review of 2026-12-17): a `6.1` FLAC source through `aac` wrote configuration 0, which `libfdk_aac` refused with error 5. U8 changes only six-channel encodes; the target layout for the other counts is an owner decision the review raised and did not settle.
- Considered and not built:
  - Refusing an unnamed codec on the DASH stream and download paths, where FFmpeg picks the decoder today. Neither keeps its output under a key that ignores the decoder, which is the reason behind the owner's decision, and the note scoped that decision to renditions.
  - Moving `channelLayoutFilter(8)` off `7.1(wide)`. No profile asks for 8 channels, so nothing would exercise it.
  - A cool-down between retries of a refused rendition. Admission joins every request for a key to one attempt, so a burst of requests cannot run probes in parallel. Repeated refusals of one rendition in the logs would change the call.
  - A capability-gate kind that checks decoder behaviour. U9's media test runs against the pinned image and fails on a binary without the new behaviour. A pin that passed the gate with a wrong decoder would change the call.
  - Exposing the speakers in the Node binding (`packages/baander-audio-core/node`) or the `bac` command. Nothing in the desktop app reads them today.
  - Honouring `-strict 1` in `libbac`, which makes FFmpeg's decoder name configuration 7 `7.1(wide)`. Nothing in Bånder passes it.
  - Keeping fdk-aac frames that carry a concealed-decode error (`0x4xxx`), which FFmpeg's wrapper drops. Lifting the channel cap removes the case the note measured.

#### Deferred to Follow-Up Work

- The note did not measure the HE-AAC with MPEG Surround delay (960 samples) or the AAC-ELD v2 delay (256) through FFmpeg. U4's tests cover AAC-LC with MPEG Surround, and the core's own tests cover the other delays.
- An MPEG Surround source that ffprobe calls stereo is offered stereo profiles only. A 5.1 rendition or download of such a source is a product choice for later.

### Dependencies / Assumptions

- The research worker found that the pinned image (`sha256:29a74416…`) was built from master's current core and wrapper: `git diff be11cc27e HEAD` over `packages/baander-audio-core`, `docker/ffmpeg/bac`, `docker/ffmpeg/Dockerfile` and `docker/ffmpeg/smoke.sh` printed nothing (2026-12-17). No other core change waits for a pin.
- FFmpeg stays at 8.1. The rebuild changes the core, the `libbac` wrapper and FFmpeg's `libfdk_aac` decoder.

### Sources / Research

- `docs/verification/audio-decoding-defaults.md` (f8ce5255b): the measurements, options and decisions. Its scripts are `tests/Fixtures/Audio/DecodingDefaults/{generate.sh,measure.sh,signals.php,bac-tool.cpp}`.
- `ROADMAP.md`, "Decoding defaults" under Audio Core and codecs.
- Pin flow:
  - the pin commits 6651f3146, a9f65cbab, 6e3bc9a98 and 2b2574816;
  - `docs-book/part-2-developer-guide/contributing/continuous-integration.md`, the FFmpeg image section;
  - `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`;
  - `docs/solutions/best-practices/ffmpeg-configure-rejects-a-static-library-whose-pc-file-names-archives-by-path.md`;
  - `docs/solutions/developer-experience/docker-hub-rate-limits-pull-pinned-library-images-through-mirror-gcr-io.md`;
  - `docs/solutions/best-practices/codec-output-that-must-be-identical-everywhere-needs-exact-arithmetic-and-ordered-sums.md`.
- fdk-aac and LATM research (2026-12-17), run on the note's development worker image `9cc5216958e6`:
  - fdk-aac 2.0.3's `libPCMutils/src/pcmdmx_lib.cpp:1659` (six output channels by default) and `aacdecoder_lib.cpp:1831-1835` (an unsupported downmix becomes `0x4004`);
  - FFmpeg n8.1's `libavcodec/libfdk-aacdec.c` (no maximum above 2, an inverted downmix-order check), `libavcodec/aacenctab.h:46-55` (the layouts written without a PCE) and `fftools/ffmpeg_demux.c:1156` (a forced decoder rewrites the stream's codec id before probing);
  - the upstream FFmpeg commits `3a042a5ab8`, `7755d264bd`, `af4caa17a7`, `5f14108864`, `66a8d8cff4`, `3654a14795` (the `libfdk_aac` channel cap) and `c92c6cbf19`, `2bad226f89` (the encoder's PCE table).
- FFmpeg n8.1 and n9.0 `libavcodec/aac/aacdec.c:610-618`: both name configuration 7 `7.1` unless `-strict 1` (read at both tags, 2026-12-17).

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The core reports speakers through one new public call.** Governs R4.
  - `include/aac.h` gains the speaker enumeration, moved out of `include/channel_map.h` as a C typedef with its values unchanged. Its order is FFmpeg's and WAVE's: FL FR FC LFE BL BR FLC FRC BC SL SR TFL TFR.
  - A new call fills a caller's array with the speaker of each current output channel and returns the count, with -1 for an unknown speaker.
  - The speakers follow what the decoder emits:
    - the stream layout's `slot_speaker`;
    - FL FR for parametric stereo output;
    - the 5.1 or stereo configuration's speakers while the surround decoder builds the output;
    - FC, or FL FR, for a requested mono or stereo downmix;
    - for a larger requested count, the stream's speakers, then unknown for the zero-filled channels.

    Before the first decoded frame it reports no channels.
  - Rejected: a 64-bit FFmpeg-style mask. It cannot express an unknown speaker, and it would tie the core to FFmpeg's bit numbering (the enumeration's TFL is 11, FFmpeg's `AV_CHAN_TOP_FRONT_LEFT` is 12).
- KTD2. **`libbac` sets the layout from the speakers on every decoded frame and never keeps the context's.** Governs R5.
  - The early return in `bac_set_layout` goes, and the count table with it.
  - When every speaker is known, the wrapper writes a native-order layout through an explicit speaker-to-`AVChannel` table. The core assigns slots in speaker order, which is FFmpeg's native order, so a placed layout is always native.
  - When any speaker is unknown, the wrapper writes an unspecified order with the channel count. This happens when the core cannot place a stream's elements, which is all or nothing. FFmpeg's own decoder reports the PCE streams it cannot name the same way, and the FFmpeg CLI then guesses downstream. libswresample gives an unspecified input the default layout for its count (`libswresample/swresample.c:213-221` at n8.1), so a stereo profile still downmixes it.
  - Rejected: a custom order with `AV_CHAN_UNKNOWN`. libswresample's `sane_layout` refuses a custom order with any channel id of 64 or more (`libswresample/rematrix.c:108-117` at n8.1), so a stereo profile could not downmix it.
- KTD3. **Configuration 7 becomes `7.1` in the core's layout table, not in the wrapper.** Governs R6.
  - `aac_layout_from_config(…, 7)` already special-cases configuration 7 "as FFmpeg decodes it". Its second front pair changes from FLC FRC to SL SR, in the same slots 6 and 7.
  - The wrapper could not do it: configuration 7 and a PCE that codes a second front pair (FL FR FC LFE BL BR FLC FRC) report the same speakers today.
  - FFmpeg's decoder names configuration 7 `7.1` in n8.1 and n9.0. Since n9.0, FFmpeg's encoder writes `7.1` as configuration 12 (`2bad226f89`).
  - Two consequences follow, and this plan accepts both:
    - The core's own stereo and mono downmix, `aac_layout_mix`, weights by speaker. It now mixes that pair as surrounds at −3 dB instead of front-centre channels at full level, as FFmpeg's downmix of `7.1` does.
    - The encoder's `AAC_MODE_7_1_FRONT_CENTER` writes configuration 7 with its Lc Rc input as the second pair; `setup_layout` maps by slot, so its bytes do not change. That pair now decodes labelled SL SR. The encoder mode stays as it is (Q2, decided by the lead).
  - `aac_decoder_channel_mode` keeps returning the configuration's mode, and its documentation says which speakers configuration 7 reports.
- KTD4. **Trim and drain live in `bac_decode_frame` and `bac_decode_flush`, and the wrapper re-blocks its output to its packets.** Governs R8, R9.
  - **Arming:** `bac_decode_init` and `bac_decode_flush` arm a trim. The first frame that decodes samples after arming reads `aac_decoder_delay` and disarms. The wrapper reads the delay and never hard-codes it: it is 0 until the surround decoder has built a frame, 1,521 for AAC-LC with MPEG Surround, and other figures for other profiles. A delay that rises later is not trimmed (R8).
  - **Re-blocking:**
    - The wrapper queues the decoded samples, and beside them the props of each packet (copied with `av_packet_copy_props`) and the number of samples it decoded. It drops the delay from the front of the sample queue.
    - It emits one frame per queued packet, in order, once the sample queue holds that packet's count. The frame takes the packet's props through `ff_decode_frame_props_from_pkt`: timestamp, duration, skip-samples side data and the discard flag. It also sets `pkt_dts` from the same packet.
    - The codec declares `FF_CODEC_CAP_SETS_FRAME_PROPS` and `FF_CODEC_CAP_SETS_PKT_DTS`, so decode.c takes no props from the packet just sent (`libavcodec/decode.c:233` and `:1589` at n8.1; `libdav1d.c` sets the same capability).
    - With a 1,521-sample delay and 1,024-sample frames, the frame for a packet leaves after the second packet behind it has decoded. With delay 0, every packet's frame leaves at once, with today's samples and props.
    - The decode callback returns at most one frame per call. Frames that become ready together, as when the frame size doubles with SBR, leave on the following calls and at the drain.
    - Each queued packet also records the format its samples were decoded in: channel count, speakers and output rate. A frame carries the format of the samples it holds, set on the codec context before `ff_get_buffer`, not the format of the packet decoded last. No frame mixes two formats.
    - When a packet decodes in another format while samples are queued, the queued frames leave with the old-format samples the queue still holds: the last one short, and a frame left with none dropped. The trim is not re-armed (R8).
    - A format change comes with a reset of the decoder state, which a new core rate, layout or object type triggers, and the reset also ends the surround output (`install_layout`, `aac_decoder_set_rate_index` and `aac_decoder_set_object_type` in `packages/baander-audio-core/src/decoder.cpp`, each through `aac_decoder_reset_state` and `mps_reset`). Over plain stereo frames in the same format, the surround decoder keeps upmixing, and the format does not change.
  - **Why re-block:** decode.c's `discard_samples` applies a container's priming to the frame that carries it: skip-samples side data on an MP4's first packet, the discard flag mov sets before an edit. Re-blocked, every frame holds the samples a decoder without delay would put there, under its own packet's props, so priming, discard and timestamps work as for any other decoder.
  - Rejected:
    - Dropping the delay inside the first frames, as FFmpeg's `libfdk_aac` wrapper does. The frames keep their packets' timestamps, so the timeline gains a gap, and the first packet's priming then removes the wrong samples.
    - Also shifting each frame's timestamp by the delay. The priming still lands on the wrong samples, and the result depends on the chain: the DASH chain ends with `aresample=first_pts=0`, and the rendition chain has no `aresample`.
  - **Drain:**
    - The decoder declares `AV_CODEC_CAP_DELAY`. On the first empty packet at the end of a stream, it calls `aac_decoder_flush` once, queues the held samples, and returns the queued frames one per call. Then it returns no frame.
    - The drain gives back at most what the trim took. Drained samples that no queued packet takes are dropped, so the output never holds more samples than the stream encodes (R9). A decoder that trimmed nothing, as in R8's open case, keeps today's output. A drain shorter than the trim, as when a reset ended the surround output before the end, leaves the last queued frames short or dropped, as at a format change.
    - The format-change and drain rules above were added in the review of 2026-12-17 and are not measured; U4's concatenation scenarios test them.
    - The flush callback empties both queues, clears the drain state and re-arms the trim. The limiter stays off, so the delay is the surround decoder's.
- KTD5. **A second decoder, `libbac_latm`, takes `aac_latm` streams.** Governs R11.
  - It is registered for `AV_CODEC_ID_AAC_LATM` in the same `libbacdec.c`, sharing the context and callbacks. Its init sets the core's transport to LOAS before it applies any extradata. `aac_decoder_set_config` switches the transport to raw only while it is still DETECT, so the in-band StreamMuxConfig keeps governing.
  - Forcing `libbac` cannot work. The FFmpeg CLI rewrites a stream's codec id to the forced decoder's before `avformat_find_stream_info` (`fftools/ffmpeg_demux.c:1156`, called at 2037-2043). The AAC parser then cuts the LOAS bytes into the wrong packets. Measured: 9 of 95 packets with exit 0 on a stereo stream, and 20 of 143 on the note's `mps-525.loas`, giving six channels of silence.
  - A decoder registered for `aac_latm` keeps the LATM parser, so every packet is one AudioSyncStream frame.
  - FFmpeg n8.1 has no LATM decoder for fdk-aac, and `libfdk_aac` forced on LOAS fails the same way (exit 69 and 234, measured). Under `fdk_aac`, FFmpeg's `aac_latm` decodes LATM (Q4, decided by the lead).
  - Registration needs the patch's configure dependency, an `allcodecs.c` declaration and a `Makefile` object line (`docker/ffmpeg/bac/README.md` says how to regenerate the patch).
- KTD6. **Decode fixtures are short, generated, and committed under `docker/ffmpeg/smoke-fixtures/`.**
  - `libbacenc.c` encodes 1, 2 or 6 channels only, and the image builds the core with its tools off (`docker/ffmpeg/Dockerfile:212-218`, `-DBAC_AAC_BUILD_TOOLS=OFF`). So neither the smoke nor a PHP media test can write a Bånder PCE stream or an MPEG Surround stream.
  - The note's generator gains a short mode: half-second layout files, and a one-second surround stream with a burst near each end. The files and their `SHA256SUMS` are committed.
  - The directory sits inside `ffmpeg.yaml`'s path filter, and the image's final stage copies it beside `smoke.sh`, after the FFmpeg compile, so a fixture change does not invalidate the compile layer. The PHP media tests read the same files from the checkout.
  - The package's `tests/data` holds 6.3 MB of committed reference streams, so committed synthetic streams have precedent. Keeping these outside `packages/baander-audio-core` spares `ui/electron/yarn.lock` a hash change.
  - The smoke encodes FFmpeg-written streams itself, with FFmpeg's `aac` encoder.
- KTD7. **One rule maps the setting and the source codec to the forced decoder.** Governs R11, R12.
  - `AacImplementation` gains a method that takes the source codec and returns the decoder name to force, or none:

    | Source codec | `bac` | `fdk_aac` | `ffmpeg` |
    |---|---|---|---|
    | `aac` | `libbac` | `libfdk_aac` | `aac` |
    | `aac_latm` | `libbac_latm` | none, so FFmpeg's `aac_latm` decodes (Q4) | `aac_latm` |
    | anything else | none | none | none |

  - The callers are `AudioRenditionExecutor`, `SegmentEncoder::buildStreamArgs`, `CopySegmentArguments` and `DownloadAudioCommand`. `AacImplementationProbe` asserts that a forced decoder is listed.
- KTD8. **The rendition worker probes twice and refuses with one message.** Governs R1.
  - The second probe runs at once with the same command and timeout.
  - The message says how each probe ended: its exit code, a timeout, or an exit 0 that named no codec.
- KTD9. **A refusal is a retryable failure, marked by a column.** Governs R2.
  - `audio_rendition_runtime` gains `failure_retryable boolean NOT NULL DEFAULT false`. `chk_audio_rendition_runtime_failure_retryable` allows true only on a failed row with no recorded implementation. `reopen` clears the flag in the same UPDATE that returns the row to pending, as it clears `failed_aac_implementation`, and `claim` clears it too.
  - A new port method, `refuse`, records the refusal.
  - `AudioRenditionCache::openInput` reopens a retryable failure only when `admit` returned the row already in that state, that is, a refusal stored before this request arrived. It reopens through the compare-and-swap on the admitted generation that `resetFailed` uses. `reopen` keeps the generation and `claim` increments it (`AudioRenditionRuntime.php:142` and `:58`), so a refusal stored by a later attempt carries a higher generation than the admitted one and never matches it. A refusal that lands while the request polls fails the request with the stored message. A request therefore waits on at most one attempt of two probes, and the next request starts the next attempt.
  - The worker's `pending()` scan and `claim` take only pending and running rows, so only a request can reopen a refusal.
  - Rejected:
    - a `refused` state: every state check and the state constraint would change, for nothing a flag lacks;
    - deleting the row: the waiting request would lose the message and time out;
    - deferring the claim: the worker would claim it again at once and loop on the probe;
    - recording the implementation: only a setting change would retry.
  - Two 60-second probes outlast the 60-second start wait. A request behind two probes that time out therefore ends with "the encode did not start in time", and no client sees the refusal message. The worker logs the refusal and stores it, and the next request reopens it.
- KTD10. **The stereo downmix keys the `pan` on the probed layout `7.1`.** Governs R7.
  - `downmixFilter` returns the 8-channel `pan` only for `7.1`, and nothing for any other 8-channel layout. The channel-layout stage's `aformat=channel_layouts=stereo` then downmixes from the decoded frames' labels, as the 7-channel path already does.
  - The probed layout comes from FFmpeg's decoder. After U3, `libbac` names `7.1` every measured stream FFmpeg's decoder names `7.1`: configuration 7, whether Bånder's or FFmpeg's encoder wrote it, and the back PCE, which is how ADTS carries the configuration-12 layout. After U6, `libfdk_aac` names configuration 7 `7.1` too (KTD12).
  - Where the two decoders differ, the probe never says `7.1`. FFmpeg's decoder calls the top-front stream `7.1(wide)` where `libbac` reports `5.1.2(back)`, and it leaves the PCE streams it cannot name unspecified.
  - Rejected: a `pan` per named layout. A pan keyed on the probe's name would reference channels the decoded frames lack, and `pan` drops absent channels without an error.
- KTD11. **One build push, one pin.** Governs R15.
  - U1 to U6 reach `baander-github` in one push. FFmpeg's configure checks only `aac_encoder_create` (`ffmpeg-8.1-libbac.patch:33`): a wrapper that calls a new core function, built against a core without it, passes configure and fails at FFmpeg's link.
  - `ffmpeg.yaml` builds, smokes, gates and pushes `:<sha>`, where `<sha>` is the head of that push. The pin names the index digest of that tag and moves the three files that repeat it.
  - The capability entry `decoder libbac_latm` lands with the pin, because the application image runs the gate on the pinned binary. That commit touches `docker/ffmpeg/**` and starts one more FFmpeg build that nothing pins, as 2b2574816 did.
  - Forgejo's tag in `.github/workflows/ci.yaml:46` stays at `7aa5172fb`: on 2026-12-16 the owner said to ignore Forgejo (`ROADMAP.md`, Deferred scope).
- KTD12. **fdk-aac: Bånder lifts the channel cap with a backport.** Governs R13.
  - The fold is not an fdk build option. fdk-aac's PCM downmixer defaults to six output channels (`pcmdmx_lib.cpp:1659`, unchanged in fdk-aac v3.0.0), and only the caller can raise it. FFmpeg n8.1's wrapper never does; it sets a maximum only for a stereo or mono downmix, behind an inverted order check.
  - Upstream FFmpeg lifted the cap after n8.1. A new patch, applied after the `libbac` patch, carries six commits in order: `7755d264bd`, `3a042a5ab8`, `af4caa17a7`, `5f14108864`, `66a8d8cff4`, `3654a14795`. They touch only `libavcodec/libfdk-aacdec.c`, and the research worker found that they pass `git apply --check` in order on n8.1's file; they were not compiled.
  - Two Bånder changes follow the six commits, and the patch's README records both as deviations from upstream:
    - `af4caa17a7`, `66a8d8cff4` and `3654a14795` mark eight switch fall-throughs with `av_fallthrough`, which n8.1's `libavutil` does not define (read at the tag). The patch writes a `/* fall through */` comment in their place.
    - fdk-aac reads configuration 7 by the ISO table, as C, Lc Rc, L R, Ls Rs, LFE. Once the cap lifts, the backported wrapper would label FFmpeg's configuration-7 `7.1` stream `7.1(wide)`, with the source's side pair on FL FR (review finding, read from fdk's channel tables, not measured). The probe, from FFmpeg's decoder, says `7.1`, so the stereo `pan` would then miss the side pair. For a stream fdk reports as configuration 7, the patch makes the output `7.1` with every coded channel on the speaker FFmpeg's decoder gives it: the first front pair on FL FR, the second on SL SR, the surround pair on BL BR. `libbac` (KTD3) does the same. With its default WAV mapping, fdk writes configuration 7 through `mapCfg7` = {2, 6, 7, 0, 1, 4, 5, 3} (`libSYS/src/syslib_channelMapDescr.cpp:128` at v2.0.3): the second coded front pair comes out in channels 0-1 and the first in 6-7. No relabel of that order gives native `7.1` with the first pair on FL FR. For a stream whose `CStreamInfo.channelConfig` is 7, the expected mechanism is therefore a swap of channels 0-1 with 6-7 before the frame is labelled `7.1` (read from the source, not measured). The speaker outcome is the contract, and U6's measurement gates the mechanism. This extends the owner's configuration-7 decision to a third-party decoder (Q5, decided by the lead).
  - The rear-surround stream's `0x4004` on every frame is fdk's downmixer rejecting a 3/2/2.1 layout under the six-channel cap. With the cap lifted, no downmix runs. This is inferred from the source and from an SCE-first 7.0 edit that fails the same way; U6 measures it.
  - The other three failures (`0x5` with `0x1001`) come from FFmpeg 8.1's own encoder: its PCEs put a pair before the front centre and code the LFE as a side channel. A bit edit of the element order made a 5.1(side) control decode. They stay refused (Scope Boundaries).
  - Rejected:
    - moving to FFmpeg 9: a major upgrade changes behaviour the media tests pin (`ffmpeg-major-upgrades-break-shortest-and-guessed-frame-rates.md`);
    - recording an upstream limit: the limit is FFmpeg's wrapper, which Bånder already patches.

  The backport is Q3's option (a), decided by the lead.
- KTD13. **Bånder asks the encoder for `5.1(back)`, which every AAC encoder in the image writes as configuration 6.** Governs R14.
  - FFmpeg names the back layout `5.1` (FL FR FC LFE BL BR) and has no `5.1(back)`: on the host's 8.1.3, `aformat=channel_layouts=5.1(back)` fails to parse. This plan writes `5.1(back)` in prose for that layout; every filter value is `5.1`.
  - `channelLayoutFilter(6)` asks for `5.1(side)` today. FFmpeg 8.1's `aac` encoder writes a PCE for every layout outside its list (`aacenctab.h:46-55`: mono, stereo, 3.0, 4.0, 5.0(back), 5.1(back), 7.1). Its 5.1(side) PCE has the element order fdk-aac rejects.
  - `libbac` and `libfdk_aac` accept only `5.1(back)` for six channels (`libbacenc.c`; `libfdk-aacenc.c:571-577`), so FFmpeg already converts before them.
  - `channelLayoutFilter(6)` becomes `aformat=channel_layouts=5.1(side),aformat=channel_layouts=5.1`. The first step is today's downmix: from a 7.1 source, libswresample keeps the side pair the `5.1(side)` target names at unity and folds the back pair into it at −3 dB (`libswresample/rematrix.c:202-213` at n8.1). The second step copies SL SR to BL BR at unity (`:236-246`), the conversion FFmpeg already inserts before `libbac` and `libfdk_aac`, so their output does not change.
  - A direct `5.1` target would instead keep the back pair at unity and fold the side pair into it, the reverse of today's mix, and so change the 5.1 output of a 7.1 source under every implementation.
  - Measured on the host's 8.1.3 in the review of 2026-12-17. Through `libfdk_aac`, the two-step filter reproduced today's bytes for a 5.1(side), a 6.1 and a 7.1 source, and a direct `5.1` target changed the 7.1 source's bytes. Through `aac`, the two-step filter wrote configuration 6 for the 5.1(side) and the 7.1 source, and `libfdk_aac` decoded both; today's `5.1(side)` filter wrote configuration 0, which `libfdk_aac` refused with error 5.
  - An AAC rendition passes the source's layout to the encoder, so a `5.1(side)` source gets the same PCE. U8 asks for the back layout there too: the rendition's probe, which reads only `codec_name` today, also reads `channels`, and a six-channel AAC encode asks for `aformat=channel_layouts=5.1`. The rendition has no downmix stage, so this direct request is the conversion FFmpeg already inserts before `libbac` and `libfdk_aac` for a six-channel source, and their output does not change (measured with `libfdk_aac` for a 5.1(side) source). Opus and MP3 renditions do not change.
  - A download needs no change. It passes `-ac 6`, and FFmpeg's default layout for six channels is `5.1`, the back layout (`libavutil/channel_layout.c:202` and `:839` at n8.1). Measured with the host's FFmpeg 8.1.3 (2026-12-17): a `5.1(side)` source through `aac` writes ADTS channel configuration 0, a PCE, and configuration 6 with `-ac 6`.

### High-Level Technical Design

The sketches show shape, not code.

**Unit order.** Two facts set it: the core and the wrappers must be built together, and two PHP changes are only safe on one side of the pin.

```mermaid
flowchart TB
  U1[U1 fixtures] --> U3
  U2[U2 core speakers] --> U3[U3 libbac layout]
  U3 --> U4[U4 libbac trim and drain]
  U4 --> U5[U5 libbac_latm]
  U1 --> U6[U6 fdk-aac channel cap]
  U5 --> U9[U9 build push, then the pin]
  U6 --> U9
  U7[U7 downmix keyed on 7.1] --> U9
  U9 --> U13[U13 aac_latm through the rule]
  U12[U12 decoder rule and downloads] --> U13
  U10[U10 retryable refusal] --> U11[U11 probe twice, refuse]
  U8[U8 5.1 as configuration 6]
  U9 --> U14[U14 docs, concepts, roadmap]
  U8 --> U14
  U11 --> U14
  U13 --> U14
```

- U7 lands before the pin, never after: once `libbac` labels a `7.1(wide)` stream FLC FRC, the count-keyed `pan` drops that pair from stereo.
- U13 lands after the pin: PHP forces `libbac_latm` only once the pinned binary has it.
- U3, U4 and U5 edit `libbacdec.c`, so one worker takes them in turn. U7 and U8 edit `AudioProcessingRules.php`, likewise. U8, U11, U12 and U13 edit `AudioRenditionExecutor.php`, so those land in sequence.
- U8, U10, U11 and U12 need no image and can land at any time.

**The decoder's trim and drain over one stream** (KTD4):

```mermaid
stateDiagram-v2
  [*] --> Armed: init
  Armed --> Trimming: first frame with samples, delay read (> 0)
  Armed --> Passing: first frame with samples, delay 0
  Trimming --> Passing: delay used up
  Passing --> Drained: empty packet, flush gives back what the trim took
  Trimming --> Drained: empty packet
  Passing --> Armed: flush callback (seek)
  Trimming --> Armed: flush callback
  Drained --> Armed: flush callback
  Drained --> [*]
```

In Trimming and Passing, each emitted frame holds one queued packet's share of the samples after the delay, and carries that packet's props.

**A rendition's refusal and retry** (KTD9):

```mermaid
stateDiagram-v2
  [*] --> pending: admit
  pending --> running: claim
  running --> complete
  running --> failed_impl: fail under an implementation
  running --> refused: refuse (failed, flag set, no implementation)
  failed_impl --> pending: request under another implementation (reopen, CAS)
  refused --> pending: a later request admits it already refused (reopen clears the flag, CAS)
```

`refused` is the `failed` state with `failure_retryable` set, not a new state.

### Assumptions

- R10's channel count: forcing `libbac` on a download makes an MPEG Surround source decode to 5.1 where FFmpeg's decoder, and so the probe, saw stereo. The download command therefore passes `-ac` for every converted track: 1 or 2 from the probe as well as 6. The encoded channel count and the bitrate then still match the probe and the download's estimate.
- KTD2's unspecified order for an unplaced stream reads "always overrides FFmpeg's guess" as overriding the codec context's layout. When the core can name nothing, `libbac` claims nothing, and the FFmpeg CLI's guess applies downstream, as it does after FFmpeg's own decoder.
- KTD13 changes a label in the PCM handed to the encoder, not the output's channel count. The DASH channel configuration stays 6.

### Risks & Dependencies

| Risk | Mitigation |
|---|---|
| A GitHub FFmpeg run took 49 min to 1 h 20 min in the last 8 runs, and push to published reached 1 h 42 min with queueing. A failed run costs another. | U9's local chain runs the same smoke and gate before the push. |
| The fdk-aac backport was checked with `git apply --check` only. Its channel labels after the cap lifts are unmeasured, and fdk-aac writes WAVE order. | U6 measures every layout file through `libfdk_aac` on a local build before the build push, and fixes in the patch every label that does not match its source channel. |
| Re-blocking holds a surround stream's output two packets behind its input, and relies on decode.c leaving frame props to a decoder that declares it sets them. | U4 reads decode.c before writing the queue, and its MP4 and seek scenarios check timestamps, priming and discard on the real binary. |
| Forgejo's CI keeps its 2026-11-26 image, so the new media tests would fail there. | The owner set Forgejo aside on 2026-12-16 (KTD11). |
| A core change moves the content hash of `@baander/audio-core` in `ui/electron/yarn.lock`. `corepack yarn install --immutable` in `ci.yaml` would then fail without the new hash (inferred from bf19b3baf, not reproduced). | U2 updates the lockfile hash (lead). |
| The wrapper reads the surround delay after the first decoded frame, so a stream whose first frames lack the surround payload is never trimmed. | The decision accepts this (R8). |
| New float code in the core could build differently under the image's compiler than under CI's. | U2 adds no arithmetic, and the strict-math flags stay (the codec-output solution doc). |
| A stream the core cannot place now gets an unspecified layout from `libbac` where it used to get the guess. | The guess still applies downstream (KTD2). U3's smoke covers FFmpeg 8.1's malformed PCE streams. |

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Short decode fixtures | `tests/Fixtures/Audio/DecodingDefaults/`, `docker/ffmpeg/smoke-fixtures/` | none |
| U2 | Core: output speakers, configuration 7 as `7.1` | `packages/baander-audio-core/include/aac.h`, `src/channel_map.cpp`, `src/api.cpp` | none |
| U3 | `libbac`: layout from speakers | `docker/ffmpeg/bac/libavcodec/libbacdec.c`, `docker/ffmpeg/smoke.sh` | U1, U2 |
| U4 | `libbac`: surround delay trim and drain | `libbacdec.c`, `smoke.sh` | U1, U3 |
| U5 | `libbac_latm` | `libbacdec.c`, `ffmpeg-8.1-libbac.patch`, `smoke.sh` | U1, U4 |
| U6 | fdk-aac: lift the channel cap | `docker/ffmpeg/fdk/` (new), `docker/ffmpeg/Dockerfile`, `smoke.sh` | U1 |
| U7 | Stereo downmix keyed on `7.1` | `src/Transcode/Domain/Service/AudioProcessingRules.php` | none |
| U8 | 5.1 output as configuration 6 | `AudioProcessingRules.php`, `AudioRenditionExecutor.php` | U7 (same file) |
| U9 | One build push, then the pin | the three pin files, `expected-capabilities.txt`, a media test | U1 to U7 |
| U10 | Refused renditions stay retryable | `migrations/`, `AudioRenditionRuntime.php`, `AudioRenditionCache.php` | none |
| U11 | Probe twice, then refuse | `AudioRenditionExecutor.php` | U10 |
| U12 | One decoder rule; downloads force it | `AacImplementation.php`, `DownloadAudioCommand.php`, `SegmentEncoder.php`, `CopySegmentArguments.php` | none |
| U13 | `aac_latm` through the selected implementation | `AacImplementation.php`, its callers' tests | U9, U12 |
| U14 | Docs, concepts, roadmap | the operator guide, the wrapper and core READMEs, the decision note, `CONCEPTS.md`, `ROADMAP.md` | all |

### U1. Short decode fixtures

**Goal:** short synthetic streams that the smoke and the PHP media tests decode, covering the layouts and the surround stream that only Bånder Audio Core's encoder can write.

**Requirements:** R5, R8, R9, R11, R13, R1 (fixtures for their tests).

**Dependencies:** none.

**Files:**
- `tests/Fixtures/Audio/DecodingDefaults/generate.sh`, `signals.php` and `bac-tool.cpp` (a short mode)
- `docker/ffmpeg/smoke-fixtures/` (new):
  - `bac-6.1.aac`, `bac-7.1-back.aac`, `bac-7.1-rear-surround.aac`, `bac-7.1-top-front.aac`, `bac-7.1-front-centre.aac`
  - `mps-525.aac`, `mps-525.loas`, `mps-525-latm.wav`
  - `aac-in-wav-tag-1601.wav`
  - `SHA256SUMS`, and a README naming the command that writes them
- `docker/ffmpeg/Dockerfile` (the final stage copies the directory beside `smoke.sh`)

**Approach:** KTD6.
- The layout files last half a second and carry the note's per-channel tones. The surround source lasts one second, with a 256-sample burst near each end, so the drain test sees the second burst.
- `mps-525-latm.wav` holds `mps-525.loas` in a WAVE file, written with `ffmpeg -bitexact -i mps-525.loas -c copy -f wav`. The WAVE muxer stores LATM under format tag 0x1602, the only form in which a library holds LATM: the whitelisted demuxers read no LOAS or MPEG-TS, and WAVE, AVI and ASF map that tag to `aac_latm`. Checked with the host's FFmpeg 8.1.3, not the image's binary, on a mono and a 5.1 LATM stream from FFmpeg's encoder (2026-12-17). ffprobe reads `aac_latm` under the rendition path's format whitelist and exits 0. Each WAVE file has its LOAS file's packet count, and the MD5 of its decoded PCM matches. Reading the WAVE file prints "Ignoring attempt to set invalid timebase 1/0" at error level; the probe reads only stdout, so no test may assert an empty stderr.
- The generator writes the short set into a directory outside the repository, as it does the full set. The lead copies the files in and records the command.

**Patterns to follow:** `generate.sh` as it stands, and the committed streams in `packages/baander-audio-core/tests/data`.

**Test expectation:** none -- fixtures only; U3 to U6, U9, U11 and U13 decode them.

**Verification:**
- The files total under 300 kB, and `SHA256SUMS` matches.
- Rerunning the recorded command reproduces the Bånder-written files byte for byte. The WAVE files are FFmpeg's output and are not expected to.
- `mps-525-latm.wav` and `mps-525.loas` give the same packet count and the same MD5 of decoded PCM through FFmpeg's `aac_latm`, on the image's binary.
- `measure.sh`, pointed at the short set, prints the note's layout and burst findings for the current image.
- The CI image's checkout carries `docker/ffmpeg/smoke-fixtures/`.

- As landed:
  - `generate.sh --short` writes the short set and records the set's name in a `SET` file, which `measure.sh` reads. `signals.php` takes the set name as an argument and still writes the full set byte for byte. `bac-tool.cpp` needed no change: it decodes whatever length it is given. The short surround source has 48,000 samples, with bursts at samples 12,000 and 45,500, whose centres measure at 12,123 and 45,623.
  - The nine streams total 233,877 bytes. The copy command and the `sha256sum` line are in `docker/ffmpeg/smoke-fixtures/README.md`. Two runs with a local build of the Dockerfile (`ffmpeg-baander-static:py-port`) and one with the pinned image (`sha256:29a74416…`) wrote all nine files byte for byte, the two WAVE files included. Only `layout/bac-6.1.mka`, which is not copied, differs between runs, because Matroska writes a random segment UID.
  - On the pinned image's binary, `mps-525-latm.wav` and `mps-525.loas` both give 49 packets and the decoded-PCM MD5 `e99d1563748e81b981fac76973e13f20`, and ffprobe under `-format_whitelist wav` exits 0 on the WAVE file.
  - `measure.sh` on the short set prints the same output with both binaries, and the findings match the note's: `libbac` decodes `mps-525.loas` to six silent channels of 6,144 samples; through `libbac`, the first burst of `mps-525.aac` arrives 5,509 samples late and the second is absent; through `aac`, the bursts arrive 3,987 and 3,995 samples late in stereo; `bac-tool` with trim and drain gives 50,176 samples, delay 1,521, and bursts 3,988 and 3,986 samples late. `measure.sh` now probes and decodes `mps-525-latm.wav` too.
  - The final stage copies the directory to `/usr/src/smoke/smoke-fixtures`, one `COPY` line beside `smoke.sh`'s. No image was built with it yet. The CI image's checkout carries the directory because the root `.dockerignore` excludes nothing under `docker/ffmpeg/`; this was read, not built.
  - Checks: `php -l` and `bash -n` on the changed scripts; PHPStan on `signals.php`, "[OK] No errors"; the import check, "Found 0 of 1 files that can be fixed".

### U2. Core: output speakers, configuration 7 as `7.1`

**Goal:** the decoder's public API reports each output channel's speaker, and configuration 7's second front pair is the side pair.

**Requirements:** R4, R6.

**Dependencies:** none.

**Files:**
- `packages/baander-audio-core/include/aac.h` (the speaker enumeration and the new call, documented beside `aac_decoder_channel_mode`)
- `packages/baander-audio-core/include/channel_map.h` (drops its own definition of the enumeration)
- `packages/baander-audio-core/src/api.cpp` and `src/decoder.cpp` (the speakers of the output as `aac_decoder_output` builds it)
- `packages/baander-audio-core/src/channel_map.cpp` (configuration 7)
- `packages/baander-audio-core/tests/test_layouts.cpp` and `tests/test_playback.cpp`
- `packages/baander-audio-core/docs/README.md` (the Decoder section and the API listing)
- `ui/electron/yarn.lock` (the package's content hash; lead)

**Approach:** KTD1, KTD3.
- The call reads the same state `aac_decoder_output` reads (`ps_output`, `mps_output`, `channels`, `layout`), so the speakers always describe the samples the last call returned.
- Configuration 7: change the speakers in the existing special case of `aac_layout_from_config` and keep the slots. Update its comment and the `AacChannelMode` documentation in `aac.h`.

**Patterns to follow:**
- `aac_decoder_channel_mode` in `src/api.cpp`: a handle check, then a state read.
- `test_channel_modes` in `tests/test_layouts.cpp`: encode in each mode, decode, compare.

**Test scenarios:**
- Each standard configuration (1 to 7, 11, 12 and 14), encoded and decoded, reports the speakers of FFmpeg's layout for it:
  - mono: FC; stereo: FL FR; 3.0; 4.0 with BC; 5.0 and 5.1 with BL BR; 6.1 with BC;
  - configuration 7: FL FR FC LFE BL BR SL SR;
  - configuration 12: `7.1`;
  - configuration 14: FL FR FC LFE BL BR TFL TFR.
- The encoder's modes that ADTS carries as a PCE:
  - back, configuration 12's layout: `7.1`;
  - rear-surround: `7.1`, with the side pair from the PCE's side element.
- A PCE that codes a second front pair, built directly in the test because the encoder writes none: FL FR FC LFE BL BR FLC FRC (`7.1(wide)`).
- A PCE whose elements cannot be placed, such as a lone side channel: every speaker is unknown, and the count equals `aac_decoder_channels`.
- A mono HE-AAC v2 stream reports FL FR once parametric stereo appears.
- An AAC-LC stream with MPEG Surround (tree 525) reports FL FR FC LFE BL BR while the surround decoder builds the output.
- A decoder created for a requested count on a 5.1 stream:
  - a stereo downmix: FL FR;
  - mono: FC;
  - 8 output channels: the six speakers, then two unknown.
- Before any frame, no channels. A null handle or a too-small array gets the existing error codes.
- The core's stereo downmix of a configuration-7 stream now mixes the second pair at −3 dB into both sides, as FFmpeg's downmix of `7.1` does.
- Every reference stream in `tests/data` is reproduced byte for byte (stop condition).

**Verification:**
- The CTest suite passes in a Release build. The linux-x64 job of `audio-core.yml` is the authority.
- The Node binding builds.
- `corepack yarn install --immutable` in `ui/electron` passes with the new hash.

### U3. `libbac`: layout from speakers

**Goal:** `libbac` labels every frame with the layout its decoder reports, and FFmpeg's guess never survives into the frames.

**Requirements:** R5, R6; AE2.

**Dependencies:** U1, U2.

**Files:**
- `docker/ffmpeg/bac/libavcodec/libbacdec.c`
- `docker/ffmpeg/smoke.sh`
- `docker/ffmpeg/bac/README.md` (what the decoder reports)

**Approach:** KTD2. The wrapper rebuilds the layout only when the speaker list differs from the last frame's, so a stream with a fixed layout does not rebuild it on every frame.

**Patterns to follow:**
- `decode_and_compare` in `smoke.sh`: decode, then check the channel count and levels.
- `decode` in `measure.sh`: read `ashowinfo`'s `chlayout`.

**Test scenarios:**
- Smoke, on U1's Bånder-written streams:
  - `bac-6.1.aac` decodes as `6.1(back)`;
  - `bac-7.1-back.aac`, `bac-7.1-rear-surround.aac` and `bac-7.1-front-centre.aac` decode as `7.1`;
  - `bac-7.1-top-front.aac` decodes as `5.1.2(back)`;
  - each tone lands in its named channel.
- Smoke, on a configuration-7 stream written in the run by FFmpeg's `aac` encoder from a `7.1` source: `7.1`, with each tone in its channel.
- Smoke, on FFmpeg 8.1's PCE streams written in the run (`6.1(back)`, `7.0`, `7.1(wide)`, whose PCEs break the element order): `libbac` reports either a layout whose every label matches the source channel, or an unspecified order with the stream's channel count, never a wrong name. The unit records which one each gives.
- The `6.1` stream in MP4 and in Matroska: FFmpeg prints "Guessed Channel Layout: 6.1", and the guess does not survive into the frames.
- The existing stereo and 5.1 smoke decodes keep their layouts and pass.

**Verification:** a local FFmpeg image build (U9's chain, step 1) runs the smoke to "smoke: OK".

### U4. `libbac`: surround delay trim and drain

**Goal:** `libbac`'s output of an MPEG Surround stream is on time and whole, after a flush too.

**Requirements:** R8, R9; AE4.

**Dependencies:** U1, U3 (the same file).

**Files:**
- `docker/ffmpeg/bac/libavcodec/libbacdec.c`
- `docker/ffmpeg/smoke.sh`
- `docker/ffmpeg/bac/README.md`

**Approach:** KTD4.

**Execution note:** before writing the queue, read FFmpeg n8.1's `libavcodec/decode.c` (`decode_simple_internal`, `discard_samples` and `ff_decode_frame_props_from_pkt`) and `libdav1d.c`'s use of `FF_CODEC_CAP_SETS_FRAME_PROPS`. Confirm two things: a decoder with that capability gets no props from the packet just sent, and the drain calls the decode callback until it returns no frame. If either fails, stop and revise KTD4 before writing code. The review of 2026-12-17 read both in n8.1's `decode.c`: `decode_get_packet` and `ff_decode_frame_props` skip the packet props under the capability (lines 233 and 1589), `decode_simple_internal` leaves `pkt_dts` to a decoder with `FF_CODEC_CAP_SETS_PKT_DTS` (line 446), and draining continues while the callback returns a frame (lines 476-492).

**Test scenarios:**
- `mps-525.aac` through `libbac` to raw PCM (AE4):
  - the first burst lands at the offset `bac-tool decode` gives with trim and drain;
  - the second burst is present;
  - the sample count equals that decode's.
- The same through `ashowinfo` with no `aresample`: the first frame's timestamp is the first packet's, every frame holds as many samples as its packet decoded, and each frame starts where the previous one ends.
- The same stream in MP4 with an edit list that skips priming samples, decoded with no `aresample` (the unit picks the tool that writes the edit list): the first burst lands at the core decode's offset less the skipped samples, and the first frame's timestamp is 0.
- A decode from a mid-stream input seek (`-ss` before `-i`, as DASH segments and downloads start), on the ADTS and the MP4 stream: the frames keep their packets' timestamps. The unit records whether the first frame after the seek carries the surround configuration and whether the trim applied; when it does not, that decode is the open case in Scope Boundaries, and the commit message says how many frames passed before the configuration arrived.
- `-stream_loop 1` on `mps-525.aac`: both passes have the same burst offsets and sample counts. U4 confirms that FFmpeg 8.1's CLI drains and flushes the decoder between loops. If it does not, the unit tests the flush another way and the commit message says which.
- A stereo AAC-LC stream and a 5.1 stream without surround give today's output, sample for sample, with today's frame timestamps (delay 0).
- A stream shorter than the delay: the drain returns what the trim took, and the output is as long as the stream.
- `mps-525.aac` followed by a stereo AAC-LC stream at another sample rate, in one ADTS file (the core's format changes, which resets the decoder and ends the surround output): the decode completes, and no frame mixes two channel counts or rates. The commit message records each frame's layout and rate around the change, and which frames came out short or were dropped.
- A stereo AAC-LC stream followed by `mps-525.aac` in one ADTS file (R8's open case): nothing is trimmed, the drain adds no samples, and the sample count equals the sum of the packets' counts.
- The existing `SegmentEncoderAudioDelayMediaTest` passes unchanged.

**Verification:** the local image build's smoke passes. `measure.sh`'s surround section, run on that image, shows `libbac` matching `bac-tool decode` with trim and drain.

### U5. `libbac_latm`

**Goal:** an `aac_latm` stream decodes through Bånder Audio Core when the selected implementation is `bac`.

**Requirements:** R11; AE5.

**Dependencies:** U1, U4 (the same file).

**Files:**
- `docker/ffmpeg/bac/libavcodec/libbacdec.c` (the second codec)
- `docker/ffmpeg/bac/ffmpeg-8.1-libbac.patch` (the configure dependency, the `allcodecs.c` declaration and the `Makefile` object line, regenerated as `docker/ffmpeg/bac/README.md` describes)
- `docker/ffmpeg/smoke.sh`
- `docker/ffmpeg/bac/README.md` (why a forced `libbac` cannot read LOAS, and which decoder can)

**Approach:** KTD5. `libbac_latm` shares the callbacks and declares the same capabilities, `AV_CODEC_CAP_DELAY` and the two frame-props flags among them, so trim, drain and re-blocking apply unchanged.

**Test scenarios:**
- Smoke: `-c:a:0 libbac_latm` on `mps-525.loas` gives 5.1, not silent, with the bursts as in U4.
- Smoke: a stereo and a 5.1 LOAS stream written in the run by FFmpeg's `latm` muxer decode through `libbac_latm` with every packet decoded and the levels in order. The packet count equals the default `aac_latm` decoder's.
- `ffmpeg -decoders` lists `libbac_latm`.

**Verification:** the local image build's smoke passes.

### U6. fdk-aac: lift the channel cap

**Goal:** `libfdk_aac` decodes 7- and 8-channel streams with every coded channel.

**Requirements:** R13; AE6.

**Dependencies:** U1.

**Files:**
- `docker/ffmpeg/fdk/ffmpeg-8.1-libfdk-aacdec-channels.patch` (new: the six upstream commits, each with its upstream hash and subject, then Bånder's two changes)
- `docker/ffmpeg/fdk/README.md` (new: why the patch exists; Bånder's two deviations from upstream, the fall-through comments and configuration 7 named `7.1`; and what an FFmpeg upgrade to n9.0 or later drops, which is the six commits and the fall-through comments, while the configuration-7 naming stays)
- `docker/ffmpeg/Dockerfile` (copy, `git apply --check`, then apply after the `libbac` patch, as the disc patch is applied)
- `docker/ffmpeg/smoke.sh`

**Approach:** KTD12. Generate the patch from the upstream commits against the n8.1 tag and keep them in upstream order, then add Bånder's two changes. The patch must compile, not only apply: the local image build is its check.

**Execution note:** measure before trusting the labels. On a local image build, run the `libfdk_aac` column of `measure.sh` over the full layout set, and record each file's channel count and labels in the commit message. Fix in the patch every label that does not match its source channel. Also record what `libfdk_aac` makes of `mps-525.aac`: 5.1 with both bursts, or the stereo core (Scope Boundaries).

**Test scenarios:**
- Smoke, under the existing `SMOKE_EXPECT_FDK=1` (AE6):
  - FFmpeg's configuration-7 `7.1` stream decodes through `libfdk_aac` as `7.1`, with every tone in its channel;
  - `bac-7.1-front-centre.aac`, Bånder's configuration 7, decodes as `7.1`, as through `libbac`;
  - `bac-7.1-rear-surround.aac` decodes without a decode error as `7.1`, with every tone in its channel;
  - `bac-6.1.aac` decodes to 7 channels, with every tone in the channel its label names.
- Smoke: a 5.1 stream still decodes as `5.1`, and the existing `libfdk_aac` checks pass.
- `-downmix stereo` now gives 2 channels, which the backported order check makes reachable.

**Verification:** the local image build's smoke passes, and the `measure.sh` record above is in the commit message.

### U7. Stereo downmix keyed on `7.1`

**Goal:** stereo output from 8 channels keeps every pair the source carries.

**Requirements:** R7; AE3.

**Dependencies:** none. U7 lands before U9's pin.

**Files:**
- `src/Transcode/Domain/Service/AudioProcessingRules.php` (`downmixFilter`)
- `tests/Unit/Transcode/Domain/Service/AudioProcessingRulesTest.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderAudioProfileMediaTest.php`, or a new media test beside it

**Approach:** KTD10. The docblock gives the reason the `pan` is limited to `7.1`: it names FL, FC, SL, BL and LFE and their partners only.

**Test scenarios:**
- `downmixFilter(8, '7.1')` returns today's `pan`.
- `downmixFilter` with 8 channels and `7.1(wide)`, `5.1.2(back)`, an empty layout or `unknown` returns nothing.
- The 6- and 7-channel results do not change.
- `buildAudioFiltersForProfile`, for a `7.1(wide)` probe and the stereo profile: no `pan`, then the dialogue equalizer, then `aformat=channel_layouts=stereo`.
- Media test on the image's FFmpeg, with PCM sources labelled `7.1(wide)` and `5.1.2(back)`, each pair carrying its own tone, through the stereo profile's chain: the FLC FRC or TFL TFR tone is present in both outputs at about −3 dB. A `7.1` source through the `pan` keeps today's levels. The PCM sources carry their layout, so the test does not depend on the decoder.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/Domain/Service/ tests/Unit/Transcode/Infrastructure/FFmpeg/`.

### U8. 5.1 output as configuration 6

**Goal:** Bånder's 5.1 AAC output is a standard configuration-6 stream under every implementation.

**Requirements:** R14.

**Dependencies:** U7 (the same file).

**Files:**
- `src/Transcode/Domain/Service/AudioProcessingRules.php` (`channelLayoutFilter`)
- `src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php` (the probe also reads `channels`; a six-channel AAC encode asks for `aformat=channel_layouts=5.1`)
- `tests/Unit/Transcode/Domain/Service/AudioProcessingRulesTest.php` and `tests/Unit/Media/AudioRenditionExecutorTest.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderAudioProfileMediaTest.php`, or a new media test beside it

**Approach:** KTD13. The DASH chain keeps its `5.1(side)` downmix and adds the relabel to `5.1`. The rendition, which has no downmix stage, asks for `5.1` directly.

**Execution note:** measure first, on the image's binary. Encode a 5.1 source through the 5.1 profile's chain with `-c:a aac` and confirm that the first ADTS header carries channel configuration 0 (a PCE) and that `libfdk_aac` refuses it. The host's FFmpeg 8.1.3 wrote configuration 0 for a `5.1(side)` input, and its `libfdk_aac` refused that stream with error 5 (KTD13). If the image's binary differs, record the finding and drop the unit.

**Test scenarios:**
- `channelLayoutFilter(6)` returns `aformat=channel_layouts=5.1(side),aformat=channel_layouts=5.1`. The other counts do not change.
- An AAC rendition whose probe reports six channels asks for `aformat=channel_layouts=5.1`. A stereo source, and an Opus or MP3 rendition of a six-channel source, do not change.
- Media test: a 5.1 source labelled `5.1(side)`, and a 7.1 source with a tone per channel, through the 5.1 profile's chain under each implementation:
  - the output's ADTS channel configuration is 6;
  - for the 5.1 source, each channel's tone lands in the matching channel;
  - under `bac` and `fdk_aac`, the encoded bytes equal today's for both sources.
- Media test: the `5.1(side)` source through a rendition and a six-channel download under `ffmpeg`: the AAC channel configuration is 6, and each tone lands in the matching channel. The download needs no change and guards against one.
- Each output decodes through `libfdk_aac` without an error.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/ tests/Unit/Media/`.

### U9. One build push, then the pin

**Goal:** the published FFmpeg image carries U2 to U6, the application pins it, and the tests that rely on it land with the pin.

**Requirements:** R15; AE2, AE4, AE5, AE6.

**Dependencies:** U1 to U7.

**Files:**
- The pin:
  - `packages/baander-configuration/resources/tooling-defaults.json` (role `ffmpeg`);
  - `packages/baander-configuration/tests/ImageCatalogTest.php:29`;
  - the `default-image` anchor in `packages/baander-dev-ci/src/Architecture/SourceExceptions.php` that quotes it.
- `docker/ffmpeg/expected-capabilities.txt` (`decoder libbac_latm`)
- A media test under `tests/Unit/Transcode/Infrastructure/FFmpeg/` (new): `libbac` and `libbac_latm` decode U1's fixtures, asserting layouts, the trimmed surround timing and the LOAS output.

**Approach:** KTD11.
1. **Pre-pin chain, per unit.** The research worker composed it from the documented steps; nobody has run it as one sequence.
   - Build the FFmpeg image locally from the worktree with `docker buildx build -f docker/ffmpeg/Dockerfile … --load .`, which runs the smoke and the gate. If Docker Hub refuses a `FROM`, map it through `mirror.gcr.io` as the solution doc describes.
   - Build a CI image on it: set `BAANDER_FFMPEG_IMAGE` and run plain `php scripts/build-application.php --target ci`. Leave out `--buildx`, which cannot see a daemon-local image.
   - Run the FFmpeg media tests with `BAANDER_TEST_IMAGE` set to that image.
2. **Build push.** Push `master`, carrying U1 to U7, to `baander-github` and `origin` in one push. `ffmpeg.yaml` runs on GitHub; a later push to `master` that touches the filtered paths replaces a pending run, so hold such pushes until the run starts.
3. Read the index digest of `ghcr.io/baander-app/ffmpeg-baander-static:<push head>` with `docker buildx imagetools inspect`.
4. **Pin commit:** the three pin files, the capability entry and the media test.

**Test scenarios:**
- The new media test passes on the pinned binary: layouts as in U3, surround timing as in U4, LOAS output as in U5. It fails on the previous pin, so it is the guard the capability gate cannot be.
- `measure.sh` on a worker image built on the pin (AE2, AE4, AE5, AE6):
  - `libbac` labels every layout file right, and configuration 7 as `7.1`;
  - the surround bursts land at the core decode's offsets;
  - the LOAS row is not silent;
  - `libfdk_aac` gives 7 or 8 channels where it gave 5.1, each tone in the channel its label names, and configuration 7 as `7.1`.

**Verification:**
- GitHub's `ffmpeg.yaml` run for the push head succeeded, and its log shows "smoke: OK".
- `php scripts/build-application.php --buildx --target ci` on the pin tree exits 0, and the gate and the disc list pass on `/usr/bin/ffmpeg` in that image. The new list fails against the previous pin.
- `BAANDER_TEST_IMAGE=<that image> php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg` passes.
- `php vendor/bin/phpunit --configuration phpunit-tooling.xml.dist`: `ImageCatalogTest` and `ToolingSourcePolicyTest` pass.
- The commit message summarizes the `measure.sh` output.

### U10. Refused renditions stay retryable

**Goal:** a refusal is stored with its message, and the next request for the rendition starts a new attempt.

**Requirements:** R2.

**Dependencies:** none.

**Files:**
- `migrations/Version<timestamp>.php` (new; lead): the column, `chk_audio_rendition_runtime_failure_retryable`, and both `query_capture_*` triggers recreated with the column in their list
- `src/Transcode/Infrastructure/Doctrine/Entity/AudioRenditionRuntimeEntity.php`
- `src/Transcode/Application/Port/AudioRenditionRuntimePort.php` (`refuse`, and a reopen of a retryable failure)
- `src/Transcode/Application/DTO/AudioRenditionRuntimeSnapshot.php`
- `src/Transcode/Infrastructure/Doctrine/AudioRenditionRuntime.php` (`refuse`; `claim` and `reopen` clear the flag)
- `src/Transcode/Infrastructure/Transcode/AudioRenditionCache.php` (`openInput`)
- `tests/Fixtures/LiveUpdates/capture-sources.json` (the new column; lead)
- `tests/Integration/AudioRenditionFailedResetTest.php` and `tests/Unit/Media/AudioRenditionCacheTest.php`

**Approach:** KTD9. Follow the postgres-remediation skill and the database naming page. The postgres specialist reviews the migration.

**Patterns to follow:**
- `migrations/Version20261107120000.php`: a column, its check, and the trigger recreation.
- `resetFailed` and `reopen` in `AudioRenditionRuntime`.
- `retryUnderCurrentAacImplementation` in `AudioRenditionCache`.

**Test scenarios:**
- `refuse` on a live claim stores state `failed`, the message, no implementation, and the flag. On a stale claim it changes nothing.
- The check rejects the flag on a running row and on a failed row with an implementation.
- A request whose admission finds a retryable failure reopens it at the admitted generation.
- A refusal that lands while a request polls fails that request with the stored message and is not reopened by it. This holds whether the request reopened the row or found it pending or running; the next request reopens it. So a request waits on at most one attempt of two probes.
- When two requests find the same retryable failure, one reopen wins the compare-and-swap, and both follow the one attempt.
- A failure without the flag behaves as today: only a request under another implementation reopens it.
- A reopened row is pending with the flag false, so the check holds.
- The live capture of `audio_rendition_runtime` includes the column.

**Verification:**
- `php scripts/test.php run unit tests/Unit/Media/`
- `php scripts/test.php run functional tests/Integration/AudioRenditionFailedResetTest.php tests/Integration/AudioRenditionRuntimeLeaseTest.php tests/Integration/AudioRenditionWorkerHandoffTest.php`
- The migration on a fresh database, and `tests/Integration/DatabaseNamingConventionTest.php`.

### U11. Probe twice, then refuse

**Goal:** no rendition decodes a source whose audio codec Bånder could not identify.

**Requirements:** R1; AE1.

**Dependencies:** U10.

**Files:**
- `src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php` (`probeSourceAudioCodec`, `encode`, `run`)
- A small exception type beside it that carries the refusal message (the unit picks its name)
- `tests/Unit/Media/AudioRenditionExecutorTest.php`
- A functional test with U1's `aac-in-wav-tag-1601.wav` on the real binary, beside `tests/Functional/Media/AudioTranscode*Test.php`

**Approach:** KTD8.
- The worker catches the refusal in `run`, logs it as a warning with the message, and calls `refuse` instead of `fail`. `$aacUsed` stays null there, so no implementation is recorded either way.
- The warning "decoding with FFmpeg's default decoder" goes.

**Test scenarios:**
- The first probe names `flac`: one probe, and no decoder is forced (today's behaviour).
- The first probe exits non-zero and the second names `aac`: two probes, the selected decoder is forced, and the encode runs.
- Both probes exit 0 without a `codec_name`: two probes, no FFmpeg encode, and `refuse` is called with a message naming both outcomes (AE1).
- The first probe times out and the second exits non-zero: the rendition is refused, and the message names the timeout and the exit code.
- A stop requested during the second probe defers the claim, as one during the first probe does.
- A copy-mode rendition is untouched: it verifies with its own probe.
- Functional, on the real binary: the unknown-tag WAVE fails with the message, and a second request probes again.

**Verification:** `php scripts/test.php run unit tests/Unit/Media/` and the functional test.

### U12. One decoder rule; downloads force it

**Goal:** every path that decodes AAC for delivery forces the selected decoder through one rule, downloads included.

**Requirements:** R10, R12.

**Dependencies:** none.

**Files:**
- `src/Transcode/Domain/ValueObject/AacImplementation.php` (KTD7's rule; only the `aac` rows here)
- `src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php`, `src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php` and `src/Transcode/Infrastructure/FFmpeg/CopySegmentArguments.php` (they use the rule instead of their own `=== 'aac'` tests)
- `src/Transcode/Infrastructure/FFmpeg/Download/DownloadAudioCommand.php` (the forced decoder between `audioSeek` and `audioInput`, where `SegmentEncoder` places it, and `-ac` for every converted track)
- `src/Transcode/Infrastructure/FFmpeg/Download/OfflineDownloadEncode.php` (asserts the implementation's availability for an AAC source, as the stream path does)
- `tests/Unit/Transcode/Domain/ValueObject/AacImplementationTest.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/SegmentEncoderStreamArgsTest.php` and `CopySegmentArgumentsTest.php`
- `tests/Unit/Media/AudioRenditionExecutorTest.php`
- `tests/Unit/Transcode/Infrastructure/FFmpeg/Download/DownloadCommandBuilderTest.php` and `DownloadMuxMediaTest.php`

**Approach:** KTD7.
- `CopySegmentArguments` converts only non-AAC audio today, so the rule matters there only from U13 on. It adopts the rule now, so that U13 changes one place.
- The decoder option is scoped to the mapped stream (`-c:a:<ordinal>`), as `SegmentEncoder` does it.

**Test scenarios:**
- The rule: each row of KTD7's table for `aac` and for a non-AAC codec, under all three implementations.
- Download of an AAC stereo track under `bac`: `-c:a:<ordinal> libbac` before the audio input, `-ac 2`, 192 kbps.
- Download of an AAC 5.1 track under `fdk_aac`: `libfdk_aac` forced, `-ac 6`.
- Download of a copied AAC track: no decoder forced, no `-ac`.
- Download of an AC-3 track: no decoder forced.
- Download under `bac` with a binary that lacks `libbac`: refused before the spawn, with the existing "not available" reason.
- Renditions, DASH encodes and copies keep their current arguments; the existing tests pass unchanged.
- Media: `DownloadMuxMediaTest`'s AAC source decodes through `libbac` and keeps its output layouts.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/ tests/Unit/Media/`.

### U13. `aac_latm` through the selected implementation

**Goal:** an `aac_latm` source decodes through the selected implementation on every path.

**Requirements:** R11, R12; AE5.

**Dependencies:** U9 (the pinned binary has `libbac_latm`) and U12.

**Files:**
- `src/Transcode/Domain/ValueObject/AacImplementation.php` (the `aac_latm` row)
- `src/Transcode/Infrastructure/Transcode/AudioRenditionExecutor.php` (asserts availability for an `aac_latm` source, as it does for `aac`)
- `src/Transcode/Infrastructure/FFmpeg/AacImplementationProbe.php` and its test (the probe lists only `decoderName()` today; for an `aac_latm` source it checks the decoder KTD7's rule returns, so under `bac` it asserts `libbac_latm`)
- The callers' tests from U12, and a rendition test with U1's `mps-525-latm.wav` on the real binary

**Approach:** KTD7, KTD5.

**Test scenarios:**
- The rule's `aac_latm` row under each implementation.
- A rendition of `mps-525-latm.wav` under `bac`: `libbac_latm` is forced, and the output is 5.1 and not silent (AE5).
- Under `ffmpeg`, `aac_latm` is forced. Under `fdk_aac`, no decoder is forced and FFmpeg's `aac_latm` decodes the stream.
- A copy session whose source audio is `aac_latm` converts through the selected decoder.
- Under `bac`, a binary that lists `libbac` but not `libbac_latm` refuses an `aac_latm` source before the spawn, with the existing "not available" reason.

**Verification:** `php scripts/test.php run unit tests/Unit/Transcode/ tests/Unit/Media/` on the pinned image.

### U14. Docs, concepts, roadmap

**Goal:** the operator guide, the developer docs and the shared vocabulary describe the new behaviour, and the roadmap drops what this plan closes.

**Requirements:** all.

**Dependencies:** U1 to U13.

**Files:**
- `docs-book/part-1-operator-guide/media/audio-transcoding.md`, the AAC implementation section:
  - downloads decode with the setting;
  - how LATM sources decode under each setting;
  - `fdk_aac` keeps 7 and 8 channels, and what it makes of MPEG Surround, from U6's measurement;
  - the refusal and its retry, including that a request behind two probes that time out reports only the start timeout.
- `docs-book/part-2-developer-guide/contexts/transcode.md` and `docs-book/part-2-developer-guide/testing/native-media.md` (the fixtures and media tests, where those pages list them)
- `packages/baander-audio-core/docs/README.md` (anything U2 left), `docker/ffmpeg/bac/README.md`
- `docs/verification/audio-decoding-defaults.md` (a dated addendum: the three FFmpeg-written PCE streams are malformed, with the bit-edit evidence, and how the fdk-aac column changed)
- `CONCEPTS.md`, "AAC implementation setting" (lead): downloads are included, and a refused rendition is retried on its next request
- `ROADMAP.md` (lead): remove "Decoding defaults", or narrow it to the owner questions still open
- This plan, removed in the commit that lands U14

**Approach:** run `prose-fix` on every changed page.

**Test expectation:** none -- documentation.

**Verification:** `make docs` in the preview, `php scripts/test.php run unit tests/Unit/Docs/`, and the prose-fix audit.

---

## Verification Contract

| Units | Commands and evidence |
|---|---|
| U2 | CTest in a Release build of `packages/baander-audio-core`, with `audio-core.yml`'s linux-x64 job as the authority; the reference streams unchanged; `corepack yarn install --immutable` in `ui/electron` |
| U1, U3, U4, U5, U6 | A local FFmpeg image build from the worktree, whose smoke and gate run inside the build; `measure.sh` on a worker image built on it |
| U7 | `php scripts/test.php run unit tests/Unit/Transcode/Domain/Service/ tests/Unit/Transcode/Infrastructure/FFmpeg/` |
| U8 | `php scripts/test.php run unit tests/Unit/Transcode/ tests/Unit/Media/` |
| U9 | GitHub's `ffmpeg.yaml` run for the push head; `php scripts/build-application.php --buildx --target ci`; the gate and the disc list on its binary; `BAANDER_TEST_IMAGE=… php scripts/test.php run unit tests/Unit/Transcode/Infrastructure/FFmpeg`; `php vendor/bin/phpunit --configuration phpunit-tooling.xml.dist` (`ImageCatalogTest`, `ToolingSourcePolicyTest`); `measure.sh` on the pin |
| U10 | `php scripts/test.php run unit tests/Unit/Media/`; `php scripts/test.php run functional` over the three rendition integration tests; the migration on a fresh database; `DatabaseNamingConventionTest` |
| U11 | `php scripts/test.php run unit tests/Unit/Media/`; the functional refusal test |
| U12, U13 | `php scripts/test.php run unit tests/Unit/Media/ tests/Unit/Transcode/`; U13's rendition test on the pinned image |
| U14 | `make docs` in the preview; `php scripts/test.php run unit tests/Unit/Docs/`; the prose-fix audit |
| PHP under `src/`, `tests/`, `migrations/` | `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'`, `composer check:imports`, `composer deptrac` |

## Definition of Done

- U1 to U14 have landed on `master` and been pushed to both remotes. Each passed its verification on the integrated tree, run by the lead or attributed to the worker that ran it, and its commit message names the checks and their results.
- The pinned image is GitHub's build of a push that contains U1 to U6, and `measure.sh` on it shows AE2, AE4, AE5 and AE6.
- Code, tests, comments and docblocks cite no plan ids; they state behaviour in plain words.
- No throwaway fixture, measurement output or abandoned approach remains outside `docker/ffmpeg/smoke-fixtures/` and the scripts in `tests/Fixtures/Audio/DecodingDefaults/`.
- `ce-simplify-code` ran after U6 and after U13, and `ce-code-review` over the whole feature; their justified findings are applied.
- `ce-compound` ran for each verified learning that qualifies, such as the timestamps of a decoder that trims its own delay, or a forced decoder that changes how FFmpeg parses a LOAS stream.
- Each Open Question has an answer, or the roadmap carries it.
- The commit that lands U14 removes this plan, and links to it become `git show <rev>:<path>`.

## Open Questions

The lead decided each question on 2026-12-17 under the owner's autonomy instruction, taking the plan's recommendation. The alternatives stay listed for the owner's review; a different answer reopens the units the question names.

- Q1. **What triggers the retry of a refused rendition?**
  - (a) The next request reopens it; a request waits on at most one attempt (KTD9).
  - (b) Only a setting change or an operator's reset reopens it.
  - (c) The next request after a cool-down.

  Recommendation: (a). Admission already joins concurrent requests to one attempt, and a cool-down needs a clock that nothing measures yet.

  **Decided (lead, 2026-12-17, autonomy instruction): (a).** Open for the owner's review: (b), (c).
- Q2. **What becomes of the encoder's `AAC_MODE_7_1_FRONT_CENTER` once configuration 7 decodes as `7.1`?**
  - (a) Keep the mode and document that decoders name its second pair SL SR. FFmpeg's decoder already does so in n8.1 and n9.0.
  - (b) Rename it to a 7.1 mode that takes the side pair as its input. This changes the Node binding's `7.1-front` value, an API that `ui/electron` sees.
  - (c) Write the front-centre layout through a PCE and keep configuration 7 out of the encoder, as FFmpeg 9's encoder writes `7.1` as configuration 12.

  Recommendation: (a) for now. No Bånder delivery path encodes 8 channels: the profiles stop at 6, and `libbacenc` takes 1, 2 or 6 channels.

  **Decided (lead, 2026-12-17, autonomy instruction): (a).** No encoder mode changes. Open for the owner's review: (b), (c).
- Q3. **How should `fdk_aac` stop folding 7 and 8 channels to 5.1?**
  - (a) Backport FFmpeg's six `libfdk-aacdec.c` commits as a Bånder patch to n8.1 (KTD12).
  - (b) Move the image to FFmpeg 9.
  - (c) Record the fold as a limit of FFmpeg 8.1 until an upgrade.

  Recommendation: (a). The commits touch one file and apply cleanly in order; Bånder already patches FFmpeg; a major upgrade changes behaviour well beyond this item.

  **Decided (lead, 2026-12-17, autonomy instruction): (a).** Open for the owner's review: (b), (c).
- Q4. **How should an `aac_latm` source decode under `fdk_aac`?**
  - (a) Through FFmpeg's `aac_latm`, as today, with the operator guide saying so.
  - (b) Through a new fdk-aac LATM decoder in Bånder's patch; fdk-aac reads LOAS itself.
  - (c) Refuse it.

  Recommendation: (a). The `fdk_aac` setting exists as an alternative for AAC. A library holds LATM only in a WAVE, AVI or ASF file with format tag 0x1602, which is rare. And (b) adds a third-party wrapper Bånder would maintain alone.

  **Decided (lead, 2026-12-17, autonomy instruction): (a).** Open for the owner's review: (b), (c).
- Q5. **Should `libfdk_aac` name configuration 7 `7.1`, as `libbac` and FFmpeg's decoder do?** The owner's decision named configuration 7 `7.1` for `libbac`; this question extends it to the image's fdk-aac decoder (KTD12).
  - (a) Yes: Bånder's patch puts configuration 7's coded channels on `7.1`'s speakers, as a recorded deviation from upstream.
  - (b) No: keep fdk-aac's ISO reading, and stop keying the stereo `pan` on the probe under `fdk_aac`, so that FFmpeg downmixes from the frames' labels.
  - (c) No: keep the ISO reading and record that a configuration-7 source loses its side pair in stereo under `fdk_aac`.

  Recommendation: (a). One name per stream across all three settings keeps the probe and the decoded frames in agreement, which the downmix (KTD10) relies on, and the change is a swap of two channel pairs in a configuration-7 stream's PCM, in a patch Bånder already carries. (b) splits the downmix rule by implementation, and (c) ships a known loss.

  **Decided (lead, 2026-12-17, autonomy instruction): (a).** Open for the owner's review: (b), (c).
