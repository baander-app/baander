# app:auth:setup-clients

Create the first-party OAuth client that password and passkey login issue tokens to, and the built-in TV device client. Run this during initial setup to enable login.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:auth:setup-clients"
```

## Options

| Option | Description |
|--------|-------------|
| `--origin=ORIGIN` | Redirect URI given to the first-party client when the command creates it. An HTTP or HTTPS origin without credentials, path, query or fragment; a trailing slash is removed. Default: `https://baander.test`. An existing client keeps its redirect URIs. |

## Details

The command creates two OAuth2 clients, each with a **fixed, deterministic public ID**, so they resolve correctly even after a full database reset:

| Client | Public ID | Type |
|--------|-----------|------|
| Bånder SPA | `baander_dev_spa_00001` | First-party |
| Bånder TV | `baander_tv_device_001` | Device |

The web frontend and the native client's desktop mode both log in through **Bånder SPA**. Its ID is already set in `.env.example` as `AUTH_SPA_CLIENT_ID`. Password and passkey login issue every token pair to the client named by `AUTH_SPA_CLIENT_ID`. If that client row is missing or revoked, login fails with a server error.

A 10-foot box signs in through **Bånder TV** with the device authorization grant. The client is public and has no secret: the box sends only the client ID and requests the scopes `profile library playlist preferences live`. Each member approves the box on a phone or the web app, and the box gets a delegated token for that member. An administrator can revoke it like any device client; the command does not restore a revoked client.

The command is **idempotent**: it looks up each client by its fixed public ID and creates it only if it is missing. Run it again whenever you need to, including after `app:dev:setup --fresh` or any database wipe.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Clients ready (created or already present) |
| 1 | An error occurred; the message says why |
| 2 | `--origin` is not an HTTP or HTTPS origin, or carries credentials, a path, a query or a fragment |

## Tips

- Safe to run repeatedly. An existing client is left untouched.
- The public IDs are identifiers, not secrets.
- The command creates no other OAuth clients. Register other device, public and confidential clients with [app:oauth:client:create](app-oauth-client-create.md).
- The `app:oauth:client:*` commands list the first-party client but do not rotate or revoke it.
