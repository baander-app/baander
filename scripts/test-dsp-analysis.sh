#!/usr/bin/env bash
set -euo pipefail
# The DSP jobs install no PHP tooling, so this hands over to the drill itself.
BAANDER_ROOT="$(cd -- "$(dirname -- "$0")/.." && pwd -P)"
export BAANDER_ROOT
exec bash "$BAANDER_ROOT/packages/dsp/tests/qualify-analysis.sh" "$@"
