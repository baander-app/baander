# Context Map

This page maps 14 of Bånder's 21 bounded contexts: how they depend on each other and through which layer, the events they publish, their anti-corruption layers and communication patterns, and the Shared kernel they all use. Command, Discovery, Download, QoL, Radio, Scheduler and Session have no catalog entry here yet; [Bounded Contexts](../contexts/README.md) describes every context. The `documentation-maintainer` skill generated the page from source on 2026-05-10; regenerate it with that skill rather than rewriting its sections by hand.

## Context Overview

```mermaid
graph TD
    Shared["Shared<br/><small>Kernel</small>"]

    Auth["Auth"]
    Library["Library"]
    Catalog["Catalog"]
    Media["Media"]
    Metadata["Metadata"]
    Playlist["Playlist"]
    Activity["Activity"]
    Recommendation["Recommendation"]
    Notification["Notification"]
    Transcode["Transcode"]
    Party["Party"]
    Filesystem["Filesystem"]
    UserPreference["UserPreference"]
    Lyrics["Lyrics"]
    Reading["Reading"]
    SpokenAudio["SpokenAudio"]
    Books["Books"]

    Shared -.->|"used by all"| Auth
    Shared -.->|"used by all"| Library
    Shared -.->|"used by all"| Catalog
    Shared -.->|"used by all"| Media
    Shared -.->|"used by all"| Metadata
    Shared -.->|"used by all"| Playlist
    Shared -.->|"used by all"| Activity
    Shared -.->|"used by all"| Recommendation
    Shared -.->|"used by all"| Notification
    Shared -.->|"used by all"| Transcode
    Shared -.->|"used by all"| Party
    Shared -.->|"used by all"| Filesystem
    Shared -.->|"used by all"| UserPreference
    Shared -.->|"used by all"| Lyrics
    Shared -.->|"used by all"| Reading
    Shared -.->|"used by all"| SpokenAudio
    Shared -.->|"used by all"| Books

    Library -->|"Doctrine FK"| Auth
    Catalog -->|"ExtractAlbumCoverCommand"| Metadata
    Library -->|"populates"| Catalog
    Notification -->|"SecurityUser"| Auth

    Catalog -->|"Doctrine FK"| Playlist
    Catalog -->|"Doctrine FK"| Activity
    Catalog -->|"similarity input"| Recommendation

    Media -->|"covers for"| Catalog
    Metadata -->|"enriches"| Catalog
    Metadata -->|"images via"| Media
    Party -->|"PartyPlaybackEndPortInterface"| Transcode
    Transcode -->|"PartyPlaybackGrantPortInterface"| Party
    Transcode -->|"VideoRepositoryInterface"| Catalog

    Lyrics -->|"SongLookupInterface"| Catalog

    Library -->|"discovered files"| Reading
    Reading -->|"PDF and comic programs, page pictures"| Transcode
    Reading -->|"covers"| Media
    Reading -->|"loves of titles"| Activity

    Library -->|"discovered files"| SpokenAudio
    SpokenAudio -->|"length and digest of audio"| Transcode
    SpokenAudio -->|"covers"| Media

    Library -->|"discovered files"| Books
    Books -->|"EPUB programs, prepared books"| Transcode
    Books -->|"covers"| Media
    Books -->|"loves of books"| Activity

    Notification -.->|"consumes events"| Auth
    Notification -.->|"consumes events"| Library
```

---

## Context Catalog

### Auth

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | User identity, first-party login (password, passkey, TOTP), OAuth 2.0 authorization server (authorization code with PKCE, device authorization, refresh, personal access clients, administrator client registration), DPoP-bound token issuance and refresh, access token validation |
| **Namespace** | `App\Auth` |
| **Aggregates** | `User` |
| **Repositories** | `UserRepositoryInterface` |
| **Ports** | `UserPortInterface`, `AuthenticatedUserIdentityInterface`, `PasswordHasherInterface`, `JwtGeneratorInterface`, `TotpVerifierInterface`, `DpopJtiCacheInterface`, `PasskeyVerifierInterface`, `PasswordResetTokenRepositoryInterface`, `EmailVerificationTokenRepositoryInterface`, `OAuthSecretBundleInterface`, `OAuthTokenInvalidatorInterface` |
| **Events** | `UserRegistered`, `UserCreatedByOperator`, `EmailVerified`, `PasswordChanged`, `TokenRevoked`, `DeviceCodeApproved`, `PasskeyRegistered`, `PasskeyDeleted` |
| **Tech** | Own OAuth 2.0 authorization server (RFC 6749, 7636, 8628, 8414, 9207), League OAuth2 Server resource server (anti-corruption layer), WebAuthn (web-auth/webauthn-lib), OTPHP (TOTP), Redis (DPoP JTI cache and nonces, WebSocket tickets, rate limiters) |

### Catalog

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Core media catalog: artists, albums, songs, movies, videos, genres. The central read-model for the media library. |
| **Namespace** | `App\Catalog` |
| **Aggregates** | `Song`, `Album`, `Artist`, `Genre`, `Movie`, `Video` |
| **Repositories** | `SongRepositoryInterface`, `AlbumRepositoryInterface`, `ArtistRepositoryInterface`, `MovieRepositoryInterface` (all Searchable), `GenreRepositoryInterface`, `VideoRepositoryInterface` |
| **Ports** | `SongPortInterface`, `AlbumPortInterface`, `ArtistPortInterface`, `GenrePortInterface`, `MoviePortInterface` |
| **Events** | `AlbumCreated`, `SongMetadataUpdated`, `MetadataSynced` (defined; no code raises them) |
| **Tech** | PGroonga full-text search (song, album, artist and movie repositories), Doctrine ORM |

### Library

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Media library definition and file-system scanning. Owns the concept of a "library" (a watched directory on disk) and orchestrates scans that discover media files and feed them into Catalog. |
| **Namespace** | `App\Library` |
| **Aggregates** | `Library` |
| **Repositories** | `LibraryRepositoryInterface` |
| **Ports** | `LibraryPortInterface`, `DirectoryScannerPortInterface`, `LibraryMembershipQueryPort` |
| **Events** | `LibraryDirectoryIndexed`, `LibraryScanCompleted` |
| **Value Objects** | `LibraryPath`, `LibrarySlug`, `LibraryType` |
| **Tech** | File-system scanning, Redis `async` transport for queued scans, transactional outbox for discovered files |

### Media

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Media file storage, streaming, and image handling. Provides the abstraction layer for reading/writing media files and serving audio streams and images. |
| **Namespace** | `App\Media` |
| **Aggregates** | `Image` |
| **Repositories** | `ImageRepositoryInterface` |
| **Ports** | `StreamPortInterface`, `StoragePortInterface`, `ImagePortInterface` |
| **Events** | None |
| **Tech** | Flysystem for file storage, BlurHash image hashing, image conversion |

### Metadata

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | External metadata enrichment. Reads embedded tags from audio files, matches them against external APIs (Discogs, Last.fm, MusicBrainz, Spotify, TasteDive), and synchronizes results back to Catalog. |
| **Namespace** | `App\Metadata` |
| **Aggregates** | None -- operates on Catalog aggregates through Catalog ports |
| **Ports** | `MetadataAdminPortInterface`, `MediaFileMetadataInterface`, `MusicBrainzLookupInterface` (published contract) |
| **Events** | None -- handles commands and messages from Catalog and its admin sync, publishes no events |
| **Value Objects** | `ExtractedMetadata`, `CoverArt`, `MatchQuality`, `MetadataMatch` |
| **Tech** | HTTP clients for Discogs, Last.fm, MusicBrainz, Spotify, TasteDive. Custom ID3/Vorbis/FLAC parsers. Matching strategies with validators. |

### Playlist

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | User playlist management. Supports manual playlists (add/remove/reorder songs). A playlist created as smart stores its `smartRules`, but no code evaluates them or fills the playlist. |
| **Namespace** | `App\Playlist` |
| **Aggregates** | `Playlist` |
| **Repositories** | `PlaylistRepositoryInterface` |
| **Ports** | `PlaylistPortInterface` |
| **Events** | `PlaylistCreated`; `SmartPlaylistSynced` is defined but no code raises it |
| **Value Objects** | `PlaylistSong` |

### Recommendation

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Music recommendation engine. Computes recommendations using collaborative filtering, content similarity, genre similarity, and database relation analysis. |
| **Namespace** | `App\Recommendation` |
| **Aggregates** | `Recommendation` |
| **Repositories** | `RecommendationRepositoryInterface` |
| **Ports** | `RecommendationJobPortInterface`, `RecommendationInsightsPortInterface`, `RecommendationPublicIdentityInterface`, `ArtistRecommendationMergePortInterface`, `AlbumRecommendationMergePortInterface` (published contracts) |
| **Events** | None |
| **Domain Services** | `CollaborativeFilteringCalculator`, `DatabaseRelationCalculator`, `GenreNeighbours`, `GenreSimilarityCalculator`, `SoundFeatures`, `SoundMap`, `SoundMeasure` |
| **Value Objects** | `RecommendationType` |

### Activity

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | User activity tracking. Records play events, members' loves of songs, albums, artists and movies, and their ratings of songs, albums and artists. Feeds data into Recommendation. |
| **Namespace** | `App\Activity` |
| **Aggregates** | `MediaActivity` |
| **Repositories** | `MediaActivityRepositoryInterface` |
| **Ports** | `ActivityPortInterface` |
| **Events** | None |

### Notification

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Multi-channel notification delivery. Receives the mapped domain events that the outbox replays to `NotificationBridgeSubscriber`, resolves them to notification categories, and dispatches through email, push (Web Push/VAPID), or webhooks (Slack, Discord). Manages per-user notification preferences. |
| **Namespace** | `App\Notification` |
| **Aggregates** | `Notification`, `NotificationPreference` |
| **Repositories** | `NotificationRepositoryInterface`, `NotificationPreferenceRepositoryInterface` |
| **Ports** | `WebhookRepositoryInterface`, `WebhookSecretPortInterface`, `WebhookDestinationPortInterface`, `PushSubscriptionRegistrationPortInterface`, `PushSubscriptionRemovalPortInterface`, `PushServerKeysInterface`, `PushPaceInterface` |
| **Events** | `NotificationEvent` (defined; no code raises it) |
| **Value Objects** | `NotificationCategory`, `NotificationChannel` |
| **Tech** | Web Push (VAPID), HMAC-signed webhooks, `live.changed` WebSocket hints after which the client rereads over HTTP, Discord and Slack webhook adapters |

### Transcode

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | On-demand media transcoding. Manages transcode jobs and sessions, generates HLS v6 and DASH manifests, encodes segments via FFmpeg, and serves adaptive bitrate streams with quality tiers and audio profiles. |
| **Namespace** | `App\Transcode` |
| **Aggregates** | `TranscodeJob`, `TranscodeSession` |
| **Repositories** | `TranscodeJobRepositoryInterface`, `TranscodeSessionRepositoryInterface` |
| **Ports** | `TranscodeJobPortInterface`, `TranscodeSessionPortInterface`, `TranscodeStreamingPortInterface`, `SegmentCachePortInterface`, `TranscodeStoragePortInterface`, `FFmpegPortInterface` |
| **Events** | `TranscodeJobCreated`; `TranscodeJobCompleted`, `TranscodeJobFailed` and `TranscodeSessionAttached` are defined but no code raises them |
| **Value Objects** | `AudioProfile`, `LoudnessStandard`, `QualityTier`, `SessionPriority`, `SessionState`, `TranscodeStatus`, `VideoProbeResult` |
| **Domain Services** | `AudioProcessingRules`, `QualityLadder` |
| **Tech** | FFmpeg (run by the execution unit's native daemon in the worker deployment pair), HLS fMP4 segment writer, DASH manifest generator, in-memory segment cache |

### Party

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Watch parties and jams: members play the same item in sync, each on their own device. The server holds each party's timeline; every change to a party takes a turn through `PartyTimelines`, and members receive `party.state` over WebSocket. |
| **Namespace** | `App\Party` |
| **Aggregates** | `SyncedPartySession`, `PartyParticipant`, `PartyItem`, `PartyInvitation`, `PartyJoinRequest`, `PartyBar` |
| **Repositories** | `SyncedPartySessionRepositoryInterface`, `PartyParticipantRepositoryInterface`, `PartyItemRepositoryInterface`, `PartyInvitationRepositoryInterface`, `PartyJoinRequestRepositoryInterface`, `PartyBarRepositoryInterface` |
| **Ports** | `PartySessionPortInterface`, `PartyMemberPortInterface`, `PartyInvitationPortInterface`, `PartyMembershipReadPortInterface`, `PartyMediaPortInterface`, `PartyMediaDurationPortInterface`, `PartyClockPortInterface`, `PartyCommandReceiptPortInterface`, `PartyPublicIdentityPortInterface`, `PartyUserLockPortInterface`, `WatchMembershipPortInterface` |
| **Events** | `PartySessionCreated`, `PartySessionEnded`, `MemberJoined`, `MemberLeft`, `PartyTimelineChanged`, `PartyItemCompleted`, `PartyInvitationIssued`, `PartyJoinRequested`, `PartyJoinRequestSettled` |
| **Value Objects** | `PartyKind`, `PartyAction`, `PlaybackState`, `MemberRole`, `MemberState`, `ItemState`, `MediaKind`, `PartyItemSnapshot`, `LeaveReason`, `PartyNotice`, `BarSource`, `JoinRequestOutcome`, `DeadlineKind`, `SyncHealth` |
| **Tech** | WebSocket (Swoole), party rooms in the shared-memory tables of `WebSocketConnectionRegistry` broadcast through `WebSocketPusher`; the `PartyTimeline` domain service settles a party's timeline, and `PartyRoomReconciler` on HTTP worker 0 settles due parties and sends `party.state` each second |

### UserPreference

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Per-user UI and playback preferences and the per-user settings store. Manages accent color, sidebar configuration, audio/layout/player preferences (versioned with history and rollback), EQ device profiles, theme mood, and user settings such as the email language. |
| **Namespace** | `App\UserPreference` |
| **Aggregates** | `SidebarConfig` |
| **Repositories** | `UserSettingRepository` for account-wide settings and `PreferenceHistoryDoctrineRepository` for revision history. Sidebar and EQ have dedicated stores |
| **Ports** | `AccentColorPortInterface`, `SidebarConfigPortInterface`, `AudioPreferencesPortInterface`, `LayoutPreferencesPortInterface`, `PlayerPreferencesPortInterface`, `VersionedPreferenceStoreInterface`, `EqDeviceProfilePortInterface`, `ThemeMoodPortInterface`, `UserSettingStoreInterface`, `UserSettingsContractInterface` (published contract) |
| **Events** | None |
| **Value Objects** | `SidebarSection`, `SidebarItem`, `SidebarItemType` |

### Filesystem

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Low-level file operations: MIME type detection and inotify-based file watching. A utility context without the full four-layer structure. |
| **Namespace** | `App\Filesystem` |
| **Aggregates** | None |
| **Ports** | `MimeDetectorPortInterface` |
| **Events** | None |
| **Tech** | inotify file watcher, custom MIME detection |

### Lyrics

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Song lyrics storage and retrieval. Integrates with LRCLIB API to fetch plain and synced/timed lyrics (LRC format). The model accepts the sources embedded tags, LRCLIB, Musixmatch and Genius, but only LRCLIB fetches store lyrics. |
| **Namespace** | `App\Lyrics` |
| **Aggregates** | `Lyrics` (state object) |
| **Repositories** | `LyricsRepositoryInterface` |
| **Ports** | `LyricsPortInterface`, `LyricsAdminPortInterface`, `LrclibClientInterface`, `LyricsFetchRequestInterface` (published contract) |
| **Commands** | `FetchLyricsCommand`, `BulkFetchLyricsCommand` |
| **Events** | None |
| **Tech** | LRCLIB API (anti-corruption layer via `LrclibClient`), Symfony HttpClient |

### SpokenAudio

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Audiobooks and podcasts: which files are one book or show, their details, files and chapters, and what members hear of them |
| **Namespace** | `App\SpokenAudio` |
| **Aggregates** | `Audiobook`, `AudiobookFile`, `PodcastShow`, `PodcastEpisode` (state objects) |
| **Repositories** | `AudiobookRepositoryInterface`, `PodcastRepositoryInterface` |
| **Ports** | `AudioFileReaderInterface`, `BookSidecarsInterface`, `AudiobookCatalogReadInterface`, `MemberAudiobooksInterface`, `BookTimelinesInterface`, `ListeningPositionStoreInterface`, `PodcastSidecarsInterface`, `PodcastCoverStoreInterface`, `PodcastCatalogReadInterface`, `MemberPodcastsInterface`, `EpisodeTimelinesInterface`, `ShowChoiceStoreInterface` |
| **Events** | None |
| **Tech** | FFprobe and FFmpeg through Transcode's contracts, the tag readers of `baander-media-metadata` |

### Reading

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | Magazines, newspapers, comics and other PDF files: titles, issues, the files that hold them, and members' reading positions and bookmarks |
| **Namespace** | `App\Reading` |
| **Aggregates** | `Publication`, `Issue`, `IssueCopy` (state objects) |
| **Repositories** | `PublicationRepositoryInterface` |
| **Ports** | `CoverFingerprinterInterface`, `IssueCopyResolverInterface`, `IssueDownloadPermissionInterface` |
| **Events** | None |
| **Tech** | Poppler and libarchive through Transcode's document contract, GD for cover fingerprints |

### Books

| Attribute | Detail |
|-----------|--------|
| **Responsibility** | EPUB books: titles, authors and series, the files that hold a book, its text and the search in it, and members' places and marks |
| **Namespace** | `App\Books` |
| **Aggregates** | `Book`, `BookFile` (state objects) |
| **Repositories** | `BookRepositoryInterface` |
| **Ports** | `BookFileResolverInterface`, `BookTextsInterface`, `PassageSearchInterface`, `BookCatalogReadInterface`, `BookPositionStoreInterface`, `StoredPositionsInterface`, `BookMarkStoreInterface`, `BookMarkReadInterface`, `BookDownloadPermissionInterface` |
| **Events** | None |
| **Tech** | The confined archive and book readers through Transcode's document contract, PGroonga for the words in the text |

---

## Shared Kernel (`src/Shared/`)

The Shared kernel provides cross-cutting primitives used by every context. Deptrac allows Shared imports by layer: a Domain layer may import only Shared Domain, and an Application layer only Shared Domain and Shared Application. Importing from another bounded context requires justification.

### Domain Layer

| Component | Purpose |
|-----------|---------|
| `Uuid` | UUID v7 primary keys (internal identity) |
| `PublicId` | Nanoid-based 21-char external identifiers |
| `Email` | Typed email value object |
| `Cursor`, `CursorDirection`, `CursorPage` | Cursor-based pagination types |
| `SearchOptions`, `SearchResult` | Search abstractions for PGroonga |
| `JobStatus` | Async job status enum |
| `AbstractDomainEvent` | Base class for all domain events |
| `DomainEventInterface` | Event contract (`occurredAt()`, `eventName()`) |
| `Searchable` | Interface for repositories supporting full-text search |

### Application Layer

| Component | Purpose |
|-----------|---------|
| `CancellableJobInterface` | Contract for jobs that support cancellation |
| `JobCancelledException` | Signal for cancelled jobs |
| `SettingDefinitionProviderInterface`, `SettingDefinitionRegistry` | Setting definitions contributed by each context, collected by container tag |
| `SettingValueParser` | The only path from CLI or JSON input to a typed setting value |
| `SystemSettings` / `SystemSettingsPortInterface` | Effective values of server-wide settings, read fresh through DBAL |

### Infrastructure Layer

| Component | Purpose |
|-----------|---------|
| `Doctrine/` | Custom types (`UuidType`, `PublicIdType`, `CitextType`, `JobStatusType`), `GeneratePublicIdListener`, `PgroongaSearchTrait` |
| `Messenger/` | `JobIdStamp`, `JobMonitoringMiddleware`, `JobMonitorService`, `ResultStampMiddleware` with `PartyMemberResultStamp`, `PublicIdNormalizer`, `UuidNormalizer`, `ValidatedSendersLocator`, `OrdinaryAdmissionTransport` (wraps the Redis `async` transport) |
| `Swoole/` | `Async::sleep()` (coroutine-aware), `CpuProcessPool` (excluded from the container; nothing uses it), `WebSocketConnectionRegistry`, `WebSocketPusher` |
| `Cache/` | `CacheTags` for Redis tag-aware invalidation |
| `Redis/` | `RedisClientFactory` |
| `LiveUpdates/` | `LiveUpdateRuntime`, `LiveFrameSender` for `live.*` change hints over the WebSocket |
| `Security/` | `WsTicketAuthenticator` (redeems single-use WebSocket tickets) |
| `Logging/` | `BoundedContextProcessor`, `CorrelationIdProcessor` |
| `Health/` | `HealthCheckService`, `HealthCheckResult` |
| `Event/` | `OutboxEventDispatcher` and `NotificationReplayDispatcher` (replay outbox events to the notification listeners), `NotificationDeliveryBus` (stores notification delivery intents), `RelayOutboxWorkerCommand` (`app:outbox:consume`) |
| `Pagination/` | `CursorPaginator`, `CursorCodec`, `CursorResult` |

### Interface Layer

| Component | Purpose |
|-----------|---------|
| `Controller/` | Shared controllers (SPA, health, WebSocket, job monitor, metrics, config) |
| `DTO/` | `ApiError`, `OAuthError`, `ValidationError`, `PaginatedResponse`, `CursorPaginatedResponse` |
| `Resource/` | `AbstractResource` -- base for API response transformation |
| `Console/` | `HealthCheckCommand`, `ConfigValidateCommand`, `app:settings:list`, `get`, `set` and `reset` |
| Traits | `ApiResponsesTrait`, `TranslatorTrait` |

---

## Event Flow Map

Domain events are the primary integration mechanism between contexts. In-process listeners hear an event when it is dispatched. `OutboxSubscriber` also stores each event in `domain_event_outbox`, and `app:outbox:consume` replays the stored events to `NotificationBridgeSubscriber` in Notification Infrastructure, which listens only to the mapped event classes and turns each into a `CreateNotificationCommand`.

### Events Published by Context

```mermaid
graph LR
    subgraph Auth
        A1["user.registered"]
        A2["user.created_by_operator"]
        A3["user.password_changed"]
        A4["user.email_verified"]
        A5["token.revoked"]
        A6["user.passkey_registered"]
        A7["user.passkey_deleted<br/><small>never raised</small>"]
        A8["device_code.approved"]
    end

    subgraph Catalog
        C1["album.created<br/><small>never raised</small>"]
        C2["song.metadata_updated<br/><small>never raised</small>"]
        C3["metadata.synced<br/><small>never raised</small>"]
    end

    subgraph Library
        L1["library.scan_completed"]
        L2["library.directory_indexed"]
    end

    subgraph Party
        P1["party.session_created"]
        P2["party.session_ended"]
        P3["party.member_joined"]
        P4["party.member_left"]
        P5["party.timeline_changed"]
    end

    subgraph Playlist
        PL1["playlist.created"]
        PL2["smart_playlist.synced<br/><small>never raised</small>"]
    end

    subgraph Transcode
        T1["transcode.job_created"]
        T2["transcode.job_completed<br/><small>never raised</small>"]
        T3["transcode.job_failed<br/><small>never raised</small>"]
        T4["transcode.session_attached<br/><small>never raised</small>"]
    end

    Bridge["NotificationBridge"]
    N["Notification"]
    FD["Catalog<br/><small>FilesDiscoveredHandler</small>"]
    Rooms["LivePartyRoomListener"]

    A1 -->|"Security"| Bridge
    A3 -->|"Security"| Bridge
    A5 -->|"Security"| Bridge
    A6 -->|"Security"| Bridge
    A7 -->|"Security"| Bridge
    A8 -->|"Security"| Bridge

    C1 -->|"MediaChanges"| Bridge

    L1 -->|"BackgroundJobs"| Bridge
    L2 -->|"FilesDiscovered"| FD

    P2 --> Rooms
    P4 --> Rooms
    P5 --> Rooms

    T2 -->|"BackgroundJobs"| Bridge
    T3 -->|"BackgroundJobs"| Bridge

    Bridge --> N
```

Unconnected events (raised, but no consumer): `user.created_by_operator`, `user.email_verified`, `party.session_created`, `party.member_joined`, `playlist.created`, `transcode.job_created`.

Defined but never raised: `user.passkey_deleted`, `album.created`, `song.metadata_updated`, `metadata.synced`, `smart_playlist.synced`, `transcode.job_completed`, `transcode.job_failed`, `transcode.session_attached`. The edges from `user.passkey_deleted`, `album.created`, `transcode.job_completed` and `transcode.job_failed` show only the resolver's mapping.

### Event Notification Categories

The `EventCategoryResolver` maps events to categories that determine how and whether users are notified:

| Category | Events |
|----------|--------|
| **Security** | `UserRegistered`, `PasswordChanged`, `PasskeyRegistered`, `PasskeyDeleted`, `TokenRevoked`, `DeviceCodeApproved` |
| **BackgroundJobs** | `LibraryScanCompleted`, `TranscodeJobCompleted`, `TranscodeJobFailed` |
| **MediaChanges** | `AlbumCreated` |
| **Party** | `PartyInvitationIssued` |

---

## Upstream / Downstream Relationships

```mermaid
graph TD
    Library -->|"Doctrine FK<br/><small>Infrastructure</small>"| Auth
    Library -->|"populates"| Catalog
    Notification -->|"SecurityUser<br/><small>Infrastructure</small>"| Auth
    Party -.->|"Symfony Security<br/><small>Interface</small>"| Auth
    Notification -.->|"Symfony Security<br/><small>Interface</small>"| Auth

    Catalog -->|"songs"| Playlist
    Catalog -->|"plays / loves / ratings"| Activity
    Catalog -->|"similarity input"| Recommendation

    Media -->|"covers"| Catalog
    Metadata -->|"enriches"| Catalog
    Metadata -->|"images via"| Media
    Party -->|"slot usage, playback end"| Transcode
    Transcode -->|"party playback grant"| Party
    Transcode -->|"video lookup"| Catalog
    Lyrics -->|"song/album metadata"| Catalog
    Reading -->|"import contract, media files<br/><small>Application</small>"| Library
    Reading -->|"Document contract<br/><small>Application</small>"| Transcode
    Reading -->|"image contract<br/><small>Application</small>"| Media
    Reading -->|"download permission<br/><small>Infrastructure</small>"| Download
    Reading -->|"loves of titles<br/><small>Application, Infrastructure</small>"| Activity
    SpokenAudio -->|"import contract, folders of a scan, media files<br/><small>Application</small>"| Library
    SpokenAudio -->|"audio probe, audio digest<br/><small>Infrastructure</small>"| Transcode
    SpokenAudio -->|"image contract<br/><small>Application</small>"| Media
    Books -->|"import contract, media files, outdated files<br/><small>Application, Infrastructure</small>"| Library
    Books -->|"Document contract<br/><small>Application</small>"| Transcode
    Books -->|"image contract<br/><small>Application</small>"| Media
    Books -->|"download permission<br/><small>Infrastructure</small>"| Download
    Books -->|"loves of books<br/><small>Application, Infrastructure</small>"| Activity
    Catalog -->|"MusicBrainz lookup, album and artist sync messages, ExtractAlbumCoverCommand<br/><small>Application</small>"| Metadata
    Catalog -->|"artist and album merge<br/><small>Infrastructure</small>"| Activity
    Catalog -->|"artist and album merge<br/><small>Infrastructure</small>"| Recommendation
    Catalog -->|"lyrics fetch request<br/><small>Application</small>"| Lyrics
    Catalog -->|"album merge<br/><small>Infrastructure</small>"| Lyrics
    Catalog -->|"album merge<br/><small>Infrastructure</small>"| Playlist
    Catalog -->|"Subsonic playlists<br/><small>Application</small>"| Playlist
    Catalog -->|"Subsonic play queue<br/><small>Application</small>"| Activity
    Auth -->|"settings contract<br/><small>Application, Infrastructure, Interface</small>"| UserPreference
    Notification -->|"settings contract<br/><small>Application</small>"| UserPreference
    Media -->|"audio renditions<br/><small>Interface</small>"| Transcode
```

### Library -> Auth (Infrastructure layer)

- **What:** `UserLibraryAccessEntity` keeps the user as a plain `user_id` UUID column; `LibraryForeignKeys` declares the `fk_user_library_access_user_id` foreign key from `user_library_access.user_id` to `users`
- **Why:** The `user_library_access` join table needs a foreign key to the users table. Data-level dependency only, not domain-level.

### Catalog -> Metadata: cover extraction (Application layer)

- **What:** Library imports no Metadata class. Catalog's `FilesDiscoveredHandler` dispatches `Metadata\Application\Command\ExtractAlbumCoverCommand` for each album an import touched that has no cover, and `BatchExtractCoversHandler` dispatches it for albums missing art
- **Why:** Catalog creates the albums, so it requests cover art extraction from Metadata. Coupling is through an async command DTO, keeping it loose.

### Catalog -> Library (Application layer)

- **What:** `ScanLibraryHandler` records each directory it indexes as `LibraryDirectoryIndexed` in the transactional outbox. `LibraryDirectoryOutboxEventDispatcher` relays it as Library's `FilesDiscovered` message on the `async` transport, and Catalog's `FilesDiscoveredHandler` creates the catalog entries, or hands the files to the `LibraryFilesIngestInterface` that imports the library's type, such as Reading's `PublicationIngest`, SpokenAudio's `AudiobookIngest` and `PodcastIngest`, and Books' `BookIngest`. Library imports no class of these; all depend on the `Library Files Discovered Contract` Deptrac layer.
- **Why:** Library scans discover media files and Catalog owns the entities. The outbox records the event in the transaction that commits the index rows.

### Lyrics -> Catalog (Application + Interface layer)

- **What:** Lyrics uses Catalog's `SongLookupInterface` contract. `FetchLyricsHandler` calls `findLyricSignature()`, which returns a `SongLyricSignature` (title, artist name, album title, duration, and whether the song holds lyrics itself). `LyricsService` reads those lyrics with `findLyrics()`. `BulkFetchLyricsHandler` walks song IDs with `songIdsAfter()` and reads their signatures with `findLyricSignatures()`, and `LyricsController` and `LyricsSongResolver` resolve a visible song with `findVisibleSongId()`.
- **Why:** LRCLIB requires track name, artist name, album name, and duration to find matching lyrics. Catalog resolves them from its song and album data and passes only the signature across the boundary. Lyrics that a song holds itself, from its `.lrc` file, go before a provider's.

### Notification -> Auth (Infrastructure layer)

- **What:** `Notification\Infrastructure\Security\NotificationVoter` uses `Auth\Infrastructure\Security\SecurityUser` for authorization decisions
- **Why:** The voter checks that the authenticated user owns a notification. No controller calls it; `NotificationController` checks ownership itself.

### Notification -> Auth (Domain layer)

- **What:** `Notification\Domain\Service\EventCategoryResolver` maps `Auth\Domain\Event\OAuth\DeviceCodeApproved` to the Security category. Deptrac allows this through the `Auth Device Approval Event Contract` layer, which contains only that event class; the other Auth events the resolver maps are entries in `deptrac.baseline.yaml`.
- **Why:** Approving a device request gives a device a token pair, so the user is notified. The narrow layer keeps the rest of Auth Domain out of Notification's reach.

### Notification -> Party (Domain layer)

- **What:** `EventCategoryResolver` maps `Party\Domain\Event\PartyInvitationIssued` to the Party category. Deptrac allows this through the `Party Invitation Event Contract` layer, which contains only that event class.
- **Why:** A user invited to a party is told so in the app and by push. The narrow layer keeps the rest of Party Domain out of Notification's reach.

### Party -> Auth (Application layer)

- **What:** `PartyPeopleSearch` finds people to invite by display name through `Auth\Application\Port\PeopleDirectoryInterface`, which answers `DirectoryPerson` values: a user's public ID and display name. The two classes form the `Auth People Directory Contract` Deptrac layer.
- **Why:** The host invites a user by public ID and needs to find them by name. Auth owns the accounts and decides which of them can be found; Party never sees an email address.

### Catalog -> Metadata (Application layer)

- **What:** Catalog's MusicBrainz matching searches and looks up releases, recordings and artists, and fetches front covers, through `Metadata\Application\Port\MusicBrainzLookupInterface` and its DTOs in `Metadata\Application\DTO\MusicBrainz\`, which form the `Metadata MusicBrainz Lookup Contract` Deptrac layer. `Catalog\Application\MessageHandler\RequestAlbumMatchHandler` handles Metadata's `SyncAlbumMessage`, which the library and genre syncs dispatch for each album, by requesting the album's match in Catalog's album match queue; the queue reads `metadata.auto_sync` by the constant of `MetadataSettingDefinitions`. `Catalog\Application\MessageHandler\QueueArtistSyncsHandler` handles Metadata's `SyncArtistsMessage`, which the admin sync dispatches, by queuing a `SyncArtistMessage` for every artist with a MusicBrainz ID and missing details, and `Catalog\Application\MessageHandler\SyncArtistHandler` handles each `SyncArtistMessage` by filling the artist from MusicBrainz by that ID; an album or song match apply and an import queue the same message from Catalog. `SyncAlbumMessage`, `SyncArtistsMessage`, `SyncArtistMessage` and `MetadataSettingDefinitions` form the `Metadata Sync Contract` layer. Ingest requests automatic matches through Catalog's own `AlbumMatchRequestInterface`, without Metadata.
- **Why:** Every write a match or an artist sync makes is a Catalog write, so Catalog owns matching and the artist sync, and Metadata keeps the MusicBrainz client. The narrow layers keep the rest of Metadata out of Catalog's reach, and the admin syncs keep their messages while Catalog decides what an album or artist sync does.

### Catalog -> Activity, Recommendation (Infrastructure layer)

- **What:** `Catalog\Infrastructure\ArtistMergeService` moves a merged artist's play history, loves, ratings and artist recommendations to the artist it merges into, and deletes a removed artist's recommendations, through `ArtistActivityMergePortInterface` and `ArtistRecommendationMergePortInterface`; a removed artist's loves go with its row. `AlbumService` and `SongService` lock the plays, loves and ratings of what they delete through `MusicDeletionLockPortInterface`. The ports form the `Activity Artist Merge Contract`, `Recommendation Artist Merge Contract` and `Activity Music Deletion Contract` Deptrac layers, and each runs as statements inside the caller's transaction.
- **Why:** A MusicBrainz match merges artists that turn out to be one performer, so that their plays, loves and ratings follow the surviving artist. Each context writes its own tables; Catalog only orders the steps.

### Catalog -> Playlist, Lyrics, Activity, Recommendation (Infrastructure layer)

- **What:** `Catalog\Infrastructure\AlbumMergeService` folds each duplicate song a merge removes into the song the target keeps of the same file, through `AlbumPlaylistMergePortInterface`, `AlbumLyricsMergePortInterface` and `AlbumActivityMergePortInterface`, and moves the merged album's plays, loves and ratings to the target through the last. `AlbumRecommendationMergePortInterface` points the recommendations of the album and of the removed songs at what takes their place. The ports form the `Playlist Album Merge Contract`, `Lyrics Album Merge Contract`, `Activity Album Merge Contract` and `Recommendation Album Merge Contract` Deptrac layers, and each runs as statements inside the merge's transaction.
- **Why:** Playlist entries, lyrics, plays, loves and ratings are what users stored on a song or album, and the merge must not lose them when it deletes a duplicate or the source album. Each context writes its own tables; Catalog only orders the steps and holds the song rows while they run.

### Catalog -> Playlist, Activity (Application layer)

- **What:** `Catalog\Application\Service\SubsonicPlaylistService` reads, creates, changes and deletes a member's playlists through `Playlist\Application\Port\MemberPlaylistsInterface` and `PlaylistCreationPortInterface`, and `SubsonicPlayQueueService` keeps the member's play queue through `Activity\Application\Port\SavedPlayQueueInterface`. With their DTOs the ports form the `Playlist Member Contract`, `Playlist Creation Contract` and `Activity Saved Play Queue Contract` Deptrac layers.
- **Why:** The Subsonic-compatible API lives in Catalog, because most of its answers are catalog entries. Playlist decides who may change what, as it does for its own API, and Activity keeps what a member was listening to.

### Catalog -> Lyrics (Application layer)

- **What:** `Catalog\Application\CommandHandler\FilesDiscoveredHandler` calls `Lyrics\Application\Port\LyricsFetchRequestInterface::requestFetch()` for the new songs without a sidecar `.lrc` file, after each flush that commits them. The Lyrics implementation queues a `FetchLyricsCommand` on the `async` transport per song while `lyrics.auto_fetch` is on. Deptrac allows this through the `Lyrics Fetch Request Contract` layer, which contains only that interface.
- **Why:** New songs get lyrics without a bulk fetch, and requesting after the commit means the fetch finds the song.

### Auth -> UserPreference (Application, Infrastructure and Interface layers)

- **What:** `RegisterUserHandler` seeds the email language from `Accept-Language`, `AfterResponseMailer` resolves it for password reset and verification emails, and `AdminUserSettings` (behind `AdminUserSettingsController` and `app:user:setting`) reads, sets and resets a user's settings. All go through `UserPreference\Application\Port\UserSettingsContractInterface` and its DTO `UserSettingView`, which form the `UserPreference Settings Contract` Deptrac layer.
- **Why:** The email language is a user setting owned by UserPreference, but Auth sends the credential emails and owns the admin user endpoints. Dispatching UserPreference commands from Auth would reach into its Application layer; the narrow contract keeps the rest of UserPreference out of reach.

### Notification -> UserPreference (Application layer)

- **What:** `SendEmailHandler` calls `UserSettingsContractInterface::resolveLanguage()` for each recipient when the worker sends a notification email.
- **Why:** The email is written in the recipient's language as it stands when it is sent, through the same `UserPreference Settings Contract` layer.

### Media -> Transcode (Interface layer)

- **What:** `Media\Interface\Controller\StreamController` transcodes a track through `Transcode\Application\Port\AudioRenditionPortInterface` and reads `transcode.enabled` and `transcode.max_bitrate` by the constants of `TranscodeSettingDefinitions`. Deptrac allows this through the `Transcode Audio Rendition Contract` layer: the port, `AudioRendition`, `AudioRenditionFormat`, `AudioRenditionFailedException`, `AudioRenditionBusyException` and the settings class.
- **Why:** Media owns the track stream and its access checks; Transcode owns FFmpeg execution and the transcode cache.

### Metadata -> Catalog, Media (Application layer)

- **What:** Metadata enrichers and sync handlers use Catalog ports to update domain models, and `ExtractAlbumCoverHandler` uses Media ports for image storage
- **Why:** After external API enrichment, results must be written back to the catalog and cover art stored.

### Party -> Transcode (Infrastructure layer)

- **What:** `PartyPlaybackEndListener` and, after a disable, `PartyDepartureFollowUp` end the transcode playbacks the party's grant no longer covers through `Transcode\Application\Port\PartyPlaybackEndPortInterface`, and `PartyOverviewReads` reads the transcode slots each party's playbacks hold through `PartyTranscodeSlotUsagePortInterface`. Deptrac allows this through the `Transcode Party Playback Contract` layer, which contains only those two ports; Transcode's `PartyTranscodeSlots` implements both.
- **Why:** Transcode owns the sessions a party's members start; Party decides whom its grant covers and shows super admins the slots each party uses.

### Media, Transcode, Catalog -> Party (Application, Infrastructure and Interface layers)

- **What:** When a request names a party and the caller's own libraries refuse the media, Media's `PlaybackMediaAccess` and `DeliveryDecisionService`, Transcode's `AuthorizedPlayback`, `EncodePresentationAdapter` and `PartyTranscodeSlots`, and Catalog's `VideoPlaybackInformationController` read `Party\Application\Port\PartyPlaybackGrantPortInterface`. Deptrac allows this through the `Party Playback Grant Contract` layer: the port, `PartyPlaybackGrant` and `PartyPlaybackCoverage`.
- **Why:** A party member plays the party's current and queued items from libraries they cannot see while the party runs, and only the party knows whom it covers.

### Transcode -> Catalog (Infrastructure layer)

- **What:** `TranscodeSessionSubscriber` uses `VideoRepositoryInterface`
- **Why:** Transcode sessions need to look up video metadata from the catalog.

### All Contexts -> Shared (Shared kernel)

- **What:** `Uuid`, `PublicId`, `Email`, `AbstractDomainEvent`, `DomainEventInterface`, `Searchable`, `Cursor*`, `SearchOptions`, `SearchResult`, `JobStatus`
- **Why:** These are the agreed-upon primitives of the system. Every context uses UUID v7 for identity, PublicId for external-facing IDs, and the same pagination/search abstractions.

### Implicit: Party, Notification -> Auth (via Symfony Security)

- **What:** Controllers use Symfony's `Security` to resolve the current user, which returns `Auth\Infrastructure\Security\SecurityUser`
- **Why:** These contexts create resources owned by authenticated users. This controller dependency is in the Interface layer; Notification also depends on Auth in its Domain, Application and Infrastructure layers.

---

## Anti-Corruption Layers

```mermaid
graph TD
    subgraph "Auth ACL"
        League["League OAuth2 Server<br/><small>ResourceServer &amp; repository interfaces</small>"]
        LeagueAdapters["Auth\\Infrastructure\\Adapter\\OAuth\\*"]
        League -->|"services.yaml alias"| LeagueAdapters
    end

    subgraph "Metadata ACL"
        Discogs["Discogs API"]
        LastFm["Last.fm API"]
        MusicBrainz["MusicBrainz API"]
        Spotify["Spotify API"]
        TasteDive["TasteDive API"]
        CoverArtArchive["CoverArtArchive API"]
        Tmdb["TMDB API"]
        Discogs --> Metadata\\Infrastructure\\Api\\Discogs
        LastFm --> Metadata\\Infrastructure\\Api\\LastFm
        MusicBrainz --> Metadata\\Infrastructure\\Api\\MusicBrainz
        Spotify --> Metadata\\Infrastructure\\Api\\Spotify
        TasteDive --> Metadata\\Infrastructure\\Api\\TasteDive
        CoverArtArchive --> Metadata\\Infrastructure\\Api\\CoverArtArchive
        Tmdb --> Metadata\\Infrastructure\\Api\\Tmdb
    end

    subgraph "Lyrics ACL"
        LRCLIB["LRCLIB API<br/><small>lrclib.net</small>"]
        LrclibClient["LrclibClient<br/><small>implements LrclibClientInterface</small>"]
        LRCLIB --> LrclibClient
    end

    subgraph "Transcode ACL"
        FFmpeg["FFmpeg"]
        FFmpegAdapter["FFmpegAdapter<br/><small>implements FFmpegPortInterface</small>"]
        Executor["ProcessExecutor"]
        Native["Native execution daemon<br/><small>bin/worker-native.php</small>"]
        FFmpegAdapter -->|"exec()"| Executor
        Executor -->|"NativeExecutionClient<br/>Unix socket"| Native
        Native -->|"runs"| FFmpeg
    end
```

### OAuth 2.0 Resource Server (Auth Context)

Auth uses the League OAuth2 Server library only for its `ResourceServer`, which validates access tokens; Auth issues tokens itself, at login and refresh and through its own authorization server endpoints under `/api/oauth/`. `config/services.yaml` aliases League's access token and refresh token repository interfaces to the adapters in `Auth\Infrastructure\Adapter\OAuth`. The adapters translate between League's data structures and Bånder's domain models, preventing the external library's concepts from leaking into the domain layer.

### External API Adapters (Metadata Context)

The Metadata context wraps seven external services behind internal adapters. Each adapter translates external API responses into domain-level DTOs before they enter the matching pipeline.

| External Service | Location |
|-----------------|----------|
| Discogs | `Metadata\Infrastructure\Api\Discogs\` |
| Last.fm | `Metadata\Infrastructure\Api\LastFm\` |
| MusicBrainz | `Metadata\Infrastructure\Api\MusicBrainz\` |
| Spotify | `Metadata\Infrastructure\Api\Spotify\` |
| TasteDive | `Metadata\Infrastructure\Api\TasteDive\` |
| CoverArtArchive | `Metadata\Infrastructure\Api\CoverArtArchive\` |
| TMDB | `Metadata\Infrastructure\Api\Tmdb\` |

### LRCLIB API (Lyrics Context)

The LRCLIB lyrics database API is isolated behind `LrclibClientInterface`. The `LrclibClient` adapter uses Symfony HttpClient to communicate with LRCLIB endpoints (`/api/get`, `/api/search`, `/api/get/{id}`). A fetch sends one request, to `/api/get`. Every request first takes a turn under the `lrclib` rate limiter that all processes share, and waits out a pause LRCLIB asked for. No authentication required.

### FFmpeg (Transcode Context)

FFmpeg is isolated behind `FFmpegPortInterface`. `ProcessExecutor` sends each FFmpeg command through the native execution client, and the session encoder starts through `NativeProcessSpawner` on the same client, so inside the worker deployment pair FFmpeg runs only in the execution unit's native daemon (`bin/worker-native.php`). The web server starts no encoder. `ProcessExecutor` runs a command locally with `proc_open()` only in standalone tools.

---

## Communication Patterns

```mermaid
graph TD
    subgraph "Pattern 1: Domain Event"
        E1["Publisher Context"] -->|"EventDispatcher::dispatch()"| E2["OutboxSubscriber<br/>domain_event_outbox"]
        E2 -->|"app:outbox:consume replay"| E4["NotificationBridgeSubscriber"]
        E4 -->|"CreateNotificationCommand"| E3["Notification Context"]
    end

    subgraph "Pattern 2: Messenger Command"
        M1["Publisher Context"] -->|"MessageBus::dispatch()"| M2["Handler in another context"]
    end

    subgraph "Pattern 3: Port Interface"
        P1["Controller"] -->|"injects Port"| P2["Infrastructure Implementation"]
    end

    subgraph "Pattern 4: WebSocket"
        W1["Swoole WS Server"] -->|"WebSocketPusher<br/>LiveFrameSender"| W2["Connected Clients"]
    end
```

### Pattern 1: Domain Event (In-Process Dispatch and Outbox Replay)

- **Publisher:** Any context dispatches via `EventDispatcherInterface::dispatch()`; in-process listeners such as `LivePartyRoomListener` run at once
- **Consumer:** `OutboxSubscriber` stores the event in `domain_event_outbox`; `app:outbox:consume` replays it, and `NotificationBridgeSubscriber` creates a notification when the event has a category mapping
- **Use when:** Broadcasting that something happened in the domain

### Pattern 2: Messenger Command (Asynchronous)

- **Publisher:** Any context dispatches via `MessageBusInterface::dispatch()`
- **Consumer:** Handler in another context with `#[AsMessageHandler]`
- **Use when:** Requesting another context to perform an action (e.g., Catalog asking Metadata to extract covers)

### Pattern 3: Port Interface (Synchronous, In-Process)

- **Consumer:** Controller injects `Application/Port/<PortInterface>`
- **Provider:** Infrastructure service implements the port interface
- **Use when:** The Interface layer needs to invoke Application/Domain logic without depending on infrastructure

### Pattern 4: WebSocket (Real-Time)

- **Server:** `Swoole\WebSocket\Server` at `/api/ws`, managed by Shared infrastructure; no SSE endpoint remains
- **Push:** `WebSocketPusher` in Shared for replies and party room broadcasts; `LiveFrameSender` for `live.*` change hints
- **Consumers:** Party (real-time playback sync and member events), Session (`session.snapshot` pushes), Transcode (`transcode.position` reports from clients), and views such as notifications and admin pages, which reread over HTTP after a `live.changed` hint
- **Use when:** Pushing real-time updates to connected clients

---

## Context Maturity Notes

| Context | Layer Completeness | Aggregate Pattern | Notes |
|---------|-------------------|------------------|-------|
| Auth | Full 4-layer + features | State object | Most mature. Own OAuth authorization server; League resource-server ACL. 8 domain events. |
| Catalog | Full 4-layer | State objects | Core domain. PGroonga search on the song, album, artist and movie repositories. 6 aggregates. |
| Library | Full 4-layer | State object | Orchestrates scanning pipeline. Hands discovered files to Catalog as `FilesDiscovered` messages; imports only Auth ports from other contexts. |
| Media | Full 4-layer | State object | Storage/streaming abstraction. |
| Metadata | Full 4-layer (value objects only in Domain) | No aggregates | Operates on Catalog data. Admin port and the published MusicBrainz lookup and sync contracts. 7 external APIs. |
| Playlist | Full 4-layer | No state object | Manual playlists; smart playlists store rules that nothing evaluates. |
| Recommendation | Full 4-layer | Old positional-arg pattern | Has CQRS queries. Candidate for state-object migration. |
| Activity | Full 4-layer | No state object | Simple record/play model. |
| Notification | Full 4-layer | No state object | Event-driven consumer. Multi-channel delivery. |
| Transcode | Full 4-layer | State objects | Heaviest infrastructure. FFmpeg runs in the worker deployment pair's execution unit. |
| Party | Full 4-layer | State objects | WebSocket-driven. Real-time sync. 11 CQRS handlers. |
| UserPreference | Full 4-layer | State object | Simple CRUD context for the preference subsystems. User settings are written through two command handlers and published to Auth and Notification through a narrow contract. |
| Filesystem | Partial (no 4-layer) | None | Utility: MIME detection + file watcher. |
| Lyrics | Full 4-layer | State object | LRCLIB integration with cached-first strategy. REST API + console commands. Anti-corruption layer for LRCLIB. |
