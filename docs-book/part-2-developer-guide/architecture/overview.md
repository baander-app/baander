# Architecture Overview

Baander follows Domain-Driven Design (DDD). The codebase is divided into bounded contexts, each a distinct business capability with its own domain model, rules and language.

## Why DDD

Bounded contexts isolate business logic. The Playlist context knows nothing about Transcoding, and Auth does not depend on Catalog. A change inside one context therefore rarely reaches another, so each context can be read, tested and changed on its own.

## Technology Stack

| Concern | Technology |
|---------|-----------|
| Runtime | PHP 8.5 with the Swoole extension; `app:serve` runs the HTTP and WebSocket server |
| Framework | Symfony 8.1, with Symfony Messenger for commands and asynchronous work |
| Database | PostgreSQL 18 with PGroonga full-text search, reached through a connection pooler |
| Cache and queues | Redis: tag-aware cache pools and the Messenger `async` and `scheduler` transports |
| Persistence | Doctrine ORM 3, with entities kept separate from domain models and custom types for `Uuid` and `PublicId` |
| API description | OpenAPI attributes read by `zircote/swagger-php`; `app:export-openapi-spec` exports the specification |
| Authentication | Baander's own OAuth 2.0 authorization server with DPoP-bound tokens, League OAuth2 Server's repository interfaces, WebAuthn passkeys (`web-auth/webauthn-lib`) and TOTP (`spomky-labs/otphp`) |
| Gateway | nginx in front of the Swoole server |
| Media processing | FFmpeg, run by the execution unit of the worker deployment pair |
| Web client | React 19, TypeScript, Vite, styled-components, TanStack Query and Zustand, with an Orval-generated API client |
| Desktop client | Electron, in `ui/electron` |
| Native client | Qt 6.12 and C++26, in `ui/qt`, with a desktop and a TV mode; the rules it shares with later native apps are in the C++23 library `packages/baander-client-core` |

## Bounded Context Map

Baander has 21 bounded contexts plus a Shared kernel. Most contexts use the full four-layer structure; a few utility contexts omit the layers they do not need.

| Context | Responsibility | Layers |
|---------|---------------|--------|
| Activity | Play history, love/skip tracking, recently played items, and play analytics | Full |
| Auth | Login, OAuth 2.0 authorization server, DPoP-bound tokens, passkeys, TOTP | Full |
| Catalog | Artists, albums, songs, movies, videos, genres | Full |
| Command | CLI utilities (OpenAPI export, documentation generation, dev setup, OAuth key generation) | Interface only — no domain logic, just thin wrappers around other contexts |
| Discovery | LAN server discovery and device pairing | Full |
| Download | Offline downloads: who may download, what a download offers, its queue and storage, and the transfer to the device | Full |
| Filesystem | Local and read-only filesystem abstractions, MIME detection, inotify watching | Application + Infrastructure + Console command — no Domain layer |
| Library | Media library management and file scanning | Full |
| Lyrics | Lyrics fetching, LRC parsing, and bulk coverage management | Full |
| Media | Image storage, media streaming, playback delivery negotiation, and BlurHash | Full |
| Metadata | Tag parsing and external API enrichment (Discogs, Last.fm, Spotify, MusicBrainz, TasteDive, CoverArtArchive, TMDB) | Full |
| Notification | Notifications, webhooks, preferences | Full |
| Party | Synchronized watch-party playback | Full |
| Playlist | Playlist CRUD and collaboration | Full |
| QoL | Stream governance and quality-of-life allocation | Service-based (no aggregate roots) |
| Radio | Internet radio, country subscriptions, station starring | Full |
| Recommendation | Music recommendations and background generation jobs | Full |
| Scheduler | Cron-like scheduled job and occurrence execution | Full |
| Session | Playback coordination, listening sessions, and registered devices | Full |
| Transcode | CMAF video transcoding, audio renditions, and stream-copy presentations via FFmpeg | Full |
| UserPreference | User preferences (accent color, sidebar, theme, layout, audio, player, EQ) and user settings | Full |

The **Shared kernel** (`src/Shared/`) is not a bounded context. It provides cross-cutting infrastructure to all contexts and uses the full four-layer structure.

## Project Layout

```
src/
├── Activity/            # Bounded context
├── Auth/                # Bounded context
├── Catalog/             # Bounded context
├── Command/             # Utility context (CLI wrappers)
├── Discovery/           # Bounded context (server registration + device pairing)
├── Download/            # Bounded context (offline downloads)
├── Filesystem/          # Utility context (filesystem ports, MIME detection, inotify)
├── Kernel.php           # HTTP kernel
├── Library/             # Bounded context
├── Lyrics/              # Bounded context (lyrics fetching + LRC parsing)
├── Media/               # Bounded context
├── Metadata/            # Bounded context
├── Notification/        # Bounded context
├── Party/               # Bounded context
├── Playlist/            # Bounded context
├── QoL/                 # Bounded context (service-based, stream governance)
├── Radio/               # Bounded context (internet radio)
├── Recommendation/      # Bounded context
├── Scheduler/           # Bounded context (scheduled jobs)
├── Session/             # Bounded context (playback coordination + devices)
├── Shared/              # Cross-cutting kernel (not a bounded context)
├── Transcode/           # Bounded context
└── UserPreference/      # Bounded context
```

A context with the full structure typically has this layout:

```
src/<Context>/
├── Domain/              # Business rules — entities, value objects, repository interfaces
│   ├── Event/           # Domain events (if any)
│   ├── Model/           # Entities (aggregate roots), state objects, and value objects
│   ├── Repository/      # Repository interfaces
│   └── Service/         # Domain services (if any)
├── Application/         # Use cases — command/query handlers, DTOs, ports
│   ├── Command/         # Command DTOs (CQRS)
│   ├── CommandHandler/  # Command handlers (CQRS)
│   ├── Port/            # Inbound and outbound interfaces
│   └── DTO/             # Application-level DTOs
├── Infrastructure/      # Technical details — Doctrine repositories, external adapters
│   ├── Doctrine/
│   │   ├── Entity/      # ORM entities (separate from domain models)
│   │   └── Repository/  # Repository implementations
│   └── Adapter/         # External service adapters
└── Interface/           # API and CLI layer — controllers, console commands, requests, resources
    ├── Console/         # CLI commands (if any)
    ├── Controller/      # HTTP controllers
    ├── Request/         # Validated HTTP request DTOs
    └── Resource/        # API response transformers
```

**Dependency flow:** Interface → Application → Domain. Infrastructure implements Domain repository interfaces and Application ports, but Domain never depends on Infrastructure. This inversion keeps business logic framework-free and testable.

The diagram draws this flow for a context with the full structure. A solid arrow is a dependency, a dotted arrow marks the interfaces that Infrastructure implements, and the arrow that leaves the context points to the Shared kernel that all contexts use.

```mermaid
flowchart TB
    accTitle: The four layers of a bounded context and the Shared kernel
    accDescr: A bounded context with the full structure has four layers. Dependencies run from Interface to Application to Domain. Infrastructure implements the Domain repository interfaces and the Application ports, and Domain never depends on Infrastructure. Every context uses the Shared kernel in src/Shared, which is not a bounded context.
    subgraph context[Bounded context]
        interface[Interface] --> application[Application]
        application --> domain[Domain]
        infrastructure[Infrastructure] -.->|implements| application
        infrastructure -.->|implements| domain
    end
    context --> shared[Shared kernel]
```

### Domain

Entities, value objects, repository interfaces and domain services: this is where business rules live. In the bounded contexts it is pure PHP with no framework dependencies. The [architecture rules](../../../.agents/rules/architecture-rules.md) record two exceptions in the Shared kernel: the `Uuid` value type wraps Symfony UID, and the outbox repository and compiler pass under `Domain/Event/Outbox/` use DBAL and the service container.

### Application

Use-case orchestration: command and query handlers (registered with Symfony Messenger), DTOs and port interfaces. It depends on its own Domain, on the Shared kernel's Domain and Application layers, and on the application contracts that other contexts expose.

### Infrastructure

Technical implementations: Doctrine repositories, external API adapters and storage drivers. It implements Domain repository interfaces and Application ports.

### Interface

Entry points: controllers, console commands, request DTOs and response resources. It turns HTTP and console input into calls on Application ports and dispatched commands.

## Shared Kernel

`src/Shared/` holds the cross-cutting infrastructure that all contexts use:

- **Domain models** — `Uuid` (v7), `PublicId`, `Email`, cursor pagination types
- **Swoole runtime** — async primitives, server control operations, WebSocket support
- **Messenger** — job monitoring and cancellation middleware, workload catalog, JSON message codec
- **Caching** — Redis tag-aware cache pools
- **Search** — PGroonga full-text search trait
- **Security** — the WebSocket handshake authenticator

The [Shared Kernel](shared-kernel.md) page describes each part.

## Anti-Corruption Layer

Baander issues and validates its tokens itself and keeps League OAuth2 Server's entity and repository interfaces. Auth issues tokens through the login and refresh endpoints and through its own authorization server at `/api/oauth/par`, `/api/oauth/authorize`, `/api/oauth/token`, and `/api/oauth/device/authorize`; it runs no League authorization server. The access token validator asks one of League's repository interfaces, `League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface`, for a token's stored row. Without an anti-corruption layer, the Auth domain would depend on those interfaces directly and tie its business logic to a third-party library.

Instead, `config/services.yaml` aliases League's interfaces to internal adapter implementations:

```yaml
# OAuth League Interface Aliases (Anti-Corruption Layer)
League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface:
    alias: App\Auth\Infrastructure\Adapter\OAuth\AccessTokenRepository
League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface:
    alias: App\Auth\Infrastructure\Adapter\OAuth\RefreshTokenRepository
```

`DpopAwareBearerTokenValidator` verifies the token with the configured signing key and checks its validity, issuer, audience and stored row ([Access token validation](../contexts/auth-tokens.md#access-token-validation)). `OAuth2Authenticator` calls it for API requests, including WebSocket ticket issuance. The raw upgrade uses `WsTicketAuthenticator` and the Auth ticket-redemption port; it never accepts an OAuth query token. The revocation endpoint dispatches `RevokeTokenCommand`, whose handler works through Auth's own domain repository interfaces rather than the League aliases. The domain layer only knows about `App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface` — never the League class.

The same boundary pattern applies to cross-context decorators and external provider clients. `QualityFilteringStreamingDecorator` wraps `TranscodeStreamingService` behind `TranscodeStreamingPortInterface`. It intersects the video's available quality ladder with the tiers that `StreamAdmissionPortInterface` from `QoL` permits, so neither `Transcode`'s domain nor its core streaming service depends on stream-governance rules. Outbound adapters such as `IprdStationSyncAdapter` (`StationSyncPortInterface` in `Radio`), `LrclibClient` (`LrclibClientInterface` in `Lyrics`), and the `Metadata` provider adapters translate external HTTP payloads into internal DTOs and domain models before any state reaches the application layer.

## Communication Between Contexts

Contexts communicate through:
- **Symfony Messenger** — asynchronous commands between contexts (e.g., Library's outbox relay dispatches `FilesDiscovered` to Catalog, and Catalog requests Metadata enrichment and Lyrics fetches)
- **Application ports** — synchronous cross-context contracts wired in `config/services.yaml`
- **Domain events** — captured in the PostgreSQL outbox for durable replay, or dispatched live inside the producing process for real-time room and transcode subscribers
- **Shared kernel** — common types like `Uuid` and `PublicId` provide a shared vocabulary without coupling

The [Communication Map](communication-map.md) draws these paths together with the clients, stores, worker pair and external services. It also gives the rule for choosing between an inline command, an outbox event, a scheduled occurrence and a routed async message. The [Context Map](context-map.md) lists which context depends on which, through which layer, and which events each context publishes.
