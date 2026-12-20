# Bånder Cast Companion

A Linux companion for Bånder's playback destinations feature. It pairs with a
Bånder server using a one-use code, discovers DLNA/UPnP MediaRenderers and owns
renderer calls directly. Renderers do not need any inbound listener on the
Internet: the companion keeps one outbound-authenticated WebSocket channel per
receiver and fetches media through a scoped LAN proxy.

## Install

The module requires Go 1.27 (see `go.mod`). Build the Linux binary from this
directory:

```sh
go build -o baander-cast-companion ./cmd/baander-cast-companion
```

The `Dockerfile` builds the same binary in a multi-stage image. The container
can be run with a mounted credential file:

```sh
docker run --rm --network host \
  -v /path/to/credential.json:/etc/baander/credential.json:ro \
  baander-cast-companion run --credential-file /etc/baander/credential.json
```

`--network host` is needed for SSDP multicast discovery and for renderers on the
LAN to reach the proxy port.

## Pairing

Create a one-use pairing code in Bånder, then run:

```sh
baander-cast-companion pair \
  --server https://baander.example/optional-prefix \
  --code XXXX-XXXX \
  --name "Living room companion" \
  --credential-file ~/.config/baander-cast-companion/credential.json
```

`--credential-file` is optional and defaults to
`~/.config/baander-cast-companion/credential.json` (or under
`$XDG_CONFIG_HOME/baander-cast-companion/credential.json` when
`XDG_CONFIG_HOME` is set). `--name` defaults to the host name.

The server response is stored as JSON with mode `0600`; its directory is created
with mode `0700`. The file holds the server base URL, companion ID, device ID,
name and the 64-hex companion credential. The credential is sent only in the
`X-Baander-Companion-Credential` header and is never logged or included in a URL.

## Run

```sh
baander-cast-companion run \
  --server https://baander.example/optional-prefix \
  --credential-file ~/.config/baander-cast-companion/credential.json \
  --listen 0.0.0.0:8099 \
  --discovery-interval 30s \
  --ssdp-addr 239.255.255.250:1900 \
  --cast-app-id 01234567
```

Flags:

| Flag | Default | Meaning |
| --- | --- | --- |
| `--server` | paired server | Server base URL; may include a path prefix. Falls back to the server stored at pairing time. |
| `--credential-file` | `~/.config/baander-cast-companion/credential.json` | Pairing credential JSON. |
| `--listen` | `0.0.0.0:8099` | Bind address for the scoped LAN media proxy. |
| `--discovery-interval` | `30s` | SSDP discovery interval. |
| `--ssdp-addr` | `239.255.255.250:1900` | SSDP multicast destination for MediaRenderer searches. |
| `--cast-app-id` | `BAANDER_CAST_RECEIVER_APP_ID` | Custom CAF receiver application ID; empty disables Cast discovery. |

Logs go to stderr. SIGINT and SIGTERM cancel discovery and channel loops, close
WebSocket connections, stop renderer transport and revoke active receiver
grants. WebSocket connections reconnect with bounded exponential backoff; a
credential refusal (HTTP 401/403 from the ticket or channel handshake) stops the
process with a non-zero exit status instead of retrying forever.

### Protocol outline

* Each discovered renderer gets its own channel connection and a stable
  endpoint UUID derived as UUID v5 from the renderer UDN.
* On connection the companion registers:
  `{"type":"session.endpoint","deviceId":"...","endpointId":"...","name":"...","kind":"dlna","capabilities":["song","video","volume"]}`.
* Commands in `session.snapshot` are acknowledged with `session.ack` using the
  command's identity fields. `prepare` maps to `prepared`, `quiesce` to
  `quiesced` (with transport position), `start` to `started`, `play` to
  `playing`, `pause` to `paused`, `stop` to `stopped`, and
  `seek`/`load`/`queue`/`subtitle`/`volume` to `applied`. Unsupported or
  refused commands are rejected with `unknown` or `destination_media_unsupported`.
* `start` and `load` issue a receiver grant, load the local proxy URL, pause or
  play according to `payload.desiredState`, and seek to `payload.position` when
  the renderer advertises `Seek`.
* `session.observe` is sent after commands and every two seconds with the latest
  snapshot revision as `expectedRevision`.
* When a song ends normally (`STOPPED` with position within 2 seconds of a known
  duration, with more queue items and desired state `playing`), the companion
  sends `session.control` `load` for the next queue item. Early stops, stopped
  positions with no progress, renderer faults and SOAP errors never advance the
  queue. Video completion is not invented.
* Active grants are renewed every 60 seconds while loaded and revoked on stop
  or connection loss.

## Credential file

The JSON file contains `serverBase`, `companionId`, `credential`, `deviceId` and
`name`. Keep it private. Removing the file forces a new pairing; revoking the
companion on the server invalidates the credential and stops channel retries.

## LAN media proxy and security

The proxy listens on `--listen` (default `0.0.0.0:8099`) so LAN renderers can
reach it. Its advertised base is `http://<LAN IP>:<port>`: the IP is selected by
UDP-dialing the discovered renderer host (no packets are sent) and falls back to
the first non-loopback interface address.

Security limits:

* Only `GET` and `HEAD` are accepted. Other methods get `405`.
* Only paths under `/api/receiver/` are forwarded; anything else, traversal
  attempts and absolute-form request URLs get `404`.
* The request must carry exactly one `token` query parameter that is a currently
  known receiver grant token issued for this companion; otherwise it gets `403`.
  Tokens exist only in memory and are never logged.
* The proxy never forwards cookies or authorization headers. Upstream requests
  are constructed only from the configured server base plus the validated
  receiver path and raw query; upstream redirects are never followed.
* `Range` and `If-Range` are forwarded. Upstream status, `Content-Type`,
  `Content-Length`, `Content-Range`, `Accept-Ranges`, `ETag` and `Last-Modified`
  are returned and the body is streamed.
* HLS manifests (`Content-Type` containing `mpegurl`) are rewritten so
  `/api/receiver/...` URLs and absolute server URLs containing that path point at
  the local proxy origin for this request, while retaining their query tokens.
  This applies to master, media and subtitle playlists; unrelated URLs are left
  untouched.

## Cast devices

When `--cast-app-id` is set, the companion discovers `_googlecast._tcp` devices with mDNS, registers each as a `cast` playback endpoint, connects to its Cast V2 port over TLS, launches the configured custom CAF receiver and sends the same `urn:x-cast:app.baander.playback` load/control messages the web sender uses. The receiver plays through the companion's scoped LAN proxy, so the companion renews and revokes grants while the Cast receiver needs no browser token. Writes are serialized and incoming frames are bounded.

## Supported DLNA limits

* Discovery is SSDP M-SEARCH for
  `urn:schemas-upnp-org:device:MediaRenderer:1`; friendly name, UDN and service
  URLs are parsed from the root description. Descriptions and service URLs must
  use HTTP(S) with a literal loopback, private or link-local IP (or `localhost`);
  public hosts and redirects are rejected.
* AVTransport actions used: `SetAVTransportURI`, `Play`, `Pause`, `Stop`,
  `GetTransportInfo`, `GetPositionInfo`, and optionally `Seek` and
  `SetNextAVTransportURI`. Optional actions are detected from each service's
  SCPD; unsupported actions return an error instead of being sent.
* RenderingControl `GetVolume`/`SetVolume` are used only when both actions are
  advertised; shown volume is normalized to `0..1` from the renderer's `0..100`
  scale. ConnectionManager `GetProtocolInfo` is available for inspection but not
  required for playback.
* Queue advancement relies on renderer transport position and duration. A track
  that ends without a duration or with a reset position is not treated as a
  natural end. Next-URI (`SetNextAVTransportURI`) is detected and exposed, but
  track advancement is driven by server commands after natural end rather than
  renderer-side preloading. Episode/video advance is left to the server.
* General DLNA quirks (DLNA `TimeSeekRange.dlna.org` headers, DIDL-Lite metadata,
  playlist containers, and renderers that reject `Pause` before `Play`) are
  outside this adapter's scope.

## Tests

Run the test suite with the race detector:

```sh
gofmt -l .
go vet ./...
go test -race ./...
```

Tests are deterministic and use local HTTP/SOAP fixtures, WebSocket test servers
and fake controllers/media managers. They cover credential file permissions,
pairing with a path-prefixed server base, endpoint/ack/observe framing, optional
DLNA capabilities, queue advancement and non-advance on early stop/errors, grant
issuance/renewal/revocation, proxy range/HEAD/security/HLS rewriting, reconnect
backoff and cleanup.

Dependencies are pinned in `go.mod`/`go.sum`: `github.com/huin/goupnp`
`v1.3.1-0.20250427141154-f5685b8255ed` (commit
`f5685b8255eda21d34b7e7bdf0750561df0b39ab`), `github.com/gorilla/websocket`
`v1.5.3`, and `github.com/google/uuid` `v1.6.0`.
