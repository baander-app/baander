#!/usr/bin/env bash
# Runs the local gates for the change between <base> and HEAD, in the foreground.
# Each gate's output goes to the terminal and to $SHIP_LOG_DIR/<gate>.log.
# Stops at the first failing gate with exit 1.
# Usage: gates.sh <base-commit> [--full]   (--full adds `make ci`)
#
# The catalog suites come from `php scripts/test.php select`: a suite of a selected CI job
# runs here when it starts no image that CI builds from the commit and this host meets its
# catalog requirements. Every other suite of a selected job, and every selected job without
# a suite, is printed as left to CI.

source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$REPO"

base="${1:?usage: gates.sh <base-commit> [--full]}"
full="${2:-}"

CATALOG=packages/baander-configuration/resources/test-suites.json
# Image roles that CI's build job makes from the commit: CI_IMAGE, its -proxy target and the
# postgres-image output.
BUILT_ROLES=(application postgres proxy)

has() {
    local tool
    for tool; do command -v "$tool" >/dev/null || return 1; done
}

joined() {
    local list
    printf -v list '%s, ' "$@"
    printf '%s' "${list%, }"
}

# Whether this host meets a host requirement of the catalog, as its vocabulary describes it.
# A name missing here fails, so a new requirement leaves its suites to CI until it is added.
meets() {
    case "$1" in
        docker) docker info >/dev/null 2>&1 ;;
        composer) [[ -f vendor/autoload.php ]] ;;
        relay-vendor) [[ -f relay/vendor/autoload.php ]] ;;
        corepack) has corepack && [[ -d ui/web/node_modules ]] ;;
        pdo_pgsql | sockets) php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$1" ;;
        registry-toolchain)
            [[ "$(uname -sm)" == 'Linux x86_64' ]] && has cmake ninja c++ make perl curl openssl sha256sum pkg-config python3 ;;
        registry-storage) [[ -n "${REGISTRY_FULL_DISK_ROOT:-}" && -d "$REGISTRY_FULL_DISK_ROOT" ]] ;;
        clang-tidy)
            [[ "$(clang-tidy --version 2>/dev/null)" == *'version 19.'* && "$(clang --version 2>/dev/null)" == *'version 19.'* ]] \
                && has cmake ninja make perl curl tar pkg-config ;;
        emscripten) [[ "$("${EMCC:-emcc}" --version 2>/dev/null)" == *' 6.0.3 '* ]] && has make node ;;
        libbluray) has cc pkg-config ffmpeg && pkg-config --exists libbluray ;;
        *) return 1 ;;
    esac
}

mapfile -t changed < <(git diff --name-only --diff-filter=d "$base" HEAD)
say "changed files since $(git rev-parse --short "$base"): ${#changed[@]}"
(( ${#changed[@]} > 0 )) || { say "nothing changed; no gates to run"; exit 0; }

php=(); analysed=(); tests=(); site=0
for f in "${changed[@]}"; do
    [[ "$f" == *.php && "$f" != ui/* ]] && analysed+=("$f")
    [[ "$f" == *.php ]] && php+=("$f")
    [[ "$f" =~ ^(tests|packages/[^/]+/tests)/.*Test\.php$ ]] && tests+=("$f")
    [[ "$f" =~ $SITE_PATHS_RE ]] && site=1
done
say "PHP files: ${#php[@]}, test files: ${#tests[@]}, website affected: $site"

git diff --check "$base" HEAD || { say "gate diff-check: FAIL"; exit 1; }

# The selected jobs: the catalog's always-running jobs and every job the selection marks run.
selection="$(php scripts/test.php select --base "$base" --head HEAD --format text)" || die "the CI check selection failed"
printf '%s\n' "$selection"
always="$(php -r 'echo implode(" ", json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR)["selection"]["always"]);' "$CATALOG")" \
    || die "cannot read the always-running jobs from $CATALOG"
declare -A selected=()
for job in $always; do selected[$job]=1; done
while IFS= read -r line; do
    if [[ "$line" =~ ^\ \ ([^:]+):\ run ]]; then
        IFS=', ' read -ra record <<< "${BASH_REMATCH[1]}"
        for job in "${record[@]}"; do selected[$job]=1; done
    fi
done <<< "$selection"

# Each listed suite's requirements, image roles and CI jobs, as `list` resolves them.
listing="$(php scripts/test.php list)" || die "cannot list the catalog suites"
declare -A needs=() roles=() jobs=()
suites=(); id=''
while IFS= read -r line; do
    case "$line" in
        'Host requirements:') break ;;
        '' | 'Suites, run with '*) ;;
        '    Needs: '*) needs[$id]="${line#    Needs: }" ;;
        '    Images: '*) roles[$id]="${line#    Images: }" ;;
        '    CI jobs: '*) jobs[$id]="${line#    CI jobs: }" ;;
        ' '*) ;;
        *) id="$line"; suites+=("$id") ;;
    esac
done <<< "$listing"

runnable=(); left=(); declare -A claimed=()
for id in "${suites[@]}"; do
    IFS=', ' read -ra suite_jobs <<< "${jobs[$id]:-}"
    picked=()
    for job in "${suite_jobs[@]}"; do
        if [[ -n "${selected[$job]:-}" ]]; then picked+=("$job"); claimed[$job]=1; fi
    done
    (( ${#picked[@]} > 0 )) || continue
    reason=''
    IFS=', ' read -ra suite_roles <<< "${roles[$id]:-none}"
    for role in "${suite_roles[@]}"; do
        if [[ " ${BUILT_ROLES[*]} " == *" $role "* ]]; then reason="starts the $role image, which CI builds from the commit"; break; fi
    done
    if [[ -z "$reason" && "${needs[$id]:-none}" != none ]]; then
        IFS=', ' read -ra requirements <<< "${needs[$id]}"
        for requirement in "${requirements[@]}"; do
            meets "$requirement" || { reason="this host lacks $requirement"; break; }
        done
    fi
    if [[ -z "$reason" ]]; then runnable+=("$id"); else left+=("$id ($(joined "${picked[@]}")): $reason"); fi
done
unsuited=()
while IFS= read -r job; do
    if [[ -n "$job" && -z "${claimed[$job]:-}" ]]; then unsuited+=("$job"); fi
done < <(printf '%s\n' "${!selected[@]}" | sort)

say "catalog suites to run here: $( (( ${#runnable[@]} > 0 )) && joined "${runnable[@]}" || echo none)"
say "left to CI: ${#left[@]} suites of the selected jobs, and ${#unsuited[@]} selected jobs without a catalog suite"
for entry in "${left[@]}"; do printf '  %s\n' "$entry"; done
(( ${#unsuited[@]} == 0 )) || printf '  jobs without a catalog suite: %s\n' "$(joined "${unsuited[@]}")"

gate migration-order composer check:migration-order || exit 1
if (( ${#php[@]} > 0 )); then
    gate php-lint bash -c 'for f; do php -l "$f" >/dev/null || exit 1; done' _ "${php[@]}" || exit 1
    if (( ${#analysed[@]} > 0 )); then
        gate phpstan make phpstan PHPSTAN_OPTIONS="--no-progress ${analysed[*]}" || exit 1
    fi
    gate check-imports composer check:imports || exit 1
fi
if (( ${#tests[@]} > 0 )); then
    gate phpunit-changed php scripts/test.php run backend "${tests[@]}" || exit 1
fi
for id in "${runnable[@]}"; do
    gate "suite-$id" php scripts/test.php run "$id" || exit 1
done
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
