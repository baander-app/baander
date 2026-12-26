#!/bin/sh
# Makes the sound files that the tests of `playback` play, with FFmpeg and its encoders libmp3lame, libopus and
# libvorbis: sh ui/android/scripts/make-test-songs.sh
#
# A song and the next one are cut from one tone of 440 Hz, in the middle of a wave and of a codec's frame, so that a
# missing or an extra sample between them is a step in the wave. The pitch of the long song rises by 20 Hz in a second
# from 400 Hz, so that its sound tells the place in it. The other files with one channel have the same rise.
set -eu
cd "$(dirname "$0")/../playback/src/androidTest/assets"

make() {
    ffmpeg -nostdin -hide_banner -loglevel error -y -bitexact "$@"
}

tone() {
    rate=$1 suffix=$2
    shift 2
    source="aevalsrc=0.5*sin(2*PI*440*t)|0.5*sin(2*PI*440*t):s=$rate:d=2.5"
    make -f lavfi -i "$source" -af "atrim=end_sample=57331" "$@" "first.$suffix"
    make -f lavfi -i "$source" -af "atrim=start_sample=57331,asetpts=PTS-STARTPTS" "$@" "second.$suffix"
}

tone 44100 flac -c:a flac
tone 44100 mp3 -c:a libmp3lame -b:a 192k
tone 44100 m4a -c:a aac -b:a 192k
tone 44100 ogg -c:a libvorbis -q:a 6
tone 48000 opus -c:a libopus -b:a 160k

rise="0.5*sin(2*PI*(400*t+10*t*t))"
make -f lavfi -i "aevalsrc=$rise:s=48000:d=20" -c:a libopus -b:a 32k long.opus
make -f lavfi -i "aevalsrc=$rise:s=44100:d=11.9" -c:a aac -b:a 48k -f segment -segment_time 2 'station-%d.ts'
make -f lavfi -i "aevalsrc=$rise:s=44100:d=10" -c:a aac -b:a 48k -f adts rising.aac
# A station that sends MP3 has no header with a length.
make -f lavfi -i "aevalsrc=$rise:s=44100:d=2" -c:a libmp3lame -b:a 64k -write_xing 0 -id3v2_version 0 station.mp3
