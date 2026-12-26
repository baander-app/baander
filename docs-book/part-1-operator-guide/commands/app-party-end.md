# app:party:end

End a watch party or jam as an administrator, whoever hosts it. The command does what `DELETE /api/admin/parties/{publicId}` does in the admin API, a route only super admins reach, through the same use case. It needs no administrator account.

## Quick start

```bash
make exec cmd="php bin/console app:party:end aB3dE5fG7hJ9kL1mN3pQr"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:party:end aB3dE5fG7hJ9kL1mN3pQr --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `party` | Yes | The party's public ID, as [app:party:list](app-party-list.md) prints it |

## Options

| Option | Description |
|--------|-------------|
| `--force` | End the party without asking; required when no terminal is attached |
| `--json` | Print nothing on success, as the admin API answers `204 No Content`; the exit code reports the outcome |

## Details

On a terminal the command asks before it ends the party. Without a terminal and without `--force` it changes nothing and exits with code 2. `--json` does not stand in for `--force`.

The party ends as when its host ends it: every member's participation ends, their transcodes stop, and each member may read the party's recap afterwards. The party also records that an administrator ended it. The web server tells the members within about a second: each connected member gets the `party_ended_by_administrator` notice instead of the `party_ended` a host's end sends, and the party's room closes. The party's link preview and [app:party:show](app-party-show.md) show that an administrator ended it. Neither the notice nor the preview names the administrator. A [record of the end](../administration/user-management.md#administrator-actions), which super admins can read for a year, names the console.

Ending a party that has already ended changes nothing and exits with code 0. An ended party cannot be started again.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The party has ended, or had ended already |
| 1 | No party has this public ID, the operator declined, or another error occurred; the message says why |
| 2 | The argument is not a public ID, or no terminal is attached and `--force` was not given; nothing was changed |
