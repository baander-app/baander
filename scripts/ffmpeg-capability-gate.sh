#!/usr/bin/env bash
# Checks an FFmpeg binary for the selected hardware capabilities, codecs, filters,
# bitstream filters, muxers, demuxers, input protocols, VMAF models, encoder
# abilities and Vulkan devices, and checks that its shared objects resolve.
#
#   ffmpeg-capability-gate.sh <ffmpeg-binary> <expected-capabilities.txt>
#
# The expected file lists one capability per line: `hwaccel <name>`,
# `encoder <name>`, `decoder <name>`, `filter <name>`, `bsf <name>`, `muxer <name>`,
# `demuxer <name>`, `input_protocol <name>`, `vmaf_model <version>` (libvmaf loads
# the built-in model and scores with it), `encode_10bit <encoder>` (the encoder
# writes 10-bit 4:2:0 video), `encoder_option <encoder> <option>` (the encoder
# lists the private option) or `vulkan_device <name>` (FFmpeg creates a Vulkan
# device whose name contains <name>).
# ffprobe is expected beside ffmpeg.
set -euo pipefail

FFMPEG=${1:?ffmpeg binary}
EXPECTED=${2:?expected capabilities file}
FFPROBE="$(dirname "$FFMPEG")/ffprobe"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

missing=0
hwaccels=$("$FFMPEG" -hide_banner -hwaccels | tail -n +2)
encoders=$("$FFMPEG" -hide_banner -encoders | awk 'NR > 10 || /^ [VAS]/ { print $2 }')
decoders=$("$FFMPEG" -hide_banner -decoders | awk 'NR > 10 || /^ [VAS]/ { print $2 }')
filters=$("$FFMPEG" -hide_banner -filters | awk 'NR > 8 { print $2 }')
bsfs=$("$FFMPEG" -hide_banner -bsfs | tail -n +2)
muxers=$("$FFMPEG" -hide_banner -muxers | awk '$1 ~ /E/ { print $2 }' | tr ',' '\n')
demuxers=$("$FFMPEG" -hide_banner -demuxers | awk '$1 ~ /D/ { print $2 }' | tr ',' '\n')
input_protocols=$("$FFMPEG" -hide_banner -protocols | awk '$1 == "Input:" { input = 1; next } $1 == "Output:" { input = 0 } input { print $1 }')

# A model is looked up by version when the filter initialises, so scoring two
# frames against themselves fails for a model the build left out. The frames are
# 360 lines high: FFmpeg 8.1 crashes when a v1 model's SpEED feature scores
# frames under its floor, 266 lines for 5d0h and 160 for 3d0h and 1d5h_2160.
scores_with_vmaf_model() {
  local log="$WORK/vmaf-$1.log"
  "$FFMPEG" -hide_banner -nostdin -nostats -v info -f lavfi -i testsrc2=size=640x360:rate=25:duration=0.08 \
    -lavfi "split[main][reference];[main][reference]libvmaf=model=version=$1" -f null - >"$log" 2>&1 \
    && grep -q 'VMAF score: ' "$log" \
    || { tail -n 5 "$log" >&2; return 1; }
}

# The encoder library decides the bit depths it accepts at its own build time;
# ffprobe reads back the pixel format the encoder wrote.
encodes_10bit() {
  local output="$WORK/$1.mkv" log="$WORK/$1.log"
  "$FFMPEG" -hide_banner -nostdin -v error -y -f lavfi -i testsrc2=size=320x240:rate=25:duration=0.2 \
    -pix_fmt yuv420p10le -c:v "$1" "$output" >"$log" 2>&1 \
    && [ "$("$FFPROBE" -v error -select_streams v:0 -show_entries stream=pix_fmt -of csv=p=0 "$output")" = yuv420p10le ] \
    || { tail -n 5 "$log" >&2; return 1; }
}

# FFmpeg loads the Vulkan loader with dlopen and the loader loads the driver, so
# ldd shows neither; creating the device proves that both resolve.
creates_vulkan_device() {
  local log="$WORK/vulkan-$1.log"
  "$FFMPEG" -hide_banner -nostdin -v verbose -init_hw_device "vulkan=gate:$1" \
    -f lavfi -i nullsrc=size=16x16:duration=0.04 -f null - >"$log" 2>&1 \
    && grep -q "Device [0-9]* selected: .*$1" "$log" \
    || { tail -n 5 "$log" >&2; return 1; }
}

# Here-strings, not `echo | grep -q`: grep -q exits at its first match, and under
# pipefail the writer's SIGPIPE (141) would read as a missing capability.
while read -r kind name option; do
  case "$kind" in
    ''|'#'*) continue ;;
    hwaccel) grep -qx "$name" <<<"$hwaccels" || { echo "gate: missing hwaccel $name" >&2; missing=1; } ;;
    encoder) grep -qx "$name" <<<"$encoders" || { echo "gate: missing encoder $name" >&2; missing=1; } ;;
    decoder) grep -qx "$name" <<<"$decoders" || { echo "gate: missing decoder $name" >&2; missing=1; } ;;
    filter) grep -qx "$name" <<<"$filters" || { echo "gate: missing filter $name" >&2; missing=1; } ;;
    bsf) grep -qx "$name" <<<"$bsfs" || { echo "gate: missing bitstream filter $name" >&2; missing=1; } ;;
    muxer) grep -qx "$name" <<<"$muxers" || { echo "gate: missing muxer $name" >&2; missing=1; } ;;
    demuxer) grep -qx "$name" <<<"$demuxers" || { echo "gate: missing demuxer $name" >&2; missing=1; } ;;
    input_protocol) grep -qx "$name" <<<"$input_protocols" || { echo "gate: missing input protocol $name" >&2; missing=1; } ;;
    vmaf_model) scores_with_vmaf_model "$name" || { echo "gate: missing VMAF model $name" >&2; missing=1; } ;;
    encode_10bit) encodes_10bit "$name" || { echo "gate: $name cannot encode 10-bit video" >&2; missing=1; } ;;
    encoder_option)
      help=$("$FFMPEG" -hide_banner -h "encoder=$name" </dev/null)
      grep -qE "^ +-${option} " <<<"$help" || { echo "gate: missing option -$option of encoder $name" >&2; missing=1; } ;;
    vulkan_device) creates_vulkan_device "$name" || { echo "gate: no Vulkan device $name" >&2; missing=1; } ;;
    *) echo "gate: unknown entry '$kind $name' in $EXPECTED" >&2; exit 2 ;;
  esac
done < "$EXPECTED"

for bin in "$FFMPEG" "$FFPROBE"; do
  [ -x "$bin" ] || { echo "gate: $bin is not executable" >&2; exit 2; }
  # ldd exits 1 for a static binary, which has nothing to resolve.
  libraries=$(ldd "$bin" || true)
  if grep -q 'not found' <<<"$libraries"; then
    echo "gate: $bin has unresolved shared objects:" >&2
    grep 'not found' <<<"$libraries" >&2
    missing=1
  fi
done

if [ "$missing" != 0 ]; then
  echo "gate: FAIL" >&2
  exit 1
fi
echo "gate: OK ($(grep -c -E '^(hwaccel|encoder|decoder|filter|bsf|muxer|demuxer|input_protocol|vmaf_model|encode_10bit|encoder_option|vulkan_device) ' "$EXPECTED") capabilities present, shared objects resolved)"
