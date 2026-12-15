#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 4 ]]; then
    printf 'Usage: %s HDMV_FOLDER HDMV_ISO POPUP_FOLDER POPUP_ISO\n' "${0##*/}" >&2
    exit 2
fi
if [[ ! -d $1 || ! -f $2 || ! -d $3 || ! -f $4 ]]; then
    printf 'Provide the generated folder and ISO for each Blu-ray fixture.\n' >&2
    exit 2
fi

repo_dir=${BAANDER_ROOT:?Run this drill with php scripts/test.php run disc-menu-runtime.}
scratch_dir=$(mktemp -d)
trap 'rm -rf -- "$scratch_dir"' EXIT

cflags=$(pkg-config --cflags libbluray)
libs=$(pkg-config --libs libbluray)
read -r -a bluray_cflags <<< "$cflags"
read -r -a bluray_libs <<< "$libs"
"${CC:-cc}" -std=c11 -O2 -Wall -Wextra -Werror "${bluray_cflags[@]}" \
    "$repo_dir/tests/Fixtures/DiscMenus/native/qualify.c" "${bluray_libs[@]}" \
    -o "$scratch_dir/qualify"

mkdir -- "$scratch_dir/folder" "$scratch_dir/iso"
"$scratch_dir/qualify" hdmv "$1" "$scratch_dir/folder"
"$scratch_dir/qualify" hdmv "$2" "$scratch_dir/iso"
cmp -- "$scratch_dir/folder/selected.m2ts" "$scratch_dir/iso/selected.m2ts"
ffmpeg -nostdin -hide_banner -loglevel error -xerror -i "$scratch_dir/iso/selected.m2ts" \
    -map 0:v:0 -frames:v 1 -pix_fmt rgb24 -threads 1 -f rawvideo "$scratch_dir/title.rgb"
test -s "$scratch_dir/title.rgb"
printf 'The selected HDMV title bytes match and decode to a video frame.\n'

"$scratch_dir/qualify" popup "$3"
"$scratch_dir/qualify" popup "$4"
