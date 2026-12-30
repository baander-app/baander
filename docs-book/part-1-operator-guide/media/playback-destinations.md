# Playback destinations

Bånder can play on the device you are using, on another device where you are signed in to Bånder, or, in Safari, on an AirPlay receiver. This table says what an installation offers today:

| Destination | State |
|-------------|-------|
| Another browser tab, or Bånder's [desktop and TV app](../../part-2-developer-guide/development/native-client.md), signed in to your account | Available |
| An AirPlay receiver | Available in Safari, through the system's own picker. Not tried on a physical receiver yet |
| A Chromecast receiver | In development. The published images do not offer it: it needs a [web build of your own](#chromecast) with a registered receiver application |
| A DLNA receiver | In development. It needs a [companion program](#dlna) that you build from source |

A [Subsonic-compatible music app](#subsonic-compatible-clients) can bring casting of its own.

## Built-in destinations

The destination control beside the volume lists the places where your account can play right now. Choosing another one sends the song, queue, position and playing or paused state there; the browser you started in keeps the controls and can bring playback back. Movies move between signed-in devices the same way.

Every Bånder browser tab is its own destination, and so is the desktop app. On a TV in the TV mode, each signed-in member is a destination, and the TV asks before it hands over a screen that somebody else is using. A browser that is closed or signed out cannot receive playback, and one that nobody has touched since the page loaded can refuse to start the sound; tap or click the page there once. Sound processing and volume belong to the player that is playing, so an equalizer profile in one browser does not change playback in another.

When the page that plays is closed, it tells the server that it has stopped, and the others can go on at once. After a crash or a lost connection, or when the server refuses that report, nothing says whether the music still plays. When you then press Pause, Play or anything else on another device, that one says after about three seconds that the device does not answer, and offers **Play here anyway**. Choose it, and what you asked for starts here; nothing takes over by itself. If you touch nothing, the notice comes after about 30 seconds. A device that was only slow goes on when it answers. The automated checks of the close report and of **Play here anyway** run in Chromium only.

A second browser signed in to the same account can show a **Settings conflict** dialog when both have changed the account's settings. Choose either answer to go on.

## AirPlay in Safari

Safari on macOS and iOS exposes its system AirPlay picker on the media element. In Safari, the destination menu offers **AirPlay…**. Choose it to open the system picker and select an AirPlay receiver; the media element keeps its source, cursor and paused or playing state, and Safari reports the wireless route in the destination menu. Choosing a receiver while paused leaves the video paused at the same cursor; cancelling the picker changes nothing.

For video that uses Bånder's adaptive delivery, Safari is served a native HLS playlist (or the original file) instead of hls.js Media Source Extensions so the receiver can fetch the media itself. Music elements use their direct stream URL. The receiver must be able to reach the media URL on the same network; AirPlay does not create a proxy through the browser.

AirPlay sends the media element's output around Bånder's Web Audio processing. The browser's equalizer, compressor and loudness controls therefore do not apply while a receiver is active, and returning to local playback restores the browser's own volume and processing. Safari does not expose a receiver name through this API, so Bånder names only the generic AirPlay route. The AirPlay route is a Safari media-element route rather than a separate Bånder playback endpoint; Chrome, Firefox and Chromium do not offer this control. Background and locked-screen playback lasts as long as Safari keeps the page and its media element alive; Safari can suspend or unload a background tab.

## Receivers in development

Neither of these is part of an installation from the published images. Both have run against test fixtures only, never against a receiver. The [casting qualification guide](../../part-2-developer-guide/casting-qualification.md) lists what is still to be checked.

### DLNA

A local companion on the receiver's network supplies DLNA discovery and control when the browser or a remotely hosted server cannot reach the receiver directly. It opens one outbound authenticated WebSocket to the server, so the home network needs no inbound port forwarding. Build the Linux companion, or its container image, from [`packages/baander-cast-companion`](../../../packages/baander-cast-companion/README.md) on a computer or NAS that shares a LAN with your receivers.

1. In the Bånder web app open **Playback companions** and create a pairing code. The code is valid for ten minutes and can be used once.
2. On the companion host run `baander-cast-companion pair --server https://baander.example --code XXXX-XXXX --name "Living room"`. It stores the paired credential in `~/.config/baander-cast-companion/credential.json` with owner-only permissions.
3. Run `baander-cast-companion run --server https://baander.example`. The companion connects to `/api/ws` with a dedicated channel ticket, discovers DLNA MediaRenderers on the LAN and registers each as a playback destination on the paired account. Use `--listen` to choose the LAN proxy address (default `0.0.0.0:8099`) and `--ssdp-addr` to select the SSDP interface.

The companion does not hold a browser token. It cannot register browser, TV or mobile destinations and answers only its own DLNA or Cast destinations. Receiver media URLs carry an opaque grant token; the companion's LAN proxy forwards only GET and HEAD requests under `/api/receiver/` for grants issued by that companion, preserving byte ranges, and rewrites HLS manifest URLs to the local proxy. Unpairing the companion in **Playback companions** revokes its credential and receiver grants; signing a browser out does not unpair it. Keep the credential file private and use HTTPS between the companion and the server.

### Chromecast

The web app can cast through the custom CAF receiver in `ui/cast-receiver` when the web client is built with `VITE_CAST_RECEIVER_APP_ID` set to a registered Cast receiver application and the server serves the receiver at `/cast-receiver/` (or another HTTPS origin); see the [casting qualification guide](../../part-2-developer-guide/casting-qualification.md). The destination menu of such a build offers **Cast…** in Cast-enabled Chromium browsers, issuing a receiver grant, loading the current item at its position and state into the custom receiver, and renewing the grant with its narrow renewal credential. It casts one item, without the queue behind it, and the web app then offers only **Stop casting**. Local browser sound processing and volume do not apply while casting. The local companion also discovers Cast devices and controls the same custom receiver over their Cast connection, using the scoped LAN proxy for media; pass the receiver application ID with `--cast-app-id` or `BAANDER_CAST_RECEIVER_APP_ID`.

## Subsonic-compatible clients

For Chromecast and DLNA receivers, connect a client that implements the [Subsonic-compatible API](subsonic-api.md) and sign it in with an [app key](subsonic-api.md#sign-a-client-in-with-an-app-key). Those clients discover receivers on their own network and control them directly; Bånder authorizes the account and serves the catalog and streams. Automatic browser recovery of local playback is not available while playback is routed outside the browser.

## Limits

- AirPlay is available only in browsers that expose the system media picker, currently Safari; the receiver must be able to fetch the media URL from its network, and a browser tab suspended or closed by Safari ends the route.
- DLNA casting requires the local companion. Companion discovery and control depend on the receiver's advertised UPnP AV services; optional seek, volume or next-URI support is used only when the receiver advertises it.
- Chromecast casting through Bånder requires a registered Cast receiver application configured with `VITE_CAST_RECEIVER_APP_ID` (and `--cast-app-id` for the companion).
- When a receiver cannot play the original file, neither Cast nor the companion falls back to a converted stream.
- Checks on physical AirPlay, Chromecast and DLNA receivers remain outstanding.
- Remote destinations do not synchronize multiroom playback.
- Safari does not resume its own playback after a reload.
- Third-party client and physical receiver qualification depends on the receiver and client used.
