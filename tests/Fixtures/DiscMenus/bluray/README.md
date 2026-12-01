# Synthetic Blu-ray menu fixtures

[generate.py](generate.py) authors HDMV and BD-J folders and UDF 2.50 images from
FFmpeg test patterns, sine tones and original subtitle text. The optional
[generate-popup.cjs](generate-popup.cjs) adds an HDMV in-feature pop-up. Generated
media, classes, JARs and images go into a new absolute scratch directory outside
the repository. The generator refuses an existing output directory.

## Prerequisites

Prepare the local dependencies before running the generator.

- Python 3.10 or later with PySide6 6.12.1 and Pillow 13.0.0.
- FFmpeg with libx264 and AC-3 encoding, plus ffprobe, on `PATH`.
- A tsMuxeR 2.7.0 executable and JDK tools `javac` and `jar` on `PATH`.
- Extracted OpenBDAuth and HD Cookbook sources at the commits in
  [provenance.json](provenance.json), and a local libbluray BD-J API JAR.
- For the pop-up fixture, Node.js 20 or later and the pinned Disc Forge Studio
  source with its `@napi-rs/canvas` 1.1.0 dependency already installed. Its locked
  dependency installation is `npm ci --omit=dev --ignore-scripts` in that external
  source directory.

[provenance.json](provenance.json) records the source archive URLs, commits,
checksums, licenses and tested dependency versions. HD Cookbook's BDJO sample
selects the entry-point name used by the original
[GunBunnyXlet.java](GunBunnyXlet.java). The generator copies its license notice into
the resulting BD-J disc.

## Generate

Choose a new scratch directory with an existing parent. Run the generator from
the repository root with absolute paths to the prepared dependencies.

```sh
/absolute/venv/bin/python tests/Fixtures/DiscMenus/bluray/generate.py \
  --scratch /absolute/scratch/new-disc-fixtures \
  --openbdauth /absolute/sources/OpenBDAuth \
  --cookbook /absolute/sources/hdcookbook \
  --bdj-jar /absolute/jars/libbluray-j2se-1.5.0.jar \
  --tsmuxer /absolute/tools/tsMuxeR \
  --disc-forge /absolute/sources/Disc-Forge-Studio
```

Omit `--disc-forge` to generate only the HDMV and BD-J fixtures. The output contains
`hdmv/`, `hdmv.iso`, `bdj/` and `bdj.iso`. With `--disc-forge`, it also contains
`popup/ORIGINAL_POPUP/` and `popup.iso`. `fixture-manifest.json` records local input
checksums and generated image identities. Image hashes can change between runs
because the authoring tools write timestamps.

## Controls and checks

The HDMV fixture has a 12-second test-pattern title, a colour-bars extra, chapters
at 0, 4 and 8 seconds, German and English sine-tone audio, and English subtitles.
A solid box on the main test pattern spans source coordinates (96, 72) to
(288, 180). Its colour identifies the chapter: red before 4 seconds, green from
4 to 8 seconds, and blue from 8 seconds onward. At a 640×360 capture, pixel
(64, 42) falls inside the box. Sample that pixel to verify a scene change from
decoded video independently of the player's reported chapter or time. The existing
regular keyframes are preserved; a seek can first decode a preceding access point
before the marker reaches the selected chapter's colour. These markers are encoded
by `generate_media` and carried into the pop-up fixture. [Marker encoding](generate.py)

The generator runs OpenBDAuth's navigation simulator for both television modes,
checks that both titles are reachable, and verifies all three chapter targets and
the language menu's audio and subtitle selections. `validate_hdmv` writes the
simulator reports to `hdmv-authoring-validation.txt`. [Authoring checks](generate.py)

Run the selected-title check with the disc-capable FFmpeg build and the generated
HDMV folder and ISO. It compares decoded frames at the start and after both
chapter boundaries. It also checks that automatic selection preserves the length
filter and that an explicit missing playlist fails.

```sh
python3 scripts/test-bluray-title-input.py /absolute/path/to/ffmpeg \
  /absolute/scratch/new-disc-fixtures/hdmv /absolute/scratch/new-disc-fixtures/hdmv.iso
```

[Selected-title check](../../../../scripts/test-bluray-title-input.py)

The BD-J fixture draws two buttons. An arrow changes selection. Enter requests the
selected playlist through JMF and hides the graphics plane. Another arrow opens
the graphics again. `BAANDER_BDJ_INIT`, `BAANDER_BDJ_START`, `BAANDER_BDJ_SELECT`,
`BAANDER_BDJ_PLAY` and `BAANDER_BDJ_ERROR` identify lifecycle and input results in
the player's log. Verify the JMF request and the corresponding decoded content.
The host trial used libbluray 1.5.0 with Java 17. The release-worker-derived trial
used libbluray 1.3.4 with Java 21. Java 25 failed the SecurityManager initialization
with libbluray 1.5.0.

The optional pop-up fixture starts the feature directly. The pop-up key opens its
restart, chapter, audio, subtitle and main-menu controls while video plays. Use
Right and Enter to open Chapters, then Right and Enter to select the second
chapter. Run the native checks on the folder and ISO. [Native checks](../native/README.md)
