#!/usr/bin/env bash
# Checks that a Qt media prefix carries this repository's FFmpeg build and
# libmpv with the codecs, protocols, filters, hardware accelerations and
# features the client requires. It makes no LGPL claim: the prefix uses the
# project's own GPL/non-free FFmpeg build.
set -euo pipefail

usage() {
    cat <<'EOF'
Usage: qt-media-check.sh --prefix DIR

Fails unless DIR contains libmpv and our shared FFmpeg libraries and tools,
FFmpeg 8.1 reports the libbac, libfdk-aac, libplacebo, VA-API, Vulkan and
OpenSSL features, the required codecs, protocols, filters and muxer are
present, and libmpv reports its enabled feature list and hardware decoding
modes.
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
    echo "qt media check failed: $*" >&2
    exit 1
}

require_line() {
    local description="$1" pattern="$2" input="$3"
    if ! grep -Eq -- "$pattern" <<<"$input"; then
        fail "$description is missing"
    fi
}

ffmpeg="$prefix/bin/ffmpeg"
ffprobe="$prefix/bin/ffprobe"
mpv="$prefix/bin/mpv"
[ -x "$ffmpeg" ] || fail "ffmpeg executable is missing at $ffmpeg"
[ -x "$ffprobe" ] || fail "ffprobe executable is missing at $ffprobe"
[ -x "$mpv" ] || fail "mpv executable is missing at $mpv"
for dir in "${lib_dirs[@]}"; do
    find "$dir" -maxdepth 1 -name 'libmpv.so*' -print -quit | grep -q . || continue
    break
done
[ -n "$(find "${lib_dirs[@]}" -maxdepth 1 \( -name 'libmpv.so' -o -name 'libmpv.so.2' \) -print -quit)" ] \
    || fail "libmpv.so is missing"
[ -f "$prefix/include/mpv/client.h" ] || fail "mpv/client.h is missing"
[ -f "$prefix/include/libavformat/avformat.h" ] || fail "libavformat headers are missing"
for pc in libavformat libavcodec libavutil libswresample; do
    PKG_CONFIG_PATH="$prefix/lib/pkgconfig" pkg-config --exists "$pc" \
        || fail "$pc pkg-config file is missing"
done

ffmpeg_version="$("$ffmpeg" -hide_banner -version 2>&1)"
require_line "FFmpeg configuration line" '^configuration:' "$ffmpeg_version"
[[ "$ffmpeg_version" == *"ffmpeg version 8.1"* ]] \
    || fail "FFmpeg is not version 8.1: $(head -1 <<<"$ffmpeg_version")"
for option in --enable-libbac --enable-libfdk-aac --enable-libplacebo --enable-openssl \
    --enable-vaapi --enable-vulkan --enable-libdav1d --enable-gpl --enable-nonfree; do
    [[ "$ffmpeg_version" == *"$option"* ]] || fail "FFmpeg configuration lacks $option"
done

encoders="$("$ffmpeg" -hide_banner -encoders 2>&1)"
decoders="$("$ffmpeg" -hide_banner -decoders 2>&1)"
for codec in libbac libfdk_aac; do
    require_line "$codec encoder" "^[[:space:]]*[A-Z.]+[[:space:]]+$codec([[:space:]]|$)" "$encoders"
    require_line "$codec decoder" "^[[:space:]]*[A-Z.]+[[:space:]]+$codec([[:space:]]|$)" "$decoders"
done

muxers="$("$ffmpeg" -hide_banner -muxers 2>&1)"
require_line "spdif muxer" '^[[:space:]]*[A-Z.]+[[:space:]]+spdif([[:space:]]|$)' "$muxers"

protocols="$("$ffmpeg" -hide_banner -protocols 2>&1)"
require_line "https protocol" '^[[:space:]]*https[[:space:]]*$' "$protocols"
require_line "tls protocol" '^[[:space:]]*tls[[:space:]]*$' "$protocols"

filters="$("$ffmpeg" -hide_banner -filters 2>&1)"
for filter in equalizer biquad volume alimiter libplacebo; do
    require_line "$filter filter" "^[[:space:]]*[A-Z.]+[[:space:]]+$filter([[:space:]]|$)" "$filters"
done

for decoder in h264 hevc av1 aac ac3 eac3 dca truehd flac opus vorbis mp3 mpeg2video vp9; do
    require_line "$decoder decoder" "^[[:space:]]*[A-Z.]+[[:space:]]+$decoder([[:space:]]|$)" "$decoders"
done

hwaccels="$("$ffmpeg" -hide_banner -hwaccels 2>&1)"
for hwaccel in vaapi vulkan; do
    require_line "$hwaccel hwaccel" "^[[:space:]]*$hwaccel[[:space:]]*$" "$hwaccels"
done

# Encode short tones through both project codecs and the lavfi chain the
# music engine builds, and write an AC-3 stream into the spdif muxer.
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
"$ffmpeg" -hide_banner -v error -y -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=0.2" \
    -c:a libfdk_aac -b:a 128k -f adts "$work/fdk.aac" \
    || fail "libfdk_aac encode failed"
[ -s "$work/fdk.aac" ] || fail "libfdk_aac produced no output"
"$ffmpeg" -hide_banner -v error -y -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=0.2" \
    -c:a libbac -b:a 128k -f adts "$work/bac.aac" \
    || fail "libbac encode failed"
[ -s "$work/bac.aac" ] || fail "libbac produced no output"
"$ffmpeg" -hide_banner -v error -y -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=0.2" \
    -af "equalizer=f=1000:t=q:w=1:g=2,biquad=b0=0.5:b1=0.1:b2=0.2:a0=1:a1=0.2:a2=0.1,volume=0.5,alimiter=limit=0.9" \
    -f null - || fail "equalizer/biquad/volume/alimiter chain failed"
"$ffmpeg" -hide_banner -v error -y -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=0.2" \
    -c:a ac3 -f spdif "$work/tone.spdif" || fail "spdif muxer failed"
[ -s "$work/tone.spdif" ] || fail "spdif muxer produced no output"

# libplacebo runs on the Vulkan device FFmpeg creates. Use the Dolby Vision
# reference picture from the ffmpeg-final stage when a build stage has it;
# the capability list above already proves the filter is compiled in.
if [ -f /opt/baander/dolby-vision/reference.mkv ]; then
    "$ffmpeg" -hide_banner -nostdin -v error \
        -init_hw_device vulkan=pl:llvmpipe -filter_hw_device pl \
        -i /opt/baander/dolby-vision/reference.mkv \
        -vf "libplacebo=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv:format=yuv420p" \
        -f null - || fail "libplacebo Vulkan filter failed"
fi

mpv_version="$("$mpv" --no-config -v --version 2>&1)"
mpv_features="$(sed -n 's/.*List of enabled features: //p' <<<"$mpv_version")"
[ -n "$mpv_features" ] || fail "mpv did not report its enabled features"
for feature in vulkan libplacebo wayland pipewire alsa vaapi vaapi-wayland; do
    case " $mpv_features " in
        *" $feature "*) ;;
        *) fail "libmpv feature $feature is missing" ;;
    esac
done
[[ "$mpv_version" == *"-Dlibmpv=true"* ]] || fail "mpv configuration lacks -Dlibmpv=true"
[[ "$mpv_version" == *"-Dgpl=false"* ]] || fail "mpv configuration lacks -Dgpl=false"

vo_help="$("$mpv" --no-config --vo=help 2>&1 || true)"
require_line "gpu-next video output" '^[[:space:]]*gpu-next([[:space:]]|$)' "$vo_help"
ao_help="$("$mpv" --no-config --ao=help 2>&1 || true)"
require_line "pipewire audio output" '^[[:space:]]*pipewire([[:space:]]|$)' "$ao_help"
require_line "alsa audio output" '^[[:space:]]*alsa([[:space:]]|$)' "$ao_help"
hwdec_help="$("$mpv" --no-config --hwdec=help 2>&1 || true)"
require_line "vaapi hardware decoding" '^[[:space:]]*vaapi([[:space:]]|$)' "$hwdec_help"
require_line "vulkan hardware decoding" '^[[:space:]]*vulkan([[:space:]]|$)' "$hwdec_help"
gpu_api_help="$("$mpv" --no-config --gpu-api=help 2>&1 || true)"
require_line "opengl GPU API" '^[[:space:]]*opengl([[:space:]]|$)' "$gpu_api_help"
require_line "vulkan GPU API" '^[[:space:]]*vulkan([[:space:]]|$)' "$gpu_api_help"

libmpv_path=""
for dir in "${lib_dirs[@]}"; do
    if [ -e "$dir/libmpv.so.2" ]; then
        libmpv_path="$dir/libmpv.so.2"
    elif [ -e "$dir/libmpv.so" ]; then
        libmpv_path="$dir/libmpv.so"
    fi
done
[ -n "$libmpv_path" ] || fail "libmpv shared library is missing"
libmpv_runpath="$(readelf -d "$libmpv_path" | awk '/RUNPATH|RPATH/ { print $NF }')"
[[ "$libmpv_runpath" == *'$ORIGIN'* ]] || fail "libmpv lacks the \$ORIGIN runpath: $libmpv_runpath"
ffmpeg_runpath="$(readelf -d "$ffmpeg" | awk '/RUNPATH|RPATH/ { print $NF }')"
[[ "$ffmpeg_runpath" == *'$ORIGIN/../lib'* ]] || fail "ffmpeg lacks the \$ORIGIN/../lib runpath: $ffmpeg_runpath"
ldd_output="$(ldd "$libmpv_path" 2>&1)"
linked_avcodec="$(awk '/libavcodec\.so/ { print $3; found = 1 } END { exit found ? 0 : 1 }' <<<"$ldd_output" || true)"
[ -n "$linked_avcodec" ] || fail "libmpv does not link libavcodec ($ldd_output)"
resolved_avcodec="$(readlink -f "$linked_avcodec")"
case "$resolved_avcodec" in
    "$(readlink -f "${lib_dirs[0]}")"/*) ;;
    *) fail "libmpv links libavcodec from outside the prefix: $resolved_avcodec" ;;
esac

[ -f "$prefix/share/baander-qt-media/provenance.txt" ] \
    || fail "prefix provenance file is missing"
grep -q 'FFmpeg: 8.1' "$prefix/share/baander-qt-media/provenance.txt" \
    || fail "provenance does not name FFmpeg 8.1"

echo "Qt media check passed: FFmpeg $(printf '%s\n' "$ffmpeg_version" | sed -n '1s/^ffmpeg version \([^ ]*\).*/\1/p'), libmpv features: $mpv_features"
