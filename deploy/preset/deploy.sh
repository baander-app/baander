#!/usr/bin/env bash
# Builds and runs a source installation from a host with Docker and a shell. The build and
# deployment tools are PHP programs, so they run in the operator image, which holds PHP, the
# Docker client and the tools themselves.
set -euo pipefail

# The images are built on the daemon that will run them, not in another builder's cache.
unset BUILDX_BUILDER BUILDKIT_HOST

# Where the operator image keeps its Docker client. A saved deployment names the client that manages it.
readonly OPERATOR_CLIENT=/usr/local/bin/docker

usage() {
    cat <<'EOF_USAGE'
Build and run Bånder from a source checkout. The host needs Docker, Git and bash.

Usage:
  deploy.sh build    [--tag TAG] [--revision REVISION]
  deploy.sh generate --size GIGABYTES --capability remux|transcode [--name NAME]
                     [--origin ORIGIN] [--address IP] [--port PORT] [--output FILE]
  deploy.sh render   --config FILE --state DIRECTORY
  deploy.sh start    --config FILE --state DIRECTORY [--workers-removed]
  deploy.sh stop     --state DIRECTORY [--workers-removed]
  deploy.sh status   --state DIRECTORY
  deploy.sh pull     --config FILE --state DIRECTORY

build compiles the web frontend, builds the images baander-app, baander-worker,
baander-operator and baander-database from the checkout this script is in, and
fetches the gateway and Redis images. When all are there, it gives the four images
one TAG (default: local) and prints the configuration's "images" object.

The other actions run the deployment tool in the operator image that the configuration
names; stop and status use the one the saved deployment names, and generate uses
baander-operator:local. BAANDER_OPERATOR_IMAGE selects another one. Only pull fetches
the operator image.

build runs before the checkout has an operator image. Its PHP comes from
ghcr.io/baander-app/baander-operator:latest, or from the operator image that
BAANDER_BUILD_IMAGE names. BAANDER_FFMPEG_IMAGE names another FFmpeg image to build on.
EOF_USAGE
}

fail() {
    printf 'deploy.sh: %s\n' "$*" >&2
    exit 1
}

info() {
    printf '%s\n' "$*" >&2
}

on_daemon() {
    docker image inspect "$1" > /dev/null 2>&1
}

# json_string KEY FILE prints the one string that FILE stores under KEY.
json_string() {
    tr -d '\n' < "$2" | sed -n -e 's#\\/#/#g' -e 's/.*"'"$1"'"[[:space:]]*:[[:space:]]*"\([^"\\]*\)".*/\1/p'
}

# mount_path PATH [OPTION] shows the tool a host path under its own name.
mount_path() {
    [[ $1 != *[,\"]* ]] || fail "Docker cannot mount a path with a comma or a quotation mark: $1"
    run_tool+=(--mount "type=bind,src=$1,dst=$1${2:+,$2}")
}

# share_directory DIRECTORY mounts a private directory, which it creates when it is missing.
share_directory() {
    mount_path "$1"
    (umask 077 && mkdir -p -- "$1")
}

# prepare_tool ENDPOINT sets run_tool, the start of a command that runs /bin/sh in an operator
# image, and points this script's own Docker calls at the same daemon. The container runs as the
# calling user, who joins the group of the Docker socket, so that the files it writes belong to
# that user. HOME needs a value: a user the image does not know gets /.
prepare_tool() {
    local socket="${1#unix://}" settings="${DOCKER_CONFIG:-${HOME:-}/.docker}/config.json"
    [[ $1 == unix:///* ]] || fail "The Docker daemon must listen on a local Unix socket, not on $1."
    [[ -S $socket ]] || fail "The Docker socket does not exist: $socket"
    export DOCKER_HOST=$1
    run_tool=(docker run --rm --init --entrypoint /bin/sh
        --user "$(id -u):$(id -g)" --group-add "$(stat -Lc '%g' "$socket")"
        --security-opt no-new-privileges --security-opt label=disable
        --env HOME=/tmp --env "DOCKER_HOST=$1")
    mount_path "$socket"
    [[ ! -r $settings || $settings == *[,\"]* ]] || run_tool+=(--mount "type=bind,src=$settings,dst=/run/docker-client.json,readonly")
}

# The endpoint of the daemon that the caller's Docker client uses.
selected_endpoint() {
    docker context inspect --format '{{.Endpoints.docker.Host}}' || fail "Docker reported no daemon."
}

# client_settings COMMAND prints a script for the container that gives the Docker client there the
# caller's registry logins and proxies, and then runs COMMAND. A login in a credential helper stays
# out, because the helper is a program on the host.
client_settings() {
    cat <<'EOF_SETTINGS'
if [ -f /run/docker-client.json ]; then
    (umask 077 && mkdir -p "$HOME/.docker" && php -r '
        $settings = json_decode((string) file_get_contents("/run/docker-client.json"), true) ?? [];
        $logins = array_filter($settings["auths"] ?? [], static fn(array $login): bool => isset($login["auth"]));
        echo json_encode((object) array_filter(["auths" => $logins, "proxies" => $settings["proxies"] ?? []]));
    ' > "$HOME/.docker/config.json")
fi
EOF_SETTINGS
    printf '%s\n' "$1"
}

build() {
    local tag=local revision="" root node gateway redis endpoint name target image unfinished
    while (($# > 0)); do
        case "$1" in
            --tag | --revision) [[ -n ${2:-} ]] || fail "$1 requires a value." ;;
            *) fail "Unknown build option: $1 (use --help)." ;;
        esac
        case "$1" in
            --tag) tag=$2 ;;
            --revision) revision=$2 ;;
        esac
        shift 2
    done
    root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd -P)"
    [[ -f $root/Dockerfile && -f $root/scripts/build-application.php ]] \
        || fail "build needs a source checkout; run the deploy/preset/deploy.sh of one."
    if [[ -z $revision ]]; then
        # Git would search the parent directories and name the revision of a repository around this one.
        [[ -e $root/.git ]] || fail "$root is not a Git checkout; name its revision with --revision."
        revision="$(git -C "$root" describe --always --abbrev=40 --exclude '*' --dirty)"
    fi
    node="$(sed -n 's/^FROM \(node:[^ ]*\) AS node-dist$/\1/p' "$root/Dockerfile")"
    gateway="$(json_string gateway "$root/deploy/preset/example-16gb-transcode.json")"
    redis="$(json_string redis "$root/deploy/preset/example-16gb-transcode.json")"
    [[ -n $node && -n $gateway && -n $redis ]] || fail "The checkout names no Node, gateway or Redis image."

    endpoint="$(selected_endpoint)"
    prepare_tool "$endpoint"
    mount_path "$root"
    [[ -z ${BAANDER_FFMPEG_IMAGE:-} ]] || run_tool+=(--env BAANDER_FFMPEG_IMAGE)
    image="${BAANDER_BUILD_IMAGE:-ghcr.io/baander-app/baander-operator:latest}"
    run_tool+=(--workdir "$root" "$image" -ec)

    info "Building the web frontend..."
    docker run --rm --init --user "$(id -u):$(id -g)" --security-opt label=disable \
        --env HOME=/tmp --env COREPACK_ENABLE_DOWNLOAD_PROMPT=0 \
        --mount "type=bind,src=$root,dst=/src" --workdir /src/ui/web "$node" \
        sh -ec 'corepack yarn install --immutable && corepack yarn build && node scripts/verify-build.mjs' >&2

    info "Installing the build tool's packages..."
    "${run_tool[@]}" 'composer --working-dir=scripts install --no-dev --no-interaction --no-progress' >&2 \
        || fail "The build tool does not run in $image. If that image is older than this checkout, fetch it again with 'docker pull $image'."

    # The build tool refuses to log into a directory that other users can write to.
    mkdir -p -- "$root/var/image-builds"
    chmod go-w "$root/var/image-builds"
    # The images get their TAG together, after the last one is built: a build that fails leaves the
    # images of the release that is running.
    unfinished="$tag-unfinished"
    for name in app worker operator; do
        case "$name" in
            app) target=production ;;
            worker) target=worker ;;
            operator) target=dev-operator ;;
        esac
        info "Building baander-$name; its log is $root/var/image-builds/$name.log..."
        "${run_tool[@]}" "$(client_settings 'exec php scripts/build-application.php "$@"')" build-application \
            --target "$target" --revision "$revision" --tag "baander-$name:$unfinished" \
            --log "$root/var/image-builds/$name.log" >&2
    done
    info "Building baander-database..."
    docker build --file "$root/docker/postgres/Dockerfile" --tag "baander-database:$unfinished" "$root/docker" >&2
    for name in "$gateway" "$redis"; do
        on_daemon "$name" || docker pull --quiet "$name" >&2
    done
    for name in app worker operator database; do
        docker tag "baander-$name:$unfinished" "baander-$name:$tag"
    done
    for name in app worker operator database; do
        docker image rm "baander-$name:$unfinished" > /dev/null
    done

    info "Built revision $revision. Set these images in the deployment configuration:"
    cat <<EOF_IMAGES
"images": {
    "application": "baander-app:$tag",
    "worker": "baander-worker:$tag",
    "operator": "baander-operator:$tag",
    "postgres": "baander-database:$tag",
    "gateway": "$gateway",
    "redis": "$redis"
}
EOF_IMAGES
}

preset() {
    local action=$1 arguments=("$@") config="" state="" output="" endpoint="" image index
    for ((index = 1; index < ${#arguments[@]}; index++)); do
        case "${arguments[index]}" in
            --config=* | --state=* | --output=*) fail "Write ${arguments[index]%%=*} and its value as two words." ;;
            --config | --state | --output) ;;
            *) continue ;;
        esac
        [[ -n ${arguments[index + 1]:-} ]] || fail "${arguments[index]} requires a value."
        case "${arguments[index++]}" in
            --config)
                [[ ${arguments[index]} == /* ]] || arguments[index]="$PWD/${arguments[index]}"
                config="${arguments[index]}"
                ;;
            --state) state="${arguments[index]}" ;;
            --output) output="${arguments[index]}" ;;
        esac
    done
    [[ -z $config || -f $config ]] || fail "The configuration does not exist: $config"
    [[ -z $state || $state == /* ]] || fail "The state directory needs an absolute path, not $state."
    [[ -z $output || $output == /* ]] || fail "The output needs an absolute path, not $output."
    # Without this the saved deployment would seem not to exist.
    [[ ! -d $state || -x $state ]] || fail "You may not read $state; run this command as its owner, $(stat -c '%U' "$state")."

    image="${BAANDER_OPERATOR_IMAGE:-}"
    if [[ -n $state && -f $state/state.json ]]; then
        [[ $(json_string executable "$state/state.json") == "$OPERATOR_CLIENT" ]] \
            || fail "The deployment in $state belongs to scripts/deploy-preset.php; manage it with that tool."
        endpoint="$(json_string endpoint "$state/state.json")"
    fi
    if [[ -z $image && -n $config ]]; then
        image="$(json_string operator "$config")"
        [[ -n $image ]] || fail "The configuration names no operator image: $config"
    elif [[ -z $image && -n $state ]]; then
        [[ -f $state/state.json ]] || fail "There is no saved deployment in $state."
        image="$(json_string operator "$state/state.json")"
        [[ -n $image ]] || fail "The saved deployment names no operator image: $state/state.json"
    fi
    image="${image:-baander-operator:local}"
    # A saved deployment stays on the daemon it was first rendered against.
    [[ -n $endpoint ]] || endpoint="$(selected_endpoint)"
    prepare_tool "$endpoint"
    # Every path keeps its name in the container: the deployment's saved record and its Compose
    # document hold paths that the daemon resolves on the host.
    [[ -z $config ]] || mount_path "$config" readonly
    if [[ $action == pull ]]; then
        docker pull --quiet "$image" >&2
    elif ! on_daemon "$image"; then
        fail "The Docker daemon does not have the operator image $image. Build it with 'deploy.sh build', fetch it with 'docker pull', or name another one in BAANDER_OPERATOR_IMAGE."
    fi
    run_tool+=(--network none)
    [[ -z $state ]] || share_directory "$state"
    [[ -z $output ]] || share_directory "$(dirname -- "$output")"
    # The tool reads which group owns the hardware encoder's device node. The mount shows it the
    # node; the container's device rules still refuse to open it.
    [[ ! -d /dev/dri ]] || mount_path /dev/dri readonly
    # exec, so that a signal reaches the Docker client, which passes it on to the tool.
    # shellcheck disable=SC2016 # The container's shell expands APP_HOME.
    exec "${run_tool[@]}" "$image" -ec "$(client_settings 'exec php "$APP_HOME/scripts/deploy-preset.php" "$@"')" deploy-preset "${arguments[@]}"
}

for argument in "${1:---help}" "$@"; do
    case "$argument" in
        -h | --help)
            usage
            exit 0
            ;;
    esac
done
command -v docker > /dev/null 2>&1 || fail "Docker is required but was not found on PATH."
case "$1" in
    build)
        shift
        build "$@"
        ;;
    generate | render | start | stop | status | pull) preset "$@" ;;
    *) fail "Unknown action: $1 (use --help)." ;;
esac
