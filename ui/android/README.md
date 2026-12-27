# Bånder Android client

One native Kotlin app for phones, tablets and Android TV, drawn with Jetpack Compose. It is in development: on a phone
or tablet it finds a server, signs in and has its settings, and it plays nothing yet. On a TV it only shows its name.

The rules of playback, sign-in, members and downloads are in the
[client core](../../packages/baander-client-core/README.md), a C++ library that the native clients share. This project
draws, navigates and supplies what Android offers.

## Modules

| Module | Scope |
|---|---|
| `app` | `MainActivity`, the manifest, the launcher icon and the TV banner; in `platform` what Android offers to the client core; in `core` how the pages reach it; the pages in `start`, `library` and `settings` |
| `design` | theme, text, icons and controls in Bånder's design language, for touch and for a remote |
| `playback` | `Media3Player`, which plays music and radio with ExoPlayer as the client core orders, and what the device can decode; in `service` what keeps music playing outside the app |
| `client` | the Kotlin layer of the client core with its native library; it lives beside the core, in `packages/baander-client-core/kotlin` |

The application id and the package are `app.baander`. The app runs on Android 9 (API level 28) and newer, on
`arm64-v8a`, `armeabi-v7a` and `x86_64`. One manifest serves every device: neither a touchscreen nor Android's TV
feature is required, and the activity stands in the launchers of phones and of TVs.

## Build and test

Set `ANDROID_HOME` to an Android SDK whose licence is accepted; Gradle installs the platform, the build tools, the NDK
and the CMake that the project names. Any JDK that runs Gradle can start the build. The build itself runs on JDK 21,
which Gradle downloads when the machine has none (`gradle/gradle-daemon-jvm.properties`).

The tests of `client` run on this computer with a native library of their own. They need CMake, Ninja and a C++
compiler on the `PATH`, as the
[client core](../../packages/baander-client-core/README.md#build-and-test) does.

```sh
cd ui/android
./gradlew assembleDebug check
```

The APK is `app/build/outputs/apk/debug/app-debug.apk`. `check` runs lint and the tests that need no device.

`./gradlew connectedCheck` runs the instrumented tests on every connected device. To try them on emulators without
touching your own virtual devices:

```sh
export ANDROID_AVD_HOME="$(mktemp -d)"
sdkmanager 'system-images;android-36;default;x86_64' 'system-images;android-36;android-tv;x86_64'
avdmanager create avd --name phone --package 'system-images;android-36;default;x86_64' --device pixel_8
avdmanager create avd --name tv --package 'system-images;android-36;android-tv;x86_64' --device tv_1080p
emulator -avd phone -no-window -no-audio -no-snapshot
```

The phone's image has no Google services. Google publishes no TV image of this version without them.

The tests of `app/src/androidTest` bring their own small server. `CertificateTest` puts an authority where Android
keeps those that a person has installed. That takes `su`, which the phone's image has. The TV's image has none, and
the tests are skipped there.

The tests of `playback` play short files from `playback/src/androidTest/assets`. `scripts/make-test-songs.sh` makes
them with FFmpeg, and its comments say what is in them.

## What the client core gets from Android

`PlatformServices` in `app/src/main/kotlin/app/baander/platform` supplies the client core. `RunningClient` holds a
client together with the thread it works on.

- **Network.** The app has one `OkHttpClient`, `BaanderApplication.http`. The core's requests and the live connection
  use it, and so does the player, so that all of them trust the same servers. The app accepts `http` and the
  authorities that the owner of the device has installed, because people run the server themselves.
- **Local network.** Since Android 17 an app needs the permission `ACCESS_LOCAL_NETWORK` to reach a device at home.
  Without it a connection only runs out of time. `LocalNetwork` tells whether an address is one of those, and the
  failure of a request then names the permission.
- **Storage.** Each entry is a file in `noBackupFilesDir`. A new version replaces the old one in a single step. No
  backup and no transfer to a new device takes the app's files, since a sign-in cannot be used without its key.
- **Keys.** Android's key storage makes the keys and signs with them. No key exists anywhere else, and a sign-in on a
  device where that storage fails says so.

## Pages of a phone or tablet

`App` shows one of three things, by the state `session` of the client core: the way to a sign-in while nobody is signed
in, the page about an unconfirmed email address, or the pages of the account. Each of the two ways has its own stack of
pages in Navigation 3, which `PageStack` draws with the motion of the design. "Another server" lays the way to a server
over the account's pages, and Back leads back to them.

- **Client.** `BaanderApplication.core` is the one client core of the app. It belongs to the application, so turning the
  device neither signs in again nor interrupts a sign-in.
- **State.** The models of the pages are Android view models. They call the core by the names of
  [its README](../../packages/baander-client-core/README.md#names), through the interface `ClientCore`, and show its
  sentences as they come. A test answers in place of the core with `FakeCore`.
- **Passwords and codes.** They are only in the memory of `StartModel`. When Android ends the app while a person
  fetches a code, the email address and the server are there again and the password is not. While a password is shown,
  and on the page of the code, the window is secure: no screenshot and no list of recent apps shows it.
- **Home network.** `ServerSearch` asks the local network for servers while the list is on the screen. Before the app
  checks an address it resolves the name itself. An address at home then asks for the permission "Nearby devices", and
  the page about it opens when a person has refused that.

## Playing in the background

`PlaybackKeeper` in `playback/src/main/kotlin/app/baander/playback/service` follows the states `playback` and
`playback.devices` of the client core and does what Android expects of an app that plays. It lives as long as the
client. `PlaybackService` is the foreground service with the media session, and shows what the keeper says.

- **Sound of others.** The keeper asks Android for the audio focus when music or a film begins here. In a call it pauses,
  and the music goes on by itself afterwards. Another app that plays music, and headphones that are unplugged, pause it
  until somebody presses play.
- **Service.** It is in the foreground while music plays, waits for the server or is held by a call. Media3 takes a
  service out of the foreground when its player does not want to play, so the session's player says in all these cases that
  it wants to. A film has no service and no controls in the notification, and pauses when the app is left.
- **Connection.** The live connection is open while the app is visible or music plays. It also stays open, for three
  minutes at most, while playback moves to or from this device. In all other cases the keeper calls `live.pause`, and the
  account's other devices no longer list this one.
- **Play button after a restart.** Headsets and the card in Android's quick settings can start the app. It opens the
  connection first, waits up to ten seconds for the place where the music stood, and then plays. When the account's
  music has moved to another device meanwhile, nothing plays.
- **Other apps.** Only Android itself, what Android trusts to control media, such as a watch, and this app may connect to
  the session. Any other app would read there what the person listens to.
- **Network.** The keeper calls `network.changed` when the client begins, when the device moves to another network, and
  when the present one begins or ceases to cost something.

`BaanderApplication.playback` makes the keeper. A page asks for it in `onCreate`, because the keeper counts the
activities that appear from then on.

Since Android 17 an app is silenced without an error when it plays from the background without a foreground service that
began while the app was visible or by a person's press of a button. To see such a failure, run
`adb shell cmd audio set-enable-hardening throw` and look for `AudioHardening` in `adb logcat`. An instrumented test is
no proof here, because Android treats its process as one in the foreground. Start the page of the test app from a shell
instead, without the test:

```sh
./gradlew :playback:installDebugAndroidTest
adb shell am start -n app.baander.playback.test/app.baander.playback.service.PageActivity --es songs gold-60,silver-60
```

It plays tones of 60 seconds in a circle.

## Measure a device

A debug build has a second icon, "Bånder diagnostics". Its page signs in to a server and shows how long the live
connection has been open. **Measure** then shows how long 100 signatures and the hash of a PIN take, how fast 50
covers load, and how long a pause and an operation of the client core wait meanwhile. The page has a sign-in of its
own, apart from that of the app, and is not in a release build.

## Versions

`gradle/libs.versions.toml` pins every version, the NDK and CMake for the native module included. Three of them depend
on each other:

- Kotlin 2.5.0 [names](https://kotlinlang.org/docs/gradle-configure-project.html) the Android Gradle Plugin up to 9.4.1
  and Gradle up to 9.8.1 as tested, so the newer plugin 9.5 stays out until Kotlin covers it.
- With plugin 9.4.1, Gradle 9.8.1 reports a deprecated call of the plugin and Gradle 9.7.1 reports none.
- Compose 1.13 compiles only against the platform of API level 37.1. The app targets API level 37.

Media3 is at the release candidate 1.12.0-rc02, because 1.11 cannot join every two songs without a gap. It cuts 529
samples too many from the start of an MP3 file that LAME has made, and it plays the padding at the end of an AAC file
that FFmpeg has written. Take 1.12.0 as soon as it is out.

## Dependency checksums

`gradle/verification-metadata.xml` holds the SHA-256 of every plugin and library that the build loads, and Gradle stops
when a file differs or is missing there. No advisory audit covers these dependencies, so read what changes in this file
when you change a version. After such a change, connect a device and run:

```sh
GRADLE_USER_HOME="$(mktemp -d)" ./gradlew --write-verification-metadata sha256 assembleDebug assembleDebugAndroidTest assembleRelease check connectedCheck
```

The empty Gradle home matters: from a filled one Gradle leaves out parent POMs that it has read before, and the build
then fails on the next machine. Gradle adds the new checksums and keeps the old ones, so delete the entries that
nothing uses any more. The file was written on Linux; a build on macOS or Windows needs the checksum of its own
`aapt2`.

## Design

`design` holds every control of the app on Compose foundation. [`ui/DESIGN.md`](../DESIGN.md#phone-tablet-and-tv-apps)
has the rules for phones, tablets and TVs. `BaanderTheme` goes around the content of each window and gives it the
colors, the text sizes and the form of the device.

What the project has already comes from there and has no second copy here:

- **Colors, text sizes and measures** are in `ui/design-tokens/build/android/Theme.kt`, which the module compiles from
  that folder. Run `node build.mjs` in `ui/design-tokens` after a change of the tokens.
- **Fonts** are the variable `Geist.woff2` and `GeistMono.woff2` of `ui/qt/fonts`. Android loads no WOFF2, so the build
  turns them into TrueType with `buildSrc/src/main/java/app/baander/fonts/Woff2.java`. Other scripts use the fonts of
  the device.
- **Icons** are Lucide's. `node ui/android/scripts/generate-lucide-icons.mjs` writes `Lucide.kt` from the web client's
  installed `lucide-react`. The script lists the icons in use.

### Screenshots

The tests of `design` and of the pages in `app` run on the host. Robolectric draws with Android's own graphics code, and
Roborazzi compares the result with the pictures in `src/test/screenshots` of each module. `design` has each group of
controls in dark and light, at 100 and 200 percent text, without and with focus. `app` has each page at both text sizes,
on a phone in dark and light and on a tablet in dark. `check` fails when a picture differs, and
`build/outputs/roborazzi` of the module then holds the old and the new one side by side.

After an intended change, record the pictures on Linux on x86-64 and look at each one that changed before you commit it:

```sh
./gradlew :design:recordRoborazziDebug :app:recordRoborazziDebug
```

## No Material

Every control is Bånder's own, so the app contains no Material components. The build fails when a compile or runtime
classpath holds `androidx.compose.material*`, `androidx.tv:tv-material` or `com.google.android.material`, also when
another library brings them along, and names the library and the module. The rule includes
`androidx.compose.material3.adaptive`, which this app does not use.

## CI

`android-client-quality` in `.github/workflows/ci.yaml` builds the app and runs `check` in an openSUSE Tumbleweed
container. The CI selection assigns changes under `ui/android` to this job alone, and changes to `ui/design-tokens`,
`packages/baander-client-core` or `packages/baander-audio-core` select it along with the jobs that already read them.
`android-emulator.yml` runs the instrumented tests on a phone and a TV emulator, on GitHub only.
