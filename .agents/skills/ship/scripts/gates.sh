#!/usr/bin/env bash
# Runs the local gates for the change between <base> and HEAD, in the foreground.
# Each gate's output goes to the terminal and to $SHIP_LOG_DIR/<gate>.log.
# Stops at the first failing gate with exit 1.
# Usage: gates.sh <base-commit> [--full]   (--full adds `make ci`)

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

base="${1:?usage: gates.sh <base-commit> [--full]}"
full="${2:-}"

mapfile -t changed < <(git diff --name-only --diff-filter=d "$base" HEAD)
say "changed files since $(git rev-parse --short "$base"): ${#changed[@]}"
(( ${#changed[@]} > 0 )) || { say "nothing changed; no gates to run"; exit 0; }

php=(); analysed=(); tests=(); site=0
for f in "${changed[@]}"; do
    [[ "$f" == *.php && "$f" != ui/* ]] && analysed+=("$f")
    [[ "$f" == *.php && "$f" != ui/rn/* ]] && php+=("$f")
    [[ "$f" =~ ^(tests|packages/[^/]+/tests)/.*Test\.php$ ]] && tests+=("$f")
    [[ "$f" =~ $SITE_PATHS_RE ]] && site=1
done
say "PHP files: ${#php[@]}, test files: ${#tests[@]}, website affected: $site"

git diff --check "$base" HEAD || { say "gate diff-check: FAIL"; exit 1; }

if (( ${#php[@]} > 0 )); then
    gate php-lint bash -c 'for f; do php -l "$f" >/dev/null || exit 1; done' _ "${php[@]}" || exit 1
    if (( ${#analysed[@]} > 0 )); then
        gate phpstan make phpstan PHPSTAN_OPTIONS="--no-progress ${analysed[*]}" || exit 1
    fi
    gate check-imports composer check:imports || exit 1
fi
if (( ${#tests[@]} > 0 )); then
    gate phpunit-changed bash scripts/test-backend-container.sh "${tests[@]}" || exit 1
fi
if [[ "$full" == --full ]]; then
    gate make-ci make ci || exit 1
fi
if [[ "$site" == 1 ]]; then
    gate site-render-tests bash -c "cd '$REPO/ui/site' && node --test scripts/*.test.mjs" || exit 1
    gate site-typecheck bash -c "cd '$REPO/ui/site' && corepack yarn typecheck" || exit 1
    gate website-build make -C "$REPO" website-build || exit 1
    gate site-browser bash -c "cd '$REPO/ui/site' && corepack yarn test:browser" || exit 1
fi

if [[ "$DRY_RUN" == 1 ]]; then say "dry run: no gate ran"; else say "all gates passed; logs in $SHIP_LOG_DIR"; fi
echo "SHIP_SITE_AFFECTED=$site"
