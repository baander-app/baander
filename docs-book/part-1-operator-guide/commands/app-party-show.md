# app:party:show

Show one watch party or jam, running or ended: its host, its party room, what it plays, its members and the transcode slots they hold. The command shows what `GET /api/admin/parties/{publicId}` returns in the admin API, a route only super admins reach.

## Quick start

```bash
make exec cmd="php bin/console app:party:show aB3dE5fG7hJ9kL1mN3pQr"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `party` | Yes | The party's public ID, as [app:party:list](app-party-list.md) prints it |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the party exactly as the API's `data` object, in JSON |

## Details

The command prints the party's public ID, kind, host, party room, current item, playback state (`playing`, `paused` or `stopped`), start and end times in ISO 8601 format, running time, members and their limit, and the transcode slots in use. The party room shows the room's name and public ID, or `-` for a party started outside a room and once its room is deleted. The end time of a party an administrator ended is followed by `by an administrator`; the command does not say which one. A table then lists each member with their display name, user public ID, role (`host` or `member`), state and the time they joined. The state is `following` while the member follows the party, `stepped_out` while they play on their own, and `away` once their following device stopped reporting.

A running party lists the members taking part. An ended party lists those it ended with; members who left or were removed before the end are not listed. The running time of an ended party runs from its start to its end.

Slots in use are counted as the **Transcode slots per party** limit (`party.max_transcode_slots`) counts them: one per member playback, however many quality tiers it encodes.

The command is read-only and takes no part in the party: the members see no change, and the reader does not join.

With `--json` the object carries the same fields, the room as `roomId` and `roomName`, the current item's public ID, media kind and media public ID, whether an administrator ended the party as `endedByAdministrator`, and the running time in seconds as `runningSeconds`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Party shown |
| 1 | No party has this public ID |
| 2 | The argument is not a public ID |
