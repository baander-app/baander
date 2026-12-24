# Radio

The Radio context implements internet radio: country station subscription, station syncing from external directories, station starring, and radio playback sessions. Stations are synced through a pluggable adapter contract so external directories (IPRD, TuneIn, etc.) can be integrated behind an anti-corruption layer.

## Domain Models

### Aggregate Roots

| Model | Purpose |
|-------|---------|
| `CountrySubscription` | A user's subscription to a country's station catalog |
| `RadioStation` | A radio station with its streams |
| `RadioSource` | A configured radio source (provider feed) |
| `RadioSession` | An active radio playback session for a user |
| `StarredStation` | A user's star on a station |

All aggregates follow the state-object pattern: each keeps its fields in a `*State` class (`CountrySubscriptionState`, `RadioStationState`, `RadioSourceState`, `RadioSessionState`, `StarredStationState`) that its constructor, `create()` and `reconstitute()` share, as the project's aggregate root convention requires.

### Value Objects

| Model | Purpose |
|-------|---------|
| `Stream` | A single stream URL/codec within a station |
| `SyncConfig` | A source's sync URL, cron schedule and provider configuration; `isDue()` tells whether the schedule has passed since a given sync |

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `SubscribeCountryCommand` | `SubscribeCountryHandler` | Subscribe a user to a country's stations |
| `UnsubscribeCountryCommand` | `UnsubscribeCountryHandler` | Remove a country subscription |
| `SyncCountryStationsCommand` | `SyncCountryStationsHandler` | Sync stations for a country and record the time on its subscriptions |
| `SyncDueRadioCountriesCommand` | `SyncDueRadioCountriesHandler` | Queue `SyncCountryStationsCommand` for each subscribed country whose source is due |
| `StartRadioCommand` | `StartRadioHandler` | Start a radio playback session |
| `StopRadioCommand` | `StopRadioHandler` | Stop the active radio session |
| `StarStationCommand` | `StarStationHandler` | Star a station |
| `UnstarStationCommand` | `UnstarStationHandler` | Remove a star from a station |

## Ports

| Port | Purpose | Implemented By |
|------|---------|----------------|
| `CountrySubscriptionRepositoryInterface` | Domain repository contract for `CountrySubscription` persistence and queries | `CountrySubscriptionDoctrineRepository` |
| `RadioStationRepositoryInterface` | Domain repository contract for `RadioStation` persistence and queries | `RadioStationDoctrineRepository` |
| `RadioSourceRepositoryInterface` | Domain repository contract for `RadioSource` persistence and queries | `RadioSourceDoctrineRepository` |
| `RadioSessionRepositoryInterface` | Domain repository contract for `RadioSession` persistence and queries | `RadioSessionDoctrineRepository` |
| `StarredStationRepositoryInterface` | Domain repository contract for `StarredStation` persistence and queries | `StarredStationDoctrineRepository` |
| `CountrySubscriptionPortInterface` | Country subscription lifecycle (subscribe, unsubscribe, query) and the queueing of due syncs | `CountrySubscriptionService` |
| `RadioStationPortInterface` | Station lookup and listing | `RadioStationService` |
| `RadioSourcePortInterface` | Radio source CRUD | `RadioSourceService` |
| `RadioSessionPortInterface` | Playback session lifecycle (start, stop, query) | `RadioSessionService` |
| `StarredStationPortInterface` | Starred-station operations | `StarredStationService` |
| `RadioPublicIdentityInterface` | Resolves a user's `PublicId` from their internal `Uuid` | `RadioPublicIdentity` |
| `StationSyncPortInterface` | Contract for station sync adapters (IPRD, TuneIn, etc.) | `IprdStationSyncAdapter` |

## Domain Events

| Event | Trigger |
|-------|---------|
| `CountrySubscribed` | User subscribed to a country |
| `CountryUnsubscribed` | User unsubscribed from a country |
| `RadioSessionStarted` | Radio playback session started |
| `RadioSessionStopped` | Radio playback session stopped |
| `StationStarred` | User starred a station |
| `StationUnstarred` | User removed a star |

`RadioSession::start()` and `stop()` record `RadioSessionStarted` and `RadioSessionStopped`, but `RadioSessionService` drains them without dispatching. No code creates the other four events.

## API Endpoints

All endpoints are prefixed with `/api`.

### Country Subscriptions

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/radio/subscriptions` | List the user's country subscriptions |
| POST | `/api/radio/subscriptions` | Subscribe to a country |
| DELETE | `/api/radio/subscriptions/{countryCode}` | Unsubscribe from a country |
| POST | `/api/radio/subscriptions/{countryCode}/refresh` | Refresh stations for a subscription |

`POST /api/radio/subscriptions` without `sourceId` uses the first active source; when no source is active, `CountrySubscriptionService` creates the default IPRD source. It answers `201` with the subscription under `data`, in the shape the list returns, and `409` when the user already subscribes to that country from that source.

### Station syncs

A country's stations are fetched by `SyncCountryStationsCommand`, which three things queue:

- The first subscription to a country from a source. A later subscriber takes over the time of the country's last sync, and nothing is queued.
- `POST /api/radio/subscriptions/{countryCode}/refresh`.
- The scheduled job **Sync radio stations**, which runs `SyncDueRadioCountriesCommand` every 15 minutes. It queues each subscribed country of an active source once, when the source's `syncSchedule` has come due since the country's last sync. A source without a schedule is left out.

A successful sync sets `lastSyncedAt` on every subscription to the country from that source. A failed one leaves it unchanged, so the next run of the job queues the country again.

### Radio Session

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/radio/session` | Get the current radio session |
| POST | `/api/radio/session/start` | Start a radio session |
| POST | `/api/radio/session/stop` | Stop the radio session |

### Radio Sources

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/radio/sources` | List radio sources |
| POST | `/api/radio/sources` | Create a radio source (administrators only) |

A source's `syncUrl` and `syncConfig` can name an operator's endpoint or credentials, so only administrators receive them. A member's source list leaves both fields out. The create answer and `app:radio:source:create --json` carry them.

### Stations

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/radio/countries` | List available countries |
| GET | `/api/radio/stations` | List stations |

`IprdStationSyncAdapter` keeps the country list in `cache.app` for six hours, so one listing per six hours reaches IPRD. A sync process reuses the station catalog it downloaded, up to 64 MiB, for the same six hours and then downloads it again.

The station list pages by `limit` and `offset`, with a `limit` of at most 500 (`RadioStationPortInterface::MAX_LIMIT`), and orders stations by name and then by id. Its `meta` object holds the number of matching stations as `total`. The filters combine: `country`, `q`, which matches part of the name case-insensitively with `%` and `_` taken literally, and `publicIds`, at most 100 comma-separated station public IDs. The web client reads a country's stations page by page to the end, and it reads starred stations by public ID.

### Starred Stations

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/radio/starred` | List starred stations |
| POST | `/api/radio/starred` | Star a station |
| DELETE | `/api/radio/starred/{stationId}` | Unstar a station |

`POST /api/radio/starred` answers `201` with the starred station under `data`, in the shape the list returns, and `409` when the user has already starred the station.

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Shared | `Uuid`, `PublicId`, `AbstractDomainEvent`, `ApiResponsesTrait` |
| Depends on | Auth | `AuthenticatedUserIdentityInterface` for authenticated user resolution |
| Depends on | Scheduler | `SyncDueRadioCountriesCommand` implements `SchedulableCommandInterface` |
| Depended on by | None | No context imports Radio. Activity's `ActivityIdentityProjection` and Shared's `WebSocketIdentityLookup` read user public IDs with their own SQL, not through `RadioPublicIdentityInterface` |

## Infrastructure

| Component | Type | Purpose |
|-----------|------|---------|
| `IprdStationSyncAdapter` | Sync adapter | `StationSyncPortInterface` implementation backed by the IPRD directory |
| `RadioPublicIdentity` | Port implementation | `RadioPublicIdentityInterface` implementation resolving user `PublicId` values |
| Doctrine entities | ORM | Persistence for all five aggregates (`CountrySubscriptionEntity`, `RadioStationEntity`, `RadioSourceEntity`, `RadioSessionEntity`, `StarredStationEntity`) |
| Doctrine repositories | ORM | Repository implementations for all five aggregates (`CountrySubscriptionDoctrineRepository`, `RadioStationDoctrineRepository`, `RadioSourceDoctrineRepository`, `RadioSessionDoctrineRepository`, `StarredStationDoctrineRepository`) |
| Per-aggregate infrastructure services | Application service | `CountrySubscriptionService`, `RadioStationService`, `RadioSourceService`, `RadioSessionService`, `StarredStationService` |

### Console Commands

| Command | Purpose |
|---------|---------|
| `app:radio:country:list` (`RadioCountryListCommand`) | List the countries the radio station directory offers, with their station counts |
| `app:radio:source:create` (`RadioSourceCreateCommand`) | Create a radio source that station data is synced from |
| `app:radio:station:list` (`RadioStationListCommand`) | List one page of the synced radio stations, or all of them with `--all`, optionally filtered by country or search text |
| `app:radio:sync` (`SyncSubscribedCountriesCommand`) | Sync stations for all subscribed countries |

See the [Architecture](../architecture/overview.md#anti-corruption-layer) page for details on the station sync anti-corruption layer.
