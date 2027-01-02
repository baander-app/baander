# Native Client

Bånder's native client for computers and the TV box lives in `ui/qt/`, and most of this page
is about it; the [Android app](#the-android-app) is a project of its own. The Qt client is one
C++26 process built with Qt 6.12 and hosts two shells over the same `AppController`: a
resizable desktop window with the web app's layout, and a full-screen TV shell driven by a
remote. Switching shells changes which window is visible; playback, the queue, lyrics and live
sessions stay in the process. The [client README](../../../ui/qt/README.md) describes the layers,
engines, builds and packaging in detail. The rules that later native clients share with it
are in the [client core](client-core.md), a C++ library without Qt.

## What the two modes offer

The desktop window has the web app's pages for music, movies, TV series, playlists, parties,
radio, settings and administration, and plays audiobooks with the web app's controls. It adds three things:

- **Downloads.** Movies and episodes are fetched as files that play without the server
  ([Offline Downloads](../../part-1-operator-guide/media/offline-downloads.md)).
- **The system's media controls and tray.** Media keys and the media controls of Linux, Windows
  and macOS steer what plays. On a desktop that shows the client's tray icon, the music goes on
  after the window is closed; without one, closing the window ends the client.
- **Output.** A listener chooses the audio device. With all sound processing off, the client asks
  the device for the source's own format; that has not been checked on real hardware.

The TV mode fills the screen and is driven by a TV remote, a gamepad or the arrow keys. The remote
of the TV itself needs a USB HDMI-CEC adapter on the computer, as
[TV Box](../../part-1-operator-guide/tv-box/README.md#before-you-start) describes. The members
of a household share it: each signs in by approving a short code or a QR code from a phone or the
web app, a picker asks who is listening, and a member can lock their entry with a PIN. Several
members chosen together share their progress in a movie or series. Another device can send its
playback to the TV, as [A send to a shared device](client-core.md#a-send-to-a-shared-device)
describes. Besides music, movies and TV it has radio, and podcasts and audiobooks for a member who has
a library of them. Its search shows a row for each of these kinds as soon as the server has answered
for that kind: albums, artists, songs, movies, series, podcasts and their episodes, audiobooks with
their authors and series, and radio stations. It has no administration, downloads, parties or magazines.

The desktop window cannot ask for a passkey, so an account without a password signs in in the web
app instead. The TV mode takes such an account, because its sign-in is approved in the web app.

## Getting the client

There is no download yet. The [release workflow](#packaging-and-release-builds) that will attach
packages to a GitHub release has not run, so whoever wants the client today builds it from a
checkout, as the next section shows. It runs on Linux. The package for a
[TV box](../../part-1-operator-guide/tv-box/README.md) comes from the same checkout, through
`ui/qt/packaging/build-rpm.sh`.

## Build and start

The Qt client builds without the media prefix; video and music playback through
libmpv require a native prefix built with `docker/ffmpeg/build-qt-media-native.py`
on macOS or Windows, or `ui/qt/cmake/build-qt-media.sh` on Linux. Build and start
the client from the repository root:

```sh
cmake -S ui/qt -B ui/qt/build -G Ninja
cmake --build ui/qt/build
ui/qt/build/src/app/baander --mode desktop
ui/qt/build/src/app/baander --mode tv
```

The `--mode` option selects the shell for that launch without storing it. Without
it, the client uses the last saved mode, or desktop for an ordinary session and TV
when `BAANDER_TV_KIOSK=1` or the `baander-tv` session is set. `--help` and
`--version` print and exit before a window is created.

## Shared engines

`MusicEngine` shows the client core's `MusicPlayback` to QML. The core keeps the queue and
builds the member's custom DSP chain from the saved audio preferences, so the desktop, TV
shell and web player choose the same equalizer bands, parametric filters, dynamics, stereo
width, crossfeed, loudness contour and normalisation. `MpvMusicPlayer` plays what the core
names in libmpv, with gapless prefetch and crossfade.
`VideoPlaybackEngine` plays video through the client core's `VideoPlayback`. While the picture
fills the screen, it matches the display's refresh rate to the video at the same resolution, and
restores the previous rate when the film leaves full screen or ends. A film
in the desktop shell opens inside the app's window, drawn by `MpvVideoSurface` through a
libmpv OpenGL render context. In full screen and in the TV shell, Linux uses mpv's native
output window with the controls in a LayerShellQt overlay; macOS, Windows and Linux without
LayerShellQt or Vulkan keep the render context. `LyricsModel` shows the lyrics that the
client core reads and parses, and the active line for the current playback position.
`MusicEngine::audioAnalysis` measures the played music while `DesktopVisualizer` is on
screen: the levels of 31 third-octave bands, RMS levels and momentary loudness. Paused and
bit-perfect playback have no measurement, and the bar modes then show the configured
equalizer response.

## Books

A book in the format EPUB keeps the design of its publisher. The engine in `ui/book-view` lays it out
in a browser view, for which the client uses Qt WebEngine. The view is a library of its own,
`baander-book-view`, which the client loads with the first book. The client links nothing of Qt
WebEngine, because the TV mode is the same program and is installed without it. The core's `BookReader`
decides what the engine shows. The [README of the Qt client](../../../ui/qt/README.md#books) has the
details, and what the view may fetch and run.

## Responsive updates

The client keeps position and artwork work proportional to what the user can see:

- `MpvPlayer` observes mpv's `time-pos` through libmpv. `publishPosition()` coalesces
  those property events into at most one `positionChanged` emission per 100 ms, so
  QML bindings for the progress bar, time labels, lyrics line and viewing-progress
  reporter do not run for every mpv update. `position()` still reads mpv's current
  property directly, and load, seek and stop clear any pending value so a jump is
  shown immediately.
- `ServerPicture` draws the covers and posters of both modes. It asks for each image in
  the size of its item on the screen. `DesktopImageProvider` scales a decoded image to
  that size before caching it by source URL and size, so grids and lists keep
  display-sized covers instead of full-resolution decodes for every tile. A picture
  whose item has scrolled away is cancelled, also while the server is preparing it.
- The rows, grids and lists of the TV mode hold only the items near their window.
- `DesktopVisualizer` animates its particle mode with a 50 ms timer only while it is
  visible, active, playing and in particle mode. The full-screen lyrics overlay
  marks its background visualizer inactive while hidden, and response-based modes
  repaint on their model or playback changes instead of running the timer.
- `LyricsModel` skips the active-line search when no synced lines are loaded, and
  returns immediately when the position or state has not changed.

## Packaging and release builds

The CMake application target carries the platform bundle metadata: a macOS
`Baander.app` bundle with `Info.plist` values from `ui/qt/src/app/Info.plist.in`, the
`app.baander.icns` icon and `macdeployqt` deployment, and a Windows GUI executable
with a version and icon resource from `ui/qt/src/app/baander.rc.in`. The Linux TV
box package remains the RPM built by `ui/qt/packaging/build-rpm.sh`; the TV box
installs it and reads `server_url` from the `baander` user's XDG config file,
`/var/lib/baander/.config/baander/box.conf`, before the first boot. The same script
builds `baander-books`, the browser view for books. It requires Qt WebEngine and
`baander-tv` of the same version. On macOS and Windows the view is part of the package.

`ui/qt/packaging/build-macos.sh` builds a DMG from an existing macOS build and media
prefix. `macdeployqt` collects Qt and the other libraries in the bundle, and the script
stops when a program or library of the bundle needs one that neither the bundle nor
macOS has, or a later macOS than the app names. It adds the license texts and signs with a
Developer ID identity when `--sign-identity` is supplied; `--notary-profile`
submits and staples the DMG. Without an identity the bundle receives an ad-hoc
signature. `ui/qt/packaging/build-windows.ps1` builds a portable ZIP with
`windeployqt`, the media DLLs, what these need from MSYS2 and the licenses, and
optionally compiles the per-user Inno Setup installer from
`ui/qt/packaging/windows/installer.iss.in` when `-Installer` is given; neither needs
administrator rights. Both kinds of package can be started for a check:
`check-start-macos.sh` and `check-start-windows.ps1` run `baander --check-start` from
them, where none of the build's tools are in reach, and print which parts of the client
work.

`.github/workflows/qt-packages.yaml` does all of this on GitHub's Windows machine and on
its Macs with an Apple and an Intel chip: it builds the media prefix and the client, runs
the tests, makes the packages and starts the client from them. On a `v*` tag, or when it is
started by hand with an existing tag, it also builds the Linux RPMs and attaches
everything with `SHA256SUMS.txt` to a GitHub release. A tag containing a hyphen is marked
as a prerelease. The [client's README](../../../ui/qt/README.md#desktop-packaging-and-release)
lists the targets and the secrets for signing on macOS. No release has been made yet.

### Trial packages

A run of `qt-packages.yaml` offers the packages of every target that passed on its page,
under "Artifacts", for seven days: an installer and a ZIP for Windows 10 and 11, and a DMG
each for Macs with an Apple chip (`arm64`) and with an Intel chip (`x86_64`), from macOS 15
on. GitHub asks for a login before the download. They are not releases. Their name carries
the number of the run and the commit, as in `0.1.0-trial.42.g1a2b3c4d5`; `baander --version`
shows it too, so name it in a report.

Nobody has signed them, and both systems say so at the first start:

- **macOS.** Drag Bånder from the DMG into Applications and open it. macOS refuses. Open
  System Settings, go to Privacy & Security, scroll to Security and choose "Open Anyway"
  within an hour of the attempt. Later starts need nothing. After each new package macOS
  may ask for the password of the login keychain before Bånder can read its key, because
  without a signature it takes every build for another program.
- **Windows.** "Windows protected your PC" appears. Choose "More info" and then "Run
  anyway". A computer with Smart App Control switched on runs no unsigned program.

## The Android app

`ui/android/` holds the app for Android phones, tablets and TVs: Kotlin with Jetpack Compose,
Media3 for playback, and the same [client core](client-core.md) as the Qt client. Its
[README](../../../ui/android/README.md) describes the modules, the build and the tests.

A tag `android-v*` releases it through `.github/workflows/android-release.yml`, apart from
the `v*` tags of the Qt client, so that no two workflows write to one GitHub release:

- **Two jobs.** `build` runs Gradle and knows nothing of the signing key. `sign` gets the key
  from the GitHub environment `android-release`, which only these tags can use, and runs
  `apksigner` but no Gradle. It signs only the APK whose SHA-256 `build` has reported.
- **One key.** `ui/android/packaging/release-certificate.txt` records the SHA-256 of the
  key's certificate. An APK signed with another key gets no further than a draft, and the run
  fails.
- **One APK.** It carries the libraries for `arm64-v8a`, `armeabi-v7a` and `x86_64`, and R8
  has shrunk and renamed its code. `packages/baander-client-core/kotlin/consumer-rules.pro`
  keeps the classes that native code finds by name.

`PublicationWorkflowTest` runs the scripts of the signing job with stand-ins for `apksigner`
and `gh`, and fails when a job that runs Gradle names a secret of the key. The workflow has
not run on GitHub yet. The README has the steps of a release, of making the key, and of what
to do when it is lost or leaks.
