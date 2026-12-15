#!/usr/bin/env bash
# A shell drill for the suite command's tests. It records its starting directory, its root,
# its scenario and its arguments in DRILL_RECORD. "exit N" exits with N; "wait" traps INT
# and TERM as the browser drills do and runs a one-second cleanup on TERM.
set -euo pipefail
start="$PWD"
cd "${BAANDER_ROOT:?Run this drill through the suite command.}"
printf '%s\n' "$start" "$BAANDER_ROOT" "${BAANDER_TEST_VIDEO_SCENARIO:-adaptive}" "$*" > "$DRILL_RECORD"
case "${1:-}" in
    exit) exit "$2" ;;
    wait)
        trap 'printf trapped > "$DRILL_RECORD.trap"; sleep 1; printf " cleaned" >> "$DRILL_RECORD.trap"; exit 143' TERM
        trap 'exit 130' INT
        : > "$DRILL_RECORD.ready"
        while :; do sleep 0.1; done
        ;;
esac
