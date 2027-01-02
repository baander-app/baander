# Deployment preset

This preset runs a gateway, web server, PostgreSQL, a connection pooler, Redis and
the managed worker pair. No service or worker unit carries a CPU, memory or PID
limit or a CPU set; Redis keeps only its own dataset limit,
`resources.redisMaxmemoryMiB` (default 192). The configuration's `capability` and
`size` bound the work instead: web workers, background consumers, media slots and
PostgreSQL memory. Each service gets an out-of-memory score so that web and
media work are killed before Redis, PostgreSQL, the pooler and the control worker.
[Deployment capability and size](../../docs-book/part-1-operator-guide/configuration/deployment-profiles.md#deployment-capability-and-size)
lists the settings, their bounds and the starting points;
[What you need](../../docs-book/part-1-operator-guide/getting-started/system-requirements.md)
states which starting points are qualified. ARM64 images are published, but ARM
hardware and Raspberry Pi qualification remain unqualified.

## Prepare

[Install](../../docs-book/part-1-operator-guide/getting-started/installation.md)
gives the complete procedure in order, from the source checkout to the first library
scan. This section and the next state what the preset expects.

Use the production application, worker and operator images from the same source
revision. The example's application, PostgreSQL, nginx and Redis references follow
the repository's existing image conventions; the worker and operator references
are local build tags. Set all six references to images available on the selected
Docker daemon. The deployment command resolves each reference to an immutable
image ID; it does not build or pull images.
The application image must include the compiled web assets in `public/`. From a clean
source checkout, one command compiles the frontend and builds the three application
images from the same revision, and the database image:

```sh
deploy/preset/deploy.sh build
```

It prints the `images` object to put in the configuration, with the tag `local` unless
`--tag` names another. The operator image contains the trusted worker controller, the
deployment tool and the Docker client; it uses the production application layer.
[Build the images](../../docs-book/part-1-operator-guide/getting-started/installation.md#2-build-the-images)
describes each step.

Generate a private preset for the host's memory with
`deploy/preset/deploy.sh generate --size 12 --capability transcode --output /srv/baander/preset.json`,
which interpolates every setting between the bracketing steps, or copy the example for
the nearest starting point and capability, such as `example-1gb-remux.json` or
`example-64gb-transcode.json`, and adjust its `size` within the bounds. The fourteen
shipped examples are the generate command's own output at their sizes, so a generated
step preset and its example are the same file; `--name`, `--origin`, `--address` and
`--port` set the identity and listener directly. Set the origin and listening address
for your installation. The examples set no secret;
[Secrets](#secrets) describes the ones the preset generates. The default listener is
reachable only from the local host; [Gateway and client addresses](#gateway-and-client-addresses)
covers HTTPS and reverse proxies. Keep the configuration file and state directory
accessible only to the operator.

`deploy.sh` runs the deployment tool in the operator image that the configuration
names, as the user who calls it. The host therefore needs `bash`, the Docker client and
a local Unix socket of the daemon, but no PHP. A saved deployment stays on the daemon
it was first rendered against. The Docker daemon must run rootful;
rendering refuses a rootless daemon, which cannot apply the negative
out-of-memory scores. The web container has no Docker socket.
This preset creates no default account, and self-registration ships closed. After
first startup, run `app:auth:setup-clients` and
[create the first account](../../docs-book/part-1-operator-guide/getting-started/installation.md#5-create-the-sign-in-client-and-the-first-account)
as a super admin with `app:user:create` and `--role=super-admin` in the web container,
through the installation's [command context](../../docs-book/part-1-operator-guide/getting-started/installation.md#command-context).
The examples set `MAILER_DSN` to `null://null`, which discards mail; opening
self-registration on that mailer draws a configuration warning, because new accounts
never receive their verification link. `start` creates the access token key that
the configured signing mode reads when the secrets volume lacks it, and never replaces
one; see [Access token signing](#access-token-signing).

## Secrets

A deployment runs on five secret values: `APP_SECRET`,
`STREAM_URL_HMAC_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY`, `DB_PASSWORD` and
`REDIS_PASSWORD`. A configuration may leave any of them out of `environment`.
`render` and `start` generate each one that is left out and keep it in the state
directory, under `generated-secrets/`: one file per variable, named after it, with
mode 0600 in a directory of mode 0700. Each holds 256 random bits, the TOTP key as
base64 of 32 bytes and the other four as 64 hexadecimal characters. The command
reports on standard error which variables it generated and the directory that holds
them, and never a value:

```text
Generated APP_SECRET, STREAM_URL_HMAC_SECRET, AUTH_TOTP_ENCRYPTION_KEY, DB_PASSWORD and REDIS_PASSWORD, one file each in /srv/baander/preset-state/generated-secrets. Back up the state directory together with the database: for a deployment that has data, the preset never generates APP_SECRET, AUTH_TOTP_ENCRYPTION_KEY or DB_PASSWORD again.
```

The preset writes a kept file once. Every later `render` and `start` reads it back
and refuses a file whose content does not meet its variable's rule; it does not
replace one. The 64 hexadecimal characters are the generator's choice: the rule for a
password counts characters of any kind.

The database volume decides whether an installation is new, not the state directory.
While the volume named by `volumes.postgres`, by default `<name>-postgres`, does not
exist, the preset generates all five. Once it exists, the preset generates only
`STREAM_URL_HMAC_SECRET` and `REDIS_PASSWORD`, which no stored data depends on. For
`APP_SECRET`, `AUTH_TOTP_ENCRYPTION_KEY` and `DB_PASSWORD` it refuses, names each one
that is neither in the configuration nor kept, and generates nothing: a new
`APP_SECRET` or TOTP key cannot open the webhook and TOTP secrets the database
stores, and the database's roles already hold another password. A state directory
lost over a live database therefore brings no fresh secrets to it. Restore the
directory, or set the three values in the configuration. The refusal comes before
`start` stops a running deployment. If the Docker daemon does not answer whether the
volume exists, the preset stops and generates nothing.

A value in `environment` takes precedence over a kept file, and the preset leaves
that file as it is. To replace a generated secret, set the new value in
`environment` and keep it there, following
[Rotate credentials](../../docs-book/part-1-operator-guide/maintenance/credential-rotation.md).
The kept file then holds the value that was replaced, and the preset does not go
back to it on its own. Each `render` saves the configuration it used in the state
directory. When a configuration leaves out a secret whose kept file differs from the
value in that saved configuration, `render` and `start` refuse, name the variable and
change nothing; `start` refuses before it stops a running deployment:

```text
The configuration leaves out APP_SECRET, but the last render or start did not use what is kept under /srv/baander/preset-state/generated-secrets. The preset does not go back to a kept value on its own: set the value in the configuration again, or write that value to the kept file.
```

This holds for all five secrets. A return to the kept `STREAM_URL_HMAC_SECRET` or
`REDIS_PASSWORD` would lose no data, but it would bring back a value you replaced,
perhaps because it leaked. There are two ways on:

1. Set the value in `environment` again.
2. Write that value to the kept file, as its one line, and keep the file readable
   by your account only. The configuration may then leave the variable out. For
   `STREAM_URL_HMAC_SECRET` and `REDIS_PASSWORD` you may delete the kept file
   instead, and the next `render` or `start` generates a fresh value.

A value you supply must meet the rules the containers apply. `APP_SECRET` and
`STREAM_URL_HMAC_SECRET` must each
hold 256 bits, as 64 hexadecimal characters or as base64 of 32 bytes,
`AUTH_TOTP_ENCRYPTION_KEY` must be base64 of 32 bytes, and `DB_PASSWORD` and
`REDIS_PASSWORD` must each be at least 32 characters, or the containers refuse to boot;
generate the TOTP key with `openssl rand -base64 32`. The containers also refuse to
boot with `baander`,
the repository's development password, as the Redis or database password, and with a
VAPID private key the repository has committed. Rendering and starting apply the same
rules before anything starts and before anything is generated. They also refuse every
secret and password the repository
commits, including the test values in `.env.test` that the containers accept, and any
value that still begins with `replace-with-`.

## Media folders

`mediaFolders` names the folders of the host that hold your media. Web and the workers read
each one where it is, read-only, at `/media/<name>`:

```json
"mediaFolders": { "music": "/srv/music", "films": "/mnt/films" }
```

A name takes lowercase letters and digits, with single hyphens between them. It is also the
slug to give the folder's library, for example with
`app:library:create "Films" /media/films movie --slug films`. The example presets leave the
key out, and a configuration without it works as before.
[Media folders](../../docs-book/part-1-operator-guide/getting-started/storage-and-data.md#media-folders)
says which folders Bånder takes and what has not been tried, such as network shares.

`render` and `start` look at every folder in a container of the application image, as the
server will see it. `start` does so before it stops a running deployment:

- **A new folder** that cannot be read, is empty or may not be mounted stops the command,
  and the running deployment goes on. The message says what to do.
- **A folder the deployment had before** is left out when it cannot be read or is empty. The
  rest starts, and the folder's library keeps its titles. `start` names the folder and what
  to do, and `status` lists it under `mediaFoldersLeftOut`. Run `start` again once it is
  back.

`start` stops web again if Docker reports that the container could write into a folder or
into a drive mounted inside it.

## Access token signing

Web signs access tokens in the mode that `OAUTH_ACCESS_TOKEN_SIGNING` in the
configuration's `environment` selects: `hmac`, the default, or `rsa`.
[Access token signing](../../docs-book/part-1-operator-guide/configuration/authentication-and-limits.md#access-token-signing)
compares the two. Rendering and starting refuse any other value before anything is
stopped. The key lives in the `<name>-secrets` volume, which only web mounts, read-only;
the worker pair mounts neither the secret nor the key pair. The preset derives the key
paths: it refuses `OAUTH_ACCESS_TOKEN_SECRET_PATH`, `OAUTH_PRIVATE_KEY_PATH` and
`OAUTH_PUBLIC_KEY_PATH` in `environment`.

Each `start` checks the secrets volume after the migrations. When the volume lacks
what the mode needs, a helper from the application image runs
`app:oauth:generate-keys`, which creates it; nothing that exists is replaced:

| Mode | Secrets volume holds | `start` |
|------|----------------------|---------|
| `hmac` | the secret | Creates nothing |
| `hmac` | no secret, with or without RSA key files | Creates the secret; the RSA files stay and are not read |
| `hmac` | a directory or a link at the secret's path | Stops with an error and leaves the volume as it is |
| `rsa` | both RSA key files | Creates nothing |
| `rsa` | no RSA key file | Creates the key pair; a secret stays and is not read |
| `rsa` | one of the two RSA key files | Stops with an incomplete-pair error and leaves the volume as it is |

A deployment started before the `hmac` mode existed holds only the RSA key pair, so
its next `start` creates the secret and web tags access tokens with it. Changing the
mode in `environment` takes effect at the next `start` in the same way. Either change
ends the access tokens in use and nothing else: clients refresh with their refresh
tokens, and users stay signed in.

## Gateway and client addresses

The gateway serves HTTP on `listen.address` and `listen.port`; the address may be IPv4
or IPv6. The gateway is web's only trusted proxy. It shares the deployment's edge
network, `<name>-edge`, with web alone, and holds a fixed address in each of that
network's two subnets, one IPv4 and one IPv6. The deployment sets `TRUSTED_PROXIES` to
those two addresses and refuses the variable in `environment`.

Because web believes the gateway's forwarding headers, the gateway writes all of them:
`X-Forwarded-For` carries the client address, `X-Forwarded-Host` the request's `Host`
header and `X-Forwarded-Proto` the protocol, and `X-Forwarded-Port` is dropped. Web
therefore rate limits each client under its own address, and a client's own forwarding
headers cannot change the scheme, host or port that web sees. This holds in both
families: the gateway accepts clients over IPv4 and IPv6, and it reaches web over both.
Web listens on `::`, whose IPv6 socket also accepts IPv4 connections. The socket reports
an IPv4 peer such as `10.231.0.2` in mapped form, `::ffff:10.231.0.2`; web converts it
back to the plain address, so proxy trust, rate limits and logs see one address per peer.

For an HTTPS origin, run a TLS reverse proxy in front of the gateway. The gateway
reads the client address from `X-Forwarded-For` and the protocol from
`X-Forwarded-Proto` only on connections from a declared front proxy; for any other
peer it ignores both headers and uses the connection's own address and protocol.
List front proxies in `listen.frontProxies` as IPv4 or IPv6 addresses or CIDR ranges.
Each must append the client address to `X-Forwarded-For` and set `X-Forwarded-Proto`.
Each must also pass the browser's `Host` header on unchanged, port included, which nginx
does with `proxy_set_header Host $http_host`. Otherwise a page opened at an
`AUTH_EXTRA_ORIGINS` address sends its requests to `APP_URL`, the browser blocks them, and
nobody can sign in there.
A loopback listener, the default, also declares the Docker host; any address in
`127.0.0.0/8` or `::1` counts as loopback. Host connections reach the gateway from the
edge network's bridge address in their own family, which is that subnet's first host
address, so any process on the host can report a client address.

The IPv4 subnet defaults to `10.231.0.0/28` and the IPv6 subnet to the unique local
range `fd00:baa:231::/64`. If a range is in use, set `network.subnet` to another IPv4
network of /29 or larger, or `network.subnet6` to another IPv6 network of /125 or
larger; start refuses a subnet that overlaps another Docker network. In each subnet the
gateway takes the second host address, and Docker assigns web's address from the upper
half, so no container can take the gateway's address first.

Because the edge network carries both families, the Docker daemon must be able to
create IPv6 networks. A daemon that cannot fails start when it creates the edge
network, and the error names `network.ipv6`. Set that to `false` for an IPv4-only edge
network: it has the IPv4 subnet alone, and the configuration must not set
`network.subnet6`. The gateway then holds only its IPv4 address and listens on IPv4,
and web trusts that one address and listens on `0.0.0.0`. Host connections arrive from
the IPv4 bridge address; with Docker's userland proxy, so do host connections to an
IPv6 listen address.

## Local network search

The Qt desktop client looks for servers by broadcasting a UDP datagram to port 41234.
A deployment does not answer it by default. To answer, give the server a name of at
most 64 characters in `listen.announceAs`:

```json
"listen": { "address": "0.0.0.0", "port": 8080, "announceAs": "Living room" }
```

The answer holds the name, the `origin` and the server's versions, and anyone on the
network can read it. The origin must be one that other devices can open and that
clients list: HTTPS, or HTTP on a private address or a `.local` name. Rendering refuses
the setting with any other origin, which includes `localhost` and loopback addresses.

The setting adds the service `lan-discovery`. It runs on the host's network, because
Docker loses the answers to broadcasts that arrive through a published port. It has no
secret, no volume and no Linux capability. It answers only senders with a private,
link-local or loopback IPv4 address, each at most twice a second and all together at
most 20 times a second.

- Allow UDP port 41234 from the local network in the host's firewall. With firewalld:
  `firewall-cmd --permanent --zone=<zone> --add-port=41234/udp`, then
  `firewall-cmd --reload`.
- Only one program on a host can hold the port. If another one does, the service logs
  the reason and retries, and the rest of the deployment runs as usual.
- Routers do not forward broadcasts, so clients in another subnet enter the address by
  hand.

## Render and start

Use an absolute path for the private state directory:

```sh
deploy/preset/deploy.sh render --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state
deploy/preset/deploy.sh status --state /srv/baander/preset-state
deploy/preset/deploy.sh stop --state /srv/baander/preset-state
```

Rendering generates the [secrets](#secrets) the configuration leaves out, asks each
image to build the deployment profile from the capability and
size, which refuses values outside their bounds, renders the PostgreSQL
configuration from the size, and saves the private Compose document and release
identity. Start creates owned named volumes, loads the rendered PostgreSQL
configuration, gives the database
role and the pooler's auth file one SCRAM verifier, writes Redis's access control list,
runs pending schema
migrations over a direct connection to PostgreSQL and
[without a time limit](../../docs-book/part-1-operator-guide/maintenance/upgrading.md#database-migrations),
creates a missing [access token key](#access-token-signing), verifies
effective database settings, starts web services and launches the worker pair.
See [Connection pooler](../../docs-book/part-1-operator-guide/configuration/deployment-profiles.md#connection-pooler)
for the pooler's aliases and pools.

Web, the pooler and the worker pair connect to PostgreSQL as `DB_USERNAME`, which
owns the `DB_DATABASE` database and is not a superuser: it cannot create roles or
run programs on the server. Both names hold 1 to 55 letters, digits and underscores
and do not begin with a digit, and `DB_USERNAME` is none of PostgreSQL's own role
names, such as `postgres`. PostgreSQL initializes the cluster with the bootstrap
superuser `postgres` and a password generated at each render that no other service
receives. The pooler-credentials helper joins no network; it reaches PostgreSQL's
local socket through the `<name>-postgres-socket` volume, creates the application
and control roles and the seven extensions the migrations use, and clears the
superuser's password. After that, `postgres` logs in only over the local socket, as
the commands in [Backup and recovery](../../docs-book/part-1-operator-guide/maintenance/backup-and-recovery.md#capture-a-maintenance-checkpoint)
do. A data volume that an earlier preset initialized has no `postgres` role, so
`start` stops at the pooler-credentials step with PostgreSQL running. Create the role
over the local socket as the old superuser, in the installation's
[command context](../../docs-book/part-1-operator-guide/getting-started/installation.md#command-context),
then run `start` again; the helper then
removes the superuser attribute from `DB_USERNAME`. This path has not been drilled:

```sh
dc exec -T postgres psql -U <DB_USERNAME> -d <DB_DATABASE> -c 'CREATE ROLE postgres SUPERUSER LOGIN'
```

Redis runs as its image's `redis` user with every capability dropped, and holds no
password in its arguments or environment. A one-off helper from the Redis image
receives `REDIS_PASSWORD` by name, writes an access control list to the
`baander-redis-credentials` volume and gives the `baander-redis` data volume to the
`redis` user. The list turns the `default` user off and admits the application as
the `baander` user with the commands it issues; `KEYS`, `FLUSHALL`, `CONFIG` and the
other dangerous commands are refused. Web and the worker pair connect with
`REDIS_URL` and `MESSENGER_TRANSPORT_DSN`, which the preset derives with the
password percent-encoded, so a password may hold any character.

The `remux` capability permits original media delivery and stream copy from its
`copySlots`; it forbids audio and video encoding and refuses `videoSlots`,
`audioSlots` and a `hardware` encoder. The `transcode` capability runs `videoSlots`
and `audioSlots`, which take the application's defaults when unset, and accepts an
optional top-level `hardware` encoder; see
[Media slots](../../docs-book/part-1-operator-guide/configuration/deployment-profiles.md#media-slots).
OpenTelemetry export stays off unless the configuration's `environment` sets
`OTEL_ENABLED` and `OTEL_EXPORTER_OTLP_ENDPOINT`. Changing the capability or size
takes effect when the deployment starts again, which retires the old worker pair
before installing the selected release; no live toggle exists.

Stop retires workers and removes service containers and the private and edge networks. It
retains every named data volume. Application code caches remain inside each
container, while media, storage, conversions, transcode state and the access token key
persist separately. The media volume, `<name>-media` at `/storage/media`, is mounted
read-only too. It serves libraries that play from
[a copy](../../docs-book/part-1-operator-guide/getting-started/storage-and-data.md#keep-a-copy-in-docker-instead)
instead of a media folder.

If startup fails, the saved phase and worker record remain in the state directory.
Correct the cause and run `start` again; it first completes retirement and stops the
saved services. Preserve the state directory when recovering ownership. The command
refuses foreign volumes, networks or containers with matching names. Derived
configuration volumes are retained and listed in state for qualification cleanup.
