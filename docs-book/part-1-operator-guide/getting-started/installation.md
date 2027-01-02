# Install

This guide installs Bånder through either the [turnkey Docker Compose
installation](#turnkey-docker-compose) from pre-built images or the source-checkout
[deployment preset](../../../deploy/preset/README.md) below. Both run the gateway,
web server, PostgreSQL, the connection pooler, Redis and the background worker pair,
create the first account and scan a first library. Read
[Understanding Bånder](understanding-baander.md) for the component roles and
[Storage and data](storage-and-data.md) for where your data lives.

The development stacks are not installations. A worktree preview and the Compose
stack in the repository's `docker-compose.yml` both run with `APP_ENV=dev` and
mount the checkout into the web container; the
[developer guide](../../part-2-developer-guide/getting-started/development-environment.md)
describes them.

The source-checkout procedure below ran end to end on a disposable installation, on a
host without PHP. The [turnkey procedure](#turnkey-docker-compose) ran end to end with
locally built images. Both runs played media that was copied into Docker's media volume;
a later run of the one-command installer read
[media folders in place](#media-folders-in-place-2026-12-27).
[Verified](#verified) records what each run established and what each left unchecked.

## One-command install

On a Docker host that has what the [turnkey installation](#turnkey-docker-compose)
needs, run:

```bash
curl -fsSL https://baander.app/install.sh | bash
```

The installer needs Docker with the Compose plugin on a rootful daemon and `curl`
to download the script and Compose file. It writes `docker-compose.yml` into `~/baander` (or `--dir`),
writes a private `.env`, starts the deployment with `docker compose up -d --wait`,
creates the sign-in clients and a super administrator, and prints the generated
administrator password once. It creates no library until you give it a media
folder. Add `--media`, and the same command creates and scans a library that reads your
folder where it is:

```bash
curl -fsSL https://baander.app/install.sh | bash -s -- --media /path/to/music
```

Bånder copies nothing and cannot write into the folder. When it cannot read the folder,
the installer changes nothing and prints what to do.
[Media folders](storage-and-data.md#media-folders) says which folders it takes.

Repeat `--media` for more folders. The options for the type, `music`, `movie`,
`tv_show`, `publication` or `book`, and for the library's name follow the folder they belong to. The port and the
other settings take the same form:

```bash
curl -fsSL https://baander.app/install.sh | bash -s -- \
    --port 8080 \
    --media /path/to/music \
    --media /path/to/movies --media-type movie --library-name Movies
```

`curl -fsSL https://baander.app/install.sh | bash -s -- --help` prints every
option; the same values are accepted as `BAANDER_*` environment variables. The
defaults expose `http://localhost:8080`, select the 16 GB `transcode` starting
point, name the deployment `baander`, and create the administrator
`admin@baander.app`. Supply `--admin-password` or `BAANDER_ADMIN_PASSWORD` to
choose the password; otherwise the installer prints a random one and does not
store it. A later run in the same directory keeps the folders and settings of the
earlier ones, except for the options you give it. It leaves an existing administrator and
library with the same email or slug unchanged. The script also runs from a checkout as
`bash deploy/compose/install.sh`.

The installer performs the manual steps below. Follow them when you want to
manage the launcher yourself, use your own built images, or inspect each phase.

## Turnkey Docker Compose

For a first installation, use the pre-built images and the Compose file in
`deploy/compose/docker-compose.yml`. The Docker host needs a rootful daemon with
cgroup v2 on a local Unix socket, Docker Compose, a free TCP port and an x86-64 or
arm64 Linux host with enough memory for the selected [starting point](system-requirements.md).
The controller runs the same [deployment preset](../../../deploy/preset/README.md) as the
source installation below, so it keeps the generated secrets, size profile, kill
order, gateway and managed worker pair. The [one-command install](#one-command-install)
performs the steps below for you.

### 1. Get the Compose file

Download the file into a directory of its own, or copy it from a source checkout:

```bash
mkdir -p ~/baander && cd ~/baander
curl -fsSLO https://raw.githubusercontent.com/baander-app/baander/master/deploy/compose/docker-compose.yml
```

The launcher project is named `<BAANDER_NAME>-install` (`baander-install` for the
default name), separate from the deployment project `<BAANDER_NAME>`. Its
controller uses the operator image to pull the application, worker, operator,
PostgreSQL, gateway and Redis images for its `BAANDER_VERSION`.

### 2. Set the initial options

The defaults expose the web app at `http://localhost:8080`, select the 16 GB
`transcode` starting point and keep the listener on loopback. Create a `.env` file
beside the Compose file only for the values you want to change:

```bash
cat > .env <<'EOF'
BAANDER_VERSION=latest
BAANDER_ORIGIN=http://localhost:8080
EOF
```

`BAANDER_MEDIA_FOLDERS` lists the folders with your media as `name=/path`, with a colon
between two of them. Bånder reads them where they are, at `/media/<name>` inside its
containers:

```bash
BAANDER_MEDIA_FOLDERS='music=/path/to/music:movies=/path/to/movies'
```

`BAANDER_VERSION` selects one published tag for the application, worker and
operator images; PostgreSQL uses its `latest` image unless
`BAANDER_POSTGRES_VERSION` names another published tag. `BAANDER_SIZE` (1–64 GB)
chooses the nearest starting point and `BAANDER_CAPABILITY` is `transcode` or
`remux`. Set
`BAANDER_LISTEN_ADDRESS=0.0.0.0` only when clients on the local network should reach
the gateway directly; for HTTPS, put a reverse proxy in front of the gateway and
set `BAANDER_ORIGIN` to its public HTTPS URL. The default `BAANDER_ORIGIN` is
`http://localhost:<listen port>` when it is left unset. The controller writes the
resulting preset configuration to `/state/preset.json` in the
`${BAANDER_NAME}-install-state` volume on every start; for the default name that
is `baander-install-state`. Set `BAANDER_CONFIG_FILE` to an
existing file path inside a mounted volume when you want to manage the preset
configuration yourself. Set `BAANDER_PULL_IMAGES=false` when the images are already
present, such as in an air-gapped installation.

[Connect a phone or TV](connecting-a-phone-or-tv.md) explains which address to choose for
other devices and what each choice needs.

Set `BAANDER_ANNOUNCE_AS` to a name, such as `'Living room'`, to let the desktop client
find the server by searching the local network. This needs a `BAANDER_ORIGIN` that
other devices can open and a firewall that admits UDP port 41234; see
[Local network search](../../../deploy/preset/README.md#local-network-search).

For hardware encoding, set `BAANDER_CAPABILITY=transcode` and add
`BAANDER_HARDWARE_ACCELERATOR=vaapi`, `BAANDER_HARDWARE_DEVICE=/dev/dri/renderD128`
and `BAANDER_HARDWARE_GROUP` to the numeric group that owns that device node on the
host (`stat -c '%g' /dev/dri/renderD128`). The worker execution container receives
the device; the controller requires the group because it runs in its own container.
For `nvenc`, install the NVIDIA container toolkit and set the accelerator without
`BAANDER_HARDWARE_DEVICE` or `BAANDER_HARDWARE_GROUP`; for `qsv`, use the Intel
render node and its group. The worker qualifies the encoder when it starts and
refuses to play through a hardware path that fails that check. See
[Hardware acceleration](../media/hardware-acceleration.md).

### 3. Start the stack

```bash
docker compose up -d --wait
```

The first run pulls the published images, generates the five deployment secrets
under the state volume, creates PostgreSQL and Redis credentials, runs migrations,
starts web, the gateway, the log agent and the worker pair, and waits for the
controller health check to report that phase `running` and the workers are running.
If the first pull or startup needs attention, follow the controller log with
`docker compose logs -f controller`.

### 4. Create the first account and add media

Run console commands in the deployment's `web` service by project name:

```bash
docker compose -p baander exec web php bin/console app:auth:setup-clients --origin=http://localhost:8080
docker compose -p baander exec web php bin/console app:user:create admin@baander.app Admin --role super-admin
```

Set the same origin you chose above. The deployment creates no default account and
self-registration starts closed. Then create and scan a library for each folder in
`BAANDER_MEDIA_FOLDERS`, with the folder's name as its slug:

```bash
docker compose -p baander exec web php bin/console app:library:create "My Music" /media/music music --slug music
docker compose -p baander exec web php bin/console app:library:scan music
```

Wait for ingestion in the catalog, then open the origin and sign in as the first account.
[Checking the installation](#check-the-installation) applies to both installation paths.

### Stop, update and reset

Run these commands from the Compose file's directory (`~/baander` for the
one-command install). `docker compose down` sends the controller a stop signal; it retires
the worker pair and stops the deployment containers while keeping the volumes, state and
generated secrets. Change `BAANDER_VERSION` in `.env` and run `docker compose up -d --wait` again
to replace the deployment with the selected images. If the command ends before a long
database migration does, the controller still completes the update; see
[Database migrations](../maintenance/upgrading.md#database-migrations). Before you go back to an older
version, read [Media folders and older versions](../maintenance/upgrading.md#media-folders-and-older-versions).
Changing `BAANDER_SIZE`, `BAANDER_CAPABILITY`, `BAANDER_MEDIA_FOLDERS` or hardware options
in `.env` takes effect on the next controller start and replaces the deployment; the
database and media volumes stay.
`docker compose down -v` also removes the `${BAANDER_NAME}-install-state` volume
and would lose the generated secrets; back up that volume with your database before
deleting or moving it. The data volumes live in the deployment project `baander`
and remain when the launcher stops. If `docker system prune` removed the stopped worker
containers, the controller cannot confirm that they ended, and its log names the flag
`--workers-removed`; see
[Workers removed outside Bånder](../workers/background-work.md#workers-removed-outside-bånder).

The rest of this page is the source-checkout installation through the deployment
preset, which builds its images locally; use it when you build images yourself or
manage the preset configuration from the host.

## Prerequisites

- A Linux Docker host with cgroup v2 and a rootful Docker daemon on a local Unix
  socket. Rendering refuses a rootless daemon, which cannot apply the negative
  out-of-memory scores of the [kill order](system-requirements.md#kill-order). The
  host needs enough CPU and memory for web, PostgreSQL, Redis, the worker pair and
  the media jobs you run at once; containers carry no resource limits, and the
  media slots bound media work. [What you need](system-requirements.md) gives
  the measured cost of each job and the starting points for each host size.
- Docker with Compose and Buildx. The image builds pull base images and the
  project's FFmpeg image from public registries.
- Git and `bash`. The build and deployment tools are PHP programs; they run in the
  operator image, so the host needs no PHP and no Composer.
- A free TCP port on the address the gateway will listen on, and the media files
  you want to scan.

## Command context

Run every command in this guide on the Docker host, as an account with access to the
Docker socket. The `dc` function below works from any directory, also for the
[one-command installation](#one-command-install), which has no checkout. The commands of
an installation from source run from the checkout of the revision you deploy, as the
account that owns the private configuration: `deploy/preset/deploy.sh` builds the
images, and renders, starts, stops and reports the deployment. It runs the
deployment tool in the operator image that the configuration names, as your own
user, and `deploy/preset/deploy.sh --help` lists its actions.
The preset names its Compose project after the configuration's `name`, which this
guide sets to `baander` in [step 3](#3-write-the-private-configuration). Define
this function in the shell you use for the installation:

```bash
dc() {
    docker compose --project-name baander "$@"
}
```

If you choose another `name`, put it in place of `baander`. Docker Compose finds a
running service by its project name alone, so `dc` needs no Compose file for
`exec`, `logs` and `ps`. The preset keeps using the Docker daemon it first rendered
against; run `dc` with the same Docker context or `DOCKER_HOST`.

Operator pages run a console command in the web container in one form:

```bash
dc exec web php bin/console app:user:list
```

Pages add `-T`, as in `dc exec -T web php bin/console …`, where a command reads
standard input from a file or its output is captured. A plain `php bin/console …`
example applies only inside an application container, in its application
directory.

Use `dc` for `exec`, `logs` and `ps` only. The preset's `start` and `stop` actions
own the services, their start order and the worker pair. A `dc up` or `dc run`
from the checkout would read the checkout's development `docker-compose.yml`
under this deployment's project name, and `dc down` would remove the services
behind the preset's back.

Make commands select the checkout's development preview, or with
`INSTANCE=persistent` the persistent development instance. Neither selects this
installation. See [Which installation a command targets](understanding-baander.md#which-installation-a-command-targets).

## Install from source

Use a fresh checkout and fresh volumes. For an existing installation, follow
[Upgrading](../maintenance/upgrading.md) instead; do not replace its database or
media volumes.

### 1. Get the source

Clone the repository from its Git remote and select the revision to deploy:

```bash
git clone <repository-url> baander
cd baander
git checkout <revision>
```

None of these steps needs a local `.env`; the production image creates its own from
`.env.example`.

### 2. Build the images

One command builds everything the deployment runs from this checkout:

```bash
deploy/preset/deploy.sh build
```

It works in this order and stops at the first step that fails:

1. It compiles the web frontend into `public/` in a disposable Node container, which
   type-checks the frontend and verifies that the production entry points and every
   listed asset exist. The application image copies these assets and does not compile
   them.
2. It installs the packages of the build tool into `scripts/vendor`.
3. It builds the images `baander-app`, `baander-worker` and `baander-operator`
   from the checked-out revision, and records that revision in each, with `-dirty`
   appended when a tracked file has uncommitted changes. The deployment
   refuses images that declare different revisions. The operator image holds the
   deployment tool, the trusted worker controller and the Docker client on the
   application layer.
4. It builds `baander-database`, and pulls the gateway and Redis images by the
   digests the example presets name, unless the daemon has them.
5. It gives the four images the tag `local`, or the one that `--tag` names. A build that
   fails earlier therefore leaves the images of an installation that already uses the
   tag.

At the end it prints the `images` object for the next step. Each application build
keeps its complete log in `var/image-builds/`. Leave the checkout unchanged while the
command runs, so that all images contain the same code. `--revision` names the
revision of a source tree without Git.

The build tool needs PHP before this checkout has an operator image. It runs in the
published image `ghcr.io/baander-app/baander-operator:latest`; set
`BAANDER_BUILD_IMAGE` to use another operator image, such as the one of an existing
installation.

The build and `deploy/preset/deploy.sh pull` use the registry logins and the proxy
settings of your Docker client's `config.json`. A login that a credential helper keeps
does not reach them, because the helper is a program on the host. Fetch an image that
needs such a login with `docker pull` first, and leave out `pull`: `render` and `start`
use the images the daemon has.

### 3. Write the private configuration

Copy the example for the nearest starting point and capability into a private
directory. The capability decides whether the deployment may re-encode audio and
video; [What you need](system-requirements.md) helps you choose. This guide
uses `/srv/baander`; any absolute directory that only the operator account can read
works:

```bash
install -d -m 0700 /srv/baander
install -m 0600 deploy/preset/example-16gb-transcode.json /srv/baander/preset.json
```

Edit `/srv/baander/preset.json`:

```json
{
    "version": 2,
    "name": "baander",
    "origin": "https://media.baander.app",
    "images": {
        "application": "baander-app:local",
        "worker": "baander-worker:local",
        "operator": "baander-operator:local",
        "postgres": "baander-database:local",
        "gateway": "nginx:stable-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce",
        "redis": "redis:7-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe"
    },
    "mediaFolders": {
        "music": "/path/to/music"
    }
}
```

The `images` object is the one that `deploy/preset/deploy.sh build` printed. The
deployment resolves each reference to an immutable image ID on the selected daemon; it
never builds or pulls an image itself. The excerpt shows only the keys to change; keep
the example's `capability`, `size`, `listen`, `network` and `resources` unless you mean
to change them.

1. **Name.** `name` names the Compose project, the networks and every volume, such
   as `baander-media`. It takes 3 to 41 lowercase letters, digits or hyphens.
2. **Origin and listener.** `origin` is the address your users open. The gateway
   serves plain HTTP on `listen.address` and `listen.port`, by default
   `127.0.0.1:8080`. For an HTTPS origin, run a TLS reverse proxy in front of the
   gateway; a proxy on the same host reaches the loopback listener, and a proxy
   elsewhere must be declared in `listen.frontProxies`. See
   [Gateway and client addresses](../../../deploy/preset/README.md#gateway-and-client-addresses).
3. **Mail.** The examples set `MAILER_DSN` to `null://null`, which discards every
   message. Set an SMTP DSN before users need verification or recovery mail.
4. **Media folders.** `mediaFolders` names each folder with your media. Bånder reads it
   where it is, read-only, at `/media/<name>` inside its containers. The examples have no
   such key; add it. [Media folders](storage-and-data.md#media-folders) says which folders
   Bånder takes.
5. **Network.** The edge network takes `10.231.0.0/28` and `fd00:baa:231::/64` by
   default. If a range is in use, or the daemon cannot create IPv6 networks,
   change `network` as the
   [preset README](../../../deploy/preset/README.md#gateway-and-client-addresses)
   describes.

The configuration needs no secrets. The examples leave `APP_SECRET`,
`STREAM_URL_HMAC_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY`, `DB_PASSWORD` and
`REDIS_PASSWORD` out of `environment`, and [step 4](#4-render-and-start-the-deployment)
generates them. To supply a value of your own instead, add it to `environment` and
keep it there. It
must meet the rules in the preset README's
[Secrets](../../../deploy/preset/README.md#secrets) section, which also says what
the preset does when a supplied value is left out again. Rendering and
starting name each variable they refuse, as in
`DB_PASSWORD is shorter than 32 characters.`

The preset derives `APP_ENV=prod`, the database and Redis URLs, the media paths,
`TRUSTED_PROXIES` and the deployment profile, and refuses them in `environment`.
Add other variables, such as provider credentials, to `environment`; see
[Configuration](../configuration/README.md).

### 4. Render and start the deployment

Rendering validates the configuration and the images and writes the private
Compose document without starting anything. Start then runs the deployment; status
reports it:

```bash
deploy/preset/deploy.sh render --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh status --state /srv/baander/preset-state
```

On this first run `render` generates the five secrets the configuration leaves out.
It writes each to a file of its own, readable by your account only, in
`/srv/baander/preset-state/generated-secrets`, and reports on standard error which
variables it generated and that directory, never a value. Every later `render` and
`start` reads the same files back and replaces none of them. Once the database volume
exists, the preset never generates `APP_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY` or
`DB_PASSWORD` again: a `start` that finds one of them neither in the configuration
nor in the state directory refuses and names it. Back up the state directory
together with the database.

`start` creates each missing named volume, writes Redis's access control list,
starts PostgreSQL and Redis, creates the application's database role without
superuser rights, gives that role and the pooler one SCRAM verifier, compiles the
Symfony container once into the deployment's kernel cache volume, runs pending
schema migrations over a direct connection to PostgreSQL, creates the access token
secret when the secrets volume holds none, verifies the effective database settings,
starts the log agent with its read-only Docker proxy, web and the gateway, and
launches the worker pair.
It returns once the worker controller reports the pair ready; in the verified run
that took about three minutes. `status` then reports `"phase": "running"` and
`"workersRunning": true`. If `start` fails, the state directory keeps the phase it
reached; correct the cause and run `start` again. Keep the state directory: every
later `start`, `stop` and `status` needs it.

### 5. Create the sign-in client and the first account

The deployment creates no account, and self-registration starts closed. Create the
first-party client that password and passkey sign-in use, with your origin, then
the first account as a super administrator:

```bash
dc exec web php bin/console app:auth:setup-clients --origin=https://media.baander.app
dc exec web php bin/console app:user:create admin@baander.app Admin --role super-admin
```

Confirm the administrator role at the first prompt, then choose a password at the
hidden prompt, which asks for it once. Only a super administrator can change server
settings and other administrators from the web app, and self-registration stays
closed until a super administrator opens it
(see [Registration and address changes](../configuration/account-security.md#registration-and-address-changes)).
See [User management](../administration/user-management.md) and
[app:user:create](../commands/app-user-create.md) for password rules and scripted
creation.

### 6. Add media and scan a library

Web and the workers have each folder of [step 3](#3-write-the-private-configuration) at
`/media/<name>`, read-only. Create a music library there with its media type and the
folder's name as its slug, and scan it:

```bash
dc exec web php bin/console app:library:create "My Music" /media/music music --slug music
dc exec web php bin/console app:library:scan music
```

To play from a copy in Docker's media volume instead, see
[Keep a copy in Docker instead](storage-and-data.md#keep-a-copy-in-docker-instead).

The console scan discovers files in that process, records its work in the job
monitor and queues directories for ingestion. The workers must finish ingestion
before the media appears in the catalog; a completed scan alone does not establish
that background processing works. See [Library management](../media/library-management.md)
for library access and scanning.

## Check the installation

Check the web and background paths separately before giving users access:

1. Open the origin and sign in as the administrator. This checks the browser,
   proxy and authentication path for that account.
2. Run `docker compose -p baander exec -T web php bin/console app:health:check`
   for a turnkey installation, or `dc exec -T web php bin/console app:health:check`
   for a source installation, and inspect web readiness using
   [Monitoring](../operations/README.md). The web readiness check tests PostgreSQL
   and Redis; it does not establish worker readiness or that external integrations
   work.
3. For a turnkey installation, `docker compose ps` in the launcher directory shows
   the controller healthy; `docker compose -p baander ps` lists the deployment
   containers. For a source installation, run
   `deploy/preset/deploy.sh status --state /srv/baander/preset-state`. In
   either installation, observe background work as described in
   [Background work](../workers/background-work.md#observe-background-work). Treat
   the result as an observation at that time.
4. After the first scan, confirm that ingestion completes and the expected media
   appears in the catalog. Play a known file; test transcoding separately if the
   capability allows it. A finished scan confirms only its discovery phase.

These checks establish the paths you exercised. They do not qualify the deployment
for all media, failure recovery or external services. Keep the configuration file
and the state directory private, and include them in your backups;
[Storage and data](storage-and-data.md#what-must-be-preserved) identifies the state
that needs preservation. The state directory holds the generated secrets, and a
restored database opens its stored webhook and TOTP secrets only under the
`APP_SECRET` and `AUTH_TOTP_ENCRYPTION_KEY` kept there.

## Verified

On 2026-11-25 this procedure ran once on commit `e4fb6fc56`, from a clean
`git archive` export instead of a clone. The host had a rootful Docker 29.9.2
daemon with cgroup v2 and SELinux enforcing, and host PHP 8.5.12 with a 128 MB
memory limit. The run used `example-16gb-transcode.json` with the name
`baander-install-drill`, the origin `http://install-drill.baander.app:18480`, the
listener `127.0.0.1:18480`, the default edge subnets and fresh `openssl rand`
secrets. Its media was four generated 8-second tracks, three FLAC and one MP3. It
established the following:

1. **Images.** The frontend build passed `verify-build.mjs`. The application,
   worker and operator images built within that memory limit and declared the
   commit as `org.opencontainers.image.revision`.
2. **Start.** `render` took 21 seconds and `start` 3 minutes 14 seconds. `status`
   reported `"phase": "running"` and `"workersRunning": true`, with web,
   PostgreSQL, the pooler and Redis healthy and the gateway, log agent and Docker
   proxy running. The worker pair's control and execution containers ran on
   `baander-install-drill-private`.
3. **Database role.** Over the local socket as `postgres`,
   `SELECT rolsuper FROM pg_roles WHERE rolname = 'baander'` returned `f`;
   `rolcreaterole`, `rolcreatedb`, `rolreplication` and `rolbypassrls` were also
   false. `baander` owned the database, and `postgres` had no password. Through
   the pooler, web's `current_user` was `baander`.
4. **Redis.** An unauthenticated `PING` answered `NOAUTH Authentication required.`
   `AUTH default`, with the Redis password or a random one, answered
   `WRONGPASS invalid username-password pair or user is disabled.` As `baander`,
   `PING` answered `PONG`, and `KEYS`, `FLUSHALL`, `CONFIG GET` and `ACL LIST`
   answered `NOPERM`. Redis ran as the `redis` user.
5. **Docker proxy.** From the log-agent container, through
   `/run/baander-docker-proxy/docker.sock`, `GET /info` and `GET /containers/json`
   answered 200. `POST /containers/create`, a container `stop` and `exec`,
   `POST /images/create` and a container `export` answered 403. The log agent
   mounted only the proxy's socket volume, read-only, and the proxy had no network.
6. **Account and sign-in.** `app:auth:setup-clients` created the client
   `baander_dev_spa_00001`, and `app:user:create` at a terminal created a
   `ROLE_SUPER_ADMIN` user. Through the gateway, the web app's password sign-in
   answered as expected: the DPoP nonce challenge returned 400 with a `DPoP-Nonce`
   header, `POST /api/auth/login` returned 200 with a token pair, and
   `GET /api/auth/me` returned 200 with `ROLE_SUPER_ADMIN`. `GET /` served the web
   app, and `app:health:check` reported PostgreSQL, Redis, Messenger, the worker
   profile, Swoole and memory as OK.
7. **Media.** `app:library:scan my-music` reported
   `4 files discovered, 4 processed, 0 skipped; 1 directories queued for ingestion`.
   The job monitor recorded `ScanLibraryCommand`, `FilesDiscovered` and
   `ExtractAlbumCoverCommand` as `finished`, and `GET /api/songs/` as the
   administrator listed the four tracks.
8. **Refusal.** A configuration with a 15-byte database password and a committed
   test password for Redis failed `render` with
   `Generate private values before deploying: DB_PASSWORD is shorter than 16 bytes. REDIS_PASSWORD is a value the repository commits.`
9. **Stop.** `stop` retired the worker pair and removed the containers and both
   networks; it kept all 16 named volumes.

The run built the images and ran the preset with PHP on the host. It did not check
sign-in in a browser, playback, transcoding, mail, an HTTPS front proxy, an IPv4-only
edge network, a restart or an upgrade.

The run predates one later change to the database image. Since 2026-11-25, the
credentials helper's superuser session and the preset's verification SQL pin
`search_path` to `pg_catalog, pg_temp`, so an object the application role plants in
its own database cannot run as the superuser. The helper ships inside the database
image, so a preset receives that change only from a rebuilt image; step 2 builds one.

The run also predates the generated secrets of steps 3 and 4; it supplied its own.
On 2026-12-02 the generation ran once on a disposable deployment, with the preset
tooling of the change that introduced it. The host had a rootful Docker 29.9.2
daemon with cgroup v2 and SELinux enforcing, and host PHP 8.5.12. The configuration
took the sizes of `example-4gb-remux.json`, the name `baander-pq-wgen`, the origin
`http://pq-wgen.baander.app:18571`, the listener `127.0.0.1:18571` and the edge
subnets `10.231.57.0/28` and `fd00:baa:257::/64`. Its `environment` held
`DB_USERNAME`, `DB_DATABASE` and `MAILER_DSN` and no secret. The application, worker
and operator images were built from commit `d97f1e6bb`, which is older than the
generation. The run established the following:

1. **First start.** `start`, run without a `render` before it, named the five
   generated variables and their directory on standard error and completed in 3
   minutes 17 seconds. `status` reported `"phase": "running"` and
   `"workersRunning": true`, and `app:health:check` reported PostgreSQL, Redis,
   Messenger and the worker profile as `OK`. The five files had mode 0600 in a
   directory of mode 0700. `AUTH_TOTP_ENCRYPTION_KEY` held 44 characters and the
   other four 64 each, and each matched, by SHA-256, the value in the configuration
   the state directory saved.
2. **Second start.** A second `start` with the same configuration completed in 3
   minutes 19 seconds and reported nothing generated. Each of the five files kept
   its SHA-256, its inode and its modification time. `status` and
   `app:health:check` reported as after the first start.
3. **Refusal.** While the deployment ran, a `start` with the same configuration and
   an empty state directory failed with
   `The configuration leaves out APP_SECRET, AUTH_TOTP_ENCRYPTION_KEY and DB_PASSWORD, and the database volume baander-pq-wgen-postgres already exists. The preset generates them only for a new installation: set each in the configuration to the value this installation ran with, or restore the state directory that kept it.`
   It wrote no secret file. The seven service containers kept running, and `status`
   on the original state directory still reported `"phase": "running"` and
   `"workersRunning": true`.

The run started no deployment from a shipped example file, ran no `render` as a
separate first command, and did not check the sign-in client, an account, media, a
replaced secret or a restore from a backup. The images' own boot check was the one
of their commit.

### Source installation without PHP on the host, 2026-12-25

Steps 1 to 6 ran on the same kind of host, from a fresh clone of the change that
introduced `deploy/preset/deploy.sh`. The commands ran with a `PATH` that held Docker,
Git and the usual shell tools, but neither PHP nor Composer. The deployment took its
settings from `example-16gb-transcode.json`, with the name `bndsrcfin` and the origin
and listener `http://localhost:18482`. The run established the following:

1. **Images.** `build` completed in 94 seconds, with most base layers and package
   downloads already in Docker's build cache, and left no file in the checkout that
   belonged to another user. The three application images declared the clone's commit.
2. **Start.** `render` took 4 seconds and `start` 56 seconds. `status` reported
   `"phase": "running"` and `"workersRunning": true`. Every file in the state directory
   belonged to the calling user.
3. **Account, media and sign-in.** The commands of steps 5 and 6 created the client, a
   super administrator and a library, and the scan of one FLAC file produced one song,
   one album and one artist in the catalog. `app:health:check` reported every component as
   `OK`. In Chromium, password sign-in opened the library page with the scanned album,
   and a reload kept the session.
4. **Interruption and upgrade.** On an earlier deployment of the same script, an
   interrupt 25 seconds into `start` ended it with exit code 130 and left no helper
   container, and the next `start` completed. A second `build` under another tag,
   followed by `start`, replaced the images and the worker pair and kept the library.
   `build` also ran in the operator image of that installation instead of the published
   one.
5. **Worker controller.** The function in
   [Operating the workers](../workers/worker-deployment.md#operating-the-workers)
   recovered the preset's worker pair, then created, started, checked and recovered a
   pair of its own.
6. **Stop.** `stop` took 9 seconds, removed the containers and networks and kept the 17
   named volumes. `pull` fetched the published images for a configuration that names
   them.
7. **Refusal and client settings.** A later clone was built and started with a umask of
   0002. `start` with a worker image of another revision refused within a second, and
   the same service containers kept running. `status` found the deployment from a shell
   whose `DOCKER_HOST` named another socket. In the operator image, a proxy from the
   caller's `config.json` reached a build step, and a stored login reached its registry.

Not verified: a host that never had PHP installed, a rootless client with a remote
daemon, which the script refuses, a build without any cached layer, `build` on ARM64,
playback, and a hardware encoder.

### Turnkey Docker Compose, 2026-12-20

The turnkey procedure ran end to end on a disposable installation named
`baander-e2e`, exposing `http://localhost:18080`, on the host's rootful Docker
29.9.2 daemon with cgroup v2 and SELinux enforcing; the controller service
declares `label=disable` so its Docker CLI reaches the socket. The application,
worker and operator images were built from this tree with the same source
revision and application build identity. The worker image was built with the
FFmpeg image from `docker/ffmpeg/Dockerfile` because the catalog's FFmpeg digest
does not include `libvvenc` yet. `BAANDER_PULL_IMAGES=false` and
`BAANDER_VERSION=local` selected those images, and PostgreSQL used the locally
built image (`BAANDER_POSTGRES_VERSION=local`); the gateway and Redis images were
the catalog's pinned images.

1. **Start.** From clean volumes, `docker compose up -d --wait` created the
   controller, pulled no images, generated the five secrets, started PostgreSQL,
   Redis, the pooler, log collector, Docker proxy, web and gateway, created the
   worker pair and reported the controller healthy in 62 seconds.
2. **Health and services.** `docker compose ps` showed the controller healthy;
   `docker compose -p baander-e2e ps` listed the web stack;
   `app:health:check` reported PostgreSQL, Redis, Messenger, the worker profile,
   Swoole and memory as `OK`. The worker pair's control and execution containers
   ran beside the deployment.
3. **Account and sign-in.** `app:auth:setup-clients`,
   `app:user:create ... --role=super-admin --force` and DPoP sign-in through
   `POST /api/auth/login` worked; `GET /api/auth/me` returned the account with
   `ROLE_SUPER_ADMIN`, and `GET /` served the web app with 200.
4. **Media and ingestion.** Two music files (FLAC and MP3) and two movies were
   copied to the `baander-e2e-media` volume with a disposable application
   container. `app:library:create` and `app:library:scan` reported two discovered
   and two processed files for each library; the job monitor showed
   `ScanLibraryCommand`, `FilesDiscovered` and `ExtractAlbumCoverCommand` finished
   on the worker pair, and `app:library:stats my-music` showed 2 songs, 1 album
   and 1 artist.
5. **Playback.** After granting the administrator library access through
   `app:library:member:grant` and enabling `transcode.enabled`, a DPoP-authenticated
   `GET /api/stream/track` returned the original FLAC byte for byte (394,977 bytes,
   `audio/flac`), and `format=mp3` returned a 321,732-byte MP3. `ffprobe` decoded
   both and reported 8-second FLAC and 8.04-second MP3.
6. **Hardware paths in the worker image.** A disposable worker container on
   `/dev/dri/renderD128` (group 485, Radeon RX 9070 XT) listed `libvvenc`,
   `hevc_vaapi`, `h264_vaapi`, the QSV and NVENC encoders; a `h264_vaapi` test
   encode succeeded and FFmpeg logged its descriptor warning. QSV and NVENC
   encodes reported encoder errors and wrote no output without their hardware and
   drivers.
7. **Stop and restart.** `docker compose down` stopped the controller in 9 seconds,
   left no deployment container and kept all 18 volumes. `docker compose up -d --wait`
   started the same deployment again in 62 seconds; sign-in, the catalog and
   transcode output remained.

Not verified: pulls from GHCR and Forgejo (the local images were used), the
publication visibility of the worker, operator and PostgreSQL packages, ARM64
images, device passthrough configured through the turnkey environment, browser
sign-in, upgrade, backup and restore.

### One-command installer, 2026-12-20

The installer ran from the checkout on the same host's rootful Docker 29.9.2
daemon with cgroup v2 and SELinux enforcing, against locally built images
(`BAANDER_VERSION=local`, `BAANDER_POSTGRES_VERSION=local`,
`BAANDER_PULL_IMAGES=false`) and a disposable deployment named `onecmd-test`
on port 18585 with two generated audio files. It wrote `docker-compose.yml` and
a 0600 `.env` to the install directory, brought the controller to healthy and
all deployment services to running or healthy, created the two OAuth clients
and a super administrator, copied the files into the media volume, created the
library `test-music` and scanned 2 files with 2 processed. `app:health:check`
reported every component `OK`, and `app:library:stats test-music` reported 2
songs and 1 album. A second run of the same command left the existing
administrator and library unchanged. The launcher stopped and its state volume,
deployment volumes and networks were removed after the run. The generated
password appeared once on standard output, and the installer did not log it.

Not verified: fetching `install.sh` or `docker-compose.yml` over the network from
`baander.app` or GitHub (the from-checkout and piped-download paths were covered
by unit tests with a stub Docker CLI and curl), pulls from GHCR, browser sign-in,
ARM64 images, hardware passthrough and upgrades.

### Media folders in place, 2026-12-27

The installer ran on a Linux host with a rootful Docker 29.9.2 daemon and SELinux
enforcing, against locally built images and a disposable deployment.

1. **Folders.** Folders given with `--media`, in the first run and in a later one, played
   from where they were, and the later run kept the folders and settings of the first.
   `--copy-media` copied as before. No container could write into a folder.
2. **Refusals.** The installer refused system folders, a whole home and folders that the
   containers could not read before it changed anything, and printed the command that
   opens a folder.
3. **A missing folder.** A start without one of the folders left it out and served the
   others. The library kept its titles, and a scan of it failed with the reason. Bånder
   took the folder back in by itself; that start interrupted playback for about a minute
   and a half. A drive that was unmounted and mounted again behaved the same.
4. **Playback.** Signed in with a browser, one film played as it was and one was converted.
   Songs arrived byte for byte as the files are, and converted.
5. **Upgrade.** An installation of the version before, with a copied library, took the new
   version and two folders in place in one run. It kept its settings and its copy.
6. **Published images, 2026-12-28.** `curl … | bash` with `--media` pulled the images of
   `latest` without a registry account and set up a server with an administrator and a
   scanned library in 83 seconds, the application image already being there. Before this
   run the script stopped after the sign-in clients when it came through a pipe, without
   an error; a second run now completes such an installation.

Not verified: the source-checkout preset with `mediaFolders`, SMB and NFS shares, drives
formatted with exFAT or NTFS, LXC guests, and any host other than Linux with a rootful
Docker daemon.

## What's Next

- [Configuration](../configuration/README.md) — environment variables and integrations
- [Background work](../workers/background-work.md) — queues, scheduling and worker operation
- [External APIs](../media/external-apis.md) — metadata provider credentials
- [Monitoring](../operations/README.md) — health and background jobs
- [Commands](../commands/README.md) — console commands and worker deployment
