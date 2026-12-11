#!/usr/bin/env bash
set -euo pipefail
# The verifier decodes each unit's whole sample stream; at the 565 s bound both streams of a
# maximum-4 profile need about 140 MiB, over the CLI's default 128M.
exec php -d memory_limit=512M "$(dirname "$0")/test-worker-autoscaling-container.php" "$@"
