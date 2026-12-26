# Investigating logs

Open **Admin → Logs** to search the services in a Baander deployment together. The page requires a super administrator. The terminal commands have the same full-authority access as other administrative commands.

The source list includes container streams, application files, rotated files and admitted gzip or ZIP members. Select sources, enter a literal search, or filter by level, channel, correlation ID and time. The Channel selector lists the channels retained by the available agents. Select several to match any of them, or clear the selection to include all channels. Selections and date filters apply immediately; search and correlation-ID text apply after a short typing pause, or immediately with Enter. 

All time searches retained history without date bounds. Time-range shortcuts move with live follow; manual dates select Custom. 

Sources are grouped by service, with a count beside each group name. Unavailable sources sit in a collapsed group, and their retained records remain selectable. Expand Collection issues to see which source or collection host has a problem. The message list and SQL results have their own compact issue notices; expanded details scroll within a bounded area. 

Select a message to expand it below the list. The full message appears immediately; raw text, structured context and metadata are also available in that pane. Pause keeps the current view while collection continues; resume returns to current records. Older pages belong to the snapshot that started that search.

The registry is a separate system and is not included in this deployment's collection.

## Terminal use

Run the commands inside the installation's application container. The interactive viewer needs a terminal; piping its output produces a plain response instead.

```bash
php bin/console app:log:sources --json
php bin/console app:log:view
php bin/console app:log:view --plain --level ERROR --limit 50
php bin/console app:log:query 'SELECT level, count(*) FROM logs GROUP BY level' --json
```

Use `/` to search, `s` to select sources, `f` to filter levels, `c` to select comma-separated channels, `F` to toggle follow and `:` to enter SQL. `?` shows the controls. `q`, Ctrl-C and Ctrl-D exit and restore the terminal. The [viewer reference](../commands/app-log-view.md) lists every filter and key; [SQL commands](../commands/app-log-query.md) describe scriptable queries.

## Sources and collection

Generated preview and preset configurations install a `log-agent` service. It checks the captured Docker daemon identity and admits only the deployment's configured service labels. Web, worker, gateway, PostgreSQL, Redis and pooler streams are collected where those services are configured. Application file logs use retained service and worker-boot directories; removing a worker container does not remove its log directory.

The agent checks its sources once a second. Once it has read a file to its end, it opens the file again only after a change. A file or directory that has not changed for ten minutes is checked every ten seconds instead, so a record written to a file after a long silence can take that much longer to appear.

The agent reaches Docker only through the `docker-proxy` service, an nginx from the gateway image. The proxy alone mounts the daemon's socket; it joins no network, publishes no port and shares its own socket with the agent alone. It passes `GET` on `/info`, `/containers/json`, `/events`, `/containers/{id}/json` and `/containers/{id}/logs` and answers `403` to every other method and path, so the agent cannot create, start, change or execute in a container. Container inspect still returns each container's environment, `APP_SECRET` included, to the agent. The web container receives a query credential and the agent endpoint. Query and final-checkpoint credentials are separate. Worker retirement stops the worker, requests a bounded final collection checkpoint, then removes the container. A failed checkpoint leaves a collection-gap record. See the deployment wiring in [LogCollection](../../../packages/baander-deployment/src/Observability/LogCollection.php) and [worker containment](../../../src/Shared/Infrastructure/Worker/DockerWorkerContainment.php).

For a separately managed agent, `BAANDER_LOG_AGENT_CONFIG` contains trusted JSON or the path to its JSON file. The configuration names the node, index path, credential files, admitted file roots and Docker ownership groups. Docker collection also requires the expected daemon identity. In the application image, start the agent as the generated service does, `php -n -c /usr/local/etc/php/roles/log-agent.ini bin/log-agent.php`, with this configuration, and retain its writable index volume. The role ini holds the image's PHP configuration with OPcache off and, besides the extensions compiled into PHP, only sockets, Swoole and ZIP. The image build writes it, so a file added to `conf.d` later does not reach the agent. Mount source directories read-only. The [agent configuration](../../../src/Shared/Infrastructure/LogViewer/Agent/AgentConfiguration.php) and [generated service](../../../packages/baander-deployment/src/Observability/LogCollection.php) define the supported fields and mounts.

`BAANDER_LOG_NODES` configures the application's query endpoints as a JSON list of `id`, `url` and `tokenFile` values. Additional hosts require an agent, a mounted read credential and an HTTPS endpoint trusted by the application. Request parameters cannot supply an endpoint or filesystem path. The generated local endpoint uses the private Compose network; it is not published to the host. Ordinary restart and down operations retain log data.

## Coverage and retention

Read the coverage indicator before treating an empty result as evidence that nothing happened. A disconnected node, expired snapshot, source error or collection gap makes coverage incomplete. Docker log timestamps do not provide durable byte offsets: when rotation makes a replay boundary ambiguous, the collector retains uncertain records with replay metadata and reports the gap.

Production logs errors only, unless [`BAANDER_LOG_LEVEL`](health-and-metrics.md#log-level) lowers the level. Every preset service and worker container writes its output through Docker's `local` log driver, at most five files of 50 MB per container, and older output is gone from the daemon once it rotates out. The web server and each worker boot write their files under a directory of their own on the `logs` volume. Each preset `start` removes the boot directories whose newest file is more than 14 days old, keeping each service's two most recent, the current boot and the previous one, whatever their age.

The agent defaults to seven days of indexed records and a 1 GiB index budget. Original application files are not deleted by index pruning. The budget covers the index file, its write-ahead log and its shared-memory file. When less than a sixteenth of it is free, the agent deletes the oldest records in one block, about another sixteenth, and fills the space again before it deletes the next. The file keeps the freed space, so a full index stays close to its budget on disk. An active reader postpones the deletion: collection goes on in the space that is left, and once the budget is full it reports the storage failure rather than allowing the index to grow without a bound. After the budget is lowered, the index file shrinks by about 16 MiB a second. Retention and physical-storage enforcement are implemented by [LogIndex](../../../src/Shared/Infrastructure/LogViewer/LogIndex.php).

A source stays in the source list after its container or file is gone, for as long as the index holds records of it. Once retention has deleted those records and the retention period has passed since the agent last collected from the source, the agent removes the source from the list.

On hosts with 8 GiB of memory or more, the agent writes new records first to an in-memory tier with a 500 MB budget, counted in the pages the records use. When its records pass seven eighths of the budget, the agent starts to move the earliest arrivals to the index, one block a second, until three quarters of the budget remain. The tier refuses new records only once they fill the whole budget, which takes records that arrive faster than the blocks leave; a refused source resumes from its checkpoint once there is room. While the index is over its own budget, nothing moves: the tier fills, then refuses new records, and collection pauses. Once reclamation brings the index back within its budget, the move goes on and each source resumes from its checkpoint. A retiring container's final collection may write up to 64 MiB past the budget; a retirement that needs more is reported as a collection gap. A source's checkpoint reaches the index only together with the records it covers, so a restarted agent reads again every record that was still in memory, up to the 500 MB. It resumes a container at the timestamp of the container's last record on the index and collects the records at that timestamp once more, marked as replays. A container whose Docker log rotated while the agent was stopped reports a missing replay boundary.

Records that a restarted agent could not read again do not wait for their turn. A container's Docker log is deleted with the container, so an agent that is asked to stop first moves the records of every container, and those of files that are gone, to the index, for at most 25 seconds; its service has a stop grace period of 35 seconds. The records of a retired container move in the cycle after its final collection, and those of any other container or file that is gone move with the next sweep. An agent that is killed before it has moved them loses the records that only memory held, and reports a collection gap for each container that is gone when it starts again.

Reading a full tier again can take more than ten minutes. The agent goes on answering searches and the final collections of retiring workers in that time, but a search can miss records that it has not read again yet.

Log files can hold more unread history than the agent can keep, for example after it was stopped for days. Before it reads, the agent then skips the oldest part, which it would index only to delete it again. It keeps the newest records of all files together, up to a quarter of the budgets of the index and the in-memory tier: 256 MiB of log files with the default index alone, 381 MiB with the tier. That is more than both can hold, because a byte of a log file takes more than four bytes of storage, and eight to fourteen in ordinary records. The agent collects a skipped file from its last record on, and it reads or skips an archive member as a whole. Each source concerned reports a collection gap that names the amount, such as "Unread history exceeded log storage; skipped its oldest 2.9 GiB." The files still hold the skipped records. A retiring container's final collection skips nothing.

A correlation ID from the `X-Baander-Correlation-ID` header longer than 512 bytes, or with a control character, is replaced by a generated one, and the request URL and referrer a record carries are cut to 2,048 bytes. A retained record is limited to 256 KiB and carries truncation metadata. Archive import permits at most 1,000 ZIP members and 256 MiB of expanded data per archive. The reader rejects nested or encrypted archives, unsafe members and corrupt streams; concatenated gzip members are not supported. These failures remain source errors. Admission and expansion limits are enforced by [ArchiveReader](../../../src/Shared/Infrastructure/LogViewer/ArchiveReader.php).

## SQL snapshots

The `logs` table contains the selected normalized records. Columns include `timestamp`, `level`, `channel`, `message`, `raw`, `source_id`, `correlation_id`, `node`, `service`, `stream`, `context` and `extra`; structured fields are JSON text. Filters select the input before SQL runs. CTEs, aggregation, joins and window functions are supported.

SQL reads a private snapshot, limited to 100,000 records or 64 MiB. It refuses incomplete input unless **Allow partial** or `--allow-partial` is selected. Every result retains its coverage information. A query can return at most 1,000 rows and 4 MiB, and its child process has a five-second execution deadline. Reaching a result limit is visible. Writes, attachments, extension loading and filesystem/network functions are rejected. The query does not open application databases. See [SQL execution](../../../src/Shared/Infrastructure/LogViewer/Sql/SqlQueryRunner.php) and [statement authorization](../../../src/Shared/Infrastructure/LogViewer/Sql/SnapshotQueryEngine.php).

## Troubleshooting

An unavailable node remains in the source inventory. Check its agent process, configured endpoint, TLS trust and mounted query credential. An empty node configuration has no sources to search. A rejected cursor requires a new search because its filters changed, retained history expired or the agent restarted.

For a file that has just received a multiline message, collection waits for its next record or a short period without further writes. A later continuation remains available as a linked fragment. Signed `sig`, `token` and `ticket` URL values are redacted in retained records, and both viewers render log content as text. See [normalization](../../../src/Shared/Infrastructure/LogViewer/LogNormalizer.php) and [collection](../../../src/Shared/Infrastructure/LogViewer/Agent/Collector.php).
