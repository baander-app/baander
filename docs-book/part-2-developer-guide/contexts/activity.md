# Activity

The Activity context tracks user listening and viewing history — what users play, when, and what they love — and computes play analytics. It provides the data for recently played items, loved items, and administrator activity reports.

## Domain Models

| Model | Kind | Purpose |
|-------|------|---------|
| `MediaActivity` | Aggregate root | Per-user, per-item activity record, one row per user and song by the unique index `uniq_media_activities_user_id_song_id` (`activityType` in `['play', 'skip']`, `songId`, `albumId`, `artistId`, `movieId`, `playCount`, `lastPlayedAt`, `lastPlatform`, `lastPlayer`, `recentPlayIds`). Loves are not activities: `LovePortInterface` stores them in the love tables |

No value objects.

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `RecordPlayCommand` | `RecordPlayHandler` | Adds a play to the member's row of the song or movie ([Recording a play](#recording-a-play)) |
| `RecordPartyHistoryCommand` | `RecordPartyHistoryHandler` | Writes a party item that played to its end into the history of the members who followed it, each with `party.count_in_history` on and the item in one of their own libraries: marks a video's episodes or movie watched and clears their resume positions, or records a play of a song through `RecordPlayCommand`. `PartyHistoryListener` dispatches it when the outbox relay replays Party's `PartyItemCompleted` ([Party History](party.md#party-history)) |

### Recording a play

Plays of one song that arrive together all count. In one transaction, `RecordPlayHandler` locks the member's row of the song `FOR UPDATE` through `SongPlayRowsInterface::lock()`, reads the count after the lock is granted, adds the play and writes the row. A member without a row gets one from `insertUnlessStored()`, an insert with `ON CONFLICT DO NOTHING`. When another session stored the row first, the insert stores nothing and the handler starts again with that row, at most three times. Only the first play locks the song, `FOR KEY SHARE` through its foreign key, so no play waits for a scan or an import.

A client that could not report a play at once sends it later with `playedAt`, the time it began. The count goes up, and the last play stays as it is when it is newer. A `playId` has a play count once that is sent again because its answer was lost: the row keeps the IDs of its latest 20 plays in `recent_play_ids`, and the handler looks the ID up under the row's lock, so two requests at the same time count once too.

A play that is reported late can name an album or artist that a merge has removed since. `POST /api/activity/play` accepts it: a first play whose album no longer exists, or lies outside the member's libraries, takes the song's own album, and one whose artist or movie no longer exists is stored without it. A play of a song that no longer exists raises `NotFoundException`, and one of a deleted account `MemberGoneException`. The insert locks the named album before the row exists, because an album merge holds the album when it locks its duplicates. Movie plays take turns under an advisory lock instead (`MovieActivityWrite`).

`RecordPartyHistoryHandler` records one song for several members in one transaction. It locks all their rows in one statement first, in ID order as the merges do. For a video it takes the members in the order of their IDs, because each member's writes about one title take turns ([Locks of a match](catalog-matching.md#locks-of-a-match)).

## Ports

| Port | Purpose |
|------|---------|
| `ActivityPortInterface` | Application port for activity operations (`ActivityService`) |
| `ActivityAnalyticsPortInterface` | Summary, top tracks, top artists, and user engagement metrics over a date range (`ActivityAnalyticsRepository`) |
| `ActivityIdentityProjectionPortInterface` | Resolves library read scopes (`LibraryReadScope`) and user and artist `PublicId` values from UUIDs (`ActivityIdentityProjection`) |
| `ArtistActivityMergePortInterface` | Published contract for Catalog's artist merge (the `Activity Artist Merge Contract` Deptrac layer): points a merged artist's activities, loves and ratings at the artist it merges into; a member who loves or rated both keeps the target's love or rating and its time. Its `lock()` first locks the plays, loves and ratings of the artists a merge or removal changes, in the order an account deletion locks a member's (`ArtistActivityMerge`) |
| `AlbumActivityMergePortInterface` | Published contract for Catalog's album merge (the `Activity Album Merge Contract` Deptrac layer): points every activity, love and rating of the merged album at the target, and folds the plays of a duplicate song into the kept song, leaving each user one row with the play counts added and the latest last-played time with its platform and player. The duplicate's loves and ratings go to the kept song; a member who loves or rated both keeps the kept song's love or rating and its time. Its `lock()` first locks every play, love and rating the folds and the album move change, in the order an account deletion locks a member's (`AlbumActivityMerge`) |
| `MusicDeletionLockPortInterface` | Published contract for Catalog's deletion of an album or a song (the `Activity Music Deletion Contract` Deptrac layer): before the row goes, locks every play, love and rating that names the album or one of its songs, in the order an account deletion locks a member's (`MusicDeletionLock`) |
| `SongPlayRowsInterface` | The one play row a member has per song: locks and reads the rows of several members, and stores a first play unless another session did (`MediaActivityRepository`) |
| `LovePortInterface` | Published contract for a member's loves of songs, albums, artists, movies and magazine titles (the `Activity Member Mark Contract` Deptrac layer, with `LoveKind` and `MemberGoneException`): sets and unsets a love, tells which of a list of items the member loves, and pages the member's loves of one kind, newest first. A set requires the caller to hold the item's row lock (`FOR SHARE` on a song, `FOR KEY SHARE` on an album, artist or movie); it raises `NotFoundException` when the item no longer exists and `MemberGoneException` when the member's account was deleted (`LoveStore`) |
| `RatingPortInterface` | Published contract for a member's ratings of songs, albums and artists, from 1 to 5 (the same Deptrac layer, with `RatingKind`): sets a rating in place of an earlier one, removes it, reads the member's ratings of a list of items, and pages the member's best-rated albums within a library scope: by rating, then the latest, then the higher ID. A set needs the same row lock and raises the same exceptions as a love's. No method answers for more than one member (`RatingStore`) |
| `SavedPlayQueueInterface` | Published contract for the play queue a member's clients hand to each other (the `Activity Saved Play Queue Contract` Deptrac layer, with `SavedPlayQueue`): finds, saves and clears the member's one queue (`SavedPlayQueueStore`) |

## API Endpoints

All endpoints are prefixed with `/api` and served by `ActivityController`, `UserRecentController`, and `ActivityAdminController`.

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/activity/history` | List play history (offset-paginated with `limit` and `offset`); each row's `love` says whether the member loves the row's song or movie; `ActivityEnrichmentService` reads it through `LovePortInterface` |
| POST | `/api/activity/play` | Record a play (`PlayActivityRequest` → `RecordPlayCommand`); answers `204` without recording a song that is the current item of a party the caller takes part in, and `404` for a song or movie that does not exist or that the caller cannot see, also for a song deleted while the play is stored, but not for a missing album or artist |
| GET | `/api/user/recent` | List recently played items (`UserRecentController`; optional `limit` and `mediaType`) |
| GET | `/api/admin/activity/summary` | Play, track, artist, and listening-time summary (`ActivityAdminController`, `ROLE_ADMIN`; CLI: `app:activity:summary`) |
| GET | `/api/admin/activity/top-tracks` | Top tracks by play count (`ActivityAdminController`, `ROLE_ADMIN`; CLI: `app:activity:top-tracks`) |
| GET | `/api/admin/activity/top-artists` | Top artists by play count (`ActivityAdminController`, `ROLE_ADMIN`; CLI: `app:activity:top-artists`) |
| GET | `/api/admin/activity/engagement` | Active users, average plays, and average listening time (`ActivityAdminController`, `ROLE_ADMIN`; CLI: `app:activity:engagement`) |

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Shared | `Uuid`, `PublicId`, `LibraryReadScope` |
| Depends on | Catalog | `SongPortInterface`, `AlbumPortInterface`, `ArtistPortInterface`, `MoviePortInterface`, `SongAvailabilityPortInterface`; `MediaActivityEntity` references `SongEntity`, `AlbumEntity`, `ArtistEntity`, and `MovieEntity` |
| Depends on | Auth | `AuthenticatedUserIdentityInterface`; `MediaActivityEntity` references `UserEntity` |
| Depends on | Library | `LibraryReadScopeProviderInterface` in `ActivityEnrichmentService` |
| Depends on | Media | `ImagePortInterface` in `ActivityEnrichmentService` |
| Depends on | Party | `PartyItemCompleted`, replayed from the outbox, for party history; `WatchMembershipPortInterface` to drop a play of the song a party is playing |
| Depends on | UserPreference | `UserSettingsContractInterface` for the `party.count_in_history` setting |
| Depended on by | Recommendation | Uses activity data (`ActivityPortInterface`) for suggestions |
| Depended on by | Catalog | `MemberLove` sets, unsets and reads a member's loves through `LovePortInterface`, and `MemberRating` sets a member's ratings through `RatingPortInterface`. `ArtistMergeService` and `AlbumMergeService` keep play history, loves and ratings with the artist, album and song that survive a merge, through the two merge ports, as statements inside the merge's transaction. The Subsonic-compatible API reads ratings through `RatingPortInterface` and keeps a member's play queue through `SavedPlayQueueInterface` |
| Depended on by | Reading | `SetPublicationLoveHandler` and `ReadingCatalogQuery` set, remove and read a member's loves of titles through `LovePortInterface` |
| Depended on by | Books | `SetBookLoveHandler` and `BookCatalogQuery` do the same for books, and a join of two books moves their loves with `move()` |

`ActivityIdentityProjection` (`ActivityIdentityProjectionPortInterface`) resolves user and artist `PublicId` values from database tables without importing foreign repositories, following the same public-identity projection pattern as `Radio` (`RadioPublicIdentityInterface`) and `Party` (`PartyPublicIdentityPortInterface`).

## Infrastructure

| Component | Type | Purpose |
|-----------|------|---------|
| `MediaActivityEntity` | Doctrine entity | ORM mapping for media activity |
| `MediaActivityRepository` | Doctrine repository | Persistence implementation (`MediaActivityRepositoryInterface`, `SongPlayRowsInterface`) |
| `ActivityService` | Port implementation | Implements `ActivityPortInterface` |
| `ActivityEnrichmentService` | Service | Batch-resolves songs, albums, cover images, artist names, movies, and song availability for activity responses. It names only items inside the viewer's current library access: it filters the album and movie maps through the viewer's `LibraryReadScope` and keeps a song only when its album survives. An activity whose song, album or movie lies outside that access keeps its own fields, such as play count and last played time, but carries null item IDs, titles, cover and poster and `songAvailable: false`, and its artist is named only alongside a readable item. History pages keep their size |
| `ActivityAnalyticsRepository` | Doctrine repository | Implements `ActivityAnalyticsPortInterface` |
| `ActivityIdentityProjection` | Port implementation | Implements `ActivityIdentityProjectionPortInterface` |
| `LoveStore`, `RatingStore` | Port implementations | Implement `LovePortInterface` over the `song_loves`, `album_loves`, `artist_loves`, `movie_loves`, `publication_loves` and `book_loves` tables, and `RatingPortInterface` over `song_ratings`, `album_ratings` and `artist_ratings` |
| `MemberItemTable` | Infrastructure helper | The statements both stores share for a table whose primary key allows one row per item and member. Its `move` serves the merge adapters: it deletes the source's rows held by members who also have one of the target and points the rest at the target, and it repeats both statements from a savepoint when a row of the target committed meanwhile breaks the primary key (`UniqueConflictRetry` in Shared, which the fold of plays uses too) |
| `SavedPlayQueueStore` | Port implementation | Implements `SavedPlayQueueInterface` over `saved_play_queues`, one row per member. The songs are a `jsonb` list of IDs without foreign keys: a queue may repeat a song, and a reader drops the songs that are gone. An album merge therefore leaves a queue's duplicate songs out of the loaded queue instead of pointing them at the kept song |
| `ActivityAccountDeletionLock` | Port implementation | Implements Shared's `AccountDeletionCascadeLockInterface`: before a deleted user's row cascades to them, locks the user's plays in ID order, then the user's song, album and artist loves and then the ratings in the same order of kinds, each in item order ([account security](auth-account-security.md)) |
| `SongLoveEntity`, `AlbumLoveEntity`, `ArtistLoveEntity`, `MovieLoveEntity`, `PublicationLoveEntity`, `BookLoveEntity` | Doctrine entities | Read-only mappings of the love tables, kept for schema comparison; only `LoveStore`'s SQL writes the tables. Deleting an item or a member deletes its loves (`ON DELETE CASCADE`) |
| `SongRatingEntity`, `AlbumRatingEntity`, `ArtistRatingEntity` | Doctrine entities | The same for the rating tables, which `RatingStore` writes. They publish no live update, because no page shows a rating |

### Console Commands

| Command | Class | Purpose |
|---------|-------|---------|
| `app:activity:summary` | `ActivitySummaryCommand` | Show total plays, distinct tracks and artists, and listening time over a date range (`--from`, `--to`, `--json`) |
| `app:activity:top-tracks` | `ActivityTopTracksCommand` | List the most played tracks over a date range (`--from`, `--to`, `--limit`, `--json`) |
| `app:activity:top-artists` | `ActivityTopArtistsCommand` | List the most played artists over a date range (`--from`, `--to`, `--limit`, `--json`) |
| `app:activity:engagement` | `ActivityEngagementCommand` | Show active users, average plays per user, and average listening time per user over a date range (`--from`, `--to`, `--json`) |
