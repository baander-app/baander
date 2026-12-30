# Desktop and TV app page claim sources

This ledger covers `native-client.php`. `NC` is
[Native Client](../../../docs-book/part-2-developer-guide/development/native-client.md) in the
developer guide, which is written from the client's sources and packaging scripts; `QT` is
`ui/qt/README.md`.

| Page copy | Source and corroboration |
| --- | --- |
| Lead: "By day you want your music within reach of the play key on your keyboard, and in the evening a film on the big screen" | Reader framing; the product claims in it are in the rows below |
| Name, summary, description, headline, lead: a desktop window and a full-screen TV mode for a remote | `NC`, opening and "What the two modes offer" |
| Desktop: the web app's pages, the administration included; a film inside the window or full screen | `NC`, "What the two modes offer" and "Shared engines"; `QT`, "Desktop shell, routes and screens" |
| Desktop: media keys; with a tray icon the music goes on after the window is closed | `NC`, "What the two modes offer"; `QT`, "System integration" |
| Desktop: the same equalizer profiles as the web app | `NC`, "Shared engines" |
| Downloads: **Download…** for a film or an episode, playback without a connection, choices that fit the computer, the position reported later | `docs-book/part-1-operator-guide/media/offline-downloads.md`, opening, "What members can download" and "On the device" |
| TV: remote, gamepad or arrow keys; one entry for each member, sign-in by approving a code, the picker, a PIN, watching together | `NC`, "What the two modes offer"; `docs-book/part-1-operator-guide/tv-box/README.md`, "Configure the server address"; `CONCEPTS.md`, "Household", "Who's-listening picker" and "Watching together" |
| Guide: no download yet, building from source on Linux | `NC`, "Getting the client" and "Build and start" |
| Guide: a server that announces itself is listed, once that is switched on | `docs-book/part-1-operator-guide/getting-started/installation.md`, "Set the initial options" (`BAANDER_ANNOUNCE_AS`); `ui/qt/qml/desktop/auth/ServerSetupScreen.qml` |
| Guide: **Switch to TV Mode** in the title bar's menu and Ctrl+Shift+M | `QT`, "Mode selection and live switching" |
| Planned: the Android app, in development, no release | `docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md`, "The Android app"; `PRODUCT.md`, "Operating Context" |
| Limit: no download, built from source on Linux; macOS and Windows packages not built or tried | `NC`, "Getting the client" and "Packaging and release builds" (the release workflow has not run) |
| Tour: the TV mode's rows show covers, with what was started first; radio, podcasts and audiobooks | `NC`, "What the two modes offer"; `QT`, "TV mode" |
| Limit: the TV's own remote needs a USB HDMI-CEC adapter; no parties, downloads, magazines or administration in the TV mode | `docs-book/part-1-operator-guide/tv-box/README.md`, "Before you start"; `NC`, "What the two modes offer" |
| Limit: the TV mode has not been checked on a real TV box, with a remote or with a gamepad | `docs-book/part-1-operator-guide/tv-box/README.md`, "Verification status" |
| Limit: no passkeys in the desktop window; the TV mode takes such an account through the approved code | `NC`, "What the two modes offer"; `QT`, "Settings, account and notifications" |
| Pictures, alternative texts and captions | [Capture records](captures.json). The film in the window, which is also the first in the rows of the TV mode, is Big Buck Bunny, (c) 2008 Blender Foundation, CC BY 3.0; `THIRD_PARTY.md` lists it. The other films in the TV mode are invented |

The page computes no figure and compares no performance.
