# Shared Kernel

`src/Shared/` holds the cross-cutting infrastructure that all bounded contexts use. It has the same four layers as a full context, but it provides shared primitives instead of modelling a business domain.

## Domain Models

| Model | Purpose | Location |
|-------|---------|----------|
| `Uuid` | UUID value object; generates v7 by default | `Domain/Model/Uuid.php` |
| `PublicId` | 21-character NanoID, distinct from UUID identity | `Domain/Model/PublicId.php` |
| `Email` | Typed email value object with validation | `Domain/Model/Email.php` |
| `Cursor` | Cursor-based pagination token | `Domain/Model/Cursor.php` |
| `CursorDirection` | Pagination direction (`next` / `prev`) | `Domain/Model/CursorDirection.php` |
| `CursorPage` | A page of results with cursor metadata | `Domain/Model/CursorPage.php` |
| `SearchOptions` | Search query parameters | `Domain/Model/SearchOptions.php` |
| `SearchResult` | Search result with relevance data | `Domain/Model/SearchResult.php` |
| `JobStatus` | Async job status enum | `Domain/Model/JobStatus.php` |
| `SystemSetting` | Persisted server setting aggregate | `Domain/Model/SystemSetting.php` |
| `LibraryReadScope` | Library visibility filter for catalog and media queries | `Domain/ValueObject/LibraryReadScope.php` |
| `MediaReadScope` | Media visibility scope across libraries and party sessions | `Domain/ValueObject/MediaReadScope.php` |
| `FilesystemType` | Storage filesystem classification (currently only `local`) | `Domain/ValueObject/FilesystemType.php` |

### UUID v7

The `Uuid` class generates time-ordered UUID v7 values by default for aggregate identity and also accepts existing UUIDs of other versions. Database keys are not uniformly UUIDs: internal integer keys, text settings keys and protocol identifiers have separate contracts. The default generation and parsing methods are:

```php
$id = new Uuid();           // generates v7
$id = new Uuid($existing);  // from existing string
$id = Uuid::fromString($existing);
```

### PublicId

`PublicId` generates and validates 21-character NanoIDs matching `^[0-9a-zA-Z_-]{21}$`, for example `V1StGXR8_Z5jdHi6B-myT`. Many aggregates expose one alongside their UUID identity. Resources and routes may instead expose UUIDs, integer identifiers or protocol-specific identifiers; consult the endpoint contract. A parameter named `publicId` is not enough to establish its type: passkey deletion uses a UUID.

### Cursor Pagination

Bånder supports cursor-based and offset-based pagination; the endpoint defines which it accepts. A cursor is an opaque token that encodes a position in the result set, so results stay consistent even when data changes between requests.

## Search

Full-text search runs on PGroonga. `PgroongaSearchTrait` gives Doctrine repositories a reusable implementation:

```php
final class AlbumRepository implements AlbumRepositoryInterface
{
    use PgroongaSearchTrait;
}
```

Repositories that support search implement the `Searchable` domain interface from `Domain/Repository/Searchable.php`.

A word can match every row of a table. The scored search therefore counts and ranks in one scan of the index, and reads whole rows only for the page.

## Swoole Async

### Async Sleep

`App\Shared\Infrastructure\Swoole\Async::sleep()` auto-detects coroutine context and routes to `Swoole\Coroutine::sleep()` or `usleep()` accordingly. Application and Interface code must not depend on Shared Infrastructure, so they inject `App\Shared\Application\Port\SleeperInterface`, which `AsyncSleeper` implements with `Async::sleep()`:

```php
use App\Shared\Application\Port\SleeperInterface;

public function __construct(private readonly SleeperInterface $sleeper) {}

$this->sleeper->sleep(1.0); // works in both coroutine and non-coroutine context
```

Infrastructure code may call `Async::sleep()` directly.

Outside a coroutine, a signal ends `Async::sleep()` early, and a Messenger consumer receives a keepalive alarm every 30 seconds. Infrastructure code whose wait has to last its full time, such as the wait for a turn under a rate limit, calls `Async::sleepThroughSignals()`: after each wake it reads a monotonic clock and sleeps again for the time that is left. `SleeperInterface` offers the plain sleep only.

Never call `sleep()`, `usleep()`, or `Swoole\Coroutine::sleep()` directly.

### Server Control and Native Execution

`ServerControlPortInterface` coordinates state across Swoole HTTP workers: HTTP requests go through an in-server coordinator, and CLI commands through a `0600` Unix socket. CPU-bound media probing and FFmpeg encoding run outside the web server, in the worker deployment pair, through `NativeExecutionClientInterface` (`bin/worker-native.php`).

### WebSocket

- `WebSocketConnectionRegistry` — tracks active WebSocket connections (`user_id`, `access_token_id`, `worker_id`, `connected_at`)
- `WebSocketPusher` — pushes messages to connected clients
- `ConnectionTurns` — runs the work of each connection in the order it arrived

## Job Monitoring

Async jobs dispatched through Symfony Messenger are tracked with these classes:

- `JobIdStamp` — attached to messages to assign a unique job ID
- `JobMonitoringMiddleware` — assigns each dispatched message its job ID (`JobIdStamp`)
- `JobCancellationMiddleware` — runs each received job as the current job of its coroutine and marks a job that stopped at a cancellation checkpoint `cancelled`, without a retry
- `JobCancellationCheckpointInterface` — Application port that handlers call between items; `check()` throws `JobCancelledException` once the job was cancelled
- `JobMonitorService` — queries job status and history

See the [Real-Time Patterns](real-time-patterns.md) page for WebSocket details.

## Redis

- **Caching** — tag-aware cache pools through `RedisTagAwareAdapter`. Tag invalidation requires a Redis `maxmemory-policy` of `noeviction` or `volatile-*`; the bundled Redis runs with `noeviction`.
- **Ephemeral coordination and streams** — Messenger `async` and `scheduler` streams, DPoP nonces and replay JTI markers, single-use WebSocket handshake tickets, rate-limiter state, and worker health heartbeats.

## Controllers

The Shared kernel provides several shared controllers:

| Controller | Path | Purpose |
|-----------|------|---------|
| `HealthCheckController` | `/health`, `/ready`, `/live` | Health and readiness probes; each check shows only its component and status |
| `HealthReportController` | `/api/debug/health` | Full health report with each check's latency and details |
| `ServerStatsControllerWithCoroutines` | `/api/debug/stats` | Server diagnostics |
| `WorkerStatsController` | `/api/debug/workers` | Swoole worker diagnostics |
| `CoroutineStatsController` | `/api/debug/coroutines` | Active coroutine diagnostics |
| `SpanDebugController` | `/api/debug/spans` | Request and operation span diagnostics |
| `JobMonitorController` | `/api/monitor/*` | Job status and management |
| `SystemSettingsController` | `/api/admin/settings` | System settings administration |
| `PrometheusMetricsController` | `/metrics` | Prometheus metrics endpoint; the production nginx and the preset gateway answer `404` for it |
| `WebSocketController` | `/api/ws` | WebSocket endpoint |

The health probes, `/metrics` and `/api/ws` are not among the HTTP REST routes that the default OpenAPI export covers. `/metrics` serves Prometheus text rather than an API resource envelope.

## DTOs

Shared response types:

- `ApiError` — standard error response
- `ValidationError` — validation failure details
- `PaginatedResponse` — offset-based pagination wrapper
- `CursorPaginatedResponse` — cursor-based pagination wrapper
