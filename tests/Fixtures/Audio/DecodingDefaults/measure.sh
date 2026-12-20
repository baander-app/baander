#!/usr/bin/env bash
# Decodes the test files that generate.sh wrote and prints what the audio decoding
# defaults note (docs/verification/audio-decoding-defaults.md) quotes.
#
#   measure.sh /abs/directory-from-generate.sh
#
# FFMPEG and FFPROBE (default ffmpeg and ffprobe) must be the project's FFmpeg build,
# which offers the libbac, aac and libfdk_aac decoders. Every FFmpeg run is
# single-threaded; the decodes land in the directory's decoded/ folder.
set -euo pipefail

if [[ $# != 1 || $1 != /* || ! -f $1/SHA256SUMS ]]; then
    echo "Usage: $0 /absolute/path/written/by/generate.sh" >&2
    exit 2
fi
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
ffmpeg=${FFMPEG:-ffmpeg}
ffprobe=${FFPROBE:-ffprobe}
cd -- "$1"
mkdir -p decoded
# full, or short for the files of generate.sh --short.
set=$(cat SET 2>/dev/null || echo full)

signals() { php "$source_dir/signals.php" "$@"; }

# FFmpeg's names for the layouts below, channel by channel.
labels_of() {
    case $1 in
        7.1) echo FL,FR,FC,LFE,BL,BR,SL,SR ;;
        '7.1(wide)') echo FL,FR,FC,LFE,BL,BR,FLC,FRC ;;
        '5.1.2(back)') echo FL,FR,FC,LFE,BL,BR,TFL,TFR ;;
        6.1) echo FL,FR,FC,LFE,BC,SL,SR ;;
        '6.1(back)') echo FL,FR,FC,LFE,BL,BR,BC ;;
        7.0) echo FL,FR,FC,BL,BR,SL,SR ;;
        5.1) echo FL,FR,FC,LFE,BL,BR ;;
        '5.1(side)') echo FL,FR,FC,LFE,SL,SR ;;
        stereo) echo FL,FR ;;
        *) echo '' ;;
    esac
}

# named LAYOUT: ashowinfo prints an unspecified order as the bare channel count.
named() {
    case $1 in
        '') echo none ;;
        *[!0-9]*) echo "$1" ;;
        *) echo "unspecified order ($1 channels)" ;;
    esac
}

# decode FILE DECODER SOURCES [FILTERS]: the layout of the decoder's frames, the
# layout of the output and, per output channel, the source channels it carries.
decode() {
    local file=$1 decoder=$2 sources=$3 filters=${4:-}
    local out
    out=decoded/$(basename "$file").$decoder.$(printf '%s' "$filters" | sha256sum | cut -c1-8).f32
    local log status=0
    log=$("$ffmpeg" -hide_banner -nostdin -loglevel info -nostats -y -threads 1 -c:a "$decoder" -i "$file" \
        -af "ashowinfo${filters:+,$filters},ashowinfo" -f f32le "$out" 2>&1) || status=$?
    local first last channels
    first=$(grep 'Parsed_ashowinfo_0' <<<"$log" | grep -m1 -o 'chlayout:[^ ]*' | cut -d: -f2 || true)
    local final
    final=$(grep -o 'Parsed_ashowinfo_[0-9]*' <<<"$log" | sort -t_ -k3 -n | tail -n 1 || true)
    last=$(grep "${final:-none}" <<<"$log" | grep -m1 -o 'chlayout:[^ ]*' | cut -d: -f2 || true)
    channels=$(grep "${final:-none}" <<<"$log" | grep -m1 -o 'channels:[0-9]*' | cut -d: -f2 || true)
    echo "$(basename "$file") through $decoder${filters:+ then $filters}: exit $status, decoder frames $(named "$first"), output $(named "$last")"
    grep -o 'Guessed Channel Layout: .*' <<<"$log" | sort -u | sed 's/^/  ffmpeg: /' || true
    grep -i -E 'error|corrupt|failed' <<<"$log" | grep -v ashowinfo | sed -E 's/0x[0-9a-f]+/0x…/g' \
        | sort | uniq -c | sort -rn | head -n 3 | sed 's/^/  ffmpeg:/' || true
    if [[ -n $channels && -s $out ]]; then
        signals slots "$out" "$channels" "$(labels_of "$last")" "$sources" "$set"
    fi
}

# adts_config FILE: the channel configuration in the first ADTS header (0: a PCE).
adts_config() {
    local -a b
    read -r -a b < <(od -An -tu1 -N4 "$1")
    echo $(( (b[2] & 1) << 2 | b[3] >> 6 ))
}

# probe FILE: the codec_name ffprobe gives the first audio stream, as the audio
# rendition worker asks for it, and its channel count.
probe() {
    printf '%s: ffprobe ' "$(basename "$1")"
    "$ffprobe" -v error -select_streams a:0 -show_entries stream=codec_name,channels -of json "$1" | tr -d ' \n'
    echo
}

# outcome FILE [DECODER]: the exit status, channels, samples and peak of a decode
# to WAV, with the default decoder when DECODER is empty.
outcome() {
    local file=$1 decoder=${2:-}
    local out=decoded/$(basename "$file").${decoder:-default}.wav status=0 log
    log=$("$ffmpeg" -hide_banner -nostdin -loglevel error -nostats -y -threads 1 ${decoder:+-c:a:0 "$decoder"} \
        -i "$file" -map 0:a:0 -c:a pcm_f32le -f wav "$out" 2>&1) || status=$?
    printf '%s through %s: exit %d' "$(basename "$file")" "${decoder:-the default decoder}" "$status"
    if [[ $status == 0 && -s $out ]]; then
        local info peak
        info=$("$ffprobe" -v error -show_entries stream=channels,duration_ts -of csv=p=0 "$out")
        peak=$("$ffmpeg" -hide_banner -nostdin -nostats -threads 1 -i "$out" -af astats=measure_perchannel=none -f null - 2>&1 \
            | grep -m1 -o 'Peak level dB: .*' || true)
        printf ', channels and samples %s, %s' "$info" "$peak"
    fi
    echo
    [[ -n $log ]] || return 0
    sed -E 's/0x[0-9a-f]+/0x…/g' <<<"$log" | sort | uniq -c | sort -rn | head -n 3 | sed 's/^/  ffmpeg:/' || true
}

echo '== Sources ffprobe cannot name'
probe unidentified/aac-in-wav-tag-1601.wav
probe unidentified/tone.mp2
probe surround/mps-525.loas
probe surround/mps-525-latm.wav
probe surround/mps-525.aac
outcome unidentified/aac-in-wav-tag-1601.wav
outcome unidentified/aac-in-wav-tag-1601.wav libbac
outcome unidentified/tone.mp2
outcome unidentified/tone.mp2 libbac
outcome surround/mps-525.loas
outcome surround/mps-525.loas libbac
outcome surround/mps-525-latm.wav
outcome surround/mps-525.aac
outcome surround/mps-525.aac libbac

echo
echo '== Seven and eight channels'
for spec in \
    'layout/bac-6.1.aac FL,FR,FC,LFE,BL,BR,BC' \
    'layout/ffmpeg-6.1back.aac FL,FR,FC,LFE,BL,BR,BC' \
    'layout/ffmpeg-7.0.aac FL,FR,FC,BL,BR,SL,SR' \
    'layout/bac-7.1-back.aac FL,FR,FC,LFE,BL,BR,SL,SR' \
    'layout/bac-7.1-rear-surround.aac FL,FR,FC,LFE,BL,BR,SL,SR' \
    'layout/bac-7.1-front-centre.aac FL,FR,FC,LFE,BL,BR,FLC,FRC' \
    'layout/bac-7.1-top-front.aac FL,FR,FC,LFE,BL,BR,TFL,TFR' \
    'layout/ffmpeg-7.1.aac FL,FR,FC,LFE,BL,BR,SL,SR' \
    'layout/ffmpeg-7.1wide.aac FL,FR,FC,LFE,BL,BR,FLC,FRC'; do
    read -r file sources <<<"$spec"
    "$ffprobe" -v error -show_entries stream=codec_name,channels,channel_layout -of compact=p=0 "$file" \
        | sed "s|^|$(basename "$file"): ADTS channel configuration $(adts_config "$file"), ffprobe |"
    for decoder in libbac aac libfdk_aac; do
        decode "$file" "$decoder" "$sources"
    done
done
for container in m4a mka; do
    decode "layout/bac-6.1.$container" libbac FL,FR,FC,LFE,BL,BR,BC
done
# Without FFmpeg's guess the decoder's own answer shows.
for file in layout/bac-6.1.aac layout/bac-6.1.m4a layout/bac-6.1.mka layout/bac-7.1-top-front.aac; do
    log=$("$ffmpeg" -hide_banner -nostdin -loglevel info -nostats -threads 1 -guess_layout_max 0 -c:a libbac \
        -i "$file" -af ashowinfo -f null - 2>&1)
    layout=$(grep -m1 -o 'chlayout:[^ ]*' <<<"$log" | cut -d: -f2 || true)
    echo "$(basename "$file") through libbac with -guess_layout_max 0: decoder frames $(named "$layout")"
done

echo
echo '== The streaming filters on seven and eight channels'
pan8='pan=stereo|FL=0.2612*FC+0.2612*FL+0.1847*SL+0.1847*BL+0.0739*LFE|FR=0.2612*FC+0.2612*FR+0.1847*SR+0.1847*BR+0.0739*LFE'
stereo7='equalizer=f=2000:t=q:w=1:g=3.0,aformat=channel_layouts=stereo'
for decoder in libbac aac; do
    decode layout/bac-6.1.aac "$decoder" FL,FR,FC,LFE,BL,BR,BC "$stereo7"
    decode layout/bac-6.1.aac "$decoder" FL,FR,FC,LFE,BL,BR,BC 'aformat=channel_layouts=5.1(side)'
    decode layout/ffmpeg-7.0.aac "$decoder" FL,FR,FC,BL,BR,SL,SR "$stereo7"
    decode layout/bac-7.1-top-front.aac "$decoder" FL,FR,FC,LFE,BL,BR,TFL,TFR "$pan8,equalizer=f=2000:t=q:w=1:g=3.0,aformat=channel_layouts=stereo"
    decode layout/bac-7.1-rear-surround.aac "$decoder" FL,FR,FC,LFE,BL,BR,SL,SR "$pan8,equalizer=f=2000:t=q:w=1:g=3.0,aformat=channel_layouts=stereo"
    decode layout/ffmpeg-7.1wide.aac "$decoder" FL,FR,FC,LFE,BL,BR,FLC,FRC "$pan8,equalizer=f=2000:t=q:w=1:g=3.0,aformat=channel_layouts=stereo"
done
# The same pan once the extra pair carries its own name.
decode layout/bac-7.1-front-centre.aac libbac FL,FR,FC,LFE,BL,BR,FLC,FRC \
    "channelmap=map=0|1|2|3|4|5|6|7:channel_layout=7.1(wide),$pan8"
decode layout/bac-7.1-top-front.aac libbac FL,FR,FC,LFE,BL,BR,TFL,TFR \
    "channelmap=map=0|1|2|3|4|5|6|7:channel_layout=5.1.2(back),$pan8"
decode layout/bac-7.1-top-front.aac libbac FL,FR,FC,LFE,BL,BR,TFL,TFR \
    'channelmap=map=0|1|2|3|4|5|6|7:channel_layout=5.1.2(back),aformat=channel_layouts=stereo'

echo
echo '== MPEG Surround delay'
echo 'source:'
signals markers pcm/mps-5.1.f32 6 "$set"
for tree in 525 5151; do
    for decoder in libbac aac; do
        out=decoded/mps-$tree.aac.$decoder.f32
        log=$("$ffmpeg" -hide_banner -nostdin -loglevel info -nostats -y -threads 1 -c:a "$decoder" \
            -i "surround/mps-$tree.aac" -af ashowinfo -f f32le "$out" 2>&1)
        channels=$(grep -m1 -o 'channels:[0-9]*' <<<"$log" | cut -d: -f2)
        echo "mps-$tree.aac through FFmpeg with $decoder ($(grep -m1 -o 'chlayout:[^ ]*' <<<"$log")):"
        signals markers "$out" "$channels" "$set"
    done
done
for run in 525:0:0 525:0:1 525:1:0 525:1:1 5151:0:0 5151:1:1; do
    IFS=: read -r tree trim drain <<<"$run"
    out=decoded/mps-$tree.trim$trim.drain$drain.f32
    echo "mps-$tree.aac through Bånder Audio Core, trim $trim, drain $drain:"
    bin/bac-tool decode "surround/mps-$tree.aac" "$out" "$trim" "$drain" | sed 's/^[^:]*: /  /'
    signals markers "$out" 6 "$set"
done
for tree in 525 5151; do
    if cmp -s "decoded/mps-$tree.aac.libbac.f32" "decoded/mps-$tree.trim0.drain0.f32"; then
        echo "mps-$tree.aac: FFmpeg's libbac decode and bac-tool's are identical"
    else
        echo "mps-$tree.aac: FFmpeg's libbac decode and bac-tool's differ"
    fi
done
