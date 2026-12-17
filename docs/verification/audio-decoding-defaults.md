# Audio decoding defaults, measured 2026-12-17

The owner asked on 2026-12-16 for a proposal, with test files, on three defaults that a
code review left for a decision on 2026-11-07, in the roadmap entry that recorded the bAAC
transcoder delivery (`git show 0f3a2aee7:ROADMAP.md`, line 239):

1. which decoder runs when ffprobe cannot name the codec of a source;
2. which channel layout Bånder Audio Core's FFmpeg decoder (`libbac`) gives 7- and
   8-channel output when the container names none;
3. whether that decoder trims and drains the delay of its MPEG Surround decoder.

This record measures what happens today, lists the options for each default with their
costs, and recommends one. No product code changed. Every file was generated from
synthetic signals; nothing came from a media library.

In short: refuse a source whose codec a second probe still cannot name; have the decoder
report the layout its bitstream defines and stop deferring to the layout FFmpeg guesses
from the channel count; and trim the surround delay when a decoder starts or is flushed
and drain it at the end of the stream.

The owner chose the three recommended options on 2026-12-17: D for an unnamed codec, D
for 7 and 8 channels, and E for the MPEG Surround delay.

## Conditions

| Item | Value |
| --- | --- |
| FFmpeg | 8.1 from the development worker image built on 2026-12-17 (image `sha256:9cc5216958e6`), with the `libbac`, `aac` (FFmpeg's built-in decoder) and `libfdk_aac` decoders. Every run used `-threads 1` in a container limited to one CPU. |
| Bånder Audio Core | Built from `master` at `ee35f5c32` (`cmake -DCMAKE_BUILD_TYPE=Release -DBAC_AAC_BUILD_TESTS=OFF`, target `mps-enc`, which builds `libbac.a` with it) for the encoder, `mps-enc` and the frame-by-frame decodes of `bac-tool`. On both surround streams, `bac-tool` without trim or drain wrote the same bytes as FFmpeg with the image's `libbac`. |
| Files | Written by [generate.sh](../../tests/Fixtures/Audio/DecodingDefaults/generate.sh) and measured by [measure.sh](../../tests/Fixtures/Audio/DecodingDefaults/measure.sh) in the same folder (see [Files and commands](#files-and-commands)). |

Layout test signals give each source channel its own sine and level: 250, 330, 440, 60,
550, 660, 770 and 880 Hz at peaks from 0.5 down in 3 dB steps, in the source layout's
channel order. A decoded channel is identified by which of those tones it carries and at
what level relative to the source; a channel name in the tables below is the source
channel found there.

## 1. A source ffprobe cannot name

### Current behaviour

Three Transcode paths decode a source for delivery, and only one asks ffprobe for the
codec before it picks a decoder.

- `AudioRenditionExecutor::probeSourceAudioCodec` runs
  `ffprobe -select_streams a:0 -show_entries stream=codec_name -of json`. It forces the
  selected decoder (`-c:a:0 libbac`, `libfdk_aac` or `aac`) only when the answer is
  `aac`. When ffprobe exits with an error or prints no `codec_name`, it logs "Audio
  rendition source codec unknown; decoding with FFmpeg's default decoder" and lets FFmpeg
  choose.
- The stream path (`TranscodeSessionSubscriber`) fails the session when its probe fails
  ("Video probe helper failed"). A stream without `codec_name` gets the codec `unknown`
  from `AudioStreamInfo`, so `SegmentEncoder::buildStreamArgs` forces no decoder.
- The offline download path (`DownloadAudioCommand`) never forces a decoder: an AAC
  source there always decodes through FFmpeg's built-in decoder, whatever the setting.

The question therefore concerns the rendition path. Its probe fails in two ways, which
behave differently:

- **ffprobe exits 0 without `codec_name`.** FFmpeg knows the container but not the codec.
  The same binary then has no default decoder either.
- **ffprobe exits with an error** (its 60-second timeout, an I/O error, a killed process).
  The file may be ordinary AAC. FFmpeg's default decoder for AAC is its built-in `aac`,
  not the selected implementation.

The rendition's cache key (`AudioRenditionInput::key`) does not include the AAC
implementation, so a rendition completed through the default decoder is served from then
on. A failed rendition is encoded again when the AAC implementation setting changes
(`AudioRenditionCache::retryUnderCurrentAacImplementation`); no other path that clears a
failed rendition was traced.

### Measurements

| File | ffprobe `codec_name` | Default decoder | `libbac` forced |
| --- | --- | --- | --- |
| `aac-in-wav-tag-1601.wav`: ADTS AAC in a WAVE file with format tag 0x1601 | absent | exit 234, "Decoding requested, but no decoder found for: none" | exit 0, 2 channels, all 97,280 samples |
| `tone.mp2`: MPEG audio layer II | `mp2` | exit 0, stereo, 96,768 samples | exit 69, 84 × "Unable to decode frame: damaged frame" |
| `mps-525.loas`: AAC-LC with MPEG Surround in LOAS | `aac_latm` | exit 0, stereo (the core) | exit 0, 6 channels of silence (peak −inf dB), 39,630 samples where FFmpeg's decoder gives 146,432 |
| `mps-525.aac`: the same access units in ADTS | `aac` | exit 0, stereo (the core) | exit 0, 5.1 |

The last row is what an AAC source loses when the probe fails and the default decoder
runs: FFmpeg's decoder skips the MPEG Surround payload and returns the two core channels,
where the selected `libbac` returns 5.1. ffprobe itself reports that file as stereo,
because it decodes with FFmpeg's decoder.

The LOAS row shows why forcing the selected decoder is no safe default: FFmpeg's LOAS
demuxer hands over packets that `libbac` does not take as frames, and the decode exits
0 with silence. The rendition path's `=== 'aac'` test keeps `aac_latm` sources away from
`libbac` today, which is correct for the wrapper as it stands; those sources never get
the selected implementation.

### Options

| Option | Correctness | Compatibility |
| --- | --- | --- |
| A. Keep: warn and let FFmpeg choose (today) | An AAC source decodes through FFmpeg's decoder after a failed probe, and the cache keeps that result: 2 channels instead of 5.1 for MPEG Surround, other channel labels for 7 and 8 channels (section 2). | No new failures. A source FFmpeg cannot name fails anyway, with FFmpeg's message. |
| B. Force the selected decoder whenever the codec is unknown | Rescues AAC behind an unknown tag. | A non-AAC source after a failed probe fails (exit 69 for MP2); LATM decodes to silence with exit 0. |
| C. Refuse: fail the rendition with a message that names the probe failure | No rendition is made through a decoder the setting did not select. | A probe error fails the rendition even when FFmpeg could decode the source, a non-AAC source included, for which the default decoder is the right one. Today a failed rendition stays failed for that key until the setting changes. |
| D. Probe once more, then refuse (C) | As C. | As C for a probe error that persists, such as the timeout; a transient error passes. |
| E. Let FFmpeg choose but record the decoder that ran | The record is accurate; the output still depends on the probe's luck. | As A. |

### Recommendation

D. A rendition is cached under a key that ignores the decoder, so a fallback today
silently makes permanent a decode the operator did not choose, and for MPEG Surround one
with fewer channels. A probe error is the only case in which A produces output that C
would not, and a second probe absorbs the transient ones. A probe error that persists
fails under D even when FFmpeg could decode the source; for a non-AAC source that refusal
costs a rendition the default decoder would have made correctly. The unknown-tag case
fails under every option except B; under D it fails with Bånder's message instead of
FFmpeg's. If the owner wants a refused rendition retried without a setting change, the
refusal should leave the rendition retryable instead of recording it as failed under the
implementation.

## 2. Seven and eight channels without container metadata

### Current behaviour

`bac_set_layout` in [libbacdec.c](../../docker/ffmpeg/bac/libavcodec/libbacdec.c) names
layouts for one to six channels. For 7 and 8 channels it keeps the layout already on the
codec context when that layout has the same channel count and a known order; otherwise it
reports an unspecified order.

The containers measured give only a channel count. ADTS (channel configuration 7, or 0
with a program config element, PCE), MP4 and Matroska behaved alike: forced to `libbac`,
FFmpeg printed "Guessed Channel Layout: 6.1" for every 7-channel file and "7.1" for every
8-channel file, and `libbac` kept that guess. The guess is FFmpeg's default layout for the
count (`av_channel_layout_default`). With `-guess_layout_max 0`, which turns the guess
off, `libbac` reported an unspecified order of 7 channels for the 6.1 file in all three
containers and of 8 for the top-front file. The review's "unless the container gives one"
did not apply to any container tested.

The decoder knows more than it reports. Bånder Audio Core emits its channels in FFmpeg's
native order (`include/channel_map.h`), so each layout it decodes is one of FFmpeg's named
layouts:

| Stream layout | Channels as emitted | FFmpeg name |
| --- | --- | --- |
| 6.1: C, L R, Ls Rs, Cs, LFE (configuration 11 or a PCE) | FL FR FC LFE BL BR BC | `6.1(back)` |
| 7.0: C, L R, Ls Rs, Lrs Rrs (a PCE) | FL FR FC BL BR SL SR | `7.0` |
| 7.1 back (configuration 12) and the rear-surround PCE | FL FR FC LFE BL BR SL SR | `7.1` |
| 7.1 with a second front pair (a PCE) | FL FR FC LFE BL BR FLC FRC | `7.1(wide)` |
| 7.1 top front (configuration 14) | FL FR FC LFE BL BR TFL TFR | `5.1.2(back)` |
| Configuration 7 | FL FR FC LFE BL BR, then the second front pair | `7.1` as FFmpeg names it, `7.1(wide)` as `channel_map.cpp` names it |

### Measurements

ADTS has three bits for the channel configuration and cannot signal configurations 11, 12
and 14, so Bånder Audio Core's encoder writes a PCE for them. Every file below has
configuration 0 (a PCE) in its ADTS header except the two configuration-7 files. Each file
decoded through the three decoders. "Right" means every source channel landed in the
channel its label names.

| File (written by) | `libbac` today | FFmpeg `aac` | `libfdk_aac` |
| --- | --- | --- | --- |
| `bac-6.1.aac` (Bånder, PCE) | `6.1`: BL labelled BC, BR labelled SL, BC labelled SR | `6.1(back)`, right | 5.1: BL, BR and BC mixed into the back pair at −3 dB each |
| `ffmpeg-6.1back.aac` (FFmpeg, PCE) | `6.1`, the same three wrong | unspecified, order right | fails, no output ("aacDecoder_DecodeFrame() failed: 5") |
| `ffmpeg-7.0.aac` (FFmpeg, PCE) | `6.1`: BL labelled LFE, BR labelled BC | unspecified, order right | fails, as above |
| `bac-7.1-back.aac` (Bånder, PCE) | `7.1`, right | `7.1`, right | 5.1: BL BR and SL SR mixed into the back pair at −3 dB each |
| `bac-7.1-rear-surround.aac` (Bånder, PCE) | `7.1`, right | unspecified, in element order: FC FL FR SL SR BL BR LFE | fails, no output ("failed: 4004" on every frame) |
| `bac-7.1-top-front.aac` (Bånder, configuration 0 with the height extension) | `7.1`: TFL TFR labelled SL SR | `7.1(wide)`: TFL TFR in FL FR, FL FR in FLC FRC | 5.1: FL FR and TFL TFR mixed into FL FR at −3 dB each |
| `ffmpeg-7.1wide.aac` (FFmpeg, PCE) | `7.1`: FLC FRC labelled SL SR | unspecified, order right | fails, no output ("failed: 5") |
| `bac-7.1-front-centre.aac` (Bånder, configuration 7) | `7.1`: FLC FRC labelled SL SR | `7.1`: the same | 5.1: FLC FRC in FL FR at 0 dB, FL FR at −3 dB in FL FR and FC |
| `ffmpeg-7.1.aac` (FFmpeg, configuration 7) | `7.1`, right | `7.1`, right | 5.1: SL SR in FL FR at 0 dB, FL FR at −3 dB in FL FR and FC |

FFmpeg's built-in decoder replaces the guessed layout with its own on every frame, and
reports an unspecified order where it has no name. `libbac` keeps the guess even where it
contradicts the stream. Its own 6.1 stream is mislabelled by `libbac` and labelled
correctly by FFmpeg's decoder.

Configuration 7 has three readings. FFmpeg writes its `7.1` input (side pair SL SR) as
configuration 7 and reads it back as `7.1`. Bånder Audio Core's encoder writes its
front-centre mode as configuration 7 with the FLC FRC pair second, and its decoder reads
configuration 7 like FFmpeg ("Configuration 7 as FFmpeg decodes it" in
`channel_map.cpp`), calling that second pair FLC FRC. The fdk-aac decoder reads the
table of ISO/IEC 14496-3 instead: the first pair after the centre is the centre-front
pair. On both configuration-7 files it put the second pair on FL FR at full level and
folded the first into FL, FR and FC.

### What the streaming filters do with these labels

The stereo profiles downmix 8 channels with the `pan` filter of
`AudioProcessingRules::downmixFilter`, which names FC, FL, SL, BL and LFE (and their
right-hand partners), and 7 channels with `aformat=channel_layouts=stereo` after the
dialogue equalizer. The 5.1 profile converts with `aformat=channel_layouts=5.1(side)`.

| Decode and filter | Left output | Right output |
| --- | --- | --- |
| `bac-6.1.aac`, `libbac`, stereo | FL, FC −2.9, BL −5.8, BR −2.6 | FR, FC −2.9, BL −5.8, BC −2.5 |
| `bac-6.1.aac`, FFmpeg `aac`, stereo | FL, FC −2.9, BL −2.8, BC −5.5 | FR, FC −2.9, BR −2.6, BC −5.5 |
| `ffmpeg-7.0.aac`, `libbac`, stereo | FL, FC −2.9, BR −5.9, SL −2.7 | FR, FC −2.9, BR −5.9, SR −2.5; BL in neither |
| `ffmpeg-7.0.aac`, FFmpeg `aac`, stereo | FL, FC −3.0, BR −6.1, SL −3.1 | FR, FC −3.0, BR −6.1, SR −3.0; BL in neither |
| `bac-7.1-top-front.aac`, `libbac`, `pan` | FL −11.6, FC −11.5, LFE −22.6, BL −14.4, TFL −14.2 | the mirror |
| `bac-7.1-top-front.aac`, FFmpeg `aac`, `pan` | FC −11.5, LFE −22.6, BL −14.4, TFL −11.2; FL in neither | the mirror |
| `bac-7.1-rear-surround.aac`, FFmpeg `aac`, `pan` | FR −11.6, FC −11.5, SL −22.1, SR −14.0 | FL −11.6, FR −11.6, BL −14.4, SL −22.1 |
| `ffmpeg-7.1wide.aac`, `libbac`, `pan` | FL −11.6, FC −11.5, LFE −22.6, BL −14.4, FLC −14.2 | the mirror |
| `ffmpeg-7.1wide.aac`, FFmpeg `aac`, `pan` | FL −11.6, FC −11.5, LFE −22.6, BL −14.4; FLC in neither | the mirror |

Levels are in dB against each source channel. The `pan` coefficients alone give −11.7,
−14.7 and −22.6 dB; the dialogue equalizer after them lifts the higher tones by up to
0.7 dB. With `libbac`'s 6.1 label the right back channel reaches only the left output and
the back centre only the right; in 5.1 output the same file put BR in SL at full level and
BC in SR. With the guessed 6.1 on a 7.0 stream, the back-left channel is labelled LFE and
drops out of the stereo mix. An unspecified order does not protect the mix: FFmpeg's
decoder gets the 7.0 order right, and the stereo conversion still treats the channels as
6.1 and drops BL.

The 8-channel `pan` drops a pair it does not name. Relabelled `7.1(wide)` and
`5.1.2(back)`, the front-centre and top-front pairs disappeared from its output; today
they survive only because `libbac` mislabels them as SL and SR. FFmpeg's own downmix
(`aformat=channel_layouts=stereo`) kept TFL and TFR at −3 dB.

### Options

| Option | Correctness | Cost |
| --- | --- | --- |
| A. Keep: the count's default layout in FFmpeg's command line, unspecified elsewhere | 6.1 and 7.0 are always mislabelled; top-front and front-centre pairs land on the side speakers. | None. |
| B. The wrapper assumes by count and overrides the guess: 7 → `6.1(back)`, 8 → `7.1` | Fixes 6.1, the only 7-channel layout Bånder Audio Core's encoder writes and the one FFmpeg's encoder writes for 6.1 input. 7.0, top front and front centre stay wrong. | A wrapper change and an FFmpeg image rebuild. |
| C. As B, with 8 channels named from `aac_decoder_channel_mode` | Adds top front (`5.1.2(back)`) and the front-centre PCE (`7.1(wide)`). 7.0 stays wrong: the channel mode covers 8 channels only. Configuration 7 and the front-centre PCE share a mode, so they get one name. | As B. |
| D. The core reports each output channel's speaker, and the wrapper builds the exact layout and always overrides the guess | Right for every layout the decoder can place; an element it cannot place gets an unknown speaker, as FFmpeg's custom order allows. | A public API addition (the core already holds `slot_speaker` in `AacLayout`), the wrapper, tests and an image rebuild. |

Every option other than A changes the input of Bånder's 8-channel downmix. The `pan` of
`downmixFilter` must then be used only for `7.1`, with FFmpeg's downmix or a matching
`pan` for the other layouts, or the front-centre and top-front pairs drop out of stereo
output.

### Recommendation

D, with configuration 7 named as FFmpeg names it (`7.1`), and the 8-channel downmix keyed
on the layout instead of the count. The decoder then labels its output from the stream,
as FFmpeg's own decoder does, and the same file reaches the same speakers whichever of the
two runs. Naming configuration 7 `7.1` renames the pair `channel_map.cpp` calls FLC FRC;
no channel moves. It matches FFmpeg's encoder, which writes `7.1` input as configuration 7.
Its cost is that a configuration-7 stream written to the standard's table, as fdk-aac
reads it, keeps its centre-front pair on FL FR under both FFmpeg decoders, as it does
today. C is the smaller first step if the API addition waits; it leaves only 7.0
mislabelled.

## 3. MPEG Surround decoder delay

### Current behaviour

The core reports the delay its surround decoder adds beyond the stream's priming through
`aac_decoder_delay` and drains it with `aac_decoder_flush`
([README, Decoder](../../packages/baander-audio-core/docs/README.md#decoder)): 1,521
samples for AAC-LC with MPEG Surround (560 of input alignment, 384 of hybrid delay and 577
of QMF synthesis), 960 behind an SBR core (by construction: no stream carries that
combination), 256 for AAC-ELD v2, plus 64 per QMF slot a spatial frame gathers beyond the
core frame. Every other profile adds 0 while the limiter is off, as it is in the wrapper.

The wrapper uses neither call. It does not declare `AV_CODEC_CAP_DELAY`, returns at once
on the empty packet that ends a stream, and its flush callback (`bac_decode_flush`, run on
every seek) clears the decoder's history, which restarts the surround decoder's delay line.

FFmpeg's fdk-aac wrapper (`libavcodec/libfdk-aacdec.c` at `n8.1`) is the precedent: it
reads the decoder's `outputDelay` once, drops that many samples from the start, declares
`AV_CODEC_CAP_DELAY` (with fdk-aac 2.5.10 or later) and drains the delay at the end with
`AACDEC_FLUSH`. Its flush callback does not re-arm the trim, so after a seek its output
carries the delay again.

### Measurements

`pcm/mps-5.1.f32` is a 3-second, 48 kHz 5.1 signal: a quiet tone per channel and a
256-sample 2 kHz burst at 0.5 s and at 2.95 s in every channel but the LFE. `mps-enc`
coded it as AAC-LC with MPEG Surround, tree 525 over a stereo core and tree 5151 over a
mono core, 143 access units each, and `bac-tool loas-to-adts` rewrapped the units in ADTS.
The offset is where a burst lands in the decode against where it sits in the source.

| Decode of `mps-525.aac` | Channels | Samples | First burst | Second burst |
| --- | --- | --- | --- | --- |
| FFmpeg, `aac` (core only) | 2 | 146,432 | +3,969 | +3,987 |
| FFmpeg, `libbac` | 6 | 146,432 | +5,490 | absent |
| `bac-tool decode`, no trim, no drain | 6 | 146,432 | +5,490 | absent |
| `bac-tool decode`, drain only | 6 | 147,953 | +5,490 | +5,508 |
| `bac-tool decode`, trim only | 6 | 144,911 | +3,969 | absent |
| `bac-tool decode`, trim and drain | 6 | 146,432 | +3,969 | +3,987 |

The mono-core `mps-5151.aac` gave the same picture: +3,969 and +3,988 through FFmpeg's
decoder; +5,501 through `libbac`, with the second burst absent; +3,980 and +3,979 through
`bac-tool decode` with trim and drain. `bac-tool` reported the same delay of 1,521
samples for both trees. The first 5151 burst lands 11 samples later than the 525 one,
trimmed or not, and the trimmed second burst 8 samples earlier. Both differences are
smaller than the 18 samples between the two bursts of the core decode, whose delay is
fixed.

The 3,969 samples by which the core decodes trail the source are the stream's own
priming. ADTS carries no edit list, so nothing removes them here; in MP4 the edit list
does. The further 1,521 samples (31.7 ms at 48 kHz) are the surround decoder's. For both
trees, `bac-tool decode` without trim or drain wrote the same bytes as FFmpeg with
`libbac`. Untrimmed, a 5.1 programme plays 31.7 ms late against its video and starts a
music track with 31.7 ms more silence than the core decoders give; undrained, the last
1,521 samples of the programme are lost, here with the second burst in them.

### Options

| Option | Effect |
| --- | --- |
| A. Neither (today) | 31.7 ms late; the last 31.7 ms lost. |
| B. Drain only | Nothing lost; the output is 1,521 samples longer and stays late. |
| C. Trim only | On time; the last 31.7 ms lost. |
| D. Trim at the start, drain at the end (FFmpeg's fdk-aac wrapper) | On time and whole for every new decoder. After a seek inside one decoder (`avcodec_flush_buffers`, as a player does), 31.7 ms late again. |
| E. As D, and trim again after every flush | As D, and on time after a seek inside one decoder too. |

### Recommendation

E. Bånder starts a new FFmpeg process for each stream generation and puts the seek on
the input (`SourceInputClauses::open`), so every decode it runs starts with a fresh
decoder, and D alone would keep them on time. E adds the trim after a flush because
`aac_decoder_clear_history` makes a flushed decoder start over like a fresh one; with the
trim, a seek inside one decoder gives the same output as a new process started at that
point. The delay is 0 for every profile without MPEG Surround while the limiter is off,
so neither D nor E changes other streams. One case stays open: a stream whose surround
payload appears only after its start raises the delay mid-stream, and trimming there would
cut audio, so the wrapper should trim only at a start or after a flush.

## Files and commands

The test files are generated, not committed. The scripts live in
[tests/Fixtures/Audio/DecodingDefaults](../../tests/Fixtures/Audio/DecodingDefaults/):

- `generate.sh` writes every file into a new directory outside the repository. It needs
  `BAC_BUILD`, a CMake build of `packages/baander-audio-core` with `libbac.a` and
  `mps-enc`, an `FFMPEG` with FFmpeg's `aac` and `mp2` encoders, a C++17 compiler (`CXX`,
  default `c++`) and PHP 8.5. It compiles `bac-tool.cpp` against `libbac.a`.
- `measure.sh` decodes those files with the `FFMPEG` and `FFPROBE` of the project's image
  and prints the figures above. The access-unit counts and encoder delays are in the
  `generation.log` that `generate.sh` writes.
- `signals.php` writes the surround source and the WAVE file with the unknown tag, and
  measures channel contents and burst positions (plain PHP, no Composer packages).
- `bac-tool.cpp` encodes with Bånder Audio Core in a given channel mode, rewraps LOAS
  access units in ADTS, and decodes frame by frame with or without trim and drain.

The commands below run from the repository root. `image` names a worker image, which
carries the project's FFmpeg build: the development worker that `make preview-up` builds
(`docker image ls baander-development-worker`), or one built with
`php scripts/build-application.php --target worker --tag baander-worker:local`. The
wrappers mount `dir` at its own path, because the scripts hand FFmpeg paths inside it.

```sh
dir=/tmp/decoding-defaults   # a new directory outside the repository
image=baander-worker:local
mkdir "$dir" "$dir/bin"
cmake -S packages/baander-audio-core -B "$dir/build" -DCMAKE_BUILD_TYPE=Release -DBAC_AAC_BUILD_TESTS=OFF
cmake --build "$dir/build" --target mps-enc
for tool in ffmpeg ffprobe; do
    printf '#!/bin/sh\nexec docker run --rm -i --network none --cpus 1 -u %s -v %s:%s -w "$PWD" --entrypoint %s %s "$@"\n' \
        "$(id -u):$(id -g)" "$dir" "$dir" "$tool" "$image" > "$dir/bin/$tool"
    chmod +x "$dir/bin/$tool"
done
BAC_BUILD="$dir/build" FFMPEG="$dir/bin/ffmpeg" tests/Fixtures/Audio/DecodingDefaults/generate.sh "$dir/files"
FFMPEG="$dir/bin/ffmpeg" FFPROBE="$dir/bin/ffprobe" tests/Fixtures/Audio/DecodingDefaults/measure.sh "$dir/files"
```

The 7- and 8-channel files are 168 to 195 kB each (2.0 MB together), the surround streams
48 to 60 kB, the WAVE file 33 kB and the MP2 file 48 kB; the media total 2.3 MB. The
sources in `pcm/` (38 MB) are inputs to the encoders and need not be kept. If the owner
accepts the recommendations, the tests of the implementation need only a few of these
files, and a half-second version of each would be about a sixth of its size.

## Not verified

- The `libbac` in the image was compared with the worktree's build only through the two
  surround decodes, which matched byte for byte.
- No Bånder process ran: the rendition worker and the stream session were not started.
  The filter chains above were copied from `AudioProcessingRules` and `SegmentEncoder` by
  hand.
- The probe timeout and other transient probe failures were not reproduced; the default
  decoder's result for them is the `mps-525.aac` row of section 1.
- A seek through FFmpeg on a surround stream was not measured; that the delay returns after
  a flush follows from `aac_decoder_clear_history` and the fdk-aac wrapper's source.
- Whether the 11 samples by which the first 5151 burst trails the 525 one come from the
  burst detector or from the decoder was not traced. The 1,521 samples for 5151 are
  `aac_decoder_delay`'s figure, not one measured from the bursts.
- HE-AAC with MPEG Surround (960 samples) and AAC-ELD v2 (256) were not decoded here.
- 7.0 was written only by FFmpeg's encoder; Bånder Audio Core's encoder takes 7 channels
  as 6.1 only. A configuration-7 stream from Apple's encoder was not tried.
- The fdk-aac decoder in this build folded every 8-channel stream it decoded to 5.1 and
  failed on several PCE streams; the cause was not investigated.
- Containers that do carry a speaker layout (a QuickTime `chan` atom) were not tested.
- The command block ran with the development worker image; a worker image built with
  `build-application.php` was not tried.
