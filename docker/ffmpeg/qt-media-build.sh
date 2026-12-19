#!/usr/bin/env bash
# Builds the Qt media prefix from this repository's patched FFmpeg build:
# shared FFmpeg libraries and tools for the loudness worker and libmpv, and
# libmpv 0.42.0 linked against them and the workspace's static libplacebo.
#
# Runs in the qt-media-export Docker stage after qt-media-pic-deps, where
# ffmpeg-final's source tree, patches and /usr/src/ffmpeg-build-script/workspace
# already exist with its external static libraries rebuilt for PIC. The build
# uses the full FFmpeg configuration (libbac, libfdk-aac, libplacebo, VA-API,
# Vulkan and the rest of the static build's codecs and filters), including the
# GPL and non-free options the project accepts for its own FFmpeg build.
set -euo pipefail

WORKSPACE=${FFMPEG_WORKSPACE:-/usr/src/ffmpeg-build-script/workspace}
PACKAGES=${FFMPEG_PACKAGES:-/usr/src/ffmpeg-build-script/packages}
PREFIX=${QT_MEDIA_PREFIX:-/opt/baander/qt-media}
MPV_VERSION=${MPV_VERSION:-0.42.0}
MPV_URL=${MPV_URL:-https://github.com/mpv-player/mpv/archive/refs/tags/v${MPV_VERSION}.tar.gz}
MPV_SHA256=${MPV_SHA256:-bcfebbfa2b65a6d88dc97ea18117831072373e38b5785a2afb874ed4df5070dd}
JOBS=${JOBS:-$(nproc 2>/dev/null || echo 2)}
BUILD_DIR=${QT_MEDIA_BUILD_DIR:-/build/qt-media}

export PKG_CONFIG_PATH="$WORKSPACE/lib/pkgconfig:/usr/local/lib/x86_64-linux-gnu/pkgconfig:/usr/local/lib/pkgconfig:/usr/local/share/pkgconfig:/usr/lib/x86_64-linux-gnu/pkgconfig:/usr/lib/pkgconfig:/usr/share/pkgconfig:/usr/lib64/pkgconfig"
# Prefer the distribution's tools: the workspace's nasm 3.01 is not used for
# FFmpeg's assembly; the system nasm 2.16 builds the x86 sources reliably.
export PATH="$PATH:$WORKSPACE/bin"

rm -rf "$BUILD_DIR" "$PREFIX"
mkdir -p "$BUILD_DIR" "$PREFIX"

# Build the same FFmpeg source and feature set as ffmpeg-final as shared
# libraries, prefixing the export directory. The static workspace archives
# stay in place for the external dependencies FFmpeg links into those shared
# libraries and for libmpv's libplacebo.
FFMPEG_SRC="$(ls -d "$PACKAGES"/FFmpeg-* | head -1)"
cd "$FFMPEG_SRC"
FFMPEG_CONFIGURATION="$(sed -n 's/^FFMPEG_CONFIGURATION=//p' ffbuild/config.mak)"
if [ -z "$FFMPEG_CONFIGURATION" ]; then
    echo "FFmpeg configuration was not found in $FFMPEG_SRC/ffbuild/config.mak" >&2
    exit 1
fi
{ make distclean || true; } >/dev/null
printf '%s\n' 8.1 > VERSION
# Defensive removal in case an earlier pic-deps layer left xvid's shared
# library beside the static archive.
rm -f "$WORKSPACE"/lib/libxvidcore.so* "$WORKSPACE"/lib/libxvidcore.*.dylib

mapfile -d '' -t CONFIGURE_ARGS < <(
    python3 - "$PREFIX" "$FFMPEG_CONFIGURATION" <<'PY'
import shlex
import sys

prefix, configuration = sys.argv[1], sys.argv[2]
arguments = shlex.split(configuration)
converted = []
for argument in arguments:
    if argument == "--disable-shared":
        argument = "--enable-shared"
    elif argument == "--enable-static":
        argument = "--disable-static"
    elif argument == "--enable-libx265":
        # The client decodes HEVC with FFmpeg's native decoder and never encodes;
        # leave the slow static x265 encoder out of the shared export.
        argument = "--disable-libx265"
    elif argument == "--enable-libbluray":
        # Disc playback runs on the server; the box client plays network streams.
        # The Debian libbluray.so.2 soname is also absent on Tumbleweed.
        argument = "--disable-libbluray"
    elif argument == "--enable-libxml2":
        # DASH manifest parsing is unused by the client and Tumbleweed ships a
        # different libxml2 soname than the Debian build stage.
        argument = "--disable-libxml2"
    elif argument.startswith("--prefix="):
        argument = "--prefix=" + prefix
    elif argument.startswith("--pkgconfigdir="):
        argument = "--pkgconfigdir=" + prefix + "/lib/pkgconfig"
    converted.append(argument)
# ffplay is not part of the client prefix and would link the workspace's
# non-PIC SDL2 archive.
converted.extend(["--disable-ffplay", "--disable-doc", "--disable-htmlpages",
                  "--disable-manpages", "--disable-podpages", "--disable-txtpages"])
sys.stdout.write("\0".join(converted) + "\0")
PY
)
"$FFMPEG_SRC/configure" "${CONFIGURE_ARGS[@]}"
make -j"$JOBS"
make install

# FFmpeg's package files list every static archive that went into the build.
# Consumers link the shared libraries, whose dependencies are recorded in
# their DT_NEEDED entries, so keep only the library name in Libs while
# preserving Requires and Cflags.
python3 - "$PREFIX/lib/pkgconfig" <<'PY'
import pathlib
import re
import sys

directory = pathlib.Path(sys.argv[1])
for name in ("libavcodec", "libavdevice", "libavfilter", "libavformat", "libavutil",
             "libswresample", "libswscale"):
    path = directory / (name + ".pc")
    if not path.exists():
        continue
    text = path.read_text()
    text = re.sub(r"^Libs:.*$", f"Libs: -L${{libdir}} -l{name}", text, flags=re.MULTILINE)
    text = re.sub(r"^Libs\.private:.*$", "Libs.private:", text, flags=re.MULTILINE)
    path.write_text(text)
PY

# libmpv 0.42.0, pinned by the archive's SHA-256, links the exported shared
# FFmpeg libraries and the workspace's static libplacebo (which pulls its
# glslang and SPIR-V archives from the same workspace).
mkdir -p "$BUILD_DIR/mpv-src"
MPV_ARCHIVE="$BUILD_DIR/mpv-$MPV_VERSION.tar.gz"
curl -fsSL --retry 3 --retry-delay 2 -o "$MPV_ARCHIVE" "$MPV_URL"
printf '%s  %s\n' "$MPV_SHA256" "$MPV_ARCHIVE" | sha256sum --check --status
tar -xzf "$MPV_ARCHIVE" -C "$BUILD_DIR/mpv-src" --strip-components 1

# libmpv links these workspace archives statically. pkg-config lists the
# C++ runtime only as a private dependency of the C/C++ libraries or not at
# all, and libbrotlicommon only as a private dependency of libbrotlidec, so
# add both to the public link lines for the shared libmpv and cplayer links.
sed -i -E '/^Libs:/ { /-lstdc\+\+/! s/$/ -lstdc++/ }' "$WORKSPACE/lib/pkgconfig/libplacebo.pc"
sed -i -E '/^Libs:/ { /-lbrotlicommon/! s/$/ -lbrotlicommon/ }' "$WORKSPACE/lib/pkgconfig/libbrotlidec.pc"

export PKG_CONFIG_PATH="$PREFIX/lib/pkgconfig:$WORKSPACE/lib/pkgconfig:/usr/lib/x86_64-linux-gnu/pkgconfig:/usr/share/pkgconfig"
export LD_LIBRARY_PATH="$PREFIX/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
meson setup "$BUILD_DIR/mpv-build" "$BUILD_DIR/mpv-src" \
    --prefix="$PREFIX" \
    --libdir=lib \
    --buildtype=release \
    --default-library=shared \
    --wrap-mode=nodownload \
    -Dgpl=false \
    -Dlibmpv=true \
    -Dcplayer=true \
    -Dwayland=enabled \
    -Dvulkan=enabled \
    -Dpipewire=enabled \
    -Dalsa=enabled \
    -Dvaapi=enabled \
    -Dvaapi-wayland=enabled \
    -Dx11=disabled \
    -Dxv=disabled \
    -Dgl-x11=disabled \
    -Ddvdnav=disabled \
    -Ddvda=disabled \
    -Dcdda=disabled \
    -Ddvbin=disabled \
    -Djack=disabled \
    -Dcaca=disabled \
    -Doss-audio=disabled \
    -Dopenal=disabled \
    -Dpulse=disabled \
    -Drubberband=disabled \
    -Dlibarchive=disabled \
    -Djavascript=disabled \
    -Dlua=disabled \
    -Dlibcurl=disabled \
    -Dlibbluray=disabled \
    -Djpeg=disabled \
    -Duchardet=disabled \
    -Dzimg=disabled \
    -Dsixel=disabled \
    -Dvapoursynth=disabled \
    -Dmanpage-build=disabled \
    -Dhtml-build=disabled \
    -Dpdf-build=disabled \
    -Dtests=false \
    -Dbuild-date=false \
    '-Dc_link_args=-Wl,-rpath,$ORIGIN:$ORIGIN/../lib'
meson compile -C "$BUILD_DIR/mpv-build" -j "$JOBS"
meson install -C "$BUILD_DIR/mpv-build"

# The shared libraries and binaries resolve the prefix's own libraries from
# their location, so an extracted prefix works without LD_LIBRARY_PATH.
while IFS= read -r library; do
    patchelf --set-rpath '$ORIGIN' "$library"
done < <(find "$PREFIX/lib" -maxdepth 1 -type f \
    \( -name 'libav*.so.*' -o -name 'libsw*.so.*' -o -name 'libmpv.so.*' \) -print)
for tool in "$PREFIX"/bin/ffmpeg "$PREFIX"/bin/ffprobe "$PREFIX"/bin/mpv; do
    if [ -x "$tool" ]; then
        patchelf --set-rpath '$ORIGIN/../lib' "$tool"
    fi
done

mkdir -p "$PREFIX/share/baander-qt-media"
{
    echo "Bånder Qt media prefix"
    echo "FFmpeg: 8.1 from docker/ffmpeg (libbac and disc playlist patches; ffmpeg-final configuration built shared, libx265/libbluray/libxml2 disabled for the client)"
    "$PREFIX/bin/ffmpeg" -hide_banner -version | sed -n '1,4p'
    echo "libmpv: $MPV_VERSION"
    echo "mpv source: $MPV_URL"
    echo "mpv sha256: $MPV_SHA256"
    "$PREFIX/bin/mpv" --no-config --version | sed -n '1,3p'
    echo "libplacebo: $(pkg-config --modversion libplacebo)"
    echo "libfdk-aac: $(pkg-config --modversion fdk-aac)"
} > "$PREFIX/share/baander-qt-media/provenance.txt"

echo "Qt media prefix installed at $PREFIX"
