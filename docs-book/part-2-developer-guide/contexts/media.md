# Media

The Media context handles media file operations: image storage (album art, artist art, playlist art), WebP derivative conversion, BlurHash generation for placeholder thumbnails, playback delivery negotiation, and media file streaming. It provides the storage and playback-access abstractions that other contexts use when persisting or serving binary files.

## Domain Models

### Aggregate Roots

| Model | Key Properties | Purpose |
|-------|---------------|---------|
| `Image` | `id`, `publicId`, `path`, `extension`, `mimeType`, `blurhash`, `size`, `width`, `height`, `imageableType`, `albumId`, `artistId`, `playlistId`, `createdAt`, `updatedAt` | Represents a stored image with dimensions, BlurHash, and owner association (`ImageState`) |

### Value Objects & Read Models

| Model | Key Properties | Purpose |
|-------|---------------|---------|
| `StoredFile` | `path`, `mimeType`, `size` | Value object representing a file stored on disk |
| `TrackStreamMetadata` | `publicId`, `filename`, `filePath`, `mimeType`, `size`, `codec`, `bitrate`, `sampleRate`, `channels`, `length`, `containerFormat`, `streamIndex`, `sourceHash` | Metadata for a streamed audio track |
| `ImageReadView` | `id`, `publicId`, `path`, `extension`, `mimeType`, `blurhash`, `size`, `width`, `height`, `imageableType`, `albumPublicId`, `artistPublicId`, `playlistPublicId`, `createdAt`, `updatedAt` | Read model returned for visible images with visibility-filtered owner public IDs |

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `GenerateImageDerivativeCommand` | `GenerateImageDerivativeHandler` | Generates a WebP conversion or size preset (`thumb`, `small`, `medium`, `large`) on the `async` transport via `ImageDerivativePortInterface` |
| `DeleteImageFilesCommand` | `DeleteImageFilesHandler` | Deletes up to 500 stored image files and their WebP derivatives whose `Image` records are gone, on the `async` transport; a file that cannot be deleted is logged |
| `PruneMissingImagesCommand` | `PruneMissingImagesHandler` | Scans stored `Image` records in batches and deletes records whose backing files no longer exist in `StoragePortInterface` |

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `ImagePortInterface` | Image CRUD and visibility-scoped read/BlurHash operations | `ImageService` |
| `LibraryImagesInterface` | The storage paths of a library's images, and the queued deletion of those files after the library is deleted | `LibraryImages` |
| `StoragePortInterface` | Abstract file storage for binary data (`store`, `storeFromStream`, `read`, `readAsStream`, `delete`, `exists`, `size`, `mimeType`, `resolve`) | `FlysystemStorage` (Flysystem adapter) |
| `StreamPortInterface` | Track path resolution, `TrackStreamMetadata` lookup, and library ID lookup for a track | `StreamService` |
| `SpokenItemsInterface` | The books and podcast episodes that can play: the library of an item, an item with its files and chapters, and one file. [Spoken Audio](spoken-audio.md) implements it (`Media Spoken Items Contract`) | `PlayableBooks` |
| `SpokenSourcePortInterface` | A file of a book or an episode for a member who can open its library, resolved inside the library | `SpokenSourceService` |
| `SpokenDeliveryPortInterface` | Chooses the delivery of such a file, see [Books and episodes](#books-and-episodes) | `SpokenDelivery` |
| `Mp3PlacesInterface` | Whether players miss a place in an MP3 file, from its first frame | `Mp3FileHead` |
| `DeliveryDecisionPortInterface` | Chooses compatible playback delivery (`Original`, `Copy`, `Cached`, `Encoded`, `Incompatible`) for video and audio tracks | `DeliveryDecisionService` |
| `PlaybackMediaAccessInterface` | Asserts that a user has library access to a track, a video, or a book or episode (`Media Playback Access Contract`) | `PlaybackMediaAccess` |
| `MediaReadScopeProviderInterface` | Builds the `MediaReadScope` for a user UUID or the current authenticated principal | `MediaReadScopeProvider` |
| `ImageConversionPortInterface` | Converts images to WebP and responsive WebP size presets | `ImageConversionAdapter` |
| `ImageDerivativePortInterface` | Generates locked, atomic WebP derivatives in storage | `ImageDerivativeGenerator` |
| `MediaAdminPortInterface` | Image storage statistics, missing-file dry-run checks, and pruning dispatch for admin endpoints and CLI commands | `MediaAdminService` |

## API Endpoints

All endpoints are prefixed with `/api`.

| Method | Path | Controller | Purpose |
|--------|------|------------|---------|
| `GET` | `/api/images/{publicId}` | `ImageController` | Get image metadata (dimensions, MIME type, size) |
| `GET` | `/api/images/{publicId}/file` | `ImageController` | Serve the image file binary (or a cached WebP derivative / `preset`). The source is served with the media type recorded for the image when it is JPEG, PNG, WebP or GIF, and a derivative as `image/webp`; any other recorded type goes out as an `application/octet-stream` attachment. Every response carries `Content-Security-Policy: default-src 'none'; sandbox`, so a file that parses as SVG or HTML cannot run script at the application origin |
| `GET` | `/api/images/{publicId}/blurhash` | `ImageController` | Get the BlurHash placeholder string for progressive image loading |
| `GET` | `/api/stream/track` | `StreamController` | Stream a track by public ID after checking library access; supports byte ranges. With `format` (`opus`, `aac` or `mp3`) and an optional `bitrate` in bits per second, streams a cached transcoded rendition while `transcode.enabled` is on (see [Transcode](transcode.md#audio-renditions)) |
| `POST` | `/api/stream/delivery` | `DeliveryController` | Choose a compatible delivery mode (`original`, `copy`, `cached`, `encoded`, `incompatible`) and signed URL for a video, a track or a file of a book or an episode |
| `GET, HEAD` | `/api/stream/video` | `OriginalMediaController` | Deliver an authorized original video with byte-range support. A signed URL needs no token; a request that presents a delegated token needs its `library` scope |
| `GET, HEAD` | `/api/stream/original/track` | `OriginalMediaController` | Deliver authorized original track audio, stream-copied AAC (`mode=copy`), or a completed cached audio rendition with byte-range support. A signed URL needs no token; a request that presents a delegated token needs its `library` scope |
| `GET, HEAD` | `/api/stream/original/spoken` | `OriginalMediaController` | Deliver a file of a book or an episode: the file itself, its copy in MP4 (`mode=copy`) or its conversion (`format`). The URL comes signed from `/api/stream/delivery` |
| `GET` | `/api/spoken-items/{publicId}` | `SpokenItemController` | What a player needs of a book or an episode: title, byline, cover, files and chapters |
| `GET, HEAD` | `/api/receiver/spoken` | `ReceiverMediaController` | A file of the book or the episode that a receiver grant names; `file` is its public ID. A grant for a rendition needs its conversion [negotiated](#books-and-episodes) |
| `GET` | `/api/admin/media/storage-stats` | `MediaAdminController` | Get image counts and stored byte sizes grouped by owner type (`ROLE_ADMIN`) |
| `POST` | `/api/admin/media/prune-missing` | `MediaAdminController` | Dispatch `PruneMissingImagesCommand` to remove image records with missing files (`ROLE_ADMIN`) |
| `GET` | `/api/admin/media/missing-check` | `MediaAdminController` | Dry-run check listing image records whose backing files are missing (`ROLE_ADMIN`) |

A library file is served with the media type that the container table (`MediaContainer` in the Shared kernel) gives for its probed format and file extension, never a type read from its bytes. Catalog's `VideoService` types a video and `StreamService` types a track. A row with no probed format is typed by its extension. A probed format that no container of the file's kind is read by, or an unlisted extension on an unprobed row, goes out as `application/octet-stream`. `DeliveryDecisionService` names the source's container through the same lookup, so a format the table does not list is never offered as an original. Every file response of `/api/stream/video`, `/api/stream/original/track` and `/api/stream/track`, completed renditions included, carries `Content-Disposition: attachment`, `Content-Security-Policy: default-src 'none'; sandbox` and `nosniff`. The disposition names no file, because Symfony refuses a non-ASCII or `%` fallback name and library files have such names. The disposition and the policy act only on navigation: a signed URL opened as a page downloads the file and runs nothing, while `<video>`, `<audio>`, Media Source Extensions and `fetch` read the body as before. The progressive response of a rendition still being encoded carries the default policy that `SecurityHeadersListener` gives every non-HTML response.

### Books and episodes

A session plays a book or an episode as one item (see [Session](session.md)), and its files are delivered one by one. `POST /api/stream/delivery` with the kind `spoken` takes the public ID of a file. `SpokenDelivery` answers so that a member can continue at any place in it:

| File | Answer |
|---|---|
| The destination decodes it | `original` |
| MP3 with a variable bit rate or without a length header | `copy`, and `cached` once the copy exists: the same audio in MP4, which has an index of its packets |
| The destination cannot decode it | `encoded` while the server converts it, then `cached` |
| The same, and longer than the server [converts in time](../testing/spoken-audio.md#how-long-a-conversion-takes): 20 hours to Opus, 10 hours to AAC or MP3 | `incompatible` with the reason `audio_too_long_to_convert` |

- [Players miss a place](../testing/spoken-audio.md#how-far-players-miss-a-place) in such an MP3 file by seconds or minutes. mpv does not, because it reads the file up to the place. The desktop app says so with `findsPlacesInMp3` in its request and gets the original. Songs are delivered as before.
- `Mp3FileHead` reads the first frame of the file at each request, which took less than a millisecond for each of the 68 MP3 files of the [sample recordings](../testing/spoken-audio.md#real-recordings). The database keeps nothing about it, so a file that was replaced is judged as it is now.
- Asking for a delivery begins the copy or the conversion. The URL of a copy waits for it, up to 60 seconds; after that the answer is `503` with `Retry-After`. When a copy has failed, the answer is `original`, because wrong places are better than silence, or a conversion where the destination cannot open the file's container.
- The URL of a conversion plays from the beginning while the conversion runs, without byte ranges. To continue at a later place, a client asks again until the answer is `cached`. It asks at least every 20 seconds, because work that nobody asks for [goes behind the rest](transcode.md#the-queue).
- `SpokenConversion` has the rule for conversions, which the negotiation and both routes share: the lengths of the table, and at most 128 kbps or `transcode.max_bitrate`, in the first of Opus, AAC and MP3 that the destination plays. A bit rate in a request or a receiver grant changes nothing.
- A member has at most two unfinished conversions. While both are under way, the answer for a third file is `encoded` without a URL, and the client asks again.
- `/api/stream/original/spoken` and `/api/receiver/spoken` begin no work. They send what the negotiation asked for, and answer `409` with the reason `artifact_unavailable` when there is nothing: no negotiation, or a file that has left the cache since. The client then negotiates again; for a receiver, the device that holds the session does so with the receiver's abilities.

### Media types of originals

An original file is served with the `Content-Type` that `MediaContainer::mediaType()` gives its container. A player, the planned native iOS and Android apps included, receives one of these values:

| Container | Extensions | Media type |
|-----------|------------|------------|
| MP3 | `mp3` | `audio/mpeg` |
| FLAC | `flac` | `audio/flac` |
| Ogg | `ogg`, `oga` | `audio/ogg` |
| Ogg Opus | `opus` | `audio/ogg` |
| WAV | `wav`, `wave` | `audio/wav` |
| AAC (ADTS) | `aac` | `audio/aac` |
| MPEG-4 audio | `m4a`, `mp4a`, `m4b` | `audio/mp4` |
| WMA | `wma` | `audio/x-ms-wma` |
| AIFF | `aif`, `aiff`, `aifc` | `audio/aiff` |
| MPEG-4 | `mp4`, `m4v` | `video/mp4` |
| QuickTime | `mov` | `video/quicktime` |
| Matroska | `mkv` | `video/x-matroska` |
| WebM | `webm` | `video/webm` |
| AVI | `avi` | `video/x-msvideo` |
| WMV | `wmv` | `video/x-ms-wmv` |

An Ogg Opus file goes out as `audio/ogg`, the type RFC 7845 registers for it.

WebM is the profile of Matroska that holds only VP8, VP9 or AV1 video with Vorbis or Opus audio, and one demuxer reads both. A probed `.webm` file is therefore WebM only when its video codec and the codec of every audio stream are among those. Otherwise it is Matroska: it goes out as `video/x-matroska`, and delivery offers it as the original only to a destination that lists `matroska`. A row without a probed format is typed by its extension alone.

A completed audio rendition goes out as `audio/ogg` for Opus, `audio/aac` for AAC and `audio/mpeg` for MP3, and a stream copy of AAC or MP3 audio as `audio/mp4`.

## Infrastructure

| Component | Purpose |
|-----------|---------|
| `FlysystemStorage` | Abstract filesystem storage via Flysystem. Provides a unified API regardless of whether files are stored on local disk, S3, or another adapter. |
| `ImageService` | Implements `ImagePortInterface` over `ImageRepositoryInterface`. |
| `StreamService` | Implements `StreamPortInterface` using Catalog's `SongRepositoryInterface` and Library's `LibraryMediaFileResolverInterface`. |
| `MediaReadScopeProvider` | Implements `MediaReadScopeProviderInterface` using Auth's `AuthenticatedUserIdentityInterface` and Library's `LibraryReadScopeProviderInterface`. |
| `MediaAdminService` | Implements `MediaAdminPortInterface` for storage stats, missing-image checks, and pruning job dispatch. |
| `BlurHashGenerator` | Generates a compact BlurHash string from an image. Used by the frontend to render a low-fidelity placeholder while the full image loads. |
| `ImageConversionAdapter` | Implements `ImageConversionPortInterface` by delegating to the image-processing package's `GdImageConverter`, which uses GD to publish WebP files and responsive presets (`thumb`, `small`, `medium`, `large`) atomically. |
| `ImageDerivativeGenerator` | Implements `ImageDerivativePortInterface` with file locking (`flock`) around `ImageConversionPortInterface`. |
| `MediaMessagePayloadCodec` | Encodes `DeleteImageFilesCommand`, `GenerateImageDerivativeCommand` and `PruneMissingImagesCommand` for the `async` transport and job monitor. |
| `ImageEntity` | Doctrine ORM entity for the `images` table. |
| `PruneMissingImagesCommand` | Console command (`app:image:prune-missing`) that removes image records whose backing files no longer exist in storage, or lists them with `--dry-run`. |
| `ImageStatsCommand` | Console command (`app:image:stats`) that shows image counts and stored sizes by owner type. |

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|--------------|
| Depends on | Shared | Uses `Uuid`, `PublicId`, `MediaReadScope`, `JobMonitorAdministrationInterface`, and `SystemSettingsPortInterface` for the transcoding settings |
| Depends on | Auth | `MediaReadScopeProvider` resolves the current user through `AuthenticatedUserIdentityInterface` |
| Depends on | Catalog | `DeliveryDecisionService`, `PlaybackMediaAccess`, and `OriginalMediaController` use `VideoPortInterface`; `StreamService` reads songs via `SongRepositoryInterface`; `ImageEntity` and `ImageRepository` join `AlbumEntity` and `ArtistEntity` |
| Depends on | Library | `MediaReadScopeProvider` uses `LibraryReadScopeProviderInterface`; `StreamService` resolves track files inside their library root through `LibraryMediaFileResolverInterface` |
| Depends on | Party | Watch-party playback shares the video playback access rules enforced across `Media`, `Transcode`, and `Party` |
| Depends on | Playlist | `ImageEntity` and `ImageRepository` join `PlaylistEntity` to scope playlist cover visibility |
| Depends on | Transcode | `StreamController`, `OriginalMediaController`, `DeliveryController`, `DeliveryDecisionService`, and `DeliveryCompatibility` use `AudioRenditionPortInterface` (the `Transcode Audio Rendition Contract` Deptrac layer), `MediaExecutionPolicyInterface`, `CompletedVideoArtifactPort`, `CompletedVideoDeliveryPort`, `CopyPresentationPortInterface`, and `StreamAuthPortInterface` |
| Depended on by | Catalog | Stores and reads cover art images for albums and artists via `ImagePortInterface` and `StoragePortInterface` (`Media Image Contract`) |
| Depended on by | Library | `DeleteLibraryHandler` deletes the image files of a deleted library through `LibraryImagesInterface` (`Media Library Images Contract`) |
| Depended on by | Metadata | `ExtractAlbumCoverHandler` stores extracted album cover art via `ImagePortInterface`, `StoragePortInterface`, and `Image` |
| Depended on by | Session | `PlaybackCoordinator` verifies track and video access via `PlaybackMediaAccessInterface` (`Media Playback Access Contract`) |
| Depended on by | Transcode | `CompletedVideoDeliveryAdapter` checks video playback access via `PlaybackMediaAccessInterface` (`Media Playback Access Contract`) |
| Depended on by | Activity, Recommendation | Enrich activity and recommendation items with cover art via `ImagePortInterface` |
