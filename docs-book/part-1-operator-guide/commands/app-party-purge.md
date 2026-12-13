# app:party:purge

Delete the watch parties and jams that ended 30 or more days ago outside a party room. A party's recap is readable for 30 days after the party ends; a scheduled job then deletes the party every day. A party room keeps its parties and their recaps until the room is deleted, so the purge leaves them. Run the command to apply the purge at once.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:party:purge"
```

## Details

The purge deletes each party with its queue, its participations, its invitations, its join requests, the bars that keep users out of it and its recorded events. Playlists saved from a party's recap belong to the users who saved them and stay. Running parties are never deleted, however long ago they started, and neither are the parties of a party room; deleting the room, as its owner or with [app:party:room:delete](app-party-room-delete.md), deletes them.

The command runs the purge in its own process and records the run in the job monitor; the message gives the job's ID. The purge deletes up to 100 parties per statement, oldest end first, and [app:monitor:job:cancel](app-monitor-job-cancel.md) stops it before its next batch. The command asks for no confirmation, because it deletes only what the scheduled job would delete.

## Schedule

An install schedules the purge as the `messenger` job **Purge ended parties**, every day at 04:45 UTC. Change its time or pause it on the admin **Scheduler** page or with the [scheduler commands](app-scheduler-update.md). The job's last result says how many parties it deleted. A paused purge keeps ended parties, but their recaps still close 30 days after the end.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The purge finished; the message says how many parties it deleted |
| 1 | An error stopped the purge, or the job was cancelled; the message says which |
