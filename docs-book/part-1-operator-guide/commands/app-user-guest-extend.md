# app:user:guest:extend

Give a guest account more time, or remove its expiry. The command runs the same use case as `POST /api/admin/users/{publicId}/extend` in the admin API, which only super admins may call.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:user:guest:extend aB3dE5fG7hJ9kL1mN3pQr week"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `identifier` | Yes | The guest's public ID, or their email address once they have one |
| `expiry` | Yes | `day`, `week` or `month` to add that much time, or `never` to remove the expiry |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print only the changed user, as the admin API's `data` payload, in JSON |

## Details

The new expiry counts from the later of now and the current expiry: extending a guest who has two days left by a week leaves nine days. A guest whose expiry has passed gets the time from now.

A guest extended after its expiry passed but before the scheduled job disabled it signs in again and keeps its sessions. Extending does not enable an account that the expiry has already disabled; enable it with [app:user:enable](app-user-enable.md). The command refuses a member account; the admin API answers `409` with `details.reason` `not_a_guest_account`.

With `--json` the command prints only the user as the API's `data` object: `publicId`, `name`, `email`, `emailVerifiedAt`, `roles`, `disabled`, `guest`, `guestExpiresAt`, `createdAt` and `updatedAt`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The expiry was changed |
| 1 | The user was not found, the account is not a guest account, or another error occurred; the message says why |
| 2 | The expiry is not `day`, `week`, `month` or `never` |
