---
title: Android Client - Plan
type: feat
date: 2026-12-26
topic: android-client
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Android Client - Plan

## Goal Capsule

- **Objective:** People who use a Bånder server can play its music, radio, films and series on the Android phone, tablet or TV they own, in an app made for that screen.
- **Means:** One native Kotlin app in `ui/android`, on the client core in `packages/baander-client-core` (KTD1, KTD3).
- **Product authority:** The owner, through the decisions in this contract (2026-12-26). They reopen Android as a native app. `ui/rn` stays out of scope.
- **Execution profile:** Units land as local commits on a short-lived branch cut from a freshly fetched `master`. `master` fast-forwards to each verified phase and is pushed to `origin` and `baander-github`, as `AGENTS.md` "Workflow" requires. No pull requests.
- **Stop conditions:**
  - On a real device, signing takes so long that music cannot start within the target of `STRATEGY.md` (U3): stop and put the choices to the owner, because R15 rules out a key in a file.
  - Evidence that a session-settled decision cannot work: stop and report the decision and the evidence.
  - A change would remove or narrow a capability, or change an API beyond the additions that KTD12 to KTD16 name: ask the owner first.
- **Open blockers:** None for U1 to U22, U25 and U26. The first public APK (U24) waits for one real phone and one real Android TV, the release key, and the verified developer identity, which only the owner can provide.
- **Who finishes:** Agent sessions implement and verify every unit through `ce-work`. The owner provides the devices, keeps the release key, verifies the identity with Google and confirms the results on the devices.

---

## Product Contract

### Summary

Bånder gets a native Android app with a layout each for phone, tablet and TV. It streams music, radio, films and series, keeps music playing in the background, and exchanges playback with the person's other devices. It ships first as a signed APK on GitHub and then on Google Play.

### Problem Frame

Bånder has no Android app. On an Android phone or tablet, people use the web app in a browser, or a music app that speaks the Subsonic-compatible API. On Android TV nothing is made for a remote: the only TV client is the Qt client's 10-foot mode, which runs on a Linux box.

Someone who decides whether to host Bånder looks at the devices in their home. Plex and Jellyfin have apps for those devices, and `STRATEGY.md` (Track 4) says Bånder has to reach them too.

Nobody in the owner's household needs the app yet, and no Android user has asked for it. The case for it is reach, and that is an assumption until people install it.

### Key Decisions

- **A native Kotlin app on the client core.** The owner asked for modern Android techniques and for the client core if it can be used. It can: it compiles and links for Android without a change (Dependencies / Assumptions). Governs R1, R4.
- **A film stands on its page.** (session-settled: user-directed — chosen over a player that always takes the whole screen and over one without buttons that is moved by touch: the owner tried all three in a prototype.) Governs R53, R54.
- **The icon is the blue cassette on black.** (session-settled: user-directed — chosen over the white cassette on violet and on blue.) Governs R55.
- **The TV, the first start, the settings, the messages and the controls look as in the second prototype.** (session-settled: user-approved — one proposal each, shown and approved on 2026-12-26.) Governs R5, R8, R10, R28, R48.
- **The app is for the people who will install Bånder, so phone, tablet and TV all count.** (session-settled: user-directed — chosen over building for the owner's living-room TV first and over phones and tablets at home first: nobody at home needs it yet.) Governs R1, R7, R8.
- **Bånder's design language, and no Material.** (session-settled: user-directed — chosen over Google's Material design: the owner's design language is more important.) Governs R5, R6.
- **People get around by kind of media.** (session-settled: user-directed — chosen over keeping the whole player console at the bottom with the page title as the switch, and over one home page with a field for titles and places: the owner tried all three in a prototype and chose this one.) Governs R7, R37 to R41.
- **The first release plays online only.** (session-settled: user-directed — chosen over adding downloads and over everything the Qt client has: it is the smallest release that covers all three kinds of device.) Governs R16.
- **HarmonyOS 5 and newer gets a native app of its own, after this one.** (session-settled: user-directed — chosen over building both apps in one plan and over leaving those devices out: they do not run Android apps.) Governs R52.
- **Google Play and a signed APK.** (session-settled: user-directed — chosen over an APK alone and over adding F-Droid.) Governs R3, R34, R35.
- **The APK comes first, and its users become the Play testers.** (session-settled: user-approved — chosen over releasing on both at once: the owner has no 12 testers, and Google keeps production closed until a test had them for 14 days.) Governs R34, R35.
- **A TV belongs to a household, a phone or tablet to one person.** (session-settled: user-approved — proposed in the scope summary and confirmed; it follows the Qt client's TV mode and the planned Apple TV app.) Governs R11, R13, R28.
- **Phones sign in with a password and a two-factor code only.** (session-settled: user-approved — chosen over passkeys in the first release, with the cost shown: an account that has only a passkey cannot use the phone app yet.) Governs R11, R12.
- **A quality limit on mobile data.** (session-settled: user-approved — chosen over sending original files on every connection, which could use up a data plan.) Governs R26.
- **The equalizer and loudness normalization work in the first release.** (session-settled: user-directed — chosen over leaving all sound processing for later.) Governs R23.
- **A title tapped on a phone plays on the phone unless another device is playing.** (session-settled: user-approved — chosen over the rule of the web app and the Qt client, which send it to a device that is paused: a tap on the bus would start music at home.) Governs R43.
- **One server address, with a warning when it works only at home.** (session-settled: user-approved — chosen over a second address for use away from home, which changes how a sign-in is stored.) Governs R42.
- **The limit starts at 720p and 160 kbps, and the server's audio conversion stays off by default.** (session-settled: user-approved — chosen over a lower limit and over switching conversion on for new servers.) Governs R26, R45 to R47.
- **One real phone and one real Android TV before the public release.** (session-settled: user-approved — chosen over releasing after emulator tests alone, which cannot show HDR, hardware decoding or surround sound.) Governs R36.

### Actors

- A1. Person with a phone or tablet: signed in alone on a device of their own.
- A2. Member at a TV: holds the remote; one of several people signed in on it.
- A3. The Android app.
- A4. The Bånder server.
- A5. Another Bånder client of the same person: the web app, the Qt client or a second Android device.

### Requirements

**Devices and structure**

- R1. One app with one version number runs on phones, tablets and Android TV, which includes Google TV, and shows the layout for its device.
- R2. The app runs on 64-bit and 32-bit ARM devices.
- R3. Every function works on a device without Google Play services.
- R52. The APK also runs on Huawei devices that run Android apps, which are those with EMUI or with HarmonyOS up to version 4.3.
- R4. The client core decides the rules, and the app draws, navigates and supplies what Android offers, as `.agents/rules/client-core.md` requires.

**Design and input**

- R5. Every control, colour, type size and icon follows `ui/DESIGN.md`, `ui/ICON-GUIDE.md` and `ui/design-tokens`. The app contains no Material or TV Material components, theme or icons, and takes no colours from the wallpaper.
- R6. The app keeps Android's behaviour: the back gesture, the system's media controls and the person's text size. What Android draws itself, such as a permission prompt, keeps Android's look.
- R7. Phones and tablets each have a layout for touch: the phone's follows R37 to R39 and the tablet's R40.
- R8. On a TV every function is reachable with the arrow keys, OK, Back and play/pause, and exactly one element has visible focus.
- R9. Back returns to the previous screen with its scroll position, and on a TV with its focus.

**Getting around on a phone or tablet**

- R37. On a phone Music, Movies, TV, Radio and Search stand along the bottom of every page as words without icons. A kind that R16 leaves out has no entry.
- R38. A kind's sections, such as Albums and Artists, are tabs under its title on a phone, and a kind opens at the section last shown in it.
- R39. While music or a station is loaded, a slim player strip lies above the bottom bar on every page of the phone, with the artwork, the title, play and next. A tap or an upward swipe opens the page of R21, and a downward swipe closes it.
- R40. On a tablet a sidebar holds search, the kinds and the sections of the open one, a side panel shows the queue or the lyrics and can be closed, and the music console lies along the bottom. On an upright tablet the panel lies over the page and starts closed.
- R55. The app's icon and its TV banner show the blue cassette of the logo on black.
- R41. Pressing and holding a song, a cover or a poster opens its menu.

**Connecting and signing in**

- R10. The first start lists the servers found on the local network and accepts a typed address, with the same rules for both as the Qt client. It asks for Android's permission for the local network first and says what it is for.
- R42. The app keeps one server address, and says at the first connection when that address works only in the local network.
- R51. Everything the app asks of a server, its music and films included, works over every address the server lists as its own.
- R11. On a phone or tablet one person signs in with an email address, a password and, when the account has one, a two-factor code, and can sign out.
- R12. The sign-in screen says that an account without a password can use the web app and not yet this app.
- R13. On a TV each member signs in by a code or its QR code, which they approve in a client where they are already signed in, such as the web app.
- R14. The app connects to a server whose certificate comes from an authority that the owner of the device has installed on it.
- R15. The private key of a sign-in stays in Android's key storage and cannot be read out of it.

**Browsing and search**

- R16. The app offers music, films and series, each only when the account can see something of it, with a start page, the whole library as a list, and detail pages. Radio is always offered, because a person gets stations by choosing a country there.
- R17. Search finds music, films and series, and on a TV it works from the remote alone.
- R18. A person can play their playlists and mark favourites. On a phone or tablet they can also create a playlist and change its songs.

**Music and radio**

- R19. Music and radio go on while the app is in the background, and on a phone or tablet while the screen is off, with controls on the lock screen, in the notification and on a headset.
- R20. Songs that follow each other play gapless.
- R21. A now-playing screen shows the artwork, the queue and the lyrics.
- R22. Playback gives way to other sound as Android expects: it pauses for a call and goes on after it, and it pauses and stays paused when headphones are unplugged.
- R23. The person's equalizer and loudness normalization apply on the device. The settings page names the sound settings that have no effect there, such as crossfade.
- R43. A title chosen on a phone or tablet plays there, unless another device of the person is playing at that moment.
- R44. A phone or tablet plays at its own volume and follows neither the volume nor the mute of the account.
- R45. A song that the device cannot decode and the server does not convert is skipped, and the app names it and the server's setting.

**Films and series**

- R24. Films and episodes offer Resume and Start Over, Skip Intro, the person's setting to skip intros automatically, and the countdown to the next episode.
- R53. On a phone held upright a film stands above its page, which has the controls, the sound and subtitles, the quality and the next episodes. Turned, it fills the screen, and a tap shows a title bar and one console.
- R54. On a tablet the film stands beside a panel with its text and the next episodes, with the console below it. The player is dark in every look.
- R25. The person can choose the sound, the subtitles and the quality, and a choice of sound or subtitles for a series holds for its next episodes.

**Quality and network**

- R26. On a metered connection, phones and tablets stream music and video within a quality limit. It is on from the start with 720p for video and 160 kbps for music, and the person can change it or turn it off.
- R27. Outside that limit the server sends the original file whenever the device can play it and makes a stream it can play otherwise. HDR shows as HDR on a screen that supports it.
- R46. When the server cannot keep music within the limit, the original plays and the app says so once.
- R47. When the server cannot keep a film within the limit, the app asks before it plays the original over the metered connection.

**A shared TV**

- R28. A TV has the who's-listening picker, optional PINs and watching together, as [`CONCEPTS.md`](../../CONCEPTS.md#whos-listening-picker) and the [client core guide](../../docs-book/part-2-developer-guide/development/client-core.md) define them.
- R49. After standby a TV starts at the picker when several members are signed in or the last one has a PIN.

**Playing on other devices**

- R29. A phone or tablet can start a title on the person's other devices, move playback to them and control what plays there.
- R48. The player strip also shows what plays on another device of the person, films included, with that device's name.
- R30. A phone or tablet can receive playback while its app is open or playing.
- R31. A TV receives playback under the rules for a send to a shared device in the client core guide, and offers no sending.
- R32. The server gives phones and tablets a kind of destination of their own, and every client's list of devices shows it.
- R33. Playback goes on when the device changes between Wi-Fi and mobile data, and progress that could not be reported is reported later, also after the app was ended.
- R50. After an outage music starts again by itself for up to ten minutes, on the same sound output.

**Release**

- R34. Each release is a signed APK on GitHub that serves phones, tablets and TVs.
- R35. The same version goes to Google Play once Google has granted production access, which for a new personal account needs a closed test with 12 testers for 14 days in a row.
- R36. Before the first public APK, the app passes a check on one real phone and one real Android TV device. The check covers background playback, hardware decoding, HDR, surround sound and control by the TV's remote.

The devices and what they exchange:

```mermaid
flowchart TB
  Server[Bånder server]
  Phone[Phone or tablet: one person]
  TV[Android TV: a household]
  Other[Web app and Qt client]
  Server -->|streams| Phone
  Server -->|streams| TV
  Phone <-->|send and control| Other
  Phone -->|send| TV
  Other -->|send| TV
  Other -->|approve a member's sign-in| TV
```

### Key Flows

- F1. First start on a phone
  - **Trigger:** A1 opens the app for the first time.
  - **Actors:** A1, A3, A4
  - **Steps:** The app lists the servers on the network. A1 chooses one or types an address, signs in, and lands on the start page of the first kind of media the account can see.
  - **Covered by:** R10, R11, R12, R14, R16
- F2. First start on a TV
  - **Trigger:** A2 opens the app on a TV where nobody is signed in.
  - **Actors:** A2, A3, A4, A5
  - **Steps:** A2 chooses the server. The TV shows a code and a QR code. A2 approves the sign-in in the web app on a phone. The TV adds the member to the picker, and A2 picks themselves.
  - **Covered by:** R8, R10, R13, R28
- F3. Music on the way out
  - **Trigger:** A1 plays an album at home and leaves.
  - **Actors:** A1, A3, A4
  - **Steps:** The screen goes off and the music goes on. The phone changes from Wi-Fi to mobile data, and later songs keep to the quality limit. A1 skips a song from the lock screen.
  - **Covered by:** R19, R20, R26, R33
- F4. From phone to TV
  - **Trigger:** A1 has found a film on the phone and wants it on the TV.
  - **Actors:** A1, A2, A3, A4
  - **Steps:** A1 chooses the TV as the destination. The TV plays the film at once or asks first, as R31 says. A1 pauses it from the phone.
  - **Covered by:** R29, R31

### Acceptance Examples

- AE1. **Covers R26, R33.** **Given** the quality limit is on and a film plays over Wi-Fi, **when** the phone changes to mobile data, **then** the film goes on at the same position within the limit. **When** it returns to Wi-Fi, **then** the next title plays without the limit.
- AE2. **Covers R26.** **Given** the quality limit is on, **when** the phone changes to mobile data during a song, **then** the limit holds from the next song on.
- AE3. **Covers R22.** **Given** music plays through headphones, **when** a call comes in and ends, **then** the music goes on. **When** the headphones are unplugged, **then** it pauses and does not start on the loudspeaker.
- AE4. **Covers R30.** **Given** the phone app plays music in the background, **when** the person opens the list of devices in the web app, **then** the phone is in it. **When** the phone app is neither open nor playing, **then** the phone is not offered.
- AE5. **Covers R31.** **Given** member A uses the TV, **when** member B sends a film from their phone, **then** the TV asks, and on a no A's playback goes on unchanged and B is told.
- AE6. **Covers R27.** **Given** a film in a format the device cannot decode, **when** it is played, **then** the server makes a stream the device can play. **Given** a subtitle the app's player cannot draw, **when** it is chosen, **then** the server draws it into the picture.
- AE7. **Covers R16.** **Given** an account that can see music and no films or series, **when** the person signs in, **then** the app offers music and radio only.
- AE8. **Covers R3.** **Given** a phone without Google Play services, **when** the APK is installed, **then** signing in, background playback and sending to another device work.
- AE9. **Covers R37, R38.** **Given** a person looks at the artists in Music, **when** they tap TV and then Music, **then** they see the artists again.
- AE10. **Covers R39.** **Given** nothing has been played on this phone yet, **when** a person opens the app, **then** the bottom bar shows and no player strip lies above it.
- AE11. **Covers R44.** **Given** the account is muted in the web app, **when** the person plays a song on the phone, **then** it sounds.
- AE12. **Covers R22, R50.** **Given** music waits for the network, **when** the headphones are unplugged and the network returns, **then** nothing plays on the loudspeaker.
- AE13. **Covers R29, R48.** **Given** nothing plays, **when** the person starts a film on the TV from its page on the phone, **then** the phone never plays it, and the strip shows the film with the TV's name and can pause it.
- AE14. **Covers R10.** **Given** the permission for the local network was refused, **when** the person types an address in the home network, **then** the app names the missing permission. **When** they type a public address that leads outside the home, **then** the app connects.
- AE15. **Covers R51.** **Given** a server that lists `https://music.baander.app` and `http://192.168.1.10:8080`, **when** the app signed in over either address, **then** a song and a film play over that same address.
- AE16. **Covers R46, R47.** **Given** a server with audio conversion off and no video encoder, **when** the phone is on mobile data, **then** a song plays as the original with one notice, and a film asks first.
- AE17. **Covers R43.** **Given** the desktop app is open and paused, **when** the person taps an album on the phone, **then** it plays on the phone. **Given** the desktop app is playing, **then** the album plays there and the strip names it.
- AE18. **Covers R29.** **Given** a film was sent to a TV that asks, **when** the sender locks the phone and the TV's member accepts, **then** the film plays on the TV.
- AE19. **Covers R33.** **Given** a film plays, **when** the network is gone for five minutes, **then** the film waits and goes on at its position.

### Success Criteria

- Someone outside the project installs the APK on their phone, connects to their own server and plays something without asking for help. The same holds for a TV.
- On the devices of R36, playback starts within the targets in `STRATEGY.md`: music under 200 ms, films and episodes under 10 seconds.
- Next to the web app and the Qt client, the Android app is recognisably the same product, and no control in it is Google's.
- Enough people use the APK that 12 of them join the Play test.

### Scope Boundaries

**Deferred for later**

- Downloads for offline use. The C interface does not offer the core's download names yet.
- Watch parties and jams, administration, and editing metadata. They stay in the web app and the Qt client.
- Disc menus. The C interface has no names for them.
- Passkeys. The server accepts them only from web origins today.
- Push notifications. The server delivers Web Push to browsers only.
- Sending to a Chromecast.
- Creating an account, resetting a password and changing the rules of a smart playlist, which stay in the web app.
- Approving a TV's sign-in from the phone app.
- Web links and `baander://` links that open a page in the app.
- Android Auto, Wear OS, home screen widgets and picture-in-picture.
- Crossfade, exclusive output, and delays for sound and subtitles.
- A second server address for use away from home.
- Controls on the lock screen for what plays on another device.

**Outside this product's identity**

- Material design.
- Accounts, analytics or crash reports that go to anyone other than the person's own server.
- `ui/rn`, which this plan neither uses nor changes.

**Considered and not chosen**

- F-Droid. The owner chose Google Play and the APK. R3 keeps the way open.
- Huawei's AppGallery. Nobody asked for it yet, and the APK installs without it.

### Deferred to Follow-Up Work

- The Google Play listing of R35. It starts when 12 users of the APK have joined the closed test, which nobody can schedule. It needs screenshots for phone, foldable, tablet and TV, and a server that Google's reviewers can sign in to.

<!-- ce-section: work-relationships -->
### How This Work Fits Together

This plan covers the Android app, together with the changes to the client core and the server that it needs. What follows is the present understanding and not a committed roadmap.

- **Native HarmonyOS app** for HarmonyOS 5 and newer, planned after this one.
  - Depends on this plan for the rules it adds to the client core, the design rules for phone and tablet, and version A of the navigation.
  - Shares the C interface, the design tokens and the destination kind `mobile`.
  - Still to decide: its language and screens, its player, its key storage, a Huawei developer account, and a test device. Whether the client core builds with Huawei's native tools was not tried.
- **Apple TV app**, planned in `ROADMAP.md`.
  - Shares the C interface, so it gains the styled subtitles, the loudness function and the new names.
  - Can proceed independently of this plan.

### Dependencies / Assumptions

**Checked on 2026-12-26**

- The unchanged client core compiled with Android NDK 27.2 for `arm64-v8a`, `armeabi-v7a` and `x86_64` at API level 28. Each build linked into one shared library of 5.6 to 8.7 MB that exports the 19 functions of the C interface. Nothing has run on a device or an emulator.
- NDK 26.1 failed at configure time, in a compiler check of `packages/baander-audio-core/CMakeLists.txt`.
- There is no Kotlin binding. `ROADMAP.md` says it waits for an app that needs it, and this is that app.

**Changes this work needs outside `ui/android`**

- The server knows the destination kinds `browser`, `tv`, `dlna` and `cast` (`src/Session/Application/DTO/PlaybackDestinationKind.php`), so R32 adds to its API.
- No client has a quality limit for metered connections, and music has no quality choice at all. R26 needs a new rule in the core and may need the server to accept a limit for music.
- The search for servers on the local network is a class of the Qt client, `ui/qt/src/desktop/server_discovery.h`. The core has none.
- `ui/design-tokens` has no Android output, and `ui/DESIGN.md` has no section for tablets or TV. The rules of R37 to R41 belong there.
- The suite catalog, `packages/baander-configuration/resources/test-suites.json`, has no entry for `ui/android`. Its changes would start the backend suites, and no CI job builds with Gradle or the NDK.

**What a shared TV can reach**

- A TV member's sign-in reaches radio, lyrics, playlists, favourites, recommendations and viewing progress. The server refuses it the movie search and movie collections, so R17 needs another way to find films on a TV. The Qt TV mode offers no radio, so the Android TV screens for it have no model there.

**What only the owner can do**

- Open a Google Play account and verify the developer identity. Google has required verification on certified devices in some regions since 30 September 2026 and plans to everywhere in 2027, for APKs outside the store too.
- Provide or borrow the two devices of R36. The project has no Android device.
- Decide when the first production release of the server is out. A public app is of use only to people who can install a server.

**From sources that were not tried here**

- HarmonyOS up to 4.3 and EMUI run Android apps, and HarmonyOS 5 and newer do not. The project has no Huawei device, so R52 rests on tests with an Android image without Google's services.

### Outstanding Questions

**Deferred to implementation**

- Whether a disc backup's titles play without the menu through the C interface. U26 tries it. If they do not, the app leaves out the play button on such a title and says why.

### Sources / Research

- `/home/martin/dev/baander/.context/compound-engineering/ce-prototype/2026-12-26-android-navigation`: the prototypes behind R37 to R41 and R53 to R55, on the owner's machine only and kept as long as that folder is. `decisions.md` has the outcome, version A in `01-getting-around/screens/001-getting-around.html` is the navigation that was chosen, and `02-all-screens/screens/001-all-screens.html` has the player, the icon, the TV and all other screens. Planning does not need it, and where the two differ, the requirements here hold.
- `packages/baander-client-core/include/baander_client.h`: what an app supplies, the player and its optional abilities, and the clients for one person and for a household.
- `packages/baander-client-core/README.md`: the names each client offers, and what the server refuses a shared device.
- `packages/baander-client-core/swift`: the Swift layer over the same C interface, a model for the Kotlin one.
- `ui/qt/qml/screens` and `ui/qt/qml/components/Rail.qml`: the screens of the Qt client's TV mode.
- `docs/plans/2026-12-17-1919-feat-qt-client-10-foot-mode-plan.md`: the owner's decisions for a shared TV.
- `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`: what a TV member's sign-in may reach.
- `src/Auth/Infrastructure/Security/Passkey/PasskeyService.php` and `src/Shared/Application/Http/PublicOrigins.php`: why a passkey does not work from an app today.
- [Google's testing rule for personal developer accounts](https://support.google.com/googleplay/android-developer/answer/14151465?hl=en): 12 testers for 14 days in a row, for accounts created after 13 November 2023. An open test is possible only after production access.
- [Android developer verification](https://developer.android.com/blog/posts/android-developer-verification-rolling-out-to-all-developers-on-play-console-and-android-developer-console).
- HarmonyOS and Android apps: [EMUI](https://en.wikipedia.org/wiki/EMUI), [HarmonyOS 5](https://en.wikipedia.org/wiki/HarmonyOS_5).
- [Google's TV app quality rules](https://developer.android.com/docs/quality-guidelines/tv-app-quality): since 1 August 2026 a TV app with native code must support 64-bit and 16 KB memory pages.

---

## Planning Contract

**Product Contract preservation:** changed, each change confirmed by the owner on 2026-12-26. New: R42 to R55 and AE11 to AE19. Sharpened: R10 (permission), R19 (phones and tablets), R23 (equalizer and normalization apply), R26 (starting values), R29 (start a title elsewhere), R33 (reports survive a restart), AE10.

### Key Technical Decisions

**Client core and its Kotlin layer**

- KTD1. **The Kotlin layer lives beside the Swift one, in `packages/baander-client-core/kotlin`, and holds no rule.** It has hand-written JNI over `include/baander_client.h`, suspend functions for calls, and a `Flow` with a handle for `more`, `retry`, `hold` and `show` for watches. `ui/android` includes it as a Gradle module. Governs R4.
- KTD2. **One `HandlerThread` runs the core, and ExoPlayer uses the same looper.** The core allows one thread and waits for storage, signatures and the player's position, so the main thread would stall. A shared looper answers `position` without a hop. The player's adapter takes the looper as a parameter, so ExoPlayer can move to its own if signatures delay a pause too long. The clock is `SystemClock.elapsedRealtime()`, which counts sleep, and the wake-up is asked for again whenever the device wakes.
- KTD3. **ExoPlayer from AndroidX Media3 plays everything, without its FFmpeg extension.** (session-settled: user-approved — chosen over libmpv: its Android HDR output is unmerged, no supported Android library exists, and the usual builds are GPL.) What Android cannot decode, the server converts. Governs R20, R25, R27, R45.
- KTD4. **The player reports following items, gapless, processing, track selection and plain subtitles.** It does not report a second item, audio delay, outputs or exclusive output. Media3 has no FFmpeg stream index and leaves out tracks it cannot read, so counting would swap two tracks unnoticed. `select_track` therefore also carries the track's place, the number of its kind, codec, language and channels, and the app accepts only an unambiguous match. When there is none, the core asks the server for a stream with that track. Gapless holds between songs of equal sample rate and channel count. Governs R20, R23, R25.
- KTD5. **Text subtitles always reach the app as a file, and styled ones are drawn by the server.** A new ability `BAANDER_PLAYER_STYLED_SUBTITLES` stands beside `BAANDER_PLAYER_SUBTITLES`. Without it the core asks for text as WebVTT, also for an original file, and has the server draw ASS and SSA into the picture. Picture subtitles such as PGS come from the file, and the app draws them. Qt and any other player that sets both keeps its behaviour. Governs R25, R27.
- KTD6. **The sound stages run in C++ inside Media3's audio chain, on 16-bit samples.** Media3 gives custom processors 16-bit PCM and skips them on its float path, so float output stays off. The chain computes in floating point. It keeps its filter state only when a song ended and the next has the same format; after a jump it starts anew. Music never passes through undecoded, because the chain could not reach it, so an item carries whether it is music or video. Governs R23.
- KTD7. **Loudness is measured by the app and computed by the core.** A new C function takes decoded samples from any thread and answers with the loudness; the app decodes with Media3's `MediaExtractorCompat` over the shared `OkHttpClient` and `MediaCodec`. It measures only on an unmetered connection, since measuring fetches the whole song again. A song without a measurement plays at its own level. Governs R23, R26.
- KTD8. **Capabilities are read from the device, never from a fixed list.** The app builds the device description from `MediaCodecList` with profile, level and HDR type, the audio capabilities of the output, and the display. It reports `hls` as a transport beside files. When a TV's screen or receiver changes, the app makes a new client as soon as nothing plays. Governs R27.

**Rules in the core**

- KTD9. **A phone's rules follow from its destination kind.** For the kind `mobile` the core leaves volume and mute to the device (R44) and starts a chosen title there when the other device is paused (R43). Browsers, TVs and the Qt client keep their rules.
- KTD10. **The app reports facts about the network, and the core decides.** One operation tells whether the connection is metered and that the network changed. On a change the core reconnects at once. The limit is a setting of the device and lives in the core's storage.
- KTD11. **The limit picks from what the title offers.** For a film the core takes the best of the title's own `qualityChoices` within the limit as `qualityTier`, because an unknown tier falls back to Auto, which may be the original. For a song above the limit it asks `/api/stream/track` with `bitrate`. A quality picked in the player wins for that title. Governs R26, R46, R47.
- KTD12. **Reports wait in storage.** A play carries the time it happened and an id, two optional fields the server gains, so that a second sending is not counted twice. Film progress and plays that could not be sent are kept as entries of the core's storage and sent when the connection returns, for the client of one person as for a household. Each entry names its account by server and user, or by member. It is sent only while that account is signed in. It is deleted when that account signs out, when another account signs in on a device of one person, or when the member is removed. Governs R33.

**Server**

- KTD13. **Phones and tablets are one new destination kind, `mobile`.** It joins the kinds that answer for their own player. No code treats a phone and a tablet differently, and the device's name tells them apart. The web app rejects a whole snapshot with a kind it does not know, so server, web app and core change in one commit. No migration is needed: the column has no check constraint. Governs R32.
- KTD14. **Signed media addresses carry the origin the request came in on, when the server lists that origin.** `PublicOrigins::forRequest()` already does this for covers. `HmacStreamAuthAdapter` reads the request itself, so its six callers stay as they are. Addresses made outside a request keep `APP_URL`. Governs R51.
- KTD15. **Starting a title on a device is one request, whichever device it is.** `/api/session/transfer` takes an optional title, queue, position and state, and sets them in the transaction that moves the playback. No device but the target ever gets the title, and the source stops whatever it holds. The phone uses the same request with itself as the target, so that the session knows of a start beside a paused device. It plays the title first and then sends the request, because the server relays commands once a second and music has to start within 200 ms. Governs R29, R43.

**Android platform**

- KTD16. **The app tells the core when it can receive.** The table below decides when the connection is open. One new operation of the core says that no picture can be shown, so that a film sent to a phone in a pocket is refused as busy.

| State of the app | Connection | Takes a send |
|---|---|---|
| Visible | open | music and films |
| Hidden, music plays, waits for the network or is paused by the system | open | a phone takes music and refuses films; a TV refuses all as busy |
| Hidden, a send to or from this device is open | open until it ends, at most 3 minutes | nothing new |
| Anything else | `live.pause` | nothing; gone from the lists within 30 seconds |

- KTD17. **The playback service follows the core's state, not ExoPlayer's.** A `MediaLibraryService` presents the core's queue through a `SimpleBasePlayer`. While the core says that music plays, which includes reconnecting, the service stays in the foreground, holds the locks, keeps the audio focus and hears unplugged headphones; it answers those with `playback.pause`. While a call holds the sound or the network is gone, the player it presents reports that it wants to play and is loading, because Media3 keeps the service in the foreground for nothing less. A film never gets system media controls and pauses when the app is left, as Google's TV rules require. Governs R19, R22, R50.
- KTD18. **Keys are P-256 keys in the Android Keystore, without a second store.** The app turns the DER signature into the 64 bytes the core wants. It uses no StrongBox, which is slower. A self-test at the first start tells a person whose device cannot keep a key. Governs R15.
- KTD19. **Stored entries are single files in `noBackupFilesDir`, replaced atomically.** Backup and device transfer are switched off, because keys do not travel with them. `androidx.security-crypto` is deprecated, and Tink falls back to clear text. The PIN hash is the reference Argon2 code, built into the JNI library.
- KTD20. **One `OkHttpClient` serves the core, its socket and ExoPlayer.** They then share redirects, trust and the network security configuration, which allows `http` and authorities the person installed. Before a sign-in over `http` to a public address the app says that the connection is not encrypted. Governs R10, R14.
- KTD21. **`minSdk` 28, `targetSdk` 37.** Google Play requires 37 from August 2027. It makes the local network a permission, which also covers a public name that leads to a home address, so the app checks the resolved address before it blames the server. Governs R10.

**Screens**

- KTD22. **Compose foundation, without Material.** Navigation 3 and Media3's `ui-compose` do not depend on it. A Gradle check fails the build when `androidx.compose.material*` or `androidx.tv:tv-material` is on the classpath. Compose's experimental Styles API is not used. (session-settled: user-directed — chosen over Material components: the owner's design language is more important.) Governs R5.
- KTD23. **`ui/design-tokens` writes the Kotlin theme.** The output holds the moods, accents, type roles with their phone sizes, spacing, radii, durations and the TV scale. Icons come from Lucide through a generator like `ui/qt/scripts/generate-lucide-icons.mjs`. Fonts are the project's own files, converted for Android at build time. Governs R5.
- KTD24. **The window's width chooses the phone's or the tablet's layout, and the leanback feature chooses the TV's.** The open kind, section, page and position carry over when a window is folded, turned or resized. Governs R7, R40.

**Build and release**

- KTD25. **One job, `android-client-quality`, in `ci.yaml` builds and tests without a device.** The suite catalog lists it, and emulator tests run in a workflow of their own on GitHub. `ui/android` stays out of the Docker build context.
- KTD26. **The application id is `app.baander` and the release has its own tags, `android-v*`.** `qt-release.yaml` owns `v*` and would race for the same release and its `SHA256SUMS.txt`. The version code grows with each release across APK and Play. A release without the key fails.
- KTD27. **One RSA-4096 key signs the APK and is given to Play App Signing.** Android then lets a person change between the two without losing their sign-in. The key and the package name are registered with Google before the first public APK. Governs R34, R35.

### High-Level Technical Design

**Who does what.** Everything above the line of the C interface runs in Kotlin, everything below it is shared with other clients.

```mermaid
flowchart TB
  subgraph app[ui/android]
    Screens[Compose screens: phone, tablet, TV]
    Design[Own components from generated tokens]
    Service[MediaLibraryService]
    Engine[ExoPlayer adapter and sound chain]
    Platform[HTTP, socket, storage, keys, network facts]
  end
  subgraph core[packages/baander-client-core]
    Kotlin[Kotlin layer and JNI]
    C[C interface]
    Rules[Rules in C++]
  end
  Server[Bånder server]
  Screens --> Design
  Screens -->|call and watch by name| Kotlin
  Service -->|call and watch by name| Kotlin
  Kotlin --> C --> Rules
  Rules -->|asks for services| Platform
  Rules -->|names the items to play| Engine
  Engine -->|sound and focus| Service
  Platform --> Server
  Engine -->|signed media addresses| Server
```

**A film from the phone to a TV that somebody else uses** (F4, AE13, AE18):

```mermaid
sequenceDiagram
  participant P as Phone app
  participant S as Server
  participant T as TV app
  P->>S: move playback to the TV, with this film
  S->>T: prepare
  T->>T: ask the member, 30 seconds
  Note over P: hidden now, connection stays open for the send
  T->>S: accepted, plays
  S->>P: the film plays on the TV
  P->>P: the strip shows it with the TV's name
```

**When music stops for a reason outside the app** (R22, R50):

```mermaid
stateDiagram-v2
  [*] --> Playing
  Playing --> Held: a call or another short sound
  Held --> Playing: the sound comes back
  Playing --> Waiting: the network is gone
  Waiting --> Playing: it returns within 10 minutes
  Waiting --> Paused: 10 minutes passed
  Playing --> Paused: headphones unplugged, or the person
  Held --> Paused: headphones unplugged
  Waiting --> Paused: headphones unplugged, or the person
  Paused --> Playing: only the person
```

**Which stream a title gets on a phone** (R26, R27, R46, R47):

```mermaid
flowchart TB
  A{Metered and limit on?} -->|no| O[Original if the device can play it, else the server's stream]
  A -->|yes| B{Quality picked in the player?}
  B -->|yes| Q[That quality]
  B -->|no| C{Within the limit already, or can the server make it so?}
  C -->|yes| L[Stream within the limit]
  C -->|no, a song| N[Original, with one notice]
  C -->|no, a film| F[Ask the person first]
```

### Output Structure

```text
packages/baander-client-core/kotlin/
  build.gradle.kts
  src/main/kotlin/app/baander/client/      BaanderClient, Watch, Services, Playing
  src/main/cpp/                            JNI, sound chain, loudness, Argon2
  src/test/kotlin/                         tests with fake services on the host
ui/android/
  settings.gradle.kts, gradle/libs.versions.toml, gradlew
  design/                                  theme, icons, components
  playback/                                ExoPlayer adapter, service, capabilities
  app/                                     platform services, phone, tablet and TV screens
  scripts/                                 route check, icon and font generators
  README.md
ui/design-tokens/
  kotlin.mjs
  build/android/Theme.kt
```

### Sequencing

Five phases, each ending in a state that `master` can carry:

1. **Foundations** (U1 to U4): the project builds in CI, Kotlin reaches the core, and the design components exist.
2. **Server and core** (U5 to U12): every rule the screens need. U5, U6, U7 and U12 can run beside phase 1. U8, U9 and U10 follow in that order, because they change the same files, and U11 follows U8.
3. **Phone and tablet** (U13 to U19, U25 and U26).
4. **TV** (U20, U21).
5. **Release** (U22 to U24).

### System-Wide Impact

- **Web app:** its list of destination kinds changes with the server's (U6).
- **Qt client:** it gets no new behaviour. It builds the changed core, so its suites run on U6 to U12.
- **Swift layer:** the C interface grows (U12), so `BAANDER_CLIENT_INTERFACE` rises and `swift test` runs.
- **Sign-in and keys:** the app adds a key store and a client to the cryptographic inventory, `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`. No authentication rule changes.
- **Server API:** one new destination kind (U6), optional fields for a title in a transfer (U11) and for the time and id of a play (U10). Older clients may leave them out.
- **Media addresses:** U5 changes how every client gets signed media links. The signature covers the path and not the origin, so links issued before stay valid.
- **CI:** a new job and a new exclusion keep Android changes from starting 12 unrelated jobs.

### Risks and Dependencies

- **Signing speed is unknown.** No source gives a figure for TV hardware, and every request is signed. U3 measures it on both devices as soon as they exist; the first stop condition says what follows.
- **The toolchain's stated ranges do not quite meet.** Kotlin 2.5.0 names Android Gradle Plugin up to 9.4.1, while 9.5.3 is current. U1 settles the set and pins it.
- **Android 17 silences sound from the background without an error.** KTD16 and KTD17 keep the service in the foreground. U25 tests it on a phone image of API 37 with Android's setting that turns the silence into a failure. TV images end at API 36, so U24 records the TV's Android version and names background music on an Android 17 TV as unchecked when the device runs an older one.
- **Ogg Opus may leave a gap.** Media3's reader appears not to trim the end of the last page. U13 checks it with a gapless album. If the gap is there, the app trims by the song's known length.
- **Only one TV will be tested.** HDR, surround sound and mode switching differ by model. The README names the devices that were checked.
- **TV emulator images differ in what they run.** The API 34 images on this machine are 32-bit x86; the plan's `x86_64` library needs the images of API 36.
- **Emulators cannot stand in** for 32-bit ARM, HDR, surround sound or hardware keys. U24 covers them.

### Sources that shaped these decisions

- [Media3 releases](https://developer.android.com/jetpack/androidx/releases/media3) and its audio sink, `DefaultAudioSink`, for KTD3, KTD4 and KTD6.
- [mpv's open change for HDR on Android](https://github.com/mpv-player/mpv/pull/18858) and [mpv's licence](https://github.com/mpv-player/mpv/blob/master/Copyright), for KTD3.
- [The local network permission](https://developer.android.com/privacy-and-security/local-network-permission), for KTD21.
- [Sound from the background on Android 17](https://developer.android.com/about/versions/17/changes/bg-audio), for KTD16 and KTD17.
- [The Android Keystore](https://developer.android.com/privacy-and-security/keystore), for KTD18.
- [Signing an app for Google Play](https://developer.android.com/studio/publish/app-signing), for KTD27.
- Commit `f50af2009`, which added the kind `tv`, is the pattern for U6. Commit `b569ca059`, which added `ui/qt`, is the pattern for U1.

---

## Implementation Units

### Unit Index

| Unit | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Project, build and CI | `ui/android`, `.github/workflows/ci.yaml`, `test-suites.json` | - |
| U2 | Kotlin layer over the C interface | `packages/baander-client-core/kotlin` | U1 |
| U3 | Platform services and early device check | `ui/android/app` | U2 |
| U4 | Design system without Material | `ui/design-tokens`, `ui/android/design`, `ui/DESIGN.md` | U1 |
| U5 | Media links for the address in use | `src/Transcode`, operator guide | - |
| U6 | Destination kind `mobile` | `src/Session`, `ui/web`, client core | - |
| U7 | Finding and checking a server | client core | - |
| U8 | A phone's volume, and what plays | client core | U6 |
| U9 | Quality limit | client core | U7, U8, U12 |
| U10 | Outages and stored reports | client core, `src/Activity` | U9 |
| U11 | Start a title on a device, refuse a film | client core, `src/Session` | U6, U8 |
| U12 | Styled subtitles and loudness in the C interface | client core | - |
| U13 | Music player | `ui/android/playback` | U3, U8 to U12 |
| U25 | Playback service | `ui/android/playback` | U13 |
| U14 | Equalizer and normalization | Kotlin layer, `ui/android/playback` | U12, U13 |
| U15 | First start, sign-in and settings | `ui/android/app` | U3, U4, U5, U7, U8, U9 |
| U16 | Browsing and search on a phone | `ui/android/app` | U15, U25 |
| U17 | Player strip, now playing, other devices | `ui/android/app` | U11, U16 |
| U18 | Tablet layout and changing windows | `ui/android/app` | U17 |
| U19 | Video player | `ui/android/playback` | U9, U12, U25 |
| U26 | Film and series pages | `ui/android/app` | U17, U19 |
| U20 | TV: members and browsing | `ui/android/app` | U15, U16 |
| U21 | TV: playback, sends and standby | `ui/android/app` | U20, U26 |
| U22 | Accessibility and restoration | `ui/android` | U18, U21 |
| U23 | Signed release and documents | release workflow, `THIRD_PARTY.md` | U17 |
| U24 | Device check and first public APK | `ui/android/README.md` | U22, U23 |

### Phase 1: Foundations

### U1. Project, build and CI

- **Goal:** An empty app builds for all processors, installs on a phone and a TV emulator, and is checked in CI.
- **Requirements:** R1, R2, R5, R55
- **Dependencies:** none
- **Files:** `ui/android/settings.gradle.kts`, `ui/android/gradle/libs.versions.toml`, `ui/android/app/`, `ui/android/.gitignore`, `ui/android/README.md`, `.dockerignore`, `.github/workflows/ci.yaml`, `.github/workflows/android-emulator.yml`, `packages/baander-configuration/resources/test-suites.json`, `packages/baander-dev-ci/tests/Suites/SelectionTest.php`, `packages/baander-dev-ci/tests/Suites/SelectTest.php`, `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `ROADMAP.md`, `STRATEGY.md`, `PRODUCT.md`
- **Approach:**
  1. Settle Gradle, plugin, Kotlin and Compose versions that build together, then pin them, NDK 27.2.12479018 and CMake.
  2. One manifest for all devices: leanback and touchscreen are not required, and a TV banner is present.
  3. Add the Material check of KTD22.
  4. Exclude `ui/android/**` where `ui/qt/**` is excluded, and list the job of KTD25 with claims on `ui/android/**`, `ui/design-tokens/**`, `packages/baander-client-core/**` and `packages/baander-audio-core/**`.
  5. Update the documents: Android is active, `ui/rn` stays out of scope, and a native HarmonyOS app is planned after it.
- **Patterns to follow:** commit `b569ca059`; `docs/solutions/developer-experience/one-workflow-tree-for-forgejo-and-github.md`
- **Execution note:** Mostly configuration. Prove it with a build and an installation, not with unit tests.
- **Test scenarios:**
  - A change in `ui/android/app` selects `android-client-quality` and no backend job.
  - A change in `ui/design-tokens` or in `packages/baander-client-core/kotlin` selects the Android job too.
  - A Material dependency added to a module fails the build with its name.
- **Verification:** The job is green on a pushed branch, and the empty app starts on a phone, a tablet and a TV emulator.

### U2. Kotlin layer over the C interface

- **Goal:** Kotlin code calls operations and watches states of the core, with the same guarantees as the Swift layer.
- **Requirements:** R4
- **Dependencies:** U1
- **Files:** `packages/baander-client-core/kotlin/`, `packages/baander-client-core/Package.swift`, `packages/baander-client-core/README.md`, `docs-book/part-2-developer-guide/development/client-core.md`, `.github/workflows/client-core.yml`
- **Approach:** Per KTD1 and KTD2.
  1. `wake_at` arrives before the create function returns, so the run is always posted.
  2. Text crosses as bytes, because JNI's own text format changes emoji.
  3. Every call into Kotlin is followed by a check for an exception.
  4. States may be conflated; names that report changes, such as `live.changes`, may not.
  5. The core also builds with the NDK in `client-core.yml`.
- **Patterns to follow:** `packages/baander-client-core/swift/Sources/BaanderClient/Core.swift`, `swift/Tests/BaanderClientTests/`
- **Test scenarios:** (on the host JVM with fake services; what differs on a device is left to U3)
  - An unknown name fails with the core's code and sentence.
  - A sign-in and a read return typed values, and an unknown member in the answer is ignored.
  - A watch grows by `more` and ends when its scope is cancelled; its receiver is gone afterwards.
  - A cancelled call resumes once and cancels its request.
  - A request that fills a buffer delivers its bytes in order when the body arrives before `http_receive`.
  - A client closed while a request is open fails every waiting call with `client_ended` and releases the global reference.
  - An exception thrown by a service becomes a failure and leaves none pending.
  - Text with emoji and Danish letters survives both ways.
- **Verification:** The host tests pass with a debug build of the core, whose thread check would end the process on a wrong thread.

### U3. Platform services and early device check

- **Goal:** The core signs in and keeps its live connection from an Android process.
- **Requirements:** R3, R14, R15
- **Dependencies:** U2
- **Files:** `ui/android/app/src/main/kotlin/app/baander/platform/`, `ui/android/app/src/main/res/xml/network_security_config.xml`, `ui/android/app/src/main/res/xml/data_extraction_rules.xml`, `ui/android/app/src/androidTest/`, `docs-book/part-2-developer-guide/architecture/cryptographic-inventory.md`
- **Approach:** Per KTD18 to KTD20. Redirects are followed only when the core asks. Failures map to unreachable, timed out, interrupted and invalid, and an untrusted certificate gets its own sentence. A small diagnostic screen in debug builds measures 100 signatures in a row, 50 covers during playback and the delay of a pause meanwhile, so the check needs no other tool. The client is created without a player here; U13 adds it.
- **Test scenarios:**
  - A signature with a short and with a high-bit r or s becomes 64 bytes that verify.
  - A write that is cut off leaves the earlier entry readable.
  - A key that is missing after a restore leads to the sign-in and not to a crash.
  - A 302 answer reaches the core as 302 when it asked for no redirects.
  - A server with an authority that is only installed by the person is reached by the app and by ExoPlayer.
  - Requests over `http` to `10.0.2.2` work, and a WebSocket stays open for five minutes.
  - Argon2id matches the vectors of RFC 9106.
- **Verification:** Instrumented tests pass on an emulator image without Google's services. When the owner's devices exist, the signing times on both are recorded in the commit message and compared with the first stop condition.

### U4. Design system without Material

- **Goal:** Every control the screens need exists once, in Bånder's design language, for touch and for a remote.
- **Requirements:** R5, R6, R8
- **Dependencies:** U1
- **Files:** `ui/design-tokens/kotlin.mjs`, `ui/design-tokens/build.mjs`, `ui/design-tokens/tests/kotlin-theme.test.mjs`, `ui/design-tokens/build/android/Theme.kt`, `ui/android/design/`, `ui/android/scripts/`, `ui/DESIGN.md`, `ui/ICON-GUIDE.md`, `THIRD_PARTY.md`
- **Approach:** Per KTD22 and KTD23.
  1. Components: text by role, button, icon button, field, tabs, bottom words, row, card, shelf, grid, seek bar, the well, switch, menu, sheet, dialog, notice, loading and error states.
  2. One indication draws pressed, focused and selected from the tokens; there is no ripple.
  3. `ui/DESIGN.md` gets sections for phone, tablet and TV with the rules of R37 to R41, the minimum touch size of 48 dp, and the bottom words that wrap into two rows when they do not fit.
- **Patterns to follow:** `ui/design-tokens/qml.mjs`, `ui/web/src/shared/theme/well.ts`, the controls of the second prototype
- **Test scenarios:**
  - The generated theme has every mood and accent, and `--check` fails after a manual change.
  - Screenshots of each component in dark and light, at 100 and 200 percent text, focused and unfocused.
  - The seek bar moves by touch, by arrow keys and by a screen reader's actions.
  - Only one surface on a screen draws the well.
- **Verification:** The screenshot tests pass in CI, and the controls match the approved sheet of the second prototype.

### Phase 2: Server and core

### U5. Media links for the address in use

- **Goal:** A phone that signed in over a listed address also plays over it.
- **Requirements:** R51
- **Dependencies:** none
- **Files:** `src/Transcode/Infrastructure/Auth/HmacStreamAuthAdapter.php`, `config/services.yaml`, `tests/Integration/StreamSigningOriginTest.php`, `tests/Unit/Transcode/Infrastructure/Auth/HmacStreamAuthAdapterTest.php`, `docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md`, `packages/baander-dev-environment/`, `docs-book/part-2-developer-guide/getting-started/development-environment.md`
- **Approach:** Per KTD14. The adapter gets `PublicOrigins` and `RequestStack` in `config/services.yaml`; the port and its callers stay as they are. A preview gets an optional loopback port: it publishes the preview's frontend on `127.0.0.1` and lists that address in `AUTH_EXTRA_ORIGINS`, as `packages/baander-dev-qualification/src/Fixtures/Web/RuntimeWorkflow.php` does. An emulator reaches it with `adb reverse` on the same port. The operator page names the two settings, `BAANDER_ORIGIN` and `BAANDER_LISTEN_ADDRESS`, the listing of a second address, HTTPS and a private authority.
- **Test scenarios:**
  - Covers AE15. A delivery asked for over a listed second origin returns an address with that origin, and the address plays.
  - A request with a `Host` that is not listed gets `APP_URL`.
  - A manifest, a segment and a subtitle asked for over the second origin stay on it.
  - A signature made for one origin is valid on the other, as before.
  - A preview with the loopback port answers a sign-in and a song over it, and one without the port publishes nothing new.
- **Verification:** The backend suite passes, and a film and a song play in the preview over a second listed address.

### U6. Destination kind `mobile`

- **Goal:** Phones and tablets register as what they are and follow every recovery rule of a browser tab.
- **Requirements:** R30, R32
- **Dependencies:** none
- **Files:** `src/Session/Application/DTO/PlaybackDestinationKind.php`, `src/Session/Interface/Request/RegisterPlaybackEndpointRequest.php`, `src/Session/Interface/Resource/PlaybackDestinationResource.php`, `openapi.json`, `ui/web/src/shared/api-client/gen/`, `ui/web/src/features/session/services/playback-protocol.ts`, `ui/web/src/features/session/services/playback-status.ts`, `packages/baander-client-core/src/playback/session_client.cpp`, `packages/baander-client-core/include/baander_client.h`, `tests/Integration/PlaybackMobileDestinationTest.php`, `CONCEPTS.md`, `src/Session/README.md`
- **Approach:** Per KTD13, in one commit. The companion keeps refusing every kind but `dlna` and `cast`.
- **Patterns to follow:** commit `f50af2009` without its migration; `tests/Integration/PlaybackTvDestinationTest.php`
- **Test scenarios:**
  - A `mobile` endpoint registers, is listed, takes a transfer and is released when it is gone.
  - Another device overrides a vanished phone.
  - The web app accepts a snapshot with a `mobile` destination and offers "Play here anyway" for it.
  - A companion that registers as `mobile` is refused.
- **Verification:** Backend, web and core suites pass, and the generated client matches `openapi.json`.

### U7. Finding and checking a server

- **Goal:** The core lists servers of the local network, checks an address before a password is sent, and says why a connection failed.
- **Requirements:** R10, R42
- **Dependencies:** none
- **Files:** `packages/baander-client-core/src/app/session_names.cpp`, `packages/baander-client-core/src/auth/server_address.cpp`, `packages/baander-client-core/src/api/failure.cpp`, `packages/baander-client-core/src/live/server_announcements.cpp`, `packages/baander-client-core/src/playback/endpoint_client.cpp`, `packages/baander-client-core/README.md`, and tests beside them
- **Approach:**
  1. Move the rules for an answer to the search from `ui/qt/src/desktop/server_discovery.cpp` into the core. The app keeps the UDP socket and hands over each answer. The Qt client uses the moved rules.
  2. A name checks an address without credentials; `ApiClient` has the check already.
  3. A refused origin, a wrong clock and a refused destination kind each get a sentence that says who can fix it.
  4. The answer to the check says whether the address is private.
- **Test scenarios:**
  - An answer with a missing field, a text over 256 characters or `http` on a public address is dropped.
  - A server that stops answering leaves the list after five seconds.
  - An address without a Bånder server fails before any credential is sent.
  - The refusal `htu does not match request URI` reads "This server does not accept the address … Its administrator has to set it as the server's address."
  - An older server that refuses `mobile` is asked again only at the next connection, and `playback.devices` carries the message.
- **Verification:** The core's and the Qt client's suites pass.

### U8. A phone's volume, and what plays

- **Goal:** The core gives a phone its own volume, and tells every app of the C interface what music is doing.
- **Requirements:** R16, R23, R44, R45
- **Dependencies:** U6
- **Files:** `packages/baander-client-core/src/playback/music_playback.cpp`, `packages/baander-client-core/src/playback/now_playing.cpp`, `packages/baander-client-core/src/app/device_player.cpp`, `packages/baander-client-core/src/settings/sidebar.cpp`, `packages/baander-client-core/src/app/playback_names.cpp`, `packages/baander-client-core/src/app/settings_names.cpp`, `packages/baander-client-core/src/app/music_names.cpp`, `packages/baander-client-core/README.md`, and tests beside them
- **Approach:** Per KTD9.
  1. `playback` gains `waiting`, `reconnecting` and `message`.
  2. `library.mediaTypes` gains the kinds that the account's libraries fill, beside the present list that the Qt client uses.
  3. A name lists the sound settings without effect, from `unavailableSettings()`.
  4. Apps of the C interface skip a song refused for itself; the Qt client keeps stopping.
  5. A new name `activity.notPlayed` reads `/api/user/albums/not-played`, which only a C++ class reads today.
- **Test scenarios:**
  - Covers AE11. A muted account leaves the player of a `mobile` client at full level, and a change of its volume is not written to the account.
  - Covers AE7. An account with only music gets `music` as filled, and the present list is unchanged.
  - A queue of a WMA song and a FLAC song, on a server without conversion, plays the FLAC song and names the other.
  - A queue in which no song can play stops with one message.
  - A TV and a browser keep their rules for volume.
- **Verification:** The core's suites and the Qt client's suites pass without changed expectations.

### U9. Quality limit

- **Goal:** On a metered connection the core keeps music and films within the person's limit, or says that it cannot.
- **Requirements:** R26, R46, R47
- **Dependencies:** U7, U8, U12
- **Files:** `packages/baander-client-core/src/playback/track_sources.cpp`, `packages/baander-client-core/src/playback/video_session.cpp`, `packages/baander-client-core/src/playback/video_playback.cpp`, `packages/baander-client-core/src/settings/quality_limit.cpp`, `packages/baander-client-core/src/app/playback_names.cpp`, `packages/baander-client-core/CMakeLists.txt`, `packages/baander-client-core/api-routes.json`, `CONCEPTS.md`, and tests beside them
- **Approach:** Per KTD10 and KTD11. This unit creates the operation of KTD10 for the state of the network, which U10 uses. A change of the limit or the connection drops the answers and encodes of songs that wait. A running film changes its quality at its position, and tries again when the stream is being renewed at that moment.
- **Test scenarios:**
  - Covers AE1. A film moves to 720p at its position when the connection becomes metered, and the next title plays the original when it no longer is.
  - Covers AE2. The song that plays goes on, and both songs already queued are asked for again within the limit.
  - Covers AE16. A 403 for conversion plays the original song with one notice for the session, and a film without a smaller choice waits for the person's answer.
  - A song of 128 kbps stays an original under a limit of 160.
  - A film of 480 lines keeps its own height and is not asked for at 720.
  - A quality picked in the player stays for that title.
- **Verification:** The core's suites pass with the fakes in `packages/baander-client-core/tests/support`.

### U10. Outages and stored reports

- **Goal:** Playback survives a lost connection, and no progress is lost when Android ends the app.
- **Requirements:** R33, R50
- **Dependencies:** U9
- **Files:** `packages/baander-client-core/src/media/music_recovery.cpp`, `packages/baander-client-core/src/media/viewing_progress.cpp`, `packages/baander-client-core/src/playback/video_playback.cpp`, `packages/baander-client-core/src/playback/music_playback.cpp`, `packages/baander-client-core/src/members/offline_report_queue.cpp`, `packages/baander-client-core/src/app/personal_player.cpp`, `packages/baander-client-core/src/app/device_player.cpp`, `src/Activity/Interface/Request/PlayActivityRequest.php`, `src/Activity/`, `openapi.json`, `ui/web/src/shared/api-client/gen/`, and tests beside them
- **Approach:** Per KTD10 and KTD12. The time that music may wait becomes ten minutes for clients of the C interface; the Qt client keeps two. Music in the client of a household reconnects by the same rule. A film waits as music does and shows it. A report keeps the time at which it was made.
  A signed-in request whose DPoP proof is refused for its time or its address gets a stable code of its own, because `ExceptionSubscriber` replaces the reason of every 403 with a general sentence. The core then says what sign-in says already: check the clock of the device, or the address.
- **Test scenarios:**
  - Covers AE19. A film whose request fails waits, and goes on at its position after five minutes.
  - Music goes on after nine minutes and stays paused after eleven.
  - Covers AE12. A pause during the outage ends the waiting.
  - A report made without a connection is sent by the next process.
  - A play sent twice with the same id is counted once, at the time it happened.
  - A signed-in request from a device whose clock is an hour off is answered with the sentence about the clock.
  - Reports of an account that signed out are dropped.
  - A sign-in expires with reports in storage, and another account signs in after a restart: no report is sent, and the entries are gone.
  - A household's report goes to the member who watched.
- **Verification:** The backend, core and Qt client suites pass.

### U11. Start a title on a device, refuse a film

- **Goal:** A phone starts a film on the TV without playing it, and a phone in a pocket refuses one.
- **Requirements:** R29, R30, R31, R43
- **Dependencies:** U6, U8
- **Files:** `src/Session/Application/Service/PlaybackCoordinator.php`, `src/Session/Interface/Request/`, `openapi.json`, `ui/web/src/shared/api-client/gen/`, `packages/baander-client-core/src/playback/session_client.cpp`, `packages/baander-client-core/src/playback/playback_commands.cpp`, `packages/baander-client-core/src/app/playback_names.cpp`, `packages/baander-client-core/src/app/video_names.cpp`, `packages/baander-client-core/src/members/send_arbitrator.cpp`, `packages/baander-client-core/src/members/household_playback.cpp`, and tests beside them
- **Approach:** Per KTD9, KTD15 and KTD16. A film is refused on `load` as on `prepare`, because a phone that already plays gets `load`. The operation takes a song, an album, a playlist, a film or an episode and the device's id. A refusal of the TV comes back as the message the sender reads today.
- **Test scenarios:**
  - Covers AE13. A film started on the TV never opens an item in the phone's player, also when a third device is active and when the phone plays music.
  - Covers AE17. A chosen album starts on the phone when the other device is paused, and on the other device when that one plays. In both cases the phone can move the playback afterwards.
  - Covers AE5. A refused send leaves the TV's playback and reports the refusal to the sender.
  - A film sent to a phone that says it shows no picture is refused as busy, and its music goes on.
  - A TV that is hidden refuses every send as busy.
- **Verification:** The core's suites pass, and a send between two clients works against the preview.

### U12. Styled subtitles and loudness in the C interface

- **Goal:** An app of the C interface can draw plain subtitles itself and have loudness measured.
- **Requirements:** R23, R25, R27
- **Dependencies:** none
- **Files:** `packages/baander-client-core/include/baander_client.h`, `packages/baander-client-core/src/c/platform_player.cpp`, `packages/baander-client-core/src/c/platform_services.cpp`, `packages/baander-client-core/src/c/interface.cpp`, `packages/baander-client-core/src/playback/video_playback.cpp`, `packages/baander-client-core/src/playback/video_session.cpp`, `packages/baander-client-core/swift/Sources/BaanderClient/`, `packages/baander-client-core/tests/c/`, `ui/qt/src/playback/mpv_video_player.cpp`
- **Approach:** Per KTD4 to KTD7. Raise `BAANDER_CLIENT_INTERFACE`. `baander_player_item` gains whether it is music or video, and `select_track` the facts of KTD4. Whichever of U2 and U12 lands second updates the Kotlin binding.
- **Test scenarios:**
  - A player with plain subtitles only gets a WebVTT file for an SRT stream inside an original MKV, a stream with the subtitle drawn in for an ASS stream, and the file's own track for PGS.
  - A player that finds no unambiguous track answers 0, and the core asks the server for a stream with the chosen one.
  - The Qt player gets ASS as a file, as before.
  - Loudness computed through the C function equals the C++ result for the same samples.
  - A client without the loudness service names `normalization` among the settings without effect.
- **Verification:** The core's suites, the C test and `swift test` pass.

### Phase 3: Phone and tablet

### U13. Music player

- **Goal:** Music and radio play as the core orders, without a gap.
- **Requirements:** R20, R23, R27
- **Dependencies:** U3, U8, U9, U10, U11, U12
- **Files:** `ui/android/playback/src/main/kotlin/app/baander/playback/`, `ui/android/playback/src/test/`, `ui/android/playback/src/androidTest/`
- **Approach:** Per KTD2 to KTD4 and the music half of KTD8.
  1. A growing file holds a song that the server converts; the data source waits for more bytes and names the length when it is known. Media3 keeps an Ogg item of unknown length unseekable, so a jump after the file is whole replaces the item.
  2. Songs that follow are added to ExoPlayer's list, so that it plays them without a gap.
- **Patterns to follow:** `ui/qt/src/playback/mpv_music_player.cpp`, `ui/qt/src/playback/encoded_track_streams.cpp`
- **Test scenarios:**
  - An end reported for an item that was replaced changes nothing.
  - A song that the server converts plays from a file that is still growing, and a jump beyond its end waits.
  - A jump in a converted song whose file is whole lands at its place and not at the start.
  - Two songs cut from one continuous tone join without silence, in FLAC, MP3, AAC and Ogg Opus.
- **Verification:** The host and emulator tests pass.

### U25. Playback service

- **Goal:** Playback goes on in the background, gives way to other sound, and is controlled from outside the app.
- **Requirements:** R19, R22, R30, R50; F3
- **Dependencies:** U13
- **Files:** `ui/android/playback/src/main/kotlin/app/baander/playback/service/`, `ui/android/playback/src/test/`, `ui/android/playback/src/androidTest/`
- **Approach:** Per KTD16 and KTD17.
  1. The session exists with an empty player before the core does, because `onGetSession` runs on the main thread and has to answer at once.
  2. `onTaskRemoved` is overridden: Media3's own version asks the player from the main thread and would end the app. It decides from a copy of the core's state and pauses on the core's thread.
  3. Play from the lock screen after a restart opens the connection first and waits for the position.
  4. A pause that Android caused keeps the service in the foreground until the sound returns.
  5. The app tells the core when the connection becomes metered, stops being metered or changes, and when it can show no picture.
- **Test scenarios:**
  - Covers AE3. A call pauses and music returns after it; unplugged headphones pause for good.
  - Covers AE12. Headphones unplugged during an outage leave the loudspeaker silent when the network returns.
  - Covers AE4. The connection closes when the app is hidden and nothing plays.
  - Covers AE2. A connection that becomes metered during a song reaches the core, and the next song is asked for within the limit.
  - A film sent while the app is hidden is refused, and the music goes on.
  - Sound started while the app is hidden is not silenced when Android's hardening is set to fail.
  - The app is swiped away: music that plays goes on, and paused music ends the service without a crash.
- **Verification:** The host and emulator tests pass, and an hour of background playback on an emulator ends no service.

### U14. Equalizer and normalization

- **Goal:** The person's sound settings are heard on Android.
- **Requirements:** R23
- **Dependencies:** U12, U13
- **Files:** `packages/baander-client-core/kotlin/src/main/cpp/sound_chain.cpp`, `packages/baander-client-core/kotlin/src/test/`, `ui/android/playback/src/main/kotlin/app/baander/playback/sound/`
- **Approach:** Per KTD6 and KTD7. The chain takes the five stage kinds of `baander_client.h` in the order the core gives them. A song that follows keeps the processing of the one before until the core sets its own.
- **Test scenarios:**
  - A sine through each filter shape has the level that `equalizerResponseDb` gives, within 0.1 dB.
  - The limiter lets no sample pass its limit on a signal of full scale with 12 dB of gain.
  - A neutral chain returns the samples unchanged.
  - The loudness of a FLAC file matches the core's own measurement within 0.1 LU.
  - Nothing is measured on a metered connection.
  - Changing the equalizer during a song makes no click above the noise of the signal.
- **Verification:** The chain uses under 5 percent of one core on the real TV with ten filters. Until that device exists, the figure from an emulator is recorded as provisional.

### U15. First start, sign-in and settings

- **Goal:** A person gets from the first start to their library, and understands it when something is in the way.
- **Patterns to follow:** start, settings and messages of the second prototype
- **Requirements:** R10, R11, R12, R14, R42; F1
- **Dependencies:** U3, U4, U5, U7, U8, U9
- **Files:** `ui/android/app/src/main/kotlin/app/baander/start/`, `ui/android/app/src/main/kotlin/app/baander/settings/`, `ui/android/app/src/test/`
- **Approach:** Per KTD20 and KTD21. Navigation 3 holds the pages; every page can lead to "Change server" when the server cannot be reached. Account pages cover an unconfirmed email address and an account without a library. The settings hold quality, equalizer, appearance, devices and sign-out. The email address stays when the person leaves the app to fetch a code; the password does not.
- **Test scenarios:**
  - Covers AE14. With the permission refused, a home address names the permission and a public one connects.
  - A public name that leads to a home address asks for the permission.
  - An address without a server fails before the sign-in shows.
  - A private address shows the notice of R42 once.
  - `http` to a public address says that the connection is not encrypted.
  - A wrong code shows the core's sentence and keeps the address and the page.
  - An account that has no password reads what R12 says.
  - An account whose email address is not confirmed gets its page and not a row of failures.
- **Verification:** Screenshot and flow tests pass, and a person signs in to the preview from a phone emulator.

### U16. Browsing and search on a phone

- **Goal:** A person finds and plays everything their account can see.
- **Requirements:** R9, R16, R17, R18, R37, R38, R41
- **Dependencies:** U15, U25
- **Files:** `ui/android/app/src/main/kotlin/app/baander/library/`, `ui/android/app/src/main/kotlin/app/baander/search/`, `ui/android/scripts/check-domain-routes.mjs`, `ui/android/app/src/test/`
- **Approach:** Pages read by the names in `packages/baander-client-core/README.md`; the route check refuses a server path in Kotlin. The start page of music joins recently played, recently added, playlists, albums not played in a while, and favourites. Search asks `search.music`, `search.movies` and `series.list` and shows what has arrived.
- **Patterns to follow:** version A of the prototype; `ui/qt/scripts/check-domain-routes.mjs`
- **Test scenarios:**
  - Covers AE7. An account with only music sees Music, Radio and Search.
  - Covers AE9. Tapping TV and then Music returns to the artists.
  - Back from an album returns to the grid at its position.
  - A list of 10,000 songs scrolls to its end without holding all of them.
  - One failed part of a search leaves the others visible, with a way to try again.
  - Pressing and holding a song opens its menu, and "Add to queue" changes the queue.
  - A playlist is created, gets a song, loses it and changes its order.
- **Verification:** The flows run on an emulator against the preview, and every page has a screenshot in both looks.

### U17. Player strip, now playing, other devices

- **Goal:** What plays is always in reach, here or on another device.
- **Requirements:** R21, R29, R39, R48; F4
- **Dependencies:** U11, U16
- **Files:** `ui/android/app/src/main/kotlin/app/baander/playing/`, `ui/android/app/src/test/`
- **Approach:** The strip and the page read `playback`, so they show the same here and elsewhere. The device list offers to move playback, to start a title there, "Play here" and "Play here anyway". The volume keys change the other device's volume while the app is open and controls it.
- **Test scenarios:**
  - Covers AE10. No strip before anything was played, and one after a restart with the last song.
  - Covers AE13. A film on the TV shows in the strip with the TV's name, without "next".
  - A refused start shows "Play here anyway" as a button.
  - The page follows the lyrics and jumps to a tapped line.
  - Dragging the page down closes it, and a drag that stops halfway returns it.
- **Verification:** F4 runs between a phone emulator and the Qt client's TV mode against the preview.

### U18. Tablet layout and changing windows

- **Goal:** A tablet uses its width, and no change of the window loses the person's place.
- **Requirements:** R7, R40
- **Dependencies:** U17
- **Files:** `ui/android/app/src/main/kotlin/app/baander/shell/`, `ui/android/app/src/test/`
- **Approach:** Per KTD24.
- **Test scenarios:**
  - A window that goes from 1280 dp to 600 dp keeps the open album and its position.
  - An upright tablet starts with the side panel closed, and the panel lies over the page.
  - Turning the device during a song does not interrupt it.
  - A phone held sideways keeps the bottom words and the strip.
- **Verification:** Screenshots of phone, foldable and tablet sizes in both directions match version A of the first prototype.

### U19. Video player

- **Goal:** Films and episodes play in the best form the device can show.
- **Requirements:** R25, R26, R27, R33
- **Dependencies:** U9, U12, U25
- **Files:** `ui/android/playback/src/main/kotlin/app/baander/playback/video/`, `ui/android/playback/src/androidTest/`
- **Approach:** Per KTD3 to KTD5 and KTD8.
  1. The picture is on a `SurfaceView` with a callback of our own, since a texture loses HDR and Media3's surface helpers require the main thread. Only `setVideoSurface` runs on the core's thread, and a surface that goes away waits a limited time until the player has let go of it.
  2. The app draws subtitle cues itself, from the tokens for text and as bitmaps for picture subtitles.
  3. A segment that the server has not made yet answers 503 with a time; the player waits that long instead of giving up.
  4. On a TV the app asks for the film's frame rate and leaves the switch to Android's setting.
  5. A `copy` delivery keeps the server's copy job: the core reads its `jobId` and refreshes that job, as `useBaanderPlayer.ts` does. Today it signs the delivery as a new start, which a server that does not convert refuses. The change belongs in `packages/baander-client-core/src/media/` and `packages/baander-client-core/src/playback/video_session.cpp`.
- **Test scenarios:**
  - Covers AE6. A codec the device lacks leads to a server stream, and an ASS subtitle comes drawn into the picture.
  - Covers AE1. The film changes to 720p at its position on a metered connection.
  - The second audio track of an MKV and of an MP4 file is the one the person chose, also when an unreadable track stands before it.
  - A second sound that the server supplies as a copy plays on a server whose conversion is off.
  - A PGS subtitle of an original MKV is drawn at its place.
  - Turning the device during a film neither crashes nor stops it.
- **Verification:** The tests pass on an emulator with H.264 and HEVC files. HDR, surround sound and frame rates wait for U24.

### U26. Film and series pages

- **Goal:** A person finds, starts and controls films and episodes on a phone and a tablet.
- **Requirements:** R24, R25, R47, R53, R54
- **Dependencies:** U17, U19
- **Files:** `ui/android/app/src/main/kotlin/app/baander/viewing/`, `ui/android/app/src/test/`
- **Approach:** The player follows version A of the second prototype. A film pauses when its window is no longer visible.
- **Test scenarios:**
  - The countdown starts the next episode with the series' choice of sound and subtitles.
  - Covers AE16. A film that the server cannot make smaller asks before it uses the metered connection.
  - Turning the phone fills the screen at the same position, and turning it back shows the page again.
  - Leaving the app pauses the film and reports the position.
  - A film that was open when Android ended the app returns to its page with Resume.
  - A disc backup's title plays, or its page says why not.
- **Verification:** The flows run on an emulator against the preview.

### Phase 4: TV

### U20. TV: members and browsing

- **Goal:** A household signs in on a TV and finds everything with a remote.
- **Requirements:** R8, R9, R13, R16, R17, R28; F2
- **Dependencies:** U15, U16
- **Files:** `ui/android/app/src/main/kotlin/app/baander/tv/`, `ui/android/app/src/test/`, `ui/android/app/src/androidTest/`
- **Approach:** The client is `baander_client_create_for_household`. A rail leads to Music, Movies, TV, Radio, Search, Now playing, Who's listening and Settings. The settings hold the member's PIN, signing a member out, the server's address and the sound settings without effect. Films are found with `movies.list` and `q`, because the server refuses a TV the film search. The look is the fixed TV look of the tokens. Radio has no model in the Qt client, so its pages follow the other TV grids.
- **Patterns to follow:** the TV of the second prototype; `ui/qt/qml/screens`, `ui/qt/qml/components/Rail.qml`; `docs-book/part-2-developer-guide/development/client-core.md`, "The members of a shared device"
- **Test scenarios:**
  - Every page has exactly one focused element after opening, after Back and after a list changed.
  - Every action is reached with arrows, OK, Back and play/pause alone.
  - The code screen shows a new code when the old one expired, and adds the member who approved.
  - A member with a PIN is asked for it, and a wrong PIN shows the core's sentence.
  - Search finds a film, a series and an album by the remote.
  - Two members chosen together both get progress.
  - A member sets a PIN in the settings, and the picker asks for it.
- **Verification:** F2 runs on the Google TV and the Android TV emulator against the preview.

### U21. TV: playback, sends and standby

- **Goal:** A TV plays for the member who uses it, takes sends, and is ready for the household after standby.
- **Requirements:** R19, R28, R31, R49
- **Dependencies:** U20, U26
- **Files:** `ui/android/app/src/main/kotlin/app/baander/tv/`, `ui/android/playback/src/main/kotlin/app/baander/playback/`, `ui/android/app/src/androidTest/`
- **Approach:** Per KTD16 and KTD17. Home during a film pauses it, reports the position and calls `live.pause`; Home during music lets it play with Android's own control. Switching the TV off ends both. The screen stays on only while a film plays.
- **Test scenarios:**
  - Covers AE5. A send from another member asks, and a no leaves playback alone and tells the sender.
  - Covers AE18. The film starts although the sender's phone was locked meanwhile.
  - Home during a film and coming back shows its page with Resume.
  - After standby a TV with two members starts at the picker, and one with a single member without a PIN does not.
  - Changing the member during a film stops it, and the position goes to the one who watched.
  - A film shows no system media control, and background music shows one that can pause it.
- **Verification:** The flows run on a TV emulator with a phone emulator as the sender.

### Phase 5: Release

### U22. Accessibility and restoration

- **Goal:** The app works with a screen reader, a keyboard and large text, and after Android ended it.
- **Requirements:** R6, R9
- **Dependencies:** U18, U21
- **Files:** `ui/android/design/`, `ui/android/app/`, `PRODUCT.md`
- **Approach:** The standard is the Qt client's: every action has visible focus with a keyboard, and a screen reader hears each control's name, role and state. Pressing and holding is also an action of the screen reader. `PRODUCT.md` records the standard for native apps.
- **Test scenarios:**
  - Every interactive element of every page has a name, a role and 48 dp.
  - At 200 percent text no word of the bottom row is cut off.
  - The menu of a song opens with a screen reader and with a keyboard.
  - An ended process returns to its kind, section, page and position on phone, tablet and TV.
  - With animations turned off nothing moves, and everything is still shown.
- **Verification:** The checks run over all pages in CI, and the main flows were done once with TalkBack on an emulator.

### U23. Signed release and documents

- **Goal:** A tag produces a signed APK on GitHub that people can verify.
- **Requirements:** R34, R52
- **Dependencies:** U17
- **Files:** `.github/workflows/android-release.yml`, `ui/android/packaging/`, `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `THIRD_PARTY.md`, `ui/android/README.md`, `docs-book/part-1-operator-guide/getting-started/connecting-a-phone-or-tv.md`, `docs-book/part-2-developer-guide/development/native-client.md`
- **Approach:** Per KTD26 and KTD27. The build is minified, with keep rules for what native code looks up by name. The README has the certificate's fingerprint and says how to hear about new versions with Obtainium, because the app asks nobody but the person's server. The owner makes the key and keeps a copy outside GitHub; the workflow reads it from secrets.
  1. The key is a secret of a GitHub environment that only `android-v*` tags may use.
  2. Gradle builds an unsigned APK in a job without the key. A job that runs no Gradle signs it with `apksigner`.
  3. That job compares the certificate's fingerprint with the one recorded in `ui/android/packaging/` and publishes nothing but a draft when they differ.
- **Execution note:** Prove the workflow with a test key and a draft release before the owner's key exists. Delete the draft, its tag and the test key afterwards: an APK with this application id and another key must never be public.
- **Test scenarios:**
  - A run without the key fails and publishes nothing.
  - A run with a key other than the recorded one publishes nothing public.
  - No job that runs Gradle names the key's secrets, which `PublicationWorkflowTest` checks.
  - The APK holds the libraries for `arm64-v8a`, `armeabi-v7a` and `x86_64`, the 64-bit ones with 16 KB pages, and no Material class.
  - Covers AE8. The minified app signs in, plays in the background and sends to another device, on an emulator image without Google's services.
  - A second release has a higher version code and installs over the first without losing the sign-in.
- **Verification:** The APK of a draft release installs on a phone and a TV emulator.

### U24. Device check and first public APK

- **Goal:** The first public APK is known to work on real hardware.
- **Requirements:** R2, R27, R34, R36
- **Dependencies:** U22, U23
- **Files:** `ui/android/README.md`, `docs-book/part-2-developer-guide/development/android-qualification.md`, `ROADMAP.md`
- **Approach:** The page lists the checks and records device, Android version and result. Beside R36 it covers: a tunnel with the screen off and the headphones pulled, a call of over ten minutes, a film sent to a phone in a pocket, a private certificate authority on the TV, the TV's power button, a gapless album, and the times of the success criteria.
- **Execution note:** The owner runs the checks that need eyes and ears; an agent prepares the build and records what the owner reports.
- **Test expectation:** none -- this unit checks hardware by hand, and defects it finds go back to their unit with a test.
- **Verification:** Every check passed or is named in the README as not working, and the owner has said that the APK may be published.

---

## Verification Contract

| Gate | Command | Applies to |
|---|---|---|
| Client core | `cmake -S packages/baander-client-core -B packages/baander-client-core/cmake-build -G Ninja`, build, `ctest --test-dir packages/baander-client-core/cmake-build` | U2, U6 to U12, U14 |
| Core boundaries | `node packages/baander-client-core/scripts/check-includes.mjs` and `check-api-routes.mjs` | U6 to U12 |
| Qt client | the `qt-client-quality` job's build and `ctest`, run by hand, because a change in the core does not select it | U6 to U12 |
| Swift layer | `swift test` in `packages/baander-client-core`, on GitHub | U12 |
| Android, no device | `./gradlew check` in `ui/android`: lint, host tests, screenshots, Material check, route check | U1 to U4, U13 to U23, U25, U26 |
| Android, emulator without a Bånder server | the workflow `android-emulator.yml`: a phone image without Google's services and a TV image, which Google publishes only with them, with a small HTTP and WebSocket server inside the test | U3, U13 to U23, U25, U26 |
| Android flows, by hand | local emulators against the preview's loopback port, with `adb reverse tcp:<port> tcp:<port>`; the commit message records the result | U15 to U17, U19 to U23, U26 |
| Design tokens | `node build.mjs --check` and `node --test tests/*.test.mjs` in `ui/design-tokens` | U4 |
| Backend | `make test SUITE=backend`, `make phpstan`, `composer check:imports` | U5, U6 |
| Web app | the `frontend-quality` job's commands | U6 |
| CI selection | the suites of `packages/baander-dev-ci/tests/Suites` and `PublicationWorkflowTest` | U1, U23 |

Media tests use short files made for them, in the formats the emulator decodes. A test that needs a server uses the preview and never a member's own data.

## Definition of Done

- Every unit's verification holds, and its commit message names the checks that ran with their results.
- Every requirement except R35 is met, and every acceptance example has a test or an entry in the device check.
- `ce-simplify-code` ran at each phase boundary, and `ce-code-review` ran on the feature with its justified findings applied.
- No Material dependency, no server path in Kotlin and no rule in the Kotlin layer.
- `CONCEPTS.md`, `STRATEGY.md`, `PRODUCT.md`, `ROADMAP.md`, `THIRD_PARTY.md`, the client core guide and the cryptographic inventory describe what exists.
- Code from attempts that were given up is gone.
- The first public APK is on GitHub, or the only thing missing is what the Goal Capsule names as the owner's part.
