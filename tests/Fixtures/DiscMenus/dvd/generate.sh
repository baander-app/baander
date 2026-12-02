#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 1 || $1 != /* ]]; then
    echo "Usage: $0 /absolute/path/to/new-scratch-directory" >&2
    exit 2
fi

source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
repository_dir=$(cd -- "$source_dir/../../../.." && pwd -P)
output_dir=$(realpath -m -- "$1")
case "$output_dir/" in
    "$repository_dir/"*)
        echo 'Choose an output directory outside the repository.' >&2
        exit 2
        ;;
esac
if [[ -e $output_dir || -L $output_dir ]]; then
    echo "Output already exists: $output_dir" >&2
    exit 2
fi

for tool in ffmpeg spumux dvdauthor genisoimage sha256sum; do
    command -v "$tool" >/dev/null || { echo "Missing tool: $tool" >&2; exit 2; }
done
if command -v magick >/dev/null; then
    image_tool=magick
elif command -v convert >/dev/null; then
    image_tool=convert
else
    echo 'Missing ImageMagick (magick or convert).' >&2
    exit 2
fi

mkdir -- "$output_dir"
cp -- "$source_dir/buttons.xml" "$source_dir/title-buttons.xml" "$source_dir/disc.xml" "$output_dir/"
cd -- "$output_dir"
trap 'echo "Generation failed; inspect $output_dir/generation.log" >&2' ERR

{
    ffmpeg -version
    "$image_tool" -version
    ffmpeg -hide_banner -loglevel warning -y \
        -f lavfi -i 'color=c=0x18202d:s=720x576:r=25:d=1' \
        -f lavfi -i 'anullsrc=r=48000:cl=stereo' \
        -vf "drawtext=text='BAANDER ORIGINAL DVD':fontsize=35:fontcolor=white:x=60:y=80,drawtext=text='RED TITLE':fontsize=32:fontcolor=white:x=120:y=235,drawtext=text='BLUE TITLE':fontsize=32:fontcolor=white:x=120:y=355,drawtext=text='BLUE SCENE 2':fontsize=32:fontcolor=white:x=120:y=475" \
        -target pal-dvd -aspect 4:3 -t 1 menu.mpg

    ffmpeg -hide_banner -loglevel warning -y \
        -f lavfi -i 'color=c=0x2d1b3d:s=720x576:r=25:d=1' \
        -f lavfi -i 'anullsrc=r=48000:cl=stereo' \
        -vf "drawtext=text='BAANDER TITLE MENU':fontsize=35:fontcolor=white:x=60:y=80,drawtext=text='LONG TITLE':fontsize=32:fontcolor=white:x=120:y=235,drawtext=text='RESUME':fontsize=32:fontcolor=white:x=120:y=355,drawtext=text='TIMED STILL':fontsize=32:fontcolor=white:x=120:y=475" \
        -target pal-dvd -aspect 4:3 -t 1 title-menu.mpg

    ffmpeg -hide_banner -loglevel warning -y \
        -f lavfi -i 'color=c=0x1b4332:s=720x576:r=25:d=70' \
        -f lavfi -i 'sine=frequency=330:sample_rate=48000:duration=70' \
        -f lavfi -i 'sine=frequency=550:sample_rate=48000:duration=70' \
        -map 0:v -map 1:a -map 2:a \
        -vf "drawtext=text='ORIGINAL LONG TITLE':fontsize=40:fontcolor=white:x=60:y=240,drawtext=text='%{pts\:hms}':fontsize=40:fontcolor=white:x=60:y=320" \
        -target pal-dvd -b:v 1500k -b:a 192k -aspect 4:3 -t 70 long.mpg

    ffmpeg -hide_banner -loglevel warning -y \
        -f lavfi -i 'color=c=0x7b2cbf:s=720x576:r=25:d=1' \
        -f lavfi -i 'anullsrc=r=48000:cl=stereo' \
        -f lavfi -i 'anullsrc=r=48000:cl=stereo' \
        -map 0:v -map 1:a -map 2:a \
        -vf "drawtext=text='ORIGINAL TIMED STILL':fontsize=40:fontcolor=white:x=60:y=240" \
        -target pal-dvd -b:a 192k -aspect 4:3 -t 1 still.mpg

    for color in red blue; do
        ffmpeg -hide_banner -loglevel warning -y \
            -f lavfi -i "color=c=$color:s=720x576:r=25:d=8" \
            -f lavfi -i 'sine=frequency=440:sample_rate=48000:duration=8' \
            -f lavfi -i 'sine=frequency=660:sample_rate=48000:duration=8' \
            -map 0:v -map 1:a -map 2:a \
            -vf "drawtext=text='ORIGINAL $color TITLE':fontsize=40:fontcolor=white:x=60:y=240,drawbox=x=72:y=72:w=144:h=108:color=0xff0000:t=fill:enable='lt(t,4)',drawbox=x=72:y=72:w=144:h=108:color=0x00ff00:t=fill:enable='gte(t,4)'" \
            -target pal-dvd -b:a 192k -aspect 4:3 -t 8 "$color.mpg"
    done

    for state in highlight select; do
        stroke=yellow
        [[ $state != select ]] || stroke=lime
        "$image_tool" -size 720x576 xc:transparent -fill none -stroke "$stroke" \
            -strokewidth 5 -draw 'rectangle 92,222 600,285' \
            -draw 'rectangle 92,342 600,405' \
            -draw 'rectangle 92,462 600,525' "PNG8:$state.png"
    done

    spumux buttons.xml < menu.mpg > menu-buttons.mpg
    spumux title-buttons.xml < title-menu.mpg > title-menu-buttons.mpg
    dvdauthor -x disc.xml
    genisoimage -quiet -dvd-video -V BAANDER_DVD -o authored-dvd.iso folder
    sha256sum authored-dvd.iso folder/VIDEO_TS/* > SHA256SUMS
} > generation.log 2>&1

printf 'DVD folder: %s/folder\nDVD ISO: %s/authored-dvd.iso\n' "$output_dir" "$output_dir"
