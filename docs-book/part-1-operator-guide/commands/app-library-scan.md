# app:library:scan

Scan a media library, or every library, for new, changed, returning, or missing files. The command is the counterpart of the admin panel's scan buttons (`POST /api/libraries/{id}/scan` and `POST /api/libraries/scan-all` in the API) and follows the same rule: a library that is already scanning, or that a delete with files holds, is not scanned.

## Quick start

Run from the installed-instance host shell with the `dc` function from
[Install](../getting-started/installation.md#command-context). Paths name locations
inside the application container.

```bash
dc exec web php bin/console app:library:scan my-music
```

Every library, one after another:

```bash
dc exec web php bin/console app:library:scan --all
```

Release the claim of a scan, or of a delete with files, that is gone:

```bash
dc exec web php bin/console app:library:scan my-music --release
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `library` | Unless `--all` is given | The library's public ID or slug |

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--all` | — | Scan every library that is not already scanning, one after another |
| `--rescan` | — | Read every supported file again, including files the index already knows. See [What a rescan repairs](#what-a-rescan-repairs). Incompatible with `--release` |
| `--release` | — | Only release the library's claim; a scan claim marks its scan failed, a delete claim leaves the scan status alone. Refused while the claim is live. Takes one library and no other option than `--force` |
| `--force` | — | With `--release`, release a live claim too. Only valid with `--release` |
| `--json` | — | After the run, print what the scan endpoint returns, in JSON: the library as it is after its scan, or with `--all` the `dispatched` and `skipped` counts of `scan-all`, where `dispatched` counts the scans the command started. Progress goes to stderr. Not combined with `--release` |

## Details

A successful scan confirms discovery and committed ingestion
intents, while catalog import continues in the worker pair. See
[Library management](../media/library-management.md) for the stages and their observable
results.

Starting a scan claims the library: its scan status becomes `scanning`, and while the claim holds, neither the admin panel nor this command starts another scan of it, and a delete with files ([app:album:delete](app-album-delete.md), [app:song:delete](app-song-delete.md)) is refused. A delete with files claims the library the same way while it runs, without changing the scan status; a scan started then is refused with the message that a delete with files is in progress (reason `library_busy`, holder `delete`). The command claims the library, then runs the scan in its own process and prints each stage: the claim, then the number of files discovered, processed and skipped, the number of directories queued for ingestion, and the job ID. The run appears in the job monitor under that ID, like a scan the admin panel queues. Ingesting the queued directories happens afterwards in the worker containers.

The scan of a library of [books](../media/books.md) reads EPUB files alone and ends with a warning that says how many PDF files it left out.

The scan of a [library that Bånder keeps itself](app-library-create.md#libraries-that-bånder-keeps-itself) reads no folder. It asks for new episodes of all its podcasts, and the command says so instead of counting files.

The admin panel queues its scans for the worker containers. The command runs each scan in its own process and offers no option to queue one.

With `--all`, the command claims every library that is not scanning, prints the ones it skipped, scans the claimed ones in display order, and ends with the list of libraries it started.

A scan that fails ends its claim and marks the scan `failed`, so the next scan can start. Ctrl+C (SIGINT) or SIGTERM interrupts the running scan the same way, records it as failed in the job monitor, and releases the claims of libraries `--all` has not reached. A signal between two scans of `--all` stops the run before the next one and releases the claims of the libraries not started.

A scan works one directory at a time: it reads every file of the directory to tell new and changed files from known ones, then queues the directory for ingestion. Cancelling the scan's job in the job monitor, or with [app:monitor:job:cancel](app-monitor-job-cancel.md), stops the scan before its next directory. The job ID appears in the job monitor while the scan runs. The command prints `The scan of "<library>" was cancelled: Job "<jobId>" has been cancelled.`, the job's status becomes `cancelled`, and the library's scan becomes `failed`, which ends its claim. Directories queued before the scan stopped are still ingested, and the next scan picks up the rest.

With `--all`, a cancelled scan stops only its own library: the command goes on with the next one and exits with code 1 at the end.

While the `metadata.auto_sync` [server setting](../configuration/server-settings.md#server-settings)
is on, ingestion also queues the fill of each artist that a batch of files created with a
MusicBrainz artist ID from the tags, or gave such an ID, once that batch is committed. The fill
looks the artist up in MusicBrainz by that ID and fills its empty details, as
[Artist details](../media/musicbrainz-matching.md#artist-details) describes. An album artist that only the
album credit of an import creates, from an album-artist tag no song of the batch credits, is not
queued; the next administrator's metadata sync, such as [app:metadata:sync](app-metadata-sync.md),
fills it. While the setting is off, ingestion queues no artist fill.

### Queued directories and delivery failures

The directory count means that each directory's index updates and ingestion intent
committed together. The worker's outbox relay then sends the directory for
ingestion; it can do this while the scan continues. A failed index write or intent
capture rolls back that directory and fails the scan. Earlier committed
directories remain pending or delivered.

Before importing a queued file, the worker compares its recorded hash with the
latest available file-index observation for that library and path. It skips a
snapshot that a later scan replaced or marked unavailable, or whose index row was
explicitly removed. It repeats the check in the transaction that writes catalog
records. A mixed message still imports its current files. An unchanged file that
returns and is rescanned is eligible again, as is a current duplicate delivery.
This compares recorded observations; it does not prevent files changing on disk
between scans.

A Redis send failure leaves the committed intent for the relay to retry. It does
not undo the directory's index or fail a scan that already accepted it. After five
failed relay attempts, the intent is dead-lettered. See
[app:outbox:consume](app-outbox-consume.md) for relay operation and diagnostics.
Once the underlying failure is fixed, run `app:library:scan my-music --rescan`
to queue the indexed files again. An ordinary incremental scan skips unchanged
available files whose import succeeded. It queues a file again when no import of
it has succeeded a day after a scan queued it, which includes a file whose earlier
intent exhausted its retries.

### What a rescan repairs

`--rescan` queues the supported files in the library again, including unchanged ones.
For a movie or TV library it rechecks the indexed video files and sidecars. Catalog
keeps the title's saved provider and manual assignments during ingestion. Use
[video matching](../media/video-matching.md) for provider changes and assignment repairs.

For each music file
whose content belongs to a song in the catalog, the worker reads the file's tags, measures its
audio with ffprobe, and repairs that song in place. An ordinary scan repairs the song of a
returning file the same way. A repair works as follows:

- A song with no artist credit of any role is credited to the artists its tags name, by the
  rules [Retagged files](#retagged-files) gives. A song with a credit keeps it and gains none, so a
  credit changed by hand or set by a MusicBrainz match survives a rescan. A rescan cannot tell a
  missing credit from a removed one: a song whose credits were all removed by hand is credited to
  its tagged artist again.
- The song's length is measured from its audio again. When ffprobe cannot read the file, the
  worker logs a warning and keeps the stored length; the import does not fail.
- A song takes the text of the [`.lrc` file](../media/library-management.md#lyrics-files) beside
  it when it has no lyrics, or when its lyrics are the text the file held before. Lyrics edited in
  Bånder stay, and so does a locked `lyrics` field.
- An album with no artist credit is credited by the rule an import follows: from its
  album-artist tag, else to the artist all its songs share.
- While the `lyrics.auto_fetch` [server setting](../configuration/server-settings.md#server-settings)
  is on, a song without lyrics that gains a primary credit or a new length is queued for a
  lyrics fetch.
- While the `metadata.auto_sync` setting is on, each album the rescan touches that has no
  MusicBrainz match yet, or that is matched and holds songs no match has compared yet, is queued
  for [automatic matching](../media/musicbrainz-matching.md#automatic-matching).

The song stays in the album it is stored in, so a rescan after an album was renamed with
[app:album:update](app-album-update.md) or merged with [app:album:merge](app-album-merge.md)
creates no album from the files' old album tag. A repair leaves the song's title, genres and
other tag fields as they are, as well as the MusicBrainz IDs of the song and its album. A file whose
content changed is not repaired but updates its song, as [Retagged files](#retagged-files)
describes.

The repair has a cost: the workers read and probe every file of the library again, as they did
for its first import, where an ordinary scan skips unchanged files.

### Retagged files

A file whose content changed at a song's path, for example after a tag editor rewrote its tags,
updates that song in place. The file's hash changed, so an ordinary scan finds it, and so does
`--rescan`. A song whose file was marked unavailable is updated the same way when the file comes
back with new content. The song keeps its ID, and with it its play history, favorites and
playlist entries. It also keeps its album, MusicBrainz recording ID and genres. Its lyrics follow
the `.lrc` file beside it, as in a rescan. From the file it takes:

- Its hash, size and technical fields, and its length, which ffprobe measures from the audio.
- Its title, track, disc, year and comment. A field locked with
  [app:song:update](app-song-update.md) keeps its value; a tag the file no longer carries clears
  its field. A title, track, disc or year that a MusicBrainz match set changes only when the new
  tags carry a value for it; a title or track number taken from the file name does not count.
- Its artist credits. The credits the new tags give replace every credit the song held,
  including credits added or changed by hand. When the new tags name no artist, the song is left
  without credits. Credits a MusicBrainz match set follow their own rule, below.

Tags credit the artist their first artist value names, under every artist value joined with
"; ". A file that names its artists one by one, as Picard's `ARTISTS` tag or several `ARTIST`
values do, and gives one MusicBrainz artist ID for each, credits each of those artists by its ID:
the first as primary, still under the joined artist values, and the others as featured under
their own names.

Credits a MusicBrainz match set stay through a retag, even when the new tags name no artist,
unless the new tags credit the song's primary artist by MusicBrainz ID: the file gives a single
artist ID, or one for each artist it names. Picard writes such tags, and they give the credits a match would.
A credit added, changed or removed by hand, as with [app:artist:song:add](app-artist-song-add.md),
ends this exception for its song: the next retag replaces the song's credits with the tags'. A
retag and a hand change to the same song's credits run one after the other, never interleaved.

A retagged file creates no album and no second song, even when its album tag changed.

When ffprobe cannot read the file, the import of that file fails and the song stays as it was.
An ordinary scan then skips the file, because the index already holds its new hash; scan with
`--rescan` once the file is readable.

While `lyrics.auto_fetch` is on, a retagged song without lyrics that is given a primary credit or
a new length is queued for a lyrics fetch.

### Missing and returning files

A completed scan retains catalog entries and file-index records when sources are
missing, and marks the sources it confirmed as gone unavailable. Music remains
visible with an “Unavailable” label, and the web player skips it during bulk playback
and disables individual playback actions. For video, the catalog hides unavailable
titles, seasons, episodes and versions until a scan sees their files again. Matches,
assignments and viewing state remain stored.

A drive that is not connected leaves an empty folder, which looks like a folder whose
files were deleted. A missing file therefore counts as gone only when the closest
folder that still exists above it, within the library, can be read and holds at least
one entry. Otherwise its title keeps its state, and the command prints the folder that
is empty or cannot be read:

- When a drive is not connected, connect it and scan again.
- When you emptied the folder on purpose, delete the folder or put a file named
  `empty.txt` into it, and scan again.
- When the folder cannot be read, give the server the right to read it. The scan skips
  such a folder and reads the others.

A drive that is not connected can also leave a folder that is not empty, for example with
the `.directory` file of a file manager or with what a download program has written there
since. A scan therefore fails as well when it finds none of the files the library knows,
neither at their old places nor under other names, and it changes nothing. If you removed
or replaced the whole collection on purpose, put a file named `empty.txt` into the
library's folder, or into the folder below it that held all of it, and scan again: the scan
then marks the old files unavailable and imports the new ones. Remove `empty.txt`
afterwards. One known song, video or disc backup at its place is enough for the others to
count as deleted. A file beside them, such as an `.nfo` file, a poster or a subtitle file,
is not enough, because a program that manages the collection writes such files again into
the folder of a missing drive.

When the folder in question is the library's own, the scan fails with this reason and its
status becomes `failed`.
For a scan that the admin panel queued,
[`app:monitor:analytics --section=failures`](app-monitor-analytics.md) lists the reason,
and the log names the folders of a scan that completed. A library folder that is
missing or cannot be read fails the scan of a new library too, while a new library
whose folder is empty scans without an error.

The same rule covers the disc backups of a movie library, and a queued directory whose
files are missing when it is imported. That import fails for the titles it could not
read again. After its retries it stays with the
[failed messages](../operations/job-monitoring.md#failed-messages), and the next scan that
finds the files queues them again, although their content has not changed since. This holds
for every file whose import failed for good. When three imports of the same content have
failed, ordinary scans leave the file alone until its content changes; `--rescan` tries it
again. An import that got lost, for example because the server was stopped, is repeated by
the first scan a day later.

Availability records the last discovery or ingestion observation; it is not a live
filesystem check. Tracks without a file-index observation remain unavailable until
a scan confirms their source. A failed or cancelled scan does not mark unvisited
paths unavailable; directories already queued may still be ingested.

Restore the storage and run another scan. Unchanged returning files are queued
again, including files that disappeared before their first queued import. Both
ordinary scans and `--rescan` reconcile missing paths. Ingestion also repairs a
renamed music file when its content hash matches an existing song whose file is in
the same directory, its old path is missing, and its new path remains inside the
available library root. The song moves to the new path and keeps its identity,
album, metadata and playlist links; it is then repaired as a rescan repairs a known
song. Moves to another directory are outside this repair, with one exception: when only
the name of a folder changed and its old name still leads to the file, because the drive
ignores letter case or a link stands in the old place, the song moves to the new path too.

### The claim lease

A claim is a lease of 15 minutes. While reading files and directories, a running scan renews it at most once a minute. Each directory write and each batch of missing-file observations also checks and renews the claim inside its database transaction, without waiting for that interval.

When no scan renews a claim, it lapses: the library then reads as `failed`, and the next scan from the admin panel or this command takes the library over. This frees a library whose scan was lost, such as a scan whose process was killed. The library waits at most 15 minutes after the last renewal.

The lease of a queued scan starts when the scan is queued. If the scan waits longer than 15 minutes for a worker, its claim lapses while it waits. When the scan then starts, it takes its claim back, unless another scan claimed the library in the meantime; in that case it stops with the message that a scan is already in progress, and only the newer scan runs. A scan that pauses longer than the lease, for example while it reads one very large file from slow storage, can lose its claim the same way. It stops when its next heartbeat or write check detects the lost claim. A replaced scan cannot commit another directory or mark more sources unavailable.

`--release` ends a claim and names its kind. It waits for any scan write transaction already holding the claim row to commit or roll back. Once release completes, the old scan cannot commit another write batch; previously accepted directories remain eligible for ingestion.

A scan claim marks its scan `failed`; a delete claim leaves the scan status as it was. Without `--force`, it releases only a claim that has lapsed; a live claim is refused, because its scan or delete may still run, and releasing it would let a scan start next to it. Use `--force` once you know the process is gone, for example after a scan's or a delete's process was killed. A scan whose claim was released this way stops at its next heartbeat or write check; a delete stops unlinking at its next renewal and lists the files it did not reach as left. Releasing a library that holds no claim changes nothing and succeeds.

A delete with files holds its claim under the same 15-minute lease and renews it while it unlinks files. A scan that finds a lapsed delete claim takes the library over, and a delete that finds the lapsed claim of a scan that died takes it over and marks that scan `failed`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Every scan started completed; with `--release`, the claim is released or there was none |
| 1 | The library is already scanning or a delete with files holds it, no library has the public ID or slug, a scan failed, was cancelled or lost its claim, or `--release` found a live claim without `--force`; the message says why |
| 2 | Invalid options: no library and no `--all`, both, `--release` with an option other than `--force`, or `--force` without `--release` |
| 130 | Interrupted by SIGINT; the unfinished scans are released |
| 143 | Interrupted by SIGTERM; the unfinished scans are released |
