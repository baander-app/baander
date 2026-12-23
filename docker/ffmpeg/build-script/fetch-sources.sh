#!/bin/bash
# Fills the build script's packages directory from the source manifest. An archive comes
# from the first of its addresses that serves its SHA-256; a Git source is fetched at its
# commit and archived here, so its bytes do not depend on a forge's archive generator.
set -euo pipefail

manifest=$1
mkdir -p "$2"
packages=$(realpath "$2")

fetch_archive() {
    local file=$1 sha256=$2 address
    shift 2
    for address in "$@"; do
        if curl -fsSL --connect-timeout 20 --retry 3 -o "$packages/$file" "$address" \
            && echo "$sha256  $packages/$file" | sha256sum -c -; then
            return 0
        fi
        echo "$file: $address does not serve the pinned archive." >&2
    done
    return 1
}

while read -r file pin source rest; do
    case $file in '' | '#'*) continue ;; esac
    case $pin in
        sha256:*)
            read -ra mirrors <<< "$rest"
            fetch_archive "$file" "${pin#sha256:}" "$source" "${mirrors[@]}"
            ;;
        git:*)
            commit=${pin#git:}
            repository=$(mktemp -d)
            git -c init.defaultBranch=source init -q "$repository"
            git -C "$repository" fetch -q --depth 1 "$source" "$commit"
            test "$(git -C "$repository" rev-parse FETCH_HEAD)" = "$commit"
            prefix=${file%.tar.gz}/
            if [ "$rest" = flat ]; then
                prefix=
            fi
            git -C "$repository" archive --format=tar.gz --prefix="$prefix" -o "$packages/$file" FETCH_HEAD
            rm -rf "$repository"
            echo "$packages/$file: commit $commit"
            ;;
        *)
            echo "$file is pinned by neither a SHA-256 nor a commit." >&2
            exit 1
            ;;
    esac
done < "$manifest"
