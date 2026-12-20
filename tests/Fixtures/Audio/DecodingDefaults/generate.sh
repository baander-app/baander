#!/usr/bin/env bash
# Writes the test files of the audio decoding defaults note
# (docs/verification/audio-decoding-defaults.md) into a new directory outside the
# repository. Every signal is synthetic.
#
#   BAC_BUILD=/abs/cmake-build-of-baander-audio-core generate.sh [--short] /abs/new-directory
#
# --short writes the same files at a fraction of the length: half a second for the
# layout and tone sources and one second for the surround source. The FFmpeg image's
# smoke decodes some of them (docker/ffmpeg/smoke-fixtures/README.md).
#
# BAC_BUILD holds libbac.a and mps-enc, built for example with
#   cmake -S packages/baander-audio-core -B "$BAC_BUILD" -DCMAKE_BUILD_TYPE=Release \
#       -DBAC_AAC_BUILD_TESTS=OFF && cmake --build "$BAC_BUILD" --target mps-enc
# FFMPEG (default ffmpeg) needs FFmpeg's aac and mp2 encoders; CXX defaults to c++.
# Every FFmpeg run is single-threaded.
set -euo pipefail

set=full
if [[ ${1:-} == --short ]]; then
    set=short
    shift
fi
if [[ $# != 1 || $1 != /* ]]; then
    echo "Usage: BAC_BUILD=/abs/path $0 [--short] /absolute/path/to/new-directory" >&2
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
bac_build=${BAC_BUILD:?Set BAC_BUILD to a CMake build directory of packages/baander-audio-core}
ffmpeg=${FFMPEG:-ffmpeg}
cxx=${CXX:-c++}
for file in "$bac_build/libbac.a" "$bac_build/mps-enc"; do
    [[ -e $file ]] || { echo "Missing $file" >&2; exit 2; }
done
command -v php >/dev/null || { echo 'Missing php' >&2; exit 2; }

mkdir -p -- "$output_dir"/{bin,pcm,layout,surround,unidentified}
cd -- "$output_dir"
trap 'echo "Generation failed; inspect $output_dir/generation.log" >&2' ERR

signals() { php "$source_dir/signals.php" "$@"; }
ff() { "$ffmpeg" -hide_banner -nostdin -loglevel error -y -threads 1 "$@"; }

# Source channel k carries a sine at SIGNALS_TONES[k] of signals.php.
tones='0.500000*sin(2*PI*250*t)|0.353973*sin(2*PI*330*t)|0.250594*sin(2*PI*440*t)|0.177407*sin(2*PI*60*t)|0.125594*sin(2*PI*550*t)|0.088914*sin(2*PI*660*t)|0.062946*sin(2*PI*770*t)|0.044563*sin(2*PI*880*t)'
tones7=${tones%|*}
seconds=3
tone_seconds=2
if [[ $set == short ]]; then
    seconds=0.5
    tone_seconds=0.5
fi

printf '%s\n' "$set" > SET
{
    "$ffmpeg" -hide_banner -version | sed -n 1p
    "$cxx" -O1 -std=c++17 -I"$repository_dir/packages/baander-audio-core/include" \
        -o bin/bac-tool "$source_dir/bac-tool.cpp" "$bac_build/libbac.a" -lpthread

    # Layout sources at 48 kHz, as WAV in FFmpeg's channel order and
    # as raw float32, which is also Bånder Audio Core's canonical order for these.
    for layout in '7.1' '7.1(wide)' '6.1(back)' '7.0'; do
        name=$(printf '%s' "$layout" | tr -d '()')
        exprs=$tones
        [[ $layout == 7.1* ]] || exprs=$tones7
        ff -f lavfi -i "aevalsrc=exprs=${exprs}:c=${layout}:s=48000:d=${seconds}" -c:a pcm_f32le "pcm/$name.wav"
        ff -i "pcm/$name.wav" -f f32le "pcm/$name.f32"
    done

    # FFmpeg's encoder: 7.1 goes out as channel configuration 7, the others with a
    # program config element (channel configuration 0).
    ff -i pcm/7.1.wav -c:a aac -b:a 512k -f adts layout/ffmpeg-7.1.aac
    ff -i pcm/7.1wide.wav -c:a aac -b:a 512k -f adts layout/ffmpeg-7.1wide.aac
    ff -i pcm/6.1back.wav -c:a aac -b:a 448k -f adts layout/ffmpeg-6.1back.aac
    ff -i pcm/7.0.wav -c:a aac -b:a 448k -f adts layout/ffmpeg-7.0.aac

    # Bånder Audio Core's encoder: 6.1 and the four 7.1 channel modes.
    bin/bac-tool encode pcm/6.1back.f32 layout/bac-6.1.aac 7 0
    bin/bac-tool encode pcm/7.1.f32 layout/bac-7.1-back.aac 8 12
    bin/bac-tool encode pcm/7.1wide.f32 layout/bac-7.1-front-centre.aac 8 7
    bin/bac-tool encode pcm/7.1wide.f32 layout/bac-7.1-top-front.aac 8 14
    bin/bac-tool encode pcm/7.1.f32 layout/bac-7.1-rear-surround.aac 8 33
    ff -i layout/bac-6.1.aac -c copy layout/bac-6.1.m4a
    ff -i layout/bac-6.1.aac -c copy layout/bac-6.1.mka

    # MPEG Surround 5.1 over a stereo (tree 525) and a mono (tree 5151) AAC-LC core.
    signals mps-source pcm/mps-5.1.f32 "$set"
    for tree in 525 5151; do
        "$bac_build/mps-enc" pcm/mps-5.1.f32 "surround/mps-$tree.loas" --tree "$tree" --verify
        bin/bac-tool loas-to-adts "surround/mps-$tree.loas" "surround/mps-$tree.aac"
    done
    # The LOAS stream in a WAVE file, which stores LATM under format tag 0x1602: the
    # form in which a library holds LATM.
    ff -i surround/mps-525.loas -c copy -bitexact -f wav surround/mps-525-latm.wav

    # Sources ffprobe cannot name, and a non-AAC source.
    ff -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=${tone_seconds}" -ac 2 -c:a aac -b:a 128k -f adts pcm/tone-stereo.aac
    signals unknown-tag-wav pcm/tone-stereo.aac unidentified/aac-in-wav-tag-1601.wav
    ff -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=${tone_seconds}" -ac 2 -c:a mp2 -b:a 192k unidentified/tone.mp2

    sha256sum layout/* surround/* unidentified/* > SHA256SUMS
} > generation.log 2>&1

du -b layout/* surround/* unidentified/* | sort -k2
printf 'Test files: %s\n' "$output_dir"
