# Bånder Qt client

Bånder's native client, written in C++26 with Qt 6.12 Quick and built with CMake. It runs on Linux in two modes:
the 10-foot TV mode driven by a remote, and a resizable desktop window with the web app's layout. One process hosts
both and switches live between them without restarting playback or live sessions.

What the client asks of the server, how it reads the answers, and the rules of playback, members, parties and
downloads are in the [client core](../../packages/baander-client-core/README.md), a C++ library without Qt. The
classes here give the core its network, keys, files and players, and show its state to QML.

## Layers

| Target and directory | Scope | Links |
|---|---|---|
| `core` (`src/core`) | the client core's sign-ins, API client, members and live sessions as Qt types, its services in `bridge`, DPoP key stores, list models, application identity | `baander::client`, Qt Core, Qt Network, Qt WebSockets |
| `desktop` (`src/desktop`) | Desktop-mode server settings, first-party auth/session controller, authenticated QML API bridge and live session | `core`, Qt Qml |
| `playback` (`src/playback`) | the client core's music and video playback as Qt types, its players on libmpv, refresh rate matching | `core` |
| `platform` (`src/platform`) | media controls, tray, application menu, single instance and display sleep, per operating system | `core`, Qt Widgets, Qt Network, Qt D-Bus |
| `books`, `book_view_module` (`src/books`) | the browser view for books, a library of its own that the app loads with the first book, and the interfaces between the two | Qt WebEngine, Qt WebChannel |
| `typographycore` (`src/typography`) | bundled Geist and Noto variable fonts loaded from Qt resources | Qt Gui |
| `input` (`src/input`) | HDMI-CEC, gamepad and remote keys, delivered as Qt key events | Qt Gui |
| `theme` (`qml/Theme`) | the `Baander.Theme` QML singleton for the TV scale | Qt Quick |
| `typography` (`qml/typography`) | the `Baander.Typography` QML singleton with the shared script and input rules | Qt Quick |
| `components` (`qml/components`) | `Baander.Components` TV controls and layout pieces; it shares `qml/pictures/ServerPicture.qml` with `desktop_components` | `theme` |
| `screens` (`qml/screens`) | `Baander.Screens` TV picker, settings, catalog, playback and overlays | `components` |
| `desktop_theme` (`qml/desktop/theme`) | the generated `Baander.DesktopTheme` singleton at web scale | Qt Quick |
| `desktop_components` (`qml/desktop/components`) | `Baander.Desktop.Components` web-like UI kit (Controls Basic) | `desktop_theme`, Qt Quick Controls 2 |
| `desktopauth` (`qml/desktop/auth`) | the `Baander.Desktop.Auth` QML module: desktop auth gate and screens | `theme` |
| `desktop_screens` (`qml/desktop/screens`) | `Baander.Desktop.Screens` route table and pages | `desktop_components` |
| `desktop_shell` (`qml/desktop/shell`) | `Baander.Desktop.Shell` sidebar, routed content, context panel, now-playing bar, toasts, router and auth gate | `desktop_screens`, `desktop_components` |
| `app` (`src/app`) | `main`, `UiModeStore`, the TV/desktop windows and QML registration; builds the `baander` executable | all of the above |

`core`, `playback` and `input` are static libraries. `core` and `playback` stay free of QML, so their Qt Tests run
without a scene graph. The `desktop` library links Qt Qml for the JS callback types of its API bridge; its session
controller uses the same core DPoP and key-store types as the TV box flows.
`core` holds the application identity, the DPoP proof builder and signed HTTP client,
the DPoP key stores, member sign-in, storage and entry PINs (salted Argon2id hashes through OpenSSL's
`ARGON2ID` KDF in `0600` files, with a 60-second lock after five wrong entries), the active member whose
switch releases the previous member's live session, the picker and member settings models, the per-member live WebSocket
and `tv` playback endpoint with its offline report queue, and the client core's `SendArbitrator` for the TV's prompt. The
`Baander.Screens` module holds the picker, PIN entry, settings, TV prompt and send failure
screens beside the catalog, sign-in and playback screens.

`playback` puts the client core's `VideoPlayback` and `VideoSession` behind `VideoPlaybackEngine` and
`VideoPlayerSession`. The core chooses the delivery, keeps an encoded stream's transcode session alive, resumes,
reports viewing progress and asks for a new stream when a signature or a session expires or a stream breaks off. A
title ends within the last ten seconds of its length; it stays loaded, so Play starts it again. `MpvVideoPlayer`
plays what the core names in an in-process libmpv handle: it opens the address with `start=` for resume, selects
embedded tracks by FFmpeg stream index and reports mpv's tracks, chapters and buffer. The engine places the native
fullscreen video window on the display that holds the app window and matches the output refresh rate through a
`DisplayModeController` backend while the picture fills the screen (`fillsScreen`, which `Main.qml` binds). The core
reads a sidecar subtitle, the VTT or ASS script and any attached ASS fonts, and hands it over as bytes.
`MpvVideoPlayer` writes it to a temporary directory and loads it with `sub-add`; another subtitle or a stop removes
the old external track with `sub-remove` and deletes its files. The subtitle offset is applied with `sub-delay` and
authored ASS styles are kept: `sub-ass-override=yes` applies only options that the client leaves at their defaults, and
`sub-pos`, which lifts subtitles above the controls of the TV mode. A sidecar that cannot be shown leaves the video
playing with a notice.

The box capability profile declares Matroska, MP4, WebM, H.264, HEVC, AV1, VVC, ten-bit HDR and passthrough codecs
(`ac3`, `eac3`, `dts`, `truehd`); disc titles request the `source` quality tier. mpv runs with `demuxer-max-bytes`
set to 64 MiB, `cache-secs` set to 60 s so low-bitrate streams cache only one minute instead of the full byte cap,
and `demuxer-max-back-bytes` at 8 MiB. The app overlay uses LayerShellQt when available (keyboard mode Exclusive while
browsing and None during playback, with mpv's `input.conf` forwarding keys as `script-message`); without LayerShellQt it
keeps the same state on a plain window.

`VideoPlaybackEngine` has two outputs and changes between them while a film plays:

- **`NativeWindow`**: a window of mpv's own that fills the screen, `gpu-next` over Vulkan with
  `target-colorspace-hint`, the Bånder app id and title. It shows HDR. Without KWin colour management it
  plays SDR and says why in the information line. It needs LayerShellQt, because only a layer surface can hold the
  controls above that window, and a Vulkan driver, because the bundled libplacebo has no OpenGL (`nativeWindowPossible`).
- **`RenderContext`**: mpv uses `vo=libmpv` with `hwdec=auto-safe` and `gpu-hwdec-interop=auto`, and `MpvVideoSurface`
  (a `QQuickFramebufferObject` in the `Baander.Screens` QML module) draws the frames behind the TV and desktop player
  overlays, always in SDR. On macOS, Windows and Linux without LayerShellQt or Vulkan it is the only output. `main.cpp` sets
  `QQuickWindow::setGraphicsApi(OpenGL)` before the first window on every platform. `video-timing-offset` is 0 here:
  with mpv's default of 0.05 s, mpv waits for the time of each frame on the thread that draws the window.

`Main.qml` sets `usesRenderContext`: true for the desktop shell unless its player fills the screen, false for the TV
shell. mpv reopens only its video output when the property `vo` changes, so the file, the tracks, the timing and the
pause state stay. It seeks relative to a position that the audio delay shifts, so `MpvVideoPlayer::changeOutput()` seeks
to the position from before the change. The information line and `outputRange` say HDR only while mpv's own window sends
an HDR film to an HDR screen.

A film goes on without a sound output. `audio-fallback-to-null` has mpv play into its output `null`, and
`SoundOutputWatch` sends `ao-reload` every three seconds until another one opens, at once when a device appears or a
pause ends. It also does so when the output that plays loses its last device, because the film would stand still with
it. The player reports the loss as `silentChanged`, and `VideoSession::notice()` says it, in the TV mode with the controls.

A render context belongs to the OpenGL context of one window and is made and freed on that window's render thread.
mpv never draws into one that is gone: `vo` is `null` until `MpvVideoSurface` has a context, and becomes `null` again
before the surface frees it, for a change of output as for a window that is hidden, closed or destroyed. The film's
sound plays on, and the picture returns with the next context. The render-context hooks stay in the QML-free
`playback` library.

`MusicEngine` is the client core's `MusicPlayback` for QML. The core decides what plays, and `MpvMusicPlayer` plays
it: the next two tracks are resolved and appended ahead with `gapless-audio` and `prefetch-playlist`, and mpv's
playlist moves on by itself. The player follows mpv by the number mpv gives each playlist entry, because an event can
arrive after the playlist has moved on. Every track that starts is recorded once with `POST /api/activity/play`. A
track the server encodes comes from `/api/stream/track?format=opus`, which takes the member's token and a new DPoP
proof per request. mpv cannot make those, so the core requests the track, and `EncodedTrackStreams` writes it to a
temporary file and feeds mpv through a `baander://` stream callback. A running encode has no byte ranges: a seek waits
for the whole track, and an interrupted encode is requested again from the start.

The desktop turns on `MusicEngine::setLocalPlayback()`, which adds the web player's local behavior:

- An interrupted track is connected again at the held position. The core asks `/live` whether the server answers,
  waits with a jittered backoff of 1 to 15 seconds while it does not, and shows an error after two minutes. A source
  that fails while the server answers is asked for as an encode instead.
- Shuffle plays every track once in a random order. Repeat goes from off to all to one, and shuffle and repeat turn
  each other off. Previous restarts a track that has played for more than three seconds.
- Volume, mute, shuffle, repeat and crossfade stay in step with `/api/user/player-preferences/`. After a 409 the core
  reloads the saved version and sends the pending changes on top.
- `MusicStorage` keeps the queue, its position and the preferences on the device, in one private file per server
  and account under `music-queues` in the application's data directory. The queue comes back without playing.
  [Playback destinations](#playback-destinations) describes how it relates to a queue on another device.

The TV box keeps its own volume, plays in queue order, and asks once for an encode of a track that fails, without
reconnecting.

The member's audio preferences become the stages of the client core (`soundStages()`), in the saved order: preamp,
equalizer, compressor with its make-up gain, stereo width, crossfeed, loudness contour, master gain, and the loudness
normalisation with its limiter at -1 dBFS. The core's `SoundChain` applies them, as in the Android app, and keeps
surround sound. The core measures upcoming tracks with Bånder Audio Core's BS.1770 meter on a worker thread and caches
the result in `~/.local/share/baander/loudness-cache.json`. The normalisation applies the target minus the measured
loudness, clamped like the web player, and unmeasured tracks play at 0 dB until the measurement finishes.

libmpv gives no access to its samples, so the client's own FFmpeg has the filter `baander_sound`
([its description](../../docker/ffmpeg/client/README.md)), which calls the functions in `sound_filter.cpp`. Each
playlist entry names it in its own `af`, with a number under which `EntrySound` holds the sound of that entry. A changed
sound reaches the running chain without mpv, which fades to it, and a track begins with its own sound. After a jump mpv
opens the filter anew. A track that follows without a gap goes on with the chain of the one before it.

With crossfade on, a second mpv handle starts the next track `crossfadeDuration` before the end, and both volumes ramp
down and up over the fade.

With every processing stage, normalisation and crossfade off, entries have no audio filter, and `MpvMusicPlayer` sets
`audio-exclusive=yes` on the configured output. Such an entry names an empty `af`, because mpv otherwise keeps a filter
that was written while an earlier entry played. When mpv has opened an entry, `MpvMusicPlayer` writes its `af` again if
the mode has changed since the entry was added. `outputMode` reports `bit-perfect` only while mpv's `audio-params` equal
its `audio-out-params`, the device reports the source rate, and mpv's volume is 100 with mute and replaygain off.
PipeWire exclusive output on the owner's desktop remains a box-spike item.

The loudness meter of `packages/baander-audio-core` comes with the client core, which builds it with its
exact-arithmetic flags (`-ffp-contract=off`, no associative-math options). The client decodes for it with the exported
FFmpeg libraries built from `docker/ffmpeg`.

`MusicEngine::audioSettings` holds the three layers that can be heard: the saved preferences, the EQ profile in use
over them, and an unsaved draft over both, so a reload of the saved preferences never replaces edits in progress.
`MusicEngine::audioAnalysis` measures the decoded signal while a display has called `watch()`. It gets the samples from
`baander_sound` before the sound chain changes them, and a filter graph of its own gives the peak level of 31
third-octave bands, the RMS levels of left, right, mid and side, and the EBU R128 momentary loudness. mpv's own filters
stay as they are, because mpv can lose a block of the music when they change while it plays. The bit-perfect path has no
analysis. `MusicEngine::audioOutputs` lists mpv's devices of the audio driver
in `AppOptions::audioDriver` (`pipewire` on Linux, `coreaudio` on macOS, `wasapi` on Windows), remembers the chosen
one per account, uses the system default while it is missing, and applies the profile that the account assigned to
that output of this device.

`MusicEngine::volume` and `VideoPlaybackEngine::volume` carry the box volume from 0 to 1, mapped to mpv's 0 to 100
volume scale; the server's `volume` control and the Now Playing and player controls all set the same engine seam.
The level persists across tracks, episodes and idle playback, and a level below 100 keeps the music engine off the
bit-perfect path because mpv scales samples in its software mixer.

`DiscMenuClient` is the client core's `DiscMenu` for QML. The core opens a disc title's menu session, follows its overlay revisions and presentation videos over the member's live socket with HTTP reads as fallback, serializes remote keys to the menu input route, says which title the disc starts, and releases the session on close. Downloaded presentation MP4s play through `VideoPlaybackEngine` in mpv; loop presentations set `loop-file=inf`, and mpv's end state reports completion so the menu can advance, skip to the last ready presentation, or hand off between menu videos and disc titles. `DiscMenuOverlay` draws the current overlay image above the film and routes arrows and OK to the menu while it is shown, using a transparent backdrop while a presentation or a title behind a pop-up is drawn by mpv. OK skips a presentation until the disc has a menu that takes the keys. Back from a disc title calls the disc root menu at the current position; Back while the menu is shown closes the session and leaves the player. A menu that fails offers the film itself, and one that fails under a title it has started leaves the title playing, with a notice.

`PlayerScreen` is the film player of the TV mode, after the design of the Android TV app. A film plays without anything over
it, except while it opens: then its title and the wait stand there. Left and Right seek by ten seconds, OK pauses, and each
key brings the title and one console at the lower edge. The controls go four seconds after the last key, but not while
the film is paused or waits, or while a list or the volume is open; Back takes them away before it leaves the film. *Skip intro*
and the countdown to the next episode stand above the console and work without it. While mpv's own window has the keyboard, the
same keys arrive as its messages, which name no release, so `SeekBar` seeks once they have rested for 0.4 seconds.
`AppController::playerFacts` has the series, the season, the number and the episodes beside the open one from the client core's
`ShownTitle`. `MpvVideoSurface` is as large as the screen and scaled down onto the canvas, so that a film without mpv's own window
has all pixels of the screen. The information line is no part of the film: the engine's `informationLine` has it for the technical
details in the settings.

`NowPlayingScreen` shows the song that plays: its cover, title, artist and album, the place in it, the controls, and below them the lyrics or the queue. What it shows and steers is the client core's `NowPlaying`, through `AppController`. The lyrics come from `core::LyricsModel`, which shows what the client core reads from `GET /api/songs/{publicId}/lyrics` for the member: the core parses synced LRC lines with the web synchronizer's default offset, and the page follows the line for the position; a song without synced lines shows its plain lyrics, and one without any leaves their room to the queue. While the lyrics of the next song load, the page stays as it is. OK on a song of the queue plays it, Space or the media play/pause keys toggle playback wherever focus is, and the volume keys, `+`, `-` and the mouse wheel over the speaker change the volume, which shows for a moment. Back leaves playback running. `AppWorkspace` gives each `NowPlayingPage` the same players and lyrics, so the page opens again as it was. The QML tests cover these scenarios with fakes, and `tst_now_playing_integration` drives the page with the real `MusicEngine` and `LyricsModel`.

The playback endpoint's `queue` command replaces the queue and cursor without restarting the current track: append,
insert, remove, reorder and clear update `PlaybackQueue`, remap the active index and rebuild `MusicEngine`'s prefetched
mpv playlist entries. Clearing keeps the current track running until the stop command arrives, and out-of-bounds
cursors or malformed queues are rejected without changing the queue.

### DPoP key storage

New member and desktop DPoP keys use the platform-native store when it is usable and fall back to OpenSSL
Ed25519 private-key files with mode `0600`. On Windows such a file belongs to the user and its access list names nobody
else, which goes for every `0600` file below. Linux prefers the TPM 2.0 ES256 backend when the `tpm2-tss` build
is present and its 40-proof signing probe fits the 500 ms budget; macOS uses `KeychainKeyStorage` with
`Security.framework` generic-password items under service `app.baander.dpop`, account equal to the key slot
id, `kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly` and `kSecAttrSynchronizable=false`, storing a PKCS#8
DER Ed25519 key; Windows uses `WinCredKeyStorage` with `CredWriteW`/`CredReadW`/`CredDeleteW` generic
credentials named `app.baander.dpop/<slot>` and persisted with `CRED_PERSIST_LOCAL_MACHINE`. All Ed25519
backends share one OpenSSL `EVP_DigestSign` `EdDSA` key implementation and DPoP proof builder. A locked login
Keychain (`errSecInteractionNotAllowed`) or a restricted Windows session where `CredWriteW` fails reports the
backend unavailable and leaves the file backend in use without crashing. Each member and desktop session
records its key's backend; `KeyStorage` loads existing keys from that recorded backend regardless of the
current probe.

`BAANDER_KEY_STORAGE=file` forces the 0600 file backend before probing TPM, Keychain or Credential Manager,
which keeps automated tests and headless runners off the developer's personal keychain; the platform test
`BAANDER_KEYCHAIN_SERVICE` and `WinCredKeyStorage`'s prefix argument isolate temporary service/target names.
The active backend name is reported consistently as `tpm2`, `macos-keychain`,
`windows-credential-manager` or `file` by `KeyStorage`, `DesktopAuthController` and `MemberSettingsModel`. In the TV mode
only the technical details in the settings name it. `tst_key_storage` covers Ed25519 DER/PEM round trips and DPoP proof verification,
native selection and fallback, the environment override, legacy backend-name aliases, and on macOS/Windows
the real Keychain or Credential Manager round trip, rotation and deletion with unique test slots.

When the box configuration at `$XDG_CONFIG_HOME/baander/box.conf` (usually `~/.config/baander/box.conf`;
`/var/lib/baander/.config/baander/box.conf` for the packaged TV box user) has no `server_url` (missing or invalid),
the TV shell opens its server setup screen instead of starting sign-in. The screen lists the servers that
`ServerDiscovery` finds in the network, and takes an address from the on-screen keyboard or a real one. Connecting writes
`server_url` atomically to the box configuration while preserving comments and unrelated keys, then starts device sign-in
without a restart. The settings and a picker without members lead to the same screen (`AppController::openServerSetup()`).
The members of another server stay on the device and are listed again with its address. The desktop shell keeps its own
address field on its authentication screen. The box configuration file accepts `refresh_rate_matching=off` (also
`false`, `no`, `0`) to turn refresh-rate switching off; it defaults on. `DisplayModeController` switches displays
within a 0.05 % relative match of the video frame rate, never changes the resolution, keeps the active mode when it
fits as well as the best, prefers the native 1x rate and accepts integer multiples such as `23.976 x 5 = 119.88`. It
switches while the picture fills a screen: always in TV mode, and in the desktop shell in full screen. It remembers
the mode before that per display and restores it when the film leaves full screen or is minimized, on stop and on
shutdown. Linux uses `KScreenDisplayModeController` with `kscreen-doctor`, macOS uses CoreGraphics
`CGDisplayCopyAllDisplayModes` and `CGDisplaySetDisplayMode` with a CoreVideo refresh-period fallback, and Windows
uses `EnumDisplaySettingsExW` and `ChangeDisplaySettingsExW` with the NTSC refresh mappings (`23` to `23.976`, `59` to
`59.94`, `119` to `119.88`). `main.cpp` passes the active window's screen identity (the kscreen output name, Win32
device name or CoreGraphics display id) so multi-monitor playback switches the right output. It also accepts
`cec_device` (default `/dev/cec0`) and `cec_physical_address` (default `1.0.0.0`) for the HDMI-CEC wake device and the
box's HDMI physical address. The settings of the TV mode have the refresh-rate matching
toggle; toggling applies to the running `VideoPlaybackEngine` immediately (switching or restoring the active video)
and saves the file atomically while preserving comments and unrelated keys, keeping 0600 or 0644 permissions.
`tst_box_config`, `tst_playback_engine` and `tst_app_controller` cover the write path, live toggle and controller
wiring.

The app id `app.baander` names the desktop file and is the Wayland app id of the app's windows. The display name is
Bånder. The application name `baander` names the data directory, `~/.local/share/baander`.

## Input and HDMI-CEC

`InputManager` in `src/input` normalizes keyboard, media-remote, CEC and gamepad keys into one set of arrows, OK,
Back, play/pause and media keys (play, pause, stop, next and previous), rewriting non-canonical keys such as
`Key_Select` and `Key_Back` and injecting gamepad presses as synthetic Qt key events to the focused QML window. SDL3
gamepads are polled on a worker thread without an SDL window; A, B and Start map to OK, Back and play/pause, and the
D-pad maps to the arrows. When SDL3 is not found at configure time the client builds without gamepad input and its
tests inject controller events through the source seam.

A wake request writes `<Image View On>` followed by `<Active Source>` carrying the configured physical address,
through `CEC_TRANSMIT` on a non-blocking descriptor. A missing or failing CEC device leaves the request unanswered
without throwing or blocking. `ui/qt/packaging/udev/99-baander-cec.rules` attaches Pulse-Eight USB adapters through
`baander-cec-inputattach@.service`, lets the `baander` user open `/dev/cec0`, and starts
`baander-cec-adapter.service`, which configures the adapter with `cec-ctl` through
`/usr/libexec/baander-cec-configure`.

The input tests cover key and gamepad mappings, synthetic key delivery to a focused QML item, CEC message order and
failure handling, and SDL3 startup and shutdown without a window, using simulated gamepad and CEC devices where no
hardware is present. A real USB HDMI-CEC adapter, the TV remote's arrows, OK, Back and play/pause over CEC, wake
delivery on a TV, and SDL3 gamepads on Wayland remain hardware checks for the box spike; if the adapter does not
deliver the remote as kernel key events, reading `CEC_RECEIVE` messages from `/dev/cec0` is the fallback.

## Application wiring

`AppController` in `src/app` owns the startup lifecycle and the seams between the core, playback and QML layers. When
the box has no configured server address it routes to `ServerSetupScreen` and waits; saving a valid address updates
the API clients and starts `DeviceFlow`. With no signed-in member it starts `DeviceFlow` and shows the sign-in screen; a
signed-in box without an active member shows the picker, and picking a member (with PIN entry when
needed) switches the active member and lands on the shell. The controller starts `MemberLiveSessions` for every signed-in member, gates their transfer prepares through
`SendArbitrator` and `WatchTogether` with the TV prompt and failure overlays, and binds the active member's catalog and
lyrics models to that member's client. `memberClient` has the names of the client core over the same client: a page of the
TV mode gives it to its `ClientRead`, `ClientWatch` and `ClientActions` as `client`. Each member gets another one, and in
desktop mode it is null. `mediaKinds` says for the rail which media that member has. The client core decides about
playback: `PlaybackCoordinator` which engine
plays and for whom, `PlaybackCommands` what a playback endpoint's commands do, `NowPlaying` what the player bar, the
now-playing screen and the system's media controls show, and `TitlePages` what the TV mode's movie and series pages have.
In desktop mode the members' endpoints answer a send as busy and only the desktop account's endpoint reaches the engines. `main.cpp`
creates `DesktopAuthController` and `DesktopClient`, exposes them as `desktopAuth` and `desktopClient`, and `Main.qml`
passes `DesktopAuthRoot` as the desktop window's auth component. `Main.qml` owns the
TV and desktop windows, binding `appController`, `uiModeController`, `playbackOverlay` and the desktop auth bridge
from the context; `AppRoot` and `AppWorkspace` in `Baander.Screens` route the TV screen seams, rail entries, player overlay,
prompts, settings and rail-PIN prompt. `SettingsRoot` holds the settings beside the rail: the PIN of the member who
listens, their sign-out, the server, the size of text and pictures, refresh-rate matching, the way to the desktop mode, and the technical details (server,
settings file, key storage, `lastInformationLine` of the last film and whether the music is bit-perfect), which no other
page of the TV mode shows. A forgotten PIN goes only when its member approves the device again on a phone
(`AppController::forgetPin()`). Closing either window shuts the live sessions down so every
member receives a close report, unless music goes on in the tray (see [System integration](#system-integration)).

## Desktop authentication

The desktop mode's first-party session lives in `src/desktop` and is driven through the context property
`desktopAuth` (a `DesktopAuthController`). When desktop auth signs in, `main.cpp`
passes its `ApiClient` to `AppController::setDesktopSession()`, so music and video delivery, lyrics and player
preferences use the desktop session whenever no TV box member API is active. `DesktopClient::imageSource()` turns the address
of a picture that needs the account into `image://desktop/<base64url>`; `DesktopImageProvider` fetches those covers, posters, stills
and portraits with the credentials of the account in view, `AppController::mediaApi()`, and caches decoded images. In the TV
mode that is the active member, and `ArtworkImage` shows them the same way. `DesktopAuthController` exposes the
signed-in profile as `authenticated`, `initializing`, `loading`, `user`/`profile` (`publicId`, `name`, `email`,
`roles`, `guest`, `hasPassword`, `emailVerified`/`emailVerifiedAt`, `totpEnabled`, `pendingEmail`,
`guestExpiresAt`, `isAdmin`, `isSuperAdmin`), `errorMessage`/`errorCode`/`errorReason`/`retryAfterSeconds`,
`notice`, `totpRequired` and `serverUrl`, plus registration, guest-setup, device-authorization and OAuth-consent
state properties. Its invokables are `initialize`, `login(email, password, totpCode, honeypot)`,
`registerUser(name, email, password)`, `checkRegistrationOpen`, `requestPasswordReset`, `resetPassword`,
`verifyEmail`, `resendVerificationEmail`, `guestSetupInspect`, `guestSetupPassword`, `logout`, `refreshProfile`,
`retry`, `setServerUrl`, `clearError`, `clearNotice`, `probeServer`, `verifyDeviceCode`,
`decideDeviceAuthorization`, `lookupAuthorization`, `decideAuthorization` and their reset helpers. State and
operation results are announced with `authenticatedChanged`, `initializingChanged`, `loadingChanged`,
`profileChanged`, `sessionChanged`, `serverUrlChanged`, `errorMessageChanged`, `noticeChanged`,
`operationFinished(operation, ok, message)`, `sessionExpired` and the page-specific changed signals.

The server address is stored under `serverUrl` in the shared
`QSettings(QSettings::IniFormat, QSettings::UserScope, "baander", "desktop")` file (`~/.config/baander/desktop.ini`
on Linux), beside the desktop foundation's `uiMode` key. Without a saved value it reads `BAANDER_SERVER_URL`, then
`server_url` from the box configuration at `$XDG_CONFIG_HOME/baander/box.conf` (or `BAANDER_BOX_CONFIG`). Addresses must be
`http` or `https` with no path, credentials, query or fragment; `setServerUrl` saves a new address. The
session of the previous server stays stored and unused until its address returns or someone signs in at the new
one; that sign-in ends it at its own server. While the server setup screen shows, `ServerDiscovery` broadcasts
`BAANDER_DISCOVER` on UDP port 41234 every second and gives the answers to the client core's `ServerAnnouncements`,
which decides which servers the list shows; choosing one fills the address field. A server answers once its
[deployment](../../deploy/preset/README.md#local-network-search) announces it. Qt's normal TLS verification and `SSL_CERT_FILE` trust, which the preview
setup uses, apply to the API client.

libmpv opens media addresses itself and checks no certificates by default, so `MpvPlayer` sets `tls-verify=yes`, and
`FfmpegLoudnessMeasurer` passes FFmpeg the same. FFmpeg brings an OpenSSL of its own, which looks for the trusted roots
in a folder of the computer that built it. `trusted_roots.cpp` therefore writes the system's roots, and those in
`SSL_CERT_FILE`, to `trusted-roots.pem` in the data directory before the first address is opened, and mpv reads them
through `tls-ca-file`. `tst_media_certificates` plays from local servers with a trusted certificate, an unknown one and
one for another host.

Signing in creates a fresh DPoP key (TPM when the startup probe finds a usable TPM, otherwise an OpenSSL Ed25519
file) and posts `/api/auth/login`; `totpCode` is sent when provided and the hidden honeypot field as `username`. A
`400 use_dpop_nonce` challenge is retried once with the challenge's `DPoP-Nonce`, and `AUTH_TOTP_REQUIRED` sets
`totpRequired` so the login screen reveals the code field. The token pair, full profile and current nonce are
written to a 0600 `session.json` in `QStandardPaths::AppDataLocation/desktop` beside the key files. Relaunch
restores the cached session immediately, then validates it with `GET /api/auth/me` using the saved nonce; a
network failure keeps the cached session and reports the connection error, while a rejected session clears the
local file and key. After a successful password reset, the current session is cleared as the server has revoked
its chain.

Access tokens refresh through the first-party `POST /api/auth/refresh` body `{refreshToken}` with a DPoP proof that
has no access token or `ath` claim. The refresh answers `400 use_dpop_nonce` until a nonce is included; the client
handles that retry through the same nonce handling as other requests, and concurrent expired or 401 requests wait
for one refresh. Rotated tokens and the response nonce are persisted; a 401 or OAuth rejection of the refresh clears
the session and key, while a transport failure or 503 leaves the session and fails only that request.

`logout` ends the local session at once and leaves the server's part to the client core's `PendingLogouts`. Each logout is a 0600
file in the `logouts` directory beside `session.json`, with the server address, the tokens and the reference to the
DPoP key, which stays in the key store until the file is removed. Delivery starts right away and again at every
start, through an `ApiClient` of its own for that address, so nothing of the entry reaches another server. An
expired access token is refreshed first, and the rotated tokens are saved before the logout goes out. The entry is
removed once the server confirms the logout or refuses the refresh, or when the key can no longer sign. After a
network failure or a 503 it stays and is sent again with a delay that grows to five minutes.

The QML module `Baander.Desktop.Auth` provides `AuthPage`, its own alert, button and link, and the screens
`LoginScreen`, `RegisterScreen`, `ForgotPasswordScreen`, `ResetPasswordScreen`, `VerifyEmailScreen`,
`GuestSetupScreen`, `OAuthConsentScreen`, `DeviceAuthorizationScreen`, `ServerSetupScreen` and
`VerificationGateScreen`. `DesktopAuthRoot`
is the embeddable auth gate: add `Baander.Desktop.Auth`, place `DesktopAuthRoot` in the shell (or set its `auth`
property to a controller), and call `openLogin()`, `openRegister()`, `openForgotPassword()`,
`openResetPassword(token)`, `openVerifyEmail(token)`, `openGuestSetup(token)`, `openDeviceAuthorization(code)`,
`openOAuthConsent(clientId, requestUri)` or `openServerSetup()`. Its `currentRoute` and `currentPage` properties
and `authenticated`/`continueRequested` signals let the shell show or hide the signed-in desktop surface. Without a
server address the gate shows the server setup; otherwise it shows login, registration, reset, verification,
guest password setup, consent and device screens. `openVerifyEmail` passes its token to the signed-in
verification screen, while `openGuestSetup` inspects that token and sets up the guest's password while signed out. The OAuth consent decision shows its validated return address
and opens it only from its button, never automatically.

A page opens with the focus in its first empty field, or on its main button when it has none. So does the next form of
a page that shows several: the page names the form in sight in `step`, which is empty while it only waits for an
answer. A page that asks for access starts on Deny, its `safeAnswer`. Return in any field submits the form, and nothing
more is sent until the answer is there. An error goes when another page opens.

The server refuses an account everything but its own profile until its email address is verified, so while
`awaitsVerification` is true the auth root shows `VerificationGateScreen` and the shell stays hidden. The gate sends
the link again, reads the profile again from "Check again" and whenever the window becomes active, and emits
`changeEmailRequested`, which `DesktopRoot` answers with the email dialog. Once the address is verified, the shell
reads the preferences, the sidebar and the open page again. Wire the objects before loading `DesktopAuthRoot`:

```cpp
engine.rootContext()->setContextProperty(QStringLiteral("desktopAuth"), &authController);
engine.rootContext()->setContextProperty(QStringLiteral("desktopClient"), &desktopClient);
engine.rootContext()->setContextProperty(QStringLiteral("desktopLive"), &desktopLive);
```

Pages read and act through `desktopClient`, which has the client core's operations and states by name:
`ClientRead` and `ClientActions` take it as their `client`.

Platform WebAuthn passkeys have no Qt implementation in this client: passkey sign-in and guest passkey setup
are not called, and the screens show the password paths with a note that passkeys require the web app in a
browser. An account with only a passkey must use the web app. Saved tokens are protected by the 0600 session file
permissions, not by an OS keychain; the TPM protects only a TPM-backed DPoP key, not the token file. The same holds
for the tokens of a queued logout. A server that is unreachable at logout keeps the session until the client runs
again and reaches it, or until the session is revoked elsewhere or expires.

The rules of signing in are in the [client core](../../packages/baander-client-core/README.md), whose own tests
cover them. The Qt tests cover what the client adds, with a local HTTP server and a QML auth stub:

- `tst_desktop_server_config`: the server URL's defaults and persistence.
- `tst_desktop_auth`: the controller's property, state and operation names, the private files, a restored session and the
  check of a server's address.
- `tst_desktop_auth_qml`: the state transitions of the auth screens.
- `tst_desktop_pending_logouts`: a logout without a network, the address it is sent to and the file permissions.

## Build and test

Install the Qt 6.12 development packages, OpenSSL development headers (3.2 or newer for the `ARGON2ID` KDF
used by member PINs), CMake, Ninja, a C++26 compiler and Node.js.
On openSUSE Tumbleweed (`layer-shell-qt6-devel` is optional; without it the overlay runs as a plain window):

```sh
zypper install git-core cmake ninja gcc-c++ nodejs-default libopenssl-devel tpm2-0-tss-devel qt6-base-devel qt6-declarative-devel qt6-declarative-imports qt6-quickcontrols2-devel qt6-quicktest-devel qt6-test-devel qt6-websockets-devel SDL3-devel
```

Books need Qt WebEngine as well: `qt6-webenginequick-devel`, `qt6-webengine-imports`, `qt6-webchannel-devel` and
`qt6-webchannel-imports`. Without them CMake says so and leaves the browser view for books out, and an open book says what is
missing. `-DBAANDER_QT_REQUIRE_BOOKS=ON` makes that an error, as CI and the release builds have it.

CMake enables the TPM 2.0 key store when `pkg-config` finds `tss2-esys` and `tss2-tctildr`; install `tpm2-0-tss-devel` to
build it. Without those libraries the client builds the file key backend and reports the TPM as unavailable. On
macOS CMake links `Security.framework` and `CoreFoundation` for the Keychain backend; on Windows it links
`Advapi32` and `Crypt32` for Credential Manager. CMake enables the SDL3 gamepad backend when `pkg-config` finds `sdl3`;
install `SDL3-devel` to build it. The Windows media controls need the C++/WinRT headers (`mingw-w64-ucrt-x86_64-cppwinrt`
in MSYS2); without them, or on Linux without Qt D-Bus, the client builds without media controls. Without SDL3 the client builds with keyboard, media-remote and CEC input, and the
gamepad tests use the injectable source seam; `-DBAANDER_QT_REQUIRE_GAMEPADS=ON` makes that an error, as the packages have it.

From the repository root:

```sh
cmake -S ui/qt -B ui/qt/build -G Ninja
cmake --build ui/qt/build
ctest --test-dir ui/qt/build --output-on-failure
```

`ctest` runs every test on Qt's offscreen platform, so the tests open no window. Qt Tests live under `tests/` in a
directory per layer, such as `tests/core`, and Qt Quick Tests in `tests/qml`.

A Qt Quick Test that reads a layout before the frame that computes it fails now and then on a busy machine. Run the
tests with `QT_QPA_UPDATE_IDLE_TIME=100`, which holds every frame back by 100 ms, to make it fail each time.

That platform draws with Qt's software renderer, which does not clip an icon that lies wholly outside a list, and
leaves the corners of pictures square. The app always draws with OpenGL, which does both. So take pictures of a page
under Xvfb with `QT_QPA_PLATFORM=xcb` and `LIBGL_ALWAYS_SOFTWARE=1`.

A QML `TestCase` is an invisible item. A page created inside it is invisible too: its `visible` bindings read
false, and a check that something is hidden passes for the wrong reason. Give the page the window's
`contentItem` as its parent, `testCase.Window.window.contentItem`.

### Preview-server integration tests

`tst_preview_integration` runs the client's sign-in, DPoP requests, live sockets, catalog
screens and sends against an isolated preview server. It skips unless
`BAANDER_QT_PREVIEW_URL` names the preview origin from `make preview-url`; the
persistent `https://baander.test` host and non-preview origins are refused. The test
signs in `user@baander.test` and `admin@baander.test` through the device flow, so it
adds sign-in chains and device registrations to the preview database and needs the
seeded development credentials.

Trust the preview certificate with the host's mkcert CA instead of disabling
verification, and give a container host networking to reach the preview subdomain:

```sh
BAANDER_QT_PREVIEW_URL="$(make preview-url)" \
SSL_CERT_FILE="${XDG_STATE_HOME:-$HOME/.local/state}/baander/development/host-setup/ca/rootCA.pem" \
QT_QPA_PLATFORM=offscreen ctest --test-dir ui/qt/build -R tst_preview --output-on-failure
```

Without `BAANDER_QT_PREVIEW_URL` the tests skip, so CI needs no running preview. The
search test looks for an album that the preview has and for one that it has not, and
reads the rows of films and episodes to go on with. The device records remain on the
preview. `tst_preview_names` checks the names that the music pages read.

The send tests use the two signed-in accounts and their registered TV endpoints. A
member's temporary browser endpoint loads a visible song through the session API and
transfers it to that member's TV endpoint, driving a prompt decline, a busy refusal, an
accepted send that switches members, or a watching-together group send. The TV endpoint
answers through a local test playback adapter rather than mpv or audio output, and the
tests close their temporary browser endpoints. A preview without a visible song skips
these send tests.

`tst_preview_desktop` signs two installations of the desktop client in as `user@baander.test`. One renames a
playlist and the other must hear of it, and also of a song that `admin@baander.test` renames and protects. It then
plays a film and a song through mpv without a picture or sound, checks the position and the play that the server
recorded, moves a song from one installation to the other and back, has the member follow a party that the
administrator hosts, and downloads the film and verifies its checksum.
It plays that file signed out and expects the film to be marked as watched after the next sign-in. It also gives the
film a poster and prepares a converted download with every audio and subtitle track. No screen is open: the client has
to fetch the finished file by itself, and the file must hold the poster, the title, the tracks and the chapters. The
preview needs `transcode.enabled` for that. The test removes its playlist, downloads, device, position and poster and
restores the song's title again. The film tests skip unless the preview has this film:

```sh
make exec cmd="sh ui/qt/tests/preview/make-check-film.sh /storage/media/qt-check"
make exec cmd="php bin/console app:e2e:ingest-video /storage/media/qt-check QtCheck qt-check"
make exec cmd="php bin/console app:library:member:grant user@baander.test qt-check"
```

`tst_preview_names` asks the preview for the client core's states by name and checks the members that a screen shows
of each answer; a state without rows is skipped. It also makes changes and takes them back: a user, a guest, an OAuth
client, the theme, the sidebar, an API connection, a sound profile with a device, favorites, watched marks and a movie
collection. With `BAANDER_QT_SHOW_ANSWERS=1` it prints the first row of each answer.

`ui/qt/build` is the build directory. Git ignores it, and the Docker build context leaves out all of `ui/qt`.

## FFmpeg and libmpv

When `BAANDER_QT_MEDIA_PREFIX` points at a built prefix, the `playback` target links libmpv 0.42.0
and the loudness worker links the shared FFmpeg 8.1 libraries from the same prefix. The exported
prefix contains `bin/`, `include/`, `lib/` (with `lib/pkgconfig/`) and
`share/baander-qt-media/provenance.txt`: shared FFmpeg libraries, libplacebo, `libbac.a` and its
`include/bac` headers and `bac.pc`, `include/mpv/client.h`, and `ffmpeg`/`ffprobe` binaries. The
Docker export also builds the `mpv` command-line binary; native macOS/Windows builds use
`-Dcplayer=false` and ship the shared library only.

The client prefix is strictly LGPLv2.1+ and Apache-2.0 compatible. Its FFmpeg 8.1 is built with
libbac (Apache-2.0), libplacebo (LGPL-2.1+), OpenSSL, Vulkan and the LGPL decoders, demuxers,
protocols and filters the client needs, plus the platform hardware acceleration. libplacebo is
built with Vulkan and `vk-proc-addr` enabled, so libmpv's `gpu-next` output resolves
`vkGetInstanceProcAddr` from the Vulkan loader; the loader (`libvulkan1`) is part of the runtime
package list. The client configuration never enables GPL or non-free FFmpeg options or components:
`--enable-gpl`, `--enable-nonfree`, `libfdk_aac`, libx264, libx265, libxvid, libvidstab,
libdvdnav and libdvdread are excluded. libmpv is built with `-Dgpl=false`. The server worker's
`ffmpeg-final` GPL/non-free FFmpeg build for server-side transcoding is separate and unchanged.

### Linux Docker prefix

The `qt-media-pic-deps` stage builds from `ffmpeg-prepared` before the server FFmpeg worker stage,
rebuilds the PIC libraries the shared prefix needs (without fdk-aac or xvidcore), and
`qt-media-export` applies the repository's FFmpeg patches, configures the explicit LGPL
configuration into `/opt/baander/qt-media`, and builds libmpv against it. Build and export for
local development:

```sh
bash ui/qt/cmake/build-qt-media.sh --prefix /path/to/qt-media
bash docker/ffmpeg/qt-media-check.sh --prefix /path/to/qt-media
```

`build-qt-media.sh` builds the `qt-media-dist` stage with `docker buildx`, extracts the prefix, and
stamps it with the hashes of the Dockerfile, scripts, patches and `packages/baander-audio-core`; a
matching prefix is reused. The exported shared libraries carry `$ORIGIN` rpaths and the binaries
`$ORIGIN/../lib`. The system runtime packages FFmpeg and libmpv load are listed with Debian and
openSUSE Tumbleweed package names in `docker/ffmpeg/qt-media-runtime-packages.txt` for packaging
and the Qt CI Tumbleweed package list.

### Native macOS, Windows and Linux prefix

`docker/ffmpeg/build-qt-media-native.py` builds the same prefix layout natively with Python 3
standard-library code. It builds Bånder Audio Core as a static PIC archive with exact
floating-point flags (`-ffp-contract=off` on Clang/GCC, `/fp:precise` on MSVC), libplacebo with
Vulkan/Shaderc, FFmpeg 8.1 shared libraries with `--enable-libbac --enable-libplacebo
--enable-openssl` and no GPL/non-free flags, and libmpv 0.42.0 with `-Dgpl=false -Dlibmpv=true
-Dcplayer=false -Dlibplacebo=enabled -Dvulkan=enabled`. macOS adds VideoToolbox, AudioToolbox and
`--install-name-dir=@rpath`, and rewrites install names to `@rpath`/`@loader_path`, copying
non-system dylib dependencies into `lib/`; Windows adds
D3D11VA/DXVA2/Vulkan, copies `.lib` import libraries into `lib/`, and copies the required runtime
DLLs beside the prefix libraries into `bin/` (and beside `baander.exe`/tests through CMake's DLL
deployment helper). The script records target OS, architecture, toolchain versions, source-tree
and archive hashes and the LGPLv2.1+/Apache-2.0 license manifest in `provenance.txt`; a matching
`native-stamp` skips rebuilds unless `--force` or changed inputs require them.

```sh
python3 docker/ffmpeg/build-qt-media-native.py --prefix /path/to/qt-media --arch arm64 --jobs 8
python3 docker/ffmpeg/build-qt-media-native.py --prefix /path/to/qt-media --arch x86_64
python3 docker/ffmpeg/qt-media-check.py --prefix /path/to/qt-media
```

On macOS install the Python 3, CMake, Ninja, Meson, pkgconf, nasm, git, libass, OpenSSL 3, shaderc,
Vulkan headers, Vulkan loader and MoltenVK runtime dependencies (for example `brew install cmake ninja meson pkgconf nasm
git libass openssl@3 shaderc spirv-cross vulkan-headers vulkan-loader molten-vk`). Homebrew makes no builds for Intel Macs
any more; there use [MacPorts](https://www.macports.org/install.php) (`sudo port install libass openssl3 shaderc
spirv-cross vulkan-loader vulkan-headers ninja meson nasm pkgconf`). The script takes MacPorts' libraries wherever `port`
is installed. What it builds runs on macOS 15.0 and later, and the check refuses a library that needs a later one. On Windows run the script from an MSYS2
environment (UCRT64 or CLANG64/LLVM-MinGW; a compatible MSVC setup needs the same MSYS2 shell and
pkg-config tools) with CMake, Ninja, Meson, pkgconf, nasm, git, make, libass, OpenSSL, shaderc, Vulkan
headers and loader installed, for example `pacman -S --needed base-devel git make mingw-w64-ucrt-x86_64-toolchain
mingw-w64-ucrt-x86_64-cmake mingw-w64-ucrt-x86_64-ninja mingw-w64-ucrt-x86_64-meson
mingw-w64-ucrt-x86_64-pkgconf mingw-w64-ucrt-x86_64-nasm mingw-w64-ucrt-x86_64-libass mingw-w64-ucrt-x86_64-openssl
mingw-w64-ucrt-x86_64-shaderc mingw-w64-ucrt-x86_64-spirv-cross mingw-w64-ucrt-x86_64-vulkan-headers
mingw-w64-ucrt-x86_64-vulkan-loader`. Enable the relevant toolchain's Qt 6.12 packages for the
smoke CMake configure/build.

### Verification and CMake

`docker/ffmpeg/qt-media-check.py` is the cross-platform checker; `qt-media-check.sh` is its POSIX
wrapper. It checks required files and shared libraries, `ffmpeg -buildconf` for `libbac`,
`libplacebo`, OpenSSL, platform accelerations and the absence of `--enable-gpl`, `--enable-nonfree`
and `libfdk_aac` (and the other GPL-only components and linked libraries), required
codecs/decoders/filters/protocols,
`libbac` encode and `baander_sound` probes, libmpv loading and features, platform linkage (`ldd` on Linux,
`otool -L`/install names on macOS, PE import resolution on Windows) with no missing or absolute
build-tree paths, and the provenance/license manifest. The CMake integration resolves `libmpv` and
the shared FFmpeg libraries from `BAANDER_QT_MEDIA_PREFIX` on all three platforms: Linux uses
`.so` libraries and `$ORIGIN` rpaths, macOS uses `.dylib` with `@loader_path/../lib` build/install
rpaths and `MACOSX_RPATH`, and Windows uses `.lib` import libraries plus `bin/*.dll` deployment
alongside executables and tests.

Pass the prefix to CMake; without one the client still builds and runs its tests without libmpv:

```sh
cmake -S ui/qt -B ui/qt/build -G Ninja -DBAANDER_QT_MEDIA_PREFIX=/path/to/qt-media
cmake --build ui/qt/build
```

`BAANDER_QT_REQUIRE_MPV=ON` makes a missing libmpv prefix a configure error on every platform. The
`qt-media` and `qt-media-check` CMake targets run the native builder (macOS/Windows) or Docker
export (Linux) and the checker; without a prefix, `qt-media` builds into `ui/qt/build/qt-media`.
`tst_mpv_link` checks libmpv's configuration and `tst_qt_media_link` links libmpv, shared FFmpeg and
libbac together. The music engine links the exported shared FFmpeg libraries under the same prefix
for loudness measurement and the sound chain, and builds Bånder Audio Core's loudness meter and limiter
from `packages/baander-audio-core` with encoder, decoder, tools and its test suite disabled. The playback
tests cover the music engine with fakes and with real mpv output, including PCM capture for gapless
boundaries and a comparison of mpv's samples with those of the core's sound chain; the box steps
for PipeWire exclusive output remain unverified until box qualification.

`.github/workflows/qt-packages.yaml` builds this prefix on GitHub's Windows machine and on its Macs with an Apple and an
Intel chip, keeps it in a cache by `docker/ffmpeg/**` and `packages/baander-audio-core/**`, runs `qt-media-check.py` and
builds the client with its tests against it.

## Box qualification

`ui/qt/tools/qualify` builds `baander-qualify` (at
`ui/qt/build/tools/qualify/baander-qualify`) beside the client. It links `core` and
`playback` and, when the pinned media prefix is present, the exported FFmpeg libraries from `docker/ffmpeg` for
the libav decoder capability probe; without the media prefix it still builds and reports
the libmpv and decoder checks as skipped. The tool probes HDR10 output at cold boot,
after resume and across a 23.976 Hz switch back to 60 Hz through `kscreen-doctor` and the
compositor capabilities (a failure names the observed KWin output state), HEVC 10-bit
and AV1 hardware decoding through libav/mpv playback for a configurable window (60 s by
default, with a small embedded clip per codec and a dropped-frame allowance of one frame
per 30 s), AC-3/E-AC-3/DTS-HD/TrueHD passthrough through mpv's `audio-spdif` on an HDMI
or DisplayPort device, bit-perfect output at 44.1 and 96 kHz through `MusicEngine`'s
output mode and mpv's `audio-out-params`, HDMI-CEC keys and wake through an injectable
`CecProbe` seam (absent `/dev/cec*` skips and the input layer owns the probe), a gamepad
through SDL3, TPM 2.0 presence, access and 40-proof signing latency through `KeyStorage`
(absent TPM skips), and the kiosk boot session. Every probe reports PASS, FAIL or SKIP
with a human-readable name, detail and reason instead of crashing when hardware is
absent.

Run `baander-qualify` for the full-screen TV screen, `--json` for the JSON report shape
(`tool`, `schemaVersion`, `status`, `summary`, `checks`), `--no-window` for PASS/FAIL/SKIP
lines, `--window-seconds N` for the decode window, `--fixture PATH` or `--sample` to
format a recorded result without probes. Exit status is 0 when no check failed (skips
allowed), 1 when a check failed and 2 for usage or fixture errors. The
[TV box operator guide](../../docs-book/part-1-operator-guide/tv-box/README.md) covers
setup and reading the results on the box. `tst_qualify` exercises every probe outcome
with injected probes and fixtures, including a simulated desktop that skips only CEC and
TPM and an HDR failure naming the KWin output state; `tst_qualify_qml` renders the screen
offscreen with recorded results. Real HDR10/KWin, TPM, CEC, gamepad, passthrough,
bit-perfect and box-session hardware were not exercised in the repository build.

## Theme

`Baander.Theme` and `Baander.DesktopTheme` are generated by `ui/design-tokens`, which also generates the web theme.
After a token change, run `node build.mjs` in `ui/design-tokens` and commit both `build/qml/Theme.qml` and
`build/qml/DesktopTheme.qml` with the tokens. `node build.mjs --check` fails when either file is stale.

The singleton carries the web app's default theme, the dark mood with the violet accent, on a 1920 × 1080 canvas. The
TV values live in `ui/design-tokens/tokens/tv/scale.json`:

| Value | Setting | Reason |
|---|---|---|
| `scale` | 2 | Doubles the web's type, spacing and radius tokens. Body text becomes 30 px, which on a 55-inch 1080p panel seen from 3 m spans about the visual angle of the web's 15 px body text on a 96 dpi monitor seen from 60 cm. |
| `minimumTextSize` | 24 px | The web's 12 px text floor, doubled. No TV role is smaller, so the web's 11 px dense size has no TV counterpart. |
| `safeAreaInset` | 5% | The margin of the Android app on a TV, which keeps content clear of overscan. |
| `window.margin` | 64 px and 54 px | The margins of this client at the sides and at the top and bottom. A computer's picture reaches the edge of its screen, so they only have to give the pages air, and the one at the top the way back for a mouse. |
| `window.sizes` | 1.6, 1.3333 and 1 | How much larger than 1920 × 1080 the canvas is in the sizes Small, Normal and Large. The reckoning for `scale` holds for Large. |
| `focusRing` | 4 px wide, 4 px offset | The web's 2 px focus outline at a 2 px offset, doubled. |
| `focusScale` | 1.08 | The scale step that pairs with the ring colour, so focus never shows by colour alone. A focused wide tile, ring included, grows 29 px into the 32 px gap and does not reach its neighbour. |
| `tileWidth` | 240 px | One grid column. Posters are 240 × 360 (2:3) and squares 240 × 240, with 128 px below them for the name. A wide tile spans two columns and the gap between them, 512 × 288 (16:9). Six columns fill 1600 px of the 1728 px safe width. |

The tile gap (32 px), the row gap (64 px) and the list row height (96 px) are the web's grid gap, section gap and
standard list row, doubled.

`Baander.DesktopTheme` carries the same semantic colours at the web's scale: the default `color` group is the dark
mood with the violet accent, `moodPalettes` holds the dark, warm, cool and balanced palettes with the violet accent,
and `accent` holds the accent palette. `text` roles keep the CSS pixel sizes (15 px body, 24 px title, 40 px hero,
11 px dense floor), `space` and `radius` are the web pixel values (4–64 px and 6–26 px), `duration` is in
milliseconds, and `focus` is the 2 px ring with a 2 px offset. `font` keeps Geist and Geist Mono with the 400–700
weight tokens (`weightRegular`, `weightMedium`, `weightSemiBold`, `weightBold`), every `TextRole` records `mono` for
the timecode and mono-sm roles, and `layout` provides the default 1440 × 900 window, 800 × 480 minimum, 224 px
sidebar (56 px collapsed), 360 px context panel and 92 px now-playing bar.

`DesktopAppearance` says which mood and accent the client shows, and `Main.qml` applies them. It keeps those of the
account in `desktop.ini`, so the sign-in page and the first moments after a start have them too, and it reads the light
or dark setting of the system from Qt. The client core has the rule (`settings/appearance.h`): the theme follows the
system when the switch "Follow the system" is on, and without a choice on this device while the account's mood is
"dark", which the server also answers for an account that never chose one.

Each desktop window has a `DesktopPalette`, from which Qt Quick Controls takes the colours of the scroll bars.
`DesktopTextField` and `DesktopTextArea` open a `DesktopTextMenu` in place of Qt's own menu.

`Baander.DesktopTheme` follows the accessibility settings that Qt reads from the desktop. With `reducedMotion` every
`duration` is 0, `DesktopSkeleton` holds still and `DesktopSpinner` fades instead of turning. With `highContrast` each
mood draws its muted text, borders and field outlines nearer to the text color. `textScale` is the text size chosen in
the settings, from 1 to 1.3: the `text` roles scale with it, and `scaled(size)` gives the size of a box around text,
such as a row's height or the width of a time. A fixed size of such a box goes through `scaled`; pictures, icon buttons and
panels keep theirs. The font resolution of the desktop needs no code here, since Qt enlarges the whole window by it.

### Typography

The Qt client follows the typography rules in `ui/DESIGN.md`. Both `TypeText` (`Baander.Components`, TV) and
`DesktopText` (`Baander.Desktop.Components`, desktop) bind each `Text` to the resolved values from
`Baander.Typography`: a generated `TextRole` contributes size, weight, tracking (already scaled from em to pixels
by the generator), capitalization and the UI or mono family, and the typography engine resolves the script rules
to a pixel line box. The line box stays the CSS line-height (the role multiplier applied to the resolved font
size) in Qt's `FixedHeight` mode; Qt's `ProportionalHeight` multiplies the font's natural line box instead, about a
third taller, which made labels overflow rows sized from the web tokens. The mono roles (`timecode` and `monoSm`)
select Geist Mono and enable the OpenType `tnum` feature so digits keep their width; a primitive's `mono: true`
applies the mono family and `tnum` while keeping its role's size and weight, and `fontWeight` overrides semantic
emphasis within 400–700. Components use the theme's weight tokens for the button, badge and active-row weights
instead of literal values.

The client bundles ten OFL variable fonts under `ui/qt/fonts/` as WOFF2 resources under `:/baander/fonts/`: Geist,
Geist Mono, Noto Sans, Noto Sans Mono, Noto Sans Thai, Noto Sans Myanmar, Noto Sans SC, Noto Sans TC, Noto Sans JP
and Noto Sans KR. The client needs no host font installation. `BundledFonts` in `ui/qt/src/typography/fonts.cpp`
registers them with `QFontDatabase`: Geist at once, the small scripts before QML loads, and the four East Asian fonts
when a text or an input has a character that only they have, or from the start on when an earlier start has shown one.
FreeType unpacks each font on a thread of its own, because Qt would unpack a WOFF2 file on the main thread for every
weight and size, which takes up to 150 ms each time. `Typography.eastAsianSigns` lists the characters beside the letters
that only the East Asian fonts have; it has to follow when a font is replaced. The fonts come from the Google Fonts
repository and were compressed with fonttools and brotli: Geist is 69,760 bytes, Geist Mono 71,124, Noto Sans
889,484, Noto Sans Mono 734,432, Noto Sans Thai 107,932, Noto Sans Myanmar 358,928, Noto Sans SC 7,782,072, Noto Sans
TC 5,424,160, Noto Sans JP 4,350,080 and Noto Sans KR 3,908,716. The OFL texts are in
`ui/qt/fonts/licenses/Geist-OFL.txt` and `ui/qt/fonts/licenses/Noto-OFL.txt`; the RPM installs them under
`/usr/share/licenses/baander-tv/`.

`Baander.Typography` (`ui/qt/qml/typography/Typography.qml`) is the typography engine shared by both text
primitives. It detects Thai, Burmese, Hangul, kana, Han and Cyrillic from code points because the QML engine has
no Unicode property-escape regexes. Any Thai, Burmese, Hangul or CJK character sets tracking to zero for the whole
element; line height takes the larger of the role's line height and the script minimum (CJK and Korean 1.6, Thai
1.8, Burmese 2.0) and returns it both as the CSS multiplier and as `lineHeightPx` for `Text.FixedHeight`;
wholly Burmese text, apart from digits, spaces and punctuation, adds 2 px to the role size; Latin text keeps the
role's tracking, size and line height. It also resolves the family: kana text selects Noto Sans JP and Hangul
text selects Noto Sans KR so those glyphs do not fall through the default Chinese order; Chinese Han-only text
and Latin text keep the UI family. Inputs and text areas use the shared input rule: role size and
weight, Geist (or Geist Mono for a mono role), zero tracking and line height 2, exposed as `inputRules` and
`inputLineHeight` on the input primitives. Qt Quick `TextInput` and `TextEdit` have no `lineHeight` property; the
single-line field heights cover a line-height-2 box while multi-line line spacing follows the font's metrics.

Both text primitives default to a single line with right elision, clip at their own item bounds, and centre their
line box vertically; containers size themselves from `implicitHeight` and long single-line labels elide instead of
painting past their parent. `DesktopText` accepts `fit: "wrap"` for word-wrapped labels that take their height
from the wrapped lines, with optional `maxLines` for a bounded multi-line label, while `fit: "elide"` keeps the
single-line default. Fixed heights on text primitives and explicit heights on wrapped `DesktopText` blocks are
rejected by the typography and layout audits.

QML's `font.family` accepts one family name, not an ordered fallback list. Every non-kana, non-Hangul text item
keeps Geist first, so Latin, Latin Extended, Vietnamese and Cyrillic stay in Geist, and Qt's font fallback reaches
the bundled Noto faces for the other scripts. Chinese, Japanese and Korean Han-only strings cannot be told apart
without language metadata, so they share the default Noto Sans SC-first Han order; kana and Hangul select their
own bundled face. The bundled set includes all four CJK faces.

`ui/qt/scripts/check-typography.mjs` fails on literal `font.family`, `font.pixelSize`, `font.weight`,
`font.letterSpacing`, `font.capitalization`, `lineHeight` and raw `Qt.font()` calls in QML outside the typography
primitives, the shared typography helper and the icon glyph allowlist, and rejects weights outside 400–700. It runs as
the `tst_typography_audit` CTest and its self-test as `tst_typography_audit_self`; run it directly with
`node ui/qt/scripts/check-typography.mjs` across the whole QML tree, including the desktop screens and shell.
`tst_fonts` verifies the resource families load and resolve variable weights 400–700, and `tst_typography.qml`
covers roles, script rules, inputs, mono overrides and tabular numerals.

### Layout and color audit

Desktop screens use `DesktopTheme` tokens for every color and `DesktopIcon.tone` for semantic icon roles
(`default`, `muted`, `accent`, `success`, `warning`, `danger`, `info`, `onPrimary`, `onDestructive`,
`onSecondary`, `onHighlight`, `popover`). Raw hex, named colors and numeric `Qt.rgba`/`Qt.hsla` literals are rejected;
compositing derives alpha from a token's components (`Qt.rgba(DesktopTheme.color.x.r, ..., alpha)`). `DesktopMenu`,
`DesktopTooltip` and `DesktopComboBox` clamp their popups to the window content item, and `DesktopTabs` goes on
in another row when its words exceed the width. Filter bars and headers wrap with `Flow` or layouts instead of
fixed-width rows, and cards size from their text so multiple caption lines stay visible at the smallest width of 800 px.

`ui/qt/scripts/check-layout-colors.mjs` fails on raw desktop QML color literals and explicit heights on wrapped
`DesktopText`; it runs as `tst_layout_color_audit` and its self-test as `tst_layout_color_audit_self`. Run it
directly with `node ui/qt/scripts/check-layout-colors.mjs`. `tst_desktop_layout_audit.qml` covers text
containment, music header wrapping, cover-card caption heights, menu/submenu/tooltip clamping at window corners,
disabled and danger entries of a menu, and WCAG contrast of every semantic foreground/background pair across all four
moods and eight accents.

## TV mode

The TV mode has the design of the Android app on a TV ([`ui/DESIGN.md`](../DESIGN.md#tv)).

### The canvas

Pages are laid out on a canvas that `Main.qml` scales to the window. It has 1920 by 1080 pixels in the size Large, 2560
by 1440 in Normal and 3072 by 1728 in Small, whatever the resolution of the screen, and a screen of another shape makes
it wider or higher. `UiModeStore::tvSize` keeps the size that somebody chose in the settings of the TV mode. Without a
choice it is Normal, and Large in the session of a TV box, which is watched from across the room.

Nothing in a page reads the size of the window, and a page fills what it is given: the tiles of a `MediaGrid` are about as
wide as their kind is and reach from one margin to the other, and the picture of a detail page follows the height of the page.
`TvCanvas.factor` says how much larger than laid out everything is drawn; `ArtworkImage` asks for pictures of that size,
and the film's surface renders as many pixels as the screen has.

The window fills the screen. Under Wayland it is a layer surface where the compositor has them, which a window can only
become before it is shown for the first time, so `main.cpp` holds it back (`tvWindowHeld`) until `PlaybackOverlay::attach()`
has prepared it.

### The frame

`AppShell` has the `Rail` and the open page beside it. The rail shows a kind of media only when the member has something
of it (`AppController::mediaKinds`), "Now playing" while something plays, and marks the open entry. When
there is nothing of the open kind any more, the first kind that is there opens, and an entry that goes hands its focus on.
"Who's listening" opens the picker over the whole screen. "Now playing" opens over the page that is open, whichever
section it is in, so that Back leads there. Back leads through the pages to the open entry; Left from the first element
of a page leads there too, unless the key is held. `BackControl` is the way back for a mouse, in the margin above the
page while the pointer moves.

`AppRoot` decides who has the focus. `topLayer` is what lies on top: a PIN, a question, the film, or the page of the
route. `focusTopLayer()` gives it the focus, and a layer that comes to light again has it where it was before. Nothing
below takes it: a `NavigationStack` that is disabled opens its pages without it. An item that is hidden keeps the focus
in Qt, so `AppRoot` also looks for a focus that nobody can use and moves it on. `tst_tv_focus` walks through the pages
with random keys, also while phones send something, and fails where no visible control has the focus;
`BAANDER_WALK_SEED` and `BAANDER_WALKS` make other and longer walks.

### Tiles, rows and grids

`MediaTile` is a picture with the name below it. `TileSize` has the sizes of its kinds:

| Kind | Shows |
|---|---|
| `square` | the cover of an album, a song or a playlist, or the photo of an artist |
| `poster` | the poster of a film or a series, the cover of a book |
| `wide` | the still of a film or an episode in Continue watching and Up next, as high as a cover beside it |
| `station` | a radio station, with its name beside the picture (`StationTile`) |

`ArtworkImage` draws the picture over a coloured tile. Where there is no picture and where it fails, the tile shows the
initial of the name or the item's `icon`. The four covers of a playlist make a square. `GET /api/artists/` names no
photos, so an artist has a photo only on their own page. An item's `cropY` says which part of a picture shows that is too
high for its place, and `progress` draws how much of it has been seen or heard.

A title takes two lines where it needs them. `NameLetters` has the core's two rules for letters (`base/text.h`): the
initial of a name, and the letter under which the strip beside a grid has it. That letter counts without its marks, as in
the order of the server's lists, so Århus is under A.

`MediaRow`, `MediaGrid` and `FocusList` move the focus and scroll by themselves, so that the focused item is in view with
its ring. A row runs on beyond the safe area to the edge of the screen. With other contents, such as a queue that changed
on another device, the three keep the focused item, which `SameItem` finds by its id. When that has gone, they keep the
place, or go to the last item of a list that has become shorter. A `MediaRow` that can get another list gets its `listId`
before that. Only the items near the window exist: two more tiles on each side of a row, one more row above and below a
grid, and four more rows in a list. An item that scrolls away cancels its picture.

`Focusable` grows with the focus and draws `FocusRing` around itself. A row that is as wide as its list sets
`grows: false`, because the list would cut its sides.

`Motion.move` is the length of every transition, 0 where the system asks for less motion. A view that scrolls is at its
end at once, so that the item which gets the focus exists; `Glide` then moves its drawing there. Tests that measure
places set `Motion.reduced`.

### Start pages, films and series

`StartPage` is every start page: the title with its `ways` to the whole library, and `rows` of tiles, each with an `id`, a
`title`, a `shape` (a kind of `TileSize`) and `items`. The ways stand at the right of the title, or below it where they do
not fit. A row that is read again keeps its place and the focus. A read that failed is said once, above the rows that are
there. Without rows the page shows `ListState`: that it loads, why it cannot be read, or whom to ask for a library.

The core's `TitlePages` reads the pages for films and series for the member who watches. It decides which rows a start
page has and in which order, gives a film to go on with its backdrop and its progress from the list of all films, and says
which episode a series goes on with. The server leaves a series with an episode in progress out of those to watch next, so
the core asks for both. When a video closes, `AppController` waits until the server has the last report and has
`TitlePages` read again what watching changes; until the answers come, the pages stay as they are.

`MovieDetailScreen` and `SeriesDetailScreen` share `TitlePicture` (the poster, or the backdrop, or the initial) and
`PlayActions` (Play, or Resume and Start over, or why the title cannot play). `TabRow` has the seasons of a series and the
tab "About" with the whole text and the cast.

`tst_grid_and_row.qml` covers the kinds of tiles with, without and with a failing picture, that focus moves nothing else,
which tiles exist while a row or a grid scrolls, and that other contents keep the place. `tst_panel_and_shell.qml` covers
the rail, the frame and the ways back. `tst_start_page.qml` covers the start page, and `tst_movies_and_tv.qml` the pages for
films and series, at the widths that screens of 4:3, 16:9 and 21:9 leave beside the rail.

### Music pages

The music pages read the client core's names for the member who listens, as the desktop's pages do for their account:
`LibraryRoot` gives each of them `AppController.memberClient` as the `client` of its `ClientRead`s. So a page is read
again when the server tells of a change, and it is there as it was when Back leads to it. `WholeRead` reads a list part
by part to its end, for the grids with their letters and the rows of tiles. The lists of songs read more when the focus
comes near the end of what is there. When a part cannot be read, `ReadOn` says so below the list and has a button that
asks for it again. `TvMusicPlayer` plays what a page names through `music.tracks`, which draws the
order of a shuffled queue, reads the songs of an artist beyond those that the page shows and leaves out what is gone.

`MusicPage` is rows of tiles with a list of songs below them, which scroll with the focus as one page: the favorites, the
part of an artist's page beside the picture, and with songs or names alone the lists of songs and genres. `SongList` is
that list, and also the queue. `ReadState` stands in the place of a page that is loading, has failed or has nothing.

`tst_music_pages.qml` covers these pages over a `ScriptedClient`: lists of more than one part, the focus while they grow
or change, what each page plays, and that the focused control is whole on an artist's page on three shapes of screen.
`tst_app_integration` opens a grid at a local HTTP server and checks which covers it asks for, and with whose credentials.

### Radio, podcasts and audiobooks in the TV mode

The three share `listeningStack` in `AppWorkspace`. They read and change what the names of the client core that begin with
`radio.`, `podcasts.` and `audiobooks.` give them, over `AppController.memberClient`.

| Page | Shows |
|---|---|
| `RadioHomeScreen` | the starred stations, and those of each chosen country, of which it reads the next part when the focus comes near the end |
| `RadioCountriesScreen` | the countries to choose, beside a keyboard that filters them |
| `PodcastsHomeScreen`, `AudiobooksHomeScreen` | Continue listening, what is new, and shows or series and authors |
| `SpokenGridScreen` | all books, authors, series or shows, or the books of one author or series |
| `PodcastScreen` | a show with the order of its episodes, and these under their seasons |
| `AudiobookScreen` | a book with its marks and its chapters |
| `NowPlayingPage` | `SpokenNowPlayingScreen` for a book, an episode or a station, and `NowPlayingScreen` for a song |

Every member has Radio in the rail, because the stations come from the internet. Podcasts and Audiobooks are there for a
member who has a library of them.

A page starts a book or an episode through `SpokenStart`, which calls `spoken.start`. Once that has answered, Now playing
opens over the page; a refusal stands on the page as text. A press on a station plays it and leaves the page open, so that
the next one is a press away.

An episode whose file the server has yet to get opens Now playing too. `SpokenNowPlayingScreen` shows `getting` of the
state `spoken` there: how far the file is, or why it did not come, with "Try again" in place of Play. Back ends the wait with
the page. The TV mode has no way to subscribe to a podcast, and the empty start page says where there is one.

The place bar of `SpokenNowPlayingScreen` spans the chapter, and the time in the whole book stands below it. Chapters,
speeds and the sleep timer open below its buttons. Where they do not fit there, the text and the buttons move up while the
focus is among them. Back closes them before it leaves the page. On `NowPlayingPage` Backspace does the same as Back.

A member's session declares that it plays `spoken` items (`playbackCapabilities()`), so a phone can send a book to the TV
mode. The client core declares the Android TV app without it.

`tst_tv_listening.qml` drives the pages with the keys of a remote over the client core and a scripted server.
`tst_app_controller` starts a book for a member and checks whose place the server hears, and that nothing of that member
is left for the next one.

## Desktop mode

### Keyboard and screen readers

Every action of the desktop has to work from the keyboard with visible focus, and every control has to tell a screen
reader its name, role and state. The shared controls carry most of that:

- A control takes its name from its `text`, `label` or `tooltip`. A slider, and a switch, combo box or field without one
  of those, needs `accessibleName`: a label beside it names it on screen only. `valueText` gives a slider's value in
  words, such as a time. Qt hides the name of a password field, so the shared fields give its label as the description.
- A button that binds `checked` sets `twoState: true`, so that a reader also hears that it is off.
- A popup is a `DesktopPopup` with an `accessibleName`, because Qt's `Popup` has no property for a name.
- An item of its own that takes the focus sets `Accessible.role`, a name and `Accessible.onPressAction`, holds a
  `DesktopFocusRing`, and asks `DesktopKeys` which keys count: `presses(event)` for Return, Enter and Space, which
  leaves out the repeats of a key that went down on another control, `opensMenu(event)` for the Menu key and
  Shift+F10, and `rowFor(event, current, count)` for Up, Down, Home and End in a list.
- A list whose rows are chosen with the arrow keys is one Tab stop, and its current row holds the focus, so a reader
  hears the row.
- A grid, a list or a row of controls declares an `ArrowGroup`, which makes it one Tab stop: the arrow keys go to the
  nearest control in it, Home and End to the first and the last, and Tab leaves it and comes back to the control that
  had the focus last. A control that uses an arrow key itself, such as a slider, keeps it. A form keeps its Tab stops.
  When the focused control goes with its row, the group focuses the one nearest to its place, also after a dialog that
  was open meanwhile, and when none is left, the Tab stop before the group. A control that hides passes the focus to the
  one before it in its row. A `ListView` whose rows do not all hold a control also sets `keyNavigationEnabled: false`.
  Around a `DesktopCardGrid` the group also names the Flickable in `page`, so that the keys reach the cards that do not
  exist yet.
- The ring shows after a key and not after a click. `InputMode` tells which came last, and `DesktopKeys.showsFocus(item)`
  adds that `item` has the focus itself, not a button in it. A control that shows its focus in another way asks the same.
- Qt Quick gives a reader no table cells. A table is a list to it, and each row names its values in the order of the
  columns, with the names of the columns where the values do not speak for themselves: "Name: Radio Jazz, Country:
  Sweden", as `DesktopTable` does. A header that sorts says the order.
- A button that every row repeats names its row in `Accessible.name`, such as "Rename Kitchen", because a reader hears
  the button without the row.
- `DesktopScrollArea`, `DesktopListView` and `DesktopTabs` scroll to the control that Tab reaches. `FocusReveal` does
  that for another Flickable.
- A layer over the page that is no popup holds a `TabFence`, which keeps Tab inside it. The fence works only while the
  focus is in the layer, so the layer takes the focus when it opens and gives it back when it closes.
- `DesktopRouteView` names each page from the `title` of its route, and the page takes the focus when it opens.
- Up, Down, Page Up, Page Down, Home and End scroll the list or area around the focused control, or the page when
  nothing in it has the focus. The shell and `DesktopPopup` pass their keys to `DesktopKeys.scrolls(event, scope)`;
  another layer over the page does the same. An area without controls, such as a long text, sets `readable`, a role
  and a name, which makes it a Tab stop with a ring that the arrow keys scroll.
- A popup opens with the focus in its first control, unless its content has taken it. In a `DesktopDialog` that is the
  first control of the content, or the button that goes on; a dialog with `danger` starts on Cancel unless its content
  begins with a field. A field that only shows something, such as a new secret, does not get it. Return in a text
  field accepts the dialog while its main button is enabled; a dialog whose fields search sets `returnAccepts: false`.
  Escape closes the dialog from every field. A click outside closes only a dialog without content, or one whose
  content nobody fills in and that sets `holdsInput: false`, so nobody loses what they typed. A `DesktopPopup` that
  holds a form does the same, and stays open while it is saving.
- Tab leaves a `DesktopTextArea`, and letters typed in a `DesktopComboBox` go to the next option that begins with them.
- The titles of pages, sections, cards, panels and dialogs set `heading: true`, by which a reader moves through the
  page; `DesktopCard`, `DesktopPanel` and `DesktopDialog` do so for theirs. The names of the items in a list do not.
- A button that folds out a part of the page sets `Accessible.expandable` and `Accessible.expanded`.
- A row of buttons of which one is chosen is an `ArrowGroup` whose buttons are `twoState`. Where a label above it says
  what they choose, the row has the role `Accessible.Grouping` and takes the label as its name.
- A form on a page takes Return in a one-line field as a dialog does. A button that opens one gives its first field
  the focus; Escape closes the form, and `DesktopKeys.closeForm(form, opener, close)` gives the focus back to the
  button. `DesktopKeys.leave(item, target)` does that for a card or a button that hides by itself.
- What appears without taking the focus is announced. An error beside a form, a list or a control is a
  `DesktopErrorText`, which speaks when it appears or changes; `failed: false` turns it into an ordinary line. For
  other text `DesktopAnnouncement` speaks `text` while `item` is in sight, at once or, with `urgent: false`, after
  what is being read. Fields, `DesktopErrorState`, `OpsNotice`, the alerts of the sign-in pages, toasts, quick search
  and the film player do so already. A text that counts down is spoken once: `spokenText` of the alert stays the same.

`ui/qt/scripts/check-accessible-names.mjs` fails on a control without a name, on `checked` without `twoState`, on a
Tab stop without a role, on a raw `Popup` and on a `DesktopText` in the error colour. It runs as
`tst_accessible_names_audit` and its self-test as `tst_accessible_names_audit_self`. `tst_desktop_accessibility.qml`
reads the shared controls through Qt's accessibility interface, `tst_desktop_forms.qml` works in dialogs, forms and
long pages by key, `tst_desktop_page_forms.qml` in the popups and forms of the pages, and `tst_desktop_shell.qml`
walks through every page with Tab and fails on a stop without a name or role.

### Object literals

Qt 6.12.1 compiles bindings and functions with typed signatures to C++, and that code loses a member that is written
by a fixed name into a local object literal: after `const q = {a: 1}; q.b = 2;` it still holds `{a: 1}`, without a
warning. A test that loads the page from its source passes. Name the member in the literal, or use
`Object.assign({a: 1}, {b: 2})`. `ui/qt/scripts/check-object-literals.mjs` fails on such a write; it runs as
`tst_object_literal_audit` and its self-test as `tst_object_literal_audit_self`.

### Mode selection and live switching

`UiModeStore` (`src/app`) owns the `mode` property (`desktop` or `tv`) and a `QSettings` instance in
`QSettings(QSettings::IniFormat, QSettings::UserScope, "baander", "desktop")` key `uiMode`. A normal desktop
session defaults to `desktop`; a TV box session whose environment has `BAANDER_TV_KIOSK=1` or
`XDG_SESSION_DESKTOP=baander-tv` defaults to `tv`. A persisted `uiMode` beats the environment default, and an
explicit `--mode tv` or `--mode desktop` overrides both for that start without being written to disk. The QML
context property `uiModeController` exposes `mode`, `desktop`, `tv`, `setMode()`, `switchToDesktop()`,
`switchToTv()` and `toggleMode()`; `setMode()` and the switch methods persist the chosen value.

`Main.qml` owns three `Window` objects. The content of a mode is made when that mode is used first, and kept from then
on. `tvWindow` hosts `AppRoot` and is attached to the `PlaybackOverlay`, `desktopWindow` hosts `DesktopRoot` as a
resizable window with its own frameless title bar and system resize grips on Linux and Windows (macOS keeps the native
frame and traffic lights), and `desktopPlayerWindow` is a transparent top-layer window that holds the player's controls
above mpv's own window.
A film opens in `desktopWindow`: the one `DesktopVideoPlayerOverlay` lies in `desktopPlayerPlace`, below the title bar
and above `DesktopRoot`, which is disabled with its shortcuts until the player closes. The full-screen button, F and
the menu's "Full Screen" emit `fullscreenRequested`, and `Main.qml` flips `playerFullscreen`. With LayerShellQt, mpv
then moves to its own window and the overlay's `parent` to `desktopPlayerWindow`, which takes the geometry of the
screen; `desktopWindow` stays below at its size. Elsewhere `desktopWindow` itself becomes `FullScreen`, and goes back
to its earlier visibility when the player leaves full screen or closes. The `desktop` property of `uiModeController`
toggles the shell windows' `visible` state in place, so the `AppController`, member store, live sockets, queues, engines
and desktop route history stay alive.

Closing either shell window ends the client through `handleClosing()`, unless the music goes on in the tray (see
[System integration](#system-integration)). `handleClosing()` calls `AppController::shutdown()` once and waits for
`shutdownFinished`. The server keeps a film's encoded session until the client ends it, so `Main.qml` also waits while
the engine is `releasing`, and quits the process after five seconds whatever is still open. `SIGTERM` and
`SIGINT` take the same way: `TerminationSignals` turns the first of each into the "Quit" of `ApplicationMenu`. A second
one ends the process at once. `QCoreApplication::quit()` on its own asks no window, so it stops nothing first.
macOS uses it for "Quit" in the Dock and at the end of a session: `SystemQuit` holds that request back, triggers the
same "Quit" and lets the request pass once playback has ended.

"Switch to TV Mode" is in the menu of the title bar, in macOS's View menu, in Settings and on `Ctrl+Shift+M`. All of
them call `DesktopShell.switchToTv()`, which asks the first time and says how to come back; `UiModeStore` remembers
on the device that somebody went on. The settings of the TV mode have "Switch to desktop mode", and so do its server
setup, its sign-in screen and, while nobody listens, its picker. On a TV box (`UiModeStore::isTvBox()`) the picker does
not offer it, and the sign-in screen only when the server is unreachable, sign-in failed or a different account
approved the request. While it waits for a phone, Cancel has the focus, so OK on the remote does not leave the TV mode.

### System integration

`SystemIntegration` (`src/app`) connects the player to the operating system through `src/platform`:

- **Media controls.** `NowPlaying` describes what the now-playing bar controls, a remote destination included, and
  `createMediaControls()` shows it to the system: over MPRIS (`org.mpris.MediaPlayer2.baander`) on Linux,
  `SystemMediaTransportControls` on Windows and `MPNowPlayingInfoCenter` on macOS. Radio and disc menus offer no seek,
  and neither does a party whose host has not given this member control (`PlaybackAuthority::hasControl()`). Of a book
  with chapters they show the chapter, with its length and the place in it, and the rate. A panel on Linux can also set
  the rate, and a skip that it asks for goes past the ends of the chapter.
- **Menus.** `ApplicationMenu` holds the commands once. The tray, the menu button of the title bar and, on macOS, the
  menu bar show them, and `Main.qml` carries out those that concern the window. The tray exists in desktop mode only.
  Its "Show/Hide" does not hide the window during video, which would play on out of view. The Edit menu of macOS
  sends the key of each command to the active window, so in a text field it does what the keyboard does.
- **Closing the window.** While a song or a station plays on this device, closing the desktop window hides it and the
  music goes on. The client then stays in the tray, also after the queue has ended. This needs a tray that shows the
  icon (`TrayController::isShown()`) and the setting "Keep playing when the window is closed". Without them, and while a
  film is open, closing the window ends the client. The first time on a device, a system notification explains it.
  "Quit" and `Ctrl+Q` always end the client. A film that moves here from another device brings the window back.
- **System notifications.** While the desktop window is not the active one, new notifications of the account also appear
  as system notifications, unless "Show notifications on the desktop" is off. The client core finds them
  (`notifications.arrived`) and makes one message of those that came together. A click on it opens the window with the
  notifications. `TrayController::showMessage()` shows the message and reports a click with its `purpose`. With D-Bus it
  calls `org.freedesktop.Notifications` itself, because the tray icon of Plasma 6.8 reports no click, and passes on the
  activation token that lets the window come to the front. Elsewhere it uses `QSystemTrayIcon`.
- **Single instance.** The first process holds `app.baander.lock` and listens on `app.baander.socket` in the user's
  runtime directory (on Windows and macOS in the local data directory). A later start asks it to show its window and
  exits with 0, or with 1 when it gets no answer within 10 seconds. Only the compositor's activation token crosses the
  socket, never an argument. A TV box session skips the check.
- **Links.** The packages register `baander://`. A link shows the window and does nothing else: every argument beside
  one is ignored.
- **Display sleep.** The display stays on while a video plays or loads on this computer.

`tst_now_playing`, `tst_application_menu`, `tst_window_buttons` and `tst_single_instance` run everywhere the client
builds, the last one on Linux only. `tst_mpris_controls` and `tst_system_integration` need a session bus, so CTest starts
them through `dbus-run-session` and leaves them out where that cannot run.

### Desktop shell, routes and screens

`DesktopRoot` (`Baander.Desktop.Shell`) is the auth gate. It reads the `desktopAuth` context property
(when `desktopAuth.authenticated === true` it shows `DesktopShell`) and otherwise loads `authComponent`.
`Main.qml` supplies `DesktopAuthRoot` from `Baander.Desktop.Auth` as that component, so the desktop window shows
the signed-out server setup and authentication screens until sign-in succeeds. `DesktopRoot` reads `isAdmin`,
`isSuperAdmin` or `roles`/`memberRoles` from the auth object to show the Admin footer link and the super-admin
entries; the shell itself holds no credentials.

`Main.qml` places `DesktopTitleBar` above `DesktopRoot`, so the title bar spans the window in both signed-out
auth screens and the shell; it hides in full screen, letting `DesktopRoot` fill the screen. Dragging the empty bar
moves the window through the compositor, double-clicking toggles maximize, and the minimize,
maximize/restore and close buttons have the web title bar's colors, with a sign and a tooltip each. The buttons are on
the right. In KDE they take the sides and the order that `windowButtons()` (`src/platform`) reads from `kwinrc` when the
client starts, and a button that KWin does not show is left out. A right click on the bar, or `Alt+Space` where the
desktop does not take that key, opens the window menu with Restore or Maximize, Minimize, Move, Full screen and Close.
Move waits for a press anywhere in the window, because a Wayland compositor moves a window only while a button is down.
`Ctrl+W` closes the window, or the player while a film is open. `DesktopResizeHandles` adds six-pixel edge and
twelve-pixel corner grips around the window that call the compositor's system resize; both
components fall back to the containing window when no `targetWindow` is set. `DesktopShell` lays out the sidebar,
the routed content area, the collapsible context panel and the bottom now-playing bar; F11 and the now-playing
button toggle full screen through the window's `FullScreen` visibility. The sidebar has the Bånder cassette logo, a search field with its leading search icon, the
media-type switcher, the navigation sections per media type, and a footer of one row with Settings, Admin when
allowed, and the bell. The core gives the links of the footer (`sidebar.pinned`) and what the navigation shows of the
saved sections (`sidebar.shown`); `ui/DESIGN.md` says what has its place where. The switcher shows the types of
`library.mediaTypes`: music, movies and TV, and podcasts, audiobooks and Reading when the member has a library of them.
The server has no libraries of concerts yet, so the switcher leaves those out. `Ctrl` with a number opens a media type.
The numbers are those of the web app (`DesktopShortcuts.mediaNumbers`), and a media type keeps its number when another
one comes, so they do not follow the order of the switcher. The sidebar collapses to a 56 px icon rail, which keeps every entry: the links become icons whose names
show on hover and on keyboard focus. Under `/admin` the sidebar switches to the Admin menu (Overview, Library,
Security, Media, Radio and Analytics, plus Parties, Logs, Spans and Settings for super admins) with a Back to app link
back to the active media root and the bell; the search field, media switcher and app footer links are hidden there.
Television also lists the member's TV libraries, each a link to its shows, before the section "Yours" with the party
rooms and the downloads. Below the sections `DesktopRecentItems` lists the five items of the media type that were
played
last and follows the live `activity` family; the server keeps recents for music and movies only. Podcasts, audiobooks and
Reading have their own places for what was begun, so the list is not there. When the saved
sidebar configuration cannot be read, a notice above the default sections says why. Search and
`DesktopRouter.searchPath()` navigate to `/search?q=...&scope=<media>`.

The context panel has Now Playing, Queue, Details and Lyrics tabs. `DesktopQueueView` plays, removes and clears
entries and moves one by dragging its handle, or with Up and Down while the handle has focus; every edit goes to
`MusicEngine`. `DesktopLyricsView` uses the shared `LyricsModel` (loading, error with retry, empty/instrumental,
plain text or synced lines). Clicking a synced line seeks to it, and the active line stays centred until the user
scrolls, for four seconds after the last scroll. `DesktopDetailsView` shows the album, artist, song or movie that was
selected last, and the playing track while nothing is selected. `DesktopSelection.select(kind, publicId)` selects one
and opens the tab, as the "Get Info" menu entry and a click on a movie's poster do; `DesktopSelection.follow(kind,
publicId)` leaves the panel as it is, as opening an item's page does.
`DesktopSelection.shows(kind, publicId, place)` tells whether the tab holds an item. The movie and music cards and list
rows mark that item with an accent on their left edge. When a click chose it, only the card or row that was clicked is
marked, by its `place` on the page, also where others show the same item. The title of a movie, album or artist, or
Return or Space, opens its page. An administrator edits an album, artist or song in the same tab; see [Metadata editing](#metadata-editing).

Several songs of a list are selected in its `MusicSongSelection`, which the rows take as their `selection` and
`MusicSelectionBar` shows from the second song on. The C++ `DesktopRowSelection` in it knows the rows by a key of their
items, so a list that is read again keeps them. A row offers every key to the selection first, so Shift+Up and
Shift+Down change the volume only outside these lists. `MusicSongActions` plays, queues and adds the songs, marks them as
favorites and removes them from a playlist, with a toast that offers Undo; it is a singleton, because its toasts also
come after the page has gone. `MusicItemArea` starts a drag with the mouse, while a finger scrolls. `DesktopSongDrag`
holds what is dragged, and `DesktopDragLabel` carries it over the `DropArea`s with the key `songs`: those of
`DesktopSongDropPanel`, which lies over the sidebar for as long, of `DesktopQueueView`, which comes to the front when the
pointer reaches the context panel, and of the playlist that the songs come from. `DesktopDropTracker` finds the gap
between two rows and scrolls the list at its edges. `DesktopSelection.bar` is the bar in sight: toasts stand above it,
and in a narrow window the panel closes for it.
Dragging the panel's left edge, or Left and Right with the focus on it, sets its width between 240 and 600 px, which
`DesktopSettings` keeps. A window is narrow below 1100 px (`layout.narrowWidth`), or proportionally more with larger
text. In it the panel closes, and opening it lays it over the page without changing the saved layout; the sidebar
becomes the icon rail, and opening it there lasts until the window is wide again. In a low window the rail
drops its logo, and in the lowest ones its search button too, so that the navigation keeps its room. Escape closes the panel while it has focus or covers the page. Below 960 px, again
more with larger text, the now-playing bar leaves out the queue and lyrics buttons, and the button for the panel
stands for them.
The now-playing bar binds artwork, title, artist, transport, shuffle, repeat, progress, volume, mute, queue, lyrics,
context-panel and fullscreen controls to the shared `AppController` playback objects through `DesktopPlaybackState`.
It shows "Reconnecting…" in place of the position while the engine recovers a track, and the engine's error in place
of the artist. `DesktopPlaybackState.track` is what plays, a song or a radio station; a station has `isRadio` and
`stationId`. For a station the bar shows its country and genres, its state and a Stop button, and turns off shuffle,
previous, next and repeat. For a book or an episode it has a transport of its own (`DesktopSpokenTransport`), a display
with a slider over the chapter (`DesktopSpokenDisplay`), and speed, chapters and the sleep timer in place of the lyrics
(`DesktopSpokenTools`), which stand in one menu below 860 px and between 960 and 1060 px. The bar watches `spoken` of the
client core for them and calls the operations that begin with `spoken.`; `AppController::addSpokenNames()` adds these names to
`DesktopClient`, because the players belong to the controller. `ui/DESIGN.md` describes the bar under "Books and episodes".
While the server gets the file of an episode, the bar shows `getting` of that state in place of the slider: the sentence
with the percentage, and "Cancel". When the file does not come, it says why, with "Try again" and a button that puts the
message away. A screen reader hears the sentence once, without the percentage.
`DesktopToastOverlay` shows dismissible toasts in the bottom right corner, above the now-playing bar. An error stays
until it is closed; no other message pushes it out, only a ninth error. The others leave after four seconds, or eight
with a button, but wait while the pointer or the focus is on one of them. F6 reaches the toasts, Escape closes the
focused one, and the last one gives the focus back to where it came from. Pages, menus and helpers raise one through the
`DesktopToasts` singleton, which `DesktopShell` hosts: `refused(answer)` shows why an operation of the client core
failed, and `success(text)`, `error(text)` and `show(text, kind)` show a text of the client. While the video player is
open they appear above it, in the top right corner of `DesktopToasts.layer`.

`DesktopShortcuts` holds the keyboard shortcuts, with the web client's keys except for the volume: it has Ctrl+Up and
Ctrl+Down, because Up and Down scroll the page. `DesktopShortcutsOverlay` lists them (`?` or `F1`). The shell runs a
plain key when nothing with focus has accepted it and no text field has focus, so a focused button keeps Space. The
chords in the shell's `Shortcut` items (`Ctrl+K`, `Ctrl+F`, `Ctrl+B`, `Ctrl+J`, `Ctrl+,`, `Alt+Left`, `Alt+Right`, `F1`,
`F6`, `F11`, `Ctrl+Shift+L`, `Ctrl+Shift+M`) also work in text fields. A new shortcut is one entry in
`DesktopShortcuts.groups`, whose order decides which one runs. Over an open issue or book the overlay lists
`groupsOver(page)`: what the keys do there first, without the entries that are marked with `rests` because their key has
another use there or none. `F6` and `Shift+F6` go round the page, the panel, the player bar, the toasts and the sidebar,
and each gives the focus back to the control that had it last. The side buttons of a mouse go back and forward. `Ctrl+K`
opens `DesktopSpotlight`, the quick search over artists, albums and songs, and over podcasts, audiobooks, magazines,
newspapers and comics for a member who has some: it reads `search.music`, `search.podcasts`, `search.audiobooks` and
`search.reading` 200 ms after the last keystroke. An artist or album opens in the Details tab, a song plays with the
other results as the queue, and all else opens its page.

`DesktopMenu` also opens `submenu` entries beside the main list; a menu taller than the window scrolls and shows an
arrow where more entries are. `DesktopItemContextMenu` is the shared
right-click menu for music track rows and album/artist cover cards, which hold it in a `MusicItemMenu` that makes it on
first use: song entries cover Play, Play Next,
Play Last, Go to Song/Album/Artist, the Add to Playlist submenu with Choose Playlist, Add to Queue, Favorites,
Lyrics and Get Info; album entries cover Play All, Shuffle All, Play Next/Last, Go to Artist, the playlist
submenu, Favorites and Get Info; artist entries cover Play/Shuffle All Songs, Favorites and Get Info. An
administrator also gets Edit Metadata, and Find Duplicates on an album, which opens the Duplicates tab for that album.
Copy Title puts the name of the song, album or artist on the clipboard. The menus of movies, episodes and series have
the same entry; playlists and the series cards open a `DesktopCopyMenu`, which has nothing else.
`MusicLyricsDialog` reads cached lyrics and renders synced lines, with timestamps the user can hide, or plain text. An
administrator can fetch missing lyrics from LRCLIB, or search it (`MusicLyricsSearch`) and apply a result; when the song
is the playing one, the dialog also reloads the shared `LyricsModel`.
`MusicEngine::insertAfterCurrent()`, `insertIntoQueue()` and `addToQueue()` update the live queue without restarting playback.
Movie cards and list rows, Continue Watching and Up Next cards, the featured movie, episode rows and the movie and
episode pages open `DesktopVideoMenu` on right-click as well as the More button. That menu serves one movie or
episode (`kind`, `item`, and `videoId` for a chosen version): play or resume, start over, details, party entries, watched,
downloads, the title for the clipboard, the owner's `extraEntries`, and for a movie Favorites and collections. An owner
places it once and calls `openAt(source, x, y)`; its `isWatched`, `favorite` and `busy` also drive the buttons of the
detail pages, and `loadFavorite(done)` lets a live read keep the shown favorite when it fails. The party entries come
from `DesktopPartyActions`: Start a jam/watch party, room submenu and Add to party when following a matching
party; a guest gets Add to party only. Starting one while in another party asks first.
`MusicListHeader` drives the browse list columns with sortable headers and a right-click column visibility checklist
rendered by `MusicListRow`; Ctrl+Left and Ctrl+Right move the focused column, and Shift+Left and Shift+Right resize it.
`DesktopWatchedMenu` opens on right-click for the series header and season tabs, and `DesktopTabs` forwards per-tab right-clicks through `tabContextRequested`. `MusicColumnBrowser` follows the web ColumnBrowserView: three
equal columns with an All row at the top of each, 32 px rows, album cover thumbnails and right-aligned
secondary labels, a splitter above the songs section that drags or moves with Up and Down, and the fixed Songs header with the web
# / Title / Artist / Album / Time table columns.

`DesktopRouter` (`qml/desktop/shell/DesktopRouter.qml`) holds `route` (path plus query), `path`, parsed `query`,
`history`/`historyIndex`, `canGoBack`/`canGoForward`, `mediaMode`, and `navigate()`, `replace()`, `back()`,
`forward()`, `switchMedia()` and `searchPath()`. `mediaMode` follows the first path segment when it is a media
type and otherwise keeps its value, matching the web shell. The router starts at `/music`.
A new path replaces the page, so a page keeps what Back and Forward should find again with its history entry:
`remember(name, value)` stores a value, `recall(name)` reads it, and `leaving` is emitted before the route changes,
while the page still has its items. `DesktopPageScrollArea` uses them to restore the scroll position and the focused
card of the movie, TV and search pages once `ready` says their data is loaded; a card takes part by naming itself in
`positionKey`. It also scrolls a card into view when Tab moves the focus to one outside it.
`DesktopBackLink` leads from a title to the list at its `path`. When the title was opened from that list, also by way of
the list's other pages, it returns to the list with its search and page through `back(steps)`, which leaves the title in
the history for Forward; a director's profile leads back to the directors.

Routes and screens meet in `DesktopRouteView` (`qml/desktop/screens/DesktopRouteView.qml`). Its `routes` list maps
patterns such as `/music`, `/music/albums`, `/music/albums/:publicId`, `/music/artists`, `/movies`,
`/movies/:publicId`, `/tv`, `/tv/series/:publicId`, `/search`, `/settings`, `/equalizer`, `/admin`,
`/admin/library`, party routes and the rest of the web route tree to one QML file under
`qml/desktop/screens/`. Static segments win over `:param` segments by specificity, query strings stay in
`router.query`, and unmatched paths load `NotFoundPage.qml`. A page is a root
`Item`/`FocusScope` with `controller`, `params`, `route` properties (the shell also passes `router`), and an
optional `focusInitial()` function. A screen that also has a `selfNavigating` property follows `router.query` itself: it
stays loaded while only the query changes, so sorting a list keeps the filters the member has not applied yet.

### Auth seam

The desktop authentication layer supplies `DesktopAuthController` and its QML screens. `DesktopRoot` accepts the context
property `desktopAuth` (any object with `authenticated`, optionally `isAdmin`/`isSuperAdmin`) and `authComponent`
(`Component`) for the signed-out flow; `Main.qml` wires `DesktopAuthRoot` as that component. The loaded auth
component inherits the engine context properties, including `desktopAuth`, `desktopClient` and `appController`. When
`authenticated` changes to true, the shell replaces the auth screen; logging out or an unauthenticated startup swaps
back without touching the shell's controller or playback state.

### Desktop components

`Baander.Desktop.Components` (`qml/desktop/components`) provides the web-like kit on Qt Quick Controls Basic and
plain Qt Quick items. All items use `Baander.DesktopTheme` tokens and expose `objectName` for tests and screen
composition:

Icons use the web client's Lucide outline set: `qml/desktop/components/LucideIcons.qml` is generated by
`node ui/qt/scripts/generate-lucide-icons.mjs` from the installed `lucide-react` package (v1.88.0) and maps the
desktop concept keys to Lucide 24x24 SVG paths; `DesktopIcon` draws them as stroked `QtQuick.Shapes` paths in the
requested color and size, keeping tabular numerals and stroke weight consistent with the web icons. The generated
table and the generator are checked in, with the ISC license in `ui/qt/icons/Lucide-LICENSE.txt`. Buttons, fields,
comboboxes, menus, badges and the now-playing bar follow the web primitives' metrics: 32 px default controls,
10 px horizontal padding, 60 ms ease-out hover transitions, 0.5 disabled opacity, 16 px background rings, 6 px
context-menu radius and a recessed muted centre well in the footer. The sidebar brand and the taskbar icon use
`ui/qt/icons/app.baander.svg`. Tooltips render in a window-level layer owned by `DesktopShell`, so labels over the
collapsed sidebar are not clipped, hovering does not dim the rest of the window, and opening a label creates no
separate popup surface over the fullscreen shell.

| Component | API |
|---|---|
| `DesktopButton` | `text`, `variant` (`primary`, `secondary`, `ghost`, `outline`, `destructive`, `link`), `size` (`sm`, `md`, `lg`, `iconSm`, `icon`, `iconLg`, `iconXs`), `iconName`, `iconOnly`, `swatch` (a disc of this color in the place of the icon), `alignment`, `checkable`/`checked`, `twoState`, `enabled`; signals `clicked()`, `activated()`; `activate()` |
| `DesktopIconButton` | icon-only button with `iconName`, `tooltip`, `accessibleName`, optional `size`/`variant` |
| `DesktopIcon`, `DesktopText`, `DesktopArtwork` | Lucide icon (`name`, `size`, `color`, `filled`), plain text with `typeRole`, `heading`, `fontWeight`/`mono` overrides, artwork with `source`, `iconName`, fallback |
| `DesktopErrorText`, `DesktopAnnouncement` | an error line that a screen reader speaks, with `failed`; has a reader speak `text` while `item` is in sight, with `urgent`, and once more with each change of `count` |
| `DesktopTextField`, `DesktopTextArea` | `text`, `placeholderText`, `label`, `errorText`, `readOnly`, `echoMode`, `input`/`area`, `focusInput()`, signal `accepted()` (text field) |
| `DesktopComboBox` | `options` (strings or `{label, value, disabled}`), `value`, `optionSelected(value)`, `open()`/`close()`, `selectIndex()`; typed letters find an option |
| `DesktopCheckBox`, `DesktopSwitch` | `checked`, `text`, `toggled(checked)`, `toggle()` |
| `DesktopSlider` | its filled part is 4 px thick and the empty one 2 px, because no two colors of a mood differ enough; `accessibleName`, `valueText`, `from`, `to`, `value`, `stepSize`, `orientation`, `mirrored` for one that begins at the right, `pressed`, `moved(value)`, `committed(value)`, `control` |
| `DesktopTabs` | `model` of `{key, label, icon}`, `currentKey`, `tabSelected(key)`, `select(key)`, `compact` |
| `DesktopMenu` | `model` entries `{id, label, icon, shortcut, enabled, danger, separator}`; `triggered(id)`, `showAt(x, y)`, `triggerIndex()` |
| `DesktopPopup` | Qt's `Popup` with `accessibleName`, `accessibleRole` and `firstControl()`, which gets the focus when it opens |
| `DesktopLyricList` | the synced lines of a song: the arrow keys choose a line, Return emits `lineActivated`; `focusLost` tells the owner to centre `activeIndex` again |
| `DesktopClipboard` | singleton with `copy(text)`, which a toast confirms, and `put(text)` for a button that says itself that it has copied |
| `DesktopCopyMenu` | the menu of a text without another one, whose entry `label` copies `text`: `openAt(source, x, y)` |
| `DesktopFocusRing`, `DesktopKeys` | the ring around the focused control (`control`, `controlRadius`, `inset` for a row whose list would clip it, `onPaper` for a control on a page of an issue or a book, whose ring has an edge on both sides then); singleton for the control that shows the focus, the keys that press, open a menu and move in a list, and `closeForm()` for a form on a page |
| `InputMode` | singleton whose `keyboard` is true when the last input was a key |
| `FocusReveal`, `TabFence` | scrolls `view` to the control that Tab reaches; keeps Tab inside `scope` while `active` |
| `ArrowPass` | lets the arrow keys, Home and End pass a Qt control that would take them, such as the `ScrollView` of `DesktopScrollArea` |
| `ArrowGroup` | makes the controls in the item around it one Tab stop with the arrow keys inside; `page` for a `DesktopCardGrid`. In a view or a positioner that runs from right to left, Home goes to the right |
| `DesktopDialog` | `title`, `message`, `confirmText`, `cancelText`, `showCancel`, `danger`, `contentComponent`, `holdsInput`, `returnAccepts`; `accepted()`/`rejected()`, `accept()`/`reject()` |
| `DesktopCard`, `DesktopPanel` | padded card/panel with optional `title`, `subtitle` and default content children |
| `DesktopBadge` | `text`, `variant` (`default`, `primary`, `success`, `warning`, `danger`, `info`, `outline`) |
| `DesktopTooltip` | `text`, `shown`, `target`, rendered in `DesktopTooltipLayer` |
| `DesktopSelection` | singleton with `select(kind, publicId, place)`, `follow(kind, publicId, place)` and `shows(kind, publicId, place)` for the album, artist, song or movie in the context panel and the card or row that was clicked for it, `edit(kind, publicId)` for its metadata form and the signal `saved(kind, item)` |
| `DesktopFact` | a `label` above its `value`, or a dash when it has none |
| `DesktopToasts` | singleton with `refused(answer)`, `success(text)`, `error(text)`, `show(text, kind)`, `offer(text, actionText, action)` |
| `DesktopRadio` | singleton for the chosen radio station: `station`, `stationId`, `state`, `statusText`, `play(station)`, `stop()`, `toggle(station)`; see [Radio](#radio-party-media-homes-and-downloads) |
| `DesktopRelativeTime` | singleton with `format(iso)`, a time as "2h ago", and as a date after a week |
| `DesktopUuid` | singleton with `create()`, a version 4 UUID for request IDs |
| `DesktopSkeleton`, `DesktopSpinner` | loading placeholder (`animated`) and rotating indicator (`running`) |
| `DesktopEmptyState`, `DesktopErrorState` | `title`, `description`/`message`, `iconName`, `actionText`/`retryText`; `actionActivated()`/`retryRequested()`, `focusInitial()`. A right click copies the message of an error, as in `DesktopErrorText` |
| `DesktopScrollArea` | Basic `ScrollView` wrapper with `availableWidth`, `flickableItem`, `readable` for one without controls, and `bleed` for cards that begin at its edge |
| `DesktopLiveReload` | reads a page again when its data `families` change; see [Live updates](#live-updates) |
| `DesktopListRow`, `DesktopListView`, `DesktopTable` | clickable row (`title`, `subtitle`, `detail`, `iconName`, `trailingText`, `selected`, `clicked()`), list helper with `model`/`delegate`/`emptyTitle`, table helper with `accessibleName`/`columns`/`rows`/`rowClicked(index)` with `rowsOpen` and the arrow keys from row to row |

### Equalizer, audio preferences and fullscreen lyrics

`EqualizerPage` in `qml/desktop/screens/` owns the desktop equalizer and audio processing screen: the graphic ten-band
and parametric EQ controls, preamp, preset bands, A/B local snapshots, profile create/save/edit/delete/activate, and
Bånder JSON or Equalizer APO import and export as files or text. The client core holds its rules: the ranges, the
presets, both file forms, the response curve and what a save may send (`equalizer.*` in the core's
[README](../../packages/baander-client-core/README.md)). `EqualizerModel` keeps the settings on screen and asks
`equalizer.change` for the result of an edit. Every edit goes to `MusicEngine::audioSettings` as a draft and is heard at
once. Save stores the account preferences (`settings.audio`) or the profile in use; Discard returns to what was saved.
The draft stays when the page closes. A 409, or settings saved elsewhere while there are edits, asks which version to
keep. Using a named profile and "Use account settings" change only what this computer
plays. In parametric mode the points of `EqualizerCurve` move with the mouse and the arrow keys. The page edits every
processing stage (compressor parameters, stereo width and mode, crossfeed preset, loudness contour and stage order) and
the shared `MusicEngine` renders the custom chain in that order. It also chooses this computer's output and assigns a
profile to an output; assigning adds this computer to the account's devices when it is not there yet.

`DesktopVisualizer` draws the seven web visualizer modes from `MusicEngine::audioAnalysis` and watches it only while it
is on screen. While nothing is measured, because playback is paused or bit-perfect, the bar modes show the configured
EQ response and a line of text says why.
`DesktopLyricsOverlay` opens from the context panel's Lyrics tab Fullscreen button or
`Ctrl+Shift+L` and shows synced or plain lyrics, seek and transport, the visualizer background, and
loading/empty/instrumental/error/retry states. The fullscreen overlay's visualizer mode is local to the overlay.

### Music library screens

The Music routes under `qml/desktop/screens/music/` provide home rows (starred radio stations, For You, recently
played, recently added and playlists), album/artist/song/genre grids and detail pages with search, sort, filters,
paging, loves and add-to-playlist, browse modes (grid, list, column browser, timeline, activity and discover),
playlist creation, editing, deletion, song add/remove/reorder, sharing/collaborator actions and smart-playlist
creation, and songs/albums/artists favorites. Each home row reads for itself and shows its own failure with a Retry
button. The pages read through `ClientRead` by the names in the
[client core's README](../../packages/baander-client-core/README.md). `MusicPlayer` hands what a page wants to hear to
the core's `music.tracks`, which answers with the tracks and their covers, and starts them with
`PlaybackQueue.startPlaylist()`, so queue/now-playing/lyrics follow navigation. The smart-playlist detail is read-only because the playlist
detail endpoint does not return rules and PATCH cannot edit them.

`MusicItemArea` is the pointer of every music card and row: a click selects the item, a double click plays it and a
right click opens `DesktopItemContextMenu`. The panel opens after the double-click interval, so that the second click
still meets the same card. A card's title, or Return or Space, opens the page of an album or artist; Return plays a
song. In a playlist a click selects the song and plays from it.

`DesktopPageFill` gives the pages of a numbered list of cards their size: whole rows that fill the window, at least 24
cards and at most the 100 the server gives. A page takes `limit` from it and passes the number of the route through
`open(number)`. When the window grows, the list goes to the page that has the first card shown before; the size of a
page is kept with the entry of the history, because the number means nothing without it.

`DesktopViewMemory` keeps choices of the signed-in account on this device through `DesktopSettings::viewState()` and
`setViewState()`: the browse mode, cards or list for albums and artists, the split of the column browser, and the
order, widths and visibility of the song list's columns (`MusicListColumns`). The search, genre, order and page number
of albums and artists are in the route instead, so Back finds them again.

### Metadata editing

`DesktopSelection.edit(kind, publicId)` opens the Details tab with `MetadataEditor` for an album, artist or song. The
item menu and the Edit button of the song page call it, and the tab has an Edit button of its own. Only an
administrator sees these entries. The form comes from `metadata.forms` of the client core, which lists the fields of
each kind. The server's answers leave some of them out, such as a song's comment; those show "Saved value not shown"
and can still be set.

`MetadataDraft` passes the edits to the core, which keeps them in `metadata.draft` and saves them 800 ms after the last
keystroke, in one PATCH with the edited fields only. One save runs at a time, and edits made meanwhile follow in the
next one. Selecting another item saves the edits that are left. A protected field is in the item's `lockedFields`,
which a switch sends at once; the form then shows it read-only. An empty title and an emptied number stay in the form
with a message, because the server refuses the first and reads the second as unchanged.

The tab reads the item again when the server reports a change. A field without an edit takes the new value. When the
server has changed an edited field, the form shows both values, and nothing is saved until the user chooses one side.
Selecting another item before that drops the edits, which a toast says.

`albums.setCover` and `artists.setCover` post a cover or photo, and refuse a file that is not JPEG, PNG or WebP or is
larger than 10 MB before they send a request. "Sync from MusicBrainz" opens `MusicBrainzMatchDialog`. After each change
`DesktopSelection.saved(kind)` tells the pages, which read what they show of that kind again.

An administrator also sees `MusicDuplicateNotice` on the page of an album that has likely duplicates. It opens
`MusicMergeAlbumsDialog`, which the Duplicates tab of the library administration uses as well.

### Administrative screens

`AdminLibraryPage`, `AdminLibraryDetailPage` and `AdminSecurityPage` cover the admin library and security routes.
The library page has Libraries, Metadata, Genres, Duplicates and Lyrics tabs: library CRUD, scans, path validation
and stats; metadata sync/providers, MusicBrainz match reviews and apply, video matching reviews, rematch preview and
apply, provider ordering, episode/file assignment and intro-analysis panels; genre and duplicate maintenance; and
lyrics coverage/bulk fetch gated to super admins. The security page has Users, Login blocks and OAuth clients tabs:
user CRUD, roles, password/TOTP resets, disable/enable, guest setup links and expiry, per-user settings and library
access, login-block deletion and super-admin OAuth client creation/secret rotation/key replacement/revocation.
Destructive actions confirm first and every tab keeps loading, empty, error and retry states. Genre membership
takes public IDs because the genre API exposes no member listing. The Duplicates tab shows the covers of each group;
`/admin/library?tab=duplicates&album=<id>` limits it to the groups of one album. `MusicBrainzMatchDialog` compares the
chosen release in `MusicBrainzComparison`, one virtualized list with a tick per change: the album's fields and credits,
then every library track beside its track on the release, with the tracks that only one side has. The core keeps the
search, the ticks and the comparison in `musicMatch`, and the dialog shows them.

The admin operations pages cover `/admin` with Dashboard, Jobs, Scheduler and Rate limits tabs plus Diagnostics for
super admins; `/admin/logs` and `/admin/spans`; `/admin/parties` with running watch parties, member removal and room
deletion; `/admin/radio` with station filters and country metadata; `/admin/media` with Transcode sessions and
super-admin Storage checks/pruning; `/admin/analytics` with Activity summary/engagement/top lists and Recommendations
coverage, quality, freshness, job details, generation and job actions; and `/admin/settings` with system-setting
definitions/editing plus super-admin config health. Super-admin-only pages and actions stay hidden or denied for other
admins, and every view keeps loading, empty, error, retry and confirmation states. The dashboard cards open the page
they summarize. `OpsRangePresets` offers the recent time ranges of a page, and `OpsCronField` edits a schedule by
preset or by field and says in words when it runs.

`/admin/logs` reads one or several channels, with a filter, the sources and their coverage, highlighted matches and
read-only SQL. `AdminLogModel` merges the channels by time and keeps the 5000 newest rows; the arrow
keys select a row, and Copy raw record takes the stored line. `/admin/spans` lists the retained spans; opening one shows its
trace as a waterfall whose branches collapse and whose time axis zooms, with a summary above it and the attributes of
the selected span beside it.

`tst_desktop_admin_dashboard.qml`, `tst_desktop_admin_jobs_schedule.qml`, `tst_desktop_admin_logs.qml`,
`tst_desktop_admin_spans.qml`, `tst_desktop_admin_library_live.qml`, `tst_desktop_musicbrainz_match.qml` and the
`tst_desktop_admin_ops_*.qml` files cover these screens, and `tst_desktop_admin_keyboard.qml` walks through their lists
with Tab and the arrow keys. The reads behind `ClientRead` are tested in the client core.

### Settings, account and notifications

`SettingsPage` and `qml/desktop/screens/settings/` provide audio, video, party and subtitle preferences, the kinds of
notifications, appearance mood/accent controls that apply to `DesktopTheme` immediately, account profile/email/password
step-up dialogs, security status, setting up and turning off two-factor sign-in (`SettingsTwoFactorDialog`, with the
QR code the client core makes), the passkey list with deletion after the same step-up, registered-device rename/forget, signed-in-device revocation, companion pairing codes and unpairing,
personal OAuth connection management, sidebar configuration editing and application per media type, and a
notifications panel with unread badge, pagination, mark-read and delete. Opening a notification marks it read and
goes to the page it is about. `notifications.list` names the party, the podcast or the episode with `openKind` and
`openId`. For every other kind the panel chooses the page by the `eventType`, or offers none. The pages of the
administration are offered to administrators only. "Choose notifications" in the head of the panel closes it and calls
`SettingsPage.showMessages()`, which opens the settings at "Notifications" and keeps that part at the top of the view while
those above it load, until somebody scrolls.
`SettingsMessagesSection` shows `notifications.kinds`: a card for each kind of notification with its explanation and a switch
for each channel. A switch moves at once. When the server refuses the change, it goes back and the reason stands in the card.
`DesktopSettings` keeps the settings of this installation in `desktop.ini`: the text size and whether the theme
follows the system under "Appearance", and under "Desktop app" hardware decoding, refresh rate matching, whether the
music goes on when the window is closed, and whether notifications appear on the desktop. With hardware decoding off,
mpv decodes on the CPU from the next video on. TV mode always decodes in hardware when it can, and takes refresh rate
matching from the box configuration.

`WindowPlacement` opens the desktop window with the size it had last, maximized if it was, and where it was, and keeps
all three in `desktop.ini`. A window larger than its screen is fitted into it, and the place on a monitor that is gone
is forgotten. Wayland does not let a program place its window, so there the compositor chooses the place; Qt offers
the protocol for that (`xdg-session-management`) only through private interfaces.

The shell loads player/layout preferences and sidebar config at startup and when an account is let in;
notifications refresh on open, after actions and when the live session reports a change. Passkeys are registered in
the web app, and an account without a password sets up two-factor sign-in there too, since this client cannot ask
for a passkey.

`SettingsDocument` is a page's view of the audio, player or layout preferences, which the devices of an account save
over each other. A save that meets a newer server version (409) opens `SettingsConflictDialog`: "Keep my changes"
saves again over that version, "Use server version" reads and applies the server's side. The core sends the saves of a
document one at a time, so quick changes never conflict with each other.
The shell reads the theme and the layout again on every page when the family `preferences` changes.

With an open settings page, the sections follow the server. Preferences, theme and sidebar configuration belong to
the family `preferences`, the profile, passkeys and connections to `account`, and both device lists to `devices`.
The server announces no change of the companions, so that list is read when the page opens and when a code is
closed. An unsaved name holds the read of the profile, an unsaved subtitle choice or loudness target that of the
preferences, and an unsaved sidebar edit that of the sidebar configuration. When a device is renamed elsewhere while
its rename dialog holds a typed name, the dialog asks which name to keep.

### Movies, TV, people, search and desktop video player

The Movies, TV, People and Search routes implement discovery/browse/lists and detail pages with genres, people,
collections and franchises, favorites, recently watched, directors, series seasons/episodes, credits, extras,
watched/loved/resume actions, collection editing, intro-segment reads and global search across movie/global results
plus album/artist/song music results. `DesktopVideoPlayerOverlay` and `DesktopDiscMenuOverlay` lie over the shared
AppController/video engine/session/disc-menu seam, so movie, episode and disc playback keeps controls, progress,
skip-intro and up-next behavior visible across route navigation. Inside the app's window the overlay draws the film
with `MpvVideoSurface` below its chrome. In full screen on Linux with LayerShellQt the picture is mpv's own window, and
the overlay, in a layer surface above it, has the controls, status and disc-menu layer.
The chrome follows the web movie player layout. A card-colored header bar holds the close button, the title and,
for a resumed title, a notice with Start over. A card-colored footer console holds the current chapter, the time
readout, the timeline and three groups of controls: the transport, the volume, and the destination, the party, Chapters,
Settings and full screen. Skip intro and Up next stand above it, so the console keeps its place when they come, and
they stay when the controls hide. The controls fade in and out in 100 ms, and at once with reduced motion.

The timeline draws the buffered range and a mark where each chapter begins. Under the pointer it shows the time, the
chapter and, once the server has made the title's contact sheet, the frame at that time. The Settings panel holds the
quality, below it how the server sends the film and the information line, then audio and subtitle selection, audio and
subtitle timing from -10 to 10 seconds in steps of 100 ms, and the size and background of text subtitles. The keys of
the player are listed at its end. Timing lasts for the title, and mpv applies it without a new delivery unless the
server burned the subtitle into the picture. Size and background last until the client closes; ASS and image subtitles
keep their own look.

While the player waits for a picture, `DesktopPlaybackWaiting` shows a spinner after half a second and a line that names
the wait after three; the controls stay usable. Space or K plays and pauses, Left and Right skip ten seconds, Up and
Down change the volume, M mutes and F or F11 toggles full screen. Escape ends the first of these that applies: an open
menu or list, an open panel, the Up next countdown, the focus on a control, full screen, the player. Over a disc it
closes the pop-up menu, returns from a title to the disc's menu, leaves full screen and then closes the player. A film
opens in the app's window on every platform, and going to full screen and back keeps its position, tracks, volume,
speed, timing and pause state.

On the picture a double click toggles full screen, the wheel changes the volume, and a right click, the Menu key or
Shift+F10 opens a menu with the main actions. A single click shows the controls, as on the web, and does not pause. Disc
menus have pointer handling of their own, and `PictureCover` keeps the mouse on a bar or card from the picture behind
it.

While video plays, the chrome hides after three seconds without pointer or keyboard activity; pointer movement, Tab or a
forwarded key shows it again. In full screen the mouse pointer hides and returns with it. The chrome stays visible while
playback is paused or waiting, while a panel or menu is open, and while a control holds the focus that a key gave it. A
click on a control leaves the keys with the film, so Space still pauses. Tab stays in the player. Error and disc-menu
states replace the chrome.

A key that is held down repeats for skips and the volume, and switches anything else once. An error gives the focus to
Retry, below its message, which Up and Down scroll when it is long. A failed disc menu gives the focus to "Play the
film". Both are announced, and so are the resume notice, Skip intro, a wait once it has a line, and the notices about
the sound output, subtitles, quality, credit and the party. Up next is announced once, with its title. A drag on the
timeline that ends without a release, because the player closed or moved to the other window, does not seek.

In full screen on Linux with LayerShellQt two windows can have the keyboard: the layer surface with the controls, whose
keyboard mode is OnDemand, and mpv's window below it. The compositor gives it to the one that appears last or is clicked.
mpv's window forwards the keys that `src/app/input.conf` lists. Tab among them shows the controls and asks for the
keyboard to go to their window, so that the next Tab moves through them.

Every page outside the admin area starts with `DesktopPageHeader`, `layout.pageMargin` (24 px) from the page's edges:
the title, an optional subtitle, and the page's actions on the right. They move below the title, in line with it, when
its two lines do not fit beside them. An album, artist, song or playlist adds a Back button and a 36 px cover, which stand
in line with the numbers and covers of the song rows below. The rarer actions are in the menu of its "…" button, which a
right click on the header opens as well; for a playlist that is `MusicPlaylistMenu`, which its row in the overview shares.
A playlist has the covers of its first four albums as its picture, which `DesktopMosaic` draws from the `artworkUrls` of
the client core: four in a square, or the first alone, or a symbol.
The controls that move and remove a playlist's song show on the row under the pointer or with the focus. The pages of a
movie, series and episode have the title beside the poster instead, in the same type role. `layout.sectionGap` (32 px)
separates the sections of a page.

The movie, TV and people pages read through `ClientRead` and write through `ClientActions`, by the names in the
[client core's README](../../packages/baander-client-core/README.md). The rows carry the words a page shows, such as a
length, an episode number or the label of a version, so a page of the television mode, which
has its titles from the core's `TitlePages`, says the same. `DesktopVideoMenu` marks titles as watched and as favorites; the core puts
the change into every read that shows the title. A page that shows positions calls `playerClosed()` on its read when the
player closes, which reads again only without a live session.

`DesktopViewingRow` pages Continue Watching and Up Next 20 titles at a time. The genre, franchise, collection and credit tiles are `DesktopTile`s:
they take the keyboard focus with the ring the cards have, and Return or Space opens them.

A song found by the search plays with every available song result as its queue, and one that is unavailable opens
its page. `DesktopMetadataAttribution` shows the credit TMDB or TheTVDB requires on the movie, series and episode
pages, chosen by the title's `metadataSource`. A link that starts a line of text on these pages is a `DesktopTextLink`, whose
label sits on the edge of the text column.
The web has no TV genre route and the desktop overlay does not surface a rail-PIN prompt when leaving playback
requests one.

### Radio, party, media homes and downloads

`MusicRadioPage` lists countries and subscriptions, stations with search/country filters, starring and a starred
tab. The client core's `RadioPlayer`, `MusicEngine::radio` in QML, plays the chosen station, so it goes on while
other pages are open. It takes the most reliable stream first and the next one when a stream fails or has not started
after 30 seconds, and starts and stops the server's radio session. Pages and the player bar reach it through
`DesktopRadio`. Podcasts and Concerts have recent-item home pages on `activity.recent` because the server has no richer
media endpoints; the sidebar offers Podcasts when the member has a library of them, and does not offer Concerts yet.
Party invitations, rooms and session pages cover previews, joining, requests, host controls, the queue, stepping out,
leaving and saving a recap as a playlist; [Party screens](#party-screens) describes them. Starting or joining a party
plays it on this computer, as [Party playback](#party-playback) describes. Dead sidebar routes for podcasts, concerts
and music recommendations were removed from the default schemas and router; unhandled paths redirect to `/music`.

The `/downloads` page joins the rows of `GET /api/downloads` with the files that `desktopDownloads` holds on this
computer. A row shows the server's state until the file arrives and the transfer's state after that, with the actions of
that state: cancel, save, pause, resume, try again, show in the file manager, delete. A download of this computer that
the server has finished starts its transfer by itself, once, on any page. After a lost connection the transfer fetches
the bytes that are missing, first after two seconds and then after longer pauses of up to a minute. One that quitting
the app interrupted goes on when the app runs again and the account is signed in. A transfer that the member paused, or
that stopped for lack of space, waits for "Resume". Deleting asks first, then removes the file and the server's copy.
The card at the top shows the folder, the space the downloads take and the free space, and changes the folder for later
downloads. While nobody is signed in, the page lists the files on this computer. When several accounts have files there,
it asks whose to show.

Play opens a finished file in the desktop video player through `AppController::playDownload(entry)`, which needs neither
a server nor an account. `VideoPlaybackEngine` loads the file by its path, without a delivery or heartbeats, and
`VideoPlayerSession` lists the audio tracks, subtitles and chapters that mpv finds in it, each track with its title and
language. The cover in the file is not a track. Playback goes on where this computer last stopped it, and from the
beginning once the film has ended. There is no quality to choose. The engine announces the position with
`fileProgressed` after every 30 seconds played, on pause and stop, and at the end. `main.cpp` passes it to
`desktopDownloads.reportProgress()`, which keeps the newest report of each video with the time it was observed. The
reports wait until the file's account is signed in and are never sent for another one. A network failure keeps a report.
A refusal that cannot succeed later, such as 404 for a deleted video, drops it with a notice.

At start `DesktopRoot` calls `desktopAuth.probeServer(done)` once, which sends `GET /live` and waits up to five
seconds. If the server does not answer or is shutting down, the downloads page opens: in the shell for a signed-in
account, otherwise in place of the sign-in until its "Sign in" button is used. "Open downloads" on the sign-in screen
opens the same page.

`DownloadDialog` starts a download. It offers the choices the server returns for this computer's capabilities
(`desktopDownloads.deviceCapabilities()`: the codecs mpv decodes and the connected screens), with the server's reason
below the refused ones, and asks for a new size estimate whenever the selection changes. Several text subtitles can go
into the file, and one subtitle, text or image, into the picture. `PresetPicker` in the dialog keeps the device's
presets: use, save, rename, make the default, delete. The dialog sends the choices it shows, also those that a preset
made. A computer registers itself as a device with its first download or preset; the dialog can also prepare a download
for another device of the account.

`DownloadActions` is what menus and pages use. It takes `videoId`, `title`, `titleKind` and `titleId`, supplies the
menu `entries` "Download…" and "Download with" the default preset, and carries them out in `trigger(id)`; a preset the
server refuses with 409 opens the dialog with the server's reason. `DesktopVideoMenu` holds one as `download`, and
`DesktopExtrasRow` one for its cards. Where `desktopDownloads` is absent, the entries are too.

### Audiobooks and podcasts

The pages below `/audiobooks` are the start page with Continue Listening, all books, the authors, the series, the books
of one author or series, and the page of a book with its chapters. Those below `/podcasts` are the start page with
Continue Listening and the newest episodes, all shows, a show with its episodes under their seasons, and the page of an
episode with its chapters and notes. They draw what the names of the client core that begin with `audiobooks.` and
`podcasts.` read, and say of an item what these say.

What both have in common is in `screens/spoken`:

- `ListeningActions` holds what a member does with an item: playing with `spoken.start`, opening and marking it, and its
  menu. While `AppController::nowPlaying` is the item, Play is Pause and `chapter` is the one that plays.
- `ChapterList` opens at the chapter where the member stopped, and Back returns to the place it was left at. Tab enters
  it at the marked chapter (`ArrowGroup.first`).
- `CoverListPage` is the page of all books, authors, series or shows, with a search, orders and pages in the route.
- `DetailsPane` is the frame of `AudiobookDetails`, `PodcastShowDetails` and `PodcastEpisodeDetails` in the Details tab.

`AudiobookCorrections` and `PodcastCorrections` hold the dialog of an administrator's corrections. A page has one for its
menus, and "Audiobook reviews" and "Podcast reviews" in the Metadata tab of the admin library have one each. Joining and
splitting books take a second step that says what stays.

`PodcastSubscribing` has the dialog with the address of a podcast, for the start page and the page of all shows, and
`podcasts.subscriptions` says whether they offer it and what they say while there are no podcasts. The server reads the
feed before it answers, so the dialog stays open until then, and a refusal stands at the field. `PodcastSubscriptionEnd`
asks before a subscription ends; the menu of the page of a show has the entry for those who may end it. The details of a
show tell an administrator the address of its feed, when it is read and what went wrong.

`PodcastShowPage` shows the speed of the show and the switch "Tell me about new episodes" as the member chose them until
the show was read again after the last change, and then as the server has them. So a second press counts at once, and a
refused change goes back.

`PodcastNotes` shows the text of a feed. It escapes every piece of it before it adds markup, and only the addresses that
the core names become links. Return or a right click opens a menu with these links, because Qt gives a link in a text no
place in the Tab order.

Audiobooks, podcasts and Reading share the parts in `screens/media`: `PreviewCard`, `SectionHeading`, `DoneMark`,
`MediaPager`, `SystemDates`, and those of the corrections. `ReviewSection` in `screens/admin/library` is the list of each.

`SettingsSpeechSpeed` in the audio settings sets the speed of the books and shows that have none of their own.

### Magazines, newspapers and comics

The media type `ebooks` is called Reading and has the pages below `/reading`: the start page with Continue reading, all
titles, the issues of a title under their years, and the reader. The names of the client core that begin with
`reading.` read and change everything there. `SystemDates` gives them the date patterns and month names of the
system's language. A click on a cover shows the issue in the Details tab, where the member marks it as read or saves
its file, and an administrator corrects it. `IssueCorrections` holds the dialog for the corrections, which the list
"Reading reviews" in the Metadata tab of the admin library uses too. The core says which fields the form of an issue has.

The page of a title goes on with the issue that the member read last (`reading.begunIssue`), and has the order of its
issues and the filter for unread ones. Order and filter count for all titles and are kept for the account on this device
(`reading.issueView`), but comics have an order of their own. The page asks for the issues in the order of magazines at
once, and again when the title turns out to be a comic. `PublicationMenu` is the menu of a title, on its page and its
card. Its operations are in `ReadingTitles`, which belongs to the shell: `DesktopShell` holds the question before all
issues are marked as read (`ReadAllDialog`), and Undo in the notice still works on another page. Favorite titles stand
first on the start page and have a star on their cover.

`IssueReaderPage` draws the state `reading.reader`. The core decides which pages stand side by side, where they are and
what a key, the wheel, a mouse or a finger does; `ReaderStage` places the pages and passes the input on. The core also
holds the pictures of the pages around the shown one. `PagePictureProvider` takes them from it as
`image://pages/{issue}/{page}/{width}` and decodes each for the size it is shown in, so that its letters are clear.
While the server draws a page, `ReaderPicture` shows the small picture of it enlarged, and keeps that until the usual one is
decoded. Without a small one it shows what the core says about the wait. `PageProblem` says why a page is missing. When
neither page of a pair came, it says so once for both. `ReaderSheet` is what stands on one sheet, and `ReaderHands` hands on
what a mouse, a touch pad or a finger does.

In the layout `scroll` the pages stand one below the other in `ScrollStage`. A `Flickable` moves them under a finger and the
wheel, and tells the core about ten times in a second where it stands (`reading.scrolled`). When the core leads somewhere, by
a key, a jump or the zoom, `orders` in the state has grown and the strip follows. A mouse that drags goes to the core, which
moves the strip or selects words, and so do two fingers, which enlarge it.

`PageAsText` shows the words of the pages in their place, in the size of text that the member has chosen for books and can change
in the panel View. The core says what a key does there, by which share the text moves or that the page has turned. `ReaderHands`
passes on a finger there too, until the `Flickable` scrolls the text with it: a tap at an edge and a swipe turn the page.
The core says which paragraphs are headlines and which words a search has found. `ReadParagraph` draws one of them, with an
outline around each find. `Text` does not tell where its letters stand, so a hidden `TextEdit` with the same lines does. A
step to the finds of a page brings the first one to the middle.

A double click on a page fits the column below it to the window; on a picture it enlarges. Escape leads from the text to the
page and from an enlarged page to the fitted one, before it leaves the issue.

Music goes on, and a button in the upper bar pauses it, because the player bar is away. The two bars of the reader go three
seconds after they were used. They stay while a control has the focus or the mouse, and while the panel "View" is open. Each
movement of the mouse over the pages goes to `reader.pointer`, which tells a hand that rests from one that wants the bars, and
near which side the mouse is: a `TurnButton` shows there alone, or while it has the focus. Out of sight it leaves a press to
the pages. A finger brings the bars with a tap and not with its press, which belongs to the pages.

After a jump the way back (`returnButton`) stands in the place that the lower bar keeps free for it, `returnPlace`, and
above the bar where the pages are narrower than 720 px. Its `ending`, the share of a book, is never cut and follows the last
letter of a chapter that is (`lineEnd` of `DesktopText`). What leads
through the finds of a search (`FindStrip`) has the other end of the bar, `stripPlace`, by the same rule. The last page
of the newest issue says so and leads to all issues, and the end of a book to the next one of its series or to all
books. A place that the server did not take is told at the edge of the bar (`placeProblem`).

`ReaderChooser` is the slider with the page field. The core counts its steps, one for each pair of pages, and names the one under
a slider that is dragged (`reading.nameStep`). A number that is typed opens that page.

`ReaderFrame` tells the core with `cover` while the panel lies over the pages, in an issue as in a book. A page that the
member looks at for 20 seconds becomes their place, and that time does not count then.

`ViewPanel` is the button "View" with its panel, which hangs at the upper bar and is a sheet from below in a narrow window. It is
modal without a shade, so that a press beside it only closes it. `ReaderViewPanel` and `BookViewPanel` put the choices of the
core into it: `ViewOptions` has those of a group, as one Tab stop whose arrows choose, `ViewSteps` the size of the text and
`ViewSwitch` a line that is on or off. `EvenColumns` places the buttons of a group in columns. The last button of the panel,
"Help", opens the overlay of the keys through `helpRequested`, which the shell hears, and gets the focus back from it if a key
pressed it. In a window lower than 720 px less room stands between the choices, so that none of them is out of sight. The
core keeps the choices for the account on this device. A paper is a colour matrix from `DesktopTheme.reader.paper` in the
address of a picture (`PagePaper`). The provider colours the decoded picture with it on its own threads, so the
paper also shows with the software renderer, and the page before stays until the new one is made.

A title can be read from right to left. The core then places the pages from the right, says in `leftTurn` and `rightTurn`
what the button at each side does, and in `ribbonAtLeft` which corner of a page has the ribbon. The app adds two things: the
slider has `mirrored`, and the overview has its `layoutDirection`. `ArrowGroup` knows such a grid, so Home goes to the first
page at the upper right. For comics, and for magazines from right to left, the panel "View" has the direction too, which the
core keeps for that title (`reading.setDirection`).

A comic has no words. `offersSearch` is false for it, so the reader has neither the search button nor the tab "Search".

`ReaderPanel` stands at the right with three tabs, for a comic with two, or over the pages where the reader is less than
880 px wide, where they would keep less than 560 px. That is the width of the reader itself, without the navigation and the
panel of the shell. From there on a `ReaderTool` in the upper bar shows a word in the place of its icon. The download and full
screen are in the panel "View" below 768 px of the reader, and where its own panel leaves the pages less than 600 px.

- `PageOverview` has a small picture of every page (`reading.overview`). It tells the core which pages are in sight, and
  the core loads those and a few around them. It opens at the shown page and follows a turn until the member scrolls it.
  From the page that they choose then it follows again. While the reader shows two pages, its number of columns is even and
  the core has a row for each empty place, so that the two of a pair stand beside each other.
- `MarkList` has the bookmarks and highlights of the issue (`reading.marks`), and copies all of them as one text. A bookmark
  without a note shows its page (`SmallPage`), whose picture the core loads for the rows in sight (`reading.marksSight`).
- `ReaderSearch` finds words in the open issue (`reading.readerSearch`). With an empty field it lists the last searches
  of the account on this device (`reader.lastSearches`).

After the Tab key a ring stands around the pages (`pagesStop`), also while the bars rest, until a key turns or moves the pages
or something is pressed. A panel that a key has opened from
its button gives the focus back to that button, and one that a key has opened from the pages to the pages. The title of the
window names the open issue or book (`openItem`), and the sidebar marks All Titles for an issue, as the core says
(`sidebar.place`).

Ctrl+F opens that search from anywhere in the window: `DesktopShell` asks the open page with `takesSearch()` before it goes to
the field in the sidebar. F3 and Shift+F3 lead to the next and the previous find and go round at the ends, and Return in the
field leads to the next one for the same words. Escape ends the finds once no panel and no bar is open. A comic and a book of
pictures alone have no search (`offersSearch`).

Words are marked and selected on the pages. The core has the places of the words and decides whether a press selects,
moves the page or opens a highlight; the app never gets a list of words. `ReaderWords` draws the boxes that the state of
the reader has for each page as shares of it, in the colours of `DesktopTheme.reader.marks`. `HighlightBar` stands over
the selected words or the open highlight with Copy, a search for these words, the four colours, the note and, for a
highlight, Remove. Where the pages are 480 px wide and more, its buttons are words but for the colours. `SelectionHandle` is one of the two handles after a finger has selected. While words are selected or
have the word cursor of the keyboard, the reader takes the arrows also with Shift, which the shell seeks with otherwise.
`Return` on the pages begins with the cursor, a second one leads to the bar, and Escape ends the selection, then the
cursor.

The fill of a highlight multiplies the page, as ink does, because a translucent colour over the text would take its
contrast. Qt Quick has no such blend mode for an item, so the fills are the last part of the picture's address, and
`PagePictureProvider` paints them into the picture. Until the new picture is there, `ReaderWords` shows a new highlight as
a translucent area, so a press shows at once. On inverted paper that area stays, because ink would vanish there.

A search marks its finds on the pages. The words are in the route of the issue as `q`, from a result of all issues as from
the panel, and stay there when a turn takes the `page` out.

`PageMarks` sets and removes bookmarks and highlights and shows the notices about them. It belongs to the shell, as
`IssueDownloads` does, so that Undo in a notice still works after the reader has closed. `DesktopShell` holds the dialog
for a note (`PageNote`), which has the passage above its field and darkens nothing behind it. Ctrl+Enter saves it, and
what was typed and not saved is there again the next time, says so, and can be discarded. While two pages stand side by side,
a `RibbonButton` at the corner of each sets or removes its bookmark, as long as the bars show. Its outline is there for the
focus and for a mouse near that corner: the reader gives `reader.pointer` the `corners` of its pages and hears which one is
near. By touch the corner takes a tap without an outline. A bookmark with a note has lines of writing on its ribbon (`noted`
of `BookmarkSign`). Its button opens the note and removes nothing, also on a page that stands alone, and the dialog has
"Remove the bookmark" at the other end of its buttons (`asideText` of `CorrectionDialog`).
A new bookmark has no notice: `NoteOffer` stands beside its ribbon for eight seconds. The page `ReadingMarksPage` below
`/reading/bookmarks` lists the bookmarks of all issues, where the page of one without a note takes the place of the cover. In a
book such a bookmark has the first words that stand there (`words`).
`DesktopImageProvider` loads that picture, and asks again when the server has yet to draw it.

The next issue opens in the same `IssueReaderPage`, which stays loaded because its `takesParams` is true. Full screen
would end otherwise.

`F` or the button gives the reader the whole screen: the page sets `fillsWindow`, for which `DesktopShell` hides the
sidebar, the panel and the player bar and makes the window full screen. Escape, F11 or another page takes that back. The
shell offers the reader every key first, through its function `takesKey`, unless a text field has the focus. While the
panel of the shell has it, the reader takes only `B` for a bookmark, `O` for its own panel and Backspace, which undoes a
jump. `IssueDownloads` belongs to the shell and not to the page, so that a large file goes on arriving after the reader has closed. The core gives the name of the file
(`fileName`) and its kind (`fileType`).

Three places search magazines, newspapers and comics. They draw what the client core finds and the sentences it gives:

- The search page and the quick search find titles and issues by name (`search.reading`), for a member who has a library
  of them.
- The field on the start page of Reading finds words on the pages of all issues but comics (`reading.search`). The words
  are in the route, `/reading?q=`, so Back returns to the results from the reader. A result opens
  `/reading/issues/{id}?page=12`. When the member turns to another page, the reader takes the page out of its route, and
  Forward opens the issue where they stopped.
- The tab "Search" of the reader's panel finds words in the open issue.

`MatchLine` sets the found words of a line in bold. The line comes from the file of an issue, so `MatchLine` escapes
every piece of it before it adds markup of its own.

### Books

The media type Reading also has books in the format EPUB, below `/reading/books`: the page with Continue reading, authors,
series and all titles (`BooksPage`), the list of all authors or series (`BookGroupsPage`), the books of one (`BookGroupPage`),
a book with its chapters (`BookPage`), and the reader (`BookReaderPage`). The names of the client core that begin with `books.`
read and change everything there. `ReadingKinds` says whether the member has issues, books or both to read, so that the start
page, the bookmarks and the searches show nothing of a kind that is missing. An administrator corrects a book in its details
(`BookDetails`) and in the list "Book reviews" of the Metadata tab, both with `BookCorrections`.

`ReaderFrame` is what the readers of issues and of books have in common: the bars, the buttons beside the pages, the panel,
the keys and full screen. `IssueReaderPage` and `BookReaderPage` put their pages, their part of the lower bar and their panel
into it. `PageMarks`, `MarkList`, `ReaderSearch`, `HighlightBar` and `PageNote` serve both. Where the pages are narrower than
720 px the lower bar of a book has two rows. `books.resize` tells the engine its height, so that the words end above it.

The pages of a book come from an engine in a browser view. The package [`ui/book-view`](../book-view/README.md) has the
engine, and `src/books` has the view:

- `book_view_module` is a library of its own, `baander-book-view`. The app does not link Qt WebEngine. `bookViewModule()`
  loads the library when the first book opens, from beside the program, from the bundle on macOS, or from where the package
  `baander-books` puts it. The metadata of the library has the version of Bånder that it was built with, which the app compares
  before any code of the library runs. Where the library is missing or of another version, the reader says what to install, and
  its Retry looks again. `-DBAANDER_QT_VERSION` sets the version of both, and a release passes its own.
- `BookView` in `Baander.Desktop.Components` makes the view and carries the messages: events of the engine go to `books.hear`,
  and `books.takeCommands` has the commands for it. The core decides all else.
- The view knows one address, `baander-book://view/`. It has the page of the engine, the font files of simple text and, below
  `book/`, the files of the open book, which `books.file` fetches with the member's token. Every other request is refused, and
  one for a foreign address is written to the log. The page of the engine runs its own script and that of the message channel.
  The files of a book stand in frames that run no scripts, and nothing is kept on the disk. A `preconnect` in a book and WebRTC
  open connections without a request, so `ChromiumSwitches` has Chromium refuse every host and send no UDP for WebRTC.
- A press on a picture, or on a table that was made narrower, enlarges it, which the reader asks for with `enlarges`.
  The bars are away meanwhile, and "Whole page" and Escape call `books.shrink`.
- A book is read as printed, or as simple text in Geist, Literata or Atkinson Hyperlegible Next. The files of the last two
  are in `fonts/reading`, with the rules of their style sheet. The view alone gets them, and `BookView.typefaces` names their
  families to the core.
- The reader keeps the keys. A press reaches the pages only while the view takes the focus with it, so `BookView` gives it back
  at once (`keysTaken`). With the focus in the view, Orca would keep the arrows for itself. The words of each page are there as
  text for a screen reader, and `spoken` in the state has what the keys have led to.
- Qt WebEngine offers its pages to a screen reader once Qt tells it that one runs, and Qt tells it at the start of the screen
  reader alone. The view is made with the first book, long after that, so `Bridge::loaded()` has Qt say it again.
- On Linux Qt WebEngine is linked with the FFmpeg of the system. Bånder's own has the same sonames and is in the process
  first, so the linker binds Qt WebEngine to it. Ours lacks one function that the distribution adds, without which the view
  would not load, and `first_dts.cpp` stands in for that. `tst_book_view_module` loads the view beside our libmpv, plays music and
  reads a book meanwhile. It turns the sandbox of Chromium off, because a container has none to give; the app leaves it on.

The test of the view and the packages have run on Linux alone.

### Responsive UI updates

`MpvPlayer::publishPosition()` coalesces libmpv's observed `time-pos` property changes into at most one `positionChanged` emission every 100 ms for QML bindings; `position()` still reads mpv's current property directly, and load, seek and stop discard any pending value so a jump is shown immediately. `tst_mpv` verifies the emission spacing and count.

`ServerPicture`, which `DesktopArtwork` and the TV mode's `ArtworkImage` contain, requests `Image.sourceSize` from its laid-out width and height and enables Qt image caching, so grids and rows decode display-sized textures instead of full-resolution covers for every tile. Qt multiplies the size by the window's pixel ratio for an image provider; for any other address `ServerPicture` does. It draws the image as the fill of a rounded shape, because `clip` cuts to a rectangle; the software renderer shows square corners. `DesktopImageProvider` asks the server for the smallest of its four sizes that is wide enough (`sizedImage()` in the client core), once more for a picture that is then too low, decodes on threads of its own just large enough to cover the requested size, and keeps the result in a source-and-size cache of 64 MB. Its requests give way to all others (`canWait`) and leave a third of the connections to the server free for them. The request of a picture whose item has gone is cancelled. `DesktopVisualizer` runs its 50 ms animation timer only while it is visible, active, playing and in particle mode; `DesktopLyricsOverlay` marks its background visualizer inactive while hidden, and the other modes redraw with each frame of the analysis, 25 times a second. `LyricsModel` skips the active-line search for empty synced lyrics and returns early for unchanged positions/states. `tst_qml` covers the visualizer's hidden and particle timer states and the artwork source size/cache binding.

### Live updates

`DesktopLive` (`src/desktop/desktop_live.h`) keeps one live session for the signed-in desktop account and is the
context property `desktopLive`. It starts at sign-in, or once the account's address is verified, stops at sign-out
and starts again for another account or server. The server names the data families that changed (`playlists`,
`activity`, `notifications` and so on), never ids, so a page reads again what it shows. After a reset or a lost
connection the session first reads `GET /api/live/recovery` or subscribes again, then announces every family.
The object exposes `state` (`off`, `connecting`, `current`, `degraded`), `connected`, `ready`, `families` and the
signal `changed(families)`. C++ clients of the same account share its socket through `socket()`; `sessionEnded()`
tells them that a session stopped, which the socket itself does not report. The disc menu follows its revisions on
that socket, and the music engine reads its preferences again when the `preferences` family changes.

A page that reads something by itself declares one `DesktopLiveReload` as a direct child:

```qml
DesktopLiveReload {
    id: liveReload
    families: ["playlists"]
    held: page.editing
    reload: done => page.fetch(done)
}
```

It calls `reload` once for a burst of changes while the page is shown and marks a hidden page `stale`, so the page
reads when it is shown again. The page keeps its content until the answer arrives and then calls `done(true)`; it
calls `done(false)` when the read failed or it dropped the answer, and the read is repeated with a growing delay.
While `held` is set, for unsaved edits or a write in progress, nothing is read and `newerAvailable` reports that the
server has newer data. `sampleInterval` also reads at an interval while the page is shown, for data whose changes
the server does not announce. `refused(response)` tells whether the account lost access, in which case the page must
drop its content, and `differs(shown, answer)` whether an answer changes anything on screen.

The account settings use it for the profile, which the session reads. Every other page names a state of the client
core with `ClientRead`, and the core reads it again by the same rules. A `Repeater` over such a list takes a
`DesktopRowModel`, which keeps the delegate of every item the new list still holds, with its focus, open menu and
artwork. A delegate takes its item from `JSON.parse(model.json)`. An item becomes text only when a delegate asks for
it, and `ClientRead` keeps the objects of the rows that an answer leaves alone, so that a list of thousands of songs
grows without a pause. The music timeline, the album grid, the genres and the radio countries can hold many hundred
items, so they use a `DesktopCardGrid`, which makes only the cards near the visible part of the page and keeps a card
that has the focus, an open menu or an answer to wait for. A delegate that repeats this often makes its menus and
dialogs in a `Loader` on first use. A button that only some rows show comes from a `Repeater` of one instead, because
a `Loader` is a focus scope and would take the focus from the row.

`DesktopLiveOutage` in the shell counts the time the session stays degraded while the window is on screen. After
15 seconds the shell shows a notice, and after two minutes the notifications panel lists the outage; both go away
on recovery. `tst_desktop_live` covers the session against a local HTTP and WebSocket server and the protocol
fixtures in `tests/Fixtures/LiveUpdates`; `tst_desktop_live_reload.qml` and `tst_desktop_live_pages.qml` cover the
helper, the pages that use it and the outage notices, and `tst_desktop_live_video_pages.qml` the movie, TV, people
and search pages.

### Playback destinations

`PlaybackSessionClient` (`src/core/playback_session_client.h`) joins the server-held playback session of the signed-in
account while desktop mode is on. It registers this computer as a destination through `PlaybackEndpointClient`, on
the socket of `DesktopLive`, and is `appController.playbackSession` in QML. `DesktopPlaybackDestinationMenu` in the
now-playing bar and in the video player lists the account's destinations and moves playback between them.

`PlaybackAuthority` decides who the engines answer to: `Local`, `Remote` or `Party`. `MusicEngine` and
`AppController` offer it every play, pause, skip, seek, volume and queue change before they carry it out. With the
owner `Local` they carry it out; another owner receives it as a `PlaybackIntent` and the engines stay as they are. An
owner calls `take(owner, handler)` and `release(owner)`, and holds a `PlaybackAuthority::Driver` while it carries out
a command on the engines. Its handler returns whether it dealt with the intent; one it leaves goes to the next owner.
A party outranks a remote destination. Radio streams, disc menus and disc titles play only on this computer: a remote
destination leaves their start to the engines, a party holds it, and nobody is asked about their controls.

Playback that starts here starts at once and is told to the session afterwards, so a slow or missing server does not
delay it. A transfer pauses what plays here only when the destination has prepared it, and stops it only when the
destination has confirmed that it plays. A destination that was told to start and never answered leaves the transfer
`uncertain`. Nothing here takes over from it until it confirms that it stopped or the listener chooses "Play here
anyway", which the server accepts only for a destination that has gone. While another device plays, the bar shows its
state and its buttons send control requests.

Three queues can meet on this computer:

- A queue that arrives with playback replaces this computer's queue and is stored as its own. A song goes on at the
  position it had there and is not recorded as a new play.
- While another device plays, the queue panel shows the session's queue, and edits change the queue on that device.
  The stored queue stays as it was and returns when the other device's playback ends there.
- Playback that comes back here makes the session's queue this computer's queue.

A close reports the position to the server. After a crash, the record in `playback-recovery` below the desktop data
directory proves to the server that the earlier run is gone. The server then releases its playback, and a song comes
back paused at the last saved position. A video is offered in the destination menu instead, because it would open the
player. Only one running program per data directory keeps that record; a second one registers as a destination of its
own and recovers nothing.

`tst_playback_session_client` covers the protocol against `FakePlaybackServer`, `tst_desktop_destinations` the
engines behind it, and `tst_desktop_playback_destinations.qml` the menu and the bar.

### Party screens

What a page shows of a party, and every sentence about it, comes from the `party.*` names of the client core, whose
README lists them. The screens are in `qml/desktop/screens/party`:

- `PartySessionPanel` is a running party for a member: the ready check with its count, the countdown, what plays and
  who added it, the queue, the people and, for the host, join requests, controls and confirmations. The page of the
  party link, the page of a room and the video player show the same panel.
- `PartyQueueList` lets the host drag an item or move it with the arrow keys on its handle. The list shows the new
  order at once and goes back to the party's when the server refuses it.
- `PartyInviteCard` holds the link of the party, which every member can copy, and for the host the search that
  invites a person by name and the list of the invited people who are not in the party, with a mark on those who
  declined and "Withdraw". `PartyLinkField` also shows the link of a room on the rooms page.
- Every page and menu joins or starts a party through `PartyEntry`, which then plays it here. When the account is in
  another party, it asks, and then leaves that party and enters this one in one operation of the client core.
- `PartyInviteButton` ("Invite people") starts a party from what plays: in the player bar with the song, its position
  and the songs after it, in the video player with the title and its position. A radio stream, a file on this computer,
  a title that a disc menu started and playback on another device have no such button.
- `PartyPresence` belongs to the shell. It tells who joined or left through the screen reader, shows a toast with
  "Show" for a join request, says why the account was removed, and opens `PartyRecapDialog` when the party ends. The
  dialog leaves the page below it as it was. `PartyPresence` also asks what to do with a start that the party holds:
  leave the party and play it, add it to the party, or neither.
- `PartyChip` in the player bar leads back to the party while another page is open, with the number of members and of
  open requests.

`tst_desktop_party_session.qml` covers the panel, `tst_desktop_party_entry.qml` the ways into a party and the shell,
and `tst_desktop_extras_party.qml` the pages.

### Party playback

The rules of a party are in the client core, below `packages/baander-client-core/src/party`. `PartyPlayback`
(`src/playback/party_sync.h`) shows the core's class of that name to QML as `appController.party`, and
`core::PartyClient` (`src/core/party_client.h`) connects the core's to the account and the socket of `DesktopLive`.

The core's `PartyClient` speaks the party protocol. Every connection enters the party's room without a device ID, so
a reconnect takes nothing from another device; only `playHere()` names this computer, by the endpoint ID that the
playback session uses. Reports every 2 seconds keep the member present, whose lease on the server lasts 60 seconds.

The server holds the party's timeline: a position and the server time at which it applied. The core's `PartyClock`
measures the offset to the server's clock and uses the sample with the shortest round trip. After the computer slept
it measures again and drops the samples from before. Every 250 ms the position that mpv plays is compared with the
party's:

| Distance | Song | Video |
|----------|------|-------|
| up to 0.1 s | speed 1 | speed 1 |
| up to the seek boundary | speed changed by 3 % | speed changed by 5 % |
| beyond the seek boundary | seek above 0.65 s | seek above 0.75 s |

`EnginePartyPlayer` (`src/app/party_player.h`) carries this out on the engines. A jam's song plays in `MusicEngine`
beside the listener's queue, which stays as it is, and the listener's own track comes back paused when the party ends
here. A watch party's video opens the video player, and closing the player steps out. Playback on another device is
paused first and can be controlled again afterwards. None of it reaches the playback session, the listening history or
the viewing history.

While the party plays here, `PartyPlayback` owns playback as `Party`. Play, pause, seek and skip become commands to
the party. A member without control steps out instead and goes on alone until `backToParty()`; a skip is refused with
a message. The start of anything else, a downloaded film included, is held as `pendingStart` until
`resolvePendingStart()` answers it, which a dialog of the shell asks for. A party left without a connection is left here
at once, so the film can play, and on the server with the next connection.

The client core's `party_client_test`, `party_clock_test` and `party_playback_test` cover the protocol, the clock and
the sync loop, and its `music_playback_test` the party's music. `tst_party_sync` covers what QML sees of them, and
`tst_desktop_party` the engines behind them against `FakeParty`.

### Desktop tests

`tst_ui_mode_store` covers defaults, persistence, CLI override and invalid input; `tst_desktop_integration` loads
`Main.qml` with a real `AppController`, switches TV/desktop live and checks member, queue, volume, route and live
session state plus persisted mode, and checks that closing either window requests one shutdown, that music goes on in the tray
instead, that a film goes to full screen and back, and that a signal releases its encoded session. `tst_mpv` changes the
output of a running film through mpv's software renderer. `tst_mpv_video_surface` hides, changes and destroys the window that mpv draws in. It needs
OpenGL, which the offscreen platform lacks, so `ctest` skips it: run the program in a graphical session. `tst_qml` adds
`tst_desktop_theme.qml`, `tst_desktop_components.qml`, `tst_desktop_router.qml`, `tst_desktop_root.qml`,
`tst_desktop_shell.qml` (shell layout, media selector, navigation, footer, context panel, now-playing bar, toasts
and every route manifest entry), `tst_desktop_shell_controls.qml` (shortcuts, quick search, queue edits, details,
lyrics, panel size and recent items), `tst_desktop_metadata.qml` (the metadata form), `tst_desktop_lyrics_dialog.qml`,
`tst_desktop_album_duplicates.qml`, `tst_desktop_music_library.qml`, `tst_desktop_music_browse.qml` and
`tst_desktop_music_playlists.qml` (the music pages), `tst_desktop_radio_player.qml` (the station beyond its page),
`tst_desktop_title_bar.qml` (frameless title-bar dragging, window
controls and their sides, window menu, maximize toggle and resize grips), `tst_typography.qml` (role metadata, script rules, input rules, mono
tabular numerals and bundled fonts), `tst_tv_settings.qml`, `tst_search.qml`, `tst_on_screen_keyboard.qml` and `tst_server_setup.qml` (those pages of the TV mode),
`tst_desktop_equalizer.qml` and `tst_desktop_equalizer_lyrics.qml`. `FakeServer.qml` is the API of a page test: it
answers from a map of routes, records the requests, can hold its answers back, and announces live changes with
`live.changed(families)` once `watch(page)` has connected the page. `tst_desktop_books.qml` tests the pages and the reader
of books. There the test plays the engine: `ScriptedBookView` stands in for the browser view, records the commands that it got
and tells the events that the test gives it. `tst_mpv_music_player` covers what the core's player does with mpv,
`tst_spoken_mpv` a book in the real mpv, and `tst_music_engine` what the core tells the screens. With the folder of
`SpokenAudioFiles::writeHours()` (`packages/baander-media-metadata/tests`) in `BAANDER_SPOKEN_HOURS`, `tst_spoken_mpv` also
checks that files of an hour go on at 50:00; the rules of music playback have their tests in the core.
`tst_equalizer_integration` runs the page against the real engine; `tst_fonts` checks the bundled font resources and
variable weights from C++.
`ui/design-tokens` adds `desktop-theme.test.mjs` beside the existing token tests.

## Sends and the TV prompt

The client core's `SendArbitrator` decides what another device's send does on the TV; its
[guide](../../docs-book/part-2-developer-guide/development/client-core.md#a-send-to-a-shared-device) has the rules.
The Qt class of that name shows its question and its failure to QML: `TvPromptOverlay` has the sender, the sentences
and the seconds left, with Decline as the default focus, and `TvSendFailureOverlay` offers to go on with what the
send interrupted. That choice gives the TV back to the member before, and what they were at goes on at its last position.

The core's `HouseholdPlayback` has the players play for the active member and closes the video player. `AppController`
creates it, tells it about desktop mode with `setOn()` and about the exit with `suspend()`. In desktop mode, and from the moment the app exits, the TV receives nothing: an open question ends, and every send is refused as busy.

`AppController` turns the TV on over CEC when the core says that a send plays or asks. It shows `railPinEntry` while
`SendArbitrator` has a PIN that is due. The rail and its pages stay beside music, so the PIN of a member who sent
music is due as soon as the music plays. Who cancels it ends that member's turn, and the music with it.

`PlaybackOverlay` exposes `promptVisible`: while the prompt is shown the overlay takes Exclusive keyboard mode even
during video playback and restores the previous mode when the prompt closes.

## Watching together

`WatchTogether` and `WatchTogetherReporter` hold the client core's classes of the same names, and `AppController` has
the core's `WatchTogetherAccess`. `start()` takes the selected members in the order of the picker, and the first one is
the starter unless another is named. `leaveMember()` refuses the starter while `playbackActive` is set, which the
core's `HouseholdPlayback` keeps in step with the players; otherwise the group ends with its starter. Movies and episodes credit every member, while music
credits only `starterId()`.

`AppController` tells `HouseholdPlayback` which movie or series is open, and starts a title through it. The movie and
series screens and the player show its warning through `creditWarning` and `playbackCreditWarning`.

The core's reporter owns the reports that the starter's player does not send. It mirrors each progress report of the
starter to every other member whose access passed, dropping `sourceGeneration`, and sends the credits report to each
non-starter once when the credits countdown starts. `HouseholdPlayback` hands it to the core's `VideoSession`; an
autoplayed next episode keeps the group's starter. With `setQueue()` the reports go through
each member's `MemberLiveSession::queueReport()`, so they keep the offline queue's original `reportedAt`.

`PickerScreen` offers Watch together, turning member entries into toggles with Starter and Selected
marks. Start asks the PIN of each selected member who has one through the existing `PinEntryScreen`
and emits `watchTogetherStarted(memberIds, starterId)`; Back in the mode emits
`watchTogetherCancelled()` without starting a group. When `sendArbitrator` is supplied, the picker
calls `noteMemberPicked()` after each verified pick and also emits `memberPickConfirmed(memberId)`.

## API routes

The client core owns the routes. Its [guide](../../docs-book/part-2-developer-guide/development/client-core.md#the-servers-data-by-name)
says how a screen reads data by name and where a route is listed. The second check fails when QML or a Qt class names
a route itself:

```sh
node packages/baander-client-core/scripts/check-api-routes.mjs
node ui/qt/scripts/check-domain-routes.mjs
```

## TV box session and RPM package

`ui/qt/packaging/build-rpm.sh` builds the `baander-tv` RPM from an existing client build and an existing media
prefix. The prefix is copied unchanged under `/usr/lib64/baander/qt-media`; its `bin`, `lib` (or `lib64`),
`include` and `share` directories are all installed. Build the client with `layer-shell-qt6-devel` installed so the
overlay uses LayerShellQt, then pass the build directory and the prefix:

```sh
bash ui/qt/packaging/build-rpm.sh \
  --build-dir ui/qt/build \
  --media-prefix ui/qt/build/qt-media
```

`--app` selects a client binary outside the build directory, `--output-dir` places the finished RPM (default
`ui/qt/build/rpm`) and `--qualify FILE` includes an existing `baander-qualify` binary as `/usr/bin/baander-qualify`
with its wrapper; without `--qualify` the package carries no qualification tool. The script rejects a prefix without
`libmpv.so` and filters the prefix's own shared-library sonames out of RPM's generated requirements, so the bundled
libraries are not required from the distribution. The client keeps the build-time RUNPATH; `/usr/bin/baander` sets
`LD_LIBRARY_PATH` to the package's media `lib` directory before running `/usr/libexec/baander-tv/baander`, and the
bundled libraries resolve their neighbours through their `$ORIGIN` rpaths. The client takes that directory out of its
environment again (`keepLibrariesToThisProcess`), because the programs that it starts, such as the process of the browser view
for books, need the FFmpeg of the system. No `ld.so.conf.d` entry is installed, so
the package's FFmpeg libraries do not shadow system libraries for other programs.

A build with the browser view for books gives a second package, `baander-books`. It holds
`/usr/lib64/baander/baander-book-view.so` and requires `baander-tv` of the same version and Qt WebEngine. `baander-tv` requires
none of that, so a TV box stays without a browser; `build-rpm.sh` fails when it does.

The package `baander-tv` installs:

- `/usr/bin/baander` and `/usr/libexec/baander-tv/baander`, the client launcher and binary.
- `/usr/share/baander-tv/input.conf`, which mpv loads for the playback keys forwarded to the overlay.
- `/usr/share/licenses/baander-tv/Geist-OFL.txt`, `/usr/share/licenses/baander-tv/Noto-OFL.txt` and
  `/usr/share/licenses/baander-tv/Lucide-LICENSE.txt`, the OFL texts for the bundled fonts and the ISC text for the
  Lucide icon paths.
- `/usr/share/applications/app.baander.desktop` and `/usr/share/icons/hicolor/scalable/apps/app.baander.svg` for
  the `app.baander` identity, `Bånder` name and icon used by the process, QML window and mpv video window.
- `/usr/share/wayland-sessions/baander-tv-session.desktop`, `/usr/libexec/baander-tv-session` and
  `/usr/libexec/baander-tv-client`.
- `/etc/sddm.conf.d/10-baander-autologin.conf`, `/var/lib/baander/.config/baander/box.conf`, the sysusers and
  tmpfiles definitions, and the HDMI-CEC udev rule, systemd units and configure helper from `ui/qt/packaging/udev/` and `systemd/`.

The Wayland session runs `kwin_wayland` with `dbus-run-session`, `--no-lockscreen`, `--no-global-shortcuts`,
`--no-kactivities` and `--exit-with-session=/usr/libexec/baander-tv-client`. It starts no Plasma session or panel.
The launcher exports `XDG_SESSION_DESKTOP=baander-tv` and `BAANDER_TV_KIOSK=1` for the qualification probe,
`XDG_CURRENT_DESKTOP=KDE` and `KDE_FULL_SESSION=true` for the client's KWin colour-management check, and
`XDG_SESSION_TYPE=wayland`. KWin restores output configuration, HDR included, from its stored configuration;
whether that works without Plasma is a box check, and applying the stored configuration with `kscreen-doctor` in the
session script is the fallback. The client wrapper runs `/usr/bin/baander` and restarts it after two seconds when it
exits with a non-zero status or is killed; a clean exit (status 0) ends the session. The SDDM drop-in logs the
`baander` user into `baander-tv-session.desktop` and sets `Relogin=true`, so SDDM starts the session again after it
ends. No desktop or panel is installed or started by the package.

The package's `%pre` script creates the system user and group `baander`; the sysusers file repeats the user
definition, the tmpfiles file creates `/var/lib/baander`, `/var/lib/baander/.config` and
`/var/lib/baander/.config/baander` with mode `0700` owned by `baander`, and `%post` adds `baander` to the `tss`
group when that group exists. On
Tumbleweed `/dev/tpmrm0` is `root:tss` with mode `0660`, so the client can open the TPM resource manager through its
group membership; the CEC udev rule gives `/dev/cec0` to `baander`. The package requires `kwin6`,
`libkscreen6-plugin` (for `kscreen-doctor`), `sddm`, `dbus-1-daemon`, `v4l-utils` (for `cec-ctl`),
`gpm` (for `inputattach`), `system-user-tss` and `libvulkan1`.

`/var/lib/baander/.config/baander/box.conf` is a `%config(noreplace)` file with mode `0664` owned by
`root:baander`: the owner sets `server_url` to the Bånder server's base URL (the `APP_URL` origin), and can set
`device_name`, `refresh_rate_matching`, `cec_device` and `cec_physical_address`. The `baander` user owns the
configuration directory, so the settings of the TV mode save `refresh_rate_matching` and the TV server setup screen
saves `server_url` through atomic renames without write access to `/etc`.

`bash ui/qt/packaging/tests/check-packaging.sh` checks the packaging sources, script syntax, desktop entries,
config keys, modes and spec contents without `rpmbuild`; `ctest` runs it as `tst_packaging`. A clean Tumbleweed VM
install and boot, SDDM autologin, KWin's output-configuration restore, the TPM and CEC device permissions, killing
the client and the box qualification run remain VM and box checks.

## Desktop packaging and release

The `app` target carries platform packaging metadata: on macOS it builds a `baander.app` bundle from `src/app/Info.plist.in` with bundle name, identifier `app.baander`, version, copyright and `app.baander.icns`; on Windows it builds a GUI-subsystem executable with `src/app/baander.rc.in` carrying the product version strings and `app.baander.ico`. `main.cpp` handles `--help`/`--version` before creating `QApplication`, and on Windows attaches the parent console (`AttachConsole`/`CONOUT$`) so those options print when launched from a terminal. `ui/qt/icons/` contains the SVG, ICO and ICNS app icons generated from the cassette artwork.

`bash ui/qt/packaging/build-macos.sh --media-prefix DIR` builds a DMG from an existing macOS CMake build. It requires a native media prefix with valid LGPL/Apache provenance and copies the `.app` bundle and the browser view for books. `macdeployqt` then collects what both link into `Contents/Frameworks`: Qt, the media libraries and those from Homebrew or MacPorts. The script goes through every program and library of the bundle and stops when one needs a library that neither the bundle nor macOS has, or a later macOS than `Info.plist` names. It copies `LICENSE.md`, the Geist and Noto OFL texts, `Lucide-LICENSE.txt`, the media provenance and the licences of the third-party libraries into the bundle, and creates `baander-<version>-macos-<arch>.dmg` with an Applications link. `--sign-identity` codesigns with hardened runtime; `--notary-profile` submits with `notarytool` and staples the result; without an identity the script uses an ad-hoc signature. `QtWebEngineProcess` is signed with the entitlements that Qt ships for it, since the hardened runtime otherwise keeps it from making code at run time, and the framework and the bundle around it are signed again after it.

`powershell -ExecutionPolicy Bypass -File ui/qt/packaging/build-windows.ps1 -BuildDir BUILD -MediaPrefix PREFIX -OutputDir DIR -Version VERSION` builds the portable Windows package. It finds `windeployqt`/`windeployqt6`, stages `baander.exe` and `baander-book-view.dll` with Qt's deployed DLLs and plugins, Qt WebEngine among them, copies the media prefix's `bin/*.dll`, and then goes through every program and library of the package: what one of them loads at its start is copied from MSYS2, until only Windows' own libraries are left, and a library that neither has stops the script. It adds the license texts, those of the MSYS2 libraries by package among them, writes `baander-<version>-windows-x64.zip`, and with `-Installer` configures and compiles the per-user Inno Setup script from `packaging/windows/installer.iss.in` into `baander-<version>-windows-x64-setup.exe`. Run it from an MSYS2 UCRT64 shell. `check-packaging.sh` checks the icons, CMake metadata, CLI source, packaging scripts, installer template and workflow without running macOS or Windows tools.

`check-start-macos.sh DMG` and `check-start-windows.ps1 -Zip ZIP -Setup SETUP` start the client from finished packages with a search path that holds the system's folders alone, and print the report of `baander --check-start FILE`. That option opens the desktop window without the settings and keys of the user, waits for the first screen to be drawn, and says whether the window, the fonts of the app, libmpv, the view for books and gamepads work. On a machine without a graphics card the Windows script takes a folder with Mesa's `opengl32.dll` (`-SoftwareRenderer`), which it lays beside the copy under test.

`.github/workflows/qt-packages.yaml` builds, tests and packages the client for three targets:

| Target | Machine | Compiler and Qt | Third-party libraries | Packages |
| --- | --- | --- | --- | --- |
| Windows, x64 | `windows-latest` | GCC and Qt of MSYS2 UCRT64 | MSYS2 | installer, ZIP |
| macOS 15 and later, Apple chip | `macos-15` | Apple Clang, Qt's own build | Homebrew | DMG `arm64` |
| macOS 15 and later, Intel chip | `macos-15-intel` | Apple Clang, Qt's own build | MacPorts | DMG `x86_64` |

Each target builds the media prefix or restores it, builds the client with all tests, runs them, makes its packages and starts the client from them. Only then does it offer the packages for download, for seven days. They are trial packages: unsigned, and named `0.1.0-trial.<run>.g<commit>` after the run and the commit, which `baander --version` shows too. The [native client guide](../../docs-book/part-2-developer-guide/development/native-client.md#trial-packages) says how to open one.

On a `v*` tag, or when started by hand with an existing `vMAJOR.MINOR.PATCH[-prerelease]` tag as the `tag` input, the packages carry that version, a further job builds the Linux RPMs, and `publish-release` attaches all of them with `SHA256SUMS.txt` to a GitHub release. Tags containing a hyphen are prereleases. Such a run restores no cache for the three targets. Optional macOS signing uses the `QT_MACOS_CERTIFICATE_P12`, `QT_MACOS_CERTIFICATE_PASSWORD`, `QT_MACOS_SIGN_IDENTITY`, `QT_MACOS_NOTARY_APPLE_ID`, `QT_MACOS_NOTARY_TEAM_ID` and `QT_MACOS_NOTARY_PASSWORD` secrets. Store them in a GitHub environment named `qt-release` that is limited to `v*` tags, never as secrets of the repository: every other run would then have them on its machine. Start a signed release by hand with the tag as the ref of the run. Without the secrets the DMGs are ad-hoc signed and not notarized.

## CI

The `qt-client-quality` job in `.github/workflows/ci.yaml` runs in an openSUSE Tumbleweed container, the distribution
the TV box runs. It installs the build packages and the runtime libraries FFmpeg and libmpv load, downloads the
media prefix that the job `qt-media-prefix` hands it, checks the prefix's FFmpeg and libmpv features with
`docker/ffmpeg/qt-media-check.sh`, checks the route manifest, builds the client against the prefix and runs `ctest`.
`qt-media-prefix` takes the prefix from GitHub's cache or the Forgejo generic package, and builds the `qt-media-dist`
stage when neither has it; see
[The media prefix of the Qt client](../../docs-book/part-2-developer-guide/contributing/continuous-integration.md#the-media-prefix-of-the-qt-client).
The job needs `libopenssl-devel` for `core`, `qt6-websockets-devel` for the live member sockets,
`tpm2-0-tss-devel` to build the TPM backend, `SDL3-devel` for the gamepad backend, `qt6-quickcontrols2-devel` and
`qt6-declarative-imports` for the desktop Qt Quick Controls Basic kit, and the FFmpeg/libmpv runtime packages listed in the job's zypper
install step (matching `docker/ffmpeg/qt-media-runtime-packages.txt`). The CI selection (`php scripts/test.php select`)
assigns changes under `ui/qt` to these two jobs alone, and changes under `ui/design-tokens` or to `openapi.json` select them
along with the jobs that already read them.
