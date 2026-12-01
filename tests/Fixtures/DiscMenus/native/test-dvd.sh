#!/usr/bin/env bash
set -euo pipefail

if [[ $# != 3 || $1 != /* || $2 != /* || $3 != /* ]]; then
    echo 'Usage: test-dvd.sh ABSOLUTE_DVD_FOLDER ABSOLUTE_DVD_ISO ABSOLUTE_NEW_CAPTURE_DIRECTORY' >&2
    exit 2
fi

for tool in "${CXX:-c++}" pkg-config timeout cmp; do
    command -v "$tool" >/dev/null || { echo "Missing tool: $tool" >&2; exit 2; }
done

fixture_folder=$(realpath -e -- "$1")
fixture_iso=$(realpath -e -- "$2")
capture_directory=$3
[[ -d $fixture_folder && -f $fixture_iso ]]
if [[ -e $capture_directory || -L $capture_directory ]]; then
    echo "Capture directory already exists: $capture_directory" >&2
    exit 2
fi

source_directory=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
mkdir -- "$capture_directory"
mkdir -- "$capture_directory/folder" "$capture_directory/iso"
read -r -a library_flags <<< "$(pkg-config --cflags --libs dvdnav)"
"${CXX:-c++}" -std=c++17 -O2 -Wall -Wextra -Werror \
    "$source_directory/qualify-dvd.cpp" "${library_flags[@]}" \
    -o "$capture_directory/qualify-dvd"

run_proof() {
    local source=$1
    local destination=$2
    (
        ulimit -v 262144
        ulimit -t 10
        timeout --signal=TERM --kill-after=2s 15s \
            "$capture_directory/qualify-dvd" "$source" "$destination"
    ) > "$destination/events.log" 2> "$destination/native.log"
    tail -1 "$destination/events.log"
}

run_proof "$fixture_folder" "$capture_directory/folder"
run_proof "$fixture_iso" "$capture_directory/iso"
cmp "$capture_directory/folder/menu.mpg" "$capture_directory/iso/menu.mpg"
cmp "$capture_directory/folder/selected.mpg" "$capture_directory/iso/selected.mpg"
cmp "$capture_directory/folder/menu-clut.txt" "$capture_directory/iso/menu-clut.txt"
echo 'Folder and ISO native menu, palette and selected chapter packets match.'
