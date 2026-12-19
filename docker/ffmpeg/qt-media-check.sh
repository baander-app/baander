#!/usr/bin/env bash
# Verifies a Bånder Qt media prefix on POSIX hosts. The cross-platform checks
# live in qt-media-check.py beside this wrapper.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
python="${PYTHON:-}"
if [ -z "$python" ]; then
    for candidate in python3 python; do
        if command -v "$candidate" >/dev/null 2>&1; then
            python="$candidate"
            break
        fi
    done
fi
if [ -z "$python" ]; then
    echo "qt-media-check.sh: python3 is required beside qt-media-check.py" >&2
    exit 2
fi
exec "$python" "$script_dir/qt-media-check.py" "$@"
