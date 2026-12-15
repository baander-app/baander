#!/usr/bin/env bash
set -euo pipefail
exec php "$(dirname "$0")/test.php" run transcode-publication-browser "$@"
