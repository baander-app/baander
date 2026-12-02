# app:transcode:job:cleanup

End the transcode sessions whose client has gone, then remove the transcode jobs that no session uses any more, together with their transcoded output. The command does what `POST /api/transcode/jobs/cleanup` does in the admin API.

## Quick start

```bash
make exec cmd="php bin/console app:transcode:job:cleanup"
```

Print the result as JSON, for a script:

```bash
make exec cmd="php bin/console app:transcode:job:cleanup --json"
```

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print only the result, as the admin API's `data` payload, in JSON |

## Details

A transcode job holds the segments of one video at one quality tier. A job stays after its last session ends. The command finds each pending or in-progress job without a session, deletes its output directory and then the job itself, and prints what it did, such as `Expired 2 stale transcode sessions and removed 3 orphaned transcode jobs.`

A client that closes without cancelling leaves its session behind, and the session keeps its job: the worker holds the encode at the lead throttle and keeps its transcode slot. The command first expires each stale session. A session is stale when no playback report and no stream signing has touched it for 24 hours, the longest lifetime of a signed stream URL, or, while its presentation is not finished, when the browser tab that requested it has held no playback registration for a minute. A finished presentation holds no encode, so its session stays after its tab leaves, until 24 hours pass without a sign of life. A running tab renews its registration every 10 seconds, and a paused player renews its stream URL, so neither expires. A tab the browser suspends, such as on a sleeping laptop, stops renewing; when it wakes, its player starts a new session at the same position. Expiry cancels the encode, ends the session and releases the job. A new start can end such a session sooner, releasing its job the same way: a start past its account's session limit after two minutes without a sign of life, and a start that finds no video slot free after 70 minutes. See [Video sessions per user](../media/transcoding.md#video-sessions-per-user).

A job whose worker has not yet stopped the cancelled encode stays for the next run, so a job released by expiry is usually removed one run later. The worker stops within seconds.

The command runs the same use case as the API's cleanup endpoint. An install schedules it as the `messenger` job **Clean up transcode jobs**, at the start of every hour, and schedules **Expire stale transcode sessions** every minute, which ends stale sessions and removes no job. Change either on the admin **Scheduler** page or with the [scheduler commands](app-scheduler-create.md). A job whose output directory is still retained stays for a later run. A job whose output or record cannot be deleted is logged with its id and also stays; the run removes every other job and then exits 1. After a job is removed, a later session for the same video and tier transcodes it again.

The command asks for no confirmation: it ends only sessions no client can still be playing, and removes only output that no session uses and that a new session can rebuild.

With `--json` the command prints only `{"expired": 2, "cleaned": 3}`, the API's `data` object with the number of sessions expired and jobs removed.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Cleanup finished, possibly with nothing to remove |
| 1 | The jobs could not be read, or at least one could not be removed; the message gives the removed and failed counts and the log names each job |

The API endpoint reports the same outcome: a run that could not remove every job answers 503 with the same message and the `expired`, `cleaned` and `failed` counts in the error's details.
