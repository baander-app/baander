# app:user:guest:create

Create a guest account for a friend and print its setup link. A guest account has a display name, the `ROLE_USER` role only and no email address or password; it counts as verified, so the friend can join listening parties as soon as the account is set up. The friend opens the link to choose a passkey, or a password with an email address, and is signed in. The command runs the same use case as `POST /api/admin/users/guests` in the admin API, which only super admins may call.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:user:guest:create Cleo week"
```

With access to two libraries:

```bash
make exec cmd="php bin/console app:user:guest:create Cleo month --library=music --library=films"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `name` | Yes | The guest's display name |
| `expiry` | Yes | How long the account lasts: `day`, `week`, `month` or `never` |

## Options

| Option | Description |
|--------|-------------|
| `--library` | Public ID or slug of a library the guest may see; repeat it for more libraries |
| `--json` | Print the account and its link as the admin API's `data` payload, in JSON |

## Details

The account, its library access and its setup link are created in one transaction: when a library is not found, nothing is created and the command fails.

The setup link has the form `APP_URL/guest-setup#token=…`. It works once, for 24 hours. Opening it shows the guest's name without using it, so a chat app's link preview leaves it working. The friend then sets up a passkey, or a password with an email address. A password guest signs in with that address once they use the verification link sent to it; until then the address is held as pending. Either way the setup signs the friend in. To replace a lost or expired link, run [app:user:guest:link](app-user-guest-link.md).

When the expiry passes, a scheduled job disables the account within a minute and ends its sessions, as [app:user:disable](app-user-disable.md) does; [app:user:guest:expire](app-user-guest-expire.md) runs the same check on demand. Give the guest more time with [app:user:guest:extend](app-user-guest-extend.md). A guest account cannot host a listening party, and it cannot be given an admin role.

With `--json` the command prints the API's `data` object: `user`, the account as the user resource of the admin API (`publicId`, `name`, `email`, `emailVerifiedAt`, `roles`, `disabled`, `guest`, `guestExpiresAt`, `createdAt` and `updatedAt`), `setupUrl` and `setupLinkExpiresAt`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The account was created; the link is printed |
| 1 | A library was not found, or another error occurred; the message says why |
| 2 | The name is empty or the expiry is not `day`, `week`, `month` or `never` |

## Tips

- The setup link is a credential until it is used: send it to the friend only.
- Grant more libraries later with [app:library:member:grant](app-library-member-grant.md).
