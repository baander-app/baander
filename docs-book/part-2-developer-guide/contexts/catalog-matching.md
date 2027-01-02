# Catalog Matching

A match writes catalog data, so Catalog owns comparison, application and the queues that request it. This page follows candidates through those stages and then describes artist synchronization. [Catalog](catalog.md) covers ordinary edits and merges.

## MusicBrainz Matching

Catalog matches albums, songs and artists with MusicBrainz, because every write a match makes is a Catalog write. It reaches MusicBrainz and the Cover Art Archive only through Metadata's `MusicBrainzLookupInterface`, whose calls each wait for a turn under the shared `musicbrainz` rate limit. An album matches a release, one edition, and the release's group fills `albums.mbid`; a song matches a recording and an artist an artist. [External APIs](../../part-1-operator-guide/media/musicbrainz-matching.md#musicbrainz-matching) describes matching for operators.

### Candidates and comparison

`SearchMatchCandidatesHandler` reads the item before asking MusicBrainz, so an unknown item spends no request. It searches according to the item:

- An album searches releases by title and primary artist, ranks the hits by title, artist and track count, and looks up the best five with their tracks. The release that the album's files name (`MatchTagsInterface`) takes the first of the five places, unless the administrator typed a title or an artist. `SongFileMatchTags` reads the tags from the files when it is asked, so no column holds them.
- A song searches recordings once, using its title and the artist text it shows. The recording that its file names comes first, with the same exception.
- An artist searches artists once, using its name.

`AlbumReleaseSearch` retries an album's own title only when the first search finds no release and the title ends in a comma-separated list in square brackets, such as "Ten Thousand Fists [Reprise Records,9362-49433-2,EU]". MusicBrainz matches the searched title as a whole phrase. `ReleaseSearchTitle` therefore removes that list for the second search but keeps other bracketed text, which can name another release. The answer names the title that found the candidates, and scoring uses that title. The stored title never changes. A title the admin typed is searched as typed, once.

The list still serves. `ReleaseSearchHits::namedEditions()` returns the releases that carry the barcode in the files; when none does, those with a catalogue number in the files; and then those that carry a part of the list as their catalogue number. A number counts when it is printed alike, or when none is, with other separators. These editions are looked up first. The matcher decides among them alone, and among all looked-up releases only when none of them is confident. A twin of the named edition for which MusicBrainz lists no catalogue number may have that number too, so it still counts as an edition of the candidate, and a value on which the two differ is not written. The candidate list puts them before others that score alike. A candidate's `namedBy` (`MatchEvidence`) says which of these named it.

`CandidateScorer` folds case, punctuation and featuring joiners, then scores each candidate from 0 to 100:

- A looked-up release: title 25, artist 20, track count 20 and track lengths 35.
- A recording: title 45, artist 35 and length 20.
- An artist: its name, or name 80 and disambiguation 20.

`TrackPairing` pairs local and release tracks by disc and position, then by a length within 3 seconds that fits only one track.

`MusicBrainzAnswer` returns an outage as 503 with reason `musicbrainz_unavailable`, and a refused request as 409 with `musicbrainz_rejected`. Candidate search, comparison and apply distinguish their 404 answers through `details.reason`: `item_not_found` means the item is unknown or deleted; `candidate_not_found` means MusicBrainz has no candidate with the ID named by the comparison or apply.

`CompareMatchHandler` looks the candidate up once and builds a `MatchComparison` with `MatchComparisonBuilder`, which reads the catalog through `MatchCatalogReadInterface` and changes nothing. The comparison holds three kinds of rows:

- Field rows (`MatchFieldRow`): MusicBrainz IDs and empty fields are ticked, a field holding a different value is not, and a locked field is shown but never ticked.
- Credits rows (`MatchCreditsRow`), ticked when they change something: MusicBrainz's first credited artist becomes primary and the others featured. The primary credit keeps the song's or album's own credited name, and a featured credit takes the name MusicBrainz credits. Only primary and featured credits are replaced; credits of other roles stay. Each credited artist resolves as an import resolves it, so a row names the local artist, or the new one, each credit would go to.
- Artist actions (`MatchArtistAction`), ticked: an artist the ticked credits rows leave without any credit merges into the artist that takes over most of its primary credits, or is removed when it held none. An artist match whose ID another artist holds becomes a merge into that holder.

### Apply

`ApplyMatchHandler` handles `ApplyMatchCommand` and writes a match in one transaction, or nothing. Every MusicBrainz call runs before the transaction: a manual apply looks the candidate up again by its ID and compares it with the item as stored, never with values the client sent, and a front cover the match sets is downloaded and stored as a file (`MatchCovers`). When the Cover Art Archive refuses the cover, with a client error other than 404, 408 and 429, a manual apply that ticked it answers 409 `cover_refused` before its transaction and writes nothing.

The transaction then takes its locks in the order every catalog writer takes them: the album row `FOR NO KEY UPDATE`; every artist and genre import key in one sorted pass; the rows of the artists the match may credit, merge, merge into or remove, `FOR NO KEY UPDATE` through `ArtistMergePortInterface::lockInIdOrder()`; the rows of the songs it writes, `FOR NO KEY UPDATE` in ID order. Under those locks it reads the item again and builds the comparison once more. Its last step merges and removes artists, and it takes two more locks for that. `ArtistMergePortInterface::lockUncredited()` raises the lock to `FOR UPDATE` on those artists that the new credits left without any, and `lockMemberRows()` takes their plays, loves, ratings and recommendations, in the order an account deletion locks a member's. `lockInIdOrder()` takes no plays: a hand change to credits calls it before it locks a song's row, and holding plays there it could wait in a cycle with an album merge that holds the song.

A member's first play of a song refers to its artist, and so does a love or a rating; the foreign key takes `FOR KEY SHARE`, which passes `FOR NO KEY UPDATE`. So a first play, and a love or rating of the artist or the album, waits for an apply only when the artist is one that the apply merges or removes, and only for that last step. A love or rating of a song that the apply compares waits until the apply has committed, because it locks its song `FOR SHARE`: an album merge could otherwise delete the song under it. It took 65 ms for 5 merged artists and 137 ms for 14, in transactions of a quarter and of half a second (the median of the matches of albums with 15 and 42 songs, PostgreSQL 18, 2027-01-02). An apply also gives artists their MusicBrainz ID. The unique index of that column is partial, because an update of a column in a plain unique index locks the row `FOR UPDATE`.

Whoever changes an artist and stores a row that refers to it locks the artist first, as `SetCoverHandler` does. The other order would close a cycle with an apply that raises its lock.

A manual apply whose ticked rows no longer show what the admin saw, or whose comparison now needs a lock it did not take, writes nothing and answers 409 `match_stale`; a deadlock answers 409 `match_busy`.

#### Recording the applied match

The apply writes fields, IDs and the credits that change, records on each song the fields a match set in `songs.matched_fields` (`title`, `track`, `disc`, `year`, and `credits` when it set the credits), and records an album's release in `albums.release_mbid` with the time in `albums.matched_at`. It sets `songs.match_checked_at` on every song the candidate was compared with, paired with a track or not, under the song row locks it took for them; a song apply sets it on its song.

The column is bookkeeping, which the live-update capture does not watch. The apply then merges or removes the artists the new credits left without any. A manual album apply also deletes the album's match state, which takes it off the review list. Covers that merges, removals or a replaced cover free are discarded after the commit. A manual album apply that leaves the album with a release then calls `AlbumMatchRequestInterface::requestAfterImport()`: a song an import committed after the apply read the album was not compared, and the request that import made went with the match state.

The call requests only while `metadata.auto_sync` is on and only when a song of the album has a null `match_checked_at`; a failure is logged and the apply stands. An album left without a release is not requested, so a search does not match over the admin's choice. Last, an album or song apply passes the artists its resolver call created with a MusicBrainz ID or gave one to `ArtistSyncRequestInterface::requestAfterMatch()`, which queues their [artist sync](#artist-sync) whatever the setting says; an artist apply queues none.

#### Automatic application

`ApplyMatchCommand::automatic()` carries the candidate the album match queue decided on. An automatic apply writes no admin ticks: it fills every MusicBrainz ID, field and cover that is empty and unlocked, writes every credits row that changes, and applies the merges and removals those credits cause. An apply to an album that held the release when the matcher read it (`releaseIdSeen`) matches the album's new songs and leaves the album's own credits row out (`MatchTicks::automatic()` with `ofMatchedAlbum`), and with it every merge or removal that needs that row, so credits an admin kept or changed by hand stay; it still fills the album's empty fields and a missing cover.

Under its locks it also checks the songs the candidate compared: when one carries `match_checked_at` by then, because another match compared it, or when the songs as read under the locks pair with the release differently within the length tolerance (`TrackPairs::withinLengthTolerance()`), for example after a retag, it writes nothing and answers stale, and the queue retries the album after 15 minutes. A cover the Cover Art Archive refuses does not stop it: the match is applied without the cover, and its result and its log entry say that the cover was refused.

It reports to the queue how it ended.

#### Artist merges and removal

`ArtistMergePortInterface`, implemented by `ArtistMergeService`, runs inside the caller's transaction after the caller took the import keys and called `lockInIdOrder()`. Both first lock the artist that goes `FOR UPDATE`. A merge therefore waits for a credit or a play that another session is storing for it, and moves it too. A merge moves the source artist's credits, keeping the stronger role where both artists hold a song or album, and its play history, loves and artist recommendations, through ports of Activity and Recommendation, dropping rows that would collide; the target keeps its cover, else takes the source's. A removal deletes the artist with its credits, loves and recommendations, and its play history stays without an artist. Both write through statements and release the managed entities they make stale.

### Album match queue

`album_match_states` holds at most one row per album. A `requested` row carries the request's `source`, `ingest` or `admin`, and its `due_at`; a `needs_review` row carries the review's `reason`, `best_score`, `checked_song_count` and `checked_at`. A `requested` row that a run holds also carries the run's match claim, `claim_id` and `claim_expires_at`, and in `next_due_at` the due time of a request made during the claim; `chk_album_match_states_claim` allows a claim only on a `requested` row and `next_due_at` only beside a claim. The mark lives in its own table rather than an album column because the album capture trigger would publish it to every library reader; its rows publish live changes to admins only. The capture leaves the three claim columns out, so a claim publishes no live update.

#### Requesting a match

`AlbumMatchRequester` implements `AlbumMatchRequestInterface`. `FilesDiscoveredHandler` calls `requestAfterImport()` for the albums a message touched once their songs are committed; it does nothing while `metadata.auto_sync` is off, and its requests fall due after 300 seconds, so that an album's other discs land first. `RequestAlbumMatchHandler` calls `requestForAdmin()` for each `SyncAlbumMessage` the library and genre syncs dispatch; that request falls due at once whatever the setting says. Both skip a matched album whose songs all carry `match_checked_at`. `requestAfterImport()` also skips an album marked for review whose song count is still the one the matcher checked, unless files modified since that check name a release by its ID, barcode or catalogue number: their owner may have tagged them because of it. A full rescan therefore leaves the review list as it is.

A request for an album that already waits keeps the earlier due time, and an admin request stays an admin request. `AlbumMergeService` also calls `requestAfterImport()`, for the target album once the merge has committed: `Song::moveToAlbum()` clears `match_checked_at` on each song the merge moves, and the song keeps its recording ID and the fields a match set. That request is best-effort; a failure is logged and the merge stands.

`ApplyMatchHandler` calls it after a manual album apply, as [Apply](#apply) describes. A request for an album a run holds waits beside the claim instead: it leaves `due_at` and the claim alone, keeps in `next_due_at` the earliest due time asked for meanwhile, and queues no run, because the run that holds the album brings one when it ends its claim.

#### Scheduling the queue

`DrainAlbumMatchesMessage` runs on `async`, one album per message, and each run queues the next, so the runs form a chain. `AlbumMatchQueueChain` keeps one chain: the message carries the chain's token, and the application cache holds the current token for as long as the chain's next run needs, plus a margin. A run without a token starts a chain in place of any other, and a run whose chain was replaced ends without matching or queuing a successor.

A request that brings an album's due time forward dispatches a run without a token, delayed until the request falls due, unless another request falls due at or before it. That earlier request's run, or the chain waiting for the earliest due time, reaches this one as well. A request parked for a later retry counts only when it falls due first, so it holds back no other album.

A request a run holds counts from its claim's expiry. Each request writes its row and then looks for others, while a run removes or marks its album and then looks for what is left, so of a request and a finishing run that overlap, at least one sees the other's write. When nothing is left to wait for, the chain releases the queue.

#### Claiming and finishing a request

`DrainAlbumMatchesHandler` claims the request that has been due longest in one statement, `FOR UPDATE SKIP LOCKED`: it writes a claim ID of its own and an expiry 15 minutes ahead on the database clock (`clock_timestamp()`), and never touches `due_at`. While the claim is live no other run takes the request. The run ends its claim by naming the album and the claim ID, each outcome in one statement that also decides on `next_due_at`: when a request waited there, the album waits for a match again from that request's due time, whatever the match found.

Only an outage drops that request, because the album keeps its earlier due time. A claim that no longer holds the album, because another run took the request after the claim lapsed, a request ended the lapsed claim, or the state was removed, changes nothing. A run that died leaves its album held until the claim lapses, and another run then matches the album again.

A song committed while a match runs was not compared, so it keeps a null `match_checked_at` and a later run pairs it. Runs of an old and a new chain can overlap until the old chain's next run ends, and every MusicBrainz call still waits for the shared rate limit. Live claims keep the runs on different albums. Each apply takes the album's row lock and checks the album's release again before it writes.

#### Choosing a release

The run removes every import request when it claims one while `metadata.auto_sync` is off. Otherwise `AutomaticAlbumMatcher` matches the album. An album without a release whose files name one is matched with it when `MatchConfidence::fitsNamed()` finds a track within the pairing tolerance for every song; score and lead guard against a wrong guess and are not asked, and an album that lacks tracks of the release also needs a title that resembles the release's. Any other album without a release runs the album search a candidate list runs for the album's own title, the second search included, and `MatchConfidence` decides: the best release, together with its twin editions that score within the lead and agree on every track's title, artist credit and length in track order, apart from case and punctuation, however their discs split the tracks, is confident when it has the album's track count, pairs every track within 3 seconds, scores at least 90 and leads the next release by at least 10.

The candidate stands for the twin that keeps the most songs at their own disc and number, the earliest released of those: it is the release recorded, and its tracks give each song its disc and number. A recording ID is written where every twin has the same one at that place in the track order. A matched album looks up only its stored release and pairs against it the songs whose `match_checked_at` is null.

Such a song keeps its pair only when both lengths are known and differ by at most 3 seconds; any other is left unpaired, so the apply marks it as compared and writes nothing to it. When the album is matched, or no longer exists, its request is removed; an album that needs review is marked with the reason, the best score and the song count checked.

Removing the request is one `MERGE`, because a request can commit between the statement's snapshot and its write: under READ COMMITTED `MERGE` evaluates its `WHEN` clauses again on the row as that request left it and keeps the album waiting, where a `DELETE` and an `UPDATE` in one statement leave the row claimed until the claim lapses (`AlbumMatchClaimRaceTest` runs the race in two sessions).

#### Retrying failed work

An apply that met changed rows (`match_stale`) or a deadlock gives back only that album's request, due again in 15 minutes, and a MusicBrainz refusal (`musicbrainz_rejected`) during the search or a lookup gives it back due in 6 hours; the queue goes on with the next album. A real outage, where MusicBrainz or the Cover Art Archive gives no usable answer, gives the request back with its due time and pauses the whole queue for 5, 15 and 60 minutes, then hourly. A cover the Cover Art Archive refuses during the apply is no outage: the album counts as matched. A matcher failure is logged, and its request is given back due an hour later. While requests wait, the run queues the next one a second later, or when the next request falls due.

A run lost to a failed dispatch, or to a message that used up its retries, would leave every request waiting. The scheduled job "Recover the album match queue", seeded by a migration with the expression `*/10 * * * *`, runs `RecoverAlbumMatchQueueCommand`: when a request is due and no chain holds the queue, `RecoverAlbumMatchQueueHandler` logs a warning and dispatches a run without a token, which starts a new chain. A chain that was only late gives way to the new one at its next run.

#### Reading the review list

`ListMatchReviewsHandler` pages through the `needs_review` rows with `MatchReviewReadInterface`, one SQL statement per page, the most recently checked first; its cursor holds the check time and the album's public ID.

### Artist sync

An artist sync fills an artist's empty, unlocked details from MusicBrainz, looked up by the MusicBrainz ID the artist holds: sort name, type, country, disambiguation and the two ends of its life span. It never writes the name or the ID, and it never looks an artist up by name. Metadata's `SyncArtistMessage` carries one artist, the run of the admin sync that queued it or none, and the outages it met in a row; `SyncArtistsMessage` is the artist part of an admin sync. Both are routed on `async` (`metadata.sync_artist` and `metadata.sync_artists`) and handled in Catalog.

Three producers queue `SyncArtistMessage` through `ArtistSyncQueue`:

- `ApplyMatchHandler`, after an album or song apply commits, through `ArtistSyncRequestInterface::requestAfterMatch()`, whatever `metadata.auto_sync` says.
- `FilesDiscoveredHandler`, after each batch commits, through `ArtistSyncRequestInterface::requestAfterImport()`, only while `metadata.auto_sync` is on.
- `QueueArtistSyncsHandler`, which handles `SyncArtistsMessage`: it pages through the artists with a MusicBrainz ID and an empty, unlocked field among the six (`Artist::SYNCED_DETAILS`, `ArtistPortInterface::identifiedWithMissingDetailsAfter()`), once for the catalog, and checks the job's cancellation before each artist.

`ArtistSyncRequester` implements the interface. `requestAfterImport()` reads the setting when it has an artist to queue, and `requestAfterMatch()` does not read it. The requester runs outside any transaction and reads no catalog row, so it takes no lock; a failure is logged with the artists it did not queue and changes nothing the apply or batch wrote. The resolver's report comes from its own write (`ArtistIdentityResolverInterface::resolveReporting()`), not from a read after the commit, which could not tell an ID the transaction gave from one the artist already held.

#### Pacing artist syncs

`QueuedArtistSyncsInterface`, implemented by `RedisQueuedArtistSyncs` under the key prefix `catalog:artist_sync`, keeps four kinds of expiring entries: a queued mark per artist, so no producer queues an artist twice; an answer mark per artist and MusicBrainz ID for 30 days, so an artist given another ID is asked about the new one; the run records of admin syncs; and the shared due times. One Lua script checks the marks, sets the artist's mark and moves the due time, so each fill falls due `ArtistSyncQueue::SPACING_MS` (2,000 ms) after the latest one reserved, whoever queued it, or at once when none is pending. A fill that pauses after an outage for longer than the queue is takes its due time from a second key, two seconds after the latest paused fill, so that no fill queued later waits behind the pause. A queued mark holds the run that queued the artist and lasts until a day after its fill is due. Only that run's fill removes it, and once the run is cancelled, the next producer that queues the artist takes the mark over. A lost store asks every artist again at its next producer, which costs requests and writes nothing wrong.

#### Applying artist details

`SyncArtistHandler` asks MusicBrainz only for an artist that holds an ID, misses an unlocked detail, and has no answer mark for that ID, with `MusicBrainzSlotWait::Unbounded`. Then, in one transaction, it locks the artist's row through `ArtistPortInterface::lockForChange()`, reads the artist again, and writes only when the artist exists and still holds the ID that was looked up. The lock is `FOR NO KEY UPDATE`, so a member plays and loves the artist's songs meanwhile. The fields come from `MatchTicks::automatic()` over `MatchComparisonBuilder::artist()`, limited to the six, and `ArtistMatchWriter`, the writer an artist match uses, writes them; the comparison's merge actions are ignored, so a sync never merges an artist, and nothing is saved when nothing is filled. The row is the only lock of this transaction, so it cannot wait in a cycle. A second transaction links the artist to its person (`PersonArtistLinkPortInterface::reconcile()`): it takes the keys of the person's identifiers first and then the artist, because a video match can hold those keys for seconds. Whoever locks persons and artists takes the gate of the persons (`PersonWriteLock`) before an artist: merges of artists and the commands `link-artist` and `unlink-artist` do too. When that fails, the message is delivered again. Every expected outcome ends the message with a log entry and no exception, so a sync adds no failed job to the metadata status:

| MusicBrainz answer | What the handler does |
|--------------------|-----------------------|
| The artist with the stored ID | Fills, then sets the answer mark once the write committed; a write that fails sets none, so the retry asks again |
| 404 | Writes nothing, sets the answer mark |
| `MusicBrainzMerged`, or a record of another ID | Writes nothing and merges nothing, logs both IDs, keeps the stored ID, sets the answer mark |
| `MusicBrainzRejected` | Writes nothing and sets no mark, because a refusal can end; the next producer that queues the artist asks again |
| `MusicBrainzUnavailable` | Queues the same fill again with its run, no sooner than 5, 15 and then 60 minutes, renewing the queued mark, which goes when the bus refuses the message; at the fourth outage in a row it ends, and the next admin sync asks again |

A fill whose run is recorded as cancelled ends without a request. `QueueArtistSyncsHandler` records its run cancelled when its job is cancelled while it queues, and records the run against its job when it finishes, so cancelling the finished job through the job monitor (`QueuedJobWorkInterface`) cancels the run until a day after its last fill was due. Cancelling a run sets the shared due times back to now, since the run's fills still queued make no request; a fill another producer queued meanwhile may then share a two-second step with a new one, which the shared MusicBrainz limit still spaces a second apart.

MusicBrainz answers the lookup of an artist ID it merged into another artist with a permanent redirect to the surviving artist's lookup. `MusicBrainzAdapter::fetchArtist()` does not follow it and answers `MusicBrainzMerged`, naming both IDs. `MusicBrainzAnswer` turns that answer into the 404 `candidate_not_found` of the artist comparison and apply, so an admin re-identifies such an artist by searching in the match dialog.

## Video Matching

[`VideoMatchRequester`](../../../src/Catalog/Application/Service/VideoMatch/VideoMatchRequester.php) finds the titles affected by committed video imports or sidecar observations. It records work for unmatched titles in `video_match_states` and dispatches a drain message when work is ready. When no provider can serve a title, the request awaits a provider. [`RecoverVideoMatchQueueHandler`](../../../src/Catalog/Application/MessageHandler/RecoverVideoMatchQueueHandler.php) revisits waiting and overdue requests. A series can already show the episodes placed from its filenames while matching waits.

[`AutomaticVideoMatcher`](../../../src/Catalog/Application/Service/VideoMatch/AutomaticVideoMatcher.php) tries the library's saved provider order. Folder tags and usable NFO IDs support direct identification. A search candidate needs a score of at least 90 and a lead of at least 10 points, when there is a runner-up. The score uses title and year, with episode fit for a series. A failed provider can pause matching until its retry time. The review queue records unresolved titles and files and reports provider pauses. See [`VideoMatchConfidence`](../../../src/Catalog/Application/Service/VideoMatch/VideoMatchConfidence.php) and [`DrainVideoMatchesHandler`](../../../src/Catalog/Application/MessageHandler/DrainVideoMatchesHandler.php).

The matcher obtains provider data before [`VideoMatchApply`](../../../src/Catalog/Infrastructure/VideoMatch/VideoMatchApply.php) locks the live claim and its title. The guarded transaction writes match identity, placement changes and metadata. For series, placements keep the provider episode identity through renumbering. If episode rows merge, Activity moves their watched marks while the placements change. The watched mark belongs to the episode or movie. Resume belongs to the video file.

A player that opened an episode before its merge goes on with the former public ID. `merged_tv_episodes` therefore keeps it. The details of an episode, the file that it plays, and a member's progress and marks find the episode that stayed; other lookups do not.

[`VideoMatchRefresh`](../../../src/Catalog/Application/Service/VideoMatch/VideoMatchRefresh.php) loads the title using its saved provider and entry ID. Both the scheduled refresh and the admin metadata sync queue this operation. If the saved ordering disappears, refresh keeps the current placements and raises an ordering review. See the [scheduler entry](../../../migrations/Version20261223210000.php) and the [metadata sync handler](../../../src/Metadata/Application/MessageHandler/SyncLibraryHandler.php).

[`VideoMatchAdminService`](../../../src/Catalog/Application/Service/VideoMatch/VideoMatchAdminService.php) serves the admin routes and console commands. A manual ordering change preserves hand-assigned files. An explicit re-match resets the ordering to the incoming provider's default and returns manual file assignments to review. A library re-match first reports affected counts and skips titles matched by hand unless the operator opts in. The [review command](../../part-1-operator-guide/commands/app-video-match-reviews.md) reads the review queue.

### Credits of the episodes

A long series credits thousands of people in its episodes, and to write them takes much longer than the match. [`EpisodeCredits`](../../../src/Catalog/Infrastructure/VideoMatch/EpisodeCredits.php) therefore writes them after the match has committed, about four episodes in each transaction. A match with another entry removes the former credits in its own transaction, and until the new ones are written the episodes have none.

The match sets `credits_due_at` of its `video_match_states` row 15 minutes ahead, and the last part clears it. Each part locks the series and goes on only while the row has the time that its match set, so another match, or a refresh that took over, ends it. When a worker ends in between, `RecoverVideoMatchQueueHandler` finds the row and queues a refresh of the series, which writes the credits that are missing. While the provider is away, the next refresh comes after an hour and then after as long as the match is old, at most a week. When the provider has no such entry, the refresh clears the time. A re-match by an administrator runs in the web server and only queues that refresh.

### Locks of a match

A member plays, marks and reports progress while a match, a refresh or an import changes the title. Only when the match merges episodes or moves a file to another one do writes about that series wait, for the last statements of the match. The lookup of a member's write (`WatchableTitleLookup`) and the jobs lock the same rows in modes that go together:

| Rows | A job | A member's write |
|------|-------|------------------|
| Movie or series | `FOR NO KEY UPDATE`, through `lockForPlacement()` and `lockSeriesForPlacement()` | `FOR KEY SHARE`, for which a deletion waits |
| Which files belong to which episodes of a series | `EpisodeMoveLock::hold()`, an exclusive advisory lock on the series, behind all other writes of the match and only when files move or episodes merge (`lockForMove()`) | `EpisodeMoveLock::share()`, and then it reads the episodes and files |

- Two writes of one member about one title take turns with an advisory lock on both, because progress and a mark lock the member's rows in different orders. Members do not wait for each other.
- A write that meets a merge waits, and then lands on the episode that stays. A mark that was written first goes along with the merge.
- The lock is one for the series and not one for each episode, because a write can be about two episodes: the one that ends and the next one. With row locks such a write and a match that moves both could each wait for the other.
- A match can give every episode of a series another number, and no member waits for that. PostgreSQL takes the columns of a unique index for a key that foreign keys can refer to, and locks a row whose key changes as a deletion does. A partial index is no such key, and therefore `uniq_tv_episodes_season_id_episode_number` has the condition `season_id IS NOT NULL`.
- The folder of a series is part of a unique key, and a change of it locks the row as a deletion does. An import therefore gives a renamed series its new folder last. [Renamed folders](catalog-imports.md#renamed-folders-of-series-and-movies) says who gets which folder.

`MembersBesideJobsTest` signs in, plays, marks, loves and subscribes in a second session before each commit of the jobs. `EpisodeMergeRaceTest` lets a member's writes and a merge meet in both orders.
