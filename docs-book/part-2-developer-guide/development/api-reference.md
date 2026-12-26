# API Reference

Bånder exposes a resource-oriented JSON API documented with OpenAPI. It identifies resources by 21-character NanoID public IDs, pages collections by cursor or offset, reports errors in a standard envelope, and builds responses in resource classes owned by each context.

## OpenAPI Specification

`NativeOpenApiExporter` assembles native `OpenApi\Spec` declarations from
controllers and referenced request/resource classes, resolves their schemas and
compiles the document through the native OpenAPI 3.0 pipeline. Symfony route
metadata supplies route paths, methods and missing path parameters. Explicit
request schemas own required fields, defaults, nullability and constraints;
Symfony validation does not infer them for the exporter.

Reusable schemas use stable `component:` names and keyed Schema properties.
Native class references connect request bodies and responses to those schemas.
See [Adding a Feature](adding-a-feature.md#10-request-dto) for declaration examples.

The CLI command and protected `GET /api/doc.json` endpoint share the application
`OpenApiExporterInterface`; its service alias selects the native Infrastructure
implementation. The JSON route is declared in `config/routes/openapi.yaml`.
The repository tracks `openapi.json`, which supplies the web Orval client. After
changing an API contract, export the specification and regenerate the client:

```bash
make exec cmd="php bin/console app:export-openapi-spec --output=/tmp/baander-openapi.json"
make exec cmd="cat /tmp/baander-openapi.json" > openapi.json
```

The preview mounts application source read-only, so the first command writes the
export to the container's temporary directory and the second redirects it to the
host's tracked file.

Run `app:export-openapi-spec --check` to compare the tracked file with the current export without writing it. The web client has `yarn generate` and `yarn generate:check` scripts in `ui/web`; the latter regenerates the client and fails on a tracked diff.

The default export covers application `/api` routes; the generated documentation endpoint `/api/doc.json` is excluded. Operational endpoints such as `/health` and `/metrics`, WebSocket paths and `/.well-known` discovery endpoints are outside that export.

See the [export command documentation](../../part-1-operator-guide/commands/app-export-openapi-spec.md) for full details.

## REST Conventions

### Resource-Based URLs

Endpoints follow a resource-oriented pattern. A collection lives under a plural noun; each endpoint defines the identifier of an individual resource.

| Pattern | Example |
|---------|---------|
| List collection | `GET /api/playlists/` |
| Create resource | `POST /api/playlists/` |
| Read single resource | `GET /api/playlists/{publicId}` |
| Update resource | `PATCH /api/playlists/{publicId}` |
| Delete resource | `DELETE /api/playlists/{publicId}` |

### Public Identities

A persisted entity has an internal UUID and a separate `PublicId`. Public IDs are 21-character NanoIDs matching `^[0-9a-zA-Z_-]{21}$`, for example `V1StGXR8_Z5jdHi6B-myT`. Addressable resources expose their own identity as `publicId`, without the internal primary-key fields `uuid` or `id`. Existing snake-case resource contracts retain `public_id`.

Public requests, responses, cursors, signed delivery paths and WebSocket messages use public IDs for persisted entities. Relationship names such as `userId`, `songId`, `videoId`, `libraryId` and `parentId` retain their names and carry the related entity's public ID. A route parameter named `{id}` can also require a public ID; its name does not authorize a UUID fallback. Deliberate slug routes, such as genre routes, retain their documented public names. Public IDs identify resources; access still depends on ownership, roles and library membership.

Protocol identifiers have separate meanings. OAuth token IDs, WebAuthn credential IDs, provider IDs, browser device tokens and failed-transport integer message IDs are not entity primary keys. Read the parameter schema for these values. WebAuthn user handles use the user's public ID; credential IDs remain authenticator-generated protocol values.

### Device and Playback Identities

A device resource exposes both `publicId`, its persisted public identity, and `deviceId`, the browser-generated UUID token used to register that device. Rename and forget requests at `/api/devices/{deviceId}` take the resource's public ID despite the parameter name. Device registration takes the browser token as `deviceId`.

Playback coordination routes under `/api/session` (`POST /api/session/endpoints`, `/transfer`, `/ack`, `/observe`, `/control`, `/reconcile`, `/recover-local`, `/close`, `/override`, and `GET /api/session/snapshot`) identify the playback endpoint capability through the `X-Baander-Playback-Endpoint` header. `PlaybackSnapshotResource` exposes `selectedDestinationId` and `activeDestinationId` (public IDs of playback destinations, each a browser tab registered as an endpoint), `activeIncarnationId` (the incarnation UUID the server issues when the endpoint registers), and `destinations[]` (`destinationId` + `incarnationId`). A client recognizes its own endpoint by comparing `activeIncarnationId` with the incarnation ID its registration returned.

An EQ profile's `publicId` identifies the profile for updates, deletion and activation. Its optional `deviceId` is an audio-output token supplied by the client; it does not refer to a persisted device. `activeProfileId` carries the selected profile's public ID.

Listening sessions, party sessions and transcode sessions expose their own public IDs. Party REST routes and WebSocket `sessionId` and participant user references use public IDs. Video parameters in `/api/transcode/{videoId}/master.m3u8` and `/api/transcode/{videoId}/manifest.mpd` take the video's public ID, including signed URLs. Segment and rendition URLs retain their transcode-job public IDs. A session queue contains song public IDs.

### Pagination

Each paginated endpoint uses one of three strategies.

**Cursor pagination** is used for large ordered collections, such as the song list (`GET /api/songs/`). Pass `cursor` and `limit` as query parameters. A `CursorPaginatedResponse` includes cursors for both directions.

| Parameter | Type | Description |
|-----------|------|-------------|
| `cursor` | `string`, optional | Opaque cursor from a previous response. Omit to fetch the first page. |
| `limit` | `int`, optional | Items per page. Defaults vary by endpoint. |

The song list accepts a `limit` from 1 to 100, the range the OpenAPI document states; a value outside it answers `400` and is not clamped. To read the whole list, a client follows `meta.next_cursor` while `meta.has_next_page` is true and stops at the first empty page. The web client's `readAllCursorPages()` reads a list this way and stops at a row limit its caller sets; an artist's Play and Shuffle actions set it to 10,000, the most a session queue holds.

**Page-number pagination** is used for the searchable catalog lists (albums, artists, movies, directors, people, TV), a member's loved songs, albums, artists and movies, and the failed-message list. Pass `page` and `limit` as query parameters. `QueryParameters::page()` reads both and computes the offset.

| Parameter | Type | Description |
|-----------|------|-------------|
| `page` | `int`, optional | Page number, starting from 1. |
| `limit` | `int`, optional | Items per page. Defaults vary by endpoint. |

A `page` below 1, a `page` that is not an integer, a `page` for which page × limit exceeds 2⁶³ − 1, the largest signed 64-bit integer, and a `limit` outside the range the OpenAPI document states answer `400`. A page past the last one returns an empty `data` array.

**Limit and offset** is used for lists a client reads to the end, such as the playlist list (`GET /api/playlists/`) and the radio station list (`GET /api/radio/stations`, up to 500 stations a page), and for the activity history and the admin user, login-block and administrator-action lists. Pass `limit` and `offset`, the number of rows to skip, as query parameters; `QueryParameters::pagination()` reads them and answers `400` for a negative offset or a `limit` outside the endpoint's range. Each of these lists answers with a `meta` object that holds `total`, `limit` and `offset`. A client that needs the whole list requests the next offset until it has read `total` rows.

The recommendation lists (`GET /api/recommendations/`, `/api/recommendations/for-you`, `/api/recommendations/source/{sourceType}/{sourceId}` and `/api/recommendations/targeting/{targetType}/{targetId}`) take no page or cursor. Each returns at most `limit` recommendations, highest score first. `limit` runs from 1 to 200 on the first list and from 1 to 100 on the others; a value outside that range answers `400`.

## Response Types

### Single Resource

The envelope depends on the endpoint. `ApiResponsesTrait::successResponse()` wraps its payload in `data`; `created()` returns the payload directly with status `201`. For example, playlist updates return this excerpt inside `data`, while playlist and transcode-session creation return their resources directly:

```json
{
  "data": {
    "publicId": "V1StGXR8_Z5jdHi6B-myT",
    "name": "Chill Vibes",
    "createdAt": "2025-06-15T12:00:00+00:00"
  }
}
```

### Cursor-Paginated Collection

The song list returns a `CursorPaginatedResponse`; other cursor-paginated endpoints, such as the notification list and the job monitor, use their own envelopes. The `meta` object contains navigation cursors and page metadata. The cursor below is a placeholder; clients pass the server-provided cursor unchanged and treat its contents as opaque:

```json
{
  "data": [
    { "publicId": "V1StGXR8_Z5jdHi6B-myT", "name": "Chill Vibes" },
    { "publicId": "0123456789abcdefghijk", "name": "Workout Mix" }
  ],
  "meta": {
    "next_cursor": "<opaque cursor from the server>",
    "prev_cursor": null,
    "has_next_page": true,
    "has_previous_page": false,
    "total": 42,
    "per_page": 20,
    "stale_cursor": false
  }
}
```

| Field | Type | Description |
|-------|------|-------------|
| `next_cursor` | `string \| null` | Cursor to fetch the next page. `null` when there are no more results. |
| `prev_cursor` | `string \| null` | Cursor to fetch the previous page. `null` on the first page. |
| `has_next_page` | `bool` | Whether a next page exists. |
| `has_previous_page` | `bool` | Whether a previous page exists. |
| `total` | `int` | Total number of items matching the query. |
| `per_page` | `int` | Number of items returned per page. |
| `stale_cursor` | `bool` | `true` if a cursor was supplied and the page is empty, for example because the items after it were deleted. The page is not recalculated. A cursor issued for another sort or order gets `400` instead. |

### Offset-Paginated Collection

Returned as a `PaginatedResponse`. The `meta` object contains the page metadata:

```json
{
  "data": [
    { "publicId": "V1StGXR8_Z5jdHi6B-myT", "name": "Chill Vibes" },
    { "publicId": "0123456789abcdefghijk", "name": "Workout Mix" }
  ],
  "meta": {
    "current_page": 1,
    "last_page": 3,
    "per_page": 20,
    "total": 42
  }
}
```

| Field | Type | Description |
|-------|------|-------------|
| `current_page` | `int` | The current page number (1-indexed). |
| `last_page` | `int` | The last available page number. |
| `per_page` | `int` | Number of items returned per page. |
| `total` | `int` | Total number of items matching the query. |

### Error Responses

Every client error on an `/api` path answers in the `ApiError` format, the framework's own included: an unmatched path or one that fails a route requirement, a method the route does not allow (with its `Allow` header), a body that is not JSON, and every rate limiter's `429` (with `Retry-After`). `ExceptionSubscriber` gives such an HTTP exception the message for its status from the `messages` catalog, in the request's language, and never shows the exception's own text. A path counts as an API path when it starts with `/api/` after percent-decoding, as `ApiRequestPath` reads it, so `/%61pi/...` is answered like `/api/...`. A `401` or `403` takes the envelope on every path; other client errors outside `/api`, such as the web app's pages, keep Symfony's renderer. The OAuth protocol endpoints and DPoP nonce challenges answer with OAuth-style `error` and `error_description` strings instead (RFC 6749, RFC 9449), as described under [Authentication](api-authentication.md#authentication):

```json
{
  "error": {
    "message": "Validation failed.",
    "code": 422
  }
}
```

Validation errors include a `details` key mapping each field path to its list of violation messages:

```json
{
  "error": {
    "message": "Validation failed.",
    "code": 422,
    "details": {
      "name": ["This value should not be blank."],
      "email": ["This is not a valid email address."]
    }
  }
}
```

| Field | Type | Description |
|-------|------|-------------|
| `message` | `string` | Human-readable error description. |
| `code` | `int \| string` | HTTP status code on standard `ApiError` responses, or a string error code (`AUTH_INVALID_CREDENTIALS`, `AUTH_TOTP_REQUIRED`, `AUTH_INVALID_TOKEN`) on authenticator failures. |
| `details` | `object`, optional | Field-level error details for validation failures or structured error reasons. |


## Offline Downloads

An app that keeps media on a device asks the server to prepare one file, waits until it is ready, fetches it, and confirms it. This section lists the codes the client meets and what to do about each. The [Download context](../contexts/download.md) explains the mechanisms behind them, and `openapi.json` defines the fields.

| Step | Request |
|------|---------|
| List what the video offers this device | `POST /api/downloads/choices` |
| Get the size of a selection | `POST /api/downloads/estimates`, then `GET /api/downloads/estimates/{estimate}` |
| Start the download | `POST /api/downloads` |
| Follow it | `GET /api/downloads/{download}`, or `GET /api/downloads` for all of the member's |
| Fetch the file | `GET /api/downloads/{download}/file`, at the `transferUrl` of the download |
| Confirm the file | `POST /api/downloads/{download}/fetched` |
| Try a failed download again | `POST /api/downloads/{download}/retry` |
| Cancel it, or free the server's copy | `DELETE /api/downloads/{download}` |

Saved choices for one device are at `/api/devices/{deviceId}/download-presets`. Administrators list and discard every member's downloads at `/api/admin/downloads`. That list comes in pages of 50, or of `limit` up to 100, and `meta.nextCursor` is the `cursor` of the next page. A token delegated to another client needs the `library` scope for the member routes. The file route takes no access token.

### Starting a Download

The app sends a `requestId`, a UUID it makes for the request. When the answer is lost, it sends the same request again: the server answers the existing download with `200` instead of creating a second one with `201`. The body names either a `selection` or a `presetId`, and describes the device in `device`.

A `selection` takes its values from the choices:

| Field | Values |
|-------|--------|
| `resolution` | `source`, or a tier: `360p`, `480p`, `720p`, `1080p`, `1440p`, `4K`, `6K`, `8K`, `10K`, `12K` |
| `videoCodec` | `h264`, `hevc`, `av1`, `vvc` |
| `rateMode` | `quality`, a level from 1 to 5; `bitrate`, in bits per second, at most 1,000,000,000; `size`, in bytes, at most 1024⁴. The number goes into `rateValue`. |
| `audioStreams` | The `streamIndex` of each audio track, the first one the default. At least one, unless the video has none. |
| `subtitles` | The `key` of each text subtitle track the file carries, the first one the default |
| `burnInSubtitle` | The `key` of one subtitle track of either kind to draw into the picture, or `null`. `subtitles` does not name the same track. |
| `keepHdr` | Whether an HDR source stays HDR |

With `original` set to true, the server ignores the other fields and prepares the library's own file.

The answer names what the download is of: `title` holds the `kind` (`movie`, `episode` or `extra`), the public `id` under which progress is reported, the `name`, and for an episode its `series`, `seasonNumber` and `episodeNumber`. `fileName` is the name the transfer suggests. Both are `null` when the member's libraries no longer name the video.

The device names its `screenClass`: `phone`, `tablet`, `laptop`, `desktop`, `tv_1080p` or `tv_2160p`. The class decides how an estimate is scored.

### Choices

An option with `available` false carries one of these reasons. Show the option as unavailable; the same code comes back when a request asks for it anyway.

| Reason | Meaning | Client action |
|--------|---------|---------------|
| `above_source` | The tier is larger than the source, or HDR was asked of an SDR source | Offer the smaller tiers, or SDR |
| `server_cannot_encode` | The server has no encoder for it, or is still checking its encoders after a start | Offer other options, and ask for the choices again later |
| `device_cannot_decode` | The device, as described, does not play it | Offer other options |
| `quality_policy` | The server's quality policy does not qualify the tier | Offer other tiers |
| `user_cap` | It is above the member's highest download resolution | Offer smaller tiers |
| `duration_unknown` | The bitrate mode needs the length of the video, which is unknown | Offer a quality level or a target size |
| `disc_title` | A disc title has no original file | Offer the conversions |
| `dolby_vision_profile` | The source is Dolby Vision profile 5, and the server cannot convert it or the device cannot play it | Offer what remains |
| `downloads_disabled` | The member may not download | Show that an administrator can allow it |
| `no_download_slots` | The server makes no conversions | Offer the original |

Each audio track has an `action`, `copy` or `convert`. Each subtitle track has a `delivery`, `soft` or `burn_in`, and a track of pictures the reason `image_subtitle`. Only a `soft` track can be named in `subtitles`; either kind can be the `burnInSubtitle`.

`rate_too_low` is no reason of an option, because it depends on the number: a request gets it when the audio tracks alone use up the bitrate or the size.

### Estimates

The original, a bitrate and a target size are answered at once with `200` and no `id`. A quality level is measured: the server answers `202` with a `Location`, and the app reads that route until the state is final. A measurement that already exists is answered with `200`.

| State | Meaning | Client action |
|-------|---------|---------------|
| `queued` | Waits for a download slot, at `queuePosition` | Read it again |
| `running` | Encodes samples, at `progressPercent` | Read it again |
| `ready` | `estimatedBytes` and `quality` hold the result | Show them |
| `failed` | Ended with a failure reason | Explain the reason; the member can still pick another selection |
| `cancelled` | Ended with a cancellation reason | After `member`, use the newer estimate that replaced it |

The reasons are the failure and cancellation reasons of [a download](#reasons). A member has one estimate in work, and asking for another selection cancels the one before it.

`quality.model` names the VMAF model that gave the scores: `vmaf_v1.0.16_5d0h` for phones and tablets, `vmaf_v1.0.16_3d0h` for laptops, desktops and 1080p televisions, and `vmaf_v1.0.16_1d5h_2160` for 2160p televisions. Never compare scores of different models. `quality.basis` is `sdr`, or `sdr_approximation` when an HDR picture was scored through SDR copies; mark such a score as approximate.

### States

| State | Meaning | Client action |
|-------|---------|---------------|
| `queued` | Waits, with the reason `slot` or `storage` | Show `queuePosition` and read the download again |
| `preparing` | The server works on the file; `stage` and `progressPercent` tell how far | Show the progress |
| `paused` | Lost its slot for a while and continues by itself | Show the reason; offer no resume |
| `ready` | The file can be fetched | Fetch it from `transferUrl`, check it and confirm it |
| `fetched` | A device confirmed the file; the server keeps it until `purgeAfter` | Nothing. Until then the app can fetch it again if it lost its copy. |
| `expired` | The server removed its copy after a fetch | Keep the local file; to fetch again, create a new download |
| `released` | The server gave up its copy | Keep a local file that was fetched before; otherwise create a new download |
| `failed` | Ended with a failure reason | Explain it and offer a retry |
| `cancelled` | Ended with a cancellation reason | Stop any transfer |

`progressPercent` is the progress of the stage, so it starts again at each one:

| Stage | What the server does |
|-------|----------------------|
| `sampling` | Measures samples of a quality level that has no estimate |
| `audio` | Prepares the audio tracks |
| `video` | Encodes the video |
| `finishing` | Joins and checks the file |
| `checksum` | Computes the SHA-256; the only stage of an original file |

A change of state, stage, reason or progress reaches the member's sessions through the `downloads` family of [live updates](../contexts/download.md#live-updates). An app without that connection reads the list again while a download is active.

### Reasons

| Reason | State | Meaning | Client action |
|--------|-------|---------|---------------|
| `slot` | `queued` | Waits for a download slot | Wait |
| `storage` | `queued` | Waits for room in the download storage, or filled the server's disk while it was encoded and continues once there is room | Wait, or let the member delete prepared downloads |
| `live_playback` | `paused` | A playback start took the slot | Wait |
| `estimate` | `paused` | A size estimate took the slot | Wait |
| `source_unavailable` | `failed` | The video or its file is gone | A retry answers `409` until the file is back |
| `source_changed` | `failed` | The source is not the file the download began with | Retry; the server starts a new download from the changed file |
| `encoder_unavailable` | `failed` | The server lost the encoder for the selection | Read the choices again and offer another selection |
| `server_storage_full` | `failed` | The file needs more than the whole download storage | Offer a smaller file |
| `encode_failed` | `failed` | An encode or a check of the file failed | Offer a retry |
| `run_time_exceeded` | `failed` | An encode ran past its time limit | Offer a smaller resolution or another codec |
| `target_exceeded` | `failed` | The file does not fit the target size | Offer a larger size or a smaller resolution |
| `member` | `cancelled` | The member cancelled or deleted it | Nothing |
| `permission_revoked` | `cancelled` | The member may no longer download | Say so; offer no retry |
| `access_revoked` | `cancelled` | The member's libraries no longer hold the video | Say so; offer no retry |
| `account_departed` | `cancelled` | The account was disabled | Nothing |
| `admin` | `cancelled` | An administrator discarded it | Say so |

### Transfer

`transferUrl` is a path on the server the app is signed in to. It is present while the download is `ready` or `fetched`, and only for a session signed in with an access token. The path carries a token, so a background download manager can fetch it without credentials. It has no expiry time and works while the file stays and the session that read it lives.

1. Request the file and write it under a temporary name.
2. After an interruption, continue with `Range` and with `If-Range` set to the `ETag` of the first answer. `206` continues the file. `200` is the whole file, because the server's file is another one: start again from the first byte.
3. Hash the stored file with SHA-256 and compare it with `sha256` of the download. `Repr-Digest` carries the same value in Base64.
4. Give the file its final name; `Content-Disposition` suggests one with the right extension.
5. Send the hash to `POST /api/downloads/{download}/fetched`. Repeat the confirmation when its answer is lost: a repeated one changes nothing.

| Answer | Reason | Client action |
|--------|--------|---------------|
| `403` on the file | None | The session that read the download ended, or the member may no longer have the file. Read the download again and try its new `transferUrl` once; when that is refused too, stop. |
| `409` on the file | `source_changed` | The library file behind an original changed. Delete the partial file and create a new download. |
| `410` on the file or the confirmation | None | The server no longer keeps the file. Stop the transfer; keep a file whose checksum already matched. |
| `416` on the file | None | The range starts past the end. Compare the partial file with `fileBytes`, or start again. |
| `409` on the confirmation | `not_ready` | The download is not prepared. Read it again. |
| `422` on the confirmation | `checksum_mismatch` | The stored file is damaged. Delete it and fetch it again. |

### Refused Requests

A refused request names its cause in `error.details.reason`. Creating a download from a preset answers a choice reason with `409`, because the preset was valid and the video does not offer it; a `selection` gets `422`.

| Status | Reason | Request | Meaning |
|--------|--------|---------|---------|
| `403` | `guest_account` | Choices, estimate, create, retry | A guest account never downloads |
| `403` | `account_disabled` | Choices, estimate, create, retry | The account is disabled |
| `403` | `downloads_disabled` | Estimate, create, retry | The member may not download |
| `403` | `media_unavailable` | Retry | The member's libraries no longer hold the video |
| `409` | `active_limit` | Create, retry | The member has as many active downloads as allowed |
| `409` | `not_retryable` | Retry | The download did not fail |
| `409` | `source_changed` | Retry | The source changed and lacks a track the download chose, or the download is older than the stored device description a retry needs; create a new download |
| `409` | `source_unavailable` | Retry | The video or its file is gone |
| `409` | `name_taken` | Preset create and update | The device has a preset with that name |
| `422`, `409` | `rate_too_low` | Estimate and create with `422`; create from a preset and retry with `409` | The audio tracks alone use up the bitrate or the size |
| `422` | `unknown_device` | Create | `deviceId` is not one of the member's devices |
| `422` | `unknown_preset` | Create | `presetId` is not one of the device's presets |

A retry answers `200` with the same download, queued again. When the source changed, it answers `201` with a new download and its `Location`, and the failed one stays failed. The new one is checked against the choices for the device as the failed one's request described it, so it can be refused with a choice reason and `409`.

## Resource Pattern

Controllers never serialize domain models directly. Each context defines `AbstractResource` subclasses that map domain models to API response shapes. A resource class exposes a static `from()` method that accepts a domain model or read view and returns the serialized array. This excerpt from `PlaylistResource` shows the public identifier and timestamp field names:

```php
final class PlaylistResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PlaylistReadView);

        return [
            'publicId' => $source->getPublicId()->toString(),
            'name' => $source->getName(),
            // Other playlist fields omitted from this excerpt.
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
```

Serialization therefore lives in the context that owns the domain model, and a change to the domain structure does not change the API response shape unless the resource changes. See [Coding Conventions](coding-conventions.md) for the port pattern that controllers use to invoke application logic.
