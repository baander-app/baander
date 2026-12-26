# app:party:member:remove

Remove a user from a watch party or jam as an administrator and keep them out of it. The command does what `DELETE /api/admin/parties/{publicId}/members/{userPublicId}` does in the admin API, a route only super admins reach, through the same use case. It needs no administrator account.

## Quick start

```bash
make exec cmd="php bin/console app:party:member:remove aB3dE5fG7hJ9kL1mN3pQr cD4eF6gH8jK0lM2nP4qRs"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:party:member:remove aB3dE5fG7hJ9kL1mN3pQr cD4eF6gH8jK0lM2nP4qRs --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `party` | Yes | The party's public ID, as [app:party:list](app-party-list.md) prints it |
| `user` | Yes | The user's public ID, as [app:party:show](app-party-show.md) prints it |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Remove the user without asking; required when no terminal is attached |
| `--json` | Print nothing on success, as the admin API answers `204 No Content`; the exit code reports the outcome |

## Details

On a terminal the command asks before it removes the user. Without a terminal and without `--force` it changes nothing and exits with code 2. `--json` does not stand in for `--force`.

The removal ends the member's participation, withdraws their invitation and stops their transcodes. It also bars them: they cannot join or ask to join the party again, and no host can invite them back. A host's invitation answers `409 Conflict` with the reason `party_invitee_removed_by_administrator`. Removing the host passes the host role on, as when a host leaves.

The web server tells the party within about a second. The removed user's connections get the `removed_by_administrator` notice and leave the party's room, and the remaining members get a leave event with the same reason. Neither names the administrator. A [record of the removal](../administration/user-management.md#administrator-actions), which super admins can read for a year, names the console.

Naming a user who takes no part in the party, such as one who left, withdraws their invitation and bars nobody, so they may still ask to join. The command then exits with code 0 as well.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The user takes no part in the party any more |
| 1 | No party or no user has the public ID, the operator declined, or another error occurred; the message says why |
| 2 | An argument is not a public ID, or no terminal is attached and `--force` was not given; nothing was changed |
