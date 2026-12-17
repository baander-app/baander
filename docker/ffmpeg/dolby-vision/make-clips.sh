#!/usr/bin/env bash
# Builds the Dolby Vision known-answer clips and the picture they were made from, in two
# steps: the pictures step runs PHP and the clips step FFmpeg, so the FFmpeg image's build
# runs them in two stages and its image holds no PHP.
#
#   make-clips.sh pictures <dovi_tool-binary> <pictures-dir>
#   make-clips.sh clips <ffmpeg-binary> <dovi_tool-binary> <pictures-dir> <output-dir>
#
# The pictures step writes the RPUs (rpu-5.bin, rpu-8.1.bin) and the raw pictures
# (reference.yuv, ipt.yuv) to <pictures-dir>; the clips step encodes them and injects the
# RPUs. Each output file holds 8 frames of one 640x360 10-bit picture at 24 fps, coded
# losslessly. The two clips are HEVC Main10 with an RPU per frame and a DOVI configuration
# record.
#   reference.mkv   the original picture, PQ BT.2020 in limited range, as FFV1;
#   profile5.mp4    the picture converted to IPT-PQ-c2, with identity reshaping. A
#                   decoder that applies the RPU gives back the reference picture; one
#                   that ignores it shows IPT as YCbCr.
#   profile8.1.mp4  the reference picture as an HDR10 base layer, with a profile 8.1 RPU
#                   whose reshaping is the identity. Its base layer is the reference
#                   picture.
set -euo pipefail

HERE=$(dirname "$(readlink -f "$0")")
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

WIDTH=640
HEIGHT=360
FRAMES=8
RATE=24
RAW=(-f rawvideo -pix_fmt yuv420p10le -video_size "${WIDTH}x${HEIGHT}" -framerate "$RATE")
HDR10=(-color_range tv -colorspace bt2020nc -color_primaries bt2020 -color_trc smpte2084)

# dovi_tool fills each profile's matrices and identity polynomial reshaping; the L6
# block states a 1000-nit mastering display, as the HDR10 base layer's SEI does.
pictures() {
  local dovi_tool=${1:?dovi_tool binary} pictures=${2:?pictures directory} profile
  mkdir -p "$pictures"
  for profile in 5 8.1; do
    cat >"$WORK/rpu-$profile.json" <<EOF
{
  "cm_version": "V29",
  "profile": "$profile",
  "length": $FRAMES,
  "level6": {
    "max_display_mastering_luminance": 1000,
    "min_display_mastering_luminance": 1,
    "max_content_light_level": 1000,
    "max_frame_average_light_level": 400
  }
}
EOF
    "$dovi_tool" generate --json "$WORK/rpu-$profile.json" --rpu-out "$pictures/rpu-$profile.bin"
  done
  "$dovi_tool" info --input "$pictures/rpu-5.bin" --frame 0 | sed -n '/^{/,$p' >"$WORK/rpu-5.json"

  php "$HERE/profile5-picture.php" "$WORK/rpu-5.json" "$WIDTH" "$HEIGHT" "$FRAMES" \
    "$pictures/reference.yuv" "$pictures/ipt.yuv"
  ls -l "$pictures"
}

clips() {
  local ffmpeg=${1:?ffmpeg binary} dovi_tool=${2:?dovi_tool binary} pictures=${3:?pictures directory} out=${4:?output directory}

  # A raw HEVC stream carries no timestamps, and the MP4 mux below takes decode order
  # for presentation order; without B-frames the two are the same.
  local x265=lossless=1:bframes=0:log-level=error
  "$ffmpeg" -hide_banner -nostdin -v error -y "${RAW[@]}" -color_range pc -i "$pictures/ipt.yuv" \
    -c:v libx265 -x265-params "$x265" -color_range pc -f hevc "$WORK/profile5-bl.hevc"
  "$ffmpeg" -hide_banner -nostdin -v error -y "${RAW[@]}" "${HDR10[@]}" -i "$pictures/reference.yuv" \
    -c:v libx265 -x265-params "$x265:hdr10=1:master-display=G(8500,39850)B(6550,2300)R(35400,14600)WP(15635,16450)L(10000000,10):max-cll=1000,400" \
    "${HDR10[@]}" -f hevc "$WORK/profile8.1-bl.hevc"

  mkdir -p "$out"
  "$ffmpeg" -hide_banner -nostdin -v error -y "${RAW[@]}" "${HDR10[@]}" -i "$pictures/reference.yuv" \
    -c:v ffv1 "$out/reference.mkv"
  # The dovi_rpu bitstream filter reads the profile from the RPUs and attaches the
  # configuration record that the MP4 muxer writes as dvcC. Profile 5 has no compatible
  # base layer and takes the Dolby Vision sample entry; profile 8.1 keeps HEVC's.
  local clip profile
  for clip in 5:dvh1 8.1:hvc1; do
    profile=${clip%%:*}
    "$dovi_tool" inject-rpu --input "$WORK/profile$profile-bl.hevc" --rpu-in "$pictures/rpu-$profile.bin" \
      --output "$WORK/profile$profile.hevc"
    "$ffmpeg" -hide_banner -nostdin -v error -y -framerate "$RATE" -i "$WORK/profile$profile.hevc" \
      -c copy -bsf:v dovi_rpu=compression=none -tag:v "${clip#*:}" -strict unofficial "$out/profile$profile.mp4"
  done
  ls -l "$out"
}

step=${1:-}
case $step in
  pictures | clips)
    shift
    "$step" "$@"
    ;;
  *)
    echo "usage: make-clips.sh pictures <dovi_tool-binary> <pictures-dir>" >&2
    echo "       make-clips.sh clips <ffmpeg-binary> <dovi_tool-binary> <pictures-dir> <output-dir>" >&2
    exit 2
    ;;
esac
