# Commands

Bånder ships console commands for users, libraries, catalog records, metadata,
background jobs and the server. Application console commands run inside the
application container; worker deployment uses a separate host entrypoint.

For an installed instance, use the host shell and `dc` function established in
[Install](../getting-started/installation.md#command-context):

```bash
dc exec web php bin/console app:user:create --help
```

Most reference pages show development examples in the form
`make exec cmd="php bin/console …"`. Those run against the checkout's preview, not
an installed instance. On an installed instance, run the same console arguments
with `dc exec web php bin/console …`, and read
[Which installation a command targets](../getting-started/understanding-baander.md#which-installation-a-command-targets)
before changing targets. A plain `php bin/console …` example assumes a shell inside
the application container, in its application directory. Paths a console command
takes are container paths.

## Intro analysis

| Command | Description |
|---------|-------------|
| [app:episode:intro:set](app-episode-intro-set.md) | Correct an episode edition or mark it as having no intro |
| [app:library:intro](app-library-intro.md) | Read or change a TV library's analysis switch |
| [app:season:intro:analyze](app-season-intro-analyze.md) | Analyze a season inline or queue it |
| [app:season:intro:show](app-season-intro-show.md) | Inspect episode editions and their intro decisions |

## Worker deployment

Application console commands run inside `web`. The control and execution worker pair is provisioned and operated from the host, by the deployment preset through `deploy/preset/deploy.sh` or by the worker controller in the operator image. [Worker Deployment](../workers/worker-deployment.md) explains how the pair works, the version 9 manifest and credentials format, and the host lifecycle commands; [Background Work](../workers/background-work.md) covers queue flow, observation and recovery.

## Auth & Users

| Command | Description |
|---------|-------------|
| [app:admin-action:list](app-admin-action-list.md) | List the recorded actions of administrators, newest first |
| [app:auth:rotate-secrets](app-auth-rotate-secrets.md) | Stage a replacement access token signing key and invalidate grants during offline cutover |
| [app:auth:setup-clients](app-auth-setup-clients.md) | Create the first-party OAuth client that password and passkey login issue tokens to, and the TV device client |
| [app:login-block:delete](app-login-block-delete.md) | Remove one login block, or every block with `--all` |
| [app:login-block:list](app-login-block-list.md) | List the login honeypot's blocks, newest first |
| [app:oauth:client:create](app-oauth-client-create.md) | Register a device, public or confidential OAuth client |
| [app:oauth:client:list](app-oauth-client-list.md) | List OAuth clients other than personal access clients |
| [app:oauth:client:purge-revoked](app-oauth-client-purge-revoked.md) | Delete revoked personal access clients and the tokens issued to them |
| [app:oauth:client:replace-keys](app-oauth-client-replace-keys.md) | Replace the public keys of an OAuth client that authenticates with `private_key_jwt` |
| [app:oauth:client:revoke](app-oauth-client-revoke.md) | Revoke an OAuth client and every token issued to it |
| [app:oauth:client:rotate-secret](app-oauth-client-rotate-secret.md) | Give an OAuth client that authenticates with a secret a new one |
| [app:oauth:generate-keys](app-oauth-generate-keys.md) | Create the access token signing key of the configured mode: an HMAC secret or an RSA key pair |
| [app:oauth:purge-codes](app-oauth-purge-codes.md) | Delete authorization codes, device codes and pushed authorization requests that expired more than an hour ago |
| [app:subsonic:password](app-subsonic-password.md) | Set or clear an account's password for the Subsonic-compatible API |
| [app:user:change-email](app-user-change-email.md) | Change a user's email address; the new address counts as verified |
| [app:user:create](app-user-create.md) | Create a new user account |
| [app:user:delete](app-user-delete.md) | Delete a user account |
| [app:user:deletion:finish](app-user-deletion-finish.md) | Go on with the deletion of accounts that broke off |
| [app:user:disable](app-user-disable.md) | Disable a user account and end their sessions |
| [app:user:enable](app-user-enable.md) | Enable a previously disabled user account |
| [app:user:guest:create](app-user-guest-create.md) | Create a guest account and print its setup link |
| [app:user:guest:expire](app-user-guest-expire.md) | Disable the guest accounts whose expiry has passed |
| [app:user:guest:extend](app-user-guest-extend.md) | Give a guest account more time, or remove its expiry |
| [app:user:guest:link](app-user-guest-link.md) | Issue a new setup link for a guest account, replacing its sign-in |
| [app:user:list](app-user-list.md) | List users, newest first |
| [app:user:mark-email-verified](app-user-mark-email-verified.md) | Mark a user's email address verified |
| [app:user:rename](app-user-rename.md) | Change a user's display name |
| [app:user:reset-password](app-user-reset-password.md) | Set a new password for a user and sign them out everywhere |
| [app:user:reset-totp](app-user-reset-totp.md) | Turn off a user's TOTP and sign them out everywhere |
| [app:user:roles](app-user-roles.md) | Replace a user's roles |
| [app:user:setting](app-user-setting.md) | Show, set or reset a user's setting, such as their email language |

## Server Settings

| Command | Description |
|---------|-------------|
| [app:settings:definitions](app-settings-definitions.md) | List the definition of every setting, server-wide and per-user |
| [app:settings:get](app-settings.md#appsettingsget) | Show a server setting: its value, default and stored value |
| [app:settings:list](app-settings.md#appsettingslist) | List every server setting with its value, default and enforcement |
| [app:settings:reset](app-settings.md#appsettingsreset) | Reset a server setting to its default |
| [app:settings:set](app-settings.md#appsettingsset) | Set a server setting |

## Libraries & Catalog

| Command | Description |
|---------|-------------|
| [app:album:cover:remove](app-album-cover-remove.md) | Remove an album cover and delete its image files |
| [app:album:cover:set](app-album-cover-set.md) | Set or replace an album cover from an image file in the container |
| [app:album:delete](app-album-delete.md) | Delete an album and every song on it, optionally with the audio files |
| [app:album:duplicates](app-album-duplicates.md) | List the groups of albums in a library that look like duplicates |
| [app:album:extract-covers](app-album-extract-covers.md) | Queue embedded cover art extraction for every album without a cover |
| [app:album:merge](app-album-merge.md) | Merge a source album into a target album and delete the source |
| [app:album:update](app-album-update.md) | Change an album's metadata, or lock and unlock its fields |
| [app:artist:album:add](app-artist-album-add.md) | Credit an artist on an album with a role |
| [app:artist:album:remove](app-artist-album-remove.md) | Remove every one of an artist's credits on an album |
| [app:artist:album:role](app-artist-album-role.md) | Change the role of an artist's credit on an album |
| [app:artist:cover:remove](app-artist-cover-remove.md) | Remove an artist cover and delete its image files |
| [app:artist:cover:set](app-artist-cover-set.md) | Set or replace an artist cover from an image file in the container |
| [app:artist:create](app-artist-create.md) | Create an artist, such as a performer to credit by hand |
| [app:artist:delete](app-artist-delete.md) | Delete an artist, its credits, favorites, recommendations and cover image |
| [app:artist:song:add](app-artist-song-add.md) | Credit an artist on a song with a role |
| [app:artist:song:remove](app-artist-song-remove.md) | Remove every one of an artist's credits on a song |
| [app:artist:song:role](app-artist-song-role.md) | Change the role of an artist's credit on a song |
| [app:artist:update](app-artist-update.md) | Change an artist's metadata, or lock and unlock its fields |
| [app:person:manage](app-person-manage.md) | Correct Person profiles and reconcile provider identities |
| [app:audiobook:correct](app-audiobook-correct.md) | Correct the title, people, series, year or description of an audiobook for good |
| [app:audiobook:cover:set](app-audiobook-cover-set.md) | Choose the cover of an audiobook from an image file in the container |
| [app:audiobook:join](app-audiobook-join.md) | Join two audiobooks that are one |
| [app:audiobook:list](app-audiobook-list.md) | List audiobooks, or show one with its files |
| [app:audiobook:review](app-audiobook-review.md) | List audio files that cannot be played, and audiobooks whose author nothing names |
| [app:audiobook:split](app-audiobook-split.md) | Make some files of an audiobook a book of their own |
| [app:book:correct](app-book-correct.md) | Correct the title, the authors or the series of a book for good |
| [app:book:join](app-book-join.md) | Join two books that are one, with their files, places and marks |
| [app:book:list](app-book-list.md) | List books, or show one with its files |
| [app:book:review](app-book-review.md) | List books that cannot be opened, that have no author, or that are one edition with different texts |
| [app:book:separate](app-book-separate.md) | Make a file of a book a book of its own |
| [app:podcast:cover:set](app-podcast-cover-set.md) | Choose the cover of a podcast show from an image file in the container |
| [app:podcast:episode:correct](app-podcast-episode-correct.md) | Correct the title, date, season, number or description of a podcast episode for good |
| [app:podcast:list](app-podcast-list.md) | List podcast shows, the episodes of one show, or show one episode |
| [app:podcast:review](app-podcast-review.md) | List podcast episodes that cannot be played, and those whose date only the time of their file tells |
| [app:podcast:show](app-podcast-show.md) | Show one podcast show, and how reading its feed goes |
| [app:podcast:show:correct](app-podcast-show-correct.md) | Correct the title, author or description of a podcast show for good |
| [app:genre:album:add](app-genre-album-add.md) | Assign a genre to an album |
| [app:genre:album:remove](app-genre-album-remove.md) | Remove a genre from an album |
| [app:genre:create](app-genre-create.md) | Create a genre, optionally below a parent genre |
| [app:genre:delete](app-genre-delete.md) | Delete a genre; its child genres become root genres |
| [app:genre:list](app-genre-list.md) | List every genre, or show the genre hierarchy with `--tree` |
| [app:genre:song:add](app-genre-song-add.md) | Assign a genre to a song |
| [app:genre:song:remove](app-genre-song-remove.md) | Remove a genre from a song |
| [app:genre:update](app-genre-update.md) | Rename a genre, change its slug or MusicBrainz ID, or move it below another parent |
| [app:library:create](app-library-create.md) | Register a new media library |
| [app:library:delete](app-library-delete.md) | Delete a media library |
| [app:library:list](app-library-list.md) | List every media library |
| [app:library:member:grant](app-library-member-grant.md) | Let a user see a library |
| [app:library:member:list](app-library-member-list.md) | List every library with whether a user may see it |
| [app:library:member:revoke](app-library-member-revoke.md) | Stop a user seeing a library |
| [app:library:scan](app-library-scan.md) | Scan a media library, or every library, in this process |
| [app:library:show](app-library-show.md) | Show one media library |
| [app:library:stats](app-library-stats.md) | Show the content counts of one media library |
| [app:library:update](app-library-update.md) | Rename a media library or change its sort order |
| [app:library:validate-path](app-library-validate-path.md) | Check that a directory can serve as a media library |
| [app:movie:artwork:remove](app-movie-artwork-remove.md) | Remove a movie poster or backdrop and delete its uploaded image files |
| [app:movie:artwork:set](app-movie-artwork-set.md) | Set or replace a movie poster or backdrop from an image file in the container |
| [app:movie:delete](app-movie-delete.md) | Delete a movie and its unlinked video records |
| [app:movie:update](app-movie-update.md) | Change a movie's metadata |
| [app:reading:issue:correct](app-reading-issue-correct.md) | Correct the date, week, number, year or name of an issue for good |
| [app:reading:issue:join](app-reading-issue-join.md) | Join two issues that are one, with their files, reading positions and bookmarks |
| [app:reading:issue:move](app-reading-issue-move.md) | Move an issue to another title of its library for good |
| [app:reading:issue:separate](app-reading-issue-separate.md) | Make a file of an issue an issue of its own |
| [app:reading:list](app-reading-list.md) | List publications, the issues of one, or the files of one issue |
| [app:reading:publication:rename](app-reading-publication-rename.md) | Rename a publication, or set the direction it is read in or its language, for good |
| [app:reading:recognize](app-reading-recognize.md) | Have the workers recognize the words of scanned pages, and show how many issues wait |
| [app:reading:review](app-reading-review.md) | List PDF files and comics that cannot be read, or whose name does not say which issue they hold |
| [app:song:delete](app-song-delete.md) | Delete a song, optionally with its audio file |
| [app:song:update](app-song-update.md) | Change a song's metadata, or lock and unlock its fields |
| [app:video:match:apply](app-video-match-apply.md) | Apply an explicit series or movie provider match |
| [app:video:match:assign](app-video-match-assign.md) | Assign a video file to episodes or an extra kind |
| [app:video:match:order](app-video-match-order.md) | Select an offered episode ordering |
| [app:video:match:rematch](app-video-match-rematch.md) | Preview or queue a library rematch |
| [app:video:match:reviews](app-video-match-reviews.md) | Read video match reviews and provider pauses |
| [app:video:match:search](app-video-match-search.md) | Search video metadata providers or list ordering and assignment choices |
| [app:video:providers:order](app-video-providers-order.md) | Read or replace the metadata provider order of a TV or movie library |
| [app:watch-files](app-watch-files.md) | Watch directories for filesystem changes |

## Media & Lyrics

| Command | Description |
|---------|-------------|
| [app:image:prune-missing](app-image-prune-missing.md) | Delete image records whose files no longer exist in storage |
| [app:image:stats](app-image-stats.md) | Show how many images are stored and how much space they use, by type |
| [app:lyrics:apply](app-lyrics-apply.md) | Store an LRCLIB search result as the lyrics of a song that has none |
| [app:lyrics:coverage](app-lyrics-coverage.md) | Show how many tracks have lyrics, and the lyrics by source |
| [app:lyrics:fetch](app-lyrics-fetch.md) | Queue a lyrics fetch from LRCLIB for songs without lyrics |
| [app:lyrics:search](app-lyrics-search.md) | Search LRCLIB for lyrics and list the results with their IDs |
| [app:lyrics:status](app-lyrics-status.md) | Show the lyrics fetch jobs of the past 7 days, how many finished or failed, and what the latest bulk fetch run skipped and found |
| [app:song:lyrics:fetch](app-song-lyrics-fetch.md) | Fetch the lyrics of one song from LRCLIB and store them |

## Metadata

| Command | Description |
|---------|-------------|
| [app:metadata:file:extract](app-metadata-file-extract.md) | Read the tags embedded in a media file on the server |
| [app:metadata:file:match](app-metadata-file-match.md) | Rank candidate records by how well they fit the tags of a media file on the server |
| [app:metadata:match:apply](app-metadata-match-apply.md) | Apply a MusicBrainz candidate to an album, song or artist: the rows ticked by default, or the ones a selection names |
| [app:metadata:match:compare](app-metadata-match-compare.md) | Compare an album, song or artist with a MusicBrainz candidate: what a match would set, row by row |
| [app:metadata:match:reviews](app-metadata-match-reviews.md) | List the albums that need a MusicBrainz match review, the most recently checked first |
| [app:metadata:match:search](app-metadata-match-search.md) | List the MusicBrainz candidates for an album, song or artist, best first |
| [app:metadata:provider:set](app-metadata-provider-set.md) | Switch a metadata provider on or off for the server |
| [app:metadata:providers](app-metadata-providers.md) | List metadata providers, their enabled state, credential status and attribution |
| [app:metadata:status](app-metadata-status.md) | Show track coverage, the last sync and the sync jobs by type |
| [app:metadata:sync](app-metadata-sync.md) | Queue a metadata sync for every library and an artist sync, or only the genre sync |

## Listening Activity

| Command | Description |
|---------|-------------|
| [app:activity:engagement](app-activity-engagement.md) | Show the active users and their average plays and listening time over a range of days |
| [app:activity:summary](app-activity-summary.md) | Show the plays, distinct tracks and artists, and listening time over a range of days |
| [app:activity:top-artists](app-activity-top-artists.md) | List the most played artists over a range of days |
| [app:activity:top-tracks](app-activity-top-tracks.md) | List the most played tracks over a range of days |

## Radio

| Command | Description |
|---------|-------------|
| [app:radio:country:list](app-radio-country-list.md) | List the countries the station directory offers, with their station counts |
| [app:radio:source:create](app-radio-source-create.md) | Create a radio source that station data is synced from |
| [app:radio:station:list](app-radio-station-list.md) | List the synced stations, optionally by country or search text |
| [app:radio:sync](app-radio-sync.md) | Sync stations for every country a user subscribes to |

## Watch Parties

| Command | Description |
|---------|-------------|
| [app:party:end](app-party-end.md) | End a watch party or jam as an administrator, whoever hosts it |
| [app:party:list](app-party-list.md) | List the running watch parties and jams with their hosts, rooms, members and transcode slots in use |
| [app:party:member:remove](app-party-member-remove.md) | Remove a user from a watch party or jam as an administrator and keep them out of it |
| [app:party:purge](app-party-purge.md) | Delete the watch parties and jams outside party rooms that ended 30 or more days ago |
| [app:party:room:delete](app-party-room-delete.md) | Delete a party room as an administrator, with its remembered people and its ended parties |
| [app:party:room:list](app-party-room-list.md) | List the party rooms with their owners and the parties running in them |
| [app:party:show](app-party-show.md) | Show one watch party or jam with its room, members and the transcode slots they hold |

## Recommendations

| Command | Description |
|---------|-------------|
| [app:recommendation:generate](app-recommendation-generate.md) | Generate music recommendations with every strategy, in this process |
| [app:recommendation:job:cancel](app-recommendation-job-cancel.md) | Cancel a pending or running recommendation job |
| [app:recommendation:job:list](app-recommendation-job-list.md) | List the most recent recommendation jobs, newest first |
| [app:recommendation:job:requeue](app-recommendation-job-requeue.md) | Run a failed or cancelled recommendation job again as a new job |
| [app:recommendation:job:show](app-recommendation-job-show.md) | Show one recommendation job: status, progress, counts and metadata |
| [app:recommendation:stats](app-recommendation-stats.md) | Show recommendation coverage, source quality and freshness |

## Transcoding & Streaming

| Command | Description |
|---------|-------------|
| [app:qol:profile](app-qol-profile.md) | Set the stream governor's algorithm profile in every web server worker |
| [app:qol:reset](app-qol-reset.md) | Discard the stream governor's learning data in every web server worker |
| [app:qol:status](app-qol-status.md) | Show the stream governor status of every web server worker |
| [app:qol:streams](app-qol-streams.md) | List the streams every web server worker has admitted, with their predicted cost |
| [app:download:discard](app-download-discard.md) | Discard any member's download: cancel its work or release the server's copy of its file |
| [app:download:list](app-download-list.md) | List every member's downloads with their holder, title, device, state, size and age, and the download storage in use |
| [app:download:purge](app-download-purge.md) | Remove the server's copies of downloads past their grace period or never fetched, and the files of ended downloads |
| [app:reading:page-cache](app-reading-page-cache.md) | Show how much the pictures of magazine pages and the prepared books take, or delete them |
| [app:transcode:cache-sweep](app-transcode-cache-sweep.md) | Delete old transcode cache directories by age and size budget |
| [app:transcode:job:cleanup](app-transcode-job-cleanup.md) | Expire stale transcode sessions and remove the transcode jobs no session uses, with their output |
| [app:transcode:session:list](app-transcode-session-list.md) | List the active transcode sessions of every user, or of one user |
| [app:transcode:session:show](app-transcode-session-show.md) | Show one transcode session |

## Scheduler

| Command | Description |
|---------|-------------|
| [app:scheduler:commands](app-scheduler-commands.md) | List the commands a scheduled job can run, with their parameters |
| [app:scheduler:create](app-scheduler-create.md) | Create a scheduled job that runs a schedulable command on a cron schedule |
| [app:scheduler:delete](app-scheduler-delete.md) | Delete a scheduled job |
| [app:scheduler:disable](app-scheduler-disable.md) | Disable a scheduled job until it is enabled |
| [app:scheduler:enable](app-scheduler-enable.md) | Enable a disabled scheduled job |
| [app:scheduler:list](app-scheduler-list.md) | List all scheduled jobs |
| [app:scheduler:pause](app-scheduler-pause.md) | Pause a scheduled job until it is resumed |
| [app:scheduler:resume](app-scheduler-resume.md) | Resume a paused scheduled job |
| [app:scheduler:run](app-scheduler-run.md) | Record a durable manual request for a scheduled job |
| [app:scheduler:show](app-scheduler-show.md) | Show a scheduled job with its schedule, parameters and last run |
| [app:scheduler:update](app-scheduler-update.md) | Change a scheduled job's name, schedule, command, description or parameters |

## Notifications

| Command | Description |
|---------|-------------|
| [app:generate-vapid-keys](app-generate-vapid-keys.md) | Generate VAPID keys for push notifications |
| [app:webhook:create](app-webhook-create.md) | Add a webhook and print its signing secret, which is shown only once |
| [app:webhook:delete](app-webhook-delete.md) | Delete a webhook |
| [app:webhook:list](app-webhook-list.md) | List the configured webhooks, without their secrets |
| [app:webhook:rotate-secret](app-webhook-rotate-secret.md) | Replace a webhook's signing secret and print the new one once |
| [app:webhook:update](app-webhook-update.md) | Change a webhook's URL or the notification categories it receives |

## Web Server & Workers

| Command | Description |
|---------|-------------|
| [app:deployment:profile:show](app-deployment-profile-show.md) | Print a deployment profile and the limits derived from its media slots |
| [app:outbox:consume](app-outbox-consume.md) | Relay durable notification events and delivery intents |
| [app:server:coroutines](app-server-coroutines.md) | Show coroutine and channel statistics of every web server worker |
| [app:server:drain:watch](app-server-drain-watch.md) | Kill the web server processes still running at the drain deadline (started by app:serve) |
| [app:server:spans](app-server-spans.md) | List the web server's recent request spans, or empty the span buffer |
| [app:server:stats](app-server-stats.md) | Show memory, process and coroutine figures of every web server worker |
| [app:server:workers](app-server-workers.md) | Show the web server's HTTP and user worker statistics |

## System & Diagnostics

| Command | Description |
|---------|-------------|
| [app:cli:manifest](app-cli-manifest.md) | Output a JSON manifest of all CLI commands and tooling metadata |
| [app:config:validate](app-config-validate.md) | Validate application configuration and check for misconfigurations |
| [app:discovery:register](app-discovery-register.md) | Register a self-hosted server for discovery and pairing |
| [app:health:check](app-health-check.md) | Check the health of all system components |
| [app:monitor:analytics](app-monitor-analytics.md) | Show background job analytics for a time range: summary, timing or failures |
| [app:monitor:job:cancel](app-monitor-job-cancel.md) | Cancel a running background job, or the work a finished job queued |
| [app:monitor:job:retry](app-monitor-job-retry.md) | Dispatch a failed background job's message again under a new job ID |
| [app:monitor:job:show](app-monitor-job-show.md) | Show one background job with its status, timing and error class |
| [app:monitor:jobs](app-monitor-jobs.md) | List background jobs with the job monitor's filters, sorting and pages |
| [app:monitor:prune](app-monitor-prune.md) | Prune completed job monitors older than a given age |
| [app:monitor:status](app-monitor-status.md) | Show background job counts by status and the jobs running now |
| [app:monitor:transport](app-monitor-transport.md) | Show the async queue depth, the failed message count and the consumer's registration |
| [app:rate-limiter:clear](app-rate-limiter-clear.md) | Clear the stored state of one rate limiter, or of all of them |
| [app:rate-limiter:list](app-rate-limiter-list.md) | List every configured rate limiter with its effective configuration |
| [debug:hw-transcode](debug-hw-transcode.md) | Show the hardware encoder profile the media worker last resolved, with sample FFmpeg commands |

### Failed messages

Messages that exhaust their retries land in the failure transport, a PostgreSQL table. Two Bånder commands work on the whole transport, including messages waiting out a retry delay, as the admin endpoints under `/api/monitor/transport/failed` do (see [Monitoring](../operations/job-monitoring.md#failed-messages)):

| Command | Description |
|---------|-------------|
| [app:failed-message:flush](app-failed-message-flush.md) | Remove every message from the failure transport |
| [app:failed-message:list](app-failed-message-list.md) | List the failed messages, newest first |

Symfony's built-in commands handle one message by ID. Pass `--force` to skip the confirmation prompt, which non-interactive runs require.

| Command | Description |
|---------|-------------|
| `messenger:failed:show <id>` | Show one failed message |
| `messenger:failed:retry <id> --force` | Handle a failed message again; one that fails again returns under a new ID and stays listed |
| `messenger:failed:remove <id> --force` | Remove one failed message |

## Development & Docs

| Command | Description |
|---------|-------------|
| [app:dev:create-users](app-dev-create-users.md) | Create the standard development users |
| [app:dev:setup](app-dev-setup.md) | Bootstrap the dev environment (migrations, keys, clients, users) |
| [app:e2e:ingest-video](app-e2e-ingest-video.md) | Ingest a directory of video files as a movie library, without workers |
| [app:export-openapi-spec](app-export-openapi-spec.md) | Export the OpenAPI spec to a file |
| [app:generate-docs](app-generate-docs.md) | Generate the documentation site from source code and docs-book/ |

## Logs

| Command | Description |
|---------|-------------|
| [app:log:query](app-log-query.md) | Run read-only SQL against a log snapshot |
| [app:log:sources](app-log-sources.md) | List admitted sources and collection coverage |
| [app:log:view](app-log-view.md) | Browse current and archived logs in a terminal |
