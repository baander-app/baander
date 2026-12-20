# Casting qualification

This guide covers the custom Cast receiver (`ui/cast-receiver`) and the browser Cast sender in the web app. Automated tests prove receiver message handling, grant renewal and proxy behaviour with fixtures; they do not prove Cast registration, HTTPS hosting or physical receiver playback.

## Receiver application

The custom CAF receiver is a static site in `ui/cast-receiver`. Build it with `node build.mjs` (or `npm run build` in that directory), which writes `dist/index.html`, `dist/main.js` and `dist/receiver.js`.

External prerequisites, which require the deployment owner's Cast Developer Console account and hosting:

1. Serve `dist/` over HTTPS from the origin registered as the receiver application URL. Cast receivers do not load plain HTTP pages.
2. Register a Custom Receiver application in the Cast Developer Console and record its application ID.
3. List the Bånder web origin as an allowed sender origin if the console requires it for the application.
4. Configure the web build with `VITE_CAST_RECEIVER_APP_ID=<application id>` and rebuild the web client. Without that setting, the destination menu hides `Cast…`.

The receiver listens on the `urn:x-cast:app.baander.playback` namespace. The sender issues a receiver grant for the current media, sends the grant URL and narrow renewal credential in a `load` message, and the receiver renews the grant every 60 seconds through `/api/receiver-grants/{grantId}/renew-with-token` using `X-Baander-Receiver-Credential`. A refused renewal stops the receiver and reports `grant_revoked`.

## Network arrangements

- A receiver can fetch media directly from a server on the same LAN when the server's URL is reachable from the Chromecast device (host address or TLS certificate must be trusted by the receiver).
- A publicly reachable HTTPS server works for a remotely hosted Bånder server, provided the receiver can reach the public origin.
- A server whose media URLs are not reachable from the receiver needs the local companion's LAN proxy. The companion currently discovers and controls DLNA renderers; companion Cast is not yet implemented.

## Sender checks

In a Cast-enabled Chromium browser (Chrome or Chromium on Linux, with `VITE_CAST_RECEIVER_APP_ID` configured):

1. Start music or video playback so the session has an active destination.
2. Open the destination menu and choose **Cast…**, then select a receiver from the system picker.
3. Confirm the receiver loads the current item at the retained position and playing or paused state.
4. Confirm local playback pauses and the destination menu shows Stop casting.
5. Exercise play, pause, seek, volume and stop through the sender's custom-message controls.
6. Let playback exceed the grant lifetime and confirm renewal keeps the stream available; revoke the grant from another client and confirm the receiver stops and reports `grant_revoked`.
7. Confirm an unsupported media format is reported as an error rather than a silent success.

## Automated evidence

Run:

```sh
node --check ui/cast-receiver/src/receiver.js ui/cast-receiver/src/main.js
node --test ui/cast-receiver/tests/*.test.mjs
node ui/cast-receiver/build.mjs
```

The web sender has Vitest coverage for grant issuance, load framing, controls, stop and the missing-app-id state. The server has integration coverage for receiver grants, renewal tokens and companion associations.

## Hardware matrix

| Client | Receiver | Media | Hosting | Status |
| --- | --- | --- | --- | --- |
| Linux Chromium browser | Registered CAF receiver | Music/video supported by the receiver | Local or public HTTPS | Pending registered receiver and physical Chromecast |
| iPhone Safari | Companion Cast | — | — | Not implemented; companion Cast adapter open |
| Linux Chrome/Safari | Safari native AirPlay | Music/video | Same network | Pending physical AirPlay receiver |
| Linux/companion | DLNA renderer | Music/video | Companion LAN proxy | Fixture verified; physical receiver pending |

No real Cast Developer Console registration, HTTPS receiver hosting or physical Chromecast/Android checks have been run in this repository. Record browser and OS versions, receiver model and firmware, media format and hosting path when each check is completed.
