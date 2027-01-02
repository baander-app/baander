#!/usr/bin/env bash
# Starts the client from a finished DMG, as on a Mac that has neither Qt nor Homebrew, and prints which of its parts work.
set -euo pipefail

usage() {
    cat <<'USAGE'
Usage: check-start-macos.sh [--software-renderer] DMG

Copies the app out of the DMG into an empty folder and runs `baander --check-start` there. The app keeps its
settings and keys apart from those of the user.

Options:
  --software-renderer  Draw without OpenGL, for a machine that has none. Films are not proven then.
  -h, --help           Show this help
USAGE
}

fail() {
    echo "check-start-macos.sh: $*" >&2
    exit 1
}

software=""
case "${1:-}" in
    -h|--help)
        usage
        exit 0
        ;;
    --software-renderer)
        software="QT_QUICK_BACKEND=software"
        shift
        ;;
esac
[ "$#" -eq 1 ] && [ -f "$1" ] || { usage >&2; exit 2; }

work_dir=$(mktemp -d "${TMPDIR:-/tmp}/baander-start.XXXXXX")
mounted=""
cleanup() {
    if [ -n "$mounted" ]; then hdiutil detach "$mounted" -force >/dev/null || true; fi
    rm -rf "$work_dir"
}
trap cleanup EXIT

hdiutil attach "$1" -nobrowse -readonly -mountpoint "$work_dir/dmg" >/dev/null
mounted="$work_dir/dmg"
app=$(find "$mounted" -maxdepth 1 -type d -name '*.app' -print -quit)
[ -n "$app" ] || fail "no app in $1"
codesign --verify --deep --strict "$app" || fail "the signature of the app is not valid"
# Under the name that Finder gives to a second copy: a user may rename the app.
ditto "$app" "$work_dir/Bånder 2.app"

report="$work_dir/report.txt"
status=0
# Nothing of the build's environment reaches the app. QSG_INFO names the renderer.
env -i HOME="$HOME" USER="${USER:-}" TMPDIR="${TMPDIR:-/tmp}" PATH=/usr/bin:/bin QSG_INFO=1 ${software:+"$software"} \
    "$work_dir/Bånder 2.app/Contents/MacOS/baander" --check-start "$report" || status=$?
[ ! -f "$report" ] || cat "$report"
[ "$status" -eq 0 ] || fail "the packaged app ended its check with $status"
