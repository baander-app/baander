# Session

The Session context coordinates an account's playback destination, media selection, music queue, and playback position, alongside registered user devices. Each browser tab registers its own playback endpoint incarnation. Browser adapters execute media commands; Session records command intent in PostgreSQL and accepts acknowledgements from the endpoint that owns each command.

## Domain Models

### Aggregate Roots

| Model | Purpose |
|-------|---------|
| `ListeningSession` | One aggregate per user (`user_id` unique): holds the selection (a song, a video, or a book or episode), music queue, track index, source-time position, rate, desired and observed playback states, selected destination, active endpoint incarnation, and revision |
| `Device` | A registered browser device identified by its client-generated `device_id` and owner |

`ListeningSession` and `Device` keep their fields in `ListeningSessionState` and `DeviceState`, which each model's private constructor, `create()` and `reconstitute()` share, as the project's aggregate root convention requires.

### Playback Models & Operations

| Model | Kind | Purpose |
|-------|------|---------|
| `PlaybackTransfer` | Domain model | Tracks a handoff attempt between source and target incarnations through `preparing`, `quiescing`, and `starting` until it commits, fails, or becomes `uncertain` |
| `PlaybackMedia` | Value object | Selected media item (`song`, `video` or `spoken` kind and `PublicId`); a spoken item is a book or a podcast episode |
| `PlaybackRate` | Rule | How fast a book or an episode plays: 0.5 to 3 in steps of 0.05 |
| `PlaybackCommandType` | Constants | The commands of the protocol, and which of them a member can ask for. `PlaybackProtocolVocabularyTest` compares them, the kinds, the capabilities and the rejection reasons with the database checks, the web parser and the client core |
| `PlaybackState` | Enum | Desired playback state: `Playing`, `Paused`, `Stopped` |
| `ObservedPlaybackState` | Enum | Endpoint-reported playback state: `Playing`, `Paused`, `Stopped`, `Unknown` |
| `PlaybackOperation` | Enum | Coordination operation dispatched to `PlaybackCoordinationInterface`: `Endpoint`, `Transfer`, `Acknowledge`, `Observe`, `Control`, `Reconcile`, `Snapshot`, `RecoverLocal`, `Close`, `Override` |

## Application Services & Ports

Session uses `PlaybackCoordinator` instead of Messenger command handlers for session coordination. `PlaybackCoordinator` validates media access through Media's `PlaybackMediaAccessInterface` and commits session state together with durable command intent through Shared's `TransactionPortInterface`.

| Interface | Implementation | Purpose |
|-----------|---------------|---------|
| `PlaybackCoordinationInterface` | `PlaybackCoordinator` | Apply controls (`load`, `play`, `pause`, `seek`, `stop`, `volume`, `queue`, `subtitle`, `rate`), endpoint registration, transfers, acknowledgements, observations, local recovery, close reports, overrides, snapshots, and reconciliation |
| `DevicePortInterface` | `DeviceAdapter` | Register, list, rename, and forget devices; forgetting the device a companion runs on revokes that companion |
| `PlaybackStoreInterface` | `PlaybackStore` | Lock session state and persist destinations, incarnations, transfers, command intent, and request identity |
| `PlaybackConnectionsInterface` | `PlaybackCommandRelay` | Bind authenticated WebSocket connections and replay changed complete snapshots and pending commands |
| `ListeningSessionRepositoryInterface` | `ListeningSessionDoctrineRepository` | Persist `ListeningSession` aggregates |
| `DeviceRepositoryInterface` | `DeviceDoctrineRepository` | Persist `Device` registrations |

## Domain Events

| Event | Trigger |
|-------|---------|
| `DeviceRegistered` | Recorded by `Device::create()` when a device is first registered; no code drains and dispatches it |

Playback commands and complete snapshots use the coordination ports and durable command ledger rather than domain events.

## API Endpoints

All endpoints are prefixed with `/api`.

### Sessions (`PlaybackController`)

Endpoint-authenticated operations take the endpoint capability token in the `X-Baander-Playback-Endpoint` header (required on `/api/session/ack`, `/api/session/observe`, `/api/session/close` and `/api/session/override`, and accepted on `/api/session/control` and `/api/session/snapshot` when `incarnationId` is supplied so the response includes that endpoint's pending commands).

| Method | Path | Purpose |
|--------|------|---------|
| POST | `/api/session/endpoints` | Register a fresh playback endpoint incarnation for a tab and connection, optionally naming the registering page (`pageId`) |
| POST | `/api/session/transfer` | Begin an acknowledged playback transfer between incarnations, of what the session holds or of a title that the request brings |
| POST | `/api/session/ack` | Acknowledge an owned endpoint command (`X-Baander-Playback-Endpoint` required) |
| POST | `/api/session/observe` | Renew endpoint presence and report observed playback state (`X-Baander-Playback-Endpoint` required) |
| POST | `/api/session/control` | Control the committed playback runner (`load`, `play`, `pause`, `seek`, `stop`, `volume`, `queue`, `subtitle`, `rate`) |
| POST | `/api/session/reconcile` | Stop an uncertain transfer target |
| POST | `/api/session/recover-local` | Recover a proven stopped local browser incarnation using its recovery credential |
| POST | `/api/session/close` | Report that an endpoint is going away and its players have stopped; the session is released from it in the same request (`X-Baander-Playback-Endpoint` required) |
| POST | `/api/session/override` | End the hold of a browser destination that is no longer registered, as "Play here anyway" in the web client (`X-Baander-Playback-Endpoint` required) |
| GET | `/api/session/snapshot` | Recover the complete playback snapshot |

A registration from another page of the same tab, a close report, a local recovery and an override each release the session from an incarnation that has gone. `src/Session/README.md` states when each applies and what each records.

### Devices (`DeviceController`)

Device mutation routes address a device by its 21-character `PublicId` (`{publicId}`, named `{deviceId}` in the route template).

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/devices` | List all devices registered for the current user |
| POST | `/api/devices` | Register or touch a device (upsert); the name counts for a new device only |
| PUT | `/api/devices/{publicId}` | Rename a device and the playback destinations that carry its name (`#[Route('/{deviceId}', methods: ['PUT'])]`) |
| DELETE | `/api/devices/{publicId}` | Forget a device (`#[Route('/{deviceId}', methods: ['DELETE'])]`) |

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Auth | `AuthenticatedUserIdentityInterface` for authenticated user resolution |
| Depends on | Media | `PlaybackMediaAccessInterface` to authorize selected songs, videos, books, episodes, and queue entries |
| Depends on | Shared | `Uuid`, `PublicId`, `AbstractDomainEvent`, `ApiResponsesTrait`, `TransactionPortInterface`, and `ListeningSessionInteractionInterface` |
| Depended on by | Shared | `WebSocketController` delegates playback messages and connection lifecycle through `ListeningSessionInteractionInterface` (implemented by `ListeningSessionInteractionAdapter`) |

## Infrastructure

| Component | Type | Purpose |
|-----------|------|---------|
| `ListeningSessionEntity` | Doctrine entity | Persistence mapping for `ListeningSession` |
| `DeviceEntity` | Doctrine entity | Persistence mapping for `Device` |
| `ListeningSessionDoctrineRepository` | Doctrine repository | Implements `ListeningSessionRepositoryInterface` |
| `DeviceDoctrineRepository` | Doctrine repository | Implements `DeviceRepositoryInterface` |
| `DeviceAdapter` | Adapter | Implements `DevicePortInterface` |
| `PlaybackDestinationEntity`, `PlaybackDestinationIncarnationEntity`, `PlaybackTransferEntity`, `PlaybackCommandEntity` | Doctrine entities | Read-only mappings of the four playback coordination tables (`playback_destinations`, `playback_destination_incarnations`, `playback_transfers`, `playback_commands`). Each holds every reference to another table as a scalar `Uuid`. Migrations create the tables, and schema comparison checks them against these mappings |
| `PlaybackStore` | Doctrine store | Implements `PlaybackStoreInterface` under the account lock and the session row lock. Its statements take three forms: a new row goes through the unit of work and is flushed and detached at once; a change is one DQL update whose predicate is the guard; a read is DQL that returns plain rows. Five statements stay SQL, and `src/Session/README.md` names each with its reason |
| `PlaybackSessionSchemaListener` | Doctrine schema listener | Declares the eight composite foreign keys between `listening_sessions` and the four playback coordination tables. Each key references `(id, user_id)`, which an ORM association cannot target, so the entities hold the referencing columns as scalars. `SessionForeignKeys` declares the owner keys to `users` |
| `PlaybackCommandRelay` | Swoole relay | Implements `PlaybackConnectionsInterface`; polls bound WebSocket connections and delivers changed snapshots and pending commands |
| `ListeningSessionInteractionAdapter` | Messaging adapter | Implements Shared's `ListeningSessionInteractionInterface` to bridge WebSocket frames and connection binding to `PlaybackCoordinator` and `PlaybackCommandRelay` |

See [Live updates](../architecture/live-updates.md) for the WebSocket delivery model and its runtime ownership.
