# Development Environment

Use `baander.test` for the persistent instance and a worktree preview for changes.
The persistent instance follows remote `master` in its own checkout. A preview runs
this worktree's PHP and Vite source with a separate database, Redis, keys and
writable storage. Changing an agent branch does not change the persistent checkout.

For the fastest default setup without configuration options, start with
[Quick Start](quick-start.md).

## Prerequisites and host setup

The controller requires Linux, PHP 8.5+ with Swoole, Composer, Bash, GNU coreutils,
`setsid`, Git, OpenSSL, Docker with Compose and Buildx, NetworkManager managing DNS
through dnsmasq, mkcert, and a working systemd user manager. Docker must provide
cgroup v2 and publish loopback port 443 for the invoking user. Each worker pair
requires at least two daemon CPUs and 8448 MiB of daemon RAM; allow additional
resources for web, dependencies and concurrent instances. Use Yarn for `ui/`
workspaces; never run npm there (`tests/e2e` and `packages/baander-audio-core` use npm).

The selected image stack uses PHP 8.5.14, Swoole 6.2.8 and Composer 2.11.1.
The PHP ZTS application base, the Node tooling stage, the PostgreSQL 18
database image and the runner image build on Debian 13 (trixie).
Dependency maintenance needs PHP 8.5 or newer with the Swoole extension loaded
(`Baander\Process\Runtime\Requirements::check()`) and exactly Composer 2.11.1 on
`PATH`. See
[PHP dependency maintenance](php-dependencies.md) for the classified projects, local
and online checks, retained fixes and recorded upgrade blockers.

Host setup uses the Composer project under `scripts/`, which installs the local
workflow packages from `packages/baander-*/`; application
dependencies and the application kernel are not prerequisites. It checks the PHP
runtime before writing state. Bash entrypoints forward to PHP; the application
console keeps its application commands. The root command `composer tooling:autoload`
installs both the `scripts/` and `relay/` Composer projects for development and test
work. For host setup, use the `scripts/` installation shown below.

Generate the host instructions before starting an instance:

```bash
composer --working-dir=scripts install
make dev-host-setup
```

Read the generated `host-setup/README.md` and configuration files under
`${XDG_STATE_HOME:-$HOME/.local/state}/baander/development`. They describe installing
the NetworkManager dnsmasq configuration with administrator permission and
reloading NetworkManager. Verify that `baander.test` and a subdomain both resolve
to `127.0.0.1`. This DNS change can briefly interrupt network access.

Install the local certificate trust explicitly, after inspecting those instructions:

```bash
make dev-host-setup OPTIONS=--install-trust
```

This invokes `mkcert -install`, which can request administrator permission, and
creates the gateway leaf certificate for `baander.test` and `*.baander.test`.
The private CA stays in host state. `make dev-host-setup OPTIONS=--inspect` checks
DNS ownership, mkcert availability and whether loopback port 443 is free before
first gateway startup. Host setup writes inspectable files; it does not install DNS
configuration for you.

The Docker daemon must see every source and state bind path. On SELinux hosts,
prepare the selected worktree and media directories explicitly:

```bash
make dev-host-setup OPTIONS="--share-path /absolute/path/to/worktree --share-path /absolute/path/to/media"
```

This applies shared container labels to those directories and the managed runtime
mounts. It preserves the private CA's separate label and rejects paths that would
expose it. Root-owned generated files can require an administrator to apply the
same `chcon -R --no-dereference -t container_file_t -l s0` command to the selected
worktree. Do not relabel the home directory as a whole. Ordinary startup does not
relabel user directories or disable SELinux. A remote daemon cannot read a
client-only checkout path.

## Everyday commands

Run these commands from the repository root:

| Command | Result |
|---------|--------|
| `make dev-up` | Start or resume `https://baander.test` and enable automatic remote-master updates |
| `make dev-down` | Disable automatic updates and stop the persistent instance, retaining data |
| `make dev-reset OPTIONS=--delete-data` | Stop the persistent instance and delete its data; the next `make dev-up` starts it empty |
| `make dev-status` | Inspect persistent revisions, readiness, updater state and failures |
| `make preview-up` | Start this worktree's preview and refresh its worker snapshot |
| `make preview-down` | Stop this worktree's preview, retaining data |
| `make preview-remove` | Stop this worktree's preview and delete its volumes and saved state; refuses the persistent instance |

On first startup, the controller creates private configuration, initializes an empty
database, creates the access token key and the OAuth clients, and seeds development
accounts. Subsequent starts reuse that identity and data. In the default `hmac` mode,
every start also gives the instance's secrets volume an access token secret when it has
none, so an instance created when access tokens were RSA-signed switches to HMAC at its
next start; its users' access tokens end then, and their sessions continue by
refreshing. Only two commands delete data, `make preview-remove` for a preview and
`make dev-reset` for the persistent instance. Both remove the Docker volumes named
after the instance's Compose project and leave host media directories and other
instances' volumes alone.
Development credentials are `admin@baander.test` / `admin` and
`user@baander.test` / `user`; keep these instances local.

The persistent updater is a systemd user timer named
`baander-development-<state-root-hash>.timer`. The state-root hash keeps separate
controller state directories from sharing a timer. Inspect installed timers with
`systemctl --user list-timers 'baander-development-*'`.
It checks remote `master` every 60 seconds while enabled. Its controller and clone
live outside worktrees. `make dev-up` installs a complete copy of its checkout's
controller, atomically selects it and records its absolute PHP executable, preserving
updater intent. Invocations lease the selected copy until they finish, so an update
retains code still in use. The service retains the absolute executable search paths
from `dev-up`, including Docker credential helpers; remote access must work without
an interactive prompt. The user manager must remain available for checks to run;
the workflow does not enable login lingering. A stopped instance stays stopped
until `make dev-up` enables it again. If the daemon stops a ready instance, the
enabled timer can restore its retained release and admit a fresh worker boot.

Automatic updates build with the settings that the last `make dev-up` captured from
`dev.local.json`, its environment and its options. What was not chosen there, such as a
pinned image, comes from the release that is being built, as does the code that builds and
starts it: see [Which controller starts a release](#which-controller-starts-a-release).

Updates prepare immutable images before stopping writers. Migration checks run
before advancing the instance, and readiness includes the worker pair. When the
update retires the old worker boot, it repeats an operator `status` or `recover`
whose reply was unconfirmed, up to three attempts in all and 10 seconds apart. The
operator log named in the failure gives the class and source line where the last
attempt stopped.

When an activation of the persistent instance fails after the old release has stopped but
before a migration has begun, the old release starts again, with its own controller code,
media mounts and libraries. `make dev-status` then shows the new revision as
`failed_revision` and the reason as `failure_cause`. The timer does not try that revision
again; it waits for the next one, or for `make dev-update OPTIONS=--retry`. Until then it
starts the old release again whenever that does not run, for example after a restart of the
host. A preview is not put back, because its web server runs the current worktree with
either release.

"Before a migration" does not mean that nothing was written. The new web server starts
before the worker pair, and once the pair is ready it serves the instance's address for up
to 90 seconds while its readiness is checked. What it writes in that time stays in the
database, and the old release reads it. At all other times between the two releases, the
address serves a maintenance page.

If the old release does not start either, or if a shutdown interrupts the activation,
the instance stays at the phase `blocked`. As long as no migration has begun, the timer
recovers it: at its next tick, and after each failure once more, 5, 15 and 45 minutes
later. That makes four tries for one release. The service's journal has a line for each.
`make dev-status` shows under `automatic_recovery` how many there were and when the next
one may start, and after a recovery that succeeded, when and what it had recovered from:

```bash
journalctl --user --unit 'baander-development-*'
```

After the fourth failure, the instance stays `blocked` until you run `make dev-recover`. A
revision that comes to `master` in the meantime is tried in its place at the next tick,
because it can be the one that mends it. It gets four tries of its own.
An attempt that has begun a migration waits for you from the start, and so does an
unfinished first setup or adoption. Repeated timer ticks do not authorize a
reset or a database rollback.

The commands of an update share one hour for builds and checks. The checkpoint, the
rehearsal of the migrations on a copy and the migrations themselves are exempt, because
their time depends on the size of the library. After the first minute each of them writes
a line every minute that says how long it has run; see
[Database Migrations](../../part-1-operator-guide/maintenance/upgrading.md#database-migrations)
for what the lines about migrations tell. `make dev-down`, `make dev-update` and
`make dev-recover` say what they wait for meanwhile, and begin when it has ended. Ctrl-C
ends the wait.

### When a part of the running release ends

A part of a release can end although nobody changed it. The worker pair ends when it loses
its lease, for example on a host that stands still for half a minute, and a container can
run out of memory. The timer finds it at its next tick and starts only what is missing. The
other services keep running, so the site stays up while the pair, the log agent or the
Docker proxy starts again. A new pair needs the old boot retired first. In the meantime the
web server queues what the workers would do.

If the web server, the frontend, PostgreSQL, Redis or the pooler is missing, the site is down
anyway. The timer starts these as well, and if that does not bring the site back, it starts
the whole release as after a stop. It also does that for a release from before this repair
and when somebody changed the generated Compose file. A revision that came to `master` in
the meantime waits until the site is back.

The same happens after a build that a shutdown of the host has stopped: the saved release
starts first, and the new revision is built afterwards. The saved release needs nothing from
the remote, so it also starts while `master` cannot be reached.

A pair that ends again soon after a repair is not started every minute. Within an hour of the
last repair, the next ones wait 2, 10 and then 30 minutes, as long as the site is up. A new
revision on `master` is built and started during such a wait.

The journal says what was missing, how each container ended, and what was started.
`make dev-status` keeps the last case as `last_repair`, with the time of the next start as
`next_at` while one waits:

```bash
journalctl --user --unit 'baander-development-*' --grep 'runs without|Started again|Missing again'
```

### When Docker lost images of the release

`docker system prune --all` removes every image that no container runs from, also those that
the running release needs for its next start. The timer looks at each tick. It writes to the
journal which images are missing, shows them in `make dev-status` as `missing_images`, and has
the release's own code build them again from the saved source. The site stays up meanwhile.
After a failed try, the next ones follow after 5, 15 and then every 45 minutes. The image of
the frontend tools does not count, because only a preview runs it.

A new revision waits as long as an image is missing, because the release that serves could not
start again in its place. `make dev-status` says so under `failure`, and
`make dev-update OPTIONS=--retry` starts the new revision all the same. Directly before the
running release is stopped, the images of both releases are looked at again. If one is missing
then, nothing is stopped, and the next tick takes the revision again. When the old release has
to start again after a failed one and misses images, its source builds them first.

One image cannot be replaced: the operator image of the running worker pair, because no other
one can retire that pair. `missing_images` names it, and new revisions wait. To go on, remove
the two containers of the pair, and let the operator of the new release settle the rest:

```bash
docker rm --force <control container> <execution container>
make dev-up OPTIONS=--workers-removed
```

### Which controller starts a release

Only the code of a release knows how its images are started. When a new pooler image
asks for an environment variable, for example, an older controller does not pass it, and
the pooler ends at once. The persistent instance's controller therefore decides, and
leaves the rest to the release. It finds the new revision on `master`, writes its source
below the instance's state and runs `scripts/dev-environment.php` from that source. That
code builds the images, writes the Compose file, migrates the database and starts the
release, while the controller that called it waits and keeps the instance's operation
lock. The lock lasts until the release's code has ended, also when the waiting controller
is killed, as it is when its terminal is closed. A stop with Ctrl-C or `systemctl --user stop` is passed on, and the release's
code ends its step in its own time. A revision whose build was stopped does not count as
failed: while automatic updates are enabled, the timer builds it again. The same holds for
code that was killed during the build, as when the host runs out of memory.

This has a consequence that you have to want. Whoever can push to `master` of the configured
repository can run code on this machine as your user, with your SSH agent, within about a
minute. The owner of the persistent development instance has agreed to this for that instance
only, and for no other repository, remote or branch. A preview runs the code of its own
worktree. `make dev-down` keeps the timer off, and an instance that was never set up has none.

It does not matter for this which controller decides. `make dev-up`, `make dev-update`
and `make dev-recover` run the code of your checkout, and that can be older or newer than
the release: each release is started by its own code. The same holds for the release that
served before. When a new one fails and the old one has to start again, its own source
does that too. The source stays as long as the release is saved.

After a release has become ready, its controller also replaces the copy that the timer
runs, so the next revision is found by the code that serves. `make dev-status` shows as
`updater_revision` which release the copy came from; it is unknown for one that a checkout
installed and no release has replaced yet.

A revision whose controller does not work cannot end the updates. The code of a release first
records that it accepted the handover. Until it has, nothing has changed, and the running
release stays. Either the revision is at fault then or the copy that hands it over, so the
timer tries again at each tick. The launcher, which the service starts and which picks the
copy, counts the faults. After three it goes back to the copy before, which is kept for this,
and writes a line to the journal. If that copy gets no further in three tries, the revision is
at fault: `make dev-status` shows it as `failed_revision`, and the timer waits for the next one.

Runs that end on an error which the code did not foresee count as well, and so do those that
cannot write the source of a new release. A handover that is accepted takes the count back to
none, and nothing else does, also not a tick without news. A run that was stopped or killed does
not count, and neither does a refusal or a failed release. Automatic updates never replace the
launcher itself, because nothing would take over from it; only `make dev-up` does.

A release's code that hangs keeps the lock, and nothing ends it, because it could be migrating
the database. `make dev-status` shows under `operation` which process holds the lock, since when,
and for which step and revision, and the journal shows how far it has come. If it does nothing
any more, ask it to end with `kill <process>`. Before you use `kill -9`, look at the phase. At
`database_mutating`, wait until the migration's container has ended, which Docker keeps running
without its caller. `make dev-down` and `make dev-recover` refuse until then. Afterwards the timer
or `make dev-recover` goes on from the saved phase.

The two controllers have to agree on a few things: the command, the names of the saved
fields and phases, and the lock. A copy also has to agree with the launcher, which can be
older than any of them. `packages/baander-dev-environment/resources/controller-contract.json`
lists them under a version number. When a release has another number, the
controller refuses it with the reason, and the instance stays on its release. Then run
`make dev-up` from a checkout of the new revision. Raise the number in the commit that
renames or removes a listed name or gives it another meaning, or that changes the command so
that older code cannot use it. A new name that the other side can do without needs no new
number. `ControllerContractTest` fails when the code reads a field that the list does not have.

### Gateway network

After a Docker restart, an instance's nginx can start before the gateway. Both join
one gateway network, `baander-development-gateway-<state-root-hash>`, where the
gateway is pinned to the subnet's second address. Docker assigns every other container
an address from the upper half of the subnet only, the network's IP range, so an nginx
that starts first cannot take the gateway's address. Docker chooses the subnet when the
tooling first creates the network; the tooling then recreates the network once with
that subnet, the first address as its bridge address and the upper half as its range.

The next command that writes an instance's configuration (`make dev-up`,
`make preview-up` or an automatic update) recreates a gateway network that lacks the
range, such as one that older tooling created. It stops the gateway, disconnects each
instance's nginx, running or stopped, and recreates the network with the same subnet.
It then restarts the gateway if it was running and reconnects each nginx with its
network aliases. It removes no volume and touches no database or media. While it runs,
no instance is reachable through the gateway, and an instance start at the same moment
can fail because the network is briefly absent; run that start again. When another
container is on the network, the tooling names it and changes nothing; disconnect that
container and run the command again.

When a step fails, when you press Ctrl-C, or when the command's time budget runs out,
the tooling stops recreating the network and runs its restoring steps. If it had
already removed the network, it creates the network again with the same subnet and
the range. It restarts the gateway if it was running and reconnects each nginx that
left the network, including one whose disconnect was cut short; an nginx that is
still attached stays as it is. These restoring steps run within the cleanup budget
(see the [tooling package reference](workflow-tooling.md#configuration-and-image-roles)),
and a second Ctrl-C does not stop them. The error then names what stayed broken: a
network that could not be created again, a gateway that did not restart, and each
nginx that the tooling could not reconnect.

## Previews and browser verification

A preview has a stable worktree-specific hostname below `baander.test`. PHP and
Vite read the live worktree. PHP's development watcher reloads included files on
close-write events; atomic saves and configuration changes can require
`make restart-app` or `make preview-up`. Workers and the log collector run immutable
code captured by the most recent `make preview-up` or `make restart-app`; run `make preview-up` again
after worker or collector changes. Preview PostgreSQL,
Redis, secrets, caches and generated media are separate from the persistent instance.
Startup creates empty mount directories in the checkout; dependencies and runtime
contents live in the preview volumes.

```bash
make preview-up
make preview-status
make preview-url
```

A new linked worktree (`git worktree add`) lacks three host-side prerequisites,
because none is tracked. Run `composer --working-dir=scripts install`
in it first; without that, every lifecycle command stops with "Install workflow
tooling first". Copy `.env.example` to `.env` as well. The preview's application
container mounts the worktree and boots Symfony's environment loader from it;
while the worktree has no `.env`, `make preview-up` stops before it changes
anything and names the missing file. On an SELinux host, also pass the new
directory to `--share-path` as shown under host setup; otherwise preflight reports
"Preview checkout is unavailable to the selected Docker daemon". The new preview inherits the
persistent instance's media mount declarations, as described under media mounts,
but starts with an empty catalog. Scan a library from the administration page, or
with `make exec cmd="php bin/console app:library:scan <slug>"`.

The application image copies FFmpeg from the project's static FFmpeg image, which
the `ffmpeg` image role pins by digest to the public package on GHCR. A host that
cannot pull it sets `BAANDER_FFMPEG_IMAGE` to a locally built copy, such as the
output of
`docker buildx build -f docker/ffmpeg/Dockerfile -t ffmpeg-baander-static:local --load .`.
Rebuild that copy when the codec names in `docker/ffmpeg/expected-capabilities.txt`
change: the application image build checks the FFmpeg binary against that list from
the checkout, so a copy built before the change fails the check.

Use the URL returned by `make preview-url` for browser work. For Playwright:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless
```

The browser runner requires an explicit isolated preview URL. It does not provision
an app or fall back to the persistent instance. See [Testing](../testing/README.md) for the
separate disposable backend coordinator and frontend suites.

### Reach a preview from an Android emulator

An emulator cannot resolve the preview's hostname and does not trust its certificate.
Give the preview a port on the host's loopback address, and have `adb` lead the same
port of the emulator to it. This needs no root, no DNS entry and no certificate:

```bash
make preview-up OPTIONS="--loopback-port 18080"
adb reverse tcp:18080 tcp:18080
```

The app's server address is then `http://127.0.0.1:18080`. Enter it exactly like this:
the preview lists this one address in `AUTH_EXTRA_ORIGINS`, and it refuses a sign-in made
to `http://localhost:18080`. Links to media come back with the address the app used.

The port is off by default. It leads to the web server on 9501 without the gateway and
nginx in between, and Docker publishes it on `127.0.0.1` alone, so no other machine
reaches it. Choose a port from 1024 to 65535 that nothing else on the host uses; two
previews need two ports, and a start fails when Docker cannot take the port.
`make restart` keeps the port. A `make preview-up` without the option closes it. The
persistent instance does not take the option. Use the URL from `make preview-url` in a
browser, because the preview's page loads its scripts from that address.

## Local tooling settings

The optional `tooling` object in `dev.local.json` selects role image references,
Docker transport and finite workflow budgets alongside `libraries`. See the
[tooling package reference](workflow-tooling.md#configuration-and-image-roles)
for supported keys, environment names and browser compatibility metadata.
Invocation settings take precedence over captured environment settings, local
settings and tracked defaults. For example:

```bash
make preview-up OPTIONS="--docker-context desktop-linux"
```

Use `--docker-host` for another local Unix socket (a `unix:///` endpoint) or
`--docker-executable` for a different CLI.
A host and context cannot be supplied together. Startup validates new settings
before changing instance state. Recovery uses the saved release's target, layout,
images and generated inputs, even if today's local settings are invalid. Existing
PostgreSQL and Redis data keep their recorded image identities; an image override
does not upgrade those data stores. Preserve saved state when conversion or
ownership checks refuse recovery. No other command resets data on its own.

An instance can lose its release images while it is stopped, most often to
`docker system prune -a`. Startup then applies three rules. A recorded PostgreSQL or
Redis identity is kept only while the daemon still holds that image; when the daemon
answers "No such image", the role's image is built or pulled as for a new instance and
the retained data is started on it. The preflight uses the Compose file of the release that
is running, as that release's own code wrote it. When none is running, or when its images
are gone, the preflight runs from the newly prepared release. A worker boot whose operator image is gone
is recorded as retired when none of its containers exists. Startup refuses before
anything starts while containers of that boot survive. While the database still
registers the boot, startup refuses after the preflight has started PostgreSQL, Redis
and the gateway, but before the instance is quiesced or its database migrated. Start it
with `--workers-removed` when the containers were removed outside Bånder. A database
whose applied migrations were later rewritten needs a repair or a data reset, which the
instance's owner approves.

The same flag settles a worker boot whose containers were pruned while its operator
image stayed. Its retirement cannot be confirmed, and the failure names the flag:

```bash
make preview-up OPTIONS=--workers-removed
make preview-down OPTIONS=--workers-removed
make dev-up OPTIONS=--workers-removed
make dev-down OPTIONS=--workers-removed
make dev-recover OPTIONS=--workers-removed
```

Use the last one when `make dev-status` shows the phase `blocked`; for a blocked preview,
run `php scripts/dev-environment.php recover --workers-removed`. The operator of the
release being started or stopped then retires the boot, after the checks in
[Workers removed outside Bånder](../../part-1-operator-guide/workers/background-work.md#workers-removed-outside-bånder).
`make preview-remove` and `make dev-reset` need no flag: they delete the database that
holds the registration, so they ask the operator only while a container of the boot
exists. If the operator image was pruned too, `make preview-down` and `make dev-down`
stop the instance without retiring the registration, and the next start needs the flag.

A command that was killed can leave a helper container behind. The next `make preview-up`,
`make dev-up` or recovery removes it. A migration is the exception: recovery refuses while
one still runs and names its container, so wait until it has ended and recover again.

`make dev-reset OPTIONS=--delete-data` is that reset. It retires the worker pair,
disables automatic updates and deletes the volumes, so accounts, play history,
playlists, settings, artwork, conversions and logs are gone. The address, the media
mounts and the credentials in `env.json` stay, and so do the checkpoint archives under
the instance's state directory, which hold earlier copies of the database. The next
`make dev-up` creates the schema and the development accounts and enables updates
again. Without `--delete-data` the command only says what it would delete. It refuses an
adopted instance, whose data may lie outside its own volumes.

Retained data that starts on a newer database image keeps its old extension versions:
`pg_extension.extversion` changes only when `ALTER EXTENSION ... UPDATE` runs, and no
migration runs it. The next pending migration then blocks at its checkpoint rehearsal.
Before a pending migration runs, the instance dumps the live database, restores the
dump into a scratch container of the instance's database image, and compares the
restored catalog, extension versions included, with the catalog it recorded from the
live database. The restore creates each extension at the image's default version, so
after the image moves from PGroonga 4.0.5 to 4.1.0 the comparison fails with "Restored
catalog differs from the checkpoint; live migration remains blocked." The migration
stays blocked until `ALTER EXTENSION pgroonga UPDATE` has run over a direct connection
to the instance's PostgreSQL, as the database owner.

## Media mounts

To create libraries automatically during startup, copy `dev.local.example.json`
to `dev.local.json` in the checkout root and set each host directory:

```json
{
    "libraries": [
        {
            "slug": "movies",
            "name": "Movies",
            "type": "movie",
            "path": "/absolute/path/to/movies"
        }
    ]
}
```

Each entry requires a unique slug, a nonempty name, a supported type and an
absolute path to an existing readable directory. Types are `music`, `podcast`,
`audiobook`, `movie` and `tv_show`. Slugs use lowercase letters, digits and hyphens
between words; surrounding whitespace and uppercase letters are normalized.
Unknown fields and invalid definitions fail before instance state is created.

The controller reads the current worktree's file first. A linked worktree without
that file uses the primary checkout's file from the same Git repository. Files
are not merged. With a separate Git directory, fallback requires `core.worktree`
to identify the primary checkout; otherwise put the file in the linked worktree.
Git ignores the local file, and Docker builds and preview source snapshots exclude
it even if accidentally tracked. The example remains versioned. Preview web
containers can still see the local file through their live checkout bind.

Startup mounts each directory read-only at `/media/<slug>`, waits for application
readiness, then creates any missing library. An existing library with the same
slug must match the configured name, type, container path and local filesystem.
A conflict or failed command stops activation with an error. Startup never scans
the directory; start a scan from the library administration page when wanted.

Stop an existing preview before adding, removing or changing mounted paths:

```bash
make preview-down
# Edit dev.local.json.
make preview-up
```

Changing the host path keeps the library's container path and existing catalog.
Removing a definition removes its configured mount but does not delete the
application library or its catalog. An empty `libraries` array removes all
configured library mounts and provisioning while retaining unrelated manual
mounts. A missing file or omitted `libraries` field preserves saved settings;
new previews can inherit saved settings from this repository's persistent instance.
Saved definitions also let the persistent updater run without the local file.

Add a host media directory when starting the persistent instance:

```bash
make dev-up MEDIA=/absolute/path/to/media
make dev-up MEDIA=/absolute/path/to/media=/media/library
```

The optional target preserves a path expected by an existing library. New previews
inherit persistent media mount declarations and mount source media read-only.
An explicit `MEDIA` mapping to a configured library target overrides its host
source for that invocation and saves the effective source with the instance.
Their generated conversions and other writable state remain separate. Stop an
instance before changing its mount declarations. Directory visibility and SELinux
permissions must work on the selected Docker daemon. Media directories must not
contain the private controller state directory or sit inside it.

## Commands and diagnostics

Generic Make commands select this worktree's preview. Select the persistent
instance explicitly with `INSTANCE=persistent`:

```bash
make exec cmd="php bin/console about"
make logs
make exec INSTANCE=persistent cmd="php bin/console about"
make dev-update
make dev-update OPTIONS=--retry
```

`make exec` splits `cmd` into arguments with shell-style quoting, preserving quoted
values as single arguments. Use `make exec-bash` when the command needs shell
operations such as pipes, redirection or variable expansion.

`make dev-update` requests an immediate remote-master check. `--retry` retries a
failed build or activation after its cause has been corrected. Inspect `make dev-status`
before using `make dev-recover`; recovery reconciles a blocked attempt after database
history has been checked. It does not reverse a migration. When the attempt has not
changed the database and Docker no longer has its images, for example after
`docker system prune --all`, recovery builds the release again.

The migrations of a preview run with the code of the image that was built from the worktree,
not with the worktree itself. A migration that comes in while `make preview-up` builds
therefore waits for the next `make preview-up`. The database of a preview can nevertheless have
a migration that its interrupted release does not know, for example one that older tooling
applied. Then `php scripts/dev-environment.php recover` builds a release from the worktree as it
is now, and starts it when it has every applied migration. A preview also takes a migration whose
version is earlier than one that is already applied, as after a rebase; the persistent instance
refuses that.

`make restart` refreshes
the selected instance. `make ssh`, `make logs`, and dependency or migration commands
use the same explicit instance selection.

Before `make dev-down` or `make preview-down` stops anything, it saves the phase
`stopping`, so a down that fails or is killed after that point leaves the instance
at `stopping`. Run the down again to finish the stop, or start the instance with
`make dev-up` or `make preview-up`; neither needs recovery. Recovery is only for an
interrupted activation. A down of such an instance saves `blocked` in place of
`stopping` and ends at `blocked` whether its stop succeeds or fails. `make dev-up`,
`make dev-update` and `make preview-up` then refuse to start a release until recovery
has succeeded, and name the command for it. Only the timer recovers by itself, under the
conditions in [Everyday commands](#everyday-commands). `make dev-up` enables the timer
before it refuses, so the recovery can follow within a minute. To look at what failed
first, read `make dev-status` instead of starting the instance.

State defaults to `${XDG_STATE_HOME:-$HOME/.local/state}/baander/development`.
For an isolated controller test or another state directory, use the dispatcher's
`--state-root` option before its subcommand:

```bash
php scripts/dev-environment.php --state-root /absolute/private/state status --instance persistent
```

There is no implicit state-root environment override. Keep state private: it holds
credentials, certificates, manifests and recorded Docker identities. The state
root must be outside the checkout.

### HTTP spans and worker memory

The persistent instance runs with `APP_ENV=prod` and serves as the local staging instance. HTTP request span capture therefore defaults to off. Previews use `APP_ENV=dev`, where capture defaults to on. A stored `diagnostics.spans_enabled` override takes precedence in either instance. Change it under **Admin → Settings → Diagnostics → HTTP request spans**, or use the [settings commands](../../part-1-operator-guide/commands/app-settings.md), selecting `INSTANCE=persistent` only when targeting the persistent instance. Each web worker refreshes its five-second decision cache on the next request after expiry; a restart is unnecessary. See [span capture](../../part-1-operator-guide/commands/app-server-spans.md#enabling-capture) for lookup failure and export behavior.

Web workers run memory maintenance every 30 seconds. It releases only free pooled service instances that have been idle for at least 60 seconds, retaining one warm instance per pool. Borrowed instances, including those held by active requests and streams, remain in use. Pools can grow back to their configured concurrency. Maintenance also collects cycles and releases allocator caches; it does not reload workers. These defaults are defined by [`WorkerMemoryMaintenance`](../../../src/Shared/Infrastructure/Swoole/WorkerMemoryMaintenance.php) and [`IdleServicePool::pruneFree()`](../../../packages/swoole-bundle/src/Bridge/Symfony/Container/ServicePool/IdleServicePool.php).

## Adopting an existing instance

Inspect existing resources before selecting adoption. Do not run a fresh setup or
reset to make adoption pass. Supply two explicit JSON files through the dispatcher:

```bash
make dev-up OPTIONS="--adopt /absolute/private/adoption.json --environment-file /absolute/private/environment.json"
```

The adoption inventory's `containers` object records full immutable Docker IDs for
`postgres`, `redis`, `app`, and optionally `nginx`. Its `worker_manifests` array
records each existing deployment as an object with `directory`, `operator_image`,
`socket`, and `network`. Retain its old controller, manifest and credentials so it
can retire the old workers through their admitted deployment protocol.
The environment file records the existing database identity, application and stream
secrets, VAPID keys, OAuth client configuration and media paths. Protect both files.

Adoption requires `MEDIA_STORAGE_PATH` and `CONVERT_STORAGE_PATH` to be disjoint
from the writable storage root at `/var/www/html/storage`. Legacy paths such as
`/var/www/html/storage/media` overlap that root and are refused before configuration
is saved or writers stop. Keep the original deployment intact until its owner
explicitly relocates those paths; adoption does not relocate them automatically.

The selected PostgreSQL container must have recorded persistent PGDATA. Existing
Redis data, OAuth keys and writable application mounts must also be discoverable.
Missing Redis persistence, incompatible migration history, ambiguous mounts or
mismatched identity cause refusal. Adoption does not make an incompatible database
compatible. Inspect the reported failure and preserve its resources; any manual
data reset requires separate owner approval. An origin change can also require
re-enrolling passkeys.

## Runtime qualification

Run the integrated acceptance harness on a host that has completed DNS, trust and
SELinux setup. It needs unused loopback port 443, enough Docker capacity for three
instances, host FFmpeg/ffprobe, the PHP OpenSSL extension, and the web
workspace's installed Playwright package and Chromium browser.

Select a new workspace and a separate state directory outside the checkout:

```bash
BAANDER_TEST_IMAGE=baander-ci-qualified:local \
BAANDER_TEST_POSTGRES_IMAGE=baander-database:latest \
BAANDER_QUALIFICATION_WORKSPACE=/absolute/private/qualification/workspace \
BAANDER_QUALIFICATION_STATE_ROOT=/absolute/private/qualification/state \
php scripts/test.php run dev-environment
```

Select locally built CI and extension-capable PostgreSQL images for the first two
variables. The integrated scenarios build their application releases from a
throwaway Git remote seeded from the current committed revision. The controller
runs from the current checkout. The harness copies the trusted leaf certificate
and public CA from the default host state; it never copies the CA private key.
Use `BAANDER_QUALIFICATION_HOST_STATE_ROOT` when host setup used another state root.

The harness checks repeated startup, unattended master updates, build and schema
failures, two simultaneous previews, stop/resume races, queued ingestion and
complete original/transcoded playback. It enables audio transcoding only on its
disposable instances. Browser checks follow UI links, use normal certificate
verification and require the preview's HTTPS HMR connection. A successful run removes
its owned runtime resources and retains evidence in the workspace. A failed run
disables its timer, preserves resources and writes `failure-context.json` for
inspection. Source media hashes and unrelated Docker inventories are checked.

CI runs `php scripts/test.php run dev-environment --components-only`, which runs
the development database drill and the worker source-admission drill; the development
tooling tests run with the rest of the PHP tooling suite. Those checks do not qualify
the host or replace the integrated run. The open development-environment items are in
[ROADMAP.md](../../../ROADMAP.md#development-environment-and-tooling); the earlier
delivery record is under "Local development workflow" in
`git show 7b91099f8:ROADMAP.md`.

## Agent instructions

[AGENTS.md](../../../AGENTS.md) gives agents repository instructions and links to
canonical rules in `.agents/rules/`. Update affected guidance when conventions change.
