# Bånder Android client

One native Kotlin app for phones, tablets and Android TV, drawn with Jetpack Compose. It is in development: the app
starts, shows its name and has no features yet.

The rules of playback, sign-in, members and downloads are in the
[client core](../../packages/baander-client-core/README.md), a C++ library that the native clients share. This project
draws, navigates and supplies what Android offers.

## Modules

| Module | Scope |
|---|---|
| `app` | `MainActivity`, the manifest, the launcher icon and the TV banner; platform services and screens |
| `design` | theme, icons and controls in Bånder's design language; empty so far |
| `playback` | the player, the playback service and what the device can decode; empty so far |

The Kotlin layer of the client core belongs beside the core, in `packages/baander-client-core/kotlin`.
`settings.gradle.kts` says how it joins this build.

The application id and the package are `app.baander`. The app runs on Android 9 (API level 28) and newer, on
`arm64-v8a`, `armeabi-v7a` and `x86_64`. One manifest serves every device: neither a touchscreen nor Android's TV
feature is required, and the activity stands in the launchers of phones and of TVs.

## Build and test

Set `ANDROID_HOME` to an Android SDK whose licence is accepted; Gradle installs the platform and the build tools that
the project names. Any JDK that runs Gradle can start the build. The build itself runs on JDK 21, which Gradle downloads
when the machine has none (`gradle/gradle-daemon-jvm.properties`).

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

## Versions

`gradle/libs.versions.toml` pins every version, the NDK and CMake for the native module included. Three of them depend
on each other:

- Kotlin 2.5.0 [names](https://kotlinlang.org/docs/gradle-configure-project.html) the Android Gradle Plugin up to 9.4.1
  and Gradle up to 9.8.1 as tested, so the newer plugin 9.5 stays out until Kotlin covers it.
- With plugin 9.4.1, Gradle 9.8.1 reports a deprecated call of the plugin and Gradle 9.7.1 reports none.
- Compose 1.13 compiles only against the platform of API level 37.1. The app targets API level 37.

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

## No Material

Every control is Bånder's own, so the app contains no Material components. The build fails when a compile or runtime
classpath holds `androidx.compose.material*` or `androidx.tv:tv-material`, also when another library brings them
along, and names the library and the module. The rule includes `androidx.compose.material3.adaptive`, which this app
does not use.

## CI

`android-client-quality` in `.github/workflows/ci.yaml` builds the app and runs `check` in an openSUSE Tumbleweed
container. The CI selection assigns changes under `ui/android` to this job alone, and changes to `ui/design-tokens`,
`packages/baander-client-core` or `packages/baander-audio-core` select it along with the jobs that already read them.
`android-emulator.yml` runs the instrumented tests on a phone and a TV emulator, on GitHub only.
