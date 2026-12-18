#!/usr/bin/env bash
# Builds the pinned decode-only LGPL FFmpeg and LGPL libmpv into one prefix.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
# shellcheck source=versions.env
source "$script_dir/versions.env"

usage() {
    cat <<'EOF'
Usage: build-lgpl-media.sh --prefix DIR [--work DIR] [--jobs N]

Downloads, verifies and builds the pinned FFmpeg (without encoders, GPL or
nonfree components) and libmpv (-Dgpl=false) into DIR. A stamp in DIR skips
the build when the pinned sources and this script are unchanged.
EOF
}

prefix=""
work="${TMPDIR:-/tmp}/baander-qt-lgpl-media"
jobs="$(nproc 2>/dev/null || echo 2)"

while [ "$#" -gt 0 ]; do
    case "$1" in
        --prefix)
            prefix="${2:-}"
            shift 2
            ;;
        --work)
            work="${2:-}"
            shift 2
            ;;
        --jobs)
            jobs="${2:-}"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

if [ -z "$prefix" ]; then
    echo "--prefix is required" >&2
    usage >&2
    exit 2
fi

mkdir -p "$(dirname "$prefix")" "$work"
prefix="$(cd "$(dirname "$prefix")" && pwd)/$(basename "$prefix")"
work="$(cd "$work" && pwd)"

# Changing either the pins or the build rules must invalidate a cached prefix.
stamp_value="$(
    {
        cat "$script_dir/versions.env"
        cat "$script_dir/build-lgpl-media.sh"
    } | sha256sum | awk '{print $1}'
)"
stamp_file="$prefix/share/baander-qt-lgpl-media/stamp"

has_libmpv=false
for dir in "$prefix/lib" "$prefix/lib64"; do
    if [ -e "$dir/libmpv.so" ]; then
        has_libmpv=true
    fi
done
if [ -f "$stamp_file" ] && [ "$(cat "$stamp_file")" = "$stamp_value" ] \
    && [ -x "$prefix/bin/ffmpeg" ] && [ -x "$prefix/bin/mpv" ] && [ "$has_libmpv" = true ]; then
    echo "LGPL media build already present at $prefix"
    exit 0
fi

downloads="$work/downloads"
sources="$work/src"
builds="$work/build"
mkdir -p "$downloads" "$sources" "$builds"

fetch() {
    local url="$1" archive="$2" expected="$3"
    if [ -f "$archive" ] && printf '%s  %s\n' "$expected" "$archive" | sha256sum --check --status; then
        return
    fi
    echo "Fetching $url"
    curl --fail --location --silent --show-error --retry 3 --retry-delay 2 \
        --output "$archive.tmp" "$url"
    printf '%s  %s\n' "$expected" "$archive.tmp" | sha256sum --check --status \
        || { echo "checksum mismatch for $url" >&2; exit 1; }
    mv "$archive.tmp" "$archive"
}

ffmpeg_archive="$downloads/ffmpeg-$FFMPEG_VERSION.tar.xz"
mpv_archive="$downloads/mpv-$MPV_VERSION.tar.gz"
fetch "$FFMPEG_URL" "$ffmpeg_archive" "$FFMPEG_SHA256"
fetch "$MPV_URL" "$mpv_archive" "$MPV_SHA256"

rm -rf "$sources/ffmpeg-$FFMPEG_VERSION" "$sources/mpv-$MPV_VERSION"
tar -xJf "$ffmpeg_archive" -C "$sources"
tar -xzf "$mpv_archive" -C "$sources"

# A stale or interrupted install is never reused; the stamp is written last.
rm -rf "$prefix"
mkdir -p "$prefix"

ffmpeg_build="$builds/ffmpeg-$FFMPEG_VERSION"
rm -rf "$ffmpeg_build"
mkdir -p "$ffmpeg_build"
(
    cd "$ffmpeg_build"
    "$sources/ffmpeg-$FFMPEG_VERSION/configure" \
        --prefix="$prefix" \
        --libdir="$prefix/lib" \
        --enable-pic \
        --enable-shared \
        --disable-static \
        --disable-doc \
        --disable-debug \
        --disable-ffplay \
        --disable-encoders \
        --disable-muxers \
        --enable-muxer=spdif \
        --disable-autodetect \
        --enable-zlib \
        --enable-openssl \
        --enable-libdav1d \
        --enable-vaapi \
        --enable-vulkan \
        --enable-protocol=https \
        --enable-protocol=tls
    make -j"$jobs"
    make install
)

mpv_build="$builds/mpv-$MPV_VERSION"
rm -rf "$mpv_build"
mkdir -p "$mpv_build"
export PKG_CONFIG_PATH="$prefix/lib/pkgconfig${PKG_CONFIG_PATH:+:$PKG_CONFIG_PATH}"
# mpv's build runs the freshly built player for its desktop file.
export LD_LIBRARY_PATH="$prefix/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
meson setup "$mpv_build" "$sources/mpv-$MPV_VERSION" \
    --prefix="$prefix" \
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
    -Duchardet=disabled \
    -Dzimg=disabled \
    -Dsixel=disabled \
    -Dvapoursynth=disabled \
    -Dmanpage-build=disabled \
    -Dhtml-build=disabled \
    -Dpdf-build=disabled \
    -Dtests=false \
    -Dbuild-date=false \
    '-Dc_link_args=-Wl,-rpath,$ORIGIN'
meson compile -C "$mpv_build" -j "$jobs"
meson install -C "$mpv_build"

bash "$script_dir/check-lgpl-media.sh" --prefix "$prefix"

mkdir -p "$(dirname "$stamp_file")"
printf '%s\n' "$stamp_value" > "$stamp_file"
echo "LGPL media build installed at $prefix"
