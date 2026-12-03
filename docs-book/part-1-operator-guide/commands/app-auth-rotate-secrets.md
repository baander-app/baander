# app:auth:rotate-secrets

Stage a replacement for the key that signs access tokens, either an HMAC secret or an
RSA key pair, and invalidate existing grants during an offline cutover. This is a
one-shot operator command. It does not stop services, install configuration, or
replace active key files.

## Prepare and inspect

The plain `php bin/console` commands on this page run inside a dedicated
application-image container, in its application directory, with the instance's
private configuration and required storage mounts. During offline cutover the
normal application and worker containers stay stopped; `dc exec` cannot target
a stopped container. Follow [Security](../maintenance/credential-rotation.md#rotating-oauth-20-keys)
for the installed-instance preparation and cutover context.

Run the command as the account that will own the secret files. Use a new absolute
bundle directory under an existing, canonical parent owned by that account and
not writable by its group or others. Paths may contain ASCII letters, digits,
slashes, underscores, dots, and hyphens. Symlink paths are rejected.

```bash
php bin/console app:auth:rotate-secrets prepare --directory=/srv/baander/secrets/oauth-2026-10
php bin/console app:auth:rotate-secrets validate --directory=/srv/baander/secrets/oauth-2026-10
```

A bundle stages the key of one signing mode. Without `--signing`, `prepare` stages
the mode that `OAUTH_ACCESS_TOKEN_SIGNING` selects. `--signing=hmac` or
`--signing=rsa` stages the named mode instead, and installing that bundle switches
the instance to it. An `rsa` bundle accepts `--key-size`: 2048 (default) or 4096
bits.

| Mode | Files besides `manifest.json` | `oauth.env` sets |
|---|---|---|
| `hmac` | `access-token.secret`: 64 hexadecimal characters and a line ending, 256 bits | `OAUTH_ACCESS_TOKEN_SIGNING=hmac` and `OAUTH_ACCESS_TOKEN_SECRET_PATH` |
| `rsa` | `private.key` and `public.key` | `OAUTH_ACCESS_TOKEN_SIGNING=rsa`, `OAUTH_PRIVATE_KEY_PATH` and `OAUTH_PUBLIC_KEY_PATH` |

The command creates the bundle as a private directory. Its manifest names the
mode and a checksum for every other file, under manifest version 2. Validation
checks file ownership, permissions, file types, checksums, the exact configuration
entries, and the key material: the secret must hold 256 bits, and the RSA pair
must sign and verify. The command refuses a bundle of another manifest version,
including one an earlier release staged, and names that version; prepare a new
bundle instead. The command prints the configuration path, never secret values.
It never overwrites a bundle, so a failed preparation requires a new directory.
Keep any incomplete bundle private while investigating.

Provision the values from `oauth.env` through the deployment's secret provider.
The paths must resolve to the same validated files in every application instance;
container deployments must mount them at those paths. Preserve the old
configuration and files securely if the previous key is still trusted.

## Replace the key

A routine replacement, or a switch between the two modes, needs no invalidation:

1. Install every value from `oauth.env` on every instance.
2. Restart the instances together. Until every instance runs the same bundle, an
   instance on the old key refuses the access tokens the others issue under the
   new one, and the other way round.

After the restart the server refuses every access token issued before it with
`401`, and clients recover by refreshing. Refresh tokens and sessions stay valid,
so users stay signed in.

## Offline cutover

After a suspected compromise, end every session as well:

1. Drain incoming traffic and stop **all** token issuers, resource servers, and
   background workers across every instance. Keep them stopped through database
   invalidation, any retries, and configuration replacement.
2. Run the operator command with PostgreSQL and the configured token cache
   reachable:

   ```bash
   php bin/console app:auth:rotate-secrets invalidate --directory=/srv/baander/secrets/oauth-2026-10 --offline
   ```

   `--offline` is your assertion that all application processes are stopped. The
   command cannot detect or fence another running instance. It validates the
   bundle, deletes access tokens, refresh tokens, authorization codes, device
   codes, and token metadata in one database transaction, then invalidates the
   token cache. The reported count includes code and metadata rows. Clients, scopes, and
   users are preserved.
3. After success, install every value from `oauth.env` while applications
   remain stopped. Deploy the same bundle to every instance.
4. Restart every instance, verify fresh authentication and protected API access,
   then resume traffic. Users must sign in again. Never repeat
   `invalidate` after service resumes: it would delete newly issued grants.

This procedure requires downtime. Database deletion, cache cleanup, and installing
configuration are separate operations; there is no distributed atomic cutover.

## Failure and recovery

| Result | Operator action |
|---|---|
| Bundle preparation or validation fails | No token invalidation was attempted. Inspect permissions and files; use a new directory for another preparation. |
| The bundle has another manifest version | No token invalidation was attempted. The error names the version. Prepare a new bundle into a new directory. |
| Token invalidation is unconfirmed | Keep all instances offline. A lost commit acknowledgement may mean deletion committed. Restore database connectivity and repeat invalidation with the same validated bundle. |
| Database committed, cache cleanup unconfirmed | Keep all instances offline. Restore cache connectivity and repeat invalidation with the same bundle. A zero-row retry still clears the token cache. |
| Configuration installation or restart fails | Keep traffic drained and fix the replacement configuration on every instance. Restore the previous configuration and key files only if the previous key is still trusted. After an offline cutover, users still need to sign in again because invalidation deleted their grants. |

Offline retries are safe only while no process can issue new grants. Wait for
confirmed invalidation before switching configuration or resuming service. If
you suspect exposure, keep all instances offline until they can start with a
trusted replacement. Retain old key material according to your secret-retention
policy after verifying recovery.

Exit status is `0` for a confirmed successful action, `1` for an operational
failure, and `2` for an invalid action or options. Every action requires
`--directory`. `invalidate` requires `--offline` and the other actions reject it;
only `prepare` accepts `--signing` and `--key-size`, and `--key-size` only for an
`rsa` bundle.
