# Metadata

The Metadata context reads external music data from Discogs, Last.fm, Spotify, MusicBrainz, TasteDive, and Cover Art Archive. It supplies video metadata from TMDB, TheTVDB, and local NFO files through `VideoMetadataPortInterface`. It handles cover art retrieval and parses audio tags through the [media metadata package](../../../packages/baander-media-metadata/README.md).

## Domain Models

| Model | Type | Purpose |
|-------|------|---------|
| `CoverArt` | Value Object | Typed cover art container (type, MIME, description, image data) |
| `ExtractedMetadata` | Value Object | Parsed audio tags from a media file |
| `MatchQuality` | Value Object | Match scoring between a scanned file and an external record |
| `MetadataMatch` | Value Object | A match result pairing a local file with an external record |

## Commands and Handlers

| Command / Message | Handler | Purpose |
|---------|---------|---------|
| `ExtractAlbumCoverCommand` | `ExtractAlbumCoverHandler` | Extract and store cover art from an album |
| `SyncMetadataCommand` | `SyncMetadataHandler` | The admin sync: without a source, one `SyncLibraryMessage` per library and one `SyncArtistsMessage`; with the `genres` source, only `SyncGenresMessage`. Returns the number of jobs queued |
| `SyncLibraryMessage` | `SyncLibraryHandler` | Queue a `SyncAlbumMessage` for every album in a library and, with `includeSongs`, a `SyncSongMessage` for each of its songs. Request a Catalog refresh for the library's matched movie and TV titles |
| `SyncAlbumMessage` | Catalog's `RequestAlbumMatchHandler` | Request the album's MusicBrainz match in Catalog's album match queue, as an admin request |
| `SyncArtistsMessage` | Catalog's `QueueArtistSyncsHandler` | Queue a `SyncArtistMessage` for every artist with a MusicBrainz ID and missing details |
| `SyncArtistMessage` | Catalog's `SyncArtistHandler` | Fill one artist's empty details from MusicBrainz by the ID it holds |
| `SyncGenresMessage` | `SyncGenresHandler` | Queue a `SyncAlbumMessage` for every album and a `SyncSongMessage` for each of its songs; returns the number queued |
| `SyncSongMessage` | `SyncSongHandler` | Add the genres of the MusicBrainz recording found for the song's title |

`SongMetadataEnricher` writes only genres through Catalog's ports. A forced run adds them the same way. Catalog matching is the only source of a song's recording ID. Catalog uses MusicBrainz for album matches and looks up artists by their stored MusicBrainz IDs. See [artist sync](catalog-matching.md#artist-sync).

Catalog owns video matching and persists the provider's answer. Metadata's `VideoMetadataPortInterface` returns a movie or series with its artwork and credits, and includes episode structure under the requested ordering for series. `SyncLibraryHandler` asks Catalog to queue matched titles through `VideoMatchRefreshInterface`. See [`VideoMetadataPortInterface`](../../../src/Metadata/Application/Port/VideoMetadataPortInterface.php) and [`SyncLibraryHandler`](../../../src/Metadata/Application/MessageHandler/SyncLibraryHandler.php).

## Album Syncs and Automatic Matching

Catalog owns MusicBrainz matching, the album match queue and the artist sync; see [Catalog](catalog.md). Metadata keeps four classes that Catalog reads, which form the `Metadata Sync Contract` Deptrac layer: `SyncAlbumMessage`, `SyncArtistsMessage`, `SyncArtistMessage` and `MetadataSettingDefinitions`, which defines the `metadata.auto_sync` system setting, labelled "Automatic MusicBrainz matching" and off by default. Metadata itself does not read the setting.

The library sync and the genre sync dispatch one `SyncAlbumMessage` per album on the Redis `async` transport. Catalog's `RequestAlbumMatchHandler` handles it by requesting the album's match as an admin request, which falls due at once whatever the setting says. Its `forceUpdate` flag, which the genre sync sets, changes nothing, because an automatic match only fills empty fields. Ingest requests automatic matches through Catalog's own `AlbumMatchRequestInterface`; nothing in Metadata takes part.

Without a source, the admin sync also dispatches one `SyncArtistsMessage` (`MetadataSyncOrchestrator::syncArtists()`), so it reports one job more than there are libraries. Catalog's handler queues one `SyncArtistMessage` per artist that holds a MusicBrainz ID and misses details, two seconds apart; an album or song match apply and an import queue the same message for the artists they identify. Both messages run on `async`, with the wire names `metadata.sync_artists` and `metadata.sync_artist`. The genre sync dispatches no artist sync.

The admin sync, `POST /api/admin/metadata/trigger-sync`, and `app:metadata:sync` dispatch `SyncMetadataCommand` and ignore the setting. The command runs it through `JobMonitorAdministrationInterface::runInline()`, which records the run in the job monitor. An unknown source is rejected with a 422 response or an invalid-input exit.

## Ports

| Port | Purpose |
|------|---------|
| `MetadataAdminPortInterface` | Sync status and provider list for the admin API and `app:metadata:status` and `app:metadata:providers` |
| `MediaFileMetadataInterface` | Reads the tags of a file inside a library and ranks candidate records against them, for the extract and match routes and `app:metadata:file:extract` and `app:metadata:file:match`. A path no library holds a file at, including a URL, gets the answer of a missing file |
| `MusicBrainzLookupInterface` | Published contract for Catalog matching and the artist sync (the `Metadata MusicBrainz Lookup Contract` Deptrac layer, with its DTOs in `Application/DTO/MusicBrainz/`): searches and looks up MusicBrainz releases, recordings and artists, and fetches a release's front cover from the Cover Art Archive. No method throws; each answer tells a missing record, a refused request and an outage apart, and an artist lookup also answers `MusicBrainzMerged` for an ID MusicBrainz merged into another artist. `MusicBrainzAdapter` implements it |
| `VideoMetadataPortInterface` | Searches or identifies titles through a named provider. Returns normalized IDs, metadata, artwork and credits, with episode structure for a series. The result distinguishes an absent title from a provider problem. |

## API Endpoints

All endpoints are prefixed with `/api`.

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/metadata/search/artist` | `MetadataSearchController` | Search external APIs for an artist |
| GET | `/api/metadata/search/album` | `MetadataSearchController` | Search external APIs for an album |
| GET | `/api/metadata/search/song` | `MetadataSearchController` | Search external APIs for a song |
| GET | `/api/metadata/browse/artist/{mbid}` | `MetadataBrowseController` | Browse MusicBrainz artist details |
| GET | `/api/metadata/browse/release-group/{mbid}` | `MetadataBrowseController` | Browse MusicBrainz release group details |
| POST | `/api/metadata/extract` | `MetadataSyncController` | Read the tags of a file inside a library; admin only |
| POST | `/api/metadata/match` | `MetadataSyncController` | Rank candidate records against the tags of a file inside a library; admin only |

The search and browse routes are open to any signed-in user. A MusicBrainz search or lookup there first spends the user's own allowance of one call per 10 seconds, the `musicbrainz_user` limiter keyed by user ID, and answers 429 when it is spent. It then waits at most 10 seconds for a turn under the `musicbrainz` limiter that every process shares, and answers 503 when no turn comes or the limiter state cannot be read. Discogs and Last.fm searches spend no allowance.

Extract and match open any path the server can read, so both need `ROLE_ADMIN`. A path with no file, or a file no tag reader supports, is rejected with 422. Both read files with the scan's own readers, so WAV and Opus files return their tags too.

### Admin — Metadata

Routes under `/api/admin/metadata` (controller `MetadataAdminController`, gated `ROLE_ADMIN`).

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| GET | `/api/admin/metadata/sync-status` | `MetadataAdminController` | Current enrichment/sync status |
| POST | `/api/admin/metadata/trigger-sync` | `MetadataAdminController` | Queue a sync for every library and an artist sync, or with `source: genres` only the genre sync; returns the number of jobs queued |
| GET | `/api/admin/metadata/providers` | `MetadataAdminController` | List providers with their server switch, credential status and attribution |
| PATCH | `/api/admin/metadata/providers/{provider}` | `MetadataAdminController` | Set the provider's server switch with an `enabled` boolean |

### Console Commands

| Command | Class | Purpose |
|---------|-------|---------|
| `app:metadata:sync` | `MetadataSyncCommand` | Queue a metadata sync for every library and an artist sync, or with `--source=genres` only the genre sync |
| `app:metadata:status` | `MetadataStatusCommand` | Show metadata sync status: track coverage, last sync time, and sync job counts by type |
| `app:metadata:provider:set` | `MetadataProviderSetCommand` | Change one provider's server-wide switch through the settings service |
| `app:metadata:providers` | `MetadataProvidersCommand` | List metadata providers and whether each one is enabled and configured |
| `app:metadata:file:extract` | `MetadataFileExtractCommand` | Read the tags embedded in a media file on the server |
| `app:metadata:file:match` | `MetadataFileMatchCommand` | Rank candidate records by how well they fit the tags of a media file on the server |

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Shared | Uses `Uuid` for identifiers, `PublicHttpClient` and `Async` for external HTTP calls, and `SettingDefinitionProviderInterface` to define `metadata.auto_sync` |
| Depends on | Catalog | Reads and updates albums, songs, and genres via `AlbumPortInterface`, `SongPortInterface`, and `GenrePortInterface`. Requests video refreshes through `VideoMatchRefreshInterface`. `MetadataContentReader` implements `MetadataContentReaderPortInterface` |
| Depends on | Library | `MetadataSyncOrchestrator` looks up libraries through `LibraryPortInterface`. `MediaFileMetadata` and `ExtractAlbumCoverHandler` resolve files inside a library through `LibraryMediaFileResolverInterface`. The local video adapter reads sidecars through `LibraryMediaFilesInterface`. |
| Depends on | Media | `ExtractAlbumCoverHandler` stores cover art via `ImagePortInterface` and `StoragePortInterface` |
| Depended on by | Catalog | Ingest reads embedded tags via `MetadataContentReaderPortInterface` and dispatches `ExtractAlbumCoverCommand`. `RequestAlbumMatchHandler` handles `SyncAlbumMessage`, `QueueArtistSyncsHandler` and `SyncArtistHandler` handle `SyncArtistsMessage` and `SyncArtistMessage`, and the album match queue and the artist sync requester read `metadata.auto_sync` through `MetadataSettingDefinitions` (the `Metadata Sync Contract` Deptrac layer) |
| Depended on by | Catalog | MusicBrainz matching and the artist sync search and read MusicBrainz through `MusicBrainzLookupInterface` (the `Metadata MusicBrainz Lookup Contract` Deptrac layer) |
| Depended on by | Catalog | Video matching and refresh call `VideoMetadataPortInterface` for provider search and identification |

## Infrastructure

| Component | Purpose |
|-----------|---------|
| `MetadataContentReader` | Implements Catalog's `MetadataContentReaderPortInterface` by detecting audio format via `FormatDetector` and delegating to the matching tag reader |
| `MediaFileMetadata` | Implements `MediaFileMetadataInterface` with `MetadataContentReader`'s readers and `MatchingStrategy`, so extract and match read every format the scan reads. It reads the real path `LibraryMediaFileResolverInterface::resolveInAnyLibrary()` returns |
| `MetadataAdminService` | Implements `MetadataAdminPortInterface`, querying `songs`, `genre_song`, and `job_monitors` for sync status and reporting configured providers |
| `MetadataMessagePayloadCodec` | Encodes and decodes `ExtractAlbumCoverCommand`, `SyncMetadataCommand`, `SyncAlbumMessage`, `SyncLibraryMessage`, `SyncSongMessage`, `SyncArtistsMessage`, and `SyncArtistMessage` for the `async` transport and job monitor |

### External API Adapters

Each adapter lives under `Infrastructure/Api/<Provider>/` and includes its own DTOs for request/response mapping.

| Adapter | Location |
|---------|----------|
| `DiscogsAdapter` | `Infrastructure/Api/Discogs/` |
| `LastFmAdapter` | `Infrastructure/Api/LastFm/` |
| `SpotifyAdapter` | `Infrastructure/Api/Spotify/` |
| `MusicBrainzAdapter` | `Infrastructure/Api/MusicBrainz/` |
| `TasteDiveAdapter` | `Infrastructure/Api/TasteDive/` |
| `CoverArtArchiveAdapter` | `Infrastructure/Api/CoverArtArchive/` |
| `TmdbAdapter` | `Infrastructure/Api/Tmdb/` (`Infrastructure/Api/Tmdb/TmdbAdapter.php`; DTOs: `TmdbMovieDto`, `TmdbCollectionDto`, `TmdbGenreDto`, `TmdbSearchResultDto`) |

`MusicBrainzAdapter` implements `MusicBrainzLookupInterface` and keeps the older search and lookup methods that the song enricher and the open search and browse routes call. Every request it makes, including the Cover Art Archive fetch behind `fetchFrontCover()`, first reserves a turn under the `musicbrainz` rate limiter: one request per second, kept in Redis and shared by every process. Each call takes a `MusicBrainzSlotWait`. `Bounded`, the port's default and what the open routes pass, gives up after 10 seconds without a turn; `Unbounded`, the older methods' default, waits as long as the queue ahead needs. The wait for a turn, and the back-off after a 503 before the request is asked again, sleep through `Async::sleepThroughSignals()`, so they last their full time in a worker, whose keepalive alarm ends a plain blocking sleep early. Without a turn, a port method returns `MusicBrainzUnavailable` and an older method throws `ServiceUnavailableException`, which HTTP reports as 503. The port's searches quote and escape every field; the older searches escape the free text and quote an artist given with it. Either way, a title such as "AC/DC" is searched as text, not as Lucene syntax.

MusicBrainz answers the lookup of an ID it merged into another record with a permanent redirect (301) to the surviving record's lookup. The adapter reads the redirect when the target is a lookup of the same kind on `musicbrainz.org`; any other redirect counts as MusicBrainz being unavailable. `fetchArtist()` does not follow it and answers `MusicBrainzMerged` with the requested and the surviving ID. `fetchRelease()` and `fetchRecording()` look the surviving record up, on a turn of its own and before the same deadline, and answer it under its own ID.

### Video Metadata Adapters

[`VideoMetadataProviders`](../../../src/Metadata/Infrastructure/Video/VideoMetadataProviders.php) checks the server switch and credential availability before dispatch. [`TmdbVideoMetadata`](../../../src/Metadata/Infrastructure/Video/TmdbVideoMetadata.php) serves movies and series. [`TvdbVideoMetadata`](../../../src/Metadata/Infrastructure/Video/TvdbVideoMetadata.php) serves series. Catalog selects the provider and ordering and decides when to pause or retry; see [Video Matching](catalog-matching.md#video-matching).

[`LocalVideoMetadata`](../../../src/Metadata/Infrastructure/Local/LocalVideoMetadata.php) reads movie and series metadata from paths that Catalog has classified. [`NfoReader`](../../../src/Metadata/Infrastructure/Local/NfoReader.php) opens each NFO through Library's guarded sidecar port with a 1 MiB limit. XML parsing disables network access and leaves entity substitution off. An NFO can supply a remote ID for later identification. A local cast credit needs an IMDb, TMDB or TheTVDB ID. Local artwork is passed as a typed path and imported into managed image storage when [Catalog applies the match](../../../src/Catalog/Application/CommandHandler/VideoMatch/ApplyVideoMatchHandler.php).

### Audio Format Readers

| Reader | Formats |
|--------|---------|
| `FlacReader` / `FlacParser` | FLAC |
| `Id3Reader` / `Id3Parser` | MP3 (ID3v2 tags) |
| `OggReader` / `OggParser` | OGG Vorbis and Opus |
| `WavReader` | WAV |
| `Mp4Reader` / `Mp4Parser` | MP4 audio, including AAC and ALAC |
| `AsfReader` / `AsfParser` | WMA/ASF |
| `AiffReader` | AIFF and AIFC |
| `AacReader` | Raw ADTS AAC with leading ID3 |

A `FormatDetector` selects the reader from the magic bytes of the file's header, and from the file extension when those match no format.
The package accepts `.mp4a`, `.m4b`, `.wave`, `.oga`, `.aif` and `.aifc` aliases; library discovery and both audio classification filters accept them too.
WAV and AIFF prefer populated embedded ID3 fields over container text, and preserve embedded artwork.
Catalog's `FilesDiscoveredHandler` persists the parsed tags through its existing ports and takes technical stream properties from the audio probe.
Source files are not rewritten. The real-file [import tests](../../../tests/Unit/Catalog/Application/CommandHandler/AudioMetadataImportTest.php) cover discovery, extraction, catalog persistence and source hashes.

### Matching

The `Infrastructure/Matching/` directory contains strategies and validators for pairing scanned files with external records. `MatchingStrategy` defines the matching contract, and `Validator/` contains domain-specific validation rules.
