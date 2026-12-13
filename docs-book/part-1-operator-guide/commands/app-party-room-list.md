# app:party:room:list

List the party rooms, the oldest first, with their owners and the parties running in them. A party room is a named room with a permanent link, in which its owner starts watch parties and jams one after another. The command shows what `GET /api/admin/party-rooms` returns in the admin API, a route only super admins reach.

## Quick start

```bash
make exec cmd="php bin/console app:party:room:list"
```

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the rooms exactly as the API's `data` array, in JSON |

## Details

The default table has one row per room:

| Column | Content |
|--------|---------|
| Room | The room's public ID, which [app:party:room:delete](app-party-room-delete.md) takes |
| Name | The name the owner gave the room |
| Owner | The owner's display name and user public ID |
| Running party | The public ID of the party running in the room, which [app:party:show](app-party-show.md) takes, or `-` while the room waits for its next party |
| Created | When the owner opened the room |

The command is read-only. When no room exists it prints `No party room exists.`

With `--json` each room also carries the time of its last rename.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The rooms could not be read; the message says why |
