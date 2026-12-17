---
title: The static FFmpeg build silently drops components the application uses
date: "2026-11-07"
last_updated: 2026-12-17
category: best-practices
module: FFmpeg image (docker/ffmpeg) and the application image that copies its binaries
problem_type: integration_issue
component: infrastructure
symptoms:
  - "A copy presentation fails with \"Copy source verification failed: Media helper failed.\" and no FFmpeg error text"
  - "ffmpeg opening a published manifest.mpd over HTTP fails with \"Invalid data found when processing input\""
  - "ffprobe -demuxers on the static build lists webm_dash_manifest but no dash demuxer"
  - "ffmpeg -filters lists hwupload_cuda but neither scale_cuda nor yadif_cuda, which the NVENC filter chain emits"
  - "ffmpeg -filters lists libvmaf, but the filter logs 'libvmaf WARNING no such built-in model: \"vmaf_v0.6.1\"'"
root_cause: config_error
resolution_type: config_change
severity: high
framework_version: ffmpeg 8.1 (markus-perl ffmpeg-build-script v1.59), libvmaf 3.2.1
related_components: [background_job, testing_framework]
tags: [ffmpeg, static-build, dash-demuxer, libxml2, cuda-filters, capability-gate, libvmaf, copy-presentation, libplacebo, vulkan, dlopen]
---

# The static FFmpeg build silently drops components the application uses

## Problem

The application image switched from Debian's FFmpeg package to the project's
static build in `docker/ffmpeg/Dockerfile`. That build lacked components Debian's
package carries and Bånder relies on: the DASH demuxer and the CUDA filters. The
image built and its smoke passed, and the gaps showed up only as integration
test failures that named neither component.

The libvmaf stage dropped its built-in models just as silently. FFmpeg linked
libvmaf 3.0.0 and listed the `libvmaf` filter, but the filter could load no
model, so the planned quality estimate for offline downloads, which scores
sample encodes with VMAF, would have had nothing to score with.

Libraries that FFmpeg opens with `dlopen` escape `ldd` altogether. The
`libplacebo` filter runs on a Vulkan device, and FFmpeg opens the Vulkan loader
only when a command creates one; the loader then opens Mesa's driver. A runtime
package list derived from `ldd` therefore leaves both out, and the gate's check
that the binary's shared objects resolve passes on an image without them.

## Symptoms

- `tests/Integration/VideoCopyPresentationTest.php` failed in both cases, video
  with AAC and video only, with outcomes `["accepted","ready","failed"]`. The job
  reason was `Copy source verification failed: Media helper failed.`
- `ProgressiveMediaPublicationTest` failed with
  `dash must decode growing video during publication`, and its log showed FFmpeg
  failing to open the manifest URL with `Invalid data found when processing input`.
- Both tests passed with the same branch code on the previous image, which ran
  Debian's FFmpeg 7.1.
- On the libvmaf 3.0.0 image, `libvmaf=model=version=vmaf_v0.6.1` logged
  `libvmaf WARNING no such built-in model: "vmaf_v0.6.1"`.
- In a local build of the FFmpeg image at commit 6cfffb451, with `libvulkan.so.1`
  deleted inside a throwaway container, `ldd /usr/local/bin/ffmpeg` reported no
  missing library and `ffmpeg -filters` still listed `libplacebo`, but
  `-init_hw_device vulkan=gate:llvmpipe` failed with
  `Unable to open the libvulkan library!`.

## What Didn't Work

- **Blaming the keyframe probe.** The copy path runs two ffprobe helpers through
  the same pool. The first suspect was the keyframe listing
  (`-skip_frame nokey -show_frames`), because it is the helper that decodes. Run
  by hand on a fixture of the same shape, it exited 0 with valid JSON.
- **Blaming the native execution daemon.** The daemon launches every media command
  with a fixed environment through `setsid`, `nice` and `choom`. An empty
  environment (`env -i`) changed nothing. Submitting both probes through a real
  daemon (`NativeExecutionFixture` in the CI image) also returned exit 0 for each.
- **Reading the error text.** There was none. The failing helper was the output
  probe in `TranscodeSessionSubscriber`, which probes the published `manifest.mpd`.
  That probe used `FFprobeArguments::video`, which passed `-v quiet`, so stderr
  was empty. `TranscodeProcessPool::readResult` then falls back to the generic
  `Media helper failed.`. The same message prefix in `TranscodeSessionSubscriber`
  covered both helpers, so the message did not say which one failed. This
  describes the code as of 2026-11-07; since commit 99b5178ba the probes pass
  `-v error`, and the copy job no longer uses that prefix.
- **Trusting the filter listing.** `ffmpeg -filters` lists `libvmaf` whenever FFmpeg
  links the library, models or not. The gate entry `filter libvmaf` passes on the
  libvmaf 3.0.0 image, which loads no model.
- **Enabling the models explicitly.** `-Dbuilt_in_models=true` is already the
  option's default in libvmaf's `meson_options.txt`. With xxd missing,
  `meson setup` still succeeds with the option `true`, because it looks for xxd
  with `required: false`, and the library comes out with an empty model table.

## Solution

1. **Find which helper fails.** Add the job's failure reason to the test's
   assertion message. The copy test now asserts with
   `json_encode([$outcomes, $job->getFailReason()])`. Then list what each probe
   reads. Only the output probe reads a DASH manifest.
2. **Compare the two builds component by component**, not by version. Each
   listing is a set of names, and a missing name the application uses is a
   finding:

   ```bash
   for k in demuxers muxers filters decoders bsfs; do
     ffmpeg -hide_banner -$k | awk 'NR>1 && $2 !~ /^=/ {print $2}' | LC_ALL=C sort -u > $k
   done
   # run once per image, then:
   LC_ALL=C comm -13 static.demuxers debian.demuxers   # in Debian, not in the static build
   ```

   Grep `src/` for each missing name. The DASH demuxer is used to probe
   published manifests. `scale_cuda` and `yadif_cuda` are used by the NVENC
   filter chain (`src/Transcode/Infrastructure/FFmpeg/VideoFilterBuilder.php:31`
   and `:44`). The rest of the gap (`libgme`, `sdl2`, `frei0r`, `librsvg` and
   others) is unused.
3. **Restore the components in the FFmpeg stage.** `libxml2-dev` and `clang` are
   installed in the `ffmpeg-prepared` stage of `docker/ffmpeg/Dockerfile`, not in
   `base-builder`, so the library stages keep their cache. Configure now also
   passes `--enable-libxml2 --enable-cuda-llvm`.
4. **Ship the new shared library.** The binary now links `libxml2.so.2`, so
   `libxml2` joins `docker/ffmpeg/runtime-packages.txt`. The runtime-stage gate
   reported the missing object (`error while loading shared libraries:
   libxml2.so.2`) before any test could. Derive the package list from the built
   binary rather than guessing:

   ```bash
   ldd ffmpeg ffprobe | awk '{print $3}' | grep ^/ | sort -u \
     | xargs -n1 sh -c 'dpkg -S "$0" 2>/dev/null || dpkg -S "$(readlink -f "$0")"' | cut -d: -f1 | sort -u
   ```

5. **Gate the components, not only the encoders.** `scripts/ffmpeg-capability-gate.sh`
   learned `decoder`, `filter` and `demuxer` entries. The expected list now names
   the AAC implementations as encoder and decoder, the filters the video filter
   builder emits, and the `dash`, `mov` and `matroska` demuxers
   (`docker/ffmpeg/expected-capabilities.txt`). The gate runs in the FFmpeg
   image's runtime stage and again in the application image's `Dockerfile`.
6. **Build libvmaf's models and prove they load.** The libvmaf stage now builds
   v3.2.1, installs `xxd`, and fails unless meson wrote the define the model
   table depends on:

   ```dockerfile
       && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib \
           -Dbuilt_in_models=true \
       && grep -qx '#define VMAF_BUILT_IN_MODELS 1' build/src/config.h \
       && meson compile -C build \
   ```

   The check runs before the compile, so a missing xxd fails the stage at once
   instead of at the smoke, which runs at the end of a cold build that the CI
   guide puts at about an hour and a half on GitHub. The gate gained a
   `vmaf_model <version>` entry that scores two frames with the named model, and
   the smoke scores a softened test pattern with each model the list names.
   When the list names none, the smoke scores libvmaf's default model,
   `vmaf_v0.6.1` (commit 1195b4af0), so an image without models fails its own
   build even before the `vmaf_model` entries land.
7. **List and gate what FFmpeg opens with `dlopen`.**
   `docker/ffmpeg/vulkan-runtime-packages.txt` holds `libvulkan1` and
   `mesa-vulkan-drivers`, apart from the list `ldd` produced. The FFmpeg image's final and runtime stages and the application
   image's base stage install it. The gate learned
   `vulkan_device <name>`: it creates a device with
   `-init_hw_device vulkan=gate:<name>` and requires FFmpeg's log to report a
   selected device whose name contains `<name>`. The expected list names
   `vulkan_device llvmpipe`, lavapipe, Mesa's CPU driver.

## Why This Works

FFmpeg's configure builds a component only when its dependencies are enabled,
and nothing reports a component it left out. The DASH demuxer depends on
libxml2, which configure never autodetects and the build script never enables,
so the static binary could still write DASH output through its muxer but could
not open a manifest. The CUDA filters are compiled device-only by a CUDA
compiler, and the autodetected `cuda_llvm` feature needs `clang` for that.
Without `clang`, configure drops the feature silently, and the build keeps
NVENC, NVDEC and `hwupload_cuda` but loses every `*_cuda` processing filter.
Debian's package has both components, as its component listings showed, which
is why the same code passed on the old image. Installing the dependencies and
enabling the features explicitly makes a missing dependency a configure failure
instead of a missing component. Listing the components in the gate catches a
later script bump or configure change that drops them again.

libvmaf drops its models one layer below FFmpeg's configure. In the Netflix/vmaf
source, `libvmaf/src/meson.build` (v3.0.0 and v3.2.1) looks for xxd with
`find_program('xxd', required: false)`. Only inside `if xxd.found()` does it
generate the model sources and set `VMAF_BUILT_IN_MODELS`. Without that define,
`model.c` compiles `built_in_models[]` under `#if VMAF_BUILT_IN_MODELS` as an
empty table, and every lookup by version fails when the filter starts. The
pinned `buildpack-deps:trixie` base has neither the `xxd` nor the `vim-common`
package. The meson option chooses what to build but does not require the tool,
so only the generated `config.h` shows whether the models went in. A filter
listing cannot show it either, which is why a `vmaf_model` gate entry scores
with its model.

The gate scores 640x360 frames because the v1 models cannot score small ones,
and they do not fail cleanly when given one. Their chroma SpEED feature works on
the chroma planes, which 4:2:0 halves in each direction. It multiplies each
plane's size by the model's `speed_prescale` (0.6 for `vmaf_v1.0.16_5d0h`; `3d0h`
and `1d5h_2160` keep the default 1.0), rounds, divides by 16, and needs at least
5 in each direction. Below that, `speed_init_dimensions` in libvmaf 3.2.1's
`libvmaf/src/feature/speed.c` logs
`SpEED: image too small, operating width or height is 0` and returns an error
that `speed_init` ignores, and FFmpeg 8.1 then crashes with exit 139 instead of
failing the filter. By that arithmetic, the floor for 4:2:0 frames is 266 lines
and 266 columns for `5d0h`, and 160 for the other two. Commit 74c693b57 records
measurements on the libvmaf 3.2.1 build that agree: `5d0h` crashed below 266
lines, and the other two below 160.

`ldd` lists the libraries a binary names as dependencies, and FFmpeg names no
Vulkan library. When a command asks for a Vulkan device, FFmpeg 8.1's
`libavutil/hwcontext_vulkan.c` tries `libvulkan.so.1`, then `libvulkan.so`, with
`dlopen`, and fails with `Unable to open the libvulkan library!` when neither
opens. The loader then opens Mesa's driver. Nothing is opened before that
request, so only creating a device proves that both packages are installed.
libbluray opens libaacs and libbdplus by name in the same way: `ldd` on the
image's `libbluray.so.2` names neither, `runtime-packages.txt` lists `libaacs0`
and `libbdplus0` anyway, and `scripts/disc-library-gate.sh` requires both
installed.

## Prevention

- When the FFmpeg binary changes source (distribution package, static build,
  build-script bump), diff its component listings against the previous binary
  before running suites. Grep the application for every name that disappeared.
- When application code starts using a new filter, demuxer, decoder or encoder,
  add it to `docker/ffmpeg/expected-capabilities.txt`. The gate checks only what
  is listed. An entry the pinned image lacks has to land with the pin of a build
  that has it, as the
  [CI guide](../../../docs-book/part-2-developer-guide/contributing/continuous-integration.md#images-and-their-visibility)
  explains. The FFmpeg image's own checks must not require that entry before it
  lands. The smoke's first libvmaf version did: it rejected a list without
  `vmaf_model` entries, which would have failed the very build the entries wait
  for. It now falls back to the default model.
- Enable every feature the application needs with `--enable-<feature>`, so that
  FFmpeg's configure fails when a dependency is missing. An explicit `cuda_llvm`
  without `clang` stops with "requested but not found", and `--enable-libxml2`
  without the library stops with "libxml-2.0 not found using pkg-config". The
  same message also appears when pkg-config finds the package and configure's
  test link fails, as it did for
  [libplacebo's static build](ffmpeg-configure-rejects-a-static-library-whose-pc-file-names-archives-by-path.md).
  Left alone, configure drops a missing autodetected feature such as `cuda_llvm`
  silently, and it never turns on a library such as libxml2. A library's own
  build option does not always work that way: libvmaf's `built_in_models` stays
  `true` without xxd. For such an option, check the generated configuration
  right after configure.
- When a component is data inside a library, such as a VMAF model, gate it by
  using it. A listing shows only that the library is linked.
- Score 4:2:0 frames with the VMAF v1 models only at or above their floor: 266
  lines and 266 columns for `vmaf_v1.0.16_5d0h`, and 160 for `3d0h` and
  `1d5h_2160`. A smaller frame crashes the process instead of failing the
  filter, so a scorer's sample size and every VMAF test fixture need the same
  floor.
- Keep the runtime package list derived from `ldd` on the built binaries, and let
  the gate's `ldd` check fail the build rather than a container at startup.
  `ldd` sees only what the binary links. A library it opens with `dlopen`, such
  as the Vulkan loader and its drivers, needs its own package entry and a gate
  entry that uses it, the way `vulkan_device` creates a device.
- A helper failure that reads only `Media helper failed.` means the command wrote
  nothing to stderr. Commands that run with `-v quiet` need their arguments and
  input checked by hand.

## Related Issues

- [FFmpeg's configure rejects a static library whose .pc file names archives by path](ffmpeg-configure-rejects-a-static-library-whose-pc-file-names-archives-by-path.md):
  a component configure refuses with a misleading message, where this doc covers
  components the build leaves out without one.
- [FFmpeg major upgrades break -shortest and guessed frame rates](ffmpeg-major-upgrades-break-shortest-and-guessed-frame-rates.md):
  behaviour changes between FFmpeg versions; this doc covers components missing
  from a build.
- [Moving the images to Debian 13](debian-13-base-images-change-collation-time-zone-links-and-vaapi-limits.md):
  other silent changes when an image's base packages change, including the VAAPI
  test frame.
- [SVT-AV1 refuses a peak rate outside capped CRF](../runtime-errors/svt-av1-refuses-a-peak-rate-outside-capped-crf.md):
  another case where a listed encoder or option says nothing about whether a use
  works.
- `git show c346b8c2c^:ROADMAP.md`, section "bAAC in the server transcoder",
  checkpoint 2026-11-07: the record of these gaps and of their fix, commit
  8898c5d39. Neither build has `tonemap_cuda`, so the NVENC HDR path tone-maps in
  software between `hwdownload` and `hwupload` (`VideoFilterBuilder`).
