#!/usr/bin/env bash
# Installs Bånder with the published Docker Compose images in one command.
set -euo pipefail

usage() {
    cat <<'EOF'
Install Bånder with Docker Compose in one command.

Usage:
  curl -fsSL https://baander.app/install.sh | bash
  curl -fsSL https://baander.app/install.sh | bash -s -- --media /path/to/music
  bash deploy/compose/install.sh [options]

The installer writes docker-compose.yml and .env to the installation directory,
starts the deployment with `docker compose up -d --wait`, creates the first-party
OAuth clients, creates the first super administrator, and, when --media is given,
copies that directory into the media volume, registers the library and scans it.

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
  --media DIR               Host media directory to copy into the media volume
  --media-type TYPE         music, podcast, audiobook, movie or tv_show
                            (default: music)
  --library-name NAME       Library display name (default: basename of --media)
  --library-slug SLUG       Library slug (generated from the name when omitted)
  -h, --help                Show this help

The same values can be supplied through BAANDER_INSTALL_DIR, BAANDER_NAME,
BAANDER_VERSION, BAANDER_ORIGIN, BAANDER_LISTEN_PORT, BAANDER_LISTEN_ADDRESS,
BAANDER_SIZE, BAANDER_CAPABILITY, BAANDER_ADMIN_EMAIL, BAANDER_ADMIN_NAME,
BAANDER_ADMIN_PASSWORD, BAANDER_MEDIA_DIR, BAANDER_MEDIA_TYPE,
BAANDER_LIBRARY_NAME and BAANDER_LIBRARY_SLUG. The Compose passthrough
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
        --media) media_dir=$value ;;
        --media-type) media_type=$value ;;
        --library-name) library_name=$value ;;
        --library-slug) library_slug=$value ;;
        *) fail "Unknown option: $option (use --help)." ;;
    esac
}

install_dir="${BAANDER_INSTALL_DIR:-$HOME/baander}"
name="${BAANDER_NAME:-baander}"
version="${BAANDER_VERSION:-latest}"
origin="${BAANDER_ORIGIN:-}"
port="${BAANDER_LISTEN_PORT:-8080}"
listen_address="${BAANDER_LISTEN_ADDRESS:-127.0.0.1}"
size="${BAANDER_SIZE:-16}"
capability="${BAANDER_CAPABILITY:-transcode}"
admin_email="${BAANDER_ADMIN_EMAIL:-admin@baander.app}"
admin_name="${BAANDER_ADMIN_NAME:-Admin}"
admin_password="${BAANDER_ADMIN_PASSWORD:-}"
media_dir="${BAANDER_MEDIA_DIR:-${BAANDER_MEDIA:-}}"
media_type="${BAANDER_MEDIA_TYPE:-music}"
library_name="${BAANDER_LIBRARY_NAME:-}"
library_slug="${BAANDER_LIBRARY_SLUG:-}"

while (($# > 0)); do
    case "$1" in
        -h|--help)
            usage
            exit 0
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
    "$admin_email" "$admin_name" "$admin_password" "$media_dir" "$media_type" \
    "$library_name" "$library_slug" "$install_dir"; do
    single_line "An option" "$value"
done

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
if [[ -n $media_dir ]]; then
    [[ -d $media_dir ]] || fail "Media directory does not exist: $media_dir"
    [[ -r $media_dir ]] || fail "Media directory is not readable: $media_dir"
    media_dir="$(cd -- "$media_dir" && pwd -P)"
    if [[ -z $library_name ]]; then
        library_name="$(basename -- "$media_dir")"
        [[ -n $library_name ]] || library_name="Media"
    fi
    if [[ -z $library_slug ]]; then
        library_slug="$(printf '%s' "$library_name" | tr '[:upper:]' '[:lower:]' \
            | sed -e 's/[^a-z0-9][^a-z0-9]*/-/g' -e 's/^-//' -e 's/-$//')"
        [[ -n $library_slug ]] || library_slug="media"
    fi
    if [[ ! $library_slug =~ ^[a-z0-9]+(-[a-z0-9]+)*$ ]]; then
        fail "Library slug must contain lowercase letters, digits and single hyphens."
    fi
    case "$media_type" in
        music|podcast|audiobook|movie|tv_show) ;;
        *) fail "Media type must be music, podcast, audiobook, movie or tv_show." ;;
    esac
fi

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

case "$install_dir" in
    "~") install_dir="$HOME" ;;
    "~/"*) install_dir="${HOME}/${install_dir#"~/"}" ;;
esac
mkdir -p -- "$install_dir"
install_dir="$(cd -- "$install_dir" && pwd -P)"
compose_file="$install_dir/docker-compose.yml"
env_file="$install_dir/.env"
tmp_compose=""
tmp_env=""
cleanup() {
    [[ -z $tmp_compose ]] || rm -f -- "$tmp_compose"
    [[ -z $tmp_env ]] || rm -f -- "$tmp_env"
}
trap cleanup EXIT

tmp_compose="$(mktemp "$install_dir/.docker-compose.XXXXXX")"
if [[ -n $compose_source ]]; then
    cp -- "$compose_source" "$tmp_compose"
else
    compose_url="${BAANDER_COMPOSE_URL:-https://raw.githubusercontent.com/baander-app/baander/master/deploy/compose/docker-compose.yml}"
    curl -fsSL --retry 3 --max-time 60 "$compose_url" -o "$tmp_compose" \
        || fail "Could not download the Compose file from $compose_url."
fi
chmod 0644 "$tmp_compose"
mv -f -- "$tmp_compose" "$compose_file"
tmp_compose=""

tmp_env="$(mktemp "$install_dir/.env.XXXXXX")"
chmod 0600 "$tmp_env"
write_env() {
    single_line "$1" "$2"
    printf '%s=%s\n' "$1" "$2" >> "$tmp_env"
}
write_env BAANDER_NAME "$name"
write_env BAANDER_VERSION "$version"
write_env BAANDER_ORIGIN "$origin"
write_env BAANDER_LISTEN_ADDRESS "$listen_address"
write_env BAANDER_LISTEN_PORT "$port"
write_env BAANDER_SIZE "$size"
write_env BAANDER_CAPABILITY "$capability"
for variable in BAANDER_PULL_IMAGES BAANDER_POSTGRES_VERSION BAANDER_GATEWAY_IMAGE \
    BAANDER_REDIS_IMAGE BAANDER_CONFIG_FILE BAANDER_HARDWARE_ACCELERATOR \
    BAANDER_HARDWARE_DEVICE BAANDER_HARDWARE_GROUP DOCKER_SOCKET; do
    if [[ -n ${!variable:-} ]]; then
        write_env "$variable" "${!variable}"
    fi
done
if [[ -n ${BAANDER_ANNOUNCE_AS:-} ]]; then
    # Free text: Compose reads a single-quoted value as written, without variables or comments.
    write_env BAANDER_ANNOUNCE_AS "'${BAANDER_ANNOUNCE_AS//\'/\\\'}'"
fi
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
if [[ $users_json == *"\"email\": \"$admin_email\""* ]]; then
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

library_created=false
if [[ -n $media_dir ]]; then
    if ! libraries_json="$(console_json app:library:list --json)"; then
        fail "Could not read the library list."
    fi
    if [[ $libraries_json == *"\"slug\": \"$library_slug\""* ]]; then
        info "Library $library_slug already exists; leaving the media and library unchanged."
    else
        info "Copying media from $media_dir into the ${name}-media volume..."
        docker run --rm --network none --user 0:0 --security-opt label=disable --entrypoint sh \
            --mount "type=volume,src=${name}-media,dst=/storage/media" \
            --mount "type=bind,src=${media_dir},dst=/import,readonly" \
            "ghcr.io/baander-app/baander:${version}" \
            -ec 'mkdir -p "/storage/media/$1" && cp -R /import/. "/storage/media/$1/" && chown -R www-data:www-data "/storage/media/$1"' \
            sh "$library_slug" \
            || fail "Could not copy media from $media_dir into the media volume."
        info "Creating and scanning library $library_name..."
        console_quiet app:library:create "$library_name" "/storage/media/${library_slug}" "$media_type" --slug "$library_slug" \
            || fail "Could not create the library $library_name."
        console_quiet app:library:scan "$library_slug" \
            || fail "Could not scan the library $library_slug."
        library_created=true
    fi
fi

info ""
info "Bånder is running at $origin"
info "  Install directory: $install_dir"
info "  Administrator:     $admin_email"
if [[ $password_generated == true ]]; then
    info "  Generated password: $admin_password"
    info "  Save this password now; the installer does not store it."
elif [[ $admin_created == true ]]; then
    info "  Password:          the value you supplied"
fi
if [[ $library_created == true ]]; then
    info "  Library:           $library_name ($media_dir -> /storage/media/$library_slug, $media_type)"
    info "  Ingestion continues in the background; check the job monitor or library page."
fi
