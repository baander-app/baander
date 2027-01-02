# Library

The Library context manages media libraries — collections of media files organized by type (`music`, `podcast`, `audiobook`, `movie`, `tv_show`, `publication`, `book`). It handles library creation, file scanning for new or changed media, and user library access tracking. During a scan, each indexed directory is recorded in the transactional outbox as `LibraryDirectoryIndexed` and relayed to Catalog as a `FilesDiscovered` message on the `async` transport; when the scan finishes, `LibraryScanCompleted` is dispatched for Notification.

## Domain Models

### Aggregate Roots

| Model | Key Properties | Purpose |
|-------|---------------|---------|
| `Library` | `id`, `publicId`, `name`, `slug`, `path`, `type`, `filesystemType`, `kept`, `sortOrder`, `lastScan`, `discoveryStatus`, `createdAt`, `updatedAt` | Represents a media library tied to a filesystem path (`LibraryState`) |

### Value Objects

| Model | Purpose |
|-------|---------|
| `LibraryPath` | Absolute filesystem path without trailing slashes; rejects an empty or relative path and any `..` sequence |
| `LibrarySlug` | URL-safe identifier derived from the library name |
| `LibraryType` | Enum: `Music` (`music`), `Podcast` (`podcast`), `Audiobook` (`audiobook`), `Movie` (`movie`), `TvShow` (`tv_show`), `Publication` (`publication`), `Book` (`book`) |
| `LibraryClaimKind` | Enum identifying what holds a library's exclusive lease: `Scan` (`scan`) or `Delete` (`delete`) |
| `LibraryClaimAttempt` | Outcome of claiming a library: claimed, held by a live `LibraryClaimKind`, or no such library |
| `LibraryClaimRelease` | Outcome of releasing a library's claim on an operator's request: released kind, no claim, or blocked by a live claim |

## Commands

| Command / Query | Handler | Purpose |
|---------|---------|---------|
| `CreateLibraryCommand` | `CreateLibraryHandler` | Creates a new library with a name, type, and filesystem path, validates the path, generates a slug, and optionally grants access to the creating user. With `kept` it takes no path and makes the folder; see [Kept libraries](#kept-libraries). |
| `UpdateLibraryCommand` | `UpdateLibraryHandler` | Updates a library's `name` and/or `sortOrder`. |
| `DeleteLibraryCommand` | `DeleteLibraryHandler` | Deletes a library by public ID or slug, [in parts](#deletion-in-parts). The folder of a [kept library](#kept-libraries) goes after the last commit. |
| `StartLibraryScanCommand` | `StartLibraryScanHandler` | Claims a library for scanning and dispatches `ScanLibraryCommand` with that claim ID. |
| `ScanAllLibrariesCommand` | `ScanAllLibrariesHandler` | Claims every library not currently held by a live claim and dispatches `ScanLibraryCommand` for each. |
| `ClaimLibraryScanCommand` | `ClaimLibraryScanHandler` | Claims a single library for an inline scan run (`app:library:scan`). |
| `ClaimAllLibraryScansCommand` | `ClaimAllLibraryScansHandler` | Claims all unheld libraries for an inline `app:library:scan --all` run. |
| `ReleaseLibraryScanClaimCommand` | `ReleaseLibraryScanClaimHandler` | Releases a lapsed library claim (or a live one with `force`), marking a scan claim `failed` (`app:library:scan --release`). |
| `EndLibraryScanClaimCommand` | `EndLibraryScanClaimHandler` | Ends a specific scan claim by claim ID when an inline or unstarted scan cannot finish. |
| `ScanLibraryCommand` | `ScanLibraryHandler` | Walks the library's filesystem path via `LibraryDiscovery` (`MusicScanner`, `MovieScanner`, `TvScanner`, `PublicationScanner`, `BookScanner` or `SpokenAudioScanner`) to discover new, changed, or removed media files. For each directory with new or changed files, commits the `library_file_index` upserts and dispatches `LibraryDirectoryIndexed` into the outbox in the same transaction (`LibraryDirectoryOutboxEventDispatcher` relays committed events as `FilesDiscovered` messages on the `async` transport). Dispatches `LibraryScanCompleted` when finished. A cancelled job stops before its next directory and marks the scan `failed`. Scans of [publications, audiobooks and podcasts](#titles-that-are-known-by-their-contents) index all directories before they dispatch the first event. |
| `GrantLibraryAccessCommand` | `GrantLibraryAccessHandler` | Grants a user access to a library (idempotent). |
| `RevokeLibraryAccessCommand` | `RevokeLibraryAccessHandler` | Revokes a user's access to a library (idempotent). |
| `ListLibrariesQuery` | `ListLibrariesHandler` | Lists libraries visible in a `LibraryReadScope`, optionally filtered by `LibraryType`. |
| `GetLibraryQuery` | `GetLibraryHandler` | Looks up a single visible library by public ID or slug. |
| `GetLibraryStatsQuery` | `GetLibraryStatsHandler` | Returns song, album, artist, genre, size, and duration totals for a visible library. |
| `ListLibraryAccessQuery` | `ListLibraryAccessHandler` | Lists all libraries in display order with whether a given user has access to each. |

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `LibraryPortInterface` | Library CRUD operations (create, read, update, delete, list) | `LibraryService` |
| `LibraryAccessPortInterface` | Grants, revokes, and queries user access to libraries | `LibraryAccessRepository` |
| `LibraryReadScopeProviderInterface` | Builds the `LibraryReadScope` for a user UUID or the current authenticated principal | `LibraryReadScopeProvider` (published as the Library Read Scope Contract) |
| `LibraryAudienceReader` | Lists library IDs readable by a principal for live-update snapshot scoping | `DoctrineLibraryAudienceReader` (published as the Library Live Audience Contract) |
| `DirectoryScannerPortInterface` | Walks a filesystem directory tree and returns discovered media files | `DirectoryScanner` |
| `LibraryMembershipQueryPort` | Queries which users belong to which libraries | `LibraryMembershipQuery` |
| `LibraryStatsQueryPort` | Per-library content statistics query port inside Library | `LibraryStatsQuery` |
| `LibraryContentStatsInterface` | Per-library song, album, artist, genre, size and duration totals | Catalog `CatalogStatsQuery` (published as the Library Content Stats Contract) |
| `LibraryProvisioningInterface` | Finds or creates a local movie library, scans it synchronously and returns `FilesDiscovered` messages for worker-free developer ingest | `LibraryProvisioner` (published as the Library Provisioning Contract; used by Catalog's `app:e2e:ingest-video`) |
| `LibraryFilesIngestInterface` | Imports the files that scans of one kind of library found, for the context that owns the titles | Catalog `VideoLibraryIngest`, Reading `PublicationIngest`, SpokenAudio `AudiobookIngest` and `PodcastIngest`, Books `BookIngest` (published with `LibraryFilesImport` in the Library Files Discovered Contract; music is imported by Catalog's `FilesDiscoveredHandler`) |
| `KeptLibraryInterface` | Looks for new titles of a kept library, in place of a walk through its folder | `IdleKeptLibrary`, which finds nothing (part of the Library Files Discovered Contract) |
| `KeptLibraryFoldersInterface` | Makes, lists and deletes the folders of kept libraries | `KeptLibraryFolders` |
| `OutdatedBookFilesInterface` | Names the files of a library that older rules read, so that a scan publishes them again although they have not changed | Books `OutdatedBookFiles` (part of the Library Files Discovered Contract) |
| `SpokenAudioFoldersInterface` | Says with which folder's files those of a disc, part or season folder are published, so that one import sees a whole audiobook or show | SpokenAudio `SpokenAudioFolders` (part of the Library Files Discovered Contract) |
| `LibraryMediaFilesInterface` | Guards file deletion, verifies indexed hashes by path, and reads size-bounded sidecars inside the library root | `LibraryMediaFiles` (published with its `LibraryMediaFile*` result types as the Library Media Files Contract) |
| `LibraryMediaFileResolverInterface` | Resolves an absolute catalog path to an existing file inside its owning library root, or an absolute path to an existing file inside any library root | `LibraryMediaFileResolver` (part of the Library Media Files Contract; used by Media's `StreamService`, Catalog's `VideoService`, and Metadata's file reads and cover extraction) |
| `LibraryFileAvailabilityInterface` | Reads last-observed source file availability from `library_file_index` without filesystem checks | `LibraryFileAvailability` (published as the Library File Availability Contract) |
| `LibraryTypeLookupInterface` | Reads a library's `LibraryType` by UUID and returns null for an unknown ID | `LibraryTypeLookup` (published as the Library Type Lookup Contract for Catalog's video match administration) |
| `VideoSidecarIndexInterface` | Lists available indexed sidecars by title folder or by requested root-level movie stems | `VideoSidecarIndex` (used by Catalog's video match target loader) |

## Video Discovery

Each scanner selects the files that belong to its library type, and [`LibraryFileScan`](../../../src/Library/Application/Service/LibraryFileScan.php) hashes, indexes and publishes them for all of them. [`TvScanner`](../../../src/Library/Application/TvScanner.php) uses the selection of [`MovieScanner`](../../../src/Library/Application/MovieScanner.php). It indexes supported videos and sidecars by library and path. The files in each discovery message carry library-relative paths, which [Catalog](catalog-imports.md#video-import-and-rescan) uses to interpret titles, episodes, extras and sidecars.

### Kept libraries

The server gets the files of a kept library itself. Only podcasts can be kept, which `Library::createKept()` and the check `chk_libraries_kept_type` both enforce. The folder is `podcasts/<public ID>` in the application's storage, `app.storage_path`.

`LibraryDiscovery` never walks that folder. Under the same claim as any scan, it calls `KeptLibraryInterface::lookForNewTitles()`, completes the claim, which sets the last scan time, and dispatches `LibraryScanCompleted` with no files. No scanner runs, so `MissingFileReconciliation` never judges the files either.

`CreateLibraryHandler` makes the folder in the transaction that saves the row, and `DeleteLibraryHandler` deletes it after its commit. Both then run [`AbandonedLibraryFolders`](../../../src/Library/Application/Service/AbandonedLibraryFolders.php), which deletes each folder that no library has: that of the library just deleted, that of a creation that failed, and those that an ended process left. A creation holds an advisory lock from before its folder exists until its row is committed, and the clean-up compares folders with rows under the same lock, so it never takes the folder of a library that is being created. `KeptLibraryFolders` touches only folders directly below `podcasts` whose name is a public ID, and follows no link.

An ordinary library on that `podcasts` folder, inside it or around it is refused with `LibraryRootReservedException` (409, reason `root_reserved`), also while no library is kept.

### Titles that are known by their contents

The titles in libraries of publications, audiobooks and podcasts are known by the contents of their files, so an import has to tell a file that moved from one that is gone. Their scanners index every folder first and publish afterwards (`indexesAllFirst`). With the messages of a folder going out as soon as it was hashed, the import of one folder would still read the old digests of the next, and two titles that swapped their folders would trade their positions and corrections. A file that is indexed and not published is due for import at once: when a scan is cancelled in between, the next one publishes it.

Music, movies and series publish as the scan goes on.

### Missing files

[`MissingFileReconciliation`](../../../src/Library/Application/Service/MissingFileReconciliation.php) decides for the music and the video scanner which known paths a scan may mark unavailable. `DirectoryScannerPortInterface::missing()` judges the available paths the walk did not see, in batches of 1,000 and directly before the transactions that mark them, each at most 250. A path is gone when the system answers that nothing is there (`ENOENT` or `ENOTDIR`) and the closest existing folder above it, within the library, is `Listed`: it holds an entry, and the status of every entry can be read. A path that leads outside the library, or that now belongs to a folder the walk judged as a disc backup, is gone too. Any other missing path keeps its row and its folder goes into `ScanResult::$unjudgedFolders`, with the folders the walk could not read. The scan throws `LibraryRootUnavailableException` when that folder is the library's root, when the root is missing or cannot be read, and when it is empty although the library has index rows or disc backups. Files the walk saw but could not hash are judged as well, only to name their folder, so a drive that leaves while the scan reads it does not pass unnoticed. Disc backups in doubt go to `DiscBackupObservationPortInterface::reconcile()` as kept paths, which retain their presence and metadata.

A later scan publishes a returning file again even if its content hash is unchanged. Catalog checks video placements against that index through [`LibraryMediaFilesInterface::findAvailableHashesByPaths()`](../../../src/Library/Application/Port/LibraryMediaFilesInterface.php).

## Deletion in Parts

`LibraryDeletion` deletes a library in short transactions. Nobody who has nothing to do with its titles waits for a lock, and everyone else waits for one transaction at most. `DeleteLibraryHandler` and `LibraryPortInterface::delete()` both use it.

1. It claims the library with a claim of the kind `delete`, as a [delete with files](#media-file-deletion) does, so that no scan or import files the titles again. It ends a live claim of somebody else first: a scan stops at its next write, and a deletion whose process died does not have to lapse. It renews its claim once a minute and ends it when it fails. If its own process dies, the library can be deleted again at once, and scanned when the claim lapses after 15 minutes or is ended with `app:library:scan <library> --release --force`.
2. Each context that keeps titles deletes its own through Shared's `LibraryDeletionParticipantInterface`. `lockSome()` locks the next part and answers with what deletes it, or with null when nothing is left. Catalog deletes albums, movies and series, and goes by songs, or by episodes and extras, where an album or a series is long; Reading, Books and SpokenAudio delete theirs. A video goes with the last title that has it, so one that another library has too stays. SpokenAudio deletes the feeds with its first part, because a reading of a feed would take a deleted episode for a new one.
3. Media deletes the image records through `LibraryImagesInterface::deleteSome()`. The deletion of their files is queued after each commit.
4. The file index goes in parts as well, and the library's own row last. Its foreign keys take the access grants and the awaited subscriptions.

PostgreSQL I/O does not yield, so a web worker answers nobody else during a transaction. Shared's `DeletionInParts` therefore aims at 20 milliseconds: it begins with ten titles, asks for twice as many while a part takes less than half of that, and for half as many after one that took longer, but never for fewer than ten. After each part it pauses for as long as the part took, which also lets the projector of the [live updates](../architecture/live-updates.md#committed-capture-and-projection) keep up with the changes that the parts announce. The commit of a part does not wait for the disk. If the database crashes at that moment, some titles come back, and the next deletion finds them. The deletion of an album with more than 100 songs takes most of its songs in parts too.

A deletion that is interrupted leaves a library with fewer titles, and deleting it again goes on. When others kept it from a part for a minute, it ends with `DeletionInterruptedException` (409, reason `deletion_interrupted`), whose text says so.

### Locks of a deletion

`DeletionTransaction` in Shared runs every part, the deletion of a movie, an album or a song, and the departure of an account. It gives way to everybody else:

- It waits 25 milliseconds for a row that another transaction holds, 250 for an account's own rows. Then it rolls back, which frees all that it held, pauses and runs again, for up to a minute. PostgreSQL looks for a deadlock after a second, so in a deadlock with a member's write the deletion always lets go first, and the write succeeds.
- PostgreSQL begins that wait anew for each transaction that holds the row, and others can share a row so that one always does. Each statement is therefore limited as a whole. A deletion of titles takes every lock first and has half a second for each statement with which it does; `ofTitles()` gets a callable that locks and answers with the closure that deletes. Only what then deletes, which waits for hardly anybody, has a second and twice the time in the next attempt, because a slow database may need it. An account locks and deletes all it has with a few statements, which have five seconds and then twice as much.
- Its first lock is an advisory lock that no other transaction takes (`DeletionLockInterface`). Deletions of titles share it, and the departure of an account holds it alone. An account deletion locks the member's rows of many titles, and the deletion of a title the rows of many members; with this lock the two take turns, and neither holds anything while it waits.

After it, a deletion of titles locks in one order:

1. what holds a title, for a writer that locks it before the title (`TitleHoldersLockInterface`): parties, playlists, collections of movies, downloads and their estimates. The albums of songs come before these, because an album merge holds its albums when it comes to the playlists (`MusicDeletionLocks`);
2. the titles `FOR UPDATE` in ID order, and then the videos behind them (`FilesOfTitles`). A member's writer holds the title before its own row of it, so it waits here with nothing that the deletion needs. The advisory locks that such a writer takes behind the title (`EpisodeMoveLock`, which a match of a series takes alone when it moves files between episodes, among them) are not in this order: whoever takes one of them for a title that goes holds or wants the title first;
3. the members' rows that a writer reaches without the title (`TitleRowsLockInterface`): the resume positions of a file that another library has too, and the transcodes of a video that goes. Albums and songs take the plays, loves and ratings as well (`MusicDeletionLockPortInterface`), which catalog merges lock.

It never locks an account. `MembersBesideDeletionsTest` stops each transaction of every deletion before its commit, and meanwhile another member signs in, refreshes the session, saves progress, plays, loves, and changes a playlist and a party, a feed is read and a song imported, none of which may wait 100 milliseconds for a lock. `LibraryDeletionRaceTest` and `MovieDeletionRaceTest` make the locks of the order meet other writers; their deletions wait longer than PostgreSQL needs to find a deadlock, so a wrong order fails. A context with a new table of members' rows needs a lock of its own only when one of its writers takes several of these rows, or one of them and then a title.

## Media File Deletion

`LibraryMediaFilesInterface` deletes the audio files of catalog entries that are being deleted, confined to their library's root. It is the single guard for that deletion, so the API and the console apply the same checks. A path is the absolute path the scanner stored. A caller uses the port in five steps, and releases the claim in a `finally` block:

1. `claim()`, before anything else, claims the library for the delete with a claim of the kind `delete`, the same lease a scan claims, so no scan indexes the files while the delete runs. It throws `LibraryBusyException` (409, reason `library_busy`, with the holder's kind) while a scan or another delete holds a live claim. The claim leaves the library's scan status and last scan time alone; a lapsed scan claim it takes over belonged to a scan that died, which it marks `failed`. Before it claims, it waits for the import writes in flight on the library to commit (see below), so a caller that reads its songs after `claim()` reads every song the import wrote.
2. `prepareDeletion()`, before the transaction, checks every path under the delete's own claim and refuses the whole request before anything changes: `LibraryRootUnavailableException` (409) when the library root is not an existing directory (unmounted storage would otherwise read as every file missing, and dropping their index rows would let the next scan import them again), `LibraryMediaFileOutsideRootException` (422) when a path, or the file a symlink at it points to, lies outside the library root, `LibraryMediaFilesAllMissingException` (409, reason `all_files_missing`) when the request has paths and every one reads as missing, as when the storage under part of the library is not mounted (a request without paths, such as an album without songs, is not refused for this), and `LibraryMediaDirectoryNotWritableException` (409) when the server cannot write a directory that holds one of the files. A delete preview calls `inspect()` instead, which runs the same checks, reports whether a scan or another delete holds the library, and changes nothing.
3. `deleteIndexRows()`, inside the caller's transaction, deletes the `library_file_index` rows of the paths through `LibraryFileIndexRepositoryInterface::removeByPaths()`, up to 1,000 paths per statement. It throws a `LogicException` when no transaction is active, so the index rows go only in the transaction that deletes the catalog rows. A caller that deletes in parts passes `LibraryMediaFileInspection::of()` of the part's paths here and to the next step.
4. `deleteFiles()`, after the commit, renews the claim's lease (once per minute at most), checks each file again and unlinks it. A symlink is removed as a link and its target is kept. A file that now resolves outside the root, or cannot be unlinked, is reported as left in `LibraryMediaFileDeletionResult`. When the renewal finds the claim taken over, which happens only after the delete went past its lease, the files not yet unlinked are left with `claim_lost`.
5. `release()` ends the claim, also when a step before failed. A failure to end the claim is retried once, then logged instead of thrown, so it never hides the delete's own outcome; the claim then lapses with its lease. The console delete commands turn the first SIGINT or SIGTERM of a delete into an exception inside the running delete, so this step runs for them too. Later signals of the same delete are ignored, so they cannot cut the release short, and the retry ends a claim whose first release attempt the interruption cut short. When a catch inside the delete swallows the interruption, the delete finishes and the command prints its result with a warning naming the signal.

With its index row gone, a file the deletion leaves on disk reads as new to the next incremental scan and is imported again.

`MediaFileGuard` checks each file again immediately before unlinking it. PHP has no `unlinkat()`, so a parent directory replaced with a symlink between that check and the unlink is not caught. This is an accepted limit, documented for operators on the delete command pages; only a user who can write the library's directories can cause it.

Catalog's `FilesDiscoveredHandler` also uses the port when it imports a directory:

- `isHeldByDelete()` is true while a delete claim holds the library. Before it starts, the handler then puts the message back on the `async` transport with a 30-second delay and imports nothing, so it cannot import a file the delete is about to unlink (a scan only drops index rows, so such a song would stay in the catalog). The claim lapses with its lease if the delete dies, so the wait ends.
- `markMissingUnavailable()` names paths with no file now, or whose file resolves outside the library root, by the same rule as a scan: it marks the retained `library_file_index` rows of the confirmed ones unavailable and returns, for each of the others, the folder that leaves it in doubt. The handler skips all of them before resolving the album or probing a video, so a directory whose files are all gone creates no album or movie. A later scan restores availability and queues unchanged returning files again. For a file in doubt, the handler looks for a title: a song at its path, or a video with its content. When there is none, it marks the row unavailable, so the next scan queues the file. When there is one, the title keeps its availability, and the import fails after the other files of its directory, so Messenger retries it.
- `markUnavailable()` marks rows unavailable without looking at the files: a missing file no title was imported from, and a file the handler refused although it exists, because its content is not a container of its kind, as `UnsupportedMediaContainerException` from the Transcode probe reports. A song or video imported from such a file earlier stops playing, and the next incremental scan reads the file again.
- `readSidecar()` reads a song's `.lrc` lyrics file only when its path resolves inside the library root to a regular file of at most 1 MiB, so a sidecar symlink to a file outside the library is ignored.
- `isHeldByDeleteForImport()` guards each write. The handler reads the metadata of up to 50 files, then writes their songs, artist credits and genres (see [Catalog](catalog-inventory.md#commands--handlers)) in one transaction (`TransactionPortInterface`) that first calls this method. It takes `pg_advisory_xact_lock_shared` on a key derived from the library ID and then reads the claim; `claimDelete()` takes `pg_advisory_xact_lock` on the same key in the transaction of its claim statement. A delete claim therefore waits for the writes in flight to commit, and every later write sees the claim. A write that sees it writes nothing; the handler puts the files whose songs it has not committed back on the queue with the same delay, and the songs already committed stay. The key is `hashtextextended(<library ID>, 20261010120000)`; the seed keeps it apart from the application's other advisory locks, and a hash collision only makes two libraries wait for each other. The read of the claim is a statement of its own, so under PostgreSQL's default READ COMMITTED isolation its snapshot is taken after the lock is granted. A scan claim takes no import lock.

`findAvailableHashesByPaths()` reads the current available observations for the
requested library and paths. Ingestion filters queued files against these hashes
before checking presence or reading metadata. Missing, unavailable and mismatched
observations are skipped. `lockAvailableHashesByPathsForImport()` repeats the read
with `FOR SHARE` inside an active transaction, after the shared import/delete
guard. Album and movie parent writes, song and video writes, and source rename
reconciliation use this boundary. Metadata reads and FFprobe run before the locks.
If an album's metadata source becomes superseded during preparation, the handler
reselects from the remaining current candidates; each failed selection removes at
least one candidate. Current files in a mixed message still import.

The index locks use bytewise path order across bounded SQL statements. Scanners
sort a copy for their database upserts while preserving result and event order.
Bulk unavailable/removal operations lock existing target rows in the same order
and mutate only those locked paths, so a path inserted after the lock query is not
changed by that older operation. Import locks hold the matched observations stable
through commit or rollback. Hash equality permits a latest observation that returns
to an earlier hash; this is a committed-index check, not a live filesystem snapshot.

Each path gets a `LibraryMediaFileVerdict`: `deletable`, `missing` (nothing at the path, or a symlink to nothing; only the index row goes), `outside_root`, or `directory_not_writable`. `LibraryRepositoryInterface::liveClaimKind()` answers which kind of claim, if any, holds the library without having lapsed, by the database clock (`clock_timestamp()`); `liveClaimKindForImport()` answers the same after taking the import lock, and throws a `LogicException` outside a transaction, where the lock would end with its own statement.

## Domain Events

| Event | When Emitted | Consumers |
|-------|-------------|------------|
| `LibraryDirectoryIndexed` | Captured in the transactional outbox when a scanner commits a directory's `library_file_index` upserts | Relayed by `LibraryDirectoryOutboxEventDispatcher` as `FilesDiscovered` on the `async` transport for Catalog (`FilesDiscoveredHandler`) |
| `LibraryScanCompleted` | After a library scan finishes discovering files. It counts the PDF files that a library of books left out | Notification (BackgroundJobs category) |

## API Endpoints

All endpoints are prefixed with `/api`. Routes under `/api/libraries` are served by `LibraryController`; user library access routes under `/api/admin/users/{userId}/libraries` are served by `AdminUserLibraryAccessController`.

| Method | Path | Purpose |
|--------|------|---------|
| `GET` | `/api/libraries` | List libraries the authenticated user has access to |
| `POST` | `/api/libraries` | Create a new library (administrators only) |
| `POST` | `/api/libraries/validate-path` | Check that a server path exists and is readable (administrators only) |
| `POST` | `/api/libraries/scan-all` | Claim all unheld libraries and queue a background scan for each (administrators only) |
| `GET` | `/api/libraries/{id}` | Get a single library by ID |
| `PATCH` | `/api/libraries/{id}` | Update library metadata (`name`, `sortOrder` via `UpdateLibraryRequest`; administrators only) |
| `DELETE` | `/api/libraries/{id}` | Delete a library and its membership records (administrators only) |
| `POST` | `/api/libraries/{id}/scan` | Claim a library and queue an asynchronous scan job, with optional `rescan` flag (administrators only) |
| `GET` | `/api/libraries/{id}/stats` | Get song, album, artist, genre, size, and duration totals for a visible library |
| `GET` | `/api/admin/users/{userId}/libraries` | List every library in display order with whether the user has access (`ROLE_ADMIN` + `USER_MANAGEMENT_LIST`) |
| `PUT` | `/api/admin/users/{userId}/libraries/{libraryId}` | Grant the user access to a library (`ROLE_SUPER_ADMIN`) |
| `DELETE` | `/api/admin/users/{userId}/libraries/{libraryId}` | Revoke the user's access to a library (`ROLE_SUPER_ADMIN`) |

A library's `path` is its absolute directory on the server, and only administrators read it. `GET /api/libraries` and `GET /api/libraries/{id}` answer anyone else with `LibraryResource::forMember()`, every field except `path`, so `path` is optional in the `LibraryResource` schema. Console commands and admin-only routes keep the full resource.

### Console Commands

| Command | Class | Purpose |
|---------|-------|---------|
| `app:library:list` | `LibraryListCommand` | List every media library, optionally filtered by `--type` |
| `app:library:show` | `LibraryShowCommand` | Show details for one media library by public ID or slug |
| `app:library:create` | `CreateLibraryCommand` | Create a new media library |
| `app:library:update` | `LibraryUpdateCommand` | Rename a media library (`--name`) or change its sort order (`--sort-order`) |
| `app:library:delete` | `LibraryDeleteCommand` | Delete a media library |
| `app:library:scan` | `ScanLibraryCommand` | Scan one library or `--all` inline in the CLI process (with optional `--rescan`), or release a claim with `--release` (`--force`) |
| `app:library:stats` | `LibraryStatsCommand` | Show content counts, size, and duration for a media library |
| `app:library:validate-path` | `LibraryValidatePathCommand` | Check that a directory path exists, is readable, and does not overlap another library |
| `app:library:member:list` | `LibraryMemberListCommand` | List every library with whether a user (by email or UUID) has access |
| `app:library:member:grant` | `LibraryMemberGrantCommand` | Grant a user access to a library |
| `app:library:member:revoke` | `LibraryMemberRevokeCommand` | Revoke a user's access to a library |

## Infrastructure

| Component | Purpose |
|-----------|---------|
| `DirectoryScanner` | Recursively walks a filesystem path, keeping the extensions of the Shared `MediaContainer` table. A file symlink is kept only while its real path stays inside the library root; one that leaves it is skipped with a warning, so the scan marks a row imported through it earlier unavailable. Directory symlinks are not descended. Returns a `DirectoryScan`: the `MediaFile` and `DiscCandidate` sources, the state of the root, the folders it had to skip, except an unreadable `lost+found`, and the folders it judged as disc backups. |
| `AbsenceJudge` | Tells a file that is gone from one whose drive is not connected or fails, for scans and imports. It looks up every path before it lists the first folder, so a drive that leaves in between shows an empty folder. |
| `MediaFile` | Value object representing a discovered file (path, size, MIME type, modification time). |
| `KeptLibraryFolders` | Implements `KeptLibraryFoldersInterface` in the application's storage. It deletes in steps of 20 entries with a pause after each, so that a web worker answers other requests meanwhile. |
| `LibraryMediaFiles` | Implements `LibraryMediaFilesInterface`: loads the library, takes, renews and releases the delete claim through the repository, and delegates the file system checks to `MediaFileGuard`. |
| `LibraryMediaFileResolver` | Implements `LibraryMediaFileResolverInterface`: resolves a path with `StoragePathBoundary` against its owning library root, or against each library root in turn, and accepts it when its real path is an existing file. It refuses a path that does not start with `/` before any filesystem call, so a URL never reaches a stream wrapper. |
| `MediaFileGuard` | The file system rules of media file deletion: resolves symlinks in parent directories, checks that the entry and a symlink's target lie under the root's real path, and checks again immediately before each unlink. |
| `PathSecurityService` | Validates filesystem paths to prevent directory traversal attacks. Ensures resolved paths stay within allowed boundaries. |
| `LibraryService` | Implements `LibraryPortInterface` via `LibraryRepositoryInterface`, and its `delete()` via `LibraryDeletion`. |
| `LibraryReadScopeProvider` | Implements `LibraryReadScopeProviderInterface` using `AuthenticatedUserIdentityInterface`, `CurrentUserAuthorityReader`, and `LibraryAccessPortInterface`. |
| `DoctrineLibraryAudienceReader` | Implements `LibraryAudienceReader` for live-update audience resolution. |
| `LibraryFileAvailability` | Implements `LibraryFileAvailabilityInterface` via `LibraryFileIndexRepositoryInterface`. |
| `LibraryTypeLookup` | Implements `LibraryTypeLookupInterface` via `LibraryRepositoryInterface`. |
| `LibraryDirectoryOutboxEventDispatcher` | Outbox event dispatcher decorator that converts committed `LibraryDirectoryIndexed` events into `FilesDiscovered` messages on the `async` transport. |
| `LibraryMessagePayloadCodec` | Encodes `ScanLibraryCommand` and `FilesDiscovered` for the `async` transport and job monitor. |
| `LibraryEntity` | Doctrine ORM entity for the `libraries` table. |
| `LibraryFileIndexEntity` | Doctrine ORM entity for the `library_file_index` table. |
| `UserLibraryAccessEntity` | Doctrine ORM entity for the `user_library_access` table (user-to-library access grants). |
| `LibraryAccessRepository` | Implements `LibraryAccessPortInterface` against `user_library_access`. |
| `LibraryMembershipQuery`, `LibraryStatsQuery` | Implement `LibraryMembershipQueryPort` and `LibraryStatsQueryPort`. |

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|--------------|
| Depends on | Shared | Uses `Uuid`, `PublicId`, `FilesystemType`, `LibraryReadScope`, transactional outbox, and job-monitor ports |
| Depends on | Auth | Uses `AuthenticatedUserIdentityInterface`, `CurrentUserAuthorityReader`, and `UserIdentifierResolverInterface` for read-scope resolution and member access commands |
| Depended on by | Catalog | Consumes `FilesDiscovered` and implements `LibraryContentStatsInterface`. Uses `LibraryProvisioningInterface` for developer ingest, `LibraryReadScopeProviderInterface` for member access, `LibraryFileAvailabilityInterface` for audio availability, `LibraryTypeLookupInterface` for video administration, `VideoSidecarIndexInterface` for video matching, and `LibraryMediaFilesInterface` for guarded deletes, import checks and video availability. |
| Depended on by | Activity, Lyrics, Media, Metadata, Notification, Playlist, Shared | Use `LibraryReadScopeProviderInterface`, `LibraryMediaFileResolverInterface` (Media and Metadata), `LibraryPortInterface` (Metadata), `LibraryMembershipQueryPort` (Notification), and `LibraryAudienceReader` (Shared live snapshots) |
