# Casting qualification

This guide covers the custom Cast receiver (`ui/cast-receiver`) and the browser Cast sender in the web app. Automated tests prove receiver message handling, grant renewal and proxy behaviour with fixtures; they do not prove Cast registration, HTTPS hosting or physical receiver playback.

## Receiver application

The custom CAF receiver is a static site in `ui/cast-receiver`. Build it with `node build.mjs` (or `npm run build` in that directory), which writes `dist/index.html`, `dist/main.js` and `dist/receiver.js`.

External prerequisites, which require the deployment owner's Cast Developer Console account and hosting:

1. `npm run build:public` in `ui/cast-receiver` (or copy `dist/` there) writes the receiver to `public/cast-receiver/`, which a Bånder deployment serves over its HTTPS origin at `/cast-receiver/`. For a separately hosted receiver, serve `dist/` over HTTPS instead. Cast receivers do not load plain HTTP pages.
2. Register a Custom Receiver application in the Cast Developer Console using the HTTPS receiver URL and record its application ID.
3. List the Bånder web origin as an allowed sender origin if the console requires it for the application.
4. Configure the web build with `VITE_CAST_RECEIVER_APP_ID=<application id>` and rebuild the web client. Without that setting, the destination menu hides `Cast…`.

The receiver listens on the `urn:x-cast:app.baander.playback` namespace. The sender issues a receiver grant for the current media, sends the grant URL and narrow renewal credential in a `load` message, and the receiver renews the grant every 60 seconds through `/api/receiver-grants/{grantId}/renew-with-token` using `X-Baander-Receiver-Credential`. A refused renewal stops the receiver and reports `grant_revoked`.

## Network arrangements

- A receiver can fetch media directly from a server on the same LAN when the server's URL is reachable from the Chromecast device (host address or TLS certificate must be trusted by the receiver).
- A publicly reachable HTTPS server works for a remotely hosted Bånder server, provided the receiver can reach the public origin.
- When the companion discovers a Chromecast, it launches the configured custom receiver app from the receiver's own Cast connection and sends its custom-namespace load, play, pause, seek, volume and stop messages through the companion channel, with the scoped LAN proxy carrying the media. Companion Cast uses the same `BAANDER_CAST_RECEIVER_APP_ID` value (`--cast-app-id`).

## Sender checks

In a Cast-enabled Chromium browser (Chrome or Chromium on Linux, with `VITE_CAST_RECEIVER_APP_ID` configured):

1. Start music or video playback so the session has an active destination.
2. Open the destination menu and choose **Cast…**, then select a receiver from the system picker.
3. Confirm the receiver loads the current item at the retained position and playing or paused state.
4. Confirm local playback pauses and the destination menu shows Stop casting.
5. Exercise play, pause, seek, volume and stop through the sender's custom-message controls.
6. Let playback exceed the grant lifetime and confirm renewal keeps the stream available; revoke the grant from another client and confirm the receiver stops and reports `grant_revoked`.
7. Confirm an unsupported media format is reported as an error rather than a silent success.

## AirPlay procedure

AirPlay uses Safari's native media-element route, not a separate receiver protocol in Bånder. Use the available iPhone and Apple TV pair (or another Safari device and AirPlay receiver on the same network):

1. Open the Bånder web app in Safari over HTTPS and start music, then a paused video.
2. Choose **AirPlay…** from the destination menu, confirm the system picker opens, and select the receiver.
3. Confirm music uses its direct stream URL and adaptive video uses native HLS or the original file; confirm the receiver can reach the media URL.
4. With the video paused at a known cursor, route to AirPlay and confirm it stays paused at that cursor; cancel the picker in a separate run and confirm no committed change.
5. Confirm the destination menu reports the generic AirPlay route and the processing limitation, without inventing a receiver name. Pause, seek, resume and return to this browser from the footer controls.
6. Let playback run long enough for the receiver to fetch multiple segments, then test screen lock and background behavior. Record iPhone OS, Safari version, receiver model/firmware, media format, hosting path and the last visible route state. A suspended or closed tab ends the route.

Status: pending physical iPhone 13 and Apple TV 4K run; Linux-browser AirPlay is outside the supported matrix. Automated tests cover picker availability, route/availability events, paused-route state, native-HLS selection and the media-element attribute setup.

## Automated evidence

Run:

```sh
node --check ui/cast-receiver/src/receiver.js ui/cast-receiver/src/main.js
node --test ui/cast-receiver/tests/*.test.mjs
node ui/cast-receiver/build.mjs
```

The web sender has Vitest coverage for grant issuance, load framing, controls, stop and the missing-app-id state. The server has integration coverage for receiver grants, renewal tokens and companion associations. The companion's `internal/cast` tests cover the bounded serialized Cast V2 transport, TLS fixtures, concurrent writes, custom-namespace state, receiver launch and command mapping; `go test -race ./...` runs them with the rest of the companion suite.

## Hardware matrix

| Client | Receiver | Media | Hosting | Status |
| --- | --- | --- | --- | --- |
| Linux Chromium browser | Registered CAF receiver | Music/video supported by the receiver | Local or public HTTPS | Pending registered receiver and physical Chromecast |
| iPhone Safari | Companion Cast | Music/video supported by the receiver | Companion LAN proxy | Fixture verified; physical receiver pending |
| Linux Chrome/Safari | Safari native AirPlay | Music/video | Same network | Pending physical AirPlay receiver |
| Linux/companion | DLNA renderer | Music/video | Companion LAN proxy | Fixture verified; physical receiver pending |

No real Cast Developer Console registration, HTTPS receiver hosting or physical Chromecast/Android checks have been run in this repository. Record browser and OS versions, receiver model and firmware, media format and hosting path when each check is completed.
