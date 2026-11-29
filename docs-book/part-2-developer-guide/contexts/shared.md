# Shared Kernel

`src/Shared/` is not a bounded context. It provides cross-cutting infrastructure used by all 21 bounded contexts. It follows the same four-layer structure (Domain, Application, Infrastructure, Interface) but holds no business domain logic of its own.

Before creating a primitive type, an async utility or a shared controller in your context, look for one here.

## Domain Models

### Value Objects

| Model | Purpose |
|-------|---------|
| `Uuid` | UUID value object; generates v7 by default |
| `PublicId` | 21-character NanoID, distinct from UUID identity |
| `Email` | Typed email value object with validation |
| `SystemSetting` | Stored server-wide setting (`key`, `value`, and `updatedAt`) |
| `LibraryReadScope` | Unrestricted, restricted, or empty set of library UUIDs a caller may read |
| `MediaReadScope` | Combines an optional authenticated actor UUID with a `LibraryReadScope` |
| `FilesystemType` | Filesystem backend type (`Local`) |

`PublicId` uses 21 characters matching `^[0-9a-zA-Z_-]{21}$`, for example `V1StGXR8_Z5jdHi6B-myT`. Identifier types remain endpoint-specific; see [PublicId](../architecture/shared-kernel.md#publicid) for UUID and protocol identifier exceptions.

### Pagination

| Model | Purpose |
|-------|---------|
| `Cursor` | Opaque cursor-based pagination token |
| `CursorDirection` | Pagination direction (`next` or `prev`) |
| `CursorPage` | A page of results with cursor metadata (has next/previous cursors) |

### Search

| Model | Purpose |
|-------|---------|
| `SearchOptions` | Encapsulates search query parameters |
| `SearchResult` | A single search result with relevance data |

### Events

| Model | Purpose |
|-------|---------|
| `AbstractDomainEvent` | Base class for all domain events across contexts |
| `DomainEventInterface` | Contract that all domain events must implement |
| `OutboxSubscriber` | Appends serializable domain events (`toPayload()`) to `domain_event_outbox` (`Domain/Event/Outbox/`) |
| `OutboxSubscriberPass` | Compiler pass that registers domain event classes on `OutboxSubscriber` |
| `OutboxRepository` | Claims, renews leases on, marks relayed, and records retry/dead-letter state for `domain_event_outbox` rows |
| `RelayOutboxCommand` / `RelayOutboxHandler` | Relays leased outbox rows through `OutboxEventDispatcherInterface` with exponential backoff and dead-lettering (`OutboxRelayException` on failure) |

### Jobs

| Model | Purpose |
|-------|---------|
| `JobStatus` | Enum of async job statuses (queued, running, finished, failed, cancelled) |

## Repository Interfaces

| Interface | Purpose |
|-----------|---------|
| `Searchable` | Contract for repositories that support full-text search. Implementations use `PgroongaSearchTrait` |

## Swoole Runtime

### Async Sleep

Use `App\Shared\Infrastructure\Swoole\Async` for all sleeping. `Async::sleep()` auto-detects coroutine context and routes to `Swoole\Coroutine::sleep()` or `usleep()` accordingly. Never call `sleep()`, `usleep()`, or `Swoole\Coroutine::sleep()` directly.

Outside a coroutine a signal ends that `usleep()` early, and a Messenger consumer's keepalive alarm arrives every 30 seconds (`WorkerSupervisorRunner` starts the consumers with `--keepalive=30`). A wait that has to last, such as the wait for a turn under a rate limit or for the end of a pause, sleeps through `Async::sleepThroughSignals()` instead: after each wake it reads a monotonic clock and sleeps again for what is left, while signal handlers still run. In a coroutine it sleeps as `Async::sleep()` does. The MusicBrainz adapter's wait for a turn and its 503 back-off use it, and so do the LRCLIB client's waits for a turn and for a pause to end.

### Process Pool

`CpuProcessPool` (`App\Shared\Infrastructure\Swoole\ProcessPool`) runs CPU-bound work in separate worker processes inside Swoole. It starts individual `Swoole\Process` objects, because Swoole forbids creating a `Process\Pool` once the server exists; the workers receive jobs over Unix socket pipes and write their results to a shared `Swoole\Table`. Media encoding and probing do not use `CpuProcessPool`; they run in the worker deployment pair via `NativeExecutionClientInterface` (`bin/worker-native.php`).

### WebSocket

| Component | Purpose |
|-----------|---------|
| `WebSocketConnectionRegistry` | Tracks active WebSocket connections by user |
| `WebSocketPusher` | Pushes messages to connected clients |

## Job Monitoring

Async jobs dispatched via Symfony Messenger are tracked, and can be cancelled, through these components:

| Component | Purpose |
|-----------|---------|
| `JobIdStamp` | Middleware stamp that assigns a unique job ID to dispatched messages |
| `JobMonitoringMiddleware` | Assigns each dispatched message its job ID (`JobIdStamp`) |
| `JobCancellationMiddleware` | Runs each received job as the current job of its coroutine; marks a job that stopped at a cancellation checkpoint `cancelled` and acknowledges it without a retry |
| `JobCancellationCheckpointInterface` | Application port that handlers call between items; `check()` throws `JobCancelledException` once the job was cancelled |
| `JobMonitorService` | Queries job status and history |

See the [CQRS and Messaging](../development/cqrs-and-messaging.md) page for dispatching patterns.

## Messenger

| Component | Purpose |
|-----------|---------|
| `OrdinaryAdmissionTransport` | Wraps the single-delivery Redis transport with worker admission ledger permits (`OrdinaryAdmissionStamp`) |
| `ValidatedSendersLocator` | Verifies outgoing messages against `AsyncWorkloadCatalog` before routing to transport senders |
| `JsonMessageCodec` | Versioned JSON wire codec backed by per-context `MessagePayloadCodecInterface` implementations |
| `AsyncWorkloadCatalog` | Validates admitted asynchronous message classes, their permitted transport (`async` or `scheduler`), resource class, and retry policies |
| `FailureTransportAdministration` | Inspects, retries, and removes failed messages in the Doctrine failure transport |
| `RedisTransportStatus` | Probes the `async` Redis stream depth, consumer liveness, and failure queue depth |
| `UndecodableDeliverySubscriber` | Keeps an envelope that did not decode out of the failure transport |

Every transport signs its envelopes with Symfony's `SigningSerializer`, keyed by `kernel.secret` (`APP_SECRET`). The handler of each type the message codec decodes declares `#[AsMessageHandler(sign: true)]`, and `AsyncWorkloadCompilerPass` fails the container build when a codec type is not signed: the serializer passes an unsigned envelope of an unsigned type through. A worker receives an envelope that is unsigned, altered after signing or undecodable as a `MessageDecodingFailedException`. The failure is unrecoverable, so Symfony's retry listener logs it once; `UndecodableDeliverySubscriber` marks it as already sent to the failure transport, and the worker rejects it. It starts no job attempt and is never relisted. `FailureTransportAdministration` removes such a row when it reads it. The signature carries no nonce or expiry, so a process that holds the Redis credentials can replay an envelope it captured. A fixture that writes to a stream an application worker consumes signs with `MessageCodecFactory::signingSerializer()`.

## Doctrine

| Component | Purpose |
|-----------|---------|
| `UuidType` | Custom Doctrine column type for `Uuid` |
| `PublicIdType` | Custom Doctrine column type for `PublicId` |
| `CitextType` | Custom Doctrine column type for PostgreSQL `citext` columns |
| `JobStatusType` | Custom Doctrine column type for the `JobStatus` enum |
| `GeneratePublicIdListener` | Doctrine event listener that auto-generates `PublicId` values on persist |
| `InstantType` | Replaces Doctrine's `datetime_immutable` and `datetimetz_immutable`: a `timestamptz` instant written and read in UTC with microseconds |
| `DedicatedConnectionFactory` | Builds a DBAL connection outside DoctrineBundle with the same driver middleware |
| `UnknownExecutedMigrationGuard` | Refuses `doctrine:migrations:migrate` when the database records executed migrations the migration directory lacks |

Instants follow one convention. Every instant column is `timestamptz` with no explicit precision, mapped as `datetime_immutable`; `InstantColumnConventionTest` fails on a zone-less or fixed-precision instant column. The only zone-less column is Doctrine Migrations' own `doctrine_migration_versions.executed_at`, which that library parses as `Y-m-d H:i:s`.

`InstantType` writes the UTC instant as `Y-m-d H:i:s.uP`, so neither PHP's time zone nor the session's can shift it, and it reads values back in UTC. `BaanderDriverMiddleware` sets every PostgreSQL session's `TimeZone` to UTC, so zone-dependent SQL such as `::date` and `date_trunc` gives the same answer on every server. A connection built outside DoctrineBundle gets the middleware from `DedicatedConnectionFactory`. SQL written by hand binds an instant through the type (`Types::DATETIME_IMMUTABLE`) or as a UTC `Y-m-d H:i:s.uP` string, and compares ranges half-open; `InstantBindConventionTest` fails on a zone-less or whole-second format in database code.

API output keeps whole seconds (`Y-m-d\TH:i:sP`); cursors keep the microseconds.

## Caching

Cache pools are Redis-backed. `cache.tags` is Symfony's `TagAwareAdapter` over a `RedisAdapter`, which keeps its tag versions as ordinary cache items. `AuthenticatedMarshaller` decorates `cache.default_marshaller`: it prefixes every value with an HMAC-SHA256 tag under a key derived from `kernel.secret`. A value whose tag does not verify is a miss and never reaches `unserialize()`, which Symfony's default marshaller calls with every class allowed. The tag does not cover the cache key, so a process that can write to Redis can move an authenticated value to another key but cannot create one.

## Redis

Connection management and configuration for all Redis-backed features: caching, Messenger transport, and session storage.

## Security

| Component | Purpose |
|-----------|---------|
| `WsTicketAuthenticator` | Redeems single-use WebSocket tickets through the Auth application port |
| `PublicOrigins` (`Application/Http`) | The origins the deployment answers on: `APP_URL`'s origin (`primary`) followed by each origin in `AUTH_EXTRA_ORIGINS`, normalized once. DPoP proof checks and passkey ceremonies read them, and `forRequest()` is the one resolver for every origin the server renders: the request's scheme and host when `all` lists them, `primary` otherwise. A forged `Host`, or one a trusted proxy forwards, can therefore only select a listed origin |
| `SecurityHeadersListener` | Adds the security headers and the web app page's Content-Security-Policy; `connect-src` names the WebSocket origin `PublicOrigins::forRequest()` returns and the primary origin for signed media. Every non-HTML response gets `default-src 'none'; frame-ancestors 'none'; sandbox` unless its controller set a policy |

`SpaController` renders the page's API URL, and `ActivityController`, `UserRecentController`, `AlbumController` and `GetRecommendationsForUserHandler` build cover image URLs, through `PublicOrigins::forRequest()`; recommendations built without a current request use the primary origin. The WebSocket handshake does not use `PublicOrigins`: `WebSocketOriginPolicy` accepts only `APP_URL`'s origin, or the `app.websocket.allowed_origins` list when it is set, so a page served on an extra origin gets a `connect-src` entry for its own socket origin but has its upgrade refused. `trusted_hosts` stays unset, because internal callers reach the web server under Hosts such as `gateway`, `web:9501` and `127.0.0.1:9501`, which a trusted-host list would answer with `400`.

## Logging

| Component | Purpose |
|-----------|---------|
| `BoundedContextLoggerPass` | Compiler pass that binds each bounded context's `LoggerInterface $logger` parameter to its Monolog channel |
| `CorrelationIdProcessor` | Monolog processor that attaches a correlation ID to log entries |
| `StreamSignatureRedactionProcessor` | Monolog processor that redacts `sig`, `token`, and `ticket` query parameters from log records |
| `MonologLoggerResetter` | Closes Monolog logger handlers when Swoole workers reload |
| `MonologHandlerResetterPass` | Compiler pass that tags Monolog logger channels with `MonologLoggerResetter` |

## Settings

Baander has one settings mechanism for both server-wide settings (system scope) and per-user settings (user scope). Each setting is described by a definition that the owning context contributes. Generic definitions drive validation and discovery in the admin settings page, API, and CLI. A feature-managed user setting uses its feature’s endpoints and authorization rules. Shared holds the definitions, registry, parser, and system settings store. UserPreference owns the [user settings store](user-preference.md#user-settings).

### Definitions

`SettingDefinition` (`Domain/Model/Setting/`) is a value object. Its constructor rejects an inconsistent definition with `InvalidArgumentException`.

| Field | Meaning |
|-------|---------|
| `key` | Dot-separated lowercase words, for example `transcode.max_bitrate` |
| `type` | `SettingValueType`: `Boolean`, `Integer`, `Enum`, `String`, or `Document` for a feature-managed user setting |
| `scope` | `SettingScope`: `System` or `User` |
| `label`, `description`, `group` | What the admin settings page shows; settings are grouped by `group` |
| `default` | A scalar default must be an allowed value unless the definition follows a `fallbackKey`. A document has no default |
| `allowedValues`, `valueLabels` | Enum only: the allowed values, all strings or all integers, and an optional display label for each |
| `min`, `max` | Integer only: optional bounds |
| `minLength`, `maxLength` | String only. Optional length bounds measured in UTF-8 code points |
| `editRole` | `ROLE_SUPER_ADMIN` (default) or `ROLE_USER`. A generic user setting with `ROLE_USER` allows self-editing. Super admins can change generic user settings |
| `userVisible` | System only. Marks a system setting that user settings may follow. No endpoint serves system settings to users; a user sees one only as the `resetValue` of a user setting that follows it, and the registry refuses a fallback that is not user-visible |
| `enforced` | `true` (default) when the server acts on the setting. Declare `false` while the setting is defined but nothing reads it yet: the admin page shows a **Not yet enforced** badge and `app:settings:list` shows `not yet` |
| `featureManaged` | User only. The owning feature exposes the setting through its own entry points |
| `fallbackKey` | User only. The system setting this user setting follows; the user setting then has no default of its own, and its default is that system setting's current value |

`SupportedLanguages` lists the email languages with their native names. `i18n.default_language` and the user setting `language` both take their allowed values from it.

### Registry, parser and stores

A context contributes definitions through a class implementing `SettingDefinitionProviderInterface` (`Application/Port/`). Autoconfiguration tags every implementation `baander.setting_definition_provider`, and `SettingDefinitionRegistry` collects them on first use. The registry rejects a key defined twice, and a `fallbackKey` that does not name a system setting of the same type, with `LogicException`.

`SettingValueParser` validates inputs to the generic settings API and CLI. It accepts a CLI string or a decoded JSON value: `true`/`false` or the strings `"true"`/`"false"` for a boolean, an integer or a string of digits for an integer or an integer enum, and a string for a string enum or a string setting. It then checks the value against the definition and returns either the typed value or a `SettingViolation` describing what is allowed.

System settings live in `system_settings` (`key text` primary key, `value jsonb`, `updated_at timestamptz`). A row exists only for a value someone set. `SystemSettingRepository` implements `SystemSettingStoreInterface` with DBAL queries rather than the ORM identity map, so a long-running worker sees an administrator's change on its next read; `SystemSettingEntity` is a read-only schema mapping. `SystemSettings` implements `SystemSettingsPortInterface::get()`, which returns the stored value while the definition allows it and the default otherwise. Its `entries()` and `entry()` also report the stored value and whether it is still valid, for the admin API and the CLI.

`UpdateSystemSettingsHandler` parses every key in the command before it writes any. An unknown key or invalid value raises `InvalidSettingValuesException` with one violation per key, and nothing is written; otherwise all values are saved in one statement. `ResetSystemSettingHandler` deletes the row.

### Endpoints and commands

`SystemSettingsController` is gated with `ROLE_ADMIN`; writes also need the `SYSTEM_SETTINGS` attribute, which `AdminVoter` grants to super administrators only. Each endpoint has a console command that dispatches the same command or reads the same service.

| Endpoint | Command | Purpose |
|----------|---------|---------|
| `GET /api/admin/settings` | `app:settings:list`, `app:settings:get` | System settings with effective value, stored value and validity |
| `GET /api/admin/settings/definitions` | `app:settings:definitions` (`SettingsDefinitionsCommand`) | Generic system and user definitions as the admin page renders them |
| `PATCH /api/admin/settings` | `app:settings:set` | Validate all, then write; `422` with per-key messages |
| `DELETE /api/admin/settings/{key}` | `app:settings:reset` | Reset to the default; `404` for an unknown key |

The user settings endpoints are in [UserPreference](user-preference.md#user-settings), and the administrator's view of a user's settings is in [Auth](auth-inventory.md#admin--user-settings). The operator reference is [Server settings](../../part-1-operator-guide/configuration/server-settings.md#server-settings).

### Adding a setting

1. Add a definition to the owning context's provider in `Application/Settings/`, or create the provider, for example `LyricsSettingDefinitions` implementing `SettingDefinitionProviderInterface`. Give the key a constant on the provider; the code that reads the setting uses it. Autoconfiguration registers the provider.
2. Choose the default so that adding the setting does not change behavior: it equals what the server did before the setting existed.
3. Read the setting where the behavior happens, every time it happens. A system setting is read with `SystemSettingsPortInterface::get()`. Do not cache the value in a long-lived service; reading fresh is what lets a change apply without a restart. A user setting is read inside UserPreference with `UserSettingsReader`, and from another context through `UserSettingsContractInterface`.
4. If the definition lands before the code that acts on it, declare `enforced: false`, and remove that argument once the setting is honored, so the admin page and the CLI tell the truth.
5. If another context must name the key constant, the provider has to be reachable through a contract Deptrac layer. `TranscodeSettingDefinitions` is in the `Transcode Audio Rendition Contract` layer so that Media can read `transcode.enabled` and `transcode.max_bitrate`.

A generic setting then appears on the admin settings page and in `/api/admin/settings` and `app:settings:*` (system scope), or in `/api/user/settings`, the admin user settings endpoints and `app:user:setting` (user scope). The web **Settings** page does not render user settings from definitions; a new user-editable setting needs its own control there, as the email language has.

### Adding an email language

1. Translate every key of the `auth` and `notification` domains: `translations/auth+intl-icu.<code>.yaml` and `translations/notification+intl-icu.<code>.yaml`. `tests/Unit/Shared/Translation/EmailTranslationParityTest.php` fails while any supported language misses a key that English has, or has a key that English lacks.
2. Add the code and its native name to `SupportedLanguages::NATIVE_NAMES`. That extends the allowed values of `language` and `i18n.default_language`, and the languages registration matches against `Accept-Language`.
3. Add the code to `enabled_locales` in `config/packages/translation.yaml`.

Removing a language reverses the steps. A stored choice of the removed language is then no longer allowed: users read it as no choice, emails fall back to the server default and then English, and the admin API and CLI show the stored value as invalid.

## Controllers

| Controller | Path | Purpose |
|-----------|------|---------|
| `SystemSettingsController` | `/api/admin/settings` | Server settings and every setting definition (see [Settings](#settings)) |
| `HealthCheckController` | `/health`, `/ready`, `/live` | Health and readiness probes; each check shows only its component and status |
| `HealthReportController` | `/api/debug/health` | Full health report with each check's latency and details (CLI: `app:health:check`) |
| `ServerStatsControllerWithCoroutines` | `/api/debug/stats` | Server diagnostics and statistics |
| `WorkerStatsController` | `/api/debug/workers` | Server HTTP and user worker statistics (CLI: `app:server:workers`) |
| `CoroutineStatsController` | `/api/debug/coroutines` | Swoole coroutine and channel statistics per HTTP worker (CLI: `app:server:coroutines`) |
| `SpanDebugController` | `/api/debug/spans` | Recent server HTTP request spans and buffer clearing (CLI: `app:server:spans`) |
| `JobMonitorController` | `/api/monitor` | Job status, listing, detail, pruning, retry, and cancellation (`/status`, `/jobs`, `/prune`) |
| `JobAnalyticsController` | `/api/monitor/analytics/*` | Job analytics and metrics |
| `PrometheusMetricsController` | `/metrics` | Prometheus metrics endpoint; the production nginx and the preset gateway answer `404` for it |
| `TransportController` | `/api/monitor/transport/*` | Messenger transport status |
| `ConfigCheckController` | `/api/debug/config-check` | Configuration validation |
| `RateLimiterMonitorController` | `/api/monitor/rate-limiters` | Rate limiter status and statistics |
| `SpaController` | `/` | Single-page application entry point (catch-all) |
| `WebSocketController` | `/api/ws` | WebSocket connection endpoint |

The health probes and `/metrics` sit outside the `/api` routes covered by the default OpenAPI export. `/metrics` serves Prometheus text rather than an API resource envelope. Swoole handles the `/api/ws` upgrade directly; the Auth API exposes ticket issuance at `/api/ws/tickets`.

## DTOs

Shared response types used across contexts:

| DTO | Purpose |
|-----|---------|
| `ApiError` | Standard error response format |
| `OAuthError` | OAuth-specific error response |
| `ValidationError` | Validation failure details |
| `PaginatedResponse` | Offset-based pagination wrapper |
| `CursorPaginatedResponse` | Cursor-based pagination wrapper |

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Auth application contract | The raw WebSocket adapter redeems tickets through a narrow port |
| Depends on | Auth | `DoctrineLiveSnapshotReader` reads `CurrentUserAuthorityReader`; `AdminAlertService` finds administrators through `UserRepositoryInterface` |
| Depends on | Library, Playlist | `DoctrineLiveSnapshotReader` reads live-update audiences through `LibraryAudienceReader` and `PlaylistAudienceReader` |
| Depends on | Party, Transcode | `WebSocketController` dispatches Party's playback commands and Transcode's `UpdateTranscodePositionCommand` |
| Depends on | Notification | `AdminAlertService` stores administrator alerts as `Notification` rows |
| Depended on by | All 21 bounded contexts | Types, infrastructure, and shared controllers |

## See Also

- [Shared Kernel (detailed)](../architecture/shared-kernel.md) — UUID v7 usage, cursor pagination, and Redis configuration
- [Real-Time Patterns](../architecture/real-time-patterns.md) — WebSocket architecture
- [CQRS and Messaging](../development/cqrs-and-messaging.md) — Job monitoring and task dispatching
