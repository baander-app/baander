# Playback destinations

Bånder can play on the browser tab you are using, on another signed-in Bånder browser, or through receiver protocols supported by the browser or an independent client.

## Built-in destinations

The destination control beside the volume opens a list of the browser destinations signed in to your account. Choosing another browser sends the song, queue, position and playing or paused state there; the original browser keeps the controls and can bring playback back. Movies move between signed-in browsers the same way.

Every Bånder browser tab is its own destination. A closed browser or a browser that is signed out cannot receive playback. Sound processing and volume belong to the player that is playing, so an equalizer profile in one browser does not change playback in another.

## AirPlay in Safari

Safari on macOS and iOS exposes its system AirPlay picker on the media element. In Safari, the destination menu offers **AirPlay…**. Choose it to open the system picker and select an AirPlay receiver; the media element keeps its source, cursor and paused or playing state, and Safari reports the wireless route in the destination menu. Choosing a receiver while paused leaves the video paused at the same cursor; cancelling the picker changes nothing.

For video that uses Bånder's adaptive delivery, Safari is served a native HLS playlist (or the original file) instead of hls.js Media Source Extensions so the receiver can fetch the media itself. Music elements use their direct stream URL. The receiver must be able to reach the media URL on the same network; AirPlay does not create a proxy through the browser.

AirPlay sends the media element's output around Bånder's Web Audio processing. The browser's equalizer, compressor and loudness controls therefore do not apply while a receiver is active, and returning to local playback restores the browser's own volume and processing. Safari does not expose a receiver name through this API, so Bånder names only the generic AirPlay route. The AirPlay route is a Safari media-element route rather than a separate Bånder playback endpoint; Chrome, Firefox and Chromium do not offer this control. Background and locked-screen playback lasts as long as Safari keeps the page and its media element alive; Safari can suspend or unload a background tab.

## DLNA and Chromecast through a companion

A local companion on the receiver's network supplies DLNA discovery and control when the browser or a remotely hosted server cannot reach the receiver directly. It opens one outbound authenticated WebSocket to the server, so the home network needs no inbound port forwarding. Install the Linux companion from `packages/baander-cast-companion` (or its container image) on a computer or NAS that shares a LAN with your receivers.

1. In the Bånder web app open **Playback companions** and create a pairing code. The code is valid for ten minutes and can be used once.
2. On the companion host run `baander-cast-companion pair --server https://baander.example --code XXXX-XXXX --name "Living room"`. It stores the paired credential in `~/.config/baander-cast-companion/credential.json` with owner-only permissions.
3. Run `baander-cast-companion run --server https://baander.example`. The companion connects to `/api/ws` with a dedicated channel ticket, discovers DLNA MediaRenderers on the LAN and registers each as a playback destination on the paired account. Use `--listen` to choose the LAN proxy address (default `0.0.0.0:8099`) and `--ssdp-addr` to select the SSDP interface.

The companion does not hold a browser token. It cannot register browser, TV or mobile destinations and answers only its own DLNA or Cast destinations. Receiver media URLs carry an opaque grant token; the companion's LAN proxy forwards only GET and HEAD requests under `/api/receiver/` for grants issued by that companion, preserving byte ranges, and rewrites HLS manifest URLs to the local proxy. Unpairing the companion in **Playback companions** revokes its credential and receiver grants; signing a browser out does not unpair it. Keep the credential file private and use HTTPS between the companion and the server.

## Chromecast through the Cast receiver

The web app can cast through the custom CAF receiver in `ui/cast-receiver` when the server is built with `VITE_CAST_RECEIVER_APP_ID` set to a registered Cast receiver application and serves the receiver at `/cast-receiver/` (or another HTTPS origin); see the [casting qualification guide](../../part-2-developer-guide/casting-qualification.md). The destination menu offers **Cast…** in Cast-enabled Chromium browsers, issuing a receiver grant, loading the current item at its position and state into the custom receiver, and renewing the grant with its narrow renewal credential. Local browser sound processing and volume do not apply while casting. The local companion also discovers Cast devices and controls the same custom receiver over their Cast connection, using the scoped LAN proxy for media; pass the receiver application ID with `--cast-app-id` or `BAANDER_CAST_RECEIVER_APP_ID`.

## Subsonic-compatible clients

For Chromecast and DLNA receivers, connect a client that implements the [Subsonic-compatible API](subsonic-api.md) and sign it in with an [app key](subsonic-api.md#sign-a-client-in-with-an-app-key). Those clients discover receivers on their own network and control them directly; Bånder authorizes the account and serves the catalog and streams. Automatic browser recovery of local playback is not available while playback is routed outside the browser.

## Limits

- DLNA casting requires the local companion.
- Chromecast casting through Bånder requires a registered Cast receiver application configured with `VITE_CAST_RECEIVER_APP_ID` (and `--cast-app-id` for the companion); physical receiver checks remain outstanding.
- AirPlay is available only in browsers that expose the system media picker, currently Safari; the receiver must be able to fetch the media URL from its network, and a browser tab suspended or closed by Safari ends the route.
- Companion discovery and control depend on the receiver's advertised UPnP AV services; optional seek, volume or next-URI support is used only when the receiver advertises it. Physical receiver qualification remains outstanding.
- Remote destinations do not synchronize multiroom playback.
- Third-party client and physical receiver qualification depends on the receiver and client used.
