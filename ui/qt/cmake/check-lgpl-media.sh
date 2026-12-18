#!/usr/bin/env bash
# Checks the licence configuration and required features of the FFmpeg and libmpv build.
set -euo pipefail

usage() {
    cat <<'EOF'
Usage: check-lgpl-media.sh --prefix DIR

Fails unless the FFmpeg in DIR is configured without GPL or nonfree options,
has no encoders, and provides the required demuxers, decoders, protocols,
filters and hardware accelerations, and unless libmpv reports a non-GPL LGPL
build with the required outputs and hardware acceleration.
EOF
}

prefix=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        --prefix)
            prefix="${2:-}"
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

if [ -z "$prefix" ] || [ ! -d "$prefix" ]; then
    echo "--prefix must name an existing install prefix" >&2
    usage >&2
    exit 2
fi
prefix="$(cd "$prefix" && pwd)"

lib_dirs=()
for dir in "$prefix/lib" "$prefix/lib64"; do
    if [ -d "$dir" ]; then
        lib_dirs+=("$dir")
    fi
done
if [ "${#lib_dirs[@]}" -eq 0 ]; then
    echo "no lib directory in $prefix" >&2
    exit 1
fi
export LD_LIBRARY_PATH="$(IFS=:; echo "${lib_dirs[*]}")${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

fail() {
    echo "licence check failed: $*" >&2
    exit 1
}

require_line() {
    local description="$1" pattern="$2" input="$3"
    if ! grep -Eq -- "$pattern" <<<"$input"; then
        fail "$description is missing"
    fi
}

forbidden() {
    local description="$1" pattern="$2" input="$3"
    if grep -Eq -- "$pattern" <<<"$input"; then
        fail "$description is present"
    fi
}

ffmpeg="$prefix/bin/ffmpeg"
mpv="$prefix/bin/mpv"
[ -x "$ffmpeg" ] || fail "ffmpeg executable is missing at $ffmpeg"
[ -x "$mpv" ] || fail "mpv executable is missing at $mpv"
find "${lib_dirs[@]}" -maxdepth 1 -name 'libmpv.so*' | grep -q . || fail "libmpv.so is missing"

ffmpeg_version="$("$ffmpeg" -hide_banner -version 2>&1)"
require_line "FFmpeg configuration line" 'configuration:' "$ffmpeg_version"
forbidden "GPL build option" '--enable-gpl' "$ffmpeg_version"
forbidden "nonfree build option" '--enable-nonfree' "$ffmpeg_version"

encoders="$("$ffmpeg" -hide_banner -encoders 2>&1)"
if awk '
    /^[[:space:]]*-+[[:space:]]*$/ { seen = 1; next }
    seen && NF >= 2 && $1 ~ /^[A-Z.]{6}$/ && $2 != "=" { found = 1 }
    END { exit found ? 0 : 1 }
' <<<"$encoders"; then
    fail "FFmpeg has an enabled encoder"
fi

muxers="$("$ffmpeg" -hide_banner -muxers 2>&1)"
require_line "spdif muxer" '^[[:space:]]*[A-Z.]+[[:space:]]+spdif([[:space:]]|$)' "$muxers"

protocols="$("$ffmpeg" -hide_banner -protocols 2>&1)"
require_line "https protocol" '^[[:space:]]*https[[:space:]]*$' "$protocols"
require_line "tls protocol" '^[[:space:]]*tls[[:space:]]*$' "$protocols"

filters="$("$ffmpeg" -hide_banner -filters 2>&1)"
for filter in equalizer biquad volume alimiter; do
    require_line "$filter filter" "^[[:space:]]*[A-Z.]+[[:space:]]+$filter([[:space:]]|$)" "$filters"
done

decoders="$("$ffmpeg" -hide_banner -decoders 2>&1)"
for decoder in h264 hevc av1 aac ac3 eac3 dca truehd flac opus vorbis mp3 mpeg2video vp9; do
    require_line "$decoder decoder" "^[[:space:]]*[A-Z.]+[[:space:]]+$decoder([[:space:]]|$)" "$decoders"
done

hwaccels="$("$ffmpeg" -hide_banner -hwaccels 2>&1)"
for hwaccel in vaapi vulkan; do
    require_line "$hwaccel hwaccel" "^[[:space:]]*$hwaccel[[:space:]]*$" "$hwaccels"
done

mpv_version="$("$mpv" --no-config -v --version 2>&1)"
features="$(sed -n 's/.*List of enabled features: //p' <<<"$mpv_version")"
[ -n "$features" ] || fail "mpv did not report its enabled features"
for feature in vulkan libplacebo wayland pipewire alsa vaapi vaapi-wayland; do
    case " $features " in
        *" $feature "*) ;;
        *) fail "libmpv feature $feature is missing" ;;
    esac
done
case " $features " in
    *" gpl "*) fail "libmpv reports a GPL build" ;;
esac
[[ "$mpv_version" == *"-Dgpl=false"* ]] || fail "libmpv configuration lacks -Dgpl=false"
[[ "$mpv_version" == *"-Dlibmpv=true"* ]] || fail "mpv configuration lacks -Dlibmpv=true"

vo_help="$("$mpv" --no-config --vo=help 2>&1 || true)"
require_line "gpu-next video output" '^[[:space:]]*gpu-next([[:space:]]|$)' "$vo_help"

ao_help="$("$mpv" --no-config --ao=help 2>&1 || true)"
require_line "pipewire audio output" '^[[:space:]]*pipewire([[:space:]]|$)' "$ao_help"
require_line "alsa audio output" '^[[:space:]]*alsa([[:space:]]|$)' "$ao_help"

hwdec_help="$("$mpv" --no-config --hwdec=help 2>&1 || true)"
require_line "vaapi hardware decoding" '^[[:space:]]*vaapi([[:space:]]|$)' "$hwdec_help"
require_line "vulkan hardware decoding" '^[[:space:]]*vulkan([[:space:]]|$)' "$hwdec_help"

libmpv_path="$(find "${lib_dirs[@]}" -maxdepth 1 -name 'libmpv.so' -print -quit)"
if [ -z "$libmpv_path" ]; then
    libmpv_path="$(find "${lib_dirs[@]}" -maxdepth 1 -name 'libmpv.so.2' -print -quit)"
fi
[ -n "$libmpv_path" ] || fail "libmpv shared library is missing"
ldd_output="$(ldd "$libmpv_path" 2>/dev/null || true)"
linked_avcodec="$(awk '/libavcodec\.so/ { print $3; found = 1 } END { exit found ? 0 : 1 }' <<<"$ldd_output" || true)"
if [ -z "$linked_avcodec" ]; then
    fail "libmpv does not link libavcodec"
fi
case "$linked_avcodec" in
    "$prefix"/lib/*|"$prefix"/lib64/*) ;;
    *) fail "libmpv links libavcodec from outside the prefix: $linked_avcodec" ;;
esac

echo "LGPL media check passed: FFmpeg $(printf '%s\n' "$ffmpeg_version" | sed -n '1s/^ffmpeg version \([^ ]*\).*/\1/p'), libmpv features: $features"
