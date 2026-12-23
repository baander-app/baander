#!/usr/bin/env bash
# Shared helpers for the release scripts. Source it; do not run it.

set -euo pipefail

REPO="$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)"
REMOTES=(origin baander-github)
MAIN_BRANCH=master
SITE_URL=https://baander.app
SOCIAL_CARD="$SITE_URL/assets/site/social-card.png"
VERCEL_SCOPE=martin-juuls-projects
VERCEL_PROJECT=baander
DRY_RUN="${DRY_RUN:-0}"
SHIP_LOG_DIR="${SHIP_LOG_DIR:-$REPO/var/ship/$(TZ=Europe/Copenhagen date +%Y%m%d-%H%M%S)}"

# Paths whose change reaches the public website, from .github/workflows/website.yaml.
SITE_PATHS_RE='^(docs-book/|STRATEGY\.md$|CONCEPTS\.md$|THIRD_PARTY\.md$|deploy/preset/|ui/site/|ui/design-tokens/|ui/web/public/[^/]*\.svg$|packages/baander-dev-website/|packages/baander-audio-core/bench/results/|packages/baander-audio-core/CMakeLists\.txt$|scripts/build-website\.php$|scripts/website-router\.php$)'

now() { TZ=Europe/Copenhagen date '+%Y-%m-%d %H:%M %Z'; }
say() { printf '[%s] %s\n' "$(TZ=Europe/Copenhagen date +%H:%M:%S)" "$*"; }
die() { say "ABORT: $*" >&2; exit 1; }

# Runs a mutating command, or prints it under DRY_RUN=1.
act() {
    if [[ "$DRY_RUN" == 1 ]]; then
        printf '  would run:'; printf ' %q' "$@"; printf '\n'
    else
        "$@"
    fi
}

# Runs a gate in the foreground, teeing its output to a named log.
gate() {
    local name="$1"; shift
    mkdir -p "$SHIP_LOG_DIR"
    local log="$SHIP_LOG_DIR/$name.log"
    if [[ "$DRY_RUN" == 1 ]]; then
        printf '  would run gate %s:' "$name"; printf ' %q' "$@"; printf '\n'
        return 0
    fi
    say "gate $name (log: $log)"
    if "$@" 2>&1 | tee "$log"; then
        say "gate $name: PASS"
    else
        say "gate $name: FAIL (log: $log)"
        return 1
    fi
}
