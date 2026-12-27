#!/bin/sh
# Makes the films that the tests of `playback` play, with PHP and with FFmpeg and its encoders libx264 and libx265:
# sh ui/android/scripts/make-test-films.sh
#
# The picture shows the second. Each sound is a tone of its own, and its title says how high it is. The first sound of a
# film cannot be read by Media3: Matroska has True Audio there, and MP4 a name that nobody knows.
set -eu
cd "$(dirname "$0")/../playback/src/androidTest/assets"
scratch=$(mktemp -d)
trap 'rm -r "$scratch"' EXIT

make() {
    ffmpeg -nostdin -hide_banner -loglevel error -y -bitexact "$@"
}

tone() {
    printf 'sine=frequency=%s:sample_rate=48000:duration=8,aformat=channel_layouts=stereo' "$1"
}

# A subtitle of a Blu-ray disc, from second 1 to second 5: a yellow bar of 480 by 60 on its plane of 1920 by 1080, with
# the upper left corner at 720, 900. FFmpeg has the file begin at 0, which `-itsoffset` corrects.
php > "$scratch/bar.sup" <<'PHP'
<?php
$segment = static fn (int $second, int $type, string $data = ''): string => 'PG' . pack('NNCn', $second * 90000, 0, $type, strlen($data)) . $data;
$composition = static fn (int $number, string $objects): string => pack('nnCnCCC', 1920, 1080, 0x10, $number, 0x80, 0, 0) . $objects;
$line = "\x00\xC1\xE0\x01\x00\x00";
$bar = pack('nn', 480, 60) . str_repeat($line, 60);
echo $segment(1, 0x16, $composition(0, pack('CnCCnn', 1, 0, 0, 0, 720, 900))),
    $segment(1, 0x17, pack('CCnnnn', 1, 0, 720, 900, 480, 60)),
    $segment(1, 0x14, pack('CC', 0, 0) . "\x01\xD2\x92\x10\xFF"),
    $segment(1, 0x15, pack('nCC', 0, 0, 0xC0) . substr(pack('N', strlen($bar)), 1) . $bar),
    $segment(1, 0x80),
    $segment(5, 0x16, $composition(1, "\x00")),
    $segment(5, 0x17, pack('CCnnnn', 1, 0, 720, 900, 480, 60)),
    $segment(5, 0x80);
PHP
printf '1\n00:00:02,000 --> 00:00:04,000\nA line of the file\n' > "$scratch/line.srt"

picture="testsrc=size=320x180:rate=24000/1001:duration=8,format=yuv420p"
hevc="-c:v libx265 -preset slow -crf 34 -x265-params log-level=error:keyint=24:min-keyint=24"
h264="-c:v libx264 -preset slow -crf 34 -g 24 -keyint_min 24 -sc_threshold 0"

make -f lavfi -i "$picture" -f lavfi -i "$(tone 500)" -f lavfi -i "$(tone 1000)" -f lavfi -i "$(tone 1500)" \
    -itsoffset 1 -i "$scratch/bar.sup" -i "$scratch/line.srt" -map 0 -map 1 -map 2 -map 3 -map 4 -map 5 \
    $hevc -ar:a:0 8000 -ac:a:0 1 -c:a:0 tta -c:a:1 aac -c:a:2 aac -b:a 48k -c:s:0 copy -c:s:1 srt \
    -metadata:s:a:0 title=500 -metadata:s:a:1 title=1000 -metadata:s:a:2 title=1500 \
    -metadata:s:a:0 language=eng -metadata:s:a:1 language=eng -metadata:s:a:2 language=eng \
    -metadata:s:s:0 language=eng -metadata:s:s:1 language=eng -disposition:a:0 default -disposition:a:1 0 -disposition:a:2 0 \
    film.mkv

make -f lavfi -i "$picture" -f lavfi -i "$(tone 500)" -f lavfi -i "$(tone 1000)" -f lavfi -i "$(tone 1500)" \
    -map 0 -map 1 -map 2 -map 3 $h264 -c:a aac -b:a 48k -metadata:s:a:0 language=eng -metadata:s:a:1 language=dan \
    -metadata:s:a:2 language=eng -movflags +faststart film.mp4
LC_ALL=C sed -i '0,/mp4a/s//mp4x/' film.mp4

# Ten bits for a color in H.264, which no decoder of Android takes.
make -f lavfi -i "testsrc=size=320x180:rate=24:duration=2,format=yuv420p10le" -f lavfi -i "$(tone 1000)" -t 2 $h264 \
    -c:a aac -b:a 48k deep.mkv

# A stream as the server sends it: a playlist of the picture and one of the sound, in parts of 2 seconds.
make -f lavfi -i "$picture" -f lavfi -i "$(tone 1000)" -map 0 -map 1 $h264 -g 48 -c:a aac -b:a 48k \
    -f hls -hls_time 2 -hls_playlist_type event -hls_segment_type fmp4 -hls_flags independent_segments \
    -master_pl_name stream.m3u8 -var_stream_map 'v:0,agroup:sound,name:picture a:0,agroup:sound,name:sound,default:yes' \
    -hls_fmp4_init_filename 'stream-%v.mp4' -hls_segment_filename 'stream-%v-%d.m4s' 'stream-%v.m3u8'
