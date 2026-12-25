#!/usr/bin/env bash
set -euo pipefail
cd "${BAANDER_ROOT:?Run this drill with php scripts/test.php run transcode-publication-browser.}"
: "${BAANDER_TEST_IMAGE:?Set BAANDER_TEST_IMAGE to the CI image with PHP, FFmpeg 8 and test dependencies.}"
artifacts="${BAANDER_TEST_ARTIFACTS:-$PWD/var/test-runs/transcode-publication-browser-$(date +%s)-$$}"
mkdir -p "$artifacts"
chmod 700 "$artifacts"
workspace="$(mktemp -d /tmp/baander-publication-browser.XXXXXXXX)"
fixture="baander-publication-fixture-$(date +%s)-$$"
browser="${fixture}-browser"
# Each flag is set before its docker command runs: a create the daemon completes after a signal
# interrupted its client still leaves a container, so cleanup removes both names whenever a create
# may have run, copies evidence only from a container that was started, and the listing at its
# end proves both names are gone.
fixture_created=0
fixture_started=0
browser_created=0
browser_started=0
step=
# Runs one bounded step in the background and waits for it: bash runs an INT or TERM trap only
# between commands, and `wait` returns as soon as one arrives.
bounded() {
    local status=0
    timeout "$@" &
    step=$!
    wait "$step" || status=$?
    step=
    return "$status"
}
# The child that a bounded step forks holds these traps until it runs `timeout`: a signal in that
# moment reaches it too, and it must not clean up beside the drill's own shell.
cleanup() {
    local status=$? cleanup_status=0
    if [ "$BASHPID" != "$$" ]; then return; fi
    trap - EXIT INT TERM
    if [ -n "$step" ]; then kill "$step" 2>/dev/null || true; fi
    if [ "$browser_created" = 1 ]; then
        timeout 10s docker logs "$browser" > "$artifacts/browser.log" 2>&1 || true
        if [ "$browser_started" = 1 ] && mkdir -p "$artifacts/browser"; then
            timeout 10s docker cp "$browser:/work/evidence/." "$artifacts/browser" >/dev/null 2>&1 || cleanup_status=1
        fi
        timeout 10s docker rm -f "$browser" >/dev/null 2>&1 || true
    fi
    if [ "$fixture_created" = 1 ]; then
        timeout 10s docker logs "$fixture" > "$artifacts/fixture.log" 2>&1 || true
        if [ "$fixture_started" = 1 ] && mkdir -p "$artifacts/media"; then
            timeout 10s docker cp "$fixture:/tmp/baander-publication/." "$artifacts/media" >/dev/null 2>&1 || cleanup_status=1
        fi
        timeout 10s docker stop --time 5 "$fixture" >/dev/null 2>&1 || true
        timeout 10s docker rm -f "$fixture" >/dev/null 2>&1 || true
    fi
    if docker container ls --all --format '{{.Names}}' > "$workspace/containers"; then
        if grep -Fxq -e "$fixture" -e "$browser" "$workspace/containers"; then cleanup_status=1; fi
    else cleanup_status=1
    fi
    printf '{"cleanupVerified":%s}\n' "$([ "$cleanup_status" = 0 ] && echo true || echo false)" > "$artifacts/cleanup.json"
    rm -rf "$workspace"
    if [ "$cleanup_status" != 0 ]; then
        echo 'Publication browser cleanup could not be verified.' >&2
        status=1
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
browser_image="$(php -r '
require "scripts/bootstrap.php";
$image = \Baander\Configuration\ToolingConfiguration::forRepository(getcwd(), getenv())->images->role("browser");
$package = json_decode(file_get_contents("ui/web/node_modules/playwright-core/package.json"), true, flags: JSON_THROW_ON_ERROR);
$image->assertPlaywrightVersion($package["version"]);
echo $image->reference;
')"
mkdir -p "$workspace/assets" "$workspace/browser/node_modules"
node - "$workspace/assets/versions.json" <<'JS'
const { readFileSync, writeFileSync } = require('node:fs')
const dashjs = JSON.parse(readFileSync('ui/web/node_modules/dashjs/package.json')).version
const playwright = JSON.parse(readFileSync('ui/web/node_modules/playwright-core/package.json')).version
const declared = JSON.parse(readFileSync('ui/web/package.json')).dependencies.dashjs
if (dashjs !== declared) throw new Error(`Install the declared dash.js ${declared} dependency.`)
writeFileSync(process.argv[2], JSON.stringify({ dashjs, playwright }))
JS
cp ui/web/node_modules/dashjs/dist/modern/umd/dash.all.min.js "$workspace/assets/"
cp ui/web/tests/e2e/transcode-publication/index.html "$workspace/assets/"
cp "$workspace/assets/versions.json" "$workspace/browser/versions.json"
cp ui/web/tests/e2e/transcode-publication/browser.mjs "$workspace/browser/"
cp tests/browser/https-proxy.mjs "$workspace/browser/"
cp -R ui/web/node_modules/playwright-core "$workspace/browser/node_modules/"
fixture_created=1
bounded 30s docker create --name "$fixture" --network none --memory=1g --pids-limit=128 --user root \
    -e BAANDER_PROGRESSIVE_DIRECTORY=/tmp/baander-publication \
    --entrypoint php "$BAANDER_TEST_IMAGE" /var/www/html/tests/Fixtures/Transcode/PublicationBrowserBootstrap.php >/dev/null
# Copy the current implementation into a disposable CI container. No running
# application, database or host media directory is mounted or modified.
bounded 30s docker cp src/. "$fixture:/var/www/html/src/"
bounded 30s docker cp tests/Fixtures/Transcode "$fixture:/var/www/html/tests/Fixtures/"
bounded 30s docker cp "$workspace/assets" "$fixture:/tmp/baander-publication-assets"
fixture_started=1
docker start "$fixture" >/dev/null
ready=0
for attempt in $(seq 1 100); do
    if bounded 2s docker exec "$fixture" test -s /tmp/baander-publication/ready.json; then ready=1; break; fi
    if [ "$(docker inspect --format '{{.State.Running}}' "$fixture")" != true ]; then break; fi
    sleep 0.2
done
if [ "$ready" != 1 ]; then
    echo 'The real publication fixture did not become ready. Its last output:' >&2
    bounded 10s docker logs --tail 20 "$fixture" >&2 2>&1 || true
    exit 1
fi
docker cp "$fixture:/tmp/baander-publication/ready.json" "$workspace/browser/ready.json"
browser_created=1
bounded 30s docker create --name "$browser" --network "container:$fixture" --memory=1g --pids-limit=256 \
    --entrypoint node "$browser_image" /work/browser.mjs >/dev/null
docker cp "$workspace/browser" "$browser:/work"
echo "Publication browser evidence: $artifacts"
browser_started=1
bounded 100s docker start -a "$browser"
test "$(docker inspect --format '{{.State.ExitCode}}' "$browser")" = 0
docker cp "$browser:/work/evidence/result.json" "$artifacts/result.json"
node - "$artifacts/result.json" <<'JS'
const { readFileSync } = require('node:fs')
const result = JSON.parse(readFileSync(process.argv[2]))
if (result.passed !== true) throw new Error('The reference DASH browser did not qualify natural EOF.')
console.log(JSON.stringify({ passed: true, browser: result.browser, dashjs: result.dashjs,
  decodedFrames: result.final.decodedFrames, audioEvidence: result.audioEvidence,
  duration: result.final.duration, ended: result.final.ended }))
JS
