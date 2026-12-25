# app:subsonic:password

Set or clear the one Subsonic password of an account, which all of its Subsonic clients can share. Members do not need it: they make an [app key](../media/subsonic-api.md#sign-a-client-in-with-an-app-key) for each client in their own settings. Clients using the Subsonic API authenticate with the account's email address as the username and this password (`u`, `s`, `t`, or `p`). The password is separate from the account login password and is stored encrypted with the installation's `AUTH_TOTP_ENCRYPTION_KEY`.

## Quick start

Run from the installed-instance host shell with the `dc` function from
[Installation](../getting-started/installation.md#command-context). Password files in these
examples are protected files on that host. Use `-T` for redirected input.

Set the password, prompting without echo:

```bash
dc exec web php bin/console app:subsonic:password alice@baander.app
```

Set it from a protected file:

```bash
dc exec -T web php bin/console app:subsonic:password alice@baander.app --password < /secure/baander-subsonic-password
```

Clear it, revoking future Subsonic API authentication for that account:

```bash
dc exec -T web php bin/console app:subsonic:password alice@baander.app --clear
```

A turnkey installation runs the command in its deployment project:

```bash
docker compose -p baander exec -T web php bin/console app:subsonic:password alice@baander.app --password < /secure/baander-subsonic-password
```

## Arguments and options

| Argument / option | Required | Description |
|-------------------|----------|-------------|
| `user` | Yes | Account email address or public ID |
| `--password` | No | Read the password from stdin instead of prompting |
| `--clear` | No | Remove the account's Subsonic password |

## What it changes

- The password must be 8 to 255 characters.
- Setting a password replaces any previous Subsonic password for that account; the account login password, sessions, passkeys and app keys are unchanged.
- Clearing it prevents further Subsonic `s`/`t` token authentication and Subsonic-password `p` authentication. The account's app keys keep working. Legacy requests using the account login password still authenticate until the account password changes or the command is combined with another account change.
- The command reads the account by email address or public ID. Use `dc exec -T web` when redirecting a file so Compose does not allocate a terminal.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Password set or cleared (clearing with none set succeeds and reports that none was set) |
| 1 | The user was not found, or another error occurred; the message says why |
| 2 | No password was given, both options were given together, or the password is not 8 to 255 characters; nothing was changed |
