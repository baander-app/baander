# Bånder Android client

One native Kotlin app for phones, tablets and Android TV, drawn with Jetpack Compose. It is in development: on a phone
or tablet it finds a server, signs in, shows the library, searches it, plays music, radio, films, audiobooks and
podcasts, opens magazines, newspapers, comics and EPUB books, controls the person's other devices, lists the person's
notifications and has its settings. On a TV it does the same, but for what is read, the audiobooks, the podcasts and the
notifications, for the members of a household, whose phones can send films and music to it.

The rules of playback, sign-in, members and downloads are in the
[client core](../../packages/baander-client-core/README.md), a C++ library that the native clients share. This project
draws, navigates and supplies what Android offers.

## Modules

| Module | Scope |
|---|---|
| `app` | `MainActivity`, the manifest, the launcher icon and the TV banner; in `platform` what Android offers to the client core; in `core` how the pages reach it; in `shell` what stands around the pages of a tablet; the pages of a phone or tablet in `start`, `library`, `reading`, `books`, `listening`, `notifications`, `search`, `playing`, `viewing` and `settings`, and those of a TV in `tv` |
| `design` | theme, text, icons and controls in Bånder's design language, for touch and for a remote |
| `playback` | `Media3Player`, which plays music and radio with ExoPlayer as the client core orders, and what the device can decode; in `video` the same for films, and `FilmPicture`, which shows one on a page; in `service` what keeps music playing outside the app |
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
[client core](../../packages/baander-client-core/README.md#build-and-test) does. `check` also needs Node.js.

```sh
cd ui/android
./gradlew assembleDebug check
```

The APK is `app/build/outputs/apk/debug/app-debug.apk`. `check` runs lint and the tests that need no device.

A release is built differently: R8 removes and renames the code that nothing calls by name, so a mistake in its rules
shows only in that build. After a change in `packages/baander-client-core/kotlin/consumer-rules.pro` or of a library,
build the minified app, sign it with the debug key that Gradle has made, and try it:

```sh
./gradlew :app:assembleRelease
"$ANDROID_HOME"/build-tools/36.0.0/apksigner sign --ks ~/.android/debug.keystore --ks-pass pass:android \
    --out /tmp/minified.apk app/build/outputs/apk/release/app-release-unsigned.apk
adb install /tmp/minified.apk
```

With `XDG_CONFIG_HOME` set, Gradle keeps the debug key in `$XDG_CONFIG_HOME/.android` instead of `~/.android`. Remove a
debug build from the device first, since Android sees another key in it.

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

The tests of `playback` play short files from `playback/src/androidTest/assets`. `scripts/make-test-songs.sh` and
`scripts/make-test-films.sh` make them with FFmpeg, and their comments say what is in them.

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

## Films

`playableVideo` tells the server what the decoders, the sound output and the screen of the device take, so the server
sends the original file or makes a stream. The description has one size and one depth of color for all codecs.
`FilmPlayer` compares each file with the decoder it needs and refuses one that is too much for it, for example H.264
with ten bits for a color. The client core then has the server encode that film.

- **Picture.** `FilmPicture` is a composable with a `SurfaceView`, which shows HDR and takes each picture from the
  decoder. Its callbacks come on the main thread, and the player works on the thread of the client. When Android takes
  the surface away, the main thread waits up to two seconds until the player has let go of it.
- **Tracks.** ExoPlayer knows no stream index of FFmpeg and leaves out tracks that it cannot read. `placeOf` finds the
  chosen one by its place, codec, language and channels. When two could be meant it finds none, and the server makes a
  stream with the right one.
- **Subtitles.** A text arrives as a WebVTT file, and `FilmPicture` draws it with the text sizes of the design. A
  subtitle that is a picture, such as PGS, comes from the film's file and stands where the disc had it. The server draws
  ASS and SSA into the picture. After a jump into the middle of a PGS subtitle, the next one is the first to appear.
- **Waiting.** A part of a stream that the server has not made yet is answered with 503 and a time. The player asks again
  after that time, for up to 90 seconds. After any other failure it plays what it has and gives up, and the core asks for
  the film again or waits for the server.
- **TV.** The app asks for the frame rate of the film, and Android changes the screen as far as its setting "Match content
  frame rate" allows. The rate comes from the film's file. A stream of the server does not name it.

`FilmPage` in `app/src/main/kotlin/app/baander/viewing` is the page around the picture. It is dark in every look.

- **Coming and going.** `FilmDoor` follows the state `video` of the client core. It opens the page when a film begins on
  this device or goes on, whoever has asked for that, and closes it with the film. A film that plays on another device
  opens nothing. When a person leaves the page, the film pauses and stays open, and one that is over or has failed closes.
- **Three layouts.** In a window that is taller than wide the picture stands above its page. A window under 480 dp of
  height, such as that of a turned phone, shows the picture alone, and a tap brings the controls. Any other window of
  768 dp or more has the picture beside its page, and a narrower one has it above.
- **Turning.** "Fill the screen" asks Android for the other direction. Once the phone is held that way, the screen follows
  the phone again. Android 16 and newer ignore such a request on a screen of 600 dp or more in both directions, so the
  button is missing there.
- **After a restart.** The page keeps which movie or episode was open. When Android has ended the app meanwhile, the
  client core has nothing open, and the page offers Resume and Start over from the position that the server has.

A TV has a page of its own for the film, see [Pages of a TV](#pages-of-a-tv).

The countdown to the next episode begins with the credits. It needs a server that has found where they begin, and
"Skip intro" one that has found the intro.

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
- **What was read.** A page keeps what it shows while the core reads that again, for example when a person comes back to
  the app. If this second read fails, a notice with "Try again" lies over the page. Only an answer that the item is gone
  or not allowed (404 or 403) replaces the page. `Shown` in `core` has this rule. `LongList` keeps its rows after any
  failure.
- **First reports.** The core reports a state to each new watch before the server has answered: loading, the libraries
  without `filled`, or a series without `opensAt`. `FakeCore` does the same, and with `isAnswering = false` it stops
  there. `ComingBackTest` stops and starts the activity that way.
- **Passwords and codes.** They are only in the memory of `StartModel`. When Android ends the app while a person
  fetches a code, the email address and the server are there again and the password is not. While a password is shown,
  and on the page of the code, the window is secure: no screenshot and no list of recent apps shows it.
- **Home network.** `ServerSearch` asks the local network for servers while the list is on the screen. Before the app
  checks an address it resolves the name itself. An address at home then asks for the permission "Nearby devices", and
  the page about it opens when a person has refused that.

## Windows that change

A window becomes wider or narrower while the app runs: a person turns or unfolds the device, or shares the screen with
another app. `currentShellLayout` chooses by the size of the window alone what stands around the pages, and one state
drives all layouts.

- **One place for the pages.** `Shell` composes `PageStack` at the same place in every layout, with the sidebar and the
  panel as neighbors that come and go. What a page remembers goes by its place in the composition, so a second
  `PageStack` for tablets would begin at the top of each list.
- **What is open of the player.** `OpenPart` knows the part that a person looks at, and whether the page of a phone or
  the panel of a tablet is open. The panel beside the page is remembered apart from both, since it would otherwise
  become a page that covers the library when the window gets narrow.
- **The activity stays.** The manifest lists the changes of size and density that `MainActivity` handles itself, so an
  open menu and the keyboard stay too. After any other change, such as another text size, Android makes the activity
  again, and the pages come back from what they have saved. The commands below try the first way three times and then the
  second one.
- **System bars.** The look of the page decides the color of the clock. `enableEdgeToEdge` of the activity library colors
  the bars again at every change of the window, as they were when the activity began. The app therefore uses the function
  of the same name in `WindowCompat`.
- **Tests.** `ChangingWindowTest` gives the app a window through `LocalWindowInfo`. Navigation 3 shows no page inside the
  `DeviceConfigurationOverride.WindowSize` of Compose's test library.

```sh
adb shell wm size 1080x2400
adb shell wm density 420
adb shell settings put system user_rotation 1
adb shell settings put system font_scale 1.3
```

## Screen readers, keyboards and large text

Each picture test ends with `checkAccessibility`, so a new sample is checked without another word. It asks Compose for
what a screen reader gets of the window, in its order, and fails when a control has no name, no role, less than 48 dp or
no focus. It also fails when a text is cut, lies over another one or has less contrast than 4.5:1, and when the reader
gets something that is covered or jumps back and forth. With `withKeys` it walks through the window with the Tab key and looks for the ring on every
control.

- **What lies over a page.** The page of what plays, the panel over a page and the choices of a film share one window
  with what they cover. `Modifier.over` gives the focus to what opens, `Modifier.below` keeps it away from the covered
  part, and `FocusReturns` around both brings it back to the control that opened it. A `Sheet` and a menu have windows of
  their own, where Android does this.
- **From page to page.** `PageStack` gives the focus to a page that opens and, after Back, to the control that had it
  there. It does so only for somebody who uses keys. A control that leads to a page or opens something has
  `Modifier.returnsHere`.
- **Keys.** The space bar plays and pauses, unless a text field has the focus or nothing is loaded. Enter presses the
  focused control. In a sheet or a menu the space bar presses too. Escape goes back and never out of the app. After a
  touch, Android takes the first key to show the focus.
- **Holding.** `ListRow`, `Card` and the tiles offer "Open menu" to a screen reader. The menu then opens in the middle of
  the item, as it does for the Menu key and Shift+F10.
- **Without animations.** `WithoutMotionTest` compares pictures of the moments after a change with animations turned off.

## After Android has ended the app

Android can end an app in the background and keeps what the pages have saved. `rememberSaveable` holds the kind, the
section, the stack of pages, the scroll positions and what is typed in the search. The models and the client core begin
anew and read everything again.

- **Scroll positions.** A list forgets its place when it is shown with fewer rows than it had. `isWaiting` holds a list
  back that returns to a place further down, until the rows above that place are there.
- **On a TV.** The core asks again who is there. `KeptPages` keeps the pages of the member who had the TV until somebody
  else is chosen, and drops them at the end of a turn.

`RestorationTest` and `TvRestorationTest` make a new client core whose answers arrive one after the other. To try it on
an emulator, leave the app with the Home button first:

```sh
adb shell input keyevent KEYCODE_HOME
adb shell am kill app.baander
adb shell am start -n app.baander/.MainActivity
```

## Pages of a TV

A TV belongs to a household, so `BaanderApplication` makes the client core of several members there: it has the names
that begin with `members` and `together`, and no `session`. `MainActivity` shows `TvApp`, whose pages are in `tv`. They
use the models of `library`, `search` and `settings`, and have one of their own, `HouseholdModel`, for the members and
the server. The way to a server is the same as on a phone, `ServerFinder`.

- **Members.** `HouseholdPages` have the whole screen: who is listening, the code that somebody approves on their phone, a
  PIN, and the choice of those who watch together. The code lives as long as its page can be seen, and the core replaces
  one that has expired.
- **Turns.** The core ends every watch with the turn of its member. Each turn therefore has a `Personal` of its own, and
  `HouseholdModel.turn` counts them, since the same member can begin the next one, for example after an approval that has
  removed their PIN.
- **Rail.** `TvShell` has the rail with its entries, and beside it the pages in a stack. A page of its own takes the place
  of each tab of a phone: the buttons above the rows of a start page lead there.
- **Focus.** One element always has it. Each element that takes it is a `spot` with a name, and `PageFocus` hands it on:
  to the page's first element when the page opens, to the same one after Back, and to the nearest one when a list has lost
  it. Until somebody presses a key, an element that comes later and stands first still gets it. A page without anything to
  choose leaves it to the rail.
- **Typing.** The pages bring a keyboard of their own, so no Android keyboard covers them. A real keyboard and the digits
  of a remote work as well.
- **Search.** The server refuses a shared device the search for movies, so the TV looks through `movies.list` with `q`.
- **Film.** `tv/FilmPage` covers everything while the client core has a film open, and goes with it. Without its controls
  the arrows seek by ten seconds, OK pauses, and "Skip intro" and the countdown take the focus when they appear. Back takes
  the controls away first and then ends the film with `members.leavePlayer`. Home also ends it, because the core closes a
  film with the connection. Its movie or series then opens with Resume.
- **Sends.** `Sends` asks the member who uses the TV, over whatever it shows, and the core counts the 30 seconds. While
  nobody uses the TV, a send brings its own member. One with a PIN gets the player alone, without the rail and the menus
  that lead into their library, and the PIN is asked for when they leave it.
- **Standby.** When the screen goes off, `PlaybackKeeper` ends films and music and tells the core with `standby` in
  `live.pause`. The core then takes the TV from its member, unless that is the only one and has no PIN. Such a member
  also has the TV at once when the app starts, because Android can end the app while the TV is off.
- **Curtain.** Since Android 14 a hidden app that Android has frozen hears nothing of the screen until somebody opens
  it. Then only the last news comes, after the first picture. A screen that goes on without having gone off before
  therefore counts as standby. The keeper also sends a broadcast to its own app when a page appears: Android keeps
  their order, so all earlier news is there when it arrives. Until then, and until the core has decided who has the TV,
  `PlaybackKeeper.isUpToDate` is false and `Curtain` lies over every window of the app.

To try a missed standby on an emulator, choose a member with a PIN and then run:

```sh
adb shell input keyevent HOME
adb shell dumpsys activity processes app.baander | grep isFrozen # true after about a minute
adb shell input keyevent SLEEP
adb shell input keyevent WAKEUP
adb shell am start -n app.baander/.MainActivity # asks who is listening
```

`Remote` in the tests presses the keys of a remote, and its `focused` fails unless exactly one element has the focus.

A phone cannot approve a code in the app yet. Open the address that the TV shows in a browser, or call
`session.verifyDevice` and `session.decideDevice` of a signed-in client.

## Playing in the background

`PlaybackKeeper` in `playback/src/main/kotlin/app/baander/playback/service` follows the states `playback.controls` and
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
- **TV.** A TV's screen goes off with the device, so that ends what plays, also music. The core of a household forgets its
  music with the connection, so music that is paused in a hidden app keeps the connection for ten minutes, and Android's
  play button works for as long. A household has no `playback.devices`, and nothing waits for them. `FilmOutputs`
  describes again what the TV plays of films when its screen or its receiver changes, and the core asks for the next
  film with that.
- **Play button after a restart.** Headsets and the card in Android's quick settings can start the app. It opens the
  connection first, waits up to ten seconds for the place where the music stood, and then plays. When the account's
  music has moved to another device meanwhile, nothing plays.
- **Books and episodes.** Android's controls show the chapter as what plays and the book as its album, with the time in
  the chapter, the speed, and the two skips beside play. The core reports a position only after a jump, and
  `PresentedPlayer` counts on from there at the speed of the book. Another chapter and a skip start nothing in a book that
  is paused. Without chapters the previous button leads to the beginning. While the server prepares a file, the service
  waits as in an outage.
- **Episode without a file.** While the server gets it, the service stays in the foreground, as for a book that is prepared.
  The keeper reads `getting` of the state `spoken`. Android's controls show a title and an artist, so the sentence with the
  percentage takes the place of the artist, and later the reason when the file does not come. The play button then asks for it
  again. `putAway`, which takes the controls away, also ends the wait.
- **Directions.** Android plays music more quietly while another app speaks. A book asks for the audio focus as speech
  and pauses until the direction is over. When a book follows music without a pause, the keeper asks again.
- **Last book after a restart.** The queue of songs is stored on the device. A book comes back with the place that the
  server has, so the play button and the card in the quick settings wait up to ten seconds for the connection. After a
  book the queue is not what the person means, so without a connection the card offers nothing and the play button starts
  no song. The service then waits up to ten minutes more for the book and ends. It ends at once when the server answers
  that there is nothing, or with errors only.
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

## The library

`Shell` lays the kinds of media along the lower edge of a phone, under every page of an account, or into the sidebar of a
tablet. A phone writes them in as few rows as every word needs, so eight kinds take two rows, and three at 200 percent
text. The sections of a kind go on in another row in the same way, and none scrolls sideways; those of a TV do. `LibraryPage`
is the page at the bottom of the stack: it shows the section that `Place` names, and album, artist, playlist, movie and series
pages lie over it. `Kind.isOnTv` says which kinds a TV offers.

- **Models.** `Personal` holds everything that an account has loaded, and goes when the person signs out. The models of
  detail pages live as long as their page is in the stack, so Back finds them filled.
- **Readings.** `Shown` follows one state of the core while its page can be seen, and keeps the last answer for the way
  back. When the page is seen again the core answers from the beginning, at first without what it still has to read, and
  `Shown` keeps the old answer until the new one is whole. `Item` is a row as the core gave it, because the core wants it
  back unchanged to play or queue it.
- **Long lists.** `LongList` reads a list in parts of up to 100 rows. It follows and keeps those around the rows on the
  screen, at most three, and lets go of the others. The songs have no numbered parts, so it also keeps the marks at
  which they begin.
- **Pictures.** `Covers` reads them through `library.image`, in memory only and up to an eighth of the memory that
  Android usually gives an app, because the server forbids to store them. A picture is decoded in the size it is shown in. A
  request ends when nothing on the screen waits for it any more: the core signs one request after the other, and a
  cover that has scrolled away would delay those in sight.
  After an outage it asks again once the live connection is back, and after 30 seconds at the latest.
  The picture of a page that the server has yet to draw comes with a time, after which it asks again.
- **Actions.** `MusicActions` and `Viewing` ask the core to play, queue and change something, and `News` tells the
  person once what became of it.

No Kotlin names a route of the server. `scripts/check-domain-routes.mjs` refuses one, and `check` runs it with Node.js.

## Magazines, newspapers and comics

`Kind.Reading` is there while the account can see a library of publications, and never on a TV. Its pages and the reader
are in `app/src/main/kotlin/app/baander/reading`.

- **Issues of a title.** The core puts them under their years, over all parts that were read. `GroupedList` therefore has
  one watch that asks for `more`, and not a watch for each part as `LongList` has. Each issue that is still to come has a
  placeholder.
- **Order and filter.** They hold for every title and are kept by the core, which tells them in `reading.issueView` for the
  `kind` of the title, because comics have an order of their own.
  `PublicationModel` begins a new list when they change, and none before they are known.
- **All issues as read.** The page and the menu of a title ask through `MarkAllReadQuestion` in the shell. The way back is
  the notice, and goes with it.
- **Loved titles.** They are favorites of the kind `publication`. Only the shelf on the start page has them first.
- **Open issue.** `ReaderModel` watches `reading.reader` until its page leaves the stack, also while nobody sees the app:
  `Watched.hide` tells the core then to report the position at once. The core turns, zooms and moves the pages and says
  where each of them stands, and `ReaderStage` draws that and hands on what the fingers do.
- **Direction.** An issue can be read from right to left, which the core tells in `rightToLeft`. The sheets that it places
  are turned already, and `leftTurn` and `rightTurn` say what a button or a tap at that side does. The app mirrors its slider
  and the grid of `PageOverview`. A screen reader reads the pages of a pair in the order of reading. `ViewSheet` offers the
  direction where the core has the choice for the title.
- **Comics.** They have no words, so the core says with `offersSearch` that there is no search, and `PanelTab.of` leaves its
  tab out.
- **Fingers and the wheel.** `followFingers` tells the core of each of them, and the core decides: a tap at an edge turns,
  two taps enlarge, and a notch of the wheel turns a page that fits. Android counts a notch as 1, and the core
  as 100 points. Two fingers on a touchpad come as an event of their own, with the pixels that they went.
- **Pictures.** `pictureOf` has each page decoded in the size it is shown in, again 160 ms after a zoom has come to rest.
  Only then is a pixel of the picture one of the screen.
- **A page on its way.** While the server draws a page, `PageOfSheet` shows the small picture of it enlarged, and keeps that
  until the usual one is decoded. Without a small one it shows what the core says about the wait. `PageProblem` says why a
  page is missing. When neither page of a pair came, it says so once for both.
- **Long strips.** A page of a comic can be twenty times as high as it is wide. `PagePicture` cuts its picture into parts of
  4,096 pixels, because a graphics chip draws a higher one as nothing, and decodes no more than 16 million pixels.
  `Constraints` cannot hold the height of such a page when it is enlarged on a wide screen, so `roomFor` gives it less room,
  and the page is drawn beyond it.
- **Window.** The controls and Android's bars go away together, and come back on the last page, where the way to the next
  issue is among them. Back closes the panel, then leads from the text to the pages, or makes a zoomed page fit, and then
  leaves the reader. It never leads back a page.
- **Bars.** `ReaderRoom` says how much room the pages have. From 720 dp on the lower bar has everything in one row, and the
  way back after a jump stands at its start. In a window lower than 480 dp both bars are 44 dp high. Their controls stand
  `InLowBar` and take presses on the 4 dp of the page beside it, since a finger needs 48.
- **Order of the parts.** The pages lie below everything else, so `Part` says in which order a screen reader goes through an open
  reader: the upper bar, the ribbons, the offer of a note, the buttons that turn, the pages, and then what stands at the lower edge.
- **Words and icons.** Where the panel stands beside the pages, the buttons of the upper bar are words. In narrow pages the
  search has none, because it is a tab of the panel and the title needs the room.
- **Buttons that turn.** A finger taps and swipes, so a `QuietButton` shows only for a screen reader, for the focus and while
  a mouse is at its side. Until then it takes no press from the page. The core says with `reader.pointer` where that side
  begins, and whether the way of the mouse brings the controls. They stay while it rests on one of them.
- **View.** `ViewSheet` and `BookViewSheet` have the same groups of choices in `EvenColumns`. The sheet takes 70 % of the height
  at most and darkens nothing, because the page shows each choice. Its last entry, "Help", leads to the gestures of the core.
- **Pages that scroll.** In the layout `scroll` the core says in `scroll` how high the strip of all pages is, and `sheets` has
  those in sight and four more on each side. `StripScroll` moves the window over them with Android's own throw, in the drawing
  alone, and tells `reading.scrolled` ten times in a second. When the core goes somewhere itself, `orders` grows and the window
  follows. `followFingers` takes a finger from the core once it moves the pages. Two fingers, a tap and words stay the core's.
- **Read as text.** `PagesAsText` has the words of the shown pages in place of the pages, in the size that the member has
  chosen for books. The core hears of each finger and turns as on the pages, until the text takes the finger to scroll. Only
  the app knows whether the start or the end of the text is in sight, so it tells that with each key. While the bars are
  there the text ends at them, so that nothing that gets the focus lies under them, and it stays where it is when they come
  or go. A paragraph comes in pieces, of which those that a search has found get the outline that they have on the page, and
  a step to them brings the first one to the middle between the bars.
- **Panel.** `ReaderPanel` has the small pictures of all pages, the bookmarks and the search. It stands beside the pages,
  which tell the core their smaller room. Where the window has less than 880 dp, they would keep less than 560 dp, and the
  panel covers them. `isPanelOver` decides that for issues and books, and leaves out what Android's bars and the camera take
  at the sides. A phone that is 892 dp long therefore has the panel over the pages when it is held sideways and its camera
  takes 32 dp. The core keeps for the device which of the first two was open last.
- **Small pictures.** `PageOverview` tells the core with `reading.overviewSight` which pages are in sight, and the core
  loads those while `reading.overview` is followed. The grid follows a turn only while it stands where `Following` has
  put it, so that it stays where a member has scrolled it. While the reader shows two pages, `InPairs` has an even number of
  columns, and the rows of the core with the page 0 are empty places.
- **Steps of the slider.** Two pages beside each other are one of its steps. While a finger holds it, `reading.nameStep` has what
  the page field and a screen reader say for the step below it.
- **Bookmarks and highlights.** `Marks` sets and removes them, for the reader and for the section Bookmarks. A note is written in a
  `NoteSheet` in the shell, because the section Bookmarks needs it too. What was typed stays there until the server has it or
  somebody discards it, also when the sheet is left. A bookmark without a note shows the small picture of its page, and
  `reading.marksSight` tells the core which rows need one.
- **Ribbon of each page.** While the bars are there, `RibbonButtons` gives each corner that the core calls a button a place
  of 48 dp, ahead of the tap that turns there. One with writing opens the note of its bookmark, where that can be removed
  too. One that does what the button in the upper bar does is for a finger alone. The outline of a bookmark that is not set
  shows only for the focus and for a mouse near the corner. `RibbonCorner.placeIn` tells the core where the corners are, and
  `reader.pointer` answers which of them the mouse is near. `NoteOfferButton` hangs beside a new bookmark until the core ends
  the offer, and stays when the bars go.
- **Language of the words.** `inLanguage` gives a text the locale in which a screen reader says it: the words of a page, a
  paragraph, a find, and the passage of a mark. The core has the code of the book or of the magazine, or an empty text, and
  then there is no locale. A row of marks says its `label` as a text and not as a description, which cannot have a locale.
- **Marks for other apps.** `MarksAsText` copies or shares all of them as the text that the core makes.
- **Words.** The core reads the words of the shown pages, decides whether a finger selects, moves or turns, and gives boxes
  in shares of the page. `drawMarks` in `ReaderWords.kt` draws them over the picture: highlights, found words, the selection
  and the word cursor of a keyboard. Their colors are `ReaderMarks` in the design tokens.
- **Handles.** `followFingers` gives a finger that takes a handle to `reading.select`, and every other one to
  `reading.touch`. The knobs stay inside what the bars of the reader leave free, and the buttons at the sides are away while
  something is selected.
- **Bar over a selection.** `placeBar` puts it above the words, below them, or over the middle of a passage as large as the
  window. It takes the focus only when a key or a screen reader has asked for it.
- **Highlights without a finger.** `OpenableHighlights` gives each one a name and a place that the Tab key and a screen
  reader reach. It takes no touches, because a finger on a highlight can also turn the page.
- **What is only heard.** `Spoken` says what the core counts in `spoken`. It is the last thing drawn, because Android leaves
  out what lies under something else.
- **Ribbon.** `ribbonOf` hangs it into the outer corner of what can be seen of a page, which the core names with
  `ribbonAtLeft`. The web app has the same rule in `placeSign`.
- **Paper.** `Paper` is a color filter on the picture alone, with the values of `ReaderPaper` in the design tokens. The
  ribbon and the controls are drawn without it.
- **Jumps.** The core counts them and offers the way back. It reports no position before the member turns a page or has looked at
  one for 20 seconds. `ReaderFrame` tells it with `cover` while the panel lies over the pages, which do not count then.
- **Next issue.** It takes the place of the open one in the stack of pages. The new `ReaderModel` begins before the old
  one is closed, and the core acts on the one that was opened last.
- **After a restart.** The page keeps where the member stood and since when. The issue opens there, unless the server
  knows a later position from another device. A page that was only looked at after a jump is opened by a jump again.
- **Keys.** While an issue is open the space bar reads on instead of pausing the music. Tab brings the controls back. B
  sets the bookmark, O opens the panel and Backspace leads back after a jump, also while the panel has the focus. Enter puts
  a cursor on the first word in sight, which the arrows move, and Shift with them selects. Enter then goes to the bar.
- **Search by name.** `Found` asks for titles and issues while somebody types, as for the other kinds, and shows the
  core's `message` where issues are missing.
- **Search for words.** `WordsField` asks only when it is submitted. The pages of all issues are a page of their own,
  `Page.PageSearch`, so Back leads from an issue to the results and from there to the start page.
- **A found page.** `Page.Reader` names it, and the core then reports no position until the member turns to another
  page or stays. From then on `LeftPage` is there, and after a restart the found page counts no more.
- **Shared with books.** `ReaderFrame` has everything around the pages that an issue and a book have in common: the bars and
  buttons that rest, the panel, the keys, the bar over selected words and the notices. It knows a reader by two interfaces:
  `OpenPages`, what the core tells of it, and `PagesModel`, what somebody does with it. `Notes` has the sheet for a note.
- **Search in the open issue.** `ReaderSearchList` is a tab of the panel. The core keeps the words until the issue is
  closed. The page keeps them too, to look for them again after a restart. Without words it shows `reader.lastSearches`.
- **From find to find.** `FindStrip` stands in the lower bar, and in narrow pages of an issue on it. Ctrl+F opens the search, F3
  and Shift+F3 step through the finds, and Escape ends them while nothing else is open. Back leaves the reader instead, since a
  search of all issues may have led there.
- **Rings on paper.** A page can have any color, so what lies on it stands in `OnPaper`, which gives each ring an edge in the
  color of the background. After the Tab key `PagesRing` tells that the keys belong to the pages.
- **Text of a page.** It comes from a file and is untrusted. `PassageText` joins its pieces and reads no markup.

## Books

EPUB books are a section of `Kind.Reading`. It is there while the account can see a library of them, and never on a TV. Its
pages and the reader are in `app/src/main/kotlin/app/baander/books`. An account without a library of magazines or comics has
no sections for those: `LibraryModel.sectionsOf` says which ones it has.

- **Engine.** The [engine for books](../book-view/README.md) lays the pages out in the browser view of the device. The browser
  view loads one page, `host.html` with `host.js`. The build takes both from `ui/book-view/dist` as assets, so this project
  holds no copy of them.
- **Messages.** The engine says what happens on the pages, and `BrowserView` hands that to `BookReaderModel.hear`. The client
  core decides what follows, and `books.takeCommands` returns its commands for the engine in their order. The app carries
  both and looks at two events itself: `ready`, which begins an engine, and `place`, which shows that it works. The bridge is
  `WebViewCompat.addWebMessageListener`, for the main frame of this one address.
- **One engine for each opening.** An engine says `ready` once, and each watch of `books.reader` waits for one. Another book, or
  another place in the same one, is a page of its own in the stack and so gets a browser view of its own.
- **Files.** `BookFiles` answers every request of the browser view: the engine from the assets, and a file of the book from
  `books.fileHead` and `books.file`, with the headers that the core names. It refuses anything else. The address ends in
  `.invalid`, a name that nobody can register, so a request that got past `BookFiles` would reach nothing. A thread of the
  browser view waits for the head of a file, for ten seconds at most. The bytes follow through an `ArrivingFile`, which keeps no
  more than 256 KiB of a picture that is read slower than it comes. A section or a style sheet is read whole. When it cannot be
  loaded it is empty, because the engine sees that at once and offers to load it again. An error it would hear of after 45
  seconds. The client core ends a file that makes no progress for a minute.
- **Pictures that take their time.** The browser view reads all files on a few threads, as few as six, and asks for the next
  section on the same ones. `PictureLine` therefore lets three pictures wait for their bytes for as long as it takes. Once
  they have for a second, every other one without bytes is given up. The page asks for it again when there is room. Until
  then the picture has a mark, which the engine has to see within 200 ms, since it takes a picture without one for missing.
  So when others have come into the line while the page was answering, it is asked again at once. The engine lays a section
  out for the last time when nothing of it is on its way any more, so a section with pictures in line always has one that
  waits. When the page no longer has the section of a picture, that one ends too. The pictures of a style sheet cannot be
  asked for again, and always wait.
- **What the browser view cannot do.** It opens no other page, window or download, reads no file of the device, gets no
  permission, keeps no cookies and no storage, and looks up no address with Google. The scripts of the engine run in the page
  around a book. The book stands in a frame where no script runs, because the headers of its files and the engine's sandbox
  both forbid it.
- **Ways past `BookFiles`.** For a hint such as `<link rel="preconnect">` the browser view looks up a name and connects to a
  server without asking the app. `ProxyController` therefore sends every connection to a port of the device where nothing
  listens, and no name is looked up. WebRTC takes no proxy, and the browser view has no setting against it. `BrowserView` takes
  `RTCPeerConnection` from the scripts of the engine's page, but not from every frame that such a script could make: one that
  had taken over that page could still send packets. A script of a book does not get that far, because the server leaves
  scripts out and the policy of the frame lets none run.
- **Focus and keys.** The browser view takes neither. The page around it has the focus, as with an issue, and sends the keys
  with `books.press`. A new key belongs in `ReaderFrame`.
- **Screen readers.** The browser view is hidden from them. `WordsOfPage` lays the text of each page in sight over it, in the
  language of the book. A note that opens is read by itself, first its title and then what it says. After a turn the place is read
  also when it has the same words as before: `shownCount` of the core grows, and `asNews` makes another text of them.
- **Remove animations.** The browser view learns of this setting of Android only when the app starts. The page tells the core of
  it with `books.setStill`, once the watch of `books.reader` has begun and at each change.
- **The edges.** With narrow margins the handles of selected words stand where a finger from the edge goes back. `RoomForHandles`
  keeps that gesture away from them.
- **Boxes.** The core gives them in dp from the corner of the browser view, which keeps clear of the camera. `inStage` turns
  them into pixels of the window.
- **Lower bar.** `books.resize` tells the core how high it is with the 8 dp above it, so that the words end there. That height
  only grows while the book is open, since every change lays the pages out anew. In pages narrower than 720 dp the bar has two
  rows. The second one has the chapter, or after a jump the way back, whose share is never cut.
- **Enlarging.** With `enlarges` the engine enlarges pictures, tables and whole pages under the hand. The bars stay away
  meanwhile, and Back leads to the page again before it does anything else.
- **Typefaces.** In place of the publisher's fonts a book can be set in Geist, Literata or Atkinson Hyperlegible Next. The
  browser view reads the WOFF2 files of the last two from the assets, which the build takes from `ui/qt/fonts/reading` with the
  rules for them. `BookFiles` puts these rules into the one style sheet of the engine's page, since the engine looks for a
  typeface there and not in a sheet that another one imports. The browser view asks for a file only when it needs that.
- **Text size.** Android would have the browser view enlarge text by the person's own size, on top of what the engine does, so
  `textZoom` is 100. The core gets the person's size as `systemTextSize` instead, and with `books.setSystemTextSize` when it
  changes while a book is open. It counts until they choose a size for books.
- **Old browser views.** The engine needs Chromium 133 or later. Before a book opens, `browserProblem` compares the version and
  asks for the features that `BrowserView` uses. If something is missing, a page names the app that needs an update and leads
  to the app store. Whoever comes back finds the book.
- **Engines that end.** Android can end the process of a browser view to get memory. `BookReaderModel.lost` counts that, a new
  engine takes its place, and the core tells it where the member was. After three in a row without a turn between them the
  page stops and offers "Try again", because the book itself may be what ends them. One that ends while nobody sees the pages
  says nothing of the book and does not count.
- **After a restart.** The page keeps whether the member has read on. If not, the book opens again at the place that a bookmark
  or a find has named. Otherwise the client core says where, which also keeps a place that the server has not heard of.
- **Tests.** `LocalBookDrawing` is what draws the pages. Robolectric has no browser view, so `SampleBooks` draws them in the
  tests on this computer. `BookOnDeviceTest` has the real engine, and tries the walls around it with scripts and addresses
  that the server never lets through.

## Audiobooks and podcasts

`Kind.Audiobooks` and `Kind.Podcasts` are there while the account can see a library of their type, and never on a TV.
Their pages are in `app/src/main/kotlin/app/baander/listening`. An item is an episode when it names a `show`.

- **Lists with a search and an order.** `Browsed` holds the words and the order of all audiobooks, authors, series and
  shows. It asks for a new list 250 ms after somebody has stopped typing. `Browsing` keeps both for a restart.
- **Head of a page.** `HeadedPage` keeps the way back, the cover, the name and the buttons above the list of chapters or
  episodes. Where the page is lower than 480 dp at the person's text size, only the way back stays, and the head scrolls.
- **Chapters.** The list opens at the chapter that plays, or otherwise at `chapterIndex`. A press calls `spoken.start`
  with the `start` of the chapter.
- **Episodes of a show.** `GroupedList` reads them, as it does the issues of a title. The order, the speed and the
  messages about new episodes are the member's, and the server keeps them.
- **Messages about new episodes.** The switch moves at once and goes back when the server refuses the change, as the speed
  does. `Choice` in `core` has this rule, also for the kinds of [notifications](#notifications).
- **Notes.** They come from outside and are untrusted. `LinkedText` reads no markup, and only the parts to which the core
  has given an `address` are links. Android opens them in the person's browser.
- **New podcast.** `Subscribable` offers the sheet while `podcasts.subscriptions` has `canSubscribe`. The button stands in the
  head of the page, and with a large text in the page itself. Somebody who fetches the address from the browser finds the open
  sheet again, also when Android has ended the app meanwhile. The server reads the feed before it answers, which can take 15
  seconds. `Subscribing` waits for that in the model of the account, so the answer also reaches an activity that Android has
  made again.
- **Podcasts of another app.** The same sheet takes a list as a file from Android's chooser, which needs no permission. The
  chooser shows files of every type, because few apps know one for OPML. `ListFile` reads one byte more than the 4 MiB that the
  server takes, and nothing of a file that it cannot read, so the core tells both with its own sentences. When Android has
  ended the app behind the chooser, the file waits in the sheet until the libraries are there.
- **Progress of a list.** The core words how many podcasts are still to come and how many could not be added. `ListLines` shows
  that on both pages. `Subscribable` holds what a screen reader has heard of it, because a line moves to another place when the
  first podcast arrives. A line whose button has the focus stays until the next control has taken it.
- **Saved subscriptions.** The button is there while `canExport` is true: in the head of the page on a tablet, and beside the
  order on a phone or with a large text. Android makes the file with the type `application/octet-stream`. With the type of the
  server, a second file in the same folder would be called `podcasts.opml (1)`. If the save fails, the app removes the file,
  provided that it is still empty.
- **End of a subscription.** The details of a show have the button while `mayEnd` is true. The core words the question, and the
  app leaves the page once the show is gone.
- **Administrators.** The core gets their role with `administrator`, so they can end the subscription of somebody else. The
  web app and the desktop app have the corrections and the review list. The Android app has neither.

## Notifications

`app/src/main/kotlin/app/baander/notifications` has the list of notifications and the choice of their kinds. Both open from
the settings, on a phone and on a tablet. A TV has neither.

- **Number of unread ones.** `NotificationsModel.unread` watches it only while the settings or the list can be seen, and both
  share one watch. The entry keeps the last number while the core reads it again.
- **List.** `GrowingList` in `core` reads it part by part, as it does the issues of a title and the episodes of a show. A row
  shows the whole text, because no page has more of it.
- **A press on a notification** marks it as read and opens what `openKind` names: an episode or a show. This app has no page
  for a party, and an invitation says so. Every other notification leads nowhere.
- **Keyboard.** The focus goes to the next notification before one is deleted, and from "Mark all as read" to the next control
  when that button goes. `HandsFocusOn` in `design` does the second.
- **Kinds.** The client core names the kinds, their channels and their order, and leaves out what the server does not offer.
  The same words stand on the switches below each kind, so a screen reader hears the name of the kind with them.
- **Push.** Android gets no push notifications. The page shows the sentence of the core, `pushNote`, which says that they come
  to browsers. It is empty where the server does not offer them.

## What plays

`Playing` holds the states `playback`, `playback.position`, `queue` and `playback.devices` of the client core. They are
the same whether this device or another one of the person plays, so the strip, the page and the console show both.

- **Strip.** `PlayerStrip` lies in the dock of `Shell` while the core has something to play. A film on this device opens
  the page of the film, everything else `PlayingPage`. While the keyboard is open the strip makes room for the page.
- **Console.** On a tablet `MusicConsole` takes the place of the strip and the page, and `SidePanel` shows the queue or the
  lyrics. Both use the parts that the page is made of.
- **Page.** `PlayingPage` lies over the whole window and not in the stack of pages. A finger that lets go beyond the middle
  or flings it down closes it. `adb shell input swipe` cannot fling: it waits for the app before it lifts the finger, so
  the speed is 0.
- **Books and episodes.** While `playback` has the kind `spoken`, the state `spoken` has the chapters, the speed and the
  sleep timer, which `SpokenTools` offers. `ChapterList` takes the place of the queue and the lyrics. The slider spans the
  chapter, and `playback.seek` counts in the whole book. `ToPage` leads to the page of the book or the episode, which
  `playback.episode` tells apart.
- **Episode without a file.** The server first gets it from the publisher. Meanwhile the episode is what plays, and
  `Playing.getting` tells how far it is. `GettingParts.kt` shows that in the strip, on the page and in the console. After a pause
  the episode opens paused; "Cancel" ends the wait. When the file does not come, the reason stays there with "Try again".
- **Wait for a screen reader.** It hears the sentence without the percentage. Android reports each new layout inside of a live
  region, and every percentage makes one, so `Modifier.saying` has the live region for one second after a new sentence only. The
  strip merges its texts into one control. Android then reads the live region of the control and not that of a text in it.
- **Devices.** `DevicesButton` opens the list and works on any page. "Play on…" in the menu of an item starts it there
  with `playback.startOn`, or `spoken.startOn` for a book or an episode, and this device never loads it. It names only
  devices whose `plays` has the kind of the item, so a TV is missing for a book. Until the other device plays or refuses,
  a notice names it, because a TV can ask its people for half a minute.
- **Refusals.** The core's sentence appears as a notice, with "Play here anyway" when a lost device still holds the
  playback. `failures` counts them, since the second one has the same words as the first.
- **Volume.** `MainActivity` gives the volume keys to another device while that one plays. Otherwise Android changes the
  volume of this one. A sheet is a window of its own and passes these keys to the page below it.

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

Before the first sample, 1.12 reads the title of every chapter in an MP4 file, with one request for each. On an emulator
an M4B book of 3.7 hours with twelve chapters took 10 to 20 seconds to open that way, and the core begins again after ten.
`SongExtractors` therefore hides the file's reference to its chapters, which come from the server. The same book then
opened in 3.5 seconds. `FilmExtractors` leaves the reference in.

While an MP4 file is open, Media3 keeps 32 bytes on the Java heap for each frame of its sound, and more while it reads them.
For AAC at 44,100 Hz that is 5 MB for each hour, and 6 MB at the beginning. On an emulator whose apps have 192 MB, a book of
20 hours in one file opened, and one of 40 hours failed with an `OutOfMemoryError`. The manifest asks for the large heap,
which was 576 MB there: a file of 80 hours kept 397 MB, and one of 100 hours took 567 MB at the beginning, so there is no
room for a longer one. Media3 has no smaller table, and a decoder takes one frame at a time, so frames cannot be put
together in it.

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
- **Fonts** of the app itself are the variable `Geist.woff2` and `GeistMono.woff2` of `ui/qt/fonts`. Android loads no WOFF2, so the build
  turns them into TrueType with `buildSrc/src/main/java/app/baander/fonts/Woff2.java`. Other scripts use the fonts of
  the device.
- **Icons** are Lucide's. `node ui/android/scripts/generate-lucide-icons.mjs` writes `Lucide.kt` from the web client's
  installed `lucide-react`. The script lists the icons in use.

### Screenshots

The tests of `design` and of the pages in `app` run on the host. Robolectric draws with Android's own graphics code, and
Roborazzi compares the result with the pictures in `src/test/screenshots` of each module. `design` has each group of
controls in dark and light, at 100 and 200 percent text, without and with focus. `app` has each page at both text sizes
on a phone in dark and light, the pages outside the library also on a tablet in dark, those of magazines, books,
audiobooks, podcasts and notifications on tablets in both looks, and those of a TV. The panel of an open issue and of an open
book is also there on a phone held sideways, for which `putCameraAtTheLeft` tells the window of a camera, and the bars of both
on a longer one without a camera, where the panel stands beside the pages. Pictures of a reader show what a finger sees.
`ReaderWithAScreenReader` has the buttons that turn. The library with a
song that plays is there on a tablet and an open foldable in both directions and on a phone held sideways, and the page of a film on an upright and a turned phone
and on a tablet. `check` fails when a picture differs, and `build/outputs/roborazzi` of the module then holds the old
and the new one side by side.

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
`ui/book-view`, `packages/baander-client-core` or `packages/baander-audio-core` select it along with the jobs that already read them.
`android-emulator.yml` runs the instrumented tests on a phone and a TV emulator, on GitHub only. `android-release.yml`
makes a release from a tag.

## Release

A tag `android-v<version>` makes a release. `.github/workflows/android-release.yml` builds the APK from the tagged
commit, signs it and publishes it on GitHub together with `SHA256SUMS.txt`. The one APK serves phones, tablets and TVs.
No release exists yet, because the key does not.

### Make a release

1. Choose the version: `MAJOR.MINOR.PATCH`, or `MAJOR.MINOR.PATCH-beta.NUMBER` for a beta. It must be higher than the
   last one, because Android installs no older version over a newer one.
2. Choose a commit of `master` for which `android-client-quality` and `android-emulator.yml` have passed. The release
   runs no tests of its own.
3. Tag it and push the tag to GitHub:

   ```sh
   git tag android-v0.1.0 <commit>
   git push baander-github android-v0.1.0
   ```

4. Open the run "Android client release" on GitHub. When "Build the APK" is done, "Sign and publish the APK" waits for
   the owner's approval. Before you approve, look at the tag and its commit: the approval hands the key to the workflow
   as that commit has it.
5. Install the published APK over the last release on one phone and one TV. The sign-in must still be there.

If a run fails before it has published, delete the tag, correct the mistake on `master` and tag the new commit. Never
move the tag of a published release; take the next version.

Android orders the versions by their version code, which the workflow computes from the version:
`MAJOR * 1000000 + MINOR * 10000 + PATCH * 100`, plus the number of the beta, or plus 99 for a version without one. So
`0.1.0-beta.2` has the code 10002 and `0.1.0` the code 10099. `MINOR` and `PATCH` go up to 99 and betas up to 98. A
build without a tag has the code 1.

### What the workflow checks

- **The build has no key.** `build` runs Gradle with its plugins and libraries, restores no cache, and cannot read the
  secrets. `packaging/check-apk.sh` then checks the APK: its version, the three processors, pages of 16 KB, no symbols
  in the libraries, no Material class, and that R8 has left the classes alone that native code finds by name.
- **The signing job runs no build.** `sign` compares the APK with the SHA-256 that `build` has reported before it
  touches the key. Someone who could change the stored file between the two jobs would stop the release with that.
- **Only the recorded key makes a public release.** `packaging/release-certificate.txt` holds the fingerprint of the
  certificate. If the APK has another one, the workflow makes a draft with "another-key" in the name of the file and
  the run fails. Without a key it makes nothing.

`packaging/check-apk.sh 0.1.0 1` runs the same check on an APK that you have built for all three processors.

### Read a crash report

Each run keeps the artifact `android-symbols` for 90 days. Download that of a public release and keep it for as long as
people use the version: GitHub deletes it, and without it a crash report is unreadable.

- `mapping.txt` gives a Kotlin stack trace its names back:
  `"$ANDROID_HOME"/cmdline-tools/latest/bin/retrace mapping.txt trace.txt`.
- `native-debug-symbols.zip` has the symbols of the native library for each processor. Unpack it, take the ending `.dbg`
  off the names, and run the NDK's `ndk-stack -sym arm64-v8a -dump trace.txt`.

## The signing key

One RSA key of 4,096 bits signs every release, and Google Play will get the same key. Android installs an update only
when the key of the installed app has signed it, so this key decides who can update Bånder on people's devices. The
SHA-256 of its certificate is:

```text
NO RELEASE KEY YET
```

### Set up the key

Only the owner does this, once, in this order. The key never enters a repository, a chat or an agent's session.

1. **Make the key** on your own computer, in a folder that no repository and no cloud service holds. `keytool` is part
   of every JDK. It asks for a password twice; let your password manager make a long one.

   ```sh
   umask 077
   keytool -genkeypair -storetype PKCS12 -keystore baander-android.p12 -alias baander \
       -keyalg RSA -keysize 4096 -validity 10950 -dname "CN=Baander"
   ```

   The certificate is valid for 30 years. Google Play asks for one that lasts beyond October 2033.
2. **Keep two copies** of `baander-android.p12` outside GitHub, one of them on a medium that is not connected to a
   computer. Keep the password apart from both. GitHub shows nobody a stored secret again, so its copy is no backup.
   Open one copy with the command of step 6 to be sure that it and the password work.
3. **Make the environment** on GitHub under Settings, Environments, New environment, with the name `android-release`:
   - Under "Deployment branches and tags" take "Selected branches and tags" and add one rule with the ref type "Tag"
     and the pattern `android-v*`.
   - Select "Required reviewers" and enter yourself. Without this, everyone who can push such a tag can also change the
     workflow in the tagged commit and read the key.
   - Deselect "Allow administrators to bypass configured protection rules".
4. **Protect the tags** under Settings, Rules, Rulesets, New ruleset, New tag ruleset: enforcement status "Active", the
   target `android-v*`, and the rules that restrict creations, updates and deletions. Put yourself on the bypass list.
5. **Store the key** in the environment. The second command asks for the password:

   ```sh
   base64 -w 0 baander-android.p12 | gh secret set ANDROID_RELEASE_KEYSTORE --env android-release --repo baander-app/baander
   gh secret set ANDROID_RELEASE_KEYSTORE_PASSWORD --env android-release --repo baander-app/baander
   ```

6. **Record the fingerprint.** Read it, and put it in the place of `NO RELEASE KEY YET` in
   `packaging/release-certificate.txt`, on this page and in
   [Connect a phone or TV](../../docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md).
   The workflow stops when the three differ.

   ```sh
   keytool -list -v -keystore baander-android.p12 | sed -n 's/^.*SHA256: //p'
   ```

7. **Register with Google** before the first public APK. Verify your identity in the
   [Play Console](https://developer.android.com/developer-verification/guides/google-play-console), and register the
   package name `app.baander` with this fingerprint. Google wants phones to refuse apps of unknown developers, in some
   countries since September 2026 and everywhere in 2027.

### Try the workflow without a release

Before the key exists, the workflow can prove itself with a throwaway key: do steps 1, 3 and 5 with a key made for this
purpose, leave `NO RELEASE KEY YET` where it is, and push a tag such as `android-v0.0.1-beta.1`. The run must end in red
and leave a draft that only people with write access see. Then delete the draft, the tag, both secrets and the key. An
APK that carries the name `app.baander` and another key must never become public: whoever installs it can never update to
a real release.

### When the key is lost

If only your copies are gone, the secret on GitHub still signs releases, but GitHub does not give it back. Delete
nothing there, and plan the change to a new key as [below](#when-the-key-leaks), where the old key signs one last
statement. That step has to run in a workflow then.

If the secret is gone too, nobody can sign an update any more. Make a new key as above, register it with Google, record
its fingerprint and publish. Android refuses this APK as an update. Everyone has to remove the app, which deletes their
sign-in and settings, and install it again. Say so in the release notes and in the operator guide.

### When the key leaks

Whoever has the key and its password can make an app that Android accepts as an update of Bånder. They still have to
bring people to install it.

1. Delete both secrets on GitHub, so that no further release uses the key.
2. Compare the published APKs with the checksums in the logs of their runs, and take down what the workflow has not
   made.
3. Tell people on the releases page and in the operator guide what has happened, and that only the files of that page
   are genuine.
4. Make a new key as above, under another file name. Then let the old key sign the statement that the new one replaces
   it. Android 9 and newer accept such a statement:

   ```sh
   apksigner rotate --out lineage.bin --old-signer --ks baander-android.p12 --new-signer --ks baander-android-2.p12
   ```

5. Add `lineage.bin`, which is not secret, to `packaging/`, and give the workflow's `apksigner sign` these options:
   `--lineage ui/android/packaging/lineage.bin --rotation-min-sdk-version 28 --v1-signing-enabled false
   --v2-signing-enabled false`. The new key alone then signs. In a trial with two test keys on Android 16, such an
   update kept the sign-in, and Android refused the old key on that device from then on.
6. Register the new key with Google, record its fingerprint, store it in the environment and publish. Once the app is on
   Google Play, ask there for a key upgrade too.
