#!/usr/bin/env bash
# corpus.sh <directory> <worker image>: fetches the openly licensed test sequences, checks them against
# corpus.sha256 and builds the titles measure.php reads into <directory>/titles. Needs about 6 GB.
#
#   animation.mp4     Big Buck Bunny, 1080p30        Blender Foundation, CC BY 3.0
#   live-action.mov   Tears of Steel, 1920x800p24    Blender Foundation, CC BY 3.0
#   cg-film.mkv       Sintel, 1920x818p24            Blender Foundation, CC BY 3.0
#   sports.webm       basketball highlights, 1080p   Wikimedia Commons, CC BY 3.0
#   dark.mkv          Meridian, tone-mapped to SDR   Netflix Open Content, CC BY 4.0
set -euo pipefail

directory=$(readlink -f "$1")
image=$2
here=$(dirname "$(readlink -f "$0")")
blender=https://download.blender.org/demo/movies
commons=https://commons.wikimedia.org/wiki/Special:FilePath
netflix=http://download.opencontent.netflix.com.s3.amazonaws.com
mkdir -p "$directory/corpus" "$directory/titles"

fetch() {
    local file=$directory/corpus/${1##*/}
    [ -f "$file" ] || { curl --fail --silent --show-error --location --continue-at - --output "$file.part" "$1" && mv "$file.part" "$file"; }
}
fetch "$blender/BBB/bbb_sunflower_1080p_30fps_normal.mp4.zip"
fetch "$blender/ToS/tears_of_steel_1080p.mov.zip"
fetch "$blender/Sintel.2010.1080p.mkv.zip"
fetch "$netflix/Meridian/Meridian_UHD4k5994_HDR_P3PQ.mp4"
fetch "$commons/Hawaii_Basketball_-_Highlights_From_Northern_Arizona_Game.webm"
(cd "$directory/corpus" && sha256sum --check --strict "$here/corpus.sha256")

unpack() { [ -f "$directory/titles/$3" ] || { unzip -p "$directory/corpus/$1" "$2" > "$directory/titles/.$3" && mv "$directory/titles/.$3" "$directory/titles/$3"; }; }
unpack bbb_sunflower_1080p_30fps_normal.mp4.zip bbb_sunflower_1080p_30fps_normal.mp4 animation.mp4
unpack tears_of_steel_1080p.mov.zip tears_of_steel_1080p.mov live-action.mov
unpack Sintel.2010.1080p.mkv.zip demo/movies/Sintel.2010.1080p.mkv cg-film.mkv
ln -f "$directory/corpus/Hawaii_Basketball_-_Highlights_From_Northern_Arizona_Game.webm" "$directory/titles/sports.webm"

# The file holds PQ in P3 primaries without saying so. A title has a keyframe every 2 s, as a library's file has.
if [ ! -f "$directory/titles/dark.mkv" ]; then
    docker run --rm --network none --security-opt label=disable -v "$directory/corpus:/corpus:ro" -v "$directory/titles:/titles" --entrypoint nice "$image" -n 19 \
        ffmpeg -nostdin -hide_banner -loglevel error -y -i /corpus/Meridian_UHD4k5994_HDR_P3PQ.mp4 -an \
        -vf "fps=30000/1001,scale=1920:1080:flags=lanczos,zscale=pin=smpte432:tin=smpte2084:min=709:rin=limited:p=smpte432:t=linear:m=gbr:npl=100,\
format=gbrpf32le,tonemap=hable:desat=0,zscale=pin=smpte432:tin=linear:min=gbr:p=bt709:t=bt709:m=bt709:r=limited,format=yuv420p" \
        -c:v libx264 -preset medium -crf 16 -g 60 -keyint_min 24 -color_primaries bt709 -color_trc bt709 -colorspace bt709 /titles/dark.building.mkv
    mv "$directory/titles/dark.building.mkv" "$directory/titles/dark.mkv"
fi
