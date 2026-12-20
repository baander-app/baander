# app:download:purge

Remove the server's copies of offline downloads that their devices no longer need. A scheduled job runs the same purge every 15 minutes; run the command to apply it at once. Files already on a device stay there.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:download:purge"
```

## Details

A device confirms that it fetched a download's file. The server keeps its copy for the grace period, the setting `download.grace_hours` (24 by default), so the device can fetch it again if the transfer was lost. Once the grace period ends, the purge removes the file and the download becomes `expired`. A prepared file that no device fetched within `download.unfetched_days` (30 by default), or whose video was deleted, is removed too, and its download becomes `released`.

The purge also removes:

- the files and work of cancelled, failed, released and expired downloads, once no worker holds them;
- the sample files of size estimates that ended a minute or more ago;
- the source indexes that the estimates and conversions read, 30 days after their last change;
- the directories in the download storage that belong to no download or estimate and have not changed for an hour.

A failed download loses the encoded parts it kept, so a retry after the purge starts its conversion again. The storage the purge frees admits the downloads waiting for storage, oldest first. An Original whose checksum no worker took up for 15 minutes is queued again.

The command runs the purge in its own process and records the run in the job monitor; the message gives the job's ID and what the run removed. The purge changes up to 100 downloads per statement, skipping any that another request holds at that moment; the next run takes them. [app:monitor:job:cancel](app-monitor-job-cancel.md) stops it before its next batch. The command asks for no confirmation, because it removes only what the scheduled job would remove.

## Schedule

An install schedules the purge as the `messenger` job **Purge downloads**, every 15 minutes. Change its time or pause it on the admin **Scheduler** page or with the [scheduler commands](app-scheduler-update.md). A paused purge keeps every file, so the download storage fills until downloads wait for storage.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The purge finished; the message says what it removed |
| 1 | An error stopped the purge, or the job was cancelled; the message says which |
