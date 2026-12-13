# app:party:list

List the running watch parties and jams, the oldest first, with their hosts, their party rooms, what they play, their members, how long they have run and the transcode slots their members hold. The command shows what `GET /api/admin/parties` returns in the admin API, a route only super admins reach.

## Quick start

```bash
make exec cmd="php bin/console app:party:list"
```

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the parties exactly as the API's `data` array, in JSON |

## Details

The default table has one row per party:

| Column | Content |
|--------|---------|
| Party | The party's public ID, which [app:party:show](app-party-show.md), [app:party:end](app-party-end.md) and [app:party:member:remove](app-party-member-remove.md) take |
| Kind | `watch_party` or `jam` |
| Host | The host's display name, or `-` while nobody hosts the party |
| Room | The name of the [party room](app-party-room-list.md) the party runs in, or `-` for a party outside a room |
| Playing | The current item's title, with its artist or series after a dash, as the item recorded them when it was added; `-` without a current item |
| Members | The members taking part and the party's member limit, such as `3 of 10` |
| Running | Hours, minutes and seconds since the party started |
| Slots in use | The member playbacks that hold one of the party's transcode slots |

Slots in use are counted as the **Transcode slots per party** limit (`party.max_transcode_slots`) counts them: one per member playback, however many quality tiers it encodes. Music and direct play hold none. A party ended by its host, an administrator or the absence of its members is not listed; [app:party:show](app-party-show.md) still shows it.

The command is read-only and takes no part in any party: the members see no change, and the reader does not join. When no party runs it prints `No party is running.`

With `--json` each party also carries its members, its playback state, its start time and the exact running time in seconds, as [app:party:show](app-party-show.md) describes.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The parties could not be read; the message says why |
