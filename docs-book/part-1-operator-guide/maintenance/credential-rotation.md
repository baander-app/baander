# Rotate credentials

Choose the procedure for the credential being replaced. The procedures affect different state and have different recovery conditions. Run installation commands in the shell where the [`dc` function](../getting-started/installation.md#command-context) is defined. Before stopping services, follow [Background work](../workers/background-work.md); keep matching data and secrets together as described in [Backup and recovery](backup-and-recovery.md).

The deployment preset reads credentials from the `environment` object of its private configuration, `/srv/baander/preset.json` in the installation procedure. A secret the configuration leaves out is the one the preset generated and keeps under `generated-secrets/` in its state directory. To replace it, set the new value in `environment` and keep it there: the kept file still holds the replaced value, and `render` and `start` refuse a configuration that leaves the variable out again. The preset README's [Secrets](../../../deploy/preset/README.md#secrets) section gives the refusal and the two ways on. A changed value reaches web and the worker pair only through `deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state`: it stops the saved deployment, retiring the worker pair, and creates the services and a fresh pair from the new configuration. Restarting a container keeps its old environment. `deploy/preset/deploy.sh stop --state /srv/baander/preset-state` stops web, the worker pair and every other service, and keeps the named volumes.

## What each rotation invalidates

| Value | A new value invalidates | Stored data it makes unreadable |
|---|---|---|
| [`APP_SECRET`](#rotating-app_secret) | Every queued and failed message signed under the old value, which workers drop, and every cached value in Redis, which reads as a miss and is rebuilt | Stored webhook signing secrets, until each webhook is rekeyed |
| [`STREAM_URL_HMAC_SECRET`](#rotating-the-stream-url-secret) | Every signed media URL issued before the change | None |
| [`AUTH_TOTP_ENCRYPTION_KEY`](#the-totp-encryption-key) | Nothing else; Bånder has no rotation procedure for this key | Every stored TOTP secret, Subsonic password and app key |
| [`REDIS_PASSWORD`](#rotating-redis-password) | Connections that use the old password | None |
| [`DB_PASSWORD`](#rotating-database-credentials) | Connections that use the old password, for both database roles | None |
| [OAuth signing keys](#rotating-oauth-20-keys) | Access and refresh tokens, authorization codes and device codes: the supported rotation deletes them | None |
| [VAPID keys](#rotating-vapid-keys) | Every push subscription | None |

## Replace a value below the floor

Production refuses to start, and the preset refuses to deploy, with a value below
[the floor](security.md#secret-and-password-floor): 256 bits for `APP_SECRET` and
`STREAM_URL_HMAC_SECRET`, and 32 characters for the database and Redis
passwords. An installation set up under the earlier rule, 32 bytes of any text and
16-byte passwords, may hold such a value. A 32-character hexadecimal `APP_SECRET` is
one.

The refusal names every such variable and changes nothing. The preset checks the
configuration before it stops the saved deployment, so a refused `start` leaves a
running deployment running, on the version that accepted the old values:

```text
Generate private values before deploying: APP_SECRET holds less than 256 bits: a hexadecimal value needs 64 characters. DB_PASSWORD is shorter than 32 characters.
```

Replace the named values in this order:

1. **Drain while the old version still runs.** If `APP_SECRET` is named, wait until
   [app:monitor:transport](../commands/app-monitor-transport.md) reports an empty async
   queue, because workers drop every message signed under the old value. Back up the
   database together with the old `APP_SECRET`.
2. **Generate each replacement** with the command the
   [floor table](security.md#secret-and-password-floor) gives. Leave
   `AUTH_TOTP_ENCRYPTION_KEY` as it is: its rule has not changed, and a new key makes
   every stored TOTP secret unreadable.
3. **Install the new values and start.** With the preset, put them in the
   configuration's `environment` object and run `start`; one `start` applies all of
   them. Outside the preset, follow the section for each value below.
4. **Rekey every webhook** if `APP_SECRET` changed, as step 4 of
   [Rotating APP_SECRET](#rotating-app_secret) describes.

Signed media URLs issued before a new `STREAM_URL_HMAC_SECRET` stop working. New
database and Redis passwords lose no data.

On 2026-12-02, on the disposable deployment of the
[database password drill](#with-the-preset), one `start` replaced `REDIS_PASSWORD`,
`APP_SECRET` and `STREAM_URL_HMAC_SECRET` together and completed in 4 minutes 29
seconds. Afterwards Redis accepted the new password and refused the old one with
`WRONGPASS`, `app:health:check` reported PostgreSQL, Redis and Messenger as `OK`, and
Redis still held its three keys. That deployment had no webhooks, queued messages or
signed URLs, so the run did not observe what the two secrets invalidate.

## Rotating APP_SECRET

`APP_SECRET` is one literal value used by Symfony security components and to
encrypt stored webhook signing secrets. It is not the OAuth signing key, and
changing it does not revoke PostgreSQL OAuth grants. Symfony session/CSRF state is
separate from the token-pair sessions used by the API.

Webhook delivery cannot decrypt its stored secrets until each webhook is rotated
under the new value or the matching old value is restored. Comma-separated values
are not a rotation mechanism in this application.

`APP_SECRET` also keys the HMAC on every queued message and every cache value in
Redis. After a rotation, workers drop each message signed under the old value,
queued and failed messages alike: the worker logs `Error thrown while handling
message Symfony\Component\Messenger\Exception\MessageDecodingFailedException`, and
an administrator's read of the failed-message list removes those rows. Cache values
read as misses and are rebuilt. Let the queues drain before rotating.

### Step-by-step

1. **Prepare recovery, drain the queues and stop delivery.** Back up the database together with the current `APP_SECRET`. Drain traffic, then wait until [app:monitor:transport](../commands/app-monitor-transport.md) reports an empty async queue; retry or remove what the failed queue holds. Stop web and worker instances so no webhook is delivered during the change; with the preset, `stop` does both. Keep the old value available for recovery.

2. **Generate a new secret:**

```bash
openssl rand -hex 32
```

3. **Install one new value on every instance.** Keep delivery workers stopped. Start
   one web instance to perform webhook administration, keeping ordinary traffic
   drained. Authenticate as an administrator; APP_SECRET rotation alone has not
   revoked existing API tokens.

```json
"APP_SECRET": "new_secret_here"
```

   With the preset, put the new value in the configuration's `environment` object
   and run `start`. The preset cannot hold delivery while web runs: `start` starts
   web and a fresh worker pair together. A webhook delivery that runs before its
   webhook is rekeyed cannot decrypt the stored secret; the worker logs
   `Webhook signing secret could not be decrypted.` and the delivery fails as a
   transient error.

4. **Rekey every configured webhook.** Call `POST /api/webhooks/{id}/rotate-secret` for each webhook, or run [app:webhook:rotate-secret](../commands/app-webhook-rotate-secret.md) in the web container, and install its returned secret at the receiver. Each response shows the new secret only once. Keep workers stopped until all receivers are ready. With the preset they already run, so a receiver rejects deliveries signed with its webhook's new secret until it has that secret.

5. **Resume and verify.** Restart every instance with the same new `APP_SECRET`, resume worker delivery, and check fresh authentication and webhook verification. With the preset, the `start` of step 3 has done the restart.

A web service or worker pair managed outside the preset takes the new environment
through the [configuration lifecycle](../configuration/README.md#where-a-change-takes-effect)
and [Background work](../workers/background-work.md). If values are injected by
Compose, recreate the container with the new values; `docker compose restart`
retains the old container environment.

If rekeying fails, keep workers stopped; with the preset, `stop` the deployment. Restore the database backup and its matching old `APP_SECRET` together, then restore receiver secrets changed during this attempt before resuming delivery. Restoring only the old value cannot decrypt webhook rows already rekeyed under the new value. If the old value is unavailable, rotate affected webhooks under the new value and update their receivers before starting workers.

### When to rotate

- After any suspected secret leak
- When a developer with env access leaves the project
- When your installation's credential policy requires a change

## Rotating the stream-URL secret

`STREAM_URL_HMAC_SECRET` keys the HMAC-SHA-256 signature on media URLs: manifests,
segments, subtitles, original files and completed videos. No stored data depends on
it. A new value ends every signed URL issued before the change, for every user.
Without a rotation, a signed manifest URL lives at most 24 hours.

1. Generate a new value:

```bash
openssl rand -hex 32
```

2. Install it and restart the web server. With the preset, set
   `STREAM_URL_HMAC_SECRET` in the configuration's `environment` object and run
   `start`.

A URL signed under the old value answers `403` (`Invalid or expired signature.`), so a
stream that is playing stops at its next manifest, segment or subtitle request.
Starting the item again signs a new URL.
[Signed video stream URLs](../administration/sessions-and-access.md#signed-video-stream-urls)
describes what a signed URL grants.

## The TOTP encryption key

`AUTH_TOTP_ENCRYPTION_KEY` seals each user's TOTP secret, Subsonic password and app keys
in PostgreSQL. Bånder has no
procedure that rotates it, and it re-encrypts nothing under a new key. After a change
of the key, no stored TOTP secret opens: an account with TOTP on cannot sign in with
its password. At the [log level](../operations/health-and-metrics.md#log-level) `warning` the log records
`TOTP login refused: the stored TOTP secret cannot be decrypted with AUTH_TOTP_ENCRYPTION_KEY.`
Restore the earlier key to recover. If it is lost, run
[app:user:reset-totp](../commands/app-user-reset-totp.md) for each affected account;
the user then enrols again. No music app can sign in with a Subsonic password or an app
key sealed under the lost key: members revoke those keys and make new ones, and an
operator sets each Subsonic password again with
[app:subsonic:password](../commands/app-subsonic-password.md).

The key's rule is unchanged: base64 of 32 bytes. Keep the key with the database
backup, because a restored database opens its TOTP secrets only under the key that
sealed them.

## Rotating OAuth 2.0 Keys

The access token signing key, an HMAC secret by default or an RSA key pair when
`OAUTH_ACCESS_TOKEN_SIGNING=rsa`, signs access tokens. Replacing it ends the access
tokens in use and nothing else: clients refresh and users stay signed in. After a
suspected compromise, the offline rotation also deletes access and refresh tokens,
authorization codes, device codes and token metadata from PostgreSQL, and all API
clients must authenticate again.

### Staged offline rotation

Use [the rotation runbook](../commands/app-auth-rotate-secrets.md) to prepare and
validate a protected bundle without touching active secrets. Drain traffic and
stop every issuer, resource server, and background worker before running
`invalidate --offline`. This flag is an operator assertion, not an automatic fence.

The command deletes OAuth grants and metadata in one PostgreSQL transaction, then
clears the token cache. Keep all instances stopped through retries and installation
of the bundle's `OAUTH_*` configuration values. Restart and verify fresh
authentication before resuming traffic. Never retry invalidation after resuming.

The command leaves active key files in place and prints the replacement bundle's
configuration path. This procedure requires downtime. If you suspect the old
private key was exposed, keep service offline until every instance starts with a
trusted replacement. Follow the [runbook's recovery table](../commands/app-auth-rotate-secrets.md#failure-and-recovery)
if configuration or startup fails.

The deployment preset cannot run this cutover yet. It keeps the access token key
at fixed paths in its `baander-secrets` volume, mounted read-only into web, and
refuses `OAUTH_ACCESS_TOKEN_SECRET_PATH`, `OAUTH_PRIVATE_KEY_PATH` and
`OAUTH_PUBLIC_KEY_PATH` in its configuration, so the bundle's paths cannot be
installed. It also has no action that runs PostgreSQL and Redis while web and the
worker pair stay stopped, which `invalidate --offline` needs. `start` creates the
key of the configured mode only when the secrets volume lacks it, and keeps an
existing one; [Access token signing](../../../deploy/preset/README.md#access-token-signing)
in the preset reference lists what it creates.

## Rotating Redis Password

Redis holds framework sessions, rate-limit and DPoP state, caches and queued work.
API access and refresh grants are stored in PostgreSQL. Changing a Redis password
is a connectivity cutover, not a token-revocation operation.

1. Drain traffic and stop all application processes and background workers that
   connect to Redis; with the preset, `stop` stops them and Redis. Preserve queued
   work using the [backup procedure](backup-and-recovery.md) before changing the
   Redis service.
2. Update the Redis server credential and every client reference together:
   `REDIS_PASSWORD`, `REDIS_URL`, `MESSENGER_TRANSPORT_DSN` and any explicit
   deployment overrides. Keep the values in the installation's protected
   configuration; see [Redis configuration](../configuration/environment-variables.md#redis).
   With the preset, change `REDIS_PASSWORD` in the configuration's `environment`
   object alone: the preset gives it to Redis as its password and derives
   `REDIS_URL` and `MESSENGER_TRANSPORT_DSN` from it, refusing both in the
   configuration.
3. Apply the server configuration and restart clients with matching credentials;
   with the preset, run `start`. Check Redis connectivity, fresh authentication and
   worker progress before reopening traffic.

Changing a password does not itself erase Redis data. Restart or recreation can
lose it when the deployment has no durable Redis storage. The preset keeps Redis
data in the `baander-redis` volume with the append-only file on, and `stop` and
`start` keep that volume; another Redis deployment may not. Do not assume a restart
preserves queues. Loss of that state also loses pending deliveries and other work; rerunning
a scan cannot reconstruct every lost message. See [Storage and data](../getting-started/storage-and-data.md).

## Rotating VAPID Keys

Rotating VAPID keys invalidates all existing push subscriptions. Each browser subscribes again by itself when it opens Bånder the next time.

The steps apply to an installation with keys of its own in the configuration. Without them, Bånder uses [the pair it made itself](../administration/notifications.md#keys-of-your-own-vapid), and replaces that pair by itself when a new `APP_SECRET` no longer opens it. To replace it on purpose, set a pair of your own.

### Step-by-step

1. **Generate new keys:**

```bash
dc exec web php bin/console app:generate-vapid-keys
```

2. **Update the protected web configuration and worker credentials** with the new
   public and private keys. With the preset, set `VAPID_PUBLIC_KEY` and
   `VAPID_PRIVATE_KEY` in the configuration's `environment` object; the preset
   passes both to web and the worker pair.

3. **Apply the environment and refresh delivery.** With the preset, run `start`.
   Otherwise follow the
   [configuration lifecycle](../configuration/README.md#where-a-change-takes-effect) for the
   web service and [Background work](../workers/background-work.md) for separately managed
   workers. A Compose-injected value needs container recreation; restarting the
   existing container retains its environment.

Until a browser has opened Bånder again, it gets no push notifications. Users of the web app have to do nothing else; a client of another maker may ask them to turn push on again.

## Rotating Database Credentials

### With the preset

The preset holds one database password, `DB_PASSWORD`, and applies it on every
`start`. It builds both database URLs from `DB_USERNAME`, `DB_PASSWORD` and
`DB_DATABASE` and refuses them in its configuration. A rotation is a changed value and
one `start`:

1. Generate the replacement:

```bash
openssl rand -hex 32
```

2. Replace `DB_PASSWORD` in the configuration's `environment` object.
3. Run `deploy/preset/deploy.sh start --config /srv/baander/preset.json --state /srv/baander/preset-state`.
4. Check that `status` reports `"phase": "running"` and `"workersRunning": true`, and
   that `dc exec -T web php bin/console app:health:check` reports `postgresql` as `OK`.

`start` checks the new value against [the floor](security.md#secret-and-password-floor)
before it stops anything. It then stops the saved deployment, PostgreSQL included,
and starts PostgreSQL again on the same data volume. A one-off
pooler-credentials helper logs in as the bootstrap superuser `postgres` over
PostgreSQL's local socket, which asks for no password. The helper sets a SCRAM-SHA-256
verifier derived from the new `DB_PASSWORD` on the application role and on the control
role, the application role's name with `_control` appended. It writes the same two
verifiers to the connection pooler's auth file. The pooler then starts, the migrations
log in on PostgreSQL's own port, and web and a fresh worker pair start, each with
database URLs built from the new password.

The old password stops working once the helper has run, for both roles, through the
pooler and on PostgreSQL's own port. The rotation changes no table and no ownership.
The installation is down for the length of one `start`.

The helper never presents the old password. If `start` fails part-way, correct the
cause and run it again with the same configuration.

On 2026-12-02 this procedure ran once on a disposable preset deployment, with the
preset tooling of the change that raised the floor. The deployment used the
`example-4gb-remux.json` sizes, application, worker and operator images built from
commit `d97f1e6bb`, and a database image whose credentials helper matched that
commit's byte for byte. The host ran a rootful Docker 29.9.2 daemon with SELinux
enforcing. Both passwords were 64 hexadecimal characters. The run established the
following:

1. **Before.** Both roles logged in with the first password, through the pooler and on
   PostgreSQL's port. A marker table was created and a row written through the pooler
   as the application role.
2. **Refusal.** A `start` with a 44-character hexadecimal `APP_SECRET` and a
   31-character `DB_PASSWORD` was refused, and the error named both. The same seven
   service containers kept running, and `status` still reported `"phase": "running"`
   and `"workersRunning": true`.
3. **Rotation.** A `start` with the new `DB_PASSWORD` completed in 4 minutes 40
   seconds. `status` reported `"phase": "running"` and `"workersRunning": true`, and
   `app:health:check` reported PostgreSQL, Redis, Messenger and the worker profile as
   `OK`.
4. **After.** Both roles logged in with the new password on both ports. The first
   password was refused on all four logins: `SASL authentication failed` at the
   pooler and `password authentication failed` at PostgreSQL. The marker row was
   still there, in a table still owned by the application role.

One earlier attempt at step 3 stopped before any password changed. While `start` was
stopping the saved deployment, it failed with `Worker recover was not confirmed`. The
worker pair was down by then, and the other services still ran on the first password.
The host's load average was about 34 at the time, and the run did not establish the
cause. The `start` of step 3 is the repeat of that attempt.

### Outside the preset

This path has not been drilled.

Database role changes depend on who owns the existing schemas, tables and sequences.
A new role with only database-level privileges is not automatically a replacement
for that owner. Do not drop the old role after granting only database access.

Drain traffic and stop application processes and workers, retain a verified backup, and have the database administrator prepare the replacement credential with the required object privileges and ownership. Update `DATABASE_URL`, `DATABASE_CONTROL_URL` and the deployment's server-side credential configuration. The control URL connects as a second role, the application role's name with `_control` appended, which needs the replacement credential too. Where a connection pooler stands between Bånder and PostgreSQL, its auth file needs the same verifiers as the roles.

Then restart all clients, and verify protected API access, writes and worker progress before retiring the old credential. Changing an initialization password does not update a role in an already initialized PostgreSQL data directory. See [Backup and recovery](backup-and-recovery.md) and [database configuration](../configuration/environment-variables.md#database).
