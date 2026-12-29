#!/usr/bin/env bash
# Builds docker/ffmpeg's qt-media-dist stage and exports its /opt/baander/qt-media
# prefix into DIR for local development and tests.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo_root=$(cd "$script_dir/../../.." && pwd)

usage() {
    cat <<'EOF'
Usage: build-qt-media.sh [--prefix DIR] [--builder NAME]

Builds the qt-media-dist stage of docker/ffmpeg/Dockerfile with the local
Docker BuildKit cache and extracts /opt/baander/qt-media into DIR
(default: ui/qt/build/qt-media). The prefix is verified with
docker/ffmpeg/qt-media-check.sh.
EOF
}

prefix="$repo_root/ui/qt/build/qt-media"
builder=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        --prefix)
            prefix="${2:-}"
            shift 2
            ;;
        --builder)
            builder="${2:-}"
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

if [ -z "$prefix" ]; then
    echo "--prefix must name a directory" >&2
    exit 2
fi
prefix="$(
    mkdir -p "$(dirname "$prefix")"
    parent="$(cd "$(dirname "$prefix")" && pwd)"
    printf '%s/%s\n' "$parent" "$(basename "$prefix")"
)"

# The stage's inputs determine the exported prefix; reuse a matching extraction.
stamp_value="$(
    cd "$repo_root"
    {
        sha256sum docker/ffmpeg/Dockerfile \
            docker/ffmpeg/qt-media-build.sh \
            docker/ffmpeg/qt-media-pic-deps.sh \
            docker/ffmpeg/qt-media-check.sh \
            docker/ffmpeg/qt-media-check.py \
            docker/ffmpeg/build-qt-media-native.py \
            docker/ffmpeg/disc/ffmpeg-8.1-explicit-bluray-playlist.patch
        find docker/ffmpeg/build-script docker/ffmpeg/bac docker/ffmpeg/client packages/baander-audio-core -type f \
            ! -path '*/compile_commands.json' -print0 \
            | sort -z | xargs -0 sha256sum
    } | sha256sum | awk '{print $1}'
)"
stamp_file="$prefix/share/baander-qt-media/docker-stamp"
if [ -f "$stamp_file" ] && [ "$(cat "$stamp_file")" = "$stamp_value" ] \
    && [ -e "$prefix/lib/libmpv.so" ] && [ -x "$prefix/bin/mpv" ]; then
    echo "Qt media prefix already present at $prefix"
    exit 0
fi

output_dir="$(mktemp -d "${TMPDIR:-/tmp}/baander-qt-media.XXXXXX")"
trap 'rm -rf "$output_dir"' EXIT

buildx_args=(buildx build --progress=plain --file docker/ffmpeg/Dockerfile --target qt-media-dist
    --output "type=local,dest=$output_dir")
if [ -n "$builder" ]; then
    buildx_args+=(--builder "$builder")
fi
(
    cd "$repo_root"
    docker "${buildx_args[@]}" .
)

extracted="$output_dir/opt/baander/qt-media"
if [ ! -d "$extracted" ]; then
    echo "qt-media-dist did not export /opt/baander/qt-media" >&2
    exit 1
fi

rm -rf "$prefix"
mkdir -p "$prefix"
cp -a "$extracted/." "$prefix/"
mkdir -p "$prefix/share/baander-qt-media"
printf '%s\n' "$stamp_value" > "$stamp_file"
if [ ! -e "$prefix/lib/libmpv.so" ] || [ ! -x "$prefix/bin/mpv" ] \
    || [ ! -f "$prefix/share/baander-qt-media/provenance.txt" ]; then
    echo "qt-media-dist did not export the expected Qt media prefix" >&2
    exit 1
fi
echo "Qt media prefix extracted at $prefix"
echo "Verify it with: bash $repo_root/docker/ffmpeg/qt-media-check.sh --prefix $prefix"
