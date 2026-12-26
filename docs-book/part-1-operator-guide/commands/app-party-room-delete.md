# app:party:room:delete

Delete a party room as an administrator, whoever owns it. The command does what `DELETE /api/admin/party-rooms/{publicId}` does in the admin API, a route only super admins reach, through the same use case. It needs no administrator account.

## Quick start

```bash
make exec cmd="php bin/console app:party:room:delete aB3dE5fG7hJ9kL1mN3pQr"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:party:room:delete aB3dE5fG7hJ9kL1mN3pQr --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `room` | Yes | The room's public ID, as [app:party:room:list](app-party-room-list.md) prints it |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Delete the room without asking; required when no terminal is attached |
| `--json` | Print nothing on success, as the admin API answers `204 No Content`; the exit code reports the outcome |

## Details

On a terminal the command asks before it deletes the room. Without a terminal and without `--force` it changes nothing and exits with code 2. `--json` does not stand in for `--force`.

The deletion is the one the room's owner makes: the room goes with the list of people it remembers and with its ended parties, so their recaps go too. A party running in the room plays on without it, and the [daily purge](app-party-purge.md) deletes that party 30 days after it ends. The room's link then answers `404 Not Found`. The owner is not told; the server log records the deletion with the actor `cli` at the [log level](../operations/health-and-metrics.md#log-level) `notice`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The room is deleted |
| 1 | No party room has this public ID, the operator declined, or another error occurred; the message says why |
| 2 | The argument is not a public ID, or no terminal is attached and `--force` was not given; nothing was changed |
