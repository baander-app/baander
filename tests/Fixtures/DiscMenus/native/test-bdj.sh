#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 3 || ! -d $1 || ! -f $2 || ! -d $3 ]]; then
    printf 'Usage: %s BDJ_FOLDER BDJ_ISO EXISTING_CAPTURE_DIRECTORY\n' "${0##*/}" >&2
    exit 2
fi

fixture_folder=$(realpath -- "$1")
fixture_iso=$(realpath -- "$2")
captures=$(realpath -- "$3")
source_dir=$(cd -- "$(dirname -- "$0")" && pwd -P)
scratch_dir=$(mktemp -d)
trap 'rm -rf -- "$scratch_dir"' EXIT
mkdir -- "$captures/folder" "$captures/iso"

cflags=$(pkg-config --cflags libbluray)
libs=$(pkg-config --libs libbluray)
read -r -a bluray_cflags <<< "$cflags"
read -r -a bluray_libs <<< "$libs"
"${CXX:-c++}" -std=c++17 -O2 -Wall -Wextra -Werror -pthread \
    "${bluray_cflags[@]}" "$source_dir/qualify-bdj.cpp" \
    "${bluray_libs[@]}" -o "$scratch_dir/qualify-bdj"

# The JVM shares this process. Its address space reservation exceeds its heap.
ulimit -v 8388608
export JAVA_TOOL_OPTIONS='-Xmx256m -XX:ReservedCodeCacheSize=64m -XX:MaxMetaspaceSize=128m -XX:+UseSerialGC'
export XDG_CACHE_HOME="$scratch_dir/cache"
export TMPDIR="$scratch_dir"
timeout --kill-after=2s 40s "$scratch_dir/qualify-bdj" "$fixture_folder" "$captures/folder"
timeout --kill-after=2s 40s "$scratch_dir/qualify-bdj" "$fixture_iso" "$captures/iso"
cmp -- "$captures/folder/initial.ppm" "$captures/iso/initial.ppm"
cmp -- "$captures/folder/selected.ppm" "$captures/iso/selected.ppm"
cmp -- "$captures/folder/selected.m2ts" "$captures/iso/selected.m2ts"
printf 'BD-J folder and ISO graphics and selected transport bytes match.\n'
