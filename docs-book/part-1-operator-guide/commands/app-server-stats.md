# app:server:stats

Show the memory, process and coroutine figures of every worker of the running web server, together with the Redis and database figures they share. The command shows what `GET /api/debug/stats` returns in the admin API and what the admin Server Diagnostics page displays. Both read the workers through the server's control socket.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:server:stats"
```

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the data as the admin API returns it, in JSON |

## Details

Run the command in the web container: it talks to the web server running there. The first table has one row per HTTP worker:

| Column | Content |
|--------|---------|
| Worker | The Swoole worker ID |
| PID | The worker's process ID |
| Requests | Requests the worker has received since it started |
| Memory (MB) | Memory in use by PHP |
| Peak (MB) | Highest memory in use by PHP since the worker started |
| Real (MB), Real peak (MB) | Memory allocated from the system, now and at its peak |
| Coroutines | Coroutines running in the worker |
| Coroutine peak | Most coroutines the worker has run at once |

The Requests column counts HTTP requests and reads over the control socket alike. Each run of this command is one such read, so the worker that accepted it shows one more request in the next run.

The Redis section shows whether Redis answers, its key count, connected clients and memory. It is read once, not per worker.

The Database section shows what PostgreSQL has counted for Baander's database. It is also read once:

| Row | Content |
|-----|---------|
| Deadlocks | Deadlocks PostgreSQL has ended. In a deadlock, two transactions each wait for a lock the other holds, and PostgreSQL ends one of them with an error |
| Transactions | Commits and rollbacks |
| Counting since | When the counters were last reset, or `no reset recorded`: they were never reset, or PostgreSQL started them again from zero after a crash |

When Redis or the database does not answer, its section shows `Disconnected` with the error. The other sections are still printed, and the exit code stays the same.

A worker that does not answer within two seconds is named on stderr, as is a worker whose figures could not be read. The other workers' rows are still printed, and the command exits with code 1.

With `--json`, stdout holds only the `data` object of the API response: `workers`, `missing_workers`, `worker_errors`, `redis` and `database`.

When no web server runs in the container, the command prints `no web server is running in this container` and exits with code 1.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Every worker answered and the figures were printed |
| 1 | No web server is running, a worker did not answer or failed, or the server could not be reached; the message says why |
