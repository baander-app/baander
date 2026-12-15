# app:user:guest:expire

Disable the guest accounts whose expiry has passed. A scheduled job runs the same check every minute; run the command to apply it at once. Each disabled guest leaves the party it is in, as [app:user:disable](app-user-disable.md) describes.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:user:guest:expire"
```

## Details

Each expired guest account is disabled as [app:user:disable](app-user-disable.md) disables an account: its sessions end and the web server closes its open WebSocket connections. The command checks each account's expiry again when it disables it, so a guest that [app:user:guest:extend](app-user-guest-extend.md) extended in the meantime stays enabled. When one guest cannot be disabled, the command logs why and goes on to the others, then exits with an error that names the guests it could not disable.

An expired guest gets a disabled account's answer from the moment its expiry passes, before this command or the scheduled job disables it: sign-in, token refresh, setup links, password resets, email verification links, new WebSocket connections, party joins and API requests are refused. Its open WebSocket connections, signed media URLs and disc menu sessions last until the disable, though a party join sent over an open connection is refused. Give a disabled guest time with `app:user:guest:extend`, then enable it with [app:user:enable](app-user-enable.md).

The scheduled job is installed with the database schema as **Disable expired guest accounts**; pause or change it in the admin panel's scheduler.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The expired guest accounts are disabled; the message says how many |
| 1 | An error occurred, or one or more guests could not be disabled; the message says how many were disabled and names the public IDs of the others |
