# Playback destinations

Bånder can play on the browser tab you are using, on another signed-in Bånder browser, or through receiver protocols supported by the browser or an independent client.

## Built-in destinations

The destination control beside the volume opens a list of the browser destinations signed in to your account. Choosing another browser sends the song, queue, position and playing or paused state there; the original browser keeps the controls and can bring playback back. Movies move between signed-in browsers the same way.

Every Bånder browser tab is its own destination. A closed browser or a browser that is signed out cannot receive playback. Sound processing and volume belong to the player that is playing, so an equalizer profile in one browser does not change playback in another.

## AirPlay in Safari

Safari on macOS and iOS exposes its system AirPlay picker on the media element. In Safari, the destination menu offers **AirPlay…**. Choose it to open the system picker and select an AirPlay receiver; the media element keeps its source and position, and Safari reports the wireless route in the destination menu.

AirPlay sends the media element's output around Bånder's Web Audio processing. The browser's equalizer, compressor and loudness controls therefore do not apply while a receiver is active, and returning to local playback restores the browser's own volume and processing. The AirPlay route is a Safari media-element route rather than a separate Bånder playback endpoint; Chrome, Firefox and Chromium do not offer this control.

## DLNA and Chromecast through a companion

A local companion on the receiver's network supplies DLNA discovery and control when the browser or a remotely hosted server cannot reach the receiver directly. It opens one outbound authenticated WebSocket to the server, so the home network needs no inbound port forwarding. Install the Linux companion from `packages/baander-cast-companion` (or its container image) on a computer or NAS that shares a LAN with your receivers.

1. In the Bånder web app open **Playback companions** and create a pairing code. The code is valid for ten minutes and can be used once.
2. On the companion host run `baander-cast-companion pair --server https://baander.example --code XXXX-XXXX --name "Living room"`. It stores the paired credential in `~/.config/baander-cast-companion/credential.json` with owner-only permissions.
3. Run `baander-cast-companion run --server https://baander.example`. The companion connects to `/api/ws` with a dedicated channel ticket, discovers DLNA MediaRenderers on the LAN and registers each as a playback destination on the paired account. Use `--listen` to choose the LAN proxy address (default `0.0.0.0:8099`) and `--ssdp-addr` to select the SSDP interface.

The companion does not hold a browser token. It cannot register browser or TV destinations and answers only its own DLNA or Cast destinations. Receiver media URLs carry an opaque grant token; the companion's LAN proxy forwards only GET and HEAD requests under `/api/receiver/` for grants issued by that companion, preserving byte ranges, and rewrites HLS manifest URLs to the local proxy. Unpairing the companion in **Playback companions** revokes its credential and receiver grants; signing a browser out does not unpair it. Keep the credential file private and use HTTPS between the companion and the server.

## Chromecast through the Cast receiver

The web app can cast through the custom CAF receiver in `ui/cast-receiver` from Cast-enabled Chromium browsers when the server is built with `VITE_CAST_RECEIVER_APP_ID` set to a registered Cast receiver application. Serve the receiver's `dist/` over HTTPS, and make sure the receiver can fetch the server's media URLs (or use a LAN proxy); see the [casting qualification guide](../../part-2-developer-guide/casting-qualification.md). The destination menu then offers **Cast…**, which issues a receiver grant, loads the current item at its position and state into the custom receiver, and lets the receiver renew its grant with its narrow renewal credential. Local browser sound processing and volume do not apply while casting. The local companion currently controls DLNA renderers; companion Cast is not implemented yet.

## Subsonic-compatible clients

For Chromecast and DLNA receivers, connect a client that implements the [Subsonic-compatible API](subsonic-api.md). Those clients discover receivers on their own network and control them directly; Bånder authorizes the account and serves the catalog and streams. Automatic browser recovery of local playback is not available while playback is routed outside the browser.

## Limits

- DLNA casting requires the local companion.
- Chromecast casting through Bånder requires a registered Cast receiver application and HTTPS receiver hosting configured with `VITE_CAST_RECEIVER_APP_ID`; companion Cast is not implemented yet, and physical receiver checks remain outstanding.
- AirPlay is available only in browsers that expose the system media picker, currently Safari; the receiver must be reachable from that browser's network.
- Companion discovery and control depend on the receiver's advertised UPnP AV services; optional seek, volume or next-URI support is used only when the receiver advertises it. Physical receiver qualification remains outstanding.
- Remote destinations do not synchronize multiroom playback.
- Third-party client and physical receiver qualification depends on the receiver and client used.
