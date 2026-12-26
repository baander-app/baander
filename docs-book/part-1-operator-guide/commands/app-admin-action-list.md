# app:admin-action:list

List the recorded [actions of administrators](../administration/user-management.md#administrator-actions), newest first, one page at a time: who ended a party, removed a member from one, deleted a party room, cleared a rate limiter, changed a member's setting or changed a person of the catalog. The command shows what `GET /api/admin/actions` returns in the admin API, which the **Administrator actions** tab of the admin security area reads.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:admin-action:list"
```

The next page:

```bash
make exec cmd="php bin/console app:admin-action:list --offset 50"
```

## Options

| Option | Description |
|--------|-------------|
| `--limit` | Actions per page, from 1 to 100; defaults to 50 |
| `--offset` | Actions to skip; defaults to 0 |
| `--json` | Print the actions exactly as the API's `data` array, in JSON |

## Details

The default table has one row per action:

| Column | Content |
|--------|---------|
| When | When the action was taken, in ISO 8601 format |
| Action | `party_ended`, `party_member_removed`, `party_room_deleted`, `rate_limiters_cleared`, `user_setting_changed` or `person_changed` |
| By | The administrator's name, `console` for a command, or `deleted account` |
| Affected user | The party's host, the removed user, the room's owner or the user whose setting changed; `-` when there is none or their account is deleted |
| Subject ID | The public ID of the party, party room or person, or `-`; the party, room or person may no longer exist |
| Details | JSON: whether the removed user was a member, the cleared limiters and those that failed, the setting's key with its old and new stored value, or the operation on the person |

Below the table the command prints which actions the page holds and the total, for example `Actions 1-50 of 120.` When the page is empty, it prints `No administrator actions are recorded.`

A record is kept for one year. An install schedules the deletion of older ones as the `messenger` job **Purge administrator actions**, every day at 05:00 UTC. The list leaves out records older than a year also while that job is paused.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The actions could not be read; the message says why |
| 2 | `--limit` or `--offset` is not an integer or is out of range |
