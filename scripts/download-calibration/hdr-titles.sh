#!/usr/bin/env bash
# hdr-titles.sh <directory> <worker image> <dovi_tool binary>: after corpus.sh, builds two 4K titles of three
# minutes from Netflix Open Content's Meridian (CC BY 4.0), whose file holds 8-bit PQ in P3 primaries:
#
#   hdr10-4k.mkv      HEVC Main10, PQ BT.2020 with HDR10 metadata, 29.97 fps
#   profile5-4k.mp4   the same pictures as a Dolby Vision profile 5 base layer with an RPU per frame
#
# The profile 5 title exists to measure conversions: no openly licensed one is known. dovi_tool is the
# release that docker/ffmpeg/build-script/sources.txt pins.
set -euo pipefail

directory=$(readlink -f "$1")
image=$2
dovi_tool=$(readlink -f "$3")
here=$(dirname "$(readlink -f "$0")")
frames=${FRAMES:-5400}
work=$directory/hdr-work
mkdir -p "$work" "$directory/titles"

run() {
    docker run --rm -i --network none --security-opt label=disable --cpus "${CPUS:-4}" --cpu-shares 2 -v "$directory/corpus:/corpus:ro" \
        -v "$directory/titles:/titles" -v "$work:/work" -v "$here:/scripts:ro" -v "$dovi_tool:/usr/local/bin/dovi_tool:ro" \
        --entrypoint nice "$image" -n 19 "$@"
}
picture="fps=30000/1001,zscale=pin=smpte432:tin=smpte2084:min=709:rin=limited:p=bt2020:t=smpte2084:npl=1000"
source=(-ss 120 -i /corpus/Meridian_UHD4k5994_HDR_P3PQ.mp4 -an -frames:v "$frames")
x265=log-level=error:keyint=60:min-keyint=24

if [ ! -f "$directory/titles/hdr10-4k.mkv" ]; then
    run ffmpeg -nostdin -hide_banner -loglevel error -y "${source[@]}" -vf "$picture:m=2020_ncl:r=limited,format=yuv420p10le" \
        -c:v libx265 -preset veryfast -crf 16 -x265-params "$x265:hdr10=1:master-display=G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,10):max-cll=1000,400" \
        -color_primaries bt2020 -color_trc smpte2084 -colorspace bt2020nc /work/hdr10.mkv
    mv "$work/hdr10.mkv" "$directory/titles/hdr10-4k.mkv"
fi
if [ ! -f "$directory/titles/profile5-4k.mp4" ]; then
    printf '{"cm_version": "V29", "profile": "5", "length": %d, "level6": {"max_display_mastering_luminance": 1000, "min_display_mastering_luminance": 1, "max_content_light_level": 1000, "max_frame_average_light_level": 400}}' "$frames" > "$work/rpu.json"
    run dovi_tool generate --json /work/rpu.json --rpu-out /work/rpu.bin
    run dovi_tool info --input /work/rpu.bin --frame 0 | sed -n '/^{/,$p' > "$work/rpu-0.json"
    run php /scripts/dolby-vision-lut.php /work/rpu-0.json /work/ipt.cube
    # A raw HEVC stream carries no timestamps; without B-frames its decode order is its presentation order.
    run ffmpeg -nostdin -hide_banner -loglevel error -y "${source[@]}" \
        -filter_complex "[0:v]$picture:m=gbr:r=full,format=gbrp10le,lut3d=file=/work/ipt.cube,extractplanes=r+g+b[t][i][p];[i][p][t]mergeplanes=0x001020:yuv444p10le,setparams=range=pc,scale=in_range=pc:out_range=pc,format=yuv420p10le[v]" \
        -map '[v]' -c:v libx265 -preset veryfast -crf 16 -x265-params "$x265:bframes=0" -color_range pc -f hevc /work/base.hevc
    run dovi_tool inject-rpu --input /work/base.hevc --rpu-in /work/rpu.bin --output /work/profile5.hevc
    run ffmpeg -nostdin -hide_banner -loglevel error -y -framerate 30000/1001 -i /work/profile5.hevc \
        -c copy -bsf:v dovi_rpu=compression=none -tag:v dvh1 -strict unofficial /work/profile5.mp4
    mv "$work/profile5.mp4" "$directory/titles/profile5-4k.mp4"
fi
rm -rf "$work"
