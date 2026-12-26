# Discovery

The Discovery context handles local-network server discovery and device pairing. A self-hosted server registers itself, a pairing session is created with a short-lived code, and a client completes the pairing to obtain the server URL. In `config/packages/security.yaml`, registration requires `ROLE_ADMIN` and the other `/api/discovery/` endpoints require a fully authenticated user; the controller repeats both checks with `#[IsGranted]`.

## Domain Models

### Aggregate Roots

| Model | Purpose |
|-------|---------|
| `ServerInstance` | A registered self-hosted server instance (`ServerInstanceState`: URL, name, version, API key, status) |
| `PairingSession` | A short-lived pairing session (`PairingSessionState`) linking a client to a server via a pairing code |

### Value Objects

| Model | Purpose |
|-------|---------|
| `AuthenticationMethod` | Pairing method enum (`qr_code`, `email_url`, `server_code`) |
| `PairingCode` | Human-transcribable pairing code (consonant segments separated by dashes) |
| `ServerStatus` | Server lifecycle status enum (`online`, `offline`, `maintenance`) |

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `RegisterServerCommand` | `RegisterServerHandler` | Register a self-hosted server and emit `ServerRegistered` (the register route and `app:discovery:register`) |
| `CreatePairingCodeCommand` | `CreatePairingCodeHandler` | Open a pairing session for a server |
| `CompletePairingCommand` | `CompletePairingHandler` | Complete and validate a pairing session, emitting `PairingCompleted` |

`RegisterServerCommand` carries the URL, name and version; `RegisterServerHandler` generates the API key (64 hex characters from `random_bytes(32)`). The handler rejects a URL that is not a valid `http` or `https` URL, and a blank name or version, with `InvalidInputException` (HTTP 422, console exit `INVALID`). `ServerInstanceResource` does not include the API key, so neither the route nor the command returns it.

`CompletePairingHandler` refuses a session past its expiry or one that belongs to another server, completed or not, because the response carries the server's URL. A completed session that passes both checks is returned again without a second `PairingCompleted`. An unknown code, a code outside the pairing code format, an expired code and another server's code all raise the same `NotFoundException`. The route answers each with the same 404 body, "Pairing code not found or expired.", and logs none of them as an error, so a caller cannot tell whether a code is live for another server.

## Ports

| Port | Purpose |
|------|---------|
| `ServerInstancePortInterface` | Server registration, lookup by public ID / URL, heartbeat, stale detection |
| `DiscoveryPortInterface` | Pairing session creation, completion, and lookup by pairing code |

## Domain Events

| Event | Trigger |
|-------|---------|
| `ServerRegistered` | A server completed self-registration |
| `PairingCompleted` | A pairing session was validated and completed |

## API Endpoints

All endpoints are prefixed with `/api`.

| Method | Path | Purpose |
|--------|------|---------|
| POST | `/api/discovery/register` | Register a self-hosted server (`ROLE_ADMIN`; console: `app:discovery:register`) |
| POST | `/api/discovery/pairing-code` | Create a pairing code for a server (authenticated) |
| POST | `/api/discovery/qr-payload/{serverPublicId}` | Create a QR code pairing session and return its payload (authenticated) |
| POST | `/api/discovery/complete-pairing` | Complete a pairing session (authenticated) |

## Local Network Search

`bin/lan-discovery.php <name> <origin>` answers clients that search the local network. It is a process of its own that loads neither Composer nor the kernel. The [deployment preset](../../../deploy/preset/README.md#local-network-search) runs it when `listen.announceAs` is set; development instances do not run it.

A client sends the ASCII text `BAANDER_DISCOVER`, without a line end, to UDP port 41234. The answer goes to the sender's address and port as one JSON object:

| Field | Content |
|-------|---------|
| `name` | The configured name |
| `url` | The server's origin |
| `version` | The server version that the Subsonic API also reports |
| `api_version` | `info.version` of `openapi.json` |
| `timestamp` | Time of the answer, UTC |

`LanDiscoveryResponder` decides which datagrams get an answer. The `ServerAnnouncements` of the [client core](../development/client-core.md#signing-in), which the Qt client uses, accepts an answer whose five fields are strings of at most 256 characters and whose URL is HTTPS, or HTTP on a private or loopback address or a `.local` name. The preset refuses an origin that the client would drop.

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Shared | `Uuid`, `PublicId`, `AbstractDomainEvent` |

## Infrastructure

| Component | Type | Purpose |
|-----------|------|---------|
| `ServerInstanceEntity` / `PairingSessionEntity` | Doctrine entity | Persistence for both aggregates |
| `ServerInstanceRepository` / `PairingSessionRepository` | Doctrine repository | Repository implementations for both aggregates |
| `DiscoveryForeignKeys` | Doctrine foreign key provider | Declares `fk_pairing_sessions_server_id` (`pairing_sessions.server_id` → `server_instances.id`, `ON DELETE CASCADE`) |
| `DiscoveryRateLimitListener` | Event listener | Per-IP rate limiting on `POST /api/discovery/register`, `POST /api/discovery/pairing-code`, `POST /api/discovery/qr-payload/{serverPublicId}`, and `POST /api/discovery/complete-pairing` |
| `ServerInstanceService` | Port implementation | Backs `ServerInstancePortInterface` |
| `LanDiscoveryResponder` | Plain class | Answers a search on the local network, within its sender and rate limits |
| `DiscoveryService` | Port implementation | Backs `DiscoveryPortInterface`; creating a pairing session also deletes, in the same transaction, every session whose expiry has passed |

### Console Commands

| Command | Purpose |
|---------|---------|
| `app:discovery:register` (`DiscoveryRegisterCommand`) | Register a server from its URL, name and version; dispatches `RegisterServerCommand` |

See the [Architecture](../architecture/overview.md#communication-between-contexts) page for details on inter-context event flow.
