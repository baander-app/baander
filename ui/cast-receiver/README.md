# Bånder Cast Receiver

The custom Chromecast receiver for Bånder playback. It is a small CAF (Cast Application Framework) web application that listens on the custom namespace `urn:x-cast:app.baander.playback`, owns one HTML audio or video element, and plays the opaque receiver grant URL supplied by the Bånder web sender.

## Build

```sh
node build.mjs
```

The static files are written to `dist/`. `npm run build:public` copies the same files to `public/cast-receiver/` so a normal Bånder deployment serves the receiver at `https://<server>/cast-receiver/` with no separate hosting. Register that HTTPS URL as a Custom Receiver in the Cast Developer Console and configure the receiver application ID in the Bånder web build with `VITE_CAST_RECEIVER_APP_ID`.

## Protocol

The sender sends JSON on the custom namespace:

- `{ "type": "load", "grantId", "renewalToken", "renewalUrl", "url", "mediaKind", "position", "paused" }`
- `{ "type": "play" | "pause" | "stop" }`
- `{ "type": "seek", "position": number }`
- `{ "type": "volume", "volume": 0..1 }`

The receiver reports `{ "type": "state", "state": "playing" | "paused" | "stopped" | "idle", "position", "paused", "ended", "error", "grantId", "expiresAt", "timestamp" }` to the sender. While loaded it renews the grant every sixty seconds with `POST renewalUrl` and the `X-Baander-Receiver-Credential` header; a refused renewal stops playback and reports `grant_revoked`.

## Checks

```sh
npm run typecheck
npm test
npm run build
```

Real Cast receiver registration, HTTPS hosting and physical Chromecast qualification are external prerequisites; no local build proves them.
