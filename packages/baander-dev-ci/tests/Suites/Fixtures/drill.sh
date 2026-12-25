#!/usr/bin/env bash
# A shell drill for the suite command's tests. It records its starting directory, its root,
# its scenario and its arguments in DRILL_RECORD. "exit N" exits with N; "wait" traps INT
# and TERM as the browser drills do and runs a one-second cleanup on TERM; "step" runs a long
# bounded step as the browser drills do, with their INT, TERM and EXIT traps; "zero" exits 0
# on INT or TERM.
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
    step)
        step=
        bounded() {
            local status=0
            timeout "$@" &
            step=$!
            wait "$step" || status=$?
            step=
            return "$status"
        }
        cleanup() {
            if [ "$BASHPID" != "$$" ]; then return; fi
            printf trapped > "$DRILL_RECORD.trap"
            if [ -n "$step" ]; then kill "$step" 2>/dev/null || true; fi
            sleep 1
            printf ' cleaned' >> "$DRILL_RECORD.trap"
        }
        trap cleanup EXIT
        trap 'exit 130' INT
        trap 'exit 143' TERM
        : > "$DRILL_RECORD.ready"
        bounded 30s sleep 30
        ;;
    zero)
        trap 'exit 0' INT TERM
        : > "$DRILL_RECORD.ready"
        while :; do sleep 0.1; done
        ;;
esac
