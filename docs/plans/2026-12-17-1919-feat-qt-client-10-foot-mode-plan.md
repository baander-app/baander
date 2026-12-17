---
title: Native Qt Client 10-Foot Mode - Plan
type: feat
date: 2026-12-17
topic: qt-client-10-foot-mode
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Native Qt Client 10-Foot Mode - Plan

## Goal Capsule

- **Objective:** A household runs its Bånder music, movies and TV from the living-room TV with a remote: it starts a playlist, explores its music library, watches a movie together and binges a series. Playback reaches what the box's hardware allows, and every screen works with arrows, OK, Back and play/pause.
- **Means:** The 10-foot mode of a native Qt 6 Quick client for Linux, on an x86-64 mini PC that boots straight into it. Playback follows the architecture the owner accepted in the 2026-12-17 prototype.
- **Product authority:** The owner, through the decisions in this contract (2026-12-17). The desktop mode, a tvOS app, generated mixes and subtitle acquisition are not active scope; How This Work Fits Together places them.
- **Open blockers:** None for planning. Distributing the app waits on the licence question in Outstanding Questions.

---

## Product Contract

### Summary

Bånder gets a native Linux client whose first release is a 10-foot mode for a TV box. It has couch-first navigation (a rail of Music, Movies, TV and Search; homes made of rows; A–Z grids for the whole library) and a player built on in-process mpv with its own HDR output. A household shares the box through a who's-listening picker, and phones and the web app can send playback to it.

### Problem Frame

The owner's living-room TV has an Apple TV, used for Spotify. Spotify there is tedious to navigate and poor for discovery. It also cannot play the owner's own music library, and that library is the easier one to explore because the owner curated its files. No Bånder client runs at a TV today. Casting to AirPlay, Chromecast and DLNA is planned and not available (`README.md:91`), and `STRATEGY.md:124` puts TV apps after casting.

The web app is built for a mouse and keyboard at a desk: a three-panel shell, previews on click and item menus on right-click (`ui/DESIGN.md:112-119`, `ui/DESIGN.md:376-383`). Its keyboard shortcuts (`ui/web/src/shared/lib/shortcut-definitions.ts`) and the movie player's keys (`ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:592-642`) assume a keyboard; `ui/web/src` has no gamepad or HDMI-CEC handling. `ui/DESIGN.md:103-106` already says TV shares the visual language but needs layouts and controls suited to its input model.

The owner wants native platform apps to replace the Electron app over time. Electron stays while the native clients are built, because it is cheap to maintain.

### Key Decisions

- **Native Qt Quick client with mpv inside the app's process and its own output window.** The QML interface draws above the video in its own surface. The owner judged the prototype on an HDR monitor: "I am happy with the prototype." (session-settled: user-directed — chosen over mpv rendering inside the Qt Quick scene, which libmpv's render API cannot do in HDR, and over a QtWebEngine shell around the web app: the owner's bar is what the hardware can do.) Governs R3, R20.
- **The 10-foot mode is the first release; the desktop mode follows.** (session-settled: user-directed — chosen over desktop first and over both modes together: the owner's pain is at the TV.) Governs R1.
- **First-release hardware is an x86-64 mini PC with Intel N150-class graphics, plus a USB HDMI-CEC adapter.** The owner first chose ARM64. Research in December 2026 found that no ARM64 board within €200–300 has HDR10 output or AV1 decoding on mainline Linux, and that ARM64 would need patched FFmpeg and mpv. (session-settled: user-directed — chosen over ARM64 RK3588 boards and over an AMD mini PC at about €460, above the €300 budget.) Governs R1, R2.
- **Couch-first navigation.** (session-settled: user-directed — chosen over the web app's page map made big, about 25 screens, and over one home with browsing done from the phone, about 8 screens: it is the smallest shape that still lets a member explore the library at the TV.) Governs R8, R9.
- **A box signs in by approval from a phone or the web app.** Bånder's own clients accept only a password or a passkey today, and the device-code grant refuses the first-party client (`src/Auth/Application/Service/OAuthClientAuthenticator.php:29-33`); the owner accepted that this work changes that sign-in contract. (session-settled: user-directed — chosen over typing the password with an on-screen keyboard, alone or as a fallback.) Governs R24.
- **A who's-listening picker with an optional PIN per member.** (session-settled: user-directed — chosen over one member per box and over approval on the phone at each switch.) Governs R25, R26.
- **Watching together.** (session-settled: user-directed — chosen over crediting one member only.) Governs R27, R28.
- **The box is a playback destination from the first release, and another member's send asks at the TV.** (session-settled: user-directed — chosen over the sender taking over silently and over the box's member keeping the plays; during watching together, chosen over prompting every member but the one who started and over prompting every send.) Governs R30, R31, R32.
- **No recommendation rows on the Music home until mixes exist.** Generated mixes get their own brainstorm. (session-settled: user-directed — chosen over rows from today's recommendation engine and over opening on the album grid: the owner wants no weak recommendations.) Governs R11.
- **Bit-perfect output and audio processing are separate modes,** because normalisation, the equalizer and crossfade all change the audio. (session-settled: user-approved — proposed with that conflict shown, not contested.) Governs R15.
- **The contract describes screens and behaviour, not Qt.** A later tvOS app implements the same contract in Swift; Qt does not target tvOS (from memory, not checked). (session-settled: user-directed — chosen over reaching the Apple TV only by AirPlay: the 10-foot design carries over to a native tvOS app.)
- **Delivery order follows the owner's smallest valuable version: great playback and an easy interface.** Playback and navigation for one member land first; the picker, watching together and phone control follow within the same release. (session-settled: user-approved — proposed in the scope summary and confirmed.)

### Actors

- A1. Member at the TV: holds the remote and is the active member, or one of several watching together.
- A2. Member on a phone or the web app: approves the box's sign-in or sends playback to it.
- A3. The TV box: the Bånder 10-foot client.
- A4. The Bånder server: sign-in, catalog, preferences, delivery and playback sessions.

### Requirements

**Platform and presentation**

- R1. The 10-foot mode runs full screen on Linux on an x86-64 mini PC, and the box boots straight into it with no desktop visible.
- R2. Before the owner relies on a box, it passes a qualification check on the TV: HDR10 output, hardware decoding of HEVC 10-bit and AV1, bitstream audio passthrough, and control through the TV remote over HDMI-CEC.
- R3. The app presents as one Bånder app, with Bånder's name and icon and no separate player window or process identity.

**Input and navigation**

- R4. Every function is reachable with only arrows, OK, Back and play/pause, the keys a TV remote reliably sends over HDMI-CEC.
- R5. A Bluetooth or infrared media remote, a gamepad, and a keyboard and mouse also drive every screen.
- R6. In the player, moving the mouse shows the controls, a left click toggles pause, and a click on the progress bar seeks.
- R7. Exactly one element has visible focus at a time, and Back returns to the previous screen with its focus and scroll position restored.
- R8. Navigation is couch-first: a rail with Music, Movies, TV, Search and the who's-listening entry leads to homes made of rows, A–Z grids of the whole library with a jump to a letter, and detail screens for album, artist, playlist, movie and series.
- R9. Search runs from the remote alone, through an on-screen keyboard, and finds music, movies and series.
- R10. A panel or menu opened from a button closes when an option is chosen and when the same button is pressed again.

```mermaid
flowchart TB
  Picker[Who's listening] --> Rail
  Rail[Rail: Music, Movies, TV, Search] --> MusicHome[Music home: rows]
  Rail --> MoviesHome[Movies home: rows]
  Rail --> TVHome[TV home: rows]
  Rail --> Search[Search with on-screen keyboard]
  MusicHome --> MusicGrids[A-Z grids: albums, artists, playlists]
  MoviesHome --> MovieGrid[A-Z grid: movies]
  TVHome --> SeriesGrid[A-Z grid: series]
  MusicHome --> MusicDetail[Album, artist, playlist detail]
  MusicGrids --> MusicDetail
  MoviesHome --> MovieDetail[Movie detail]
  MovieGrid --> MovieDetail
  TVHome --> SeriesDetail[Series detail: seasons, episodes]
  SeriesGrid --> SeriesDetail
  MusicDetail --> NowPlaying[Now playing: queue, lyrics]
  MovieDetail --> Player[Video player]
  SeriesDetail --> Player
```

**Music**

- R11. The Music home leads with mixes once they exist. Until then it shows rows from the member's own library and history: recently played, recently added, albums not played in a while, and favourites.
- R12. A now-playing screen shows the current track with its artwork, the queue and the lyrics, and controls playback from the remote.
- R13. Music plays gapless.
- R14. Loudness normalisation, the equalizer and crossfade work on the box with the member's settings from the web app.
- R15. Output is bit-perfect whenever normalisation, the equalizer and crossfade are all off and the output device accepts the source format, and the now-playing screen shows whether the bit-perfect path is active.

**Movies and TV**

- R16. The Movies and TV homes lead with Continue Watching and Up Next.
- R17. Movie and series detail screens show posters, backdrops, episode stills and cast, and offer Resume and Start Over.
- R18. The player shows a back button with the title in the top-left corner, the progress, an information line (dynamic range, decoder, refresh rate, dropped frames), and buttons for the audio and subtitle panel.
- R19. The player offers Skip Intro and the Up Next countdown at the first known credits, as the web player does, and honours the member's "Automatically skip intros" setting.
- R20. HDR video plays as HDR on the TV, surround audio passes through to the TV or receiver, and the server sends the original file whenever the box can play it.
- R21. Disc backups play with their menus.
- R22. A member's audio and subtitle choices for a series apply to every episode. The existing series subtitle choice carries over, and a new series audio choice works the same way: each episode resolves it against its own tracks.
- R23. Changing the audio or subtitle track during an episode saves it as the series choice of the member who started playback.

**Sign-in and household**

- R24. A box signs in by approval. The TV shows a short code and a QR code, a member signed in on a phone or the web app approves it, and the box gets its own sign-in for that member.
- R25. Several members can be signed in on one box, and a who's-listening picker appears at start and whenever the remote opens it.
- R26. Each member can set an optional PIN for their entry on a box; without a PIN, picking that member takes one press.
- R27. The picker can select several members to watch a movie or series together. Progress, watched marks and Up Next update for each of them, and the track choices of the member who started playback apply.
- R28. Watching together covers movies and TV only; music plays count for the member who started them.
- R29. A box's sign-ins appear in each member's device management in the web app, where the member can revoke them.

**Playback destination**

- R30. The box is a playback destination for every member signed in on it. The web app can send music and video to it and control playback, and the queue and now-playing state are shared.
- R31. A send from the box's active member plays at once. A send from another member signed in on the box asks at the TV, and accepting switches the box to that member and plays.
- R32. While members watch together, a send from any of them plays at once; a movie or episode counts for the whole group, and music counts as R28 says. A send from any other member signed in on the box asks at the TV, and accepting ends watching together and switches to that member.

### Key Flows

- F1. First start and sign-in
  - **Trigger:** The box boots with no member signed in.
  - **Actors:** A1, A2, A3, A4
  - **Steps:** The TV shows a code and a QR code. A2 opens it on a phone, signs in if needed and approves. The box receives its sign-in and adds the member to the picker. A1 picks the member and lands on the rail.
  - **Covered by:** R24, R25, R29
- F2. Start a playlist from the couch
  - **Trigger:** A1 wants music.
  - **Actors:** A1, A3, A4
  - **Steps:** A1 picks themselves on the picker, opens Music, moves to a row or to the playlists grid, opens a playlist and presses play. Now playing opens.
  - **Covered by:** R8, R11, R12, R13
- F3. Binge a series with the tracks set once
  - **Trigger:** A1 and another member pick themselves together and open TV.
  - **Actors:** A1, A3, A4
  - **Steps:** Up Next starts the next episode with the saved audio and subtitle choices. A1 switches subtitles once in the panel. At the credits the countdown starts the next episode with the new choice, and both members' Up Next advance.
  - **Covered by:** R16, R19, R22, R23, R27
- F4. Send from a phone
  - **Trigger:** A2 picks an album in the web app on a phone and chooses the box as the destination.
  - **Actors:** A1, A2, A3, A4
  - **Steps:** If A2 is the box's active member, the album plays at once. Otherwise the TV asks whether to switch to A2; on accept, the box switches to A2 and plays.
  - **Covered by:** R30, R31, R32

### Acceptance Examples

- AE1. **Covers R11.** **Given** no mixes exist, **when** a member opens Music, **then** the rows are recently played, recently added, albums not played in a while and favourites, and no row comes from the recommendation engine.
- AE2. **Covers R15.** **Given** a FLAC album and the equalizer on, **when** it plays, **then** now playing shows processed output. **When** the member turns the equalizer, normalisation and crossfade off, **then** now playing shows the bit-perfect path.
- AE3. **Covers R22, R23.** **Given** a saved series subtitle choice of English SDH, **when** an episode has no English SDH track, **then** that episode plays with a substitute track under the existing substitution rule, and the saved choice stays English SDH. **When** the member picks Danish during an episode, **then** the next episode starts with Danish.
- AE4. **Covers R26.** **Given** member B has a PIN on the box, **when** someone picks B, **then** the box asks for the PIN; member C without a PIN is picked with one press.
- AE5. **Covers R27, R28.** **Given** two members watching together, **when** they finish an episode, **then** it is marked watched for both and Up Next advances for both. **When** one of them starts an album, **then** the plays count only for that member.
- AE6. **Covers R31.** **Given** member A is active on the box, **when** member B sends a movie from a phone, **then** the TV asks to switch to B; on decline, A's playback continues unchanged.
- AE7. **Covers R32.** **Given** members A and B are watching a series together, **when** B sends a movie from a phone, **then** it plays at once and counts for both. **When** member C sends instead and the TV's prompt is accepted, **then** watching together ends and the box switches to C.

### Success Criteria

- Within a month of setup, the owner reaches for the box instead of the Apple TV to start a playlist, explore the music library, watch a movie with their wife, and binge a series with the tracks set once.
- On the qualification check of R2, HDR content shows as HDR on the TV, the information line reports hardware decoding with no steadily rising dropped-frame count, and a receiver or TV reports the bitstream format during passthrough.

### Scope Boundaries

**Deferred for later**

- The desktop mode, which later replaces the Electron app on Linux; Electron stays until then.
- A tvOS app built on this contract.
- ARM64 boxes, once upstream FFmpeg and mpv support V4L2 request decoding and the kernel carries HDR output for the board.
- Generated mixes (daily, weekly, monthly and yearly), in their own brainstorm.
- Getting subtitles for files that have none.
- Radio, watch parties and jams on the TV.
- Voice search.
- Sending from the iOS app; in the first release the sender is the web app in a phone browser.
- Windows and macOS builds of the client.

**Outside this product's identity**

- Administration, metadata editing and library management stay in the web app.
- Web pages without a home row or an A–Z grid on the TV (songs list, directors, people, collections, franchises) stay in the web app.
- A Bånder operating system image; the app installs on a Linux distribution.
- Acting as a general AirPlay, Chromecast or DLNA receiver.

<!-- ce-section: work-relationships -->
### How This Work Fits Together

This plan covers the 10-foot mode of the native Linux client and the server changes it needs. The areas below are the current understanding, not a committed roadmap.

- Generated mixes: Enables the mix rows of R11; can proceed independently of this plan.
- Subtitle acquisition: Can proceed independently; the player gains a "Find subtitles" action when it exists.
- Desktop mode of the Qt client: Depends on this plan's shared core (sign-in, catalog access, playback); Still to decide when it starts and when Electron retires.
- tvOS app: Shares this Product Contract; Depends on the iOS app's sign-in and playback work.
- ARM64 support: Depends on upstream FFmpeg, mpv and kernel work outside Bånder.

### Dependencies / Assumptions

- The Intel box's HDR output under KWin is unproven: one 2025 report calls KWin's HDR on Intel graphics experimental, on laptop panels. If the box fails R2 within the shop's return window, the owner switches to an AMD mini PC (about €460) rather than accept SDR. (session-settled: user-approved — proposed in the scope summary and confirmed.)
- Prices in December 2026: Intel N150 mini PCs cost about $270–350 in the US (no euro prices found); AMD Ryzen 5 6600H mini PCs start at about €460 in Germany.
- The box needs a Wayland compositor with layer-shell and colour management, as KDE Plasma on Wayland provided in the prototype.
- The server already serves Continue Watching and Up Next (`src/Catalog/Interface/Controller/MemberViewingController.php:32`, `:58`), the series subtitle choice (`src/UserPreference/Interface/Controller/SubtitlePreferencesController.php:28-63`), playback endpoint registration and remote control (`src/Session/Interface/Controller/PlaybackController.php:85`, `:318`), and delivery negotiation with the kinds original, cached, copy, encoded and incompatible (`src/Media/Application/DTO/DeliveryKind.php:9-13`).
- The web player's Up Next countdown (`ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:691`) starts only at credits the server already knows, such as named credit chapters. Detecting credits in episodes without chapters is open in `ROADMAP.md` under "Episodic viewing", and Skip Intro's accuracy is open under "Skip Intro for TV episodes"; R19 inherits both limits.
- Qt 6's gamepad support and HDMI-CEC input through a USB adapter are unproven: the prototype ran on a desktop with neither. R4 and R5 depend on them.
- Original files and live HLS and DASH deliveries use signed URLs (`src/Media/Interface/Controller/OriginalMediaController.php:104`, `src/Transcode/Application/Port/LiveDeliveryAccessPort.php:11`), so mpv can open them without an auth header.
- No series audio choice, multi-member device, picker or PIN exists today (searched `src` and `ui/web/src`). The Discovery pairing code hands over only the server's address (`src/Discovery/Interface/Controller/DiscoveryController.php:276-290`).
- The member's equalizer settings live on the server (`src/UserPreference/Interface/Controller/AudioPreferencesController.php:27`), and player preferences have a server endpoint (`PlayerPreferencesController.php:27`). Where loudness and crossfade settings are stored was not verified.

### Outstanding Questions

**Resolve Before Planning**

None.

**Deferred to Planning**

- Licence: Bånder is Apache-2.0 (`LICENSE.md`). From memory and unverified, mpv is GPL-2.0-or-later by default, with an LGPL build that leaves out GPL-only parts. Planning confirms this and the owner decides between the LGPL build and a GPL-compatible licence for the client before distribution. The Qt Virtual Keyboard's licence, believed GPL-only, needs the same check for R9.
- How the box's sign-in is issued: by extending the device-code flow, by building on the Discovery pairing code, or by a new grant. Each needs DPoP-bound credentials for each member on the box.
- How the box plays music natively to meet R13–R15 (mpv's audio path, Bånder Audio Core or `packages/dsp`). The web app's gapless playback, crossfade and equalizer are Web Audio code (`ui/web/src/features/player/services/audio-processor.ts`, `ui/web/src/features/equalizer/`).
- Whether listening history covers albums per member for "not played in a while" (`src/Activity/Domain/Model/MediaActivity.php:23-24` has a play count and a last-played time; per-member scope and album coverage were not verified).
- Whether the box switches the TV's refresh rate to the video's frame rate, and whether that needs a setting; the owner decides if it changes playback behaviour.
- The Linux distribution and session that boot into the app, and how the app updates on the box.
- How the disc menu overlay is drawn natively; the menu runtime runs on the server (`src/Transcode/Application/Service/DiscMenuSessions.php`).
- Where loudness and crossfade settings are stored, if R14 needs them moved to the server.
- How R4 and R5 reach the app: HDMI-CEC through a USB adapter and the kernel's CEC support, and gamepads through Qt or a separate input layer.
- What a send does while the who's-listening picker is on screen.

### Sources / Research

- Throwaway prototype, machine-local and best effort: `/home/martin/dev/baander/.context/compound-engineering/ce-prototype/2026-12-17-qt-mpv-playback/`, with `decisions.md` and the accepted variant A in `01-hdr-overlay/app/` (`main.cpp`, `mpvwindow.cpp`, `Main.qml`). A missing prototype does not block this plan, and this contract governs any disagreement with it.
- Web app screens: `ui/web/src/features/layout/routes.tsx` (Music 87-99, Movies 102-113, TV 116-120). Player panels: `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:898-911`, `ui/web/src/features/catalog/components/CinemaSettings.tsx:184-242`. Skip Intro: `ui/web/src/features/settings/components/AutoSkipIntroSetting.tsx:8`, and the open accuracy item in `ROADMAP.md` under "Skip Intro for TV episodes".
- Vocabulary: `CONCEPTS.md` entries Series subtitle choice, Continue Watching, Up Next, Playback destination, Playback endpoint.
- Recommendation engine: `src/Recommendation/Domain/Service/` (collaborative, content, genre and database-relation calculators).
- libmpv's render API cannot output HDR: KDE bug 505297, closed 2026-05-13.
- Hardware research, December 2026: [Collabora: RK3588 and RK3576 decoders merged](https://www.collabora.com/news-and-blog/news-and-events/rk3588-and-rk3576-video-decoders-support-merged-in-the-upstream-linux-kernel.html), [FFmpeg PR 20847](https://code.ffmpeg.org/FFmpeg/FFmpeg/pulls/20847), [mpv PR 14690](https://github.com/mpv-player/mpv/pull/14690), [dri-devel HDR colorspace thread](https://ratatoskr.run/dri-devel/2026/08/17371900/t), [LibreELEC LE13 testing thread](https://forum.libreelec.tv/thread/29953-le13-testing-for-rk3288-rk3328-rk3399-rk3566-rk3568-rk3576-rk3588/?pageNo=12), [CNX: SBC prices 2024 and 2026](https://www.cnx-software.com/2026/04/28/what-a-difference-two-years-make-comparing-sbc-prices-in-2024-and-2026/), [mini PC prices](https://computingforgeeks.com/mini-pc-prices/), [LibreELEC on an N150 mini PC](https://forum.libreelec.tv/thread/29327-libreelec-on-gmktek-g3-plus-intel-n150/?pageNo=2), [KDE: HDR on Intel graphics](https://discuss.kde.org/t/no-hdr-available-on-oled-laptop-with-intel-igpu/31580/2), [GMKtec M10 (Ryzen 5 6600H)](https://de.gmktec.com/en/products/gmktec-nucbox-m10-amd-ryzen%E2%84%A2-5-pro-6600h-mini-pc).
