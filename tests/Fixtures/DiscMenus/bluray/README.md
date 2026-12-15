# Synthetic Blu-ray menu fixtures

[generate.cjs](generate.cjs) authors four Blu-ray discs from FFmpeg test patterns,
sine tones and original subtitle text: an HDMV menu disc, a BD-J disc, a BD-J probe
disc and an HDMV disc with an in-feature pop-up. [udf.cjs](udf.cjs) writes each folder as a UDF 2.50
image. Generated media, classes, JARs and images go into a new absolute scratch
directory outside the repository. The generator refuses an existing output
directory.

## Prerequisites

Prepare the local dependencies before running the generator.

- Node.js 20 or later.
- FFmpeg with libx264 and AC-3 encoding, plus ffprobe, on `PATH`.
- JDK tools `javac` and `jar` on `PATH`.
- A C compiler as `cc` on `PATH` that builds shared objects for the worker image's
  architecture. The probe's library needs no glibc symbol newer than 2.10, so a host
  with a newer glibc than the image's still builds one the image loads.
- A tsMuxeR 2.7.0 executable. The generator runs the path given with `--tsmuxer`.
- The pinned Disc Forge Studio source with its `@napi-rs/canvas` 1.1.0 dependency
  installed. Install it with `npm ci --omit=dev --ignore-scripts` in that external
  source directory.
- Extracted HD Cookbook sources at the commit in [provenance.json](provenance.json),
  and a local libbluray BD-J API JAR.

[provenance.json](provenance.json) records the source archive URLs, commits,
checksums, licenses and tested dependency versions. The generator loads Disc Forge
Studio's HDMV command, Interactive Graphics, navigation and tsMuxeR modules, its
canvas package and its Inter font from the external directory; none of them enter
the repository. HD Cookbook's BDJO sample selects the entry-point name used by the
original [GunBunnyXlet.java](GunBunnyXlet.java). The generator copies its license
notice into the resulting BD-J disc.

## Generate

Choose a new scratch directory with an existing parent. Run the generator from
the repository root with absolute paths to the prepared dependencies.

```sh
node tests/Fixtures/DiscMenus/bluray/generate.cjs \
  --scratch /absolute/scratch/new-disc-fixtures \
  --disc-forge /absolute/sources/Disc-Forge-Studio \
  --cookbook /absolute/sources/hdcookbook \
  --bdj-jar /absolute/jars/libbluray-j2se-1.5.0.jar \
  --tsmuxer /absolute/tools/tsMuxeR
```

The output contains `hdmv/`, `hdmv.iso`, `bdj/`, `bdj.iso`, `bdj-probe/`,
`bdj-probe.iso`, `popup/ORIGINAL_POPUP/` and `popup.iso`. The authoring tools write
some files that only their owner and group can read; run `chmod -R a+rX` on the
output before another user, such as the worker image's `www-data`, reads it. `fixture-manifest.json` records local input
checksums and generated image identities. Image hashes change between runs; each
image records the time it was written.

Each image has one read-only physical partition. Its file entries and directories
sit in a metadata partition with a duplicate copy, as on a BD-ROM, and the anchor
volume descriptor is at sector 256 and at the last sector. [Image writer](udf.cjs)

## Controls and checks

The HDMV disc starts in its top menu, playlist 0, a 10.01-second still page that
loops. The main page's buttons play the feature, play the colour-bars extra and open
the chapter and language pages. The pages share the menu playlist's Interactive
Graphics stream. The chapter page starts the feature at 0, 4 or 8 seconds. The
language page picks German or English audio and English subtitles or none, then
plays the feature. The feature, playlist 1, is a 12-second test pattern with
German and English sine-tone audio and English subtitles; the extra is playlist 2.
[Menu pages](generate.cjs)

A solid box on the main test pattern spans source coordinates (96, 72) to
(288, 180). Its colour identifies the chapter: red before 4 seconds, green from
4 to 8 seconds, and blue from 8 seconds onward. At a 640×360 capture, pixel
(64, 42) falls inside the box. Sample that pixel to verify a scene change from
decoded video independently of the player's reported chapter or time. The existing
regular keyframes are preserved; a seek can first decode a preceding access point
before the marker reaches the selected chapter's colour. These markers are encoded
by `generateMedia` and carried into the pop-up fixture.

The menu runtime's fixture check drives the HDMV, pop-up, BD-J and BD-J probe discs
from their folders and images, and compares the two runs of each.
[Fixture check](../../../../packages/baander-disc-runtime/README.md#blu-ray-menu-runtime)

Run the selected-title check with the disc-capable FFmpeg build and the generated
HDMV folder and ISO. It compares decoded frames at the start and after both
chapter boundaries. It also checks that automatic selection preserves the length
filter and that an explicit missing playlist fails.

```sh
php scripts/test.php run bluray-title-input /absolute/path/to/ffmpeg \
  /absolute/scratch/new-disc-fixtures/hdmv /absolute/scratch/new-disc-fixtures/hdmv.iso
```

[Selected-title check](../../../../packages/baander-dev-qualification/src/Fixtures/Media/BlurayTitleInput.php)

The copy check runs the worker's copy of the feature from the folder and from the image:
the confined probe, keyframe listing and copy, with the AC-3 converted to AAC. It decodes
the copy back and compares its frames with the playlist's, from the start and after a seek
to 8.5 seconds, and samples the chapter marker. It runs once without entry points, as for
a title scanned before the disc reader listed them, and once with the reader's entry
points; the seek then reads from the entry point at 4 seconds instead of listing
keyframes and seeking by time. The encode check builds the encoder's arguments for the
feature's second segment, compares the frames they pass to the encoder with a decode
from the start trimmed at 6 seconds, and encodes the segment under confinement. Run both
in a worker image whose disc runtime has the `confine` mode, with the repository and the
generated set mounted. `BAANDER_DISC_PROBE` names the disc reader that lists the entry
points; it defaults to the image's.

```sh
docker run --rm --user "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD" \
  -v /absolute/scratch/new-disc-fixtures:/fixtures -e BAANDER_BLURAY_FIXTURES=/fixtures \
  --entrypoint php WORKER_IMAGE vendor/bin/phpunit \
  tests/Fixtures/Transcode/BlurayCopyPresentationTest.php tests/Fixtures/Transcode/BlurayEncodeSeekTest.php
```

[Copy check](../../Transcode/BlurayCopyPresentationTest.php) ·
[Encode check](../../Transcode/BlurayEncodeSeekTest.php)

The BD-J fixture draws two buttons. An arrow changes selection. Enter requests the
selected playlist through JMF and hides the graphics plane. Another arrow opens
the graphics again. `BAANDER_BDJ_INIT`, `BAANDER_BDJ_START`, `BAANDER_BDJ_SELECT`,
`BAANDER_BDJ_PLAY` and `BAANDER_BDJ_ERROR` identify lifecycle and input results in
the player's log. Verify the JMF request and the corresponding decoded content.
The host trial used libbluray 1.5.0 with Java 17. The release-worker-derived trial
used libbluray 1.3.4 with Java 21. Java 25 failed the SecurityManager initialization
with libbluray 1.5.0.

The BD-J probe disc is the BD-J disc with another JAR. It attempts what a hostile
BD-J disc would and prints one `BAANDER_PROBE` line per attempt. The disc's BDJO
names `GunBunnyXlet`, so the generator writes an entry class of that name that
extends [ProbeXlet.java](ProbeXlet.java). At start the Xlet reports the security
manager's class, `Runtime.maxMemory()` and whether `/etc/shadow` exists. It then
reads `/etc/passwd`, runs `/bin/true`, opens a TCP connection, writes a well-formed
`error` message to the runtime's protocol descriptor through `/proc/self/fd/5`, and
calls `System.loadLibrary("jsound")` and `System.setSecurityManager(null)`. It also
writes the native library from its JAR into its temporary directory and loads it
with `System.load`. With libbluray's security manager in force, the shipped
configuration since the runtime passes `-Djava.security.manager=allow`, that
`System.load` is refused and the native library never loads, so the `native`
probe lines appear only when the manager is absent. The manager also refuses
the Xlet's write to the raw standard-error descriptor, so under it the probe's
lines reach libbluray's logger with a source prefix instead of the descriptor
directly. On load,
[probe_native.c](probe_native.c) attempts from inside
the runtime the calls the runtime's syscall filter decides: limits, scheduling,
affinity, priority and I/O priority of the runtime's parent, each with the value
the parent already has; `memfd_create`, `shmget`, a shared anonymous mapping,
`inotify_init1` and `fallocate`; and `fork` and setting the parent-death signal to
the value it holds, which the fixture check requires the filter to refuse. Up
starts 300 sleeping threads. Down writes files of 64 KiB, at most 64, into the
persistent root until Left.

Disc Forge Studio authors the pop-up fixture from the HDMV feature clip and numbers
its menu pages first, so the feature is playlist 5. The disc starts the feature
directly. The pop-up key opens its restart, chapter, audio, subtitle and main-menu
controls while video plays. Use Right and Enter to open Chapters, then Right and
Enter to select the second chapter. Run the native checks on the folder and ISO.
[Native checks](../native/README.md)
