#!/usr/bin/env bash
# Builds the Qt media prefix from this repository's patched FFmpeg source:
# shared FFmpeg libraries and tools for the loudness worker and libmpv, plus
# libmpv 0.42.0 linked against them and the workspace's static libplacebo.
#
# Runs in the qt-media-export Docker stage after qt-media-pic-deps. The FFmpeg
# configuration is explicitly LGPLv2.1+ and Apache-2.0 compatible: it enables
# libbac, libplacebo, OpenSSL, VA-API/Vulkan and the LGPL decoder/demuxer/filter
# set, with no --enable-gpl, --enable-nonfree, libfdk-aac or GPL-only library.
# The server worker's GPL FFmpeg is built separately in ffmpeg-final.
set -euo pipefail

WORKSPACE=${FFMPEG_WORKSPACE:-/usr/src/ffmpeg-build-script/workspace}
PACKAGES=${FFMPEG_PACKAGES:-/usr/src/ffmpeg-build-script/packages}
PREFIX=${QT_MEDIA_PREFIX:-/opt/baander/qt-media}
BAC_DIR=${BAC_PATCH_DIR:-/usr/src/bac}
DISC_PATCH=${DISC_PATCH:-/usr/src/ffmpeg-disc-playlist.patch}
MPV_VERSION=${MPV_VERSION:-0.42.0}
MPV_URL=${MPV_URL:-https://github.com/mpv-player/mpv/archive/refs/tags/v${MPV_VERSION}.tar.gz}
MPV_SHA256=${MPV_SHA256:-bcfebbfa2b65a6d88dc97ea18117831072373e38b5785a2afb874ed4df5070dd}
JOBS=${JOBS:-$(nproc 2>/dev/null || echo 2)}
BUILD_DIR=${QT_MEDIA_BUILD_DIR:-/build/qt-media}
ARCH=$(uname -m)
case "$ARCH" in
    aarch64|arm64) ARCH=arm64 ;;
    *) ARCH=x86_64 ;;
esac

export PKG_CONFIG_PATH="$WORKSPACE/lib/pkgconfig:/usr/local/lib/x86_64-linux-gnu/pkgconfig:/usr/local/lib/pkgconfig:/usr/local/share/pkgconfig:/usr/lib/x86_64-linux-gnu/pkgconfig:/usr/lib/pkgconfig:/usr/share/pkgconfig:/usr/lib64/pkgconfig"
# Prefer the distribution's tools: the workspace's nasm 3.01 is not used for
# FFmpeg's assembly; the system nasm 2.16 builds the x86 sources reliably.
export PATH="$PATH:$WORKSPACE/bin"

rm -rf "$BUILD_DIR" "$PREFIX"
mkdir -p "$BUILD_DIR" "$PREFIX/lib/pkgconfig" "$PREFIX/include"

# Install Bånder Audio Core's static PIC archive, public headers and pkg-config
# file into the exported prefix so the prefix is self-contained.
if [ ! -f "$WORKSPACE/lib/libbac.a" ] || [ ! -d "$WORKSPACE/include/bac" ]; then
    echo "libbac static library or headers are missing from $WORKSPACE" >&2
    exit 1
fi
cp "$WORKSPACE/lib/libbac.a" "$PREFIX/lib/libbac.a"
cp -a "$WORKSPACE/include/bac" "$PREFIX/include/bac"
if [ -f "$WORKSPACE/lib/pkgconfig/bac.pc" ]; then
    sed -E -e "s#^prefix=.*#prefix=$PREFIX#" \
        -e "s#^libdir=.*#libdir=$PREFIX/lib#" \
        -e "s#^includedir=.*#includedir=$PREFIX/include#" \
        "$WORKSPACE/lib/pkgconfig/bac.pc" > "$PREFIX/lib/pkgconfig/bac.pc"
fi
export PKG_CONFIG_PATH="$PREFIX/lib/pkgconfig:$PKG_CONFIG_PATH"

apply_patch() {
    local patch="$1"
    if [ ! -f "$patch" ]; then
        echo "FFmpeg patch is missing: $patch" >&2
        exit 1
    fi
    if git apply --reverse --check "$patch" >/dev/null 2>&1; then
        echo "FFmpeg patch already applied: $(basename "$patch")"
        return
    fi
    git apply --check "$patch"
    git apply "$patch"
}

FFMPEG_SRC="$(ls -d "$PACKAGES"/FFmpeg-* | head -1)"
cd "$FFMPEG_SRC"
{ make distclean || true; } >/dev/null
printf '%s\n' 8.1 > VERSION

# Apply the repository's FFmpeg patches in this stage rather than inheriting
# ffmpeg-final's server configuration and binaries.
if [ ! -d "$BAC_DIR/libavcodec" ]; then
    echo "libbac wrapper sources are missing at $BAC_DIR/libavcodec" >&2
    exit 1
fi
cp "$BAC_DIR"/libavcodec/*.c libavcodec/
apply_patch "$BAC_DIR/ffmpeg-8.1-libbac.patch"
apply_patch "$DISC_PATCH"

# Workspace libraries copied from the builder stages were installed into /dist
# before being merged here; point their pkg-config files at the workspace.
sed -i "s#/dist#$WORKSPACE#g" "$WORKSPACE"/lib/pkgconfig/*.pc

CONFIGURE_ARGS=(
    "--prefix=$PREFIX"
    "--pkgconfigdir=$PREFIX/lib/pkgconfig"
    "--pkg-config-flags=--static"
    "--enable-shared"
    "--disable-static"
    "--enable-pthreads"
    "--disable-debug"
    "--enable-version3"
    "--enable-libbac"
    "--enable-openssl"
    "--enable-libdav1d"
    "--enable-libsvtav1"
    "--enable-librav1e"
    "--enable-libvpx"
    "--enable-libaom"
    "--enable-libzimg"
    "--enable-lv2"
    "--enable-libopencore_amrnb"
    "--enable-libopencore_amrwb"
    "--enable-libmp3lame"
    "--enable-libopus"
    "--enable-libvorbis"
    "--enable-libtheora"
    "--enable-libsoxr"
    "--enable-libjxl"
    "--enable-libwebp"
    "--enable-libfreetype"
    "--enable-vapoursynth"
    "--enable-libsrt"
    "--enable-libzvbi"
    "--enable-libzmq"
    "--enable-vulkan"
    "--enable-libglslang"
    "--enable-amf"
    "--enable-opencl"
    "--enable-vaapi"
    "--enable-libdrm"
    "--disable-xlib"
    "--disable-libxcb"
    "--disable-libxml2"
    "--disable-libbluray"
    "--enable-cuda-llvm"
    "--enable-ffnvcodec"
    "--enable-nvenc"
    "--enable-nvdec"
    "--enable-cuvid"
    "--enable-libvpl"
    "--enable-libfribidi"
    "--enable-libharfbuzz"
    "--enable-libass"
    "--enable-chromaprint"
    "--enable-libspeex"
    "--enable-libtwolame"
    "--enable-libvmaf"
    "--enable-libplacebo"
    "--enable-librist"
    "--disable-ffplay"
    "--disable-doc"
    "--disable-htmlpages"
    "--disable-manpages"
    "--disable-podpages"
    "--disable-txtpages"
    "--extra-cflags=-I$WORKSPACE/include -Wno-int-conversion -I$WORKSPACE/include/lilv-0"
    "--extra-ldflags=-L$WORKSPACE/lib"
    "--extra-libs=-ldl -lpthread -lm -lz -llcms2 -lstdc++"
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
    echo "Target: linux $ARCH"
    echo "FFmpeg: 8.1 from docker/ffmpeg (libbac and disc playlist patches; shared LGPL-2.1-or-later client build)"
    echo "FFmpeg configuration: --enable-shared --disable-static --enable-libbac --enable-libplacebo --enable-openssl --enable-vaapi --enable-vulkan --enable-version3"
    echo "License manifest:"
    echo "  - Bånder Audio Core (libbac): Apache-2.0"
    echo "  - FFmpeg 8.1: LGPL-2.1-or-later (no GPL or non-free components)"
    echo "  - libplacebo: LGPL-2.1-or-later"
    echo "  - libmpv $MPV_VERSION: LGPL-2.1-or-later (-Dgpl=false, -Dlibmpv=true)"
    echo "libbac: $(pkg-config --modversion bac)"
    echo "libplacebo: $(pkg-config --modversion libplacebo)"
    echo "libmpv: $MPV_VERSION (-Dgpl=false, -Dlibmpv=true)"
    echo "mpv source: $MPV_URL"
    echo "mpv sha256: $MPV_SHA256"
    "$PREFIX/bin/ffmpeg" -hide_banner -version | sed -n '1,4p'
    "$PREFIX/bin/mpv" --no-config --version | sed -n '1,3p'
} > "$PREFIX/share/baander-qt-media/provenance.txt"

echo "Qt media prefix installed at $PREFIX"
