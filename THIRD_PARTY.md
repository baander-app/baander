# Third-party licenses

The root Apache-2.0 license applies to Bånder-authored code, with the
package-specific exceptions below. It does not replace licenses or copyright
notices belonging to bundled or installed dependencies.

- `packages/swoole-bundle` retains its MIT license and upstream copyright notices
  in `packages/swoole-bundle/LICENSE`.
- `packages/tsduck-php-ffi` retains its declared BSD-2-Clause license and Martin
  Christiansen’s copyright attribution in its [LICENSE](packages/tsduck-php-ffi/LICENSE).
  TSDuck binaries and libraries have their own distribution notices.
- `packages/baander-audio-core` is Apache-2.0. Its ISO/IEC 14496-3 tables
  (Huffman codebooks and scalefactor bands) were transcribed from FFmpeg's
  `libavcodec/aactab.c` (LGPL 2.1 or later) and verified against it; the
  encoder's allocation design follows the Fraunhofer FDK AAC encoder and
  3GPP TS 26.403 as published references without copying their code.
- `packages/baander-client-core` bundles nlohmann/json 3.12.0 (MIT) and Project Nayuki's
  QR code generator 1.8.0 (MIT,
  [notice](packages/baander-client-core/third_party/qrcodegen/NOTICE.md)), which are
  compiled into every client, the reference implementation of Argon2 20190702 (CC0 1.0 or
  Apache-2.0, [notice](packages/baander-client-core/third_party/argon2/NOTICE.md)), which
  is compiled into the Android app, and doctest 2.5.3 (MIT), which only its tests use. Their
  licenses are beside them in `third_party`.
- `src/Recommendation/Domain/Sound/SoundWeights.php` holds coefficients computed from the
  FMA dataset (Defferrard, Benzi, Vandergheynst and Bresson, ISMIR 2017), whose metadata
  is licensed under CC BY 4.0. No audio of the dataset is included or distributed.
- The Qt client's exported media prefix is built from this repository's own FFmpeg
  8.1 build in `docker/ffmpeg/` (including libbac, libfdk-aac, libplacebo, OpenSSL and
  the configured GPL and non-free options) and libmpv 0.42.0 built with `-Dgpl=false`
  against it. The owner accepted the GPL and fdk-aac terms for this build on
  2026-12-19, and the exported prefix is distributed under those terms. Its runtime
  library packages are listed in `docker/ffmpeg/qt-media-runtime-packages.txt`.
- The worker image builds libvvenc 1.14.0 (Clear BSD) from its pinned source
  archive for the `libvvenc` VVC encoder; FFmpeg's native VVC decoder is part of
  the FFmpeg build.
- Composer, Yarn, native codec/DSP toolchains, and registry dependencies retain
  their upstream licenses. Preserve their license files and notices in distributed
  artifacts, including source/binary bundles and container images.
- The disc metadata helper links to Debian's libdvdread (GPL-2.0-or-later) and
  the locally rebuilt libbluray (LGPL-2.1-or-later). The runtime packages retain
  their copyright files at `/usr/share/doc/libdvdread8t64/copyright` and
  `/usr/share/doc/libbluray2/copyright`. Distribution review covers the linked
  helper and its corresponding source. [Disc metadata build](packages/baander-disc-runtime/Makefile) ·
  [Runtime image](Dockerfile)
- The DVD menu runtime links to Debian's libdvdnav (GPL-2.0-or-later; its
  copyright file also lists LGPL-2-or-later parts), libdvdread and zlib (Zlib
  license). Their copyright files are at `/usr/share/doc/libdvdnav4/copyright`,
  `/usr/share/doc/libdvdread8t64/copyright` and `/usr/share/doc/zlib1g/copyright`
  in the worker image. Distribution review covers the linked runtime and its
  corresponding source. [Menu runtime build](packages/baander-disc-runtime/Makefile)
- The Blu-ray menu runtime in the same binary links to the locally rebuilt
  libbluray (LGPL-2.1-or-later). For BD-J menus the worker image carries the two
  Java archives of Debian's `libbluray-bdj` (LGPL-2.1-or-later) under
  `/usr/share/java`. The build copies them from a build stage, because the
  package depends on a Debian JRE. Their classes run in a Java 21 runtime at
  `/opt/baander/java`, which the build links with `jlink` from the modules of
  Debian's `openjdk-21-jdk-headless` (GPL-2.0 with the Classpath exception; the
  copyright file lists further component licenses). The runtime holds
  `java.base`, `java.desktop`, `java.rmi`, `java.xml` and the three modules
  those require. The copyright files are at
  `/usr/share/doc/libbluray2/copyright`, `/usr/share/doc/libbluray-bdj/copyright`
  and `/opt/baander/java/legal/debian-copyright` in the worker image, and the
  runtime's notices for each module are under `/opt/baander/java/legal`. The
  system libraries the runtime loads come from `libxi6`, `libxtst6`,
  `libasound2t64` and `libgif7`, which keep their Debian copyright files under
  `/usr/share/doc`. [Runtime image](Dockerfile) ·
  [Runtime gate](scripts/java-runtime-gate.sh)
- The images carry Debian's `poppler-utils` and its library `libpoppler147` (GPL-2.0 or
  GPL-3.0), unchanged. Bånder runs `pdfinfo`, `pdftotext` and `pdftoppm` as separate
  programs and links to none of Poppler's libraries. The copyright files stay at
  `/usr/share/doc/poppler-utils/copyright` and `/usr/share/doc/libpoppler147/copyright`.
  The source is Debian's source package
  [poppler](https://packages.debian.org/source/trixie/poppler). Distribution review covers
  the programs and their corresponding source.
  [Runtime image](Dockerfile)
- The images carry Debian's `tesseract-ocr` with its library `libtesseract5` (Apache-2.0),
  its language data for Danish, English, German, Norwegian and Swedish and for the
  direction of a page (Apache-2.0), and the library `libleptonica6` (BSD-2-Clause), all
  unchanged. Bånder runs `tesseract` as a separate program and links to neither library.
  The copyright files stay at `/usr/share/doc/tesseract-ocr/copyright`,
  `/usr/share/doc/tesseract-ocr-eng/copyright` with the other languages beside it, and
  `/usr/share/doc/libleptonica6/copyright`. [Runtime image](Dockerfile)
- The images carry Debian's `libarchive13t64` (BSD-2-Clause, with parts under similar
  terms), unchanged. Bånder's own program `baander-comic` links to it to open the archives
  of comics. The copyright file stays at `/usr/share/doc/libarchive13t64/copyright`.
  [Comic reader](packages/baander-disc-runtime/src/comic.c) · [Runtime image](Dockerfile)
- The application and worker images build Swoole 6.2.8 (Apache-2.0) from its PECL
  release with the patches in [docker/swoole/patches/](docker/swoole/patches/), each
  of which states what it changes. [Swoole stage](Dockerfile)
- The images ship libbluray 1.3.4 (LGPL-2.1-or-later) as a local rebuild of
  Debian's own source package, version `1:1.3.4-1+baander1`, because the
  stock package lacks the upstream fixes the rebuild carries. The 31-patch
  upstream series lives in [docker/libbluray/patches/](docker/libbluray/patches/),
  and the [disc library gate](scripts/disc-library-gate.sh) checks the
  installed version when the images build. The rebuild keeps Debian's file
  layout, so its copyright file stays at `/usr/share/doc/libbluray2/copyright`.
  Distribution review covers the rebuilt library, its patch series and its
  corresponding source. [Rebuild stage](Dockerfile)
- The web movie player bundles HLS.js 1.7.3. Its upstream attribution is retained
  in [hls.js-LICENSE.txt](public/licenses/hls.js-LICENSE.txt), alongside the complete
  [Apache-2.0 license](public/licenses/Apache-2.0.txt), in the public assets.
- The web app and the public website bundle the Geist and Geist
  Mono fonts under the SIL Open Font License 1.1. Their copyright notices and the
  license text are in [Geist-OFL.txt](public/licenses/Geist-OFL.txt).
- The public website's pictures of the application show the film *Big Buck Bunny*,
  (c) 2008 Blender Foundation, [www.bigbuckbunny.org](https://www.bigbuckbunny.org),
  under the [Creative Commons Attribution 3.0](https://creativecommons.org/licenses/by/3.0/)
  license. A page that shows it carries the credit "Blender Foundation | www.blender.org,
  CC BY 3.0". The pictures are in `ui/site/assets/screenshots/`; the film's file is not in
  this repository.
- The web app bundles Noto Sans, Noto Sans Thai, Noto Sans
  Myanmar, Noto Sans SC, Noto Sans TC, Noto Sans JP, Noto Sans KR and Noto Sans
  Mono under the SIL Open Font License 1.1. Their copyright notices and the license
  text are in [Noto-OFL.txt](public/licenses/Noto-OFL.txt).
- The web app bundles Literata and Atkinson Hyperlegible Next, two of the typefaces for
  simple text in books, under the SIL Open Font License 1.1. Their copyright notices and the
  license text are in [Literata-OFL.txt](public/licenses/Literata-OFL.txt) and
  [Atkinson-Hyperlegible-Next-OFL.txt](public/licenses/Atkinson-Hyperlegible-Next-OFL.txt).
  The desktop app and the Android app take the same files from
  [ui/qt/fonts/reading](ui/qt/fonts/reading), with the license texts in
  [ui/qt/fonts/licenses](ui/qt/fonts/licenses).
- The Android app bundles Geist and Geist Mono under the SIL Open Font License 1.1, which
  its build converts from WOFF2 to TrueType without changing an outline, and icons of
  Lucide under the ISC License, some of them MIT-licensed icons of Feather. It contains
  AndroidX with Jetpack Compose and Media3, Kotlin's standard library, coroutines and
  serialization, Guava, JSpecify, and OkHttp with Okio, all Apache-2.0. OkHttp brings the
  Public Suffix List (MPL 2.0) as `assets/PublicSuffixDatabase.list`. The native library is
  linked with LLVM's libc++ (Apache-2.0 with the LLVM exceptions) from the Android NDK. The
  APK carries the license texts under `assets/licenses`: those of the fonts and icons from
  [the design module](ui/android/design/src/main/assets/licenses), and those of what the
  client core is compiled with from
  [its Kotlin layer](packages/baander-client-core/kotlin/src/main/assets/licenses). The text
  of the Apache License is among them as that of Argon2. The build alone uses Google's Brotli
  decoder 0.1.2 (MIT), and its tests use Robolectric (MIT) and Roborazzi (Apache-2.0).

The [application inventory procedure](docs-book/part-2-developer-guide/contributing/packaged-inventory.md)
collects installed Debian and Composer packages, native build evidence, copied
repository material, and file hashes from the actual `production` and `worker`
images. The [application review record](third_party/inventory/application-review.md)
records observed coverage and remaining evidence gaps. The Registry keeps its
separate [packaged inventory](relay/README.md#release-acceptance).

Inventory integrity and redistribution qualification are separate checks.
Retained notices and declared licenses are evidence for review; a successful
collector run does not resolve missing provenance or license obligations.
Release qualification must review the bundle for the exact distributed artifact
and resolve its remaining blockers.
