---
title: One Sound Chain for All Native Clients - Plan
type: feat
date: 2026-12-29
topic: shared-sound-chain
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# One Sound Chain for All Native Clients - Plan

## Goal Capsule

- **Objective:** The equalizer, compressor, stereo width, crossfeed and normalisation of a member sound the same in every native client, because the same code computes them. In the desktop app every change of the sound is heard without a click.
- **Means:** The sound chain that the Android app has moves into the client core (KTD1, KTD2). The desktop app's FFmpeg gets one small filter that hands its samples to the app, which runs that chain (KTD3 to KTD5).
- **Product authority:** The owner, who asked on 2026-12-23 for the desktop app to use Bånder Audio Core properly, and on 2026-12-29 approved one shared sound chain in place of the FFmpeg filters that KTD21 of the [10-foot mode plan](2026-12-17-1919-feat-qt-client-10-foot-mode-plan.md) had settled.
- **Execution profile:** Units land as local commits on `shared-sound-chain`, cut from `master` at `e5ea47a7c`. `master` fast-forwards to the verified result and is pushed to `origin` and `baander-github`.
- **Stop conditions:** mpv does not run the filter as KTD4 and KTD5 need, or processed music through the new chain is measurably worse than today (level, gaps, clicks, peaks above the limit). Then the FFmpeg filters stay and the report says why.
- **Open blockers:** None.

---

## Product Contract

### Summary

Android processes sound with `SoundChain`, which has Audio Core's limiter, keeps surround sound and fades between two settings. The desktop app builds a graph of FFmpeg's `volume`, `biquad`, `acompressor`, `pan` and `alimiter` instead. Both read the same stages from the client core, and still differ. After this work both run one chain.

### Problem Frame

- `acompressor` has another curve than the browser's compressor and allows a knee of 18 dB at most. The desktop app fits its settings as closely as it can (`ffmpeg_compressor.cpp`), and three songs still came out 0.3 to 0.5 LUFS away from the browser.
- `pan` mixes surround sound down to stereo as soon as width or crossfeed is on. Android keeps the channels.
- A changed gain or band goes to the running graph as a command. A step that is switched on or off, or moved, replaces the graph, which clicks.
- Each song gets a new graph with empty filters. `alimiter` runs without its `latency` option, so its output is about 5 ms late and the last 5 ms of a song are lost. Between two songs that belong together this leaves a gap.
- mpv builds the graph of the next song from the property of the song before it. Its own normalisation follows only when mpv reports that the song has begun.

### Requirements

- R1. Android and the desktop app compute a member's sound with the same code from the same stages.
- R2. The code is in the client core, reachable from C++ and from the C interface, so that the planned apps for Apple's systems and Windows can use it.
- R3. In the desktop app no change of the sound clicks or interrupts the music while it plays processed. Going to and from the bit-perfect mode reopens the output, as today.
- R4. Processed music keeps its length and its position. A song has as many samples after the chain as before it, and two songs without a gap between them stay so, with the limiter and without.
- R5. Each song begins with its own sound, its normalisation included.
- R6. Surround sound keeps its channels in the desktop app.
- R7. The bit-perfect mode runs no filter, and its indicator answers as today (KTD22 of the 10-foot mode plan).
- R8. A later change of the chain needs no new build of FFmpeg or mpv.
- R9. The equalizer page still shows what the engine does to the sound, and the spectrum, levels and stereo image still work.
- R10. Android's sound does not change, apart from R4.

### Scope Boundaries

- The web app keeps the browser's own nodes.
- Films in the desktop app have no sound processing today and get none here.
- The analysis for the spectrum and the levels keeps its FFmpeg filters.
- AAC decoding with `libbac`, the use of the true peak and the momentary loudness of the web app stay separate roadmap items.
- The server's FFmpeg image does not get the filter.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **`SoundChain` moves to `packages/baander-client-core/{include/baander/client,src}/media/sound_chain.{h,cpp}`** and takes `client::SoundStage`. It processes 16-bit integers and 32-bit floats, and computes in 64-bit floats as today. The channel on the other side of each one comes from the caller, because Android and FFmpeg order 6.1 and 4.0 differently. The C interface gets functions to create, change, feed, end and destroy a chain. Android calls the chain through its existing JNI functions. `limiter.cpp` moves in Audio Core's build from the decoder's sources to the common ones, and the Swift package lists it, so each client core links one copy.
- KTD2. **The chain has the same delay for all sounds: the 5 ms that the limiter looks ahead.** A sound without a limiter goes through a delay line. So the two sounds of a fade lie on each other, and the delay is known. The chain leaves out the first 5 ms of a song's output and gives them at its end, where a copy of the chain computes them from silence. The chain itself keeps its state, so the song that follows without a gap goes on with the same filters. The copy cannot know what the next song needs, so its limiter may end with another gain than the running one has at that point. The gain therefore moves from one to the other within the first 5 ms of the next song, and is never larger than a sample itself allows. This gives R4 to both clients.
- KTD3. **FFmpeg gets a filter that has no sound of its own.** `baander_sound` is a libavfilter filter in C with one option, `key`. For its stream it calls four functions that the app registers through an exported function: begin (key, sample rate, the stream's `AVChannelLayout`), process, end, close. The app derives the channel on the other side of each one from the layout, because FFmpeg has several orders for four and for seven channels. Without registered functions, or for a key that the app does not know, it passes the samples on unchanged. This was chosen over the whole chain inside FFmpeg: each change of the sound would then need new media builds on three systems, two of which can only be built on GitHub, and settings would travel as text commands. libmpv itself has no way to hand samples to the app. (session-settled: user-approved, 2026-12-29: one shared chain replaces the FFmpeg filters of the desktop app; that FFmpeg holds only the connection is this plan's choice.)
- KTD4. **Each playlist entry names its own sound.** `loadfile` takes options for one entry, and mpv hands them on to the entries of a playlist file when `playlist-inherit-options` is `yes`, which the player sets. The entry gets `af=@baander:lavfi=[baander_sound=key=N]`, with a number that is unique in the process. mpv opens the graph anew for each file, after a jump and after a change of format, and the filter asks for the sound of its key each time. The text of an entry never changes, so mpv keeps the running filter while the analysis comes and goes. When mpv has loaded an entry, the player writes its `af` once more as the mode and the spectrum need it now, because either may have changed since the entry was appended. The commands to running filters, the comparison of graphs and the renewal before a jump go away.
- KTD5. **The app keeps the sounds in one table with a lock.** `ui/qt/src/playback/sound_filter.{h,cpp}` holds the stages for each key and the chain of a stream that has ended. The player writes from its thread. The filter compares a counter for each block and takes the lock only when it changed, then lets the chain fade. mpv calls filters on its core thread, which works ahead of the output's buffer, so a short lock does no harm there. mpv closes the graph of a song before it opens the next one. A close after an end leaves the chain in the table, and the next begin of the same player with the same rate and channels takes it over (KTD2); any other begin drops it. A close without an end, as before a jump, destroys the chain.
- KTD6. **In the bit-perfect mode an entry names an empty `af`.** mpv restores at the end of a file only the options that the file's entry named. An entry without `af` would keep a filter that was written while an earlier one played. `exclusive_` decides the value when an entry is loaded. When the core switches the mode, the player rewrites `af` for the current entry, and the core plans the following songs anew, so that they are appended in the new mode.
- KTD7. **The core sends a changed sound to the following songs too.** Today it goes to the current one only, and a song that is already in the playlist begins with the old sound. A measurement that arrives after the song was appended does the same: `measured()` returns today for every song but the current one, so on a first listen the next song begins without its normalisation. Android already takes the sound of a following song.
- KTD8. **The filter is in the client's FFmpeg only.** The source and its patch are in `docker/ffmpeg/client/`, and `qt-media-build.sh` and `build-qt-media-native.py` apply them. The filter is LGPL code of FFmpeg's tree; the chain stays in the client. A prefix without the filter fails the configure step of the Qt client with the command that builds a new one.
- KTD9. **The limiter works on the loudest channel of each frame, and the chain applies its gain.** Audio Core's limiter takes at most eight channels and does not give its gain. Fed with one channel, the largest sample of each frame, it gives the gain for any number of channels, and KTD2 can shape it. The samples stay in 64-bit floats. The library's limiter does not change.

### Assumptions

- `filterGraph` of `MusicEngine` has no reader outside the app. It becomes `soundStages`, a line of text for each stage.
- The macOS build of the media prefix cannot run here, and GitHub had no runner for it in the last days. It is checked as far as the source allows, and the report says so.

### Sequencing

U1 and U2 do not depend on each other. U3 needs both. U4 closes the work.

---

## Implementation Units

### U1. The chain in the client core

- **Goal:** One chain with a constant, compensated delay, used by Android.
- **Requirements:** R1, R2, R4, R10; KTD1, KTD2, KTD7, KTD9.
- **Files:** `packages/baander-client-core/include/baander/client/media/sound_chain.h` (new), `src/media/sound_chain.cpp` (moved from `kotlin/src/main/cpp/`), `include/baander_client.h`, `src/c/`, `CMakeLists.txt`, `Package.swift`, `kotlin/src/main/cpp/{library.cpp,CMakeLists.txt}`, `kotlin/src/main/kotlin/app/baander/client/{SoundChain,Native}.kt`, `src/playback/music_playback.cpp`, `tests/media/sound_chain_test.cpp` (moved), `tests/c/interface_test.c`, `packages/baander-audio-core/{CMakeLists.txt,Package.swift}`, `ui/android/playback/src/main/kotlin/app/baander/playback/sound/SoundProcessor.kt` with its test.
- **Approach:** `process` returns how many frames it wrote, which is 5 ms less at the start of a stream. `end` writes the rest and prepares the chain for the stream that follows. The files keep `-O2` in debug builds, because an unoptimised chain is too slow to play.
- **Test Scenarios:**
  - The present scenarios of `sound_chain_test.cpp` hold, with the delay taken out.
  - Every sound, with a limiter and without, gives as many frames as it got, and a sound of nothing gives the same samples, for 16 bits and for floats.
  - A tone cut into two streams at any frame comes out as the uncut tone with an equalizer and a limiter that has nothing to do. With one that takes 6 dB from a tone of 50 Hz, the join has no step larger than the tone's own and no sample above the limit.
  - Switching the limiter on, off and between two gains during a tone leaves no step larger than the tone's own, and the level never drops during the fade.
  - Width and crossfeed exchange the right pairs in stereo, 4.0, quad, 5.1, 6.1 and 7.1 with the pairs that each platform gives. Twelve channels are filtered and limited too.
  - The same chain through the C interface gives the same samples; a chain without a channel or without a rate is refused.
  - The core sends a changed sound to the current and to the following songs, each with its own normalisation. The loudness of a following song arrives after it was appended, and the player gets its stages before the song starts.
  - Android: a song that follows without a gap continues the chain, a jump begins a new one, and the end of the queue writes the last 5 ms.
- **Verification:** the core's test suite, with the address and undefined-behaviour sanitizers as well; `check-includes.mjs`; Android's `:client` and `:playback` unit tests.

### U2. The filter in the client's FFmpeg

- **Goal:** A media prefix whose FFmpeg has `baander_sound` and exports its registration, on all three systems.
- **Requirements:** R6, R8; KTD3, KTD8.
- **Files:** `docker/ffmpeg/client/{af_baander_sound.c,baander_sound.h,README.md}` and `ffmpeg-8.1-baander-sound.patch` (new), `docker/ffmpeg/{Dockerfile,qt-media-build.sh,build-qt-media-native.py,qt-media-check.py}`, `ui/qt/cmake/{BaanderQtMedia.cmake,build-qt-media.sh,tst_qt_media_link.cpp}`, `THIRD_PARTY.md` if it lists the patches.
- **Approach:** The filter takes interleaved 32-bit floats and any channel layout. It hands on the number of frames that the app wrote and corrects the time of each block by the delay, so positions stay right. At the end of its input it asks for the rest before it reports the end. The header is installed as `libavfilter/baander_sound.h`. The library exports `avfilter_*` already, on Linux, macOS and Windows.
- **Test Scenarios:**
  - `ffmpeg -af baander_sound` without a registered app gives the samples it got.
  - The link test registers functions that hold back some frames, runs a graph and finds the same number of frames, continuous times and one end and one close for each begin.
  - A begin that refuses the key passes the samples on.
- **Verification:** the prefix built with `build-qt-media.sh` in a new directory, `qt-media-check`, the link test. Windows is verified by the "Qt Media Prefix" workflow after the push.

### U3. The desktop app plays through the chain

- **Goal:** Music in the desktop app is processed by the shared chain.
- **Requirements:** R1, R3 to R7, R9; KTD4 to KTD7.
- **Files:** `ui/qt/src/playback/sound_filter.{h,cpp}` (new), `mpv_music_player.{h,cpp}`, `mpv_player.{h,cpp}`, `media_backend.h`, `music_engine.{h,cpp}`, `radio_player.cpp` where it opens an entry, `CMakeLists.txt`; removed: `equalizer_chain.{h,cpp}`, `ffmpeg_compressor.{h,cpp}`; `ui/qt/qml/desktop/screens/EqualizerPage.qml`, `equalizer/EqualizerPlayback.qml`; tests in `ui/qt/tests/playback/` and `ui/qt/tests/qml/`; `packages/baander-client-core/src/playback/music_playback.cpp` for the new plan of the following songs (KTD6).
- **Test Scenarios:**
  - The samples that mpv writes to a file equal those of `SoundChain` fed with the decoded song, for each kind of stage and for all together.
  - Two songs cut from one piece join without a gap, a lost sample or a step while the equalizer and the normalisation are on.
  - Switching each step on and off, moving steps and dragging a band during a tone leaves no step in the output larger than the tone's own.
  - Two songs of different loudness each begin with their own gain, from the first sample on or within the fade.
  - A jump, a jump back over the end of a song, a crossfade and a station behind a playlist file keep the sound of their entry.
  - A 5.1 file with width on comes out with six channels.
  - The bit-perfect mode has no `af`, the indicator answers as today, and switching to processed sound and back also reaches the songs that were appended before. When processing goes on during one song and off during the next, the song after that has no filter.
  - Opening and closing the spectrum does not restart the sound filter, and an open spectrum goes on showing levels in the next song.
  - The equalizer page names the stages, and says so when there are none.
- **Verification:** the 180 Qt tests in the container, two of them with the real libmpv; the core's tests.

### U4. Measurement, documents, landing

- **Goal:** Evidence for the objective, documents that match, a current installation.
- **Requirements:** all.
- **Files:** `ui/qt/README.md`, `docs-book/part-2-developer-guide/development/client-core.md`, `packages/baander-client-core/README.md`, `docker/ffmpeg/bac/README.md` where it describes updates of FFmpeg, `CONCEPTS.md` (the entry "Sound chain"), `ROADMAP.md`, KTD21 in the 10-foot mode plan; this plan is removed.
- **Approach:** Render the three songs of the last measurement with the browser's nodes, the old filters and the new chain, and compare loudness and peaks. Measure the time that the chain takes for a minute of 48 kHz stereo and 7.1.
- **Verification:** an independent code review of the whole difference, with its justified findings applied; the static checks; the installed desktop app and its media libraries rebuilt and started; the GitHub runs "Build FFmpeg Image", "Qt Media Prefix", "Client core", "Android emulator" and "CI" named as started and checked at the next checkpoint.

---

## Verification Contract

- After U1: the core's tests with and without sanitizers, Android's unit tests.
- After U2: the prefix check and the link test against the new prefix.
- After U3: all Qt tests with the new prefix, and the core's tests.
- Before the push: the include and route checks, the checks of `docker/ffmpeg` that CI runs, and the tooling checks if a script changed. No backend file changes, so no complete backend run.

## Definition of Done

- R1 to R10 hold, with the evidence named above.
- `master` carries the work on both remotes, the roadmap names what is left of the Audio Core item, and the installed desktop app runs the revision with the new media libraries.

## Risks

- **mpv's thread calls into the app.** A chain that is closed while mpv still uses it would crash. The filter owns its chain from begin to close, and only an ended chain waits in the table (KTD5). Forgetting a key does not touch a running stream. The sanitizer run of the core's tests and a test that closes songs while they play look for it.
- **A media prefix and an app that do not match.** The configure step looks for the header, the link step for the exported function, and the package carries both libraries.
- **A long rebuild of the media libraries.** Audio Core's changed build file rebuilds the libraries before FFmpeg as well. It runs beside U1 and once on each system.
