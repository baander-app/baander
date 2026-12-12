# app:user:guest:link

Issue a new setup link for a guest account. Use it when the friend lost the first link, let it expire, or lost the passkey or password they set up. The command runs the same use case as `POST /api/admin/users/{publicId}/setup-link` in the admin API, which only super admins may call.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:user:guest:link aB3dE5fG7hJ9kL1mN3pQr"
```

Without a prompt, for a script:

```bash
make exec cmd="php bin/console app:user:guest:link aB3dE5fG7hJ9kL1mN3pQr --force --json"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `identifier` | Yes | The guest's public ID, or their email address once they have one |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Issue the link without asking; required when no terminal is attached |
| `--json` | Print the account and its link as the admin API's `data` payload, in JSON |

## Details

A new link replaces the guest's sign-in. In one transaction the command removes the guest's passkeys, password and two-factor authentication, ends every session they have, and stores the new link; the earlier link stops working at once, used or not. The web server then closes the guest's open WebSocket connections, as [app:user:disable](app-user-disable.md) does. The friend sets the account up again through the new link, which works once, for 24 hours.

A setup that is in progress with the earlier link when the new one is issued signs nobody in and stores nothing.

The command refuses a member account, whose sign-in the link would remove; the admin API answers `409` with `details.reason` `not_a_guest_account`.

With `--json` the command prints the same `data` object as [app:user:guest:create](app-user-guest-create.md): `user`, `setupUrl` and `setupLinkExpiresAt`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The new link is printed |
| 1 | The user was not found, the account is not a guest account, the operator declined, or another error occurred; the message says why |
| 2 | No terminal is attached and `--force` was not given |
