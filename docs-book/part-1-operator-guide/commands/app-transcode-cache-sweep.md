# app:transcode:cache-sweep

Delete old transcode cache directories. Each video's segment directory and the audio renditions of each song or file of a book form one cache unit. The sweep deletes units that have been idle longer than the age limit, then evicts the units idle for longest until the cache fits the size budget. An install runs the same sweep every day; see [Schedule](#schedule).

## Quick start

Report what a sweep would delete, without deleting anything:

```bash
make exec cmd="php bin/console app:transcode:cache-sweep --dry-run"
```

Sweep with a 12-hour age limit and a 20 GB budget:

```bash
make exec cmd="php bin/console app:transcode:cache-sweep --ttl-hours=12 --max-gb=20"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--ttl-hours` | `24` | Delete a cache unit whose newest file is older than this many hours; audio renditions stay for at least 336 hours after their last use |
| `--max-gb` | `50` | Cache size budget in gigabytes; the units idle for longest beyond it are evicted |
| `--dry-run` | off | Report what would be deleted without deleting anything |
| `--active-window-seconds` | `4200` | A session updated, or a rendition written, within this many seconds protects its unit |

## Details

A unit is never deleted while it is in use: a video whose transcode job is still encoding or whose session was updated within the active window, or a track with an audio rendition encode that wrote within the window. A paused player renews its session once an hour when it signs its stream URL, so the default window of 70 minutes keeps a paused film's segments. The output lists the deleted units and the protected ones, with the cache size before and after the sweep and the space freed.

The age limit is checked first. If the cache is still over the budget afterwards, the remaining idle units are evicted, those idle for longest first, until it fits. A video's segments are idle since they were last written, and audio renditions since they were last delivered, because a book is heard over weeks. The server notes a delivery to the hour, as the access time of the file.

The sweep also deletes the files a stopped media worker left of a disc menu session that no worker can run again, Blu-ray scratch included, whatever their age, and reports them as `disc-menus/<session>`. A session that is still preparing or held by a live worker claim keeps its files, and the age limit and size budget never apply to them; their bytes count in the cache totals. Files of a session that the sweep cannot measure or remove stay where they are: the sweep logs each at `error`, goes on with the other units, and tries them again on its next run. The command lists them and exits with code 1; the scheduled job's result names the first five and counts the rest. The finished menu videos in `disc-menus/encodes` are not swept: the media worker keeps them under 1 GiB itself, as [Disc menus](../media/transcoding.md#disc-menus) describes.

It also fails each disc menu or title session whose media worker stopped renewing its lease, with the message the player's next read would give, and deletes the records of disc menu sessions that failed or closed more than a day ago, so the database keeps one day of ended menus and a session the sweep fails goes a day later. A session under a live worker's lease, or still preparing, stays at any age, and a dry run fails and deletes no session. When the sweep deleted any, the output and the scheduled job's result give their number.

## Schedule

An install schedules the sweep as the `messenger` job **Sweep the transcode cache**, every day at 04:30 UTC, with this command's default age limit, budget and active window. Change its time, pause it, or give it the parameters `ttlHours` and `maxGb` on the admin **Scheduler** page or with the [scheduler commands](app-scheduler-update.md). `maxGb` takes whole gigabytes, such as `{"maxGb": 20}`. The job's last result reports how many units it deleted and kept and how many bytes it freed.

The scheduler also accepts this console command as a `console` job, with the parameters `ttl-hours`, `max-gb` and `dry-run`. Prefer the `messenger` job: a console job needs a scheduled console reservation in the [worker manifest](../workers/background-work.md), and it prints one row for each deleted unit. Output over 10,000 bytes leaves the run's completion unknown, which pauses the schedule.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The sweep finished, or the dry-run report was shown |
| 1 | An error stopped the sweep, or the sweep could not measure or remove a disc menu session's files; the message says which |
