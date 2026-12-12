# Activity

The Activity context tracks user listening and viewing history — what users play, when, and what they love — and computes play analytics. It provides the data for recently played items, loved items, and administrator activity reports.

## Domain Models

| Model | Kind | Purpose |
|-------|------|---------|
| `MediaActivity` | Aggregate root | Per-user, per-item activity record (`activityType` in `['play', 'love', 'skip']`, `songId`, `albumId`, `artistId`, `movieId`, `playCount`, `love`, `lastPlayedAt`, `lastPlatform`, `lastPlayer`) |

No value objects.

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `RecordPlayCommand` | `RecordPlayHandler` | Records a play event |
| `ToggleLoveCommand` | `ToggleLoveHandler` | Toggles the loved/favorite state on a play |
| `RecordPartyHistoryCommand` | `RecordPartyHistoryHandler` | Writes a party item that played to its end into the history of the members who followed it, each with `party.count_in_history` on and the item in one of their own libraries: marks a video's episodes or movie watched and clears their resume positions, or records a play of a song through `RecordPlayCommand`. `PartyHistoryListener` dispatches it when the outbox relay replays Party's `PartyItemCompleted` ([Party History](party.md#party-history)) |

## Ports

| Port | Purpose |
|------|---------|
| `ActivityPortInterface` | Application port for activity operations (`ActivityService`) |
| `ActivityAnalyticsPortInterface` | Summary, top tracks, top artists, and user engagement metrics over a date range (`ActivityAnalyticsRepository`) |
| `ActivityIdentityProjectionPortInterface` | Resolves library read scopes (`LibraryReadScope`) and user and artist `PublicId` values from UUIDs (`ActivityIdentityProjection`) |
| `ArtistActivityMergePortInterface` | Published contract for Catalog's artist merge (the `Activity Artist Merge Contract` Deptrac layer): points a merged artist's activities at the artist it merges into (`ArtistActivityMerge`) |
| `AlbumActivityMergePortInterface` | Published contract for Catalog's album merge (the `Activity Album Merge Contract` Deptrac layer): points every activity of the merged album at the target, and folds the plays of a duplicate song into the kept song, leaving each user one row with the play counts added, the latest last-played time with its platform and player, and loved when any row was (`AlbumActivityMerge`) |

## API Endpoints

All endpoints are prefixed with `/api` and served by `ActivityController`, `UserRecentController`, and `ActivityAdminController`.

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/activity/history` | List play history (offset-paginated with `limit` and `offset`) |
| GET | `/api/activity/loved` | List loved/favorited items |
| POST | `/api/activity/play` | Record a play (`PlayActivityRequest` → `RecordPlayCommand`); answers `204` without recording a song that is the current item of a party the caller takes part in |
| POST | `/api/activity/love/{publicId}` | Toggle the loved flag on an activity (`ToggleLoveCommand`) |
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
| Depended on by | Catalog | `ArtistMergeService` and `AlbumMergeService` keep play history with the artist, album and song that survive a merge, through the two merge ports, as statements inside the merge's transaction |

`ActivityIdentityProjection` (`ActivityIdentityProjectionPortInterface`) resolves user and artist `PublicId` values from database tables without importing foreign repositories, following the same public-identity projection pattern as `Radio` (`RadioPublicIdentityInterface`) and `Party` (`PartyPublicIdentityPortInterface`).

## Infrastructure

| Component | Type | Purpose |
|-----------|------|---------|
| `MediaActivityEntity` | Doctrine entity | ORM mapping for media activity |
| `MediaActivityRepository` | Doctrine repository | Persistence implementation (`MediaActivityRepositoryInterface`) |
| `ActivityService` | Port implementation | Implements `ActivityPortInterface` |
| `ActivityEnrichmentService` | Service | Batch-resolves songs, albums, cover images, artist names, movies, and song availability for activity responses. It names only items inside the viewer's current library access: it filters the album and movie maps through the viewer's `LibraryReadScope` and keeps a song only when its album survives. An activity whose song, album or movie lies outside that access keeps its own fields, such as play count and last played time, but carries null item IDs, titles, cover and poster and `songAvailable: false`, and its artist is named only alongside a readable item. History pages keep their size |
| `ActivityAnalyticsRepository` | Doctrine repository | Implements `ActivityAnalyticsPortInterface` |
| `ActivityIdentityProjection` | Port implementation | Implements `ActivityIdentityProjectionPortInterface` |

### Console Commands

| Command | Class | Purpose |
|---------|-------|---------|
| `app:activity:summary` | `ActivitySummaryCommand` | Show total plays, distinct tracks and artists, and listening time over a date range (`--from`, `--to`, `--json`) |
| `app:activity:top-tracks` | `ActivityTopTracksCommand` | List the most played tracks over a date range (`--from`, `--to`, `--limit`, `--json`) |
| `app:activity:top-artists` | `ActivityTopArtistsCommand` | List the most played artists over a date range (`--from`, `--to`, `--limit`, `--json`) |
| `app:activity:engagement` | `ActivityEngagementCommand` | Show active users, average plays per user, and average listening time per user over a date range (`--from`, `--to`, `--json`) |
