#!/usr/bin/env bash
# Installs Bånder with the published Docker Compose images in one command.
set -euo pipefail

# The braces make bash read the script to its end before it runs any of it. With `curl | bash` the
# script is the standard input of every command in it, and `docker compose exec` would read the rest.
# A download that breaks off runs nothing.
{

usage() {
    cat <<'EOF'
Install Bånder with Docker Compose in one command.

Usage:
  curl -fsSL https://baander.app/install.sh | bash
  curl -fsSL https://baander.app/install.sh | bash -s -- --media /path/to/music
  bash deploy/compose/install.sh [options]

The installer writes docker-compose.yml and .env to the installation directory,
starts the deployment with `docker compose up -d --wait`, creates the first-party
OAuth clients, creates the first super administrator, and, for each --media,
creates a library that reads your folder where it is, and scans it. Bånder never
changes anything in the folder. A later run in the same directory keeps the
folders and settings of earlier runs, but for the options it is given.

Options:
  --dir DIR                 Installation directory (default: ~/baander)
  --name NAME               Deployment project name (default: baander)
  --version VERSION         Published Bånder image tag (default: latest)
  --origin URL              Address users open (default: http://localhost:PORT)
  --port PORT               Gateway TCP port (default: 8080)
  --listen-address ADDRESS  Gateway listen address (default: 127.0.0.1)
  --size GB                 Host starting point from 1 to 64 GB (default: 16)
  --capability CAPABILITY   transcode or remux (default: transcode)
  --admin-email EMAIL       Super administrator email (default: admin@baander.app)
  --admin-name NAME         Super administrator display name (default: Admin)
  --admin-password PASSWORD Super administrator password; generated and printed
                            once when omitted
  --media DIR               Folder with your media; repeat it for more folders.
                            The next three options belong to the --media before
                            them, or to the first one
  --media-type TYPE         music, movie, tv_show, publication or book
                            (default: music)
  --library-name NAME       Library display name (default: the folder's name)
  --library-slug SLUG       Library slug (generated from the name when omitted)
  --copy-media              Copy the folders of this run into Docker's media
                            volume instead of reading them where they are
  -h, --help                Show this help

The same values can be supplied through BAANDER_INSTALL_DIR, BAANDER_NAME,
BAANDER_VERSION, BAANDER_ORIGIN, BAANDER_LISTEN_PORT, BAANDER_LISTEN_ADDRESS,
BAANDER_SIZE, BAANDER_CAPABILITY, BAANDER_ADMIN_EMAIL, BAANDER_ADMIN_NAME,
BAANDER_ADMIN_PASSWORD, BAANDER_MEDIA_DIR, BAANDER_MEDIA_TYPE,
BAANDER_LIBRARY_NAME, BAANDER_LIBRARY_SLUG and BAANDER_COPY_MEDIA=true. The four
media values describe the first folder. The Compose passthrough
variables BAANDER_PULL_IMAGES, BAANDER_POSTGRES_VERSION, BAANDER_GATEWAY_IMAGE,
BAANDER_REDIS_IMAGE, BAANDER_CONFIG_FILE, BAANDER_HARDWARE_ACCELERATOR,
BAANDER_HARDWARE_DEVICE, BAANDER_HARDWARE_GROUP, BAANDER_ANNOUNCE_AS and
DOCKER_SOCKET are kept in .env when set.

Requires Linux with a rootful Docker daemon, the Docker Compose plugin, curl
when the Compose file is not beside this script, and a free TCP port.
EOF
}

fail() {
    printf 'install.sh: %s\n' "$*" >&2
    exit 1
}

info() {
    printf '%s\n' "$*"
}

single_line() {
    local label=$1 value=$2
    if [[ $value == *$'\n'* || $value == *$'\r'* ]]; then
        fail "$label must be a single line."
    fi
}

set_option() {
    local option=$1 value=${2:-}
    [[ -n $value ]] || fail "$option requires a value."
    case "$option" in
        --dir) install_dir=$value ;;
        --name) name=$value ;;
        --version) version=$value ;;
        --origin) origin=$value ;;
        --port) port=$value ;;
        --listen-address) listen_address=$value ;;
        --size) size=$value ;;
        --capability) capability=$value ;;
        --admin-email) admin_email=$value ;;
        --admin-name) admin_name=$value ;;
        --admin-password) admin_password=$value ;;
        --media)
            # The first one takes the place of BAANDER_MEDIA_DIR and the options given so far.
            ((media_options == 0)) || current=${#media_dirs[@]}
            media_options=$((media_options + 1))
            media_dirs[current]=$value
            media_types[current]=${media_types[current]:-}
            library_names[current]=${library_names[current]:-}
            library_slugs[current]=${library_slugs[current]:-}
            ;;
        --media-type) media_types[current]=$value ;;
        --library-name) library_names[current]=$value ;;
        --library-slug) library_slugs[current]=$value ;;
        *) fail "Unknown option: $option (use --help)." ;;
    esac
}

install_dir="${BAANDER_INSTALL_DIR:-$HOME/baander}"
name="${BAANDER_NAME:-}"
version="${BAANDER_VERSION:-}"
origin="${BAANDER_ORIGIN:-}"
port="${BAANDER_LISTEN_PORT:-}"
listen_address="${BAANDER_LISTEN_ADDRESS:-}"
size="${BAANDER_SIZE:-}"
capability="${BAANDER_CAPABILITY:-}"
admin_email="${BAANDER_ADMIN_EMAIL:-}"
admin_name="${BAANDER_ADMIN_NAME:-Admin}"
admin_password="${BAANDER_ADMIN_PASSWORD:-}"
copy_media="${BAANDER_COPY_MEDIA:-false}"
# One entry per folder in each list; the options after a --media go to its entry.
media_dirs=("${BAANDER_MEDIA_DIR:-${BAANDER_MEDIA:-}}")
media_types=("${BAANDER_MEDIA_TYPE:-}")
library_names=("${BAANDER_LIBRARY_NAME:-}")
library_slugs=("${BAANDER_LIBRARY_SLUG:-}")
media_options=0
current=0
# Compose prefers the caller's environment to .env, where this script keeps the folders.
unset BAANDER_MEDIA_FOLDERS BAANDER_INSTALL_DIR

while (($# > 0)); do
    case "$1" in
        -h|--help)
            usage
            exit 0
            ;;
        --copy-media)
            copy_media=true
            shift
            ;;
        --*=*)
            set_option "${1%%=*}" "${1#*=}"
            shift
            ;;
        --*)
            option=$1
            shift
            (($# > 0)) || fail "$option requires a value."
            set_option "$option" "$1"
            shift
            ;;
        *)
            fail "Unexpected argument: $1 (use --help)."
            ;;
    esac
done

for value in "$name" "$version" "$origin" "$port" "$listen_address" "$size" "$capability" \
    "$admin_email" "$admin_name" "$admin_password" "${media_dirs[@]}" "${media_types[@]}" \
    "${library_names[@]}" "${library_slugs[@]}" "$install_dir"; do
    single_line "An option" "$value"
done

# expand_home PATH prints it with the home directory for a leading ~, which the shell leaves alone in --media=~/Music.
expand_home() {
    case "$1" in
        "~") printf '%s\n' "$HOME" ;;
        "~/"*) printf '%s\n' "$HOME/${1#"~/"}" ;;
        *) printf '%s\n' "$1" ;;
    esac
}

# absolute_path PATH prints it without links, as far as it exists. Not every system has realpath -m.
absolute_path() {
    local path=$1 missing=""
    [[ $path == /* ]] || path="$PWD/$path"
    while [[ ! -d $path ]]; do
        missing="/$(basename -- "$path")$missing"
        path="$(dirname -- "$path")"
    done
    path="$(CDPATH='' cd -- "$path" && pwd -P)" || return 1
    printf '%s\n' "${path%/}$missing"
}

# saved_value KEY sets value to what an earlier run, or its owner, wrote into .env, or to nothing.
# It reads what Compose reads the same way and refuses the rest: a wrong guess would change the server.
saved_value() {
    local line quote="'"
    value=""
    [[ -f $env_file ]] || return 0
    line="$(grep -E "^[[:space:]]*(export[[:space:]]+)?$1=" "$env_file" | tail -n 1)" || return 0
    value="${line#*=}"
    value="${value%$'\r'}"
    value="${value%"${value##*[![:space:]]}"}"
    if [[ $value == \'*\' && ${#value} -ge 2 ]]; then
        value="${value:1:${#value}-2}"
        value="${value//\\$quote/$quote}"
        return
    fi
    if [[ $value == \"*\" && ${#value} -ge 2 ]]; then
        value="${value:1:${#value}-2}"
    fi
    if [[ $value == *[\'\"\\\$\#]* ]]; then
        fail "Cannot read $1 in $env_file. Write its value between single quotes, for example $1='...'."
    fi
}

install_dir="$(expand_home "$install_dir")"
[[ ! -e $install_dir || -d $install_dir ]] || fail "The installation directory is not a directory: $install_dir"
install_dir="$(absolute_path "$install_dir")" || fail "You may not open the installation directory."
compose_file="$install_dir/docker-compose.yml"
env_file="$install_dir/.env"

# What this run does not say, an earlier run in the same directory did.
earlier_run=false
if [[ -f $env_file ]]; then
    earlier_run=true
    [[ -r $env_file ]] || fail "You may not read $env_file, which holds the settings of this installation. Run the installer as the user who owns it."
fi
saved_value BAANDER_NAME
[[ -z $value || -z $name || $value == "$name" ]] \
    || fail "$install_dir belongs to the installation $value. Leave out the name to change that one, or give $name a directory of its own with --dir."
name="${name:-${value:-baander}}"
saved_value BAANDER_VERSION
version="${version:-${value:-latest}}"
saved_value BAANDER_LISTEN_PORT
saved_port=$value
port="${port:-${value:-8080}}"
saved_value BAANDER_ORIGIN
# An address with the old port in it follows the port.
[[ -z $saved_port || $value != *":$saved_port" ]] || value="${value%:*}:$port"
origin="${origin:-$value}"
saved_value BAANDER_LISTEN_ADDRESS
listen_address="${listen_address:-${value:-127.0.0.1}}"
saved_value BAANDER_SIZE
size="${size:-${value:-16}}"
saved_value BAANDER_CAPABILITY
capability="${capability:-${value:-transcode}}"
passed_through=(BAANDER_PULL_IMAGES BAANDER_POSTGRES_VERSION BAANDER_GATEWAY_IMAGE BAANDER_REDIS_IMAGE \
    BAANDER_CONFIG_FILE BAANDER_HARDWARE_ACCELERATOR BAANDER_HARDWARE_DEVICE BAANDER_HARDWARE_GROUP \
    DOCKER_SOCKET BAANDER_ANNOUNCE_AS)
for variable in "${passed_through[@]}"; do
    [[ -z ${!variable:-} ]] || continue
    saved_value "$variable"
    printf -v "$variable" '%s' "$value"
done
saved=()
saved_value BAANDER_MEDIA_FOLDERS
[[ -z $value ]] || IFS=: read -r -a saved <<< "$value"
# Without an address given, a later run leaves the accounts of the server alone.
default_admin=false
if [[ -z $admin_email ]]; then
    default_admin=true
    admin_email=admin@baander.app
fi

if [[ ! $name =~ ^[a-z][a-z0-9-]{2,40}$ ]]; then
    fail "Deployment name requires 3-41 lowercase letters, digits or hyphens, starting with a letter."
fi
if [[ ! $port =~ ^[0-9]+$ ]] || ((10#$port < 1 || 10#$port > 65535)); then
    fail "TCP port must be between 1 and 65535."
fi
port=$((10#$port))
if [[ ! $size =~ ^[0-9]+$ ]] || ((10#$size < 1 || 10#$size > 64)); then
    fail "Size must be a whole number of gigabytes between 1 and 64."
fi
size=$((10#$size))
case "$capability" in
    transcode|remux) ;;
    *) fail "Capability must be transcode or remux." ;;
esac
if [[ ! $listen_address =~ ^[0-9A-Fa-f:.]+$ ]]; then
    fail "Listen address must be an IPv4 or IPv6 address."
fi
if [[ -z $origin ]]; then
    origin="http://localhost:${port}"
fi
if [[ ! $origin =~ ^https?://[^[:space:]]+$ ]]; then
    fail "Origin must be an http or https URL without spaces."
fi
if [[ -z $admin_email || $admin_email == *[[:space:]]* || $admin_email != *@* ]]; then
    fail "Administrator email must look like an email address."
fi
if [[ -z $admin_name ]]; then
    fail "Administrator name must not be empty."
fi
if [[ -n $admin_password ]] && ((${#admin_password} < 8 || ${#admin_password} > 255)); then
    fail "Administrator password must be between 8 and 255 characters."
fi
case "${copy_media,,}" in
    1|true|yes|on) copy_media=true ;;
    ''|0|false|no|off) copy_media=false ;;
    *) fail "BAANDER_COPY_MEDIA must be true or false." ;;
esac
# Without a folder the other media options say nothing.
[[ -n ${media_dirs[0]} ]] || media_dirs=()
for i in "${!media_dirs[@]}"; do
    dir="$(expand_home "${media_dirs[i]}")"
    [[ -d $dir ]] || fail "There is no folder $dir. If it is on a drive or a network share, mount that first."
    dir="$(CDPATH='' cd -- "$dir" 2>/dev/null && pwd -P)" || fail "You may not open the folder ${media_dirs[i]}. Run the installer as a user who may."
    [[ $copy_media == false || -r $dir ]] || fail "Media directory is not readable: $dir"
    media_dirs[i]=$dir
    if [[ -z ${library_names[i]} ]]; then
        library_names[i]="$(basename -- "$dir")"
    fi
    if [[ -z ${library_slugs[i]} ]]; then
        library_slugs[i]="$(printf '%s' "${library_names[i]}" | LC_ALL=C tr '[:upper:]' '[:lower:]' \
            | LC_ALL=C sed -e 's/[^a-z0-9][^a-z0-9]*/-/g' -e 's/^-//' -e 's/-$//')"
        [[ -n ${library_slugs[i]} ]] || library_slugs[i]="media"
    fi
    if [[ ! ${library_slugs[i]} =~ ^[a-z0-9]+(-[a-z0-9]+)*$ ]]; then
        fail "Library slug must contain lowercase letters, digits and single hyphens."
    fi
    media_types[i]=${media_types[i]:-music}
    case "${media_types[i]}" in
        music|movie|tv_show|publication|book) ;;
        *) fail "Media type must be music, movie, tv_show, publication or book." ;;
    esac
    for ((j = 0; j < i; j++)); do
        [[ ${library_slugs[j]} != "${library_slugs[i]}" ]] \
            || fail "${media_dirs[j]} and ${media_dirs[i]} would both become the library ${library_slugs[i]}. Give one of them another name with --library-name or --library-slug."
    done
done

command -v docker >/dev/null 2>&1 || fail "Docker is required but was not found on PATH."
docker info >/dev/null 2>&1 || fail "Cannot connect to the Docker daemon. Run this as a user with access to the rootful daemon."
docker compose version >/dev/null 2>&1 || fail "The Docker Compose plugin is required (docker compose version failed)."
security_options="$(docker info --format '{{json .SecurityOptions}}' 2>/dev/null || true)"
if [[ ${security_options,,} == *rootless* ]]; then
    fail "A rootful Docker daemon is required; the rootless daemon cannot apply the worker kill order."
fi

script_path="${BASH_SOURCE[0]:-$0}"
script_dir=""
case "$script_path" in
    */*) script_dir="$(cd -- "$(dirname -- "$script_path")" && pwd -P)" ;;
esac
compose_source="${BAANDER_COMPOSE_FILE:-}"
if [[ -z $compose_source && -n $script_dir && -f "$script_dir/docker-compose.yml" ]]; then
    compose_source="$script_dir/docker-compose.yml"
fi
if [[ -n $compose_source ]]; then
    [[ -f $compose_source ]] || fail "Compose file does not exist: $compose_source"
else
    command -v curl >/dev/null 2>&1 || fail "curl is required to download the Compose file."
fi

tmp_compose=""
tmp_env=""
cleanup() {
    [[ -z $tmp_compose ]] || rm -f -- "$tmp_compose"
    [[ -z $tmp_env ]] || rm -f -- "$tmp_env"
}
trap cleanup EXIT

application_image="ghcr.io/baander-app/baander:${version}"
operator_image="ghcr.io/baander-app/baander-operator:${version}"

# Everything below, up to the first file this script writes, only looks. A folder that Bånder
# cannot read therefore leaves the installation and the running server as they were.
refuse() {
    fail "$*"$'\n'"Nothing was changed."
}

pulls_images() {
    case "${BAANDER_PULL_IMAGES:-true}" in
        0|[Ff][Aa][Ll][Ss][Ee]|[Nn][Oo]|[Oo][Ff][Ff]) return 1 ;;
    esac
}

pull_image() {
    info "Downloading $1..."
    docker pull --quiet "$1" >/dev/null || refuse "Could not download $1."
}

# library_place SLUG prints where the library with this slug has its files, or nothing.
library_place() {
    local web libraries
    web="$(docker ps --quiet --filter "label=com.docker.compose.project=$name" --filter label=com.docker.compose.service=web)" \
        || refuse "Cannot list the running containers."
    if [[ -n $web ]]; then
        libraries="$(docker exec "$web" php bin/console --no-interaction app:library:list --json)" \
            || refuse "Could not read the library list of the running server."
        printf '%s\n' "$libraries" | awk -v slug="\"$1\"" '
            $1 == "\"slug\":" { found = ($2 == slug || $2 == slug ",") }
            found && $1 == "\"path\":" { sub(/^[^:]*: "/, ""); sub(/",?$/, ""); print; exit }'
    elif docker volume inspect "${name}-media" >/dev/null 2>&1 \
        && docker run --rm --network none --user 0:0 --no-healthcheck --entrypoint test \
            --mount "type=volume,src=${name}-media,dst=/storage/media,readonly" "$application_image" -d "/storage/media/$1"; then
        # An earlier run left a copy, or half of one, and only the server knows whether a library plays from it.
        refuse "The media volume holds a copy of $1, and this script cannot ask Bånder about it while Bånder is stopped. Start it first with: cd '$install_dir' && docker compose up -d --wait"
    fi
}

# check_folders IMAGE [DOCKER_OPTION...] -- ARGUMENT... runs the image's own check and sets answer.
# An image from before that check is downloaded again once.
check_folders() {
    local image=$1 status=0 options=() call=("$@")
    shift
    while [[ $1 != -- ]]; do
        options+=("$1")
        shift
    done
    shift
    # BusyBox knows -k alone, and reports the signal (143) where GNU reports 124; the shell notes a killed process.
    answer="$(exec 3>&1 2>/dev/null; timeout -k 5 60 docker run --rm --interactive --name "$check" --no-healthcheck --network none \
        --cap-drop ALL --security-opt no-new-privileges --read-only "${options[@]}" \
        --entrypoint php "$image" -n bin/check-media-folders.php "$@" 2>&3)" || status=$?
    if [[ $answer == *"Could not open input file"* ]]; then
        if [[ $pulled != *" $image "* ]] && pulls_images; then
            pull_image "$image"
            pulled+=" $image "
            check_folders "${call[@]}"
            return
        fi
        refuse "The Bånder image $image is too old to read a folder where it is. Update with a newer --version, or copy the media with --copy-media."
    fi
    return "$status"
}

# explain_docker NAME=PATH [--timeout] puts Docker's answer into words, and returns 3, or 4 for a folder it must not mount.
explain_docker() {
    local entry=$1 message=$answer
    shift
    check_folders "$application_image" -- refusal "$@" "$entry" <<< "$message"
}

folders=()
absent=()
if [[ $copy_media == false && ${#media_dirs[@]} -gt 0 ]] || ((${#saved[@]} > 0)); then
    info "Checking the media folders..."
    [[ -z ${BAANDER_CONFIG_FILE:-} ]] \
        || refuse "BAANDER_CONFIG_FILE names your own configuration. Write the folders in its mediaFolders instead, for example {\"music\": \"/srv/music\"}."
    pulled=""
    for image in "$operator_image" "$application_image"; do
        docker image inspect "$image" >/dev/null 2>&1 || pull_image "$image"
    done
    folders=("${saved[@]}")
    for i in "${!media_dirs[@]}"; do
        [[ $copy_media == false ]] || break
        entry="${library_slugs[i]}=${media_dirs[i]}"
        for known in "${saved[@]}"; do
            [[ ${known%%=*} == "${library_slugs[i]}" ]] || continue
            [[ $known == "$entry" ]] \
                || refuse "The library ${library_slugs[i]} already reads ${known#*=}, and a library cannot move to another folder. Give ${media_dirs[i]} another name with --library-slug. If you no longer want the old folder, remove $known from BAANDER_MEDIA_FOLDERS in $env_file."
            continue 2
        done
        place="$(library_place "${library_slugs[i]}")"
        if [[ -n $place && $place != "/media/${library_slugs[i]}" ]]; then
            info "Library ${library_slugs[i]} already has its own copy of the media, in $place; ${media_dirs[i]} is not used."
            continue
        fi
        folders+=("$entry")
    done
fi
if ((${#folders[@]} > 0)); then
    check="${name}-folder-check-$$"
    removal=$'\n'"If you no longer want a saved folder, remove its entry from BAANDER_MEDIA_FOLDERS in $env_file."
    ((${#saved[@]} > 0)) || removal=""
    docker_root="$(docker info --format '{{.DockerRootDir}}')" || refuse "Cannot connect to the Docker daemon."
    status=0
    check_folders "$operator_image" -- paths "--docker=$docker_root" "--installation=$install_dir" "${folders[@]}" </dev/null || status=$?
    case $status in
        0) ;;
        3) refuse "$answer$removal" ;;
        *) refuse "Could not check the media folders: $answer" ;;
    esac
    for entry in "${folders[@]}"; do
        known=()
        for before in "${saved[@]}"; do
            [[ $before != "$entry" ]] || known=(--saved)
        done
        status=0
        check_folders "$application_image" \
            --mount "type=bind,src=${entry#*=},dst=/media/${entry%%=*},readonly,bind-propagation=rprivate,bind-recursive=readonly" \
            -- mounted "${known[@]}" "$entry" </dev/null || status=$?
        case $status in
            0|3|4) ;;
            124|137|143)
                timeout -k 5 10 docker rm --force "$check" >/dev/null 2>&1 || true
                check="$check-timeout"
                status=0
                explain_docker "$entry" --timeout || status=$?
                ;;
            *)
                status=0
                explain_docker "$entry" || status=$?
                ;;
        esac
        removal="If you no longer want this folder, remove $entry from BAANDER_MEDIA_FOLDERS in $env_file."
        if ((${#known[@]} == 0)); then
            ((status == 0)) || refuse "$answer"
        elif ((status == 0)); then
            [[ -z $answer ]] || info "Bånder reads this folder, but look at what it holds: $answer"
        elif ((status == 3)); then
            info "Bånder goes on without a folder for now, and its library keeps its titles: $answer"$'\n'"Bånder adds it again once it can be read. $removal"
            absent+=("${entry%%=*}")
        else
            refuse "$answer"$'\n'"$removal"
        fi
    done
fi

mkdir -p -- "$install_dir"
tmp_compose="$(mktemp "$install_dir/.docker-compose.XXXXXX")"
if [[ -n $compose_source ]]; then
    cp -- "$compose_source" "$tmp_compose"
else
    compose_url="${BAANDER_COMPOSE_URL:-https://raw.githubusercontent.com/baander-app/baander/master/deploy/compose/docker-compose.yml}"
    curl -fsSL --retry 3 --max-time 60 "$compose_url" -o "$tmp_compose" \
        || fail "Could not download the Compose file from $compose_url."
fi
chmod 0644 "$tmp_compose"

tmp_env="$(mktemp "$install_dir/.env.XXXXXX")"
chmod 0600 "$tmp_env"
write_env() {
    local value=$2
    single_line "$1" "$value"
    # Compose reads a single-quoted value as written, without variables or comments.
    [[ $value =~ ^[A-Za-z0-9_./:@%+,=-]*$ && $1 != BAANDER_MEDIA_FOLDERS ]] || value="'${value//\'/\\\'}'"
    printf '%s=%s\n' "$1" "$value" >> "$tmp_env"
}
write_env BAANDER_NAME "$name"
write_env BAANDER_VERSION "$version"
write_env BAANDER_ORIGIN "$origin"
write_env BAANDER_LISTEN_ADDRESS "$listen_address"
write_env BAANDER_LISTEN_PORT "$port"
write_env BAANDER_SIZE "$size"
write_env BAANDER_CAPABILITY "$capability"
for variable in "${passed_through[@]}"; do
    [[ -z ${!variable} ]] || write_env "$variable" "${!variable}"
done
if ((${#folders[@]} > 0)); then
    write_env BAANDER_MEDIA_FOLDERS "$(IFS=:; printf '%s' "${folders[*]}")"
    write_env BAANDER_INSTALL_DIR "$install_dir"
fi
if [[ $earlier_run == true ]]; then
    # What the owner added stays: every line but the settings this script writes.
    managed="$(IFS='|'; printf '%s' "BAANDER_NAME|BAANDER_VERSION|BAANDER_ORIGIN|BAANDER_LISTEN_ADDRESS|BAANDER_LISTEN_PORT|BAANDER_SIZE|BAANDER_CAPABILITY|BAANDER_MEDIA_FOLDERS|BAANDER_INSTALL_DIR|${passed_through[*]}")"
    grep -vE "^[[:space:]]*(export[[:space:]]+)?($managed)=" "$env_file" >> "$tmp_env" || true
fi
# Both files are complete now, so a failure above leaves the installation as it was.
mv -f -- "$tmp_compose" "$compose_file"
tmp_compose=""
mv -f -- "$tmp_env" "$env_file"
tmp_env=""

install_log="$install_dir/install.log"
: > "$install_log"
chmod 0600 "$install_log"

compose() {
    (cd -- "$install_dir" && docker compose "$@")
}

console() {
    compose -p "$name" exec -T web php bin/console --no-interaction "$@"
}

console_quiet() {
    if ! console -q "$@" >"$install_log" 2>&1; then
        tail -n 80 "$install_log" >&2 || true
        return 1
    fi
}

console_json() {
    if ! console "$@" 2>>"$install_log"; then
        tail -n 80 "$install_log" >&2 || true
        return 1
    fi
}

info "Starting Bånder in $install_dir..."
if ! compose up -d --wait; then
    fail "Docker Compose could not start the deployment. Follow the controller log with: cd '$install_dir' && docker compose logs -f controller"
fi

info "Creating the sign-in clients..."
console_quiet app:auth:setup-clients --origin="$origin" \
    || fail "Could not create the first-party sign-in clients."

if ! users_json="$(console_json app:user:list --json --limit=100)"; then
    fail "Could not read the user list."
fi
password_generated=false
admin_created=false
if [[ $default_admin == true && $earlier_run == true && $users_json == *'"email": '* ]]; then
    admin_email=""
elif [[ $users_json == *"\"email\": \"$admin_email\""* ]]; then
    info "Administrator $admin_email already exists; leaving the account unchanged."
else
    if [[ -z $admin_password ]]; then
        admin_password="$(od -An -N24 -v -tx1 /dev/urandom | tr -d ' \n')"
        password_generated=true
    fi
    printf '%s\n' "$admin_password" | console_quiet app:user:create "$admin_email" "$admin_name" \
        --password --role=super-admin --force \
        || fail "Could not create the administrator account $admin_email."
    admin_created=true
fi

created=()
if ((${#media_dirs[@]} > 0)); then
    if ! libraries_json="$(console_json app:library:list --json)"; then
        fail "Could not read the library list."
    fi
    for i in "${!media_dirs[@]}"; do
        slug=${library_slugs[i]}
        path="/media/$slug"
        if [[ $libraries_json == *"\"slug\": \"$slug\""* ]]; then
            info "Library $slug already exists; leaving the media and library unchanged."
            continue
        fi
        if [[ " ${absent[*]} " == *" $slug "* ]]; then
            info "The library $slug cannot be created yet. Run this command again when Bånder can read ${media_dirs[i]}."
            continue
        fi
        if [[ $copy_media == true ]]; then
            path="/storage/media/$slug"
            info "Copying media from ${media_dirs[i]} into the ${name}-media volume..."
            docker run --rm --network none --user 0:0 --security-opt label=disable --entrypoint sh \
                --mount "type=volume,src=${name}-media,dst=/storage/media" \
                --mount "type=bind,src=${media_dirs[i]},dst=/import,readonly" \
                "$application_image" \
                -ec 'mkdir -p "/storage/media/$1" && cp -R /import/. "/storage/media/$1/" && chown -R www-data:www-data "/storage/media/$1"' \
                sh "$slug" \
                || fail "Could not copy media from ${media_dirs[i]} into the media volume."
        fi
        info "Creating and scanning library ${library_names[i]}..."
        console_quiet app:library:create "${library_names[i]}" "$path" "${media_types[i]}" --slug "$slug" \
            || fail "Could not create the library ${library_names[i]}."
        console_quiet app:library:scan "$slug" \
            || fail "Could not scan the library $slug."
        if [[ $copy_media == true ]]; then
            created+=("${library_names[i]} (${media_dirs[i]} -> $path, ${media_types[i]})")
        else
            created+=("${library_names[i]} (${media_dirs[i]}, read where it is, ${media_types[i]})")
        fi
    done
fi

info ""
info "Bånder is running at $origin"
info "  Install directory: $install_dir"
[[ -z $admin_email ]] || info "  Administrator:     $admin_email"
if [[ $password_generated == true ]]; then
    info "  Generated password: $admin_password"
    info "  Save this password now; the installer does not store it."
elif [[ $admin_created == true ]]; then
    info "  Password:          the value you supplied"
fi
for library in "${created[@]}"; do
    info "  Library:           $library"
done
if ((${#created[@]} > 0)); then
    info "  Ingestion continues in the background; check the job monitor or library page."
fi

exit
}
