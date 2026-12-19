---
title: Native Qt Client 10-Foot Mode - Plan
type: feat
date: 2026-12-17
topic: qt-client-10-foot-mode
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
deepened: 2026-12-17
---

# Native Qt Client 10-Foot Mode - Plan

## Goal Capsule

- **Objective:** A household runs its Bånder music, movies and TV from the living-room TV with a remote: it starts a playlist, explores its music library, watches a movie together and binges a series. Playback reaches what the box's hardware allows, and every screen works with arrows, OK, Back and play/pause.
- **Means:** The 10-foot mode of a native Qt 6 Quick client in `ui/qt` (KTD13), on an x86-64 mini PC that runs openSUSE Tumbleweed and boots straight into it (KTD17). Playback follows the architecture the owner accepted in the 2026-12-17 prototype (KTD19), and each member signs in as a user of Bånder's TV device client (KTD1).
- **Product authority:** The owner, through the decisions in this contract (2026-12-17). The desktop mode, a tvOS app, generated mixes and subtitle acquisition are not active scope; How This Work Fits Together places them.
- **Execution profile:** Units land as local commits on a short-lived branch cut from a freshly fetched `master`. `master` fast-forwards to each verified phase checkpoint and is pushed to `origin` and `baander-github`, as `AGENTS.md` "Workflow" requires. No pull requests. Phase A (server) lands first. Phase B (client foundation) starts with U8 alongside Phase A; every later unit starts once the units the Unit Index lists for it have landed.
- **Stop conditions:**
  - The box fails the HDR part of the arrival check (Verification Contract, "Box arrival") or of the qualification (U26) within the shop's return window: stop box-tier work and put the switch to the AMD mini PC to the owner (Dependencies / Assumptions).
  - Evidence that a session-settled decision cannot work: stop and report the decision and the evidence.
  - A change would remove or narrow a capability, or change an API or protocol contract beyond the additions KTD1 to KTD12 name: ask the owner first (`AGENTS.md` "Standing decisions").
- **Open blockers:** None for Phases A to D. The box-tier checks (U26 and the box steps of U13, U14, U17 and U25) wait until the owner has bought the box and a USB HDMI-CEC adapter. The arrival check needs none of the units and runs on the day the box arrives, so an HDR failure shows inside the return window whenever the box is bought.
- **Who finishes:** Agent sessions implement and verify every unit through `ce-work`. The owner buys the box, connects it to the TV and receiver, and confirms the on-screen qualification results.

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
- **Sign-in keys stay on the box's TPM, with a file fallback.** (session-settled: user-directed — chosen over keys in app-only files on every box; the owner set the fallback: "if the device does not support tpm, then we do the insecure fallback".) Governs R33.
- **The box matches the TV's refresh rate to the video, behind a box setting.** (session-settled: user-directed — chosen over always switching with no setting and over never switching.) Governs R34.
- **Playback survives a network drop.** (session-settled: user-approved — proposed in the planning scope summary and confirmed.) Governs R35.
- **Picking another member stops what plays.** It releases the previous member's playback on the server, so that member's next send always asks at the TV. (session-settled: user-approved — proposed in the planning scope summary and confirmed.) Governs R36.
- **The sender of a group send becomes the starter.** (session-settled: user-directed — chosen over the first-picked member staying the starter for the whole session.) Governs R37.
- **A group browses the starter's library and is warned about members who cannot get credit.** (session-settled: user-directed — chosen over showing only the titles every member can see.) Governs R38.
- **Removing a member from the box ends that sign-in on the server.** (session-settled: user-directed — the owner approved letting a box revoke its own sign-in, chosen over leaving the sign-in alive until it expires.) Governs R39.
- **A member's own send skips their PIN; another member's send opens only the player.** (session-settled: user-approved — proposed in the planning scope summary and confirmed.) Governs R40.

### Actors

- A1. Member at the TV: holds the remote and is the active member, or one of several watching together.
- A2. Member on a phone or the web app: approves the box's sign-in or sends playback to it.
- A3. The TV box: the Bånder 10-foot client.
- A4. The Bånder server: sign-in, catalog, preferences, delivery and playback sessions.

### Requirements

**Platform and presentation**

- R1. The 10-foot mode runs full screen on Linux on an x86-64 mini PC, and the box boots straight into it with no desktop visible.
- R2. Before the owner relies on a box, it passes a qualification check on the TV: HDR10 output, hardware decoding of HEVC 10-bit and AV1, bitstream audio passthrough, and control through the TV remote over HDMI-CEC.
- R3. The app presents as one Bånder app: the process and each of its windows, including the one mpv draws video into, carry Bånder's name, icon and app id, and no separate player application shows.
- R33. The box keeps each member's sign-in key in its TPM when the TPM signs fast enough, and otherwise in files only the app can read; the box's settings show which storage is in use.
- R34. During video playback the box switches the TV to the video's frame rate when the TV supports it, and restores the previous rate afterwards; a box setting turns this off.
- R35. Playback continues through a network outage; once the connection returns, the box reports the progress it could not report during the outage.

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
- R36. Picking another member on the picker stops what plays and ends that playback for the previous member.
- R37. While members watch together, the starter is the member whose send started the current item, or the member picked first when the remote starts it. The starter cannot leave the group while something plays, except that accepting another member's send at the TV ends the group and stops the starter's item (R32). An autoplayed next episode keeps the starter.
- R38. While members watch together, the TV shows the starter's library and rows, and before Play it names each member who cannot see the title in their own libraries and will get no credit for it.
- R39. Removing a member from the box ends that sign-in on the server, and a sign-in that has ended leaves the member's entry on the picker marked for approval again.

**Playback destination**

- R30. The box is a playback destination for every member signed in on it. The web app can send music and video to it and control playback, and the queue and now-playing state are shared.
- R31. A send from the box's active member plays at once. A send from another member signed in on the box asks at the TV, and accepting switches the box to that member and plays.
- R32. While members watch together, a send from any of them plays at once; a movie or episode counts for the whole group, and music counts as R28 says. A send from any other member signed in on the box asks at the TV, and accepting ends watching together and switches to that member.
- R40. A member's own send skips that member's PIN. Accepting another member's send opens only the player, and leaving the player for the rail asks for that member's PIN.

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
- AE8. **Covers R36, R31.** **Given** member B played an album on the box and the box then switched to member A, **when** B sends a movie from a phone, **then** the TV asks to switch to B, and on decline B's phone shows that the TV declined and B's own playback state stays known.
- AE9. **Covers R37, R38.** **Given** A and B watch together and only A's libraries hold a movie, **when** A selects it, **then** the TV names B as getting no credit, and on Play the movie counts for A only. **When** B sends an episode both can see, **then** B becomes the starter and B's track choices apply.
- AE10. **Covers R39.** **Given** member C is removed from the box, **when** C opens device management in the web app, **then** the box's sign-in is gone and the box can no longer act for C.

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
- Automatic updates and a public package repository for the box; the first release installs a package built in CI by hand.

**Outside this product's identity**

- Administration, metadata editing and library management stay in the web app.
- Web pages without a home row or an A–Z grid on the TV (songs list, directors, people, collections, franchises) stay in the web app.
- A Bånder operating system image; the app installs on a Linux distribution.
- Acting as a general AirPlay, Chromecast or DLNA receiver.

**Considered and not built**

- A server-side watching-together record. The per-member credits report of KTD10 credits every member without new group state; a group send that needs the server to know the group would change this.
- First-party authority for a box. KTD1's delegated scopes keep account security and administration out of reach from the living room; a TV feature that needs a first-party route would reopen it.
- A C++ API client generated from `openapi.json`. The box uses a few dozen routes, and the route manifest check of U8 catches drift; a client that needs most of the API would change this.
- Qt Network Auth's device flow. It has no DPoP support, so the box's token client is hand-written (KTD14).
- A warning before a box's sign-in reaches the 90-day chain lifetime. The ended sign-in already marks the entry for approval again, and one phone approval restores it; a household that finds the quarterly lapse disruptive would change this, and a longer lifetime for the TV client would change an auth contract.
- A desktop shell (plasmashell) on the box. KTD16's single-app session shows nothing but Bånder; Plasma Bigscreen would matter only if the box ran other apps.

**Deferred to Follow-Up Work**

- The web player honouring the series audio choice. This plan adds the choice and the TV uses it; the web player keeps the source default track until a follow-up wires `useBaanderPlayer.ts` to it.
- Flatpak packaging: libmpv with VA-API, Vulkan HDR and `/dev/cec` access inside the sandbox are unverified.

<!-- ce-section: work-relationships -->
### How This Work Fits Together

This plan covers the 10-foot mode of the native Linux client and the server changes it needs. The areas below are the current understanding, not a committed roadmap.

- Generated mixes: Enables the mix rows of R11; can proceed independently of this plan.
- Subtitle acquisition: Can proceed independently; the player gains a "Find subtitles" action when it exists.
- Desktop mode of the Qt client: Depends on this plan's shared core (sign-in, catalog access, playback); Still to decide when it starts and when Electron retires.
- tvOS app: Shares this Product Contract; Depends on the iOS app's sign-in and playback work.
- ARM64 support: Depends on upstream FFmpeg, mpv and kernel work outside Bånder.

### Dependencies / Assumptions

- The Intel box's HDR output under KWin is unproven. A 2025 report calls KWin's HDR on Intel graphics experimental, on laptop panels, and the KDE tracker lists open Intel HDR defects in Plasma 6.7 (black screen at cold boot or resume with HDR on, bug 525650; KWin tonemaps instead of passing HDR through, bug 515387). The owner's desktop runs Plasma 6.8.4. If the box fails R2 within the shop's return window, the owner switches to an AMD mini PC (about €460) rather than accept SDR. (session-settled: user-approved — proposed in the scope summary and confirmed.)
- Prices in December 2026: Intel N150 mini PCs cost about $270–350 in the US (no euro prices found); AMD Ryzen 5 6600H mini PCs start at about €460 in Germany.
- The box needs a Wayland compositor with layer-shell and colour management, as KDE Plasma on Wayland provided in the prototype.
- The box's primary key storage for R33 needs TPM 2.0. Intel N150 boxes carry firmware TPM (Intel PTT); its ES256 signing speed is measured in U26.
- The server already serves Continue Watching and Up Next (`src/Catalog/Interface/Controller/MemberViewingController.php:32`, `:58`), the series subtitle choice (`src/UserPreference/Interface/Controller/SubtitlePreferencesController.php:28-63`), playback endpoint registration and remote control (`src/Session/Interface/Controller/PlaybackController.php:85`, `:318`), and delivery negotiation with the kinds original, cached, copy, encoded and incompatible (`src/Media/Application/DTO/DeliveryKind.php:9-13`).
- The web player's Up Next countdown (`ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:691`) starts only at credits the server already knows, such as named credit chapters. Detecting credits in episodes without chapters is open in `ROADMAP.md` under "Episodic viewing", and Skip Intro's accuracy is open under "Skip Intro for TV episodes"; R19 inherits both limits.
- Qt 6's gamepad support and HDMI-CEC input through a USB adapter are unproven: the prototype ran on a desktop with neither. R4 and R5 depend on them. Qt Gamepad was not released for Qt 6 (Qt development list, May 2025), so KTD15 uses SDL3.
- Original files and live HLS and DASH deliveries use signed URLs (`src/Media/Interface/Controller/OriginalMediaController.php:104`, `src/Transcode/Application/Port/LiveDeliveryAccessPort.php:11`), so mpv can open them without an auth header. A signature lasts 86,400 s by default (`src/Transcode/Application/Port/StreamAuthPortInterface.php:16`), so a movie paused for longer needs a fresh delivery.
- No series audio choice, multi-member device, picker or PIN exists today (searched `src` and `ui/web/src`). The Discovery pairing code hands over only the server's address (`src/Discovery/Interface/Controller/DiscoveryController.php:276-290`).
- The member's settings for R14 are on the server: the equalizer, `normalizationEnabled` and `targetLufs` in the audio-preferences payload (`src/Shared/Interface/Validator/EqSettingsSchema.php:96-97`), and `crossfadeEnabled` and `crossfadeDuration` in player preferences (`src/UserPreference/Interface/Controller/PlayerPreferencesController.php:55-63`). The server stores no per-track loudness; the web player measures it live (`ui/web/src/features/player/services/audio-processor.ts:999-1019`).

### Outstanding Questions

**Resolve Before Planning**

None.

**Deferred to Implementation**

Each item below is settled by a spike or a box measurement in the unit named, and each has a stated fallback.

- Whether a live equalizer change through mpv's `af-command` applies without a gap (U17). Fallback: apply the change at the next track boundary.
- Whether SDL3's gamepad subsystem runs on Wayland with no SDL window (U14). Fallback: read gamepads through libevdev.
- Whether the USB CEC adapter delivers the TV remote's keys as ordinary key events under KWin (U14, then U26 on the box). Fallback: read `CEC_RECEIVE` messages from `/dev/cec0` in the app.
- Whether PipeWire's exclusive mode keeps the source sample rate on the box's output, or bit-perfect needs a direct ALSA `hw:` device (U17, then U26). Fallback: the ALSA `hw:` device of KTD22.
- Whether `audio-spdif` on `ao=pipewire` carries TrueHD and DTS-HD, which need HDMI high-bit-rate output; the prototype left passthrough untested (U17, then U26). Fallback: passthrough through mpv's ALSA output on the HDMI device.
- Whether the Blu-ray copy can carry multichannel LPCM, which is not a passthrough codec, to the box (U4). Fallback: the copy converts LPCM to multichannel FLAC, which stays lossless.
- Whether `kwin_wayland` started without plasmashell restores HDR and colour management from the stored output configuration (U25, then U26). Fallback: the session script applies the stored configuration with `kscreen-doctor` before starting the client.
- Whether TPM-bound ES256 signing on the N150 meets the KTD14 threshold of 40 proofs within 500 ms (U26). Fallback: the file backend of KTD14.

### Sources / Research

- Throwaway prototype, machine-local and best effort: `/home/martin/dev/baander/.context/compound-engineering/ce-prototype/2026-12-17-qt-mpv-playback/`, with `decisions.md` and the accepted variant A in `01-hdr-overlay/app/` (`main.cpp`, `mpvwindow.cpp`, `Main.qml`). A missing prototype does not block this plan, and this contract governs any disagreement with it.
- Web app screens: `ui/web/src/features/layout/routes.tsx` (Music 87-99, Movies 102-113, TV 116-120). Player panels: `ui/web/src/features/catalog/components/MoviePlayerOverlay.tsx:898-911`, `ui/web/src/features/catalog/components/CinemaSettings.tsx:184-242`. Skip Intro: `ui/web/src/features/settings/components/AutoSkipIntroSetting.tsx:8`, and the open accuracy item in `ROADMAP.md` under "Skip Intro for TV episodes".
- Vocabulary: `CONCEPTS.md` entries Series subtitle choice, Continue Watching, Up Next, Playback destination, Playback endpoint.
- Recommendation engine: `src/Recommendation/Domain/Service/` (collaborative, content, genre and database-relation calculators).
- libmpv's render API cannot output HDR: KDE bug 505297, closed 2026-05-13.
- Hardware research, December 2026: [Collabora: RK3588 and RK3576 decoders merged](https://www.collabora.com/news-and-blog/news-and-events/rk3588-and-rk3576-video-decoders-support-merged-in-the-upstream-linux-kernel.html), [FFmpeg PR 20847](https://code.ffmpeg.org/FFmpeg/FFmpeg/pulls/20847), [mpv PR 14690](https://github.com/mpv-player/mpv/pull/14690), [dri-devel HDR colorspace thread](https://ratatoskr.run/dri-devel/2026/08/17371900/t), [LibreELEC LE13 testing thread](https://forum.libreelec.tv/thread/29953-le13-testing-for-rk3288-rk3328-rk3399-rk3566-rk3568-rk3576-rk3588/?pageNo=12), [CNX: SBC prices 2024 and 2026](https://www.cnx-software.com/2026/04/28/what-a-difference-two-years-make-comparing-sbc-prices-in-2024-and-2026/), [mini PC prices](https://computingforgeeks.com/mini-pc-prices/), [LibreELEC on an N150 mini PC](https://forum.libreelec.tv/thread/29327-libreelec-on-gmktek-g3-plus-intel-n150/?pageNo=2), [KDE: HDR on Intel graphics](https://discuss.kde.org/t/no-hdr-available-on-oled-laptop-with-intel-igpu/31580/2), [GMKtec M10 (Ryzen 5 6600H)](https://de.gmktec.com/en/products/gmktec-nucbox-m10-amd-ryzen%E2%84%A2-5-pro-6600h-mini-pc).
- Platform research, December 2026: [KDE bug 525650](https://bugs.kde.org/show_bug.cgi?id=525650), [KDE bug 515387](https://bugs.kde.org/show_bug.cgi?id=515387), [kernel CEC administration](https://docs.kernel.org/admin-guide/media/cec.html), [Qt Gamepad not in Qt 6](https://lists.qt-project.org/pipermail/development/2025-May/046342.html), [SDL3 gamepads](https://wiki.libsdl.org/SDL3/SDL_GetGamepads), [Qt Virtual Keyboard licensing](https://doc.qt.io/qt-6/qtvirtualkeyboard-index.html), [mpv 0.42 manual](https://github.com/mpv-player/mpv/blob/v0.42.0/DOCS/man/), [mpv copyright and the LGPL build](https://github.com/mpv-player/mpv/blob/master/Copyright), [Qt device authorization flow](https://doc.qt.io/qt-6/qoauth2deviceauthorizationflow.html), [Qt Quick Test](https://doc.qt.io/qt-6/qtquicktest-index.html), [kde_output_management_v2](https://wayland.app/protocols/kde-output-management-v2), [PipeWire configuration](https://docs.pipewire.org/page_man_pipewire_conf_5.html), [KWin kiosk discussion](https://discuss.kde.org/t/kwin-equivalent-to-gnome-kiosk/17820), [Nayuki QR code generator](https://www.nayuki.io/page/qr-code-generator-library).

---

## Planning Contract

### Key Technical Decisions

**Server contracts**

- KTD1. **The box is a user of a TV device client with delegated tokens, and two new delegated scopes cover what the TV needs.** `preferences` reaches the audio, player, equalizer, subtitle, series audio choice and user settings routes; `live` reaches the WebSocket ticket route. Both join `auth.scopes.user_grants` in `config/packages/auth.yaml`, `ScopeRouteMap` and the RFC 8414 `scopes_supported`. The live socket applies the same scopes per message type, so a delegated connection reaches only what its scopes reach over HTTP (U1). The first-party client rule in `OAuthClientAuthenticator` stays as it is. (session-settled: user-directed — chosen over first-party authority capped at an ordinary member and over full first-party authority: a shared TV must not reach password, passkey, account deletion or administration routes.) Governs R24.
- KTD2. **The server seeds a built-in public TV device client.** `app:auth:setup-clients` (`src/Auth/Interface/Console/SetupClientsCommand.php`) creates it beside the first-party client, with no secret (`ClientAuthMethod::None`, which `ClientType::Device` already allows) and the scopes `profile library playlist preferences live`. Its public ID is fixed in the client build. (session-settled: user-directed — chosen over admin registration per installation: a new box needs no administrator step.)
- KTD3. **A delegated token may revoke its own chain.** `oauth_revoke` becomes reachable by any delegated token. `RevokeTokenHandler` already revokes only tokens the authenticated user holds and closes the chain's sockets after commit, so no new rule is needed there. (session-settled: user-directed — the owner approved letting a box revoke its own sign-in.) Governs R39.
- KTD4. **The device authorization request carries the box's name, and a member's sign-ins are listed per client and device.** The box sends `device_name`, which RFC 8628 allows as an extra parameter. It lands in `TokenMetadata`'s existing `deviceName`. A new first-party route lists the member's live chains with client name, device name and last use, and revokes one through the existing chain revoker. (session-settled: user-approved — proposed among five additive API changes and approved.) Governs R29.
- KTD5. **A series audio choice mirrors the series subtitle choice.** A new aggregate, table `member_series_audio_preferences` and service follow `SeriesSubtitlePreference` and `SubtitlePreferences` (PK `(user_id, series_id)`, optimistic `version`, cascading foreign keys). It is served at `/api/user/audio-track-preferences` with a `/series` sub-route, which keeps clear of `/api/user/audio-preferences`, the equalizer resource. The choice stores language, channel count and a commentary flag. The resolver picks the matching track with the most channels and falls back to the source default. (session-settled: user-approved — proposed among five additive API changes and approved.) Governs R22, R23.
- KTD6. **Delivery learns two destination capabilities.** A destination that selects tracks inside the file (`selectsTracksInFile`) keeps Original for a non-default `audioStreamIndex`, where `DeliveryDecisionService` today forces a remux. A destination that lists passthrough codecs keeps a disc title's source audio, where the Blu-ray copy today converts to stereo AAC (`src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php:222`; `DeliveryCompatibility.php:22` holds the matching compatibility constant). The box also reports `supportsHdr: true` and `maxBitDepth: 10`. (session-settled: user-approved — proposed among five additive API changes and approved.) Governs R20, R21, R22.
- KTD7. **The box registers a new destination kind, `tv`, which takes every recovery rule the `browser` kind has.** Page identity is new at each process start and kept across socket replacement. The box sends a close report when it exits or switches member. `never_effective`, the paused and stopped release and the override apply to `tv` as to `browser` (`PlaybackCoordinator.php:667`, `:720`). Two rejection reasons join `PlaybackRejectionReason`: `declined_at_destination` and `destination_busy`. (session-settled: user-directed — the destination kind was approved among five additive API changes and the two reasons among three; the browser rules were chosen over a box that, after losing power, would leave members' phones unable to take over their own playback.) Governs R30, R31, R32.
- KTD8. **The box releases a member's session whenever it leaves that member.** On a member switch, a sign-out or a removal, the box acknowledges a stop, sends the close report for that member's incarnation and registers a fresh incarnation that is a destination but not the runner. A later send from that member is then a transfer with a prepare, which the box can accept or refuse; a plain command to a runner has no refusal path (`PlaybackCoordinator.php:216-235`). (session-settled: user-approved — the member-switch rule was proposed in the planning scope summary and confirmed.) Governs R31, R36.
- KTD9. **Each signed-in member has their own chain, DPoP key, socket, playback endpoint and listening session on the box.** The server keeps one listening session per member and binds each socket to one member (`src/Session/README.md:25`, `src/Shared/Interface/Controller/WebSocketController.php:59`), so a box serving N members holds N of each. The socket sends the `APP_URL` origin that `WebSocketOriginPolicy` requires.
- KTD10. **Each member watching together is credited at the credits through a per-member credits report.** The box sends a new Activity request for each member other than the starter when the credits countdown fires. The server checks the position against that episode's `creditsStartSeconds` and applies `EpisodeAdvance`'s effects for that member: watched mark, cleared resume position, the next episode's seeded position and series progress. Each report locks the member's user row before that member's viewing rows, so it cannot deadlock with the account's deletion (`docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md`). (session-settled: user-directed — chosen over a server-side group record and over crediting the others only past 90 % of the file.) Governs R27.
- KTD11. **The Music home's "not played in a while" row is a new album query.** The query aggregates the member's per-song `MediaActivity` rows by album and returns albums last played more than 90 days ago, ordered by total play count. Recently played uses `/api/user/recent?mediaType=music`, recently added uses `album_index` sorted by `added`, and favourites use the album love index. The new route was not among the owner's approved changes; it is additive and read-only, and was taken under the owner's standing instruction to proceed with the recommended option. Governs R11.
- KTD12. **The box sends one progress report per member, without `sourceGeneration` for members other than the starter.** `RecordVideoProgressHandler` then records each member's resume position, watched mark past 90 % and Up Next progress. A member who cannot see the title gets no report; R38 has already named them. Governs R27, R38.

**Client**

- KTD13. **The client is a CMake project in `ui/qt` with four layers.** `core` (API client, DPoP, key storage, sign-ins, socket, models) and `playback` (libmpv, audio engine, delivery) are QML-free static libraries tested with Qt Test. `input` maps CEC, gamepad and remote keys to Qt key events. `ui` holds the QML modules. C++20, Qt 6.12, the API client hand-written on `QNetworkAccessManager` for the routes it uses. QML-free cores keep sign-in, DPoP and playback testable offscreen in CI, and the desktop mode can reuse them. (session-settled: user-approved — the hand-written client was proposed in the planning scope summary and confirmed.)
- KTD14. **Every request carries a fresh DPoP proof, and keys live in the TPM or in files.** With a TPM, each member's ES256 key is created in TPM 2.0 through `tpm2-tss` and cannot be exported. When the TPM is missing, cannot be opened by the app's user, or signs too slowly for a screen, keys are EdDSA keys from OpenSSL in a `0600` file under the app's data directory. Artwork requests carry proofs too, so the speed test is a screen's worth of signatures: a startup probe signs 40 proofs in sequence, about one home screen's poster requests, and new keys go to the TPM only when the 40 finish within 500 ms. The client chooses the backend when it creates a member's key and records the choice with that member's entry; later startups load each key from its recorded backend whatever the probe says, because a chain stays bound to the key it was issued for. Refresh tokens sit beside them in a `0600` file. The client answers `use_dpop_nonce` with one retry and includes `ath` on resource requests. QtKeychain is out: a box that boots straight into the app has no unlocked secret service. Governs R33.
- KTD15. **Input arrives as Qt key events from every source.** A TV remote reaches the app as key events once the CEC adapter is configured at boot: `inputattach` attaches a Pulse-Eight USB adapter to the kernel's CEC driver, and `cec-ctl` from a systemd unit sets its addresses. The app wakes the TV and switches it to the box's input with `<Image View On>` followed by an `<Active Source>` broadcast of the box's physical address (One Touch Play), sent through `/dev/cec0`, which a udev rule opens to the app's user. Gamepads go through SDL3's gamepad subsystem without a window and become synthetic key events. Bluetooth and infrared remotes are keyboards already. libcec is out (GPL-2.0 or commercial). Governs R4, R5, and the Assumption "CEC wake".
- KTD16. **The box boots into a single-app session.** SDDM logs the `baander` user into a Wayland session file that runs `kwin_wayland` with the client as its only application, with no plasmashell. Output configuration, HDR included, comes from KWin's stored configuration, set during qualification with `kscreen-doctor`. Chosen over cage and gamescope, which show no layer-shell support, and over a full Plasma session, whose panel rose above fullscreen video in the prototype. The RPM is the box's package: it creates the `baander` user, adds it to the `tss` group that owns `/dev/tpmrm0`, and installs the session file and an SDDM autologin drop-in, so a fresh install boots straight into the client. The desktop mode will ship its own package. Governs R1, R3.
- KTD17. **The box runs openSUSE Tumbleweed, and the client ships as an RPM built in CI.** The owner installs it by hand. The RPM carries the client, our own pinned FFmpeg build from `docker/ffmpeg` (the GPL/fdk-aac/libbac build already used by the server, exported with headers and libraries) and libmpv built against it under the package's own library directory, and the session, systemd and udev files. (session-settled: user-approved — proposed in the planning scope summary and confirmed; amended 2026-12-19: owner directed the Qt client to use the project's own FFmpeg build from `docker/ffmpeg` instead of a separate upstream LGPL FFmpeg.)
- KTD18. **The media stack uses our own FFmpeg build; the rest of the client stays Apache-2.0-compatible.** The Qt client's media prefix is exported from `docker/ffmpeg` (pinned FFmpeg 8.1 with libbac, fdk-aac, libplacebo and our patches; GPL/fdk-aac accepted by the owner's standing decision) and libmpv 0.42 is built against it with the Wayland, Vulkan, libplacebo, PipeWire, ALSA and VA-API outputs. The QML on-screen keyboard (Qt Virtual Keyboard is GPLv3-only for open source), kernel CEC instead of libcec, SDL3 (zlib), `tpm2-tss` (BSD-2) and Nayuki qrcodegen (MIT) remain; Qt is used under LGPLv3 with dynamic linking. CI checks the own-build media capabilities and that libmpv links the exported FFmpeg rather than an upstream download. (session-settled: user-approved originally; amended 2026-12-19 by the owner to use our own FFmpeg build.) Governs R9.
- KTD19. **Video plays as in the accepted prototype.** libmpv runs in the app's process and owns a fullscreen `gpu-next`/Vulkan window with `target-colorspace-hint`. The QML interface lives in a LayerShellQt overlay: keyboard mode Exclusive outside the player, None during playback, with mpv's `input.conf` forwarding keys as `script-message`. `wayland-app-id` and `setDesktopFileName` both carry `app.baander`. Governs R3, R18, R20.
- KTD20. **Refresh rate matching calls `kscreen-doctor`.** Before playback the client picks the output mode whose rate matches the video frame rate (23.976, 24, 25, 29.97, 50, 59.94 or 60 Hz). It takes the mode with the smallest relative difference and accepts it only within 0.05 %, because 24 and 23.976 Hz, 30 and 29.97 Hz, and 60 and 59.94 Hz differ by 0.1 % and TVs list both. It switches to that mode and restores the previous mode on stop. A box setting stored on the box turns this off. `kscreen-doctor` ships with Plasma and drives `kde_output_management_v2`, so the client needs no protocol code. Plasma has no automatic per-app switching. Governs R34.
- KTD21. **Music plays through libmpv too.** Gapless playback uses `gapless-audio` and `prefetch-playlist`. The equalizer is a lavfi filter chain built from the member's equalizer payload, and settings without a lavfi equivalent show as unavailable on the box. Normalisation applies a per-track gain: the box measures each queued track ahead of play with Bånder Audio Core's BS.1770 meter (`packages/baander-audio-core/include/loudness.h`), caches the result on the box and protects peaks with lavfi `alimiter`. Crossfade starts a second mpv handle `crossfadeDuration` before the end and ramps both volumes. (session-settled: user-approved — proposed in the planning scope summary and confirmed.) Governs R13, R14.
- KTD22. **Bit-perfect mode opens the output exclusively, and the indicator compares formats.** With all processing off, the client sets `audio-exclusive` on `ao=pipewire`, or opens the ALSA `hw:` device when U17's spike shows PipeWire resampling. Now playing shows the bit-perfect path only while mpv's `audio-params` equal its `audio-out-params`, the device reports the source rate, and mpv's volume is 100 with mute and replaygain off; mpv's volume scales samples in its software mixer without changing either format. In bit-perfect mode tracks join gaplessly only when sample rate and sample format match, and at a change the output reopens in the new format, because a gapless output kept open would resample later tracks to the first one's format. Passthrough uses `audio-spdif=ac3,eac3,dts,dts-hd,truehd`. Governs R15, R20.
- KTD23. **Offline playback keeps going and queues reports.** When the socket drops, the box keeps playing, queues progress reports with their own `reportedAt`, and re-registers with the same page identity. mpv buffers up to 1 GiB ahead (`demuxer-max-bytes`, 150 MiB by default), about two minutes of a 60–80 Mbps remux, so an outage of that length plays through. When an encoded stream ends after the server's absent-client expiry, the box renegotiates delivery and resumes at the position. The web player instead stops when its socket closes; a TV should not stop a film for a Wi-Fi blip, and `RecordVideoProgressHandler` accepts a past `reportedAt`. Governs R35.
- KTD24. **The design tokens gain a QML output.** `ui/design-tokens/build.mjs` emits a QML singleton beside `build/web` and `build/rn`, and its `--check` mode covers it. The TV's colours and type then follow `ui/DESIGN.md` from one source. The QML output adds a TV scale, which `ui/DESIGN.md:103` leaves to each platform's viewing conditions: type sizes with a minimum body size readable at couch distance, a focus indicator that uses the ring colour plus a scale step and never colour alone, a safe-area inset for overscan, and tile and row sizes.
- KTD25. **The disc menu overlay is a QML image layer.** It draws the server's RGBA overlay PNGs (`src/Transcode/Interface/Controller/DiscMenuController.php`) above mpv, sends remote input to the menu's input route, and follows `disc_menu.watch` on the member's socket. The menu runtime stays on the server, as the standing decision on disc menus requires; the box only draws and forwards input. Governs R21.

### Assumptions

These product defaults come from the flow analysis. The owner has not confirmed them, and the units that build them cite them by name.

- **Prompt timeout.** The TV's prompt for another member's send waits 30 s. No answer counts as a decline, which refuses the transfer with `declined_at_destination` and keeps the wait under the server's 120 s prepare window. A send arriving while a prompt is open is refused with `destination_busy`.
- **Accepted send that fails.** When the TV accepts a send and the new member's stream then fails to prepare, the TV shows the failure and offers to resume the previous member's item from its stored position; nothing restarts on its own.
- **Picker on screen.** With nobody active, a send from a member signed in on the box plays at once and makes that member active. When that member has a PIN, the send opens only the player, and leaving it for the rail asks for the PIN, as R40 requires for an accepted send. With the picker opened over an active member, sends follow R31 and R32, and the prompt shows above the picker.
- **Sign-in ending during playback.** When the active member's sign-in ends mid-item, the item finishes, its reports are queued, and the entry is marked for approval again at the end.
- **Re-approval checks the account.** The box refuses a re-approval whose token names an account other than the entry's, and the TV offers to add that account as a new member.
- **CEC wake.** A send from the active member and any prompt at the TV wake the TV and switch it to the box's input with `<Image View On>` followed by `<Active Source>`.
- **Sign-in lifetime.** A box's sign-in ends with the server's 90-day chain lifetime (`auth.refresh.max_chain_lifetime`), as every sign-in does, so members who approved on the same day see their entries marked for approval again together.
- **Server address.** The server's base URL, which is also the `APP_URL` origin the sockets send, is set at install in the box's configuration file. The sign-in screen shows it, and an error when the server cannot be reached.

### High-Level Technical Design

The box holds one set of server bindings per signed-in member, and one player:

```mermaid
flowchart TB
  subgraph Box[TV box: ui/qt]
    UI[QML screens and on-screen keyboard]
    Input[Input: CEC, SDL3 gamepad, remotes]
    Members[Member store: chain, DPoP key, PIN per member]
    Keys[Key storage: TPM or 0600 files]
    API[API client: DPoP, nonce retry, refresh]
    Sockets[One live socket and playback endpoint per member]
    Player[libmpv: video window, music engine]
    Overlay[LayerShellQt overlay]
  end
  Input --> UI
  UI --> Members
  Members --> Keys
  Members --> API
  Members --> Sockets
  UI --> Player
  Overlay --> UI
  API --> Server[(Bånder server)]
  Sockets --> Server
  Player -->|signed URLs| Server
```

A send to the box ends in one of four states. The diagram owns the order of steps; R31, R32 and the Assumptions own the rules:

```mermaid
stateDiagram-v2
  [*] --> Arrives: a member's transfer prepare reaches the box
  Arrives --> PlayNow: sender active or nobody active
  Arrives --> Handover: sender in the group, not the starter
  Handover --> PlayNow: previous starter's session released, previous starter stays in the group
  Arrives --> Busy: a prompt is already open
  Arrives --> Prompt: sender signed in, not active, not in the group
  Prompt --> Release: accept
  Prompt --> Declined: decline or 30 s timeout
  Release --> PrepareSender: stop, close report and fresh incarnation for the previous member
  PrepareSender --> PlayNow: stream ready, prepare acknowledged
  PrepareSender --> Failed: prepare fails
  Busy --> [*]: refused, destination_busy
  Declined --> [*]: refused, declined_at_destination
  Failed --> [*]: TV offers the previous member's resume
  PlayNow --> [*]
```

### Output Structure

```text
ui/qt/
  CMakeLists.txt
  README.md
  api-routes.json            # routes and fields the client uses; checked against openapi.json
  cmake/                     # docker/ffmpeg media prefix export and CMake integration
  src/
    core/                    # API client, DPoP, key storage, member store, socket
    playback/                # libmpv video, music engine, delivery, refresh rate
    input/                   # CEC, SDL3 gamepad, key mapping
    app/                     # main, overlay window, QML registration
  qml/
    Theme/                   # generated from ui/design-tokens
    components/              # focus, rows, grids, keyboard, panels
    screens/                 # picker, rail, homes, grids, details, now playing, player
  tests/
    core/ playback/ input/   # Qt Test
    qml/                     # Qt Quick Test, offscreen
  packaging/
    baander-tv.spec          # RPM
    baander-tv-session.desktop
    systemd/ udev/
  tools/
    qualify/                 # box qualification tool
```

### System-Wide Impact

- **Authentication:** two new scopes, a seeded client and delegated revocation change what a delegated token reaches (KTD1 to KTD3). The live socket checks the token's scopes per message type. The consent page (`ui/web/src/features/auth/components/DeviceAuthorization.tsx`) needs labels for the new scopes. `CONCEPTS.md` entries First-party client, Delegated token and Sign-in grant gain the TV device client.
- **Session:** the `tv` kind and two rejection reasons change the destination contract that the web chooser reads (`ui/web/src/features/session/components/PlaybackDestinationSelector.tsx`). The web shows the new reasons to the sender, and a migration rebuilds the rejection-reason check constraint. `PlaybackSnapshotCostTest`'s statement ceilings must still hold.
- **Activity and Catalog:** the credits report and the album query add write and read paths on per-member viewing and listening state.
- **Media and Transcode:** two destination capabilities change delivery decisions for every client that declares them, and the copy session keeps passthrough audio; the web declares neither and keeps today's behaviour.
- **Shared hot spots:** `openapi.json` and the generated client, `migrations/` with `tests/Integration/InitialSchemaMigrationTest.php`, `config/services.yaml`, the suite catalog, `.github/workflows/`, `ROADMAP.md` and `CONCEPTS.md`. Each landing that touches them follows `AGENTS.md` "Parallel sessions".
- **CI:** a new client job and its selection claim. The backend jobs exclude `ui/qt/**`; otherwise every client change would run the whole backend suite (`CheckSelection.php:89-94`).

### Risks

| Risk | Effect | Mitigation |
|---|---|---|
| Intel HDR under KWin fails on the box | R20 fails | The arrival check tests HDR with standalone mpv on the day the box arrives, at cold boot and after resume; U26 repeats it with the client and across a refresh-rate switch; the AMD switch is the agreed fallback |
| Firmware TPM signing is slow | Home screens wait on proofs | KTD14's probe signs a home screen's 40 proofs and puts new keys in files when they take over 500 ms; U26 measures it |
| CEC keys do not arrive as key events | R4 fails with the TV remote | U14 spike on the owner's desktop with the adapter; fallback reads `/dev/cec0` messages |
| PipeWire resamples in exclusive mode | R15 is never true | KTD22 falls back to the ALSA `hw:` device in bit-perfect mode |
| Seven server contexts (Auth, UserPreference, Catalog, Media, Transcode, Session, Activity) and the shared socket controller change beside the lead session's work | Hot-spot collisions | Phase A lands unit by unit, each with a peer message before landing |
| A live socket per member multiplies connections | Server load | Bounded by the members on a box; the playback command relay already serves one socket per tab |

---

## Implementation Units

| U-ID | Title | Key files | Depends on |
|---|---|---|---|
| U1 | TV device client and delegated scopes | `config/packages/auth.yaml`, `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `src/Auth/Interface/Console/SetupClientsCommand.php`, `src/Shared/Interface/Controller/WebSocketController.php` | — |
| U2 | A member's sign-ins per device | `src/Auth/Interface/Controller/OAuth/`, `ui/web/src/features/session/components/DeviceManagement.tsx` | U1 |
| U3 | Series audio choice | `src/UserPreference/`, `migrations/` | U1 |
| U4 | Delivery capabilities for track selection and passthrough | `src/Media/Interface/Request/DeliveryRequest.php`, `src/Media/Application/Service/DeliveryCompatibility.php`, `src/Transcode/` | — |
| U5 | TV destination kind and refusal reasons | `src/Session/`, `migrations/`, `PlaybackDestinationSelector.tsx` | — |
| U6 | Credits report for each member watching together | `src/Activity/`, `src/Session/Application/Service/EpisodeAdvance.php` | — |
| U7 | Albums not played in a while | `src/Activity/` | — |
| U8 | Client project, CI job and design tokens | `ui/qt/CMakeLists.txt`, `test-suites.json`, `.github/workflows/`, `ui/design-tokens/build.mjs` | — |
| U9 | FFmpeg and libmpv build from `docker/ffmpeg` | `ui/qt/cmake/` | U8 |
| U10 | API client, DPoP and key storage | `ui/qt/src/core/` | U8 |
| U11 | Sign-in by approval and the member store | `ui/qt/src/core/`, `ui/qt/qml/screens/` | U1, U10 |
| U12 | Live sockets and playback endpoints | `ui/qt/src/core/` | U5, U11 |
| U13 | Video playback engine | `ui/qt/src/playback/`, `ui/qt/src/app/` | U4, U9, U10 |
| U14 | Input layer | `ui/qt/src/input/` | U8 |
| U15 | QML shell and components | `ui/qt/qml/` | U8 |
| U16 | Music home, grids, details and search | `ui/qt/qml/screens/` | U7, U11, U15 |
| U17 | Music engine | `ui/qt/src/playback/` | U9, U13 |
| U18 | Now playing | `ui/qt/qml/screens/` | U16, U17 |
| U19 | Movies and TV homes, grids and details | `ui/qt/qml/screens/` | U11, U15 |
| U20 | Video player screen and series choices | `ui/qt/qml/screens/`, `ui/qt/src/playback/` | U3, U13, U19 |
| U21 | Disc menus | `ui/qt/src/playback/`, `ui/qt/qml/screens/` | U12, U20 |
| U22 | Picker, PIN and member switch | `ui/qt/qml/screens/`, `ui/qt/src/core/` | U11, U12 |
| U23 | Watching together | `ui/qt/src/core/`, `ui/qt/qml/screens/` | U6, U20, U22 |
| U24 | Sends and the TV prompt | `ui/qt/src/core/`, `ui/qt/qml/screens/` | U12, U22 |
| U25 | Box session and package | `ui/qt/packaging/` | U9, U13, U14 |
| U26 | Box qualification | `ui/qt/tools/qualify/`, `docs-book/` | U25 |
| U27 | Playback controls and settings | `ui/qt/src/app/`, `ui/qt/src/playback/`, `ui/qt/src/core/`, `ui/qt/qml/screens/` | U12, U13, U17, U20, U22, U24 |
| U28 | Sidecar subtitles and disc presentation playback | `ui/qt/src/playback/`, `ui/qt/qml/screens/` | U20, U21 |

### Phase A: Server contracts

### U1. TV device client and delegated scopes

- **Goal:** A TV device client exists on every installation, and its delegated tokens reach the preference, settings and live-socket routes and can revoke their own chain.
- **Requirements:** R24, R39; KTD1, KTD2, KTD3.
- **Dependencies:** None.
- **Files:**
  - `config/packages/auth.yaml`
  - `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`
  - `src/Auth/Application/ScopeAllowlist.php`
  - `src/Auth/Interface/Console/SetupClientsCommand.php`
  - `src/Auth/Interface/Controller/OAuth/AuthorizationServerMetadataController.php`
  - `src/Auth/Application/DTO/WebSocketIdentity.php` and the ticket's identity lookup, `src/Shared/Interface/Controller/WebSocketController.php`
  - `ui/web/src/features/auth/components/DeviceAuthorization.tsx`
  - `CONCEPTS.md`
  - Tests: `tests/Unit/Auth/Infrastructure/Security/OAuth/ScopeRouteInventoryTest.php`, `tests/Integration/OAuthScopeEnforcementTest.php`, `tests/Unit/Auth/Application/CommandHandler/OAuth/DeviceCodeGrantTest.php`, `tests/Integration/OAuthGrantPathAcceptanceTest.php`, `tests/Unit/Shared/Interface/Controller/WebSocketControllerTest.php`, `ui/web/src/features/auth/components/__tests__/`
- **Approach:**
  1. Add the scopes to `auth.yaml` and their route sets to `ScopeRouteMap`, classifying the preference, settings and WebSocket-ticket routes under the new scopes; first-party tokens keep reaching them.
  2. Make `oauth_revoke` reachable by any delegated token.
  3. Seed the TV device client with a fixed public ID in `SetupClientsCommand`.
  4. Add the scope labels to the consent page and the metadata's `scopes_supported`.
  5. Add a CONCEPTS entry for the TV device client and amend Delegated token.
  6. Record on the socket's identity whether its token is first-party and which scopes it holds; today the identity carries only the user and token ID, and the controller dispatches `party.*`, `session.*`, `transcode.position` and `disc_menu.*` by user alone. A delegated connection may send only the message types whose HTTP counterparts its scopes reach: `session.*`, `transcode.position` and `disc_menu.*` need `library`, and `party.*` is refused, as the party routes are first-party only. A delegated connection's live subscription gets no admin families.
- **Patterns to follow:** how `SetupClientsCommand` seeds the first-party client; the existing scope constants in `ScopeRouteMap`; `docs/solutions/architecture-patterns/credential-changes-fence-token-issuance-with-a-credential-epoch.md` (device approval keeps the credential epoch).
- **Test scenarios:**
  - A delegated token with `preferences` reads and writes `/api/user/player-preferences/`; one without it gets `403 insufficient_scope`.
  - A delegated token with `live` gets a WebSocket ticket; the socket handshake with the `APP_URL` origin succeeds.
  - A delegated token without `live` gets `403` from the ticket route.
  - A delegated token revokes its own chain through `/api/oauth/revoke`, and the chain's socket closes after commit.
  - A delegated token revoking another member's refresh token gets 200 and the token stays live.
  - Password, passkey, account deletion and administration routes still refuse every delegated token.
  - `app:auth:setup-clients` run twice leaves exactly one TV device client.
  - The TV device client starts the device flow with no secret; the first-party client is still refused with `unauthorized_client`.
  - The consent page shows readable labels for `preferences` and `live`.
  - `party.join` from a TV-client token's socket is refused.
  - `session.control` from a delegated token holding `live` but not `library` is refused.
  - An administrator's TV-client socket receives no admin family notices.
- **Verification:** The scope inventory test classifies every route; the enforcement and grant-path tests pass with the new scopes.

### U2. A member's sign-ins per device

- **Goal:** A member sees each box signed in as them in device management and can revoke it.
- **Requirements:** R29; KTD4.
- **Dependencies:** U1.
- **Files:**
  - `src/Auth/Application/CommandHandler/OAuth/RequestDeviceAuthorizationHandler.php`
  - `src/Auth/Domain/Model/OAuth/DeviceCode.php`
  - `src/Auth/Domain/Model/OAuth/TokenMetadata.php`
  - `src/Auth/Application/Service/TokenPairIssuer.php`, `src/Auth/Application/CommandHandler/OAuth/RefreshTokenHandler.php`
  - a new controller in `src/Auth/Interface/Controller/User/`
  - `ui/web/src/features/session/components/DeviceManagement.tsx`
  - `openapi.json`, `ui/web/src/shared/api-client/gen/`
  - Tests: a functional controller test beside `tests/Functional/Controller/DeviceControllerTest.php`, `ui/web/src/features/session/components/__tests__/DeviceManagement.test.tsx`
- **Approach:**
  1. Accept an optional `device_name` on the device authorization request, keep it on the device code, and write it to the token metadata at exchange. Metadata is stored per access token, and for each rotated token `RefreshTokenHandler` writes a fresh row that carries forward only the client fingerprint, so carry the device name forward the same way.
  2. Add a first-party route listing the member's live chains of non-first-party clients with client name, device name and last use, and a revoke action through the existing chain revoker.
  3. Show a "Signed-in TVs and apps" section in device management.
- **Patterns to follow:** `DeviceController` for list and forget; `TokenChainRevoker` for revocation.
- **Test scenarios:**
  - A device-grant chain with `device_name` "Living room" is listed with that name and the TV client's name.
  - After a refresh, the chain is still listed as "Living room".
  - Covers AE10. A chain that its own delegated token revokes through `/api/oauth/revoke` disappears from the member's list, and its next refresh fails with `invalid_grant`.
  - Revoking a listed chain through the revoke action ends it, and the box's next refresh fails with `invalid_grant`.
  - Another member's chains are never listed or revocable.
  - A chain without a device name is listed under the client's name.
  - The first-party web session is not listed as a TV.
- **Verification:** The functional test and the web component test pass; `yarn generate:check` is clean after the OpenAPI export.

### U3. Series audio choice

- **Goal:** A member's audio choice for a series is saved, read and resolved per episode, like the series subtitle choice.
- **Requirements:** R22, R23; KTD5.
- **Dependencies:** U1, because the route belongs to the `preferences` scope.
- **Files:**
  - `src/UserPreference/Domain/Model/` (new aggregate and choice value object)
  - `src/UserPreference/Application/Service/` (new service and resolver)
  - `src/UserPreference/Infrastructure/Doctrine/Entity/` and repository
  - `src/UserPreference/Interface/Controller/` (new controller)
  - `src/Catalog/Application/Port/` (audio inventory port), `src/Catalog/Interface/Resource/VideoPlaybackInformationResource.php`
  - `migrations/` (new version), `tests/Integration/InitialSchemaMigrationTest.php`
  - `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `openapi.json`, `ui/web/src/shared/api-client/gen/`, `CONCEPTS.md`
  - Tests: a functional test modelled on `tests/Functional/Controller/SubtitlePreferencesControllerTest.php`, unit tests for the resolver, a PostgreSQL integration test for the table
- **Approach:**
  1. Mirror `SeriesSubtitlePreference`, `SubtitlePreferences` and the subtitle controller for audio, with GET, PUT `/series` and DELETE `/series`.
  2. Add an audio inventory port over playback information. Derive the commentary flag from the stream's `comment` disposition where the scan stored it, else from a title containing "commentary".
  3. Name the table's constraints per `docs-book/part-2-developer-guide/development/database-naming.md`, follow the postgres-remediation skill, and add the migration to `InitialSchemaMigrationTest`.
  4. Update the Series audio choice entry in `CONCEPTS.md` with the route and the resolution rule.
- **Execution note:** Delegate the migration and table to the postgres specialist (`.agents/agents/postgres.md`).
- **Patterns to follow:** `src/UserPreference/Application/Service/SubtitlePreferences.php`, `migrations/Version20261129120000.php`.
- **Test scenarios:**
  - Covers AE3 (audio side). With a saved choice of Danish 5.1, an episode with Danish stereo and Danish 5.1 resolves to the 5.1 track.
  - An episode without Danish resolves to the source default, and the saved choice stays Danish.
  - A commentary track in the chosen language is never picked unless the choice asks for commentary.
  - A PUT with a stale `expectedVersion` answers a version conflict.
  - DELETE resets the series to the source default.
  - Deleting the user or the series cascades the row away.
  - A delegated token without `preferences` gets 403.
- **Verification:** Functional, unit and integration tests pass; the migration applies on a fresh database and `InitialSchemaMigrationTest` lists it.

### U4. Delivery capabilities for track selection and passthrough

- **Goal:** A destination that picks tracks inside the file gets the original file for any audio track, and one that passes audio through gets a disc title's source audio.
- **Requirements:** R20, R21, R22; KTD6.
- **Dependencies:** None.
- **Files:**
  - `src/Media/Interface/Request/DeliveryRequest.php`
  - `src/Media/Application/Service/DeliveryDecisionService.php`
  - `src/Media/Application/Service/DeliveryCompatibility.php`
  - `src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php`, `src/Transcode/Application/Service/CopyPresentationService.php`, `src/Transcode/Infrastructure/FFmpeg/CopySegmentArguments.php`, `src/Transcode/Domain/ValueObject/PresentationSelection.php`
  - `openapi.json`, `ui/web/src/shared/api-client/gen/`
  - Tests: the existing delivery decision and compatibility unit tests under `tests/Unit/Media/`, the copy session and segment argument tests under `tests/Unit/Transcode/`, a functional test for `POST /api/stream/delivery`
- **Approach:**
  1. Add the two optional capability fields to the request, defaulting to today's behaviour.
  2. Skip the remux that a non-default `audioStreamIndex` forces when the destination selects tracks itself.
  3. Copy the source audio in a Blu-ray title copy when the destination lists the source codec among its passthrough codecs. The conversion lives in the Transcode copy session, which converts every non-AAC track (`TranscodeSessionSubscriber.php:222`), so the decision's audio handling must reach it; pass `-strict -2` where FFmpeg's MP4 muxer marks TrueHD experimental.
  4. Add the audio handling to `PresentationSelection`'s canonical key and to the artifact match in `DeliveryDecisionService`, so a stored AAC copy never serves a passthrough destination.
  5. The copy path runs at the Source quality tier, so U13 requests that tier for disc titles.
- **Patterns to follow:** how `supportsHdr` and `maxBitDepth` flow from the request into `DeliveryCompatibility`.
- **Test scenarios:**
  - An HEVC/TrueHD MKV with a non-default audio index and `selectsTracksInFile` delivers Original.
  - The same request without the capability still delivers Encode, as today.
  - A Blu-ray title with TrueHD and a destination listing `truehd` keeps TrueHD in the copy.
  - The same title for a destination without passthrough still gets stereo AAC.
  - A copy segment produced for the passthrough destination probes as TrueHD.
  - A complete AAC copy of the title is not reused for a passthrough destination.
  - A 10-bit HDR source with `supportsHdr: true` and `maxBitDepth: 10` delivers Original.
- **Verification:** Unit and functional tests pass; the web's request, which sets neither field, decides as before.

### U5. TV destination kind and refusal reasons

- **Goal:** A box registers as a `tv` destination with every recovery rule a browser has, and can refuse a send as declined or busy.
- **Requirements:** R30, R31, R32; KTD7, KTD8.
- **Dependencies:** None.
- **Files:**
  - `src/Session/Interface/Resource/PlaybackDestinationResource.php`
  - `src/Session/Interface/Request/RegisterPlaybackEndpointRequest.php`
  - `src/Session/Application/Service/PlaybackCoordinator.php`
  - `src/Session/Application/DTO/PlaybackRejectionReason.php`
  - `src/Session/README.md`, `CONCEPTS.md` (Playback destination)
  - `migrations/` (new version), `tests/Integration/PlaybackSchemaMappingTest.php`, `tests/Integration/InitialSchemaMigrationTest.php`
  - `ui/web/src/features/session/components/PlaybackDestinationSelector.tsx` and the transfer status text
  - `openapi.json`, `ui/web/src/shared/api-client/gen/`
  - Tests: `tests/Integration/Playback*Test.php`, `tests/Fixtures/Session/`, `tests/Unit/Shared/Interface/Controller/WebSocketControllerTest.php`, the destination selector's tests under `ui/web/src/features/session/components/__tests__/`
- **Approach:**
  1. Add `tv` to the kind enum and the registration request.
  2. Apply `never_effective`, the paused and stopped release, and the override to `tv` wherever they apply to `browser`.
  3. Add the two reasons to `PlaybackRejectionReason` and accept them on a refused prepare. A new migration rebuilds the `chk_playback_commands_rejection_reason` check constraint with them, as `migrations/Version20261126213944.php` does; until then the first refusal fails at insert.
  4. Show the sender "The TV declined" or "The TV is busy" in the web.
- **Patterns to follow:** the existing `browser` branches and the transfer prepare refusal path (`PlaybackTransfer`).
- **Test scenarios:**
  - A `tv` endpoint registers and appears in the snapshot's destinations with its name.
  - A transfer to a `tv` target that refuses its prepare with `declined_at_destination` fails, and the sender's session keeps its previous runner and a known state.
  - A refusal with `destination_busy` is reported to the sender as busy.
  - Both reasons are stored in `playback_commands` on PostgreSQL.
  - A `tv` runner that disappears without a close report lets the member's phone take over through "Play here anyway" after the presence lease expires.
  - A `tv` close report releases the session at once.
  - `PlaybackSnapshotCostTest` stays within its statement ceilings.
- **Verification:** Session integration tests pass; a two-session drill shows decline and busy on the sender.

### U6. Credits report for each member watching together

- **Goal:** Each member watching together gets the episode marked watched, the resume position cleared and Up Next advanced at the credits.
- **Requirements:** R27; KTD10.
- **Dependencies:** None.
- **Files:**
  - `src/Activity/Interface/Controller/WatchedController.php` (new route)
  - `src/Activity/Application/CommandHandler/` (new handler)
  - `src/Activity/Infrastructure/Doctrine/EpisodeAdvanceProgress.php`
  - `src/Session/Application/Service/EpisodeAdvance.php` (shared effects, if extracted)
  - `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `openapi.json`, `ui/web/src/shared/api-client/gen/`
  - Tests: unit tests for the handler, a PostgreSQL integration test for concurrent reports and account deletion
- **Approach:**
  1. Add a "finished at the credits" request carrying the episode, video and position.
  2. Refuse it when the position is before the episode's `creditsStartSeconds` or the member cannot see the title.
  3. Apply the same effects `EpisodeAdvanceProgress::acknowledge` applies for the starter, in one transaction.
  4. Classify the route under `library`.
- **Execution note:** Start with a failing integration test that credits two members and deletes one account at the same time.
- **Patterns to follow:** `EpisodeAdvanceProgress::acknowledge`; the account-deletion lock order in `docs/solutions/`.
- **Test scenarios:**
  - Covers AE5. Two members finish an episode whose credits start at 88 %: both are marked watched, both resume positions clear, and both Up Next rows advance.
  - A report before `creditsStartSeconds` is refused and changes nothing.
  - A report for a member who cannot see the title is refused.
  - The same report sent twice changes nothing the second time.
  - A report racing that member's account deletion either commits before the deletion or fails cleanly, with no deadlock.
- **Verification:** Unit and integration tests pass, the integration test on PostgreSQL.

### U7. Albums not played in a while

- **Goal:** The Music home can show albums the member has not played for a while.
- **Requirements:** R11; KTD11.
- **Dependencies:** None.
- **Files:**
  - `src/Activity/` (query port, Doctrine query, controller or a filter on `UserRecentController`)
  - `src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php`, `openapi.json`, `ui/web/src/shared/api-client/gen/`
  - Tests: a functional controller test and a PostgreSQL integration test with an `EXPLAIN` check
- **Approach:**
  1. Aggregate the member's `MediaActivity` song rows by album where `albumId` is set.
  2. Return albums whose newest play is older than 90 days, ordered by total plays, at most 20.
  3. Check the query plan against the existing activity indexes and add one only if the plan needs it.
- **Patterns to follow:** `UserRecentController` for the response shape; the postgres-remediation skill.
- **Test scenarios:**
  - Covers AE1 (row source). An album last played 120 days ago with 30 plays is listed above one with 5 plays.
  - An album played 10 days ago is absent.
  - Song rows without an `albumId` are ignored.
  - Another member's plays never appear.
- **Verification:** Functional and integration tests pass; the plan uses an index for the member filter.

### Phase B: Client foundation

### U8. Client project, CI job and design tokens

- **Goal:** `ui/qt` builds and tests in CI, and every later client unit has a real check to run.
- **Requirements:** R3; KTD13, KTD24.
- **Dependencies:** None.
- **Files:**
  - `ui/qt/CMakeLists.txt`, `ui/qt/README.md`, `ui/qt/api-routes.json`, `ui/qt/src/app/`, `ui/qt/tests/`
  - `packages/baander-configuration/resources/test-suites.json` (suite, selection claim, backend exclusion)
  - `.github/workflows/` (new job), `.dockerignore`
  - `ui/design-tokens/build.mjs`
  - a script that checks `ui/qt/api-routes.json` against `openapi.json`
- **Approach:**
  1. Create the CMake project with the `core`, `playback`, `input` and `app` targets, a minimal QML window, and one Qt Test and one Qt Quick Test.
  2. Add a CI job in an `opensuse/tumbleweed` container that installs Qt 6 development packages, builds, and runs `ctest` with `QT_QPA_PLATFORM=offscreen`.
  3. Claim `ui/qt/**` for that job and exclude it from the backend jobs.
  4. Add the QML token output and its `--check` coverage.
  5. Add the route manifest check: every route, method and field named in `api-routes.json` must exist in `openapi.json`.
- **Execution note:** This is mostly build and CI configuration; prove it with a CI run on a branch.
- **Patterns to follow:** `packages/baander-audio-core/CMakeLists.txt` and `.github/workflows/audio-core.yml`; the `frontend-quality` selection entry.
- **Test scenarios:**
  - The Qt Test and Qt Quick Test pass offscreen.
  - The route check fails when `api-routes.json` names a field `openapi.json` lacks.
  - A change under `ui/qt/` alone selects only the client job.
  - The tokens `--check` fails when the QML output is stale.
- **Verification:** The CI job is green on a branch, and `CheckSelection` assigns `ui/qt/**` to it.

### U9. FFmpeg and libmpv build from `docker/ffmpeg`

- **Goal:** The client links shared FFmpeg libraries and libmpv from the project's own `docker/ffmpeg` FFmpeg 8.1 build, keeping VA-API, Vulkan `gpu-next` and Wayland colour management.
- **Requirements:** R20; KTD18.
- **Dependencies:** U8.
- **Files:** `docker/ffmpeg/` (export and check scripts, Dockerfile export stage), `ui/qt/cmake/` (prefix export script, CMake integration), the CI jobs from U8, `ui/qt/README.md` (build and licence notes).
- **Approach:**
  1. Export the patched FFmpeg 8.1 build from `docker/ffmpeg`'s `ffmpeg-final` stage as shared libraries, headers, pkg-config files and tools under `/opt/baander/qt-media`, keeping the ffmpeg-final configuration (libbac, libfdk-aac, libplacebo, VA-API, Vulkan, OpenSSL and the GPL/non-free options the owner accepted) except the libx265 encoder, libbluray and libxml2, which the client does not use or which are unavailable with the same sonames on Tumbleweed.
  2. Build libmpv 0.42.0 pinned by SHA-256 with `-Dgpl=false` against that prefix and the workspace's static libplacebo, with the Wayland, Vulkan, libplacebo, PipeWire, ALSA, VA-API and EGL/OpenGL outputs (the OpenGL path serves the SDR fallback).
  3. Publish the exported prefix from the `docker/ffmpeg` workflow on master, keyed to the FFmpeg and mpv build inputs, and restore it in the Qt CI job; provide a Docker-backed local export script.
  4. Check the prefix's FFmpeg configuration and required muxers, protocols, filters, decoders, hardware accelerations and libmpv features with `docker/ffmpeg/qt-media-check.sh`.
- **Test scenarios:**
  - The exported FFmpeg 8.1 reports libbac, libfdk-aac, libplacebo, VA-API, Vulkan and OpenSSL in its configuration, and offers the `spdif` muxer, the https and tls protocols and the `equalizer`, `biquad`, `volume`, `alimiter` and `libplacebo` filters.
  - libmpv reports `-Dlibmpv=true`, `-Dgpl=false`, and offers `gpu-next`, vaapi and the `pipewire` audio output.
  - The Qt build links the exported libmpv and shared FFmpeg libraries for the loudness worker and passes its tests against the prefix.
  - The prototype's HDR clip plays through the built libmpv on the owner's HDR desktop with PQ output.
- **Verification:** The media prefix check and Qt tests pass in CI; the HDR clip plays on the desktop with the built libraries.

### U10. API client, DPoP and key storage

- **Goal:** The client makes DPoP-bound requests as any signed-in member, with keys in the TPM or in files.
- **Requirements:** R33; KTD14.
- **Dependencies:** U8.
- **Files:** `ui/qt/src/core/` (HTTP client, DPoP proof builder, nonce retry, refresh, TPM and file key stores, signing-latency probe), `ui/qt/api-routes.json`, `ui/qt/tests/core/`.
- **Approach:**
  1. Build proofs with `htm`, `htu`, `iat`, `jti`, the server nonce, and `ath` on resource requests.
  2. Retry once on `use_dpop_nonce`, and refresh the token pair before expiry.
  3. Implement a key store interface with a `tpm2-tss` ES256 backend and an OpenSSL EdDSA file backend.
  4. Put new keys in the TPM only when it exists, the app's user can open it, and a startup probe signs 40 proofs in sequence within 500 ms.
  5. Record each member's backend with their entry, load existing keys from it whatever the probe says, and expose it for the settings screen.
- **Execution note:** Implement the proof builder test-first against the server's `DpopProofValidator` rules.
- **Patterns to follow:** `ui/shared/dpop/` for proof fields and nonce handling.
- **Test scenarios:**
  - A proof for a GET carries the method, the URL without query or fragment, and `ath` for the bearer token.
  - A `use_dpop_nonce` answer triggers exactly one retry with the new nonce.
  - An expired access token is refreshed once, and concurrent requests wait for that refresh.
  - The file backend writes the key with mode `0600`, and a key file with wider permissions is refused.
  - The ES256 signature is converted from DER to the raw `r||s` form JWS requires.
  - Integration against a preview server: a proof from each backend is accepted.
  - On a machine without a TPM the file backend is chosen and reported.
  - A startup whose probe fails still signs with an existing TPM key.
  - A TPM that exists but cannot be opened is reported as an error, not as a missing TPM.
- **Verification:** Core tests pass in CI; a preview-server integration test signs in and reads `/api/user/player-preferences/`.

### U11. Sign-in by approval and the member store

- **Goal:** The TV shows a code and a QR code, a member approves on a phone, and the member appears on the box.
- **Requirements:** R24, R25, R39; F1; KTD2, KTD4, Assumptions "Re-approval checks the account", "Sign-in ending during playback", "Sign-in lifetime" and "Server address".
- **Dependencies:** U1, U10.
- **Files:** `ui/qt/src/core/` (device flow, member store), `ui/qt/qml/screens/` (sign-in screen), `ui/qt/src/core/qrcodegen/` (vendored Nayuki qrcodegen), `ui/qt/tests/`.
- **Approach:**
  1. Run the RFC 8628 flow with the TV client ID, `device_name` and the KTD2 scopes, honouring `interval` and `slow_down`.
  2. Render `verification_uri_complete` as a QR code.
  3. Renew the code by itself after 900 s, and stop polling while the TV is off.
  4. Store each member's subject, display name and avatar beside the chain.
  5. On re-approval, refuse a token for a different subject.
  6. Removing a member revokes the chain and deletes the keys.
  7. A refresh that fails with `invalid_grant` marks the entry for approval again.
  8. Read the server's base URL from the box's configuration file, show it on the sign-in screen, and show an error with automatic retry when the server cannot be reached; a code the approver denies shows the denial and a new code.
- **Test scenarios:**
  - Covers F1. A pending, then approved poll adds the member, and the QR encodes `verification_uri_complete`.
  - `slow_down` raises the polling interval by 5 s.
  - An expired code is replaced by a new code and QR without user action.
  - A re-approval of A's entry approved by B is refused, and the TV offers to add B.
  - Removing a member calls revoke and deletes the key and token files.
  - An `invalid_grant` refresh marks the entry and leaves the other members untouched.
  - An unreachable server shows the configured URL and an error, and the screen recovers when the server answers.
  - A denied code shows the denial and a new code.
- **Verification:** Tests pass against a preview server's device flow; a manual approval from the web app on a phone adds a member.

### U12. Live sockets and playback endpoints

- **Goal:** Every signed-in member's socket and `tv` endpoint are live, and the box releases a member it leaves.
- **Requirements:** R30, R36; KTD7, KTD8, KTD9, KTD23.
- **Dependencies:** U5, U11.
- **Files:** `ui/qt/src/core/` (ticket, socket, endpoint registration, command dispatch, close report, offline report queue), `ui/qt/tests/core/`.
- **Approach:**
  1. Open a socket per member with a ticket and the `APP_URL` origin.
  2. Register a `tv` endpoint with the member's device ID and a page identity created at each process start.
  3. Answer controls, prepares and snapshots.
  4. On leaving a member, acknowledge a stop, send the close report and register a fresh incarnation.
  5. On socket loss, keep the page identity, queue reports with `reportedAt` and re-register.
- **Patterns to follow:** `ui/web/src/features/session/services/playback-session-coordinator.ts` for message order; `src/Session/README.md` "Interactions"; `docs/solutions/runtime-errors/a-prepare-rejected-without-a-reason-hides-its-error-in-the-command-runner.md`.
- **Test scenarios:**
  - Two members each get a socket and an endpoint, and each appears in their own snapshot's destinations.
  - Covers AE8. After a switch from B to A, B's next send arrives as a prepare, not as a control.
  - A socket drop followed by a reconnect within 30 s keeps the same page identity and sends queued reports in order.
  - Every failed prepare returns a reason; none is dropped silently.
  - Exiting the app sends close reports for every member.
- **Verification:** Integration tests against a preview server pass; the web app's destination chooser lists the box under each signed-in member.

### U13. Video playback engine

- **Goal:** The box plays a negotiated delivery in HDR through its own mpv window, reports progress and matches the refresh rate.
- **Requirements:** R3, R20, R34, R35; KTD6, KTD19, KTD20, KTD23.
- **Dependencies:** U4, U9, U10.
- **Files:** `ui/qt/src/playback/` (mpv window, delivery negotiation, progress reporting, refresh-rate switch), `ui/qt/src/app/` (overlay window from the prototype), `ui/qt/tests/playback/`.
- **Approach:**
  1. Port the prototype's mpv window, overlay and keyboard-mode switching.
  2. Negotiate delivery with the box's containers, codecs, passthrough codecs, `selectsTracksInFile`, `supportsHdr` and `maxBitDepth`.
  3. Load the signed URL with `start=` for resume, and select tracks by stream index.
  4. Report progress at the web player's cadence and on pause, seek and end.
  5. Renegotiate when a signature expires or an encoded stream ends.
  6. Switch the refresh rate per KTD20, to the nearest mode within 0.05 %, and restore it on stop.
  7. Check at start that the compositor offers colour management and Vulkan; without them, play SDR and say so in the information line.
  8. Set mpv's `demuxer-max-bytes` to 1 GiB, per KTD23.
  9. Request the Source quality tier for disc titles, so passthrough audio reaches the copy (U4).
- **Patterns to follow:** `ui/web/src/features/player/services/media-delivery.ts` for the negotiation fields; the prototype's `mpvwindow.cpp`.
- **Test scenarios:**
  - The delivery request lists HEVC, AV1, TrueHD and DTS-HD, and the capability flags.
  - A 23.976 fps video on an output with a 23.976 Hz mode switches to it and restores 60 Hz on stop.
  - An output offering both 24 and 23.976 Hz gets 23.976 Hz for a 24000/1001 fps video and 24 Hz for a 24 fps video.
  - Without colour management from the compositor, an HDR file plays in SDR and the information line says SDR.
  - With the setting off, no mode switch happens.
  - A signed URL expiry during pause leads to a fresh delivery at the same position.
  - Reports queued during an outage are sent after reconnect with their original `reportedAt`.
  - A 60 s stall of a local HTTP source serving a 70 Mbps file plays through without pausing.
  - Box step: an HDR10 file shows as HDR on the TV with hardware decoding.
- **Verification:** Playback tests pass offscreen with mpv's null outputs; the owner's desktop plays HDR in the overlay; the box step runs in U26.

### U14. Input layer

- **Goal:** CEC remotes, gamepads, media remotes and keyboards all produce the same arrow, OK, Back and play/pause key events, and the app can wake the TV.
- **Requirements:** R4, R5, R6; KTD15; Assumption "CEC wake".
- **Dependencies:** U8.
- **Files:** `ui/qt/src/input/` (key mapping, SDL3 gamepad thread, CEC wake), `ui/qt/packaging/systemd/` and `ui/qt/packaging/udev/` (adapter setup, `/dev/cec0` access), `ui/qt/tests/input/`.
- **Approach:**
  1. Map each source's keys to one key set, including media keys.
  2. Run SDL3 gamepad input without a window and post synthetic key events to the focused window.
  3. Configure the adapter at boot, and wake the TV with `<Image View On>` followed by `<Active Source>` with the box's physical address, through `/dev/cec0`.
  4. Keep mouse handling in the player as R6 says.
- **Execution note:** Implement and test the mapping/CEC/gamepad layers offscreen; confirm real CEC key delivery and SDL3 on Wayland on the owner's desktop with the USB adapter when hardware is available. Software verification does not claim hardware readiness.
- **Test scenarios:**
  - A gamepad's D-pad, A, B and Start map to arrows, OK, Back and play/pause.
  - Media keys from a Bluetooth remote map to play/pause.
  - A synthetic key event reaches the focused QML item.
  - A wake request writes `<Image View On>` and then `<Active Source>` with the box's physical address to the CEC device.
  - Box step: the TV remote's arrows, OK, Back and play/pause move focus in the app.
- **Verification:** Input tests pass in CI; the spike results and the chosen fallback are recorded in `ui/qt/README.md`.

### U15. QML shell and components

- **Goal:** The rail, rows, grids, details, panels and on-screen keyboard behave the same on every screen.
- **Requirements:** R4, R7, R8, R9, R10; KTD18, KTD24.
- **Dependencies:** U8.
- **Files:** `ui/qt/qml/Theme/`, `ui/qt/qml/components/` (focus scope, row, grid with letter strip, list states, detail header, panel, on-screen keyboard, prompt), `ui/qt/tests/qml/`.
- **Approach:**
  1. Keep one focus owner per screen and a navigation stack that restores focus and scroll on Back.
  2. Build the grid's letter strip at its left edge: Left from the first column focuses it, Up and Down move between letters, OK jumps to the first item for that letter and returns focus to the grid, and Back returns to the grid without jumping. Keep focus visible in the row's horizontal scroll.
  3. Make panels close on choose and on a second press of their button.
  4. Build the keyboard as a grid of keys with a results preview.
  5. Apply KTD24's TV scale: type sizes, the focus indicator, the overscan safe area, and tile and row sizes.
  6. Give list screens their states: placeholder rows while loading; an empty home with a message and the way into the A–Z grids; a server-unreachable screen with automatic retry and a Retry button; a row error with Retry; a search with no results; a playback failure message.
  7. Show a Now playing entry on the rail while music plays.
- **Patterns to follow:** `ui/DESIGN.md` for type roles, spacing and colour; Qt's `KeyNavigation` and focus scopes.
- **Test scenarios:**
  - Covers R7. Back from a detail screen restores the grid item that had focus and its scroll position.
  - Exactly one item reports `activeFocus` after every navigation step.
  - Pressing a panel's button twice closes it, and choosing an option closes it.
  - Covers R4. From the grid, Left, Down to "M" and OK focus the first item starting with M, with arrows and OK only.
  - Every focusable component shows the focus indicator when focused.
  - Each list state renders: loading, empty home, server unreachable, row error, no search results, playback failure.
  - The on-screen keyboard types "abba" with arrows and OK only.
- **Verification:** Qt Quick Tests pass offscreen.

### Phase C: Screens

### U16. Music home, grids, details and search

- **Goal:** A member explores the music library and searches from the remote.
- **Requirements:** R8, R9, R11; AE1; F2; KTD11.
- **Dependencies:** U7, U11, U15.
- **Files:** `ui/qt/qml/screens/` (Music home, album, artist and playlist grids and details, Search), `ui/qt/src/core/` (catalog and search models), `ui/qt/api-routes.json`, `ui/qt/tests/`.
- **Approach:** Build the four rows of KTD11, the A–Z grids from the catalog index routes, the detail screens, and Search across music, movies and series.
- **Test scenarios:**
  - Covers AE1. With no mixes, the Music home shows exactly the four rows and calls no recommendation route.
  - An empty row is hidden.
  - Search for "abba" lists albums, artists and songs, and OK on a result opens its detail.
  - Play on a playlist detail starts the playlist and opens now playing.
- **Verification:** QML and model tests pass; a preview server with the fixture library shows all rows.

### U17. Music engine

- **Goal:** Music plays gapless, with normalisation, the equalizer and crossfade from the member's settings, and bit-perfect when they are off.
- **Requirements:** R13, R14, R15; AE2; KTD21, KTD22.
- **Dependencies:** U9, U13.
- **Files:** `ui/qt/src/playback/` (music queue, equalizer chain builder, loudness cache, crossfade, output mode), `ui/qt/tests/playback/`, linkage to `packages/baander-audio-core`.
- **Patterns to follow:** the Audio Core build rules in `docs/solutions/best-practices/codec-output-that-must-be-identical-everywhere-needs-exact-arithmetic-and-ordered-sums.md` (`-ffp-contract=off`, no associative-math flags, a pinned compiler) when linking it.
- **Approach:**
  1. Queue tracks into mpv's playlist with prefetch.
  2. Build the lavfi chain from the equalizer payload and normalisation gain.
  3. Measure each upcoming track's loudness in a worker thread and cache it on the box.
  4. Run crossfade with a second handle.
  5. Switch to exclusive output when all processing is off.
- **Execution note:** Spike first: the gap of a live `af-command` change, and PipeWire exclusive mode at 44.1 and 96 kHz on the owner's desktop.
- **Test scenarios:**
  - Covers AE2. With the equalizer on, the indicator shows processed output; with everything off and matching formats, it shows bit-perfect.
  - Two gapless tracks join with no inserted silence in mpv's output.
  - A 10-band preset produces the lavfi filter string whose frequency response matches the web's biquads within 0.1 dB.
  - A track measured at −8 LUFS with a −14 LUFS target gets −6 dB of gain, and its peaks stay below 0 dBFS.
  - Crossfade of 5 s starts the next track 5 s before the end, with both volumes ramping.
  - An unmeasured track plays at 0 dB gain until its measurement finishes.
- **Verification:** Engine tests pass with mpv's null audio output; the bit-perfect box step runs in U26.

### U18. Now playing

- **Goal:** The now-playing screen shows the track, queue and lyrics and controls playback from the remote.
- **Requirements:** R12, R15.
- **Dependencies:** U16, U17.
- **Files:** `ui/qt/qml/screens/` (now playing, queue, lyrics), `ui/qt/src/core/` (lyrics model), `ui/qt/tests/`.
- **Approach:** Show artwork, title and progress; the queue as a focusable list; synced lyrics following the position when `syncedLyrics` exists, plain lyrics otherwise; and the bit-perfect indicator. Back returns to the previous screen and the music keeps playing; the rail's Now playing entry opens the screen again.
- **Test scenarios:**
  - Synced lyrics highlight the line for the current position.
  - OK on a queue entry plays it.
  - Play/pause on the remote toggles playback from any part of the screen.
  - After Back from now playing, the music keeps playing and the rail's Now playing entry opens the screen with the queue intact.
- **Verification:** QML tests pass offscreen.

### U19. Movies and TV homes, grids and details

- **Goal:** Members find movies and episodes from Continue Watching, Up Next, the grids and the detail screens.
- **Requirements:** R8, R16, R17.
- **Dependencies:** U11, U15.
- **Files:** `ui/qt/qml/screens/` (Movies and TV homes, grids, movie and series details), `ui/qt/src/core/` (viewing models), `ui/qt/tests/`.
- **Approach:** Lead the homes with `/api/user/continue-watching` and `/api/user/up-next`, then grids; details show artwork, cast, seasons and episodes with Resume and Start Over.
- **Test scenarios:**
  - A resumable movie shows Resume with its position and Start Over.
  - A series detail opens on the season of the member's next episode.
  - An empty Continue Watching row is hidden.
- **Verification:** QML and model tests pass; the preview fixture library shows both homes.

### U20. Video player screen and series choices

- **Goal:** The player's chrome, track panels, Skip Intro and Up Next countdown work, and track changes save the series choices.
- **Requirements:** R4, R18, R19, R22, R23; AE3; F3.
- **Dependencies:** U3, U13, U19.
- **Files:** `ui/qt/qml/screens/` (player chrome, track panel, info line, countdown), `ui/qt/src/playback/` (intro segments, credits, series choices), `ui/qt/tests/`.
- **Approach:**
  1. Read intro segments and the episode's up-next data.
  2. Offer Skip Intro, or skip on its own when `video.auto_skip_intro` is on.
  3. Start the countdown at `creditsStartSeconds`.
  4. Resolve the series audio and subtitle choices at start.
  5. On a track change, save the choice for the starter before the countdown starts the next episode, which resolves the choice.
  6. Drive the player from the remote, with keys arriving through mpv's `input.conf` forwarding (KTD19): with the chrome hidden, Left and Right seek by a step and OK or another arrow shows the chrome; with the chrome shown, arrows move focus across the controls; the first Back hides the chrome and the second leaves the player; Skip Intro and the countdown take focus when they appear.
- **Patterns to follow:** `ui/web/src/features/catalog/hooks/useBaanderPlayer.ts:428-453` for applying `effectiveTrackKey`; `episode-countdown.ts` for the countdown.
- **Test scenarios:**
  - Covers AE3. A saved English SDH choice with no matching track plays the substitute, and the saved choice stays English SDH.
  - Covers AE3. Picking Danish during an episode makes the next episode start with Danish.
  - A version conflict on save reloads the choice and retries once.
  - The countdown never starts in an episode without known credits.
  - With the chrome hidden, Right seeks forward a step and OK shows the chrome.
  - The first Back hides the chrome, and the second leaves the player.
  - Skip Intro takes focus when it appears, and OK on it skips the intro.
  - The info line shows the dynamic range, the decoder, the refresh rate and dropped frames from mpv.
- **Verification:** QML and playback tests pass offscreen.

### U21. Disc menus

- **Goal:** Disc backups play with their menus on the TV.
- **Requirements:** R21; KTD25.
- **Dependencies:** U12, U20.
- **Files:** `ui/qt/src/playback/` (disc menu client), `ui/qt/qml/screens/` (menu overlay), `ui/qt/tests/`.
- **Approach:** Create a menu session, draw its overlay revisions above mpv, send arrows and OK as menu input, and follow presentations over `disc_menu.watch`.
- **Test scenarios:**
  - A new overlay revision replaces the drawn image.
  - Arrow keys go to the menu's input route while a menu is shown, and to the player otherwise.
  - Choosing a title starts its presentation.
- **Verification:** Tests pass against a recorded menu session; a disc backup from the fixture library shows its menu on the desktop.

### Phase D: Household

### U22. Picker, PIN and member switch

- **Goal:** Members pick themselves on the picker, optionally behind a PIN, and a switch stops and releases what plays.
- **Requirements:** R25, R26, R33, R36, R39; AE4; KTD8; Assumption "Picker on screen".
- **Dependencies:** U11, U12.
- **Files:** `ui/qt/qml/screens/` (picker, PIN entry, member settings), `ui/qt/src/core/` (PIN store, active member), `ui/qt/tests/`.
- **Approach:**
  1. Show members with avatars, "Add member" and "approve again" marks.
  2. Keep each PIN as an Argon2id hash from OpenSSL, which the file key store already links; five wrong PINs lock that entry for a minute.
  3. Let the member who set a PIN clear it after approving from their phone again.
  4. On a switch, stop playback and release through U12.
  5. Show the key storage of R33 in the box settings.
- **Test scenarios:**
  - Covers AE4. Picking B asks for B's PIN; picking C with no PIN takes one press.
  - Five wrong PINs lock B's entry for 60 s.
  - Switching from A to B while A's album plays stops it, and A's session shows nothing playing on the box.
  - A member marked for approval again opens the sign-in screen when picked.
- **Verification:** QML and core tests pass offscreen.

### U23. Watching together

- **Goal:** Several members watch a movie or series together, each credited, under the starter's library and choices.
- **Requirements:** R27, R28, R37, R38; AE5, AE9; KTD10, KTD12.
- **Dependencies:** U6, U20, U22.
- **Files:** `ui/qt/src/core/` (group state, per-member reports, credits reports), `ui/qt/qml/screens/` (group picker, credit warning), `ui/qt/tests/`.
- **Approach:**
  1. Offer a Watch together action on the picker. It turns entries into toggles; Start confirms and asks the PIN of each selected member who has one; Back leaves the mode without a group. The first member toggled is the starter, per R37.
  2. Check each member's access to the title before Play and name the members who get no credit.
  3. Send a progress report per credited member and a credits report per non-starter at the countdown.
  4. Keep music out of the group.
  5. When a group member's send makes them the starter, stop and release the previous starter's session as on a member switch (KTD8), and keep that member in the group.
- **Test scenarios:**
  - Covers AE5. Two members finish an episode: both get a credits or advance effect, and both Up Next rows advance.
  - Covers AE9. A title only A can see names B before Play and sends no report for B.
  - Watch together with A and B toggled asks for B's PIN on Start, and the group starts with A as starter.
  - Back in Watch together mode leaves the picker with no group.
  - After B's group send, A's session shows nothing playing on the box, and A stays in the group.
  - The starter cannot leave the group while something plays.
  - An autoplayed next episode keeps the starter.
  - Starting an album while a group is picked credits only the member who started it.
- **Verification:** Tests pass against a preview server with two fixture members.

### U24. Sends and the TV prompt

- **Goal:** Sends from phones play at once or ask at the TV, and every outcome reaches the sender.
- **Requirements:** R30, R31, R32, R40; AE6, AE7, AE8; F4; KTD7, KTD8; Assumptions "Prompt timeout", "Accepted send that fails", "Picker on screen" and "CEC wake".
- **Dependencies:** U12, U22.
- **Files:** `ui/qt/src/core/` (send arbitration), `ui/qt/qml/screens/` (prompt), `ui/qt/tests/`.
- **Approach:** Implement the send state machine of the High-Level Technical Design, the PIN rule of R40 (also for a send onto the idle picker), and the CEC wake. While the prompt shows, the overlay takes Exclusive keyboard mode, during playback too, and restores the previous mode afterwards. Decline holds default focus, the prompt names the sender, and its 30 s countdown is visible.
- **Execution note:** Drive each edge as a drill that waits on server state, not on ticks: decline, timeout, busy, prepare failure after accept, group send, power loss.
- **Test scenarios:**
  - Covers AE6. B's send to A's box asks; on decline A keeps playing and B's phone shows the decline.
  - Covers AE7. During a group of A and B, B's movie plays at once and counts for both; C's accepted send ends the group and switches to C.
  - A second send during an open prompt is refused as busy.
  - No answer in 30 s declines.
  - A failed prepare after accept shows the failure and offers A's resume.
  - Accepting C's send opens the player, and leaving it for the rail asks for C's PIN.
  - A send onto the idle boot picker from a member without a PIN plays and makes the sender active; from a member with a PIN it opens the player, and Back asks for the PIN.
  - A prompt shown during video playback is answered with OK and Back from the remote.
- **Verification:** Drills pass against a preview server with the web app as sender.

### Phase E: Box

### U25. Box session and package

- **Goal:** The box boots straight into Bånder as one app and installs from one RPM.
- **Requirements:** R1, R3; KTD16, KTD17; Assumption "Server address".
- **Dependencies:** U9, U13, U14.
- **Files:** `ui/qt/packaging/` (RPM spec, Wayland session file, SDDM autologin drop-in, the box configuration file, systemd and udev files, desktop file and icon), the CI job from U8.
- **Approach:**
  1. Build the RPM in the Tumbleweed container with the shared FFmpeg and libmpv from the exported media prefix under the package's library directory.
  2. Install a session that runs `kwin_wayland` with the client and exits with it.
  3. Create the `baander` user, add it to the `tss` group (Tumbleweed's `/dev/tpmrm0` is `root:tss`, mode `0660`), and install the session and the SDDM autologin drop-in.
  4. Install the box configuration file whose server base URL the owner sets at install.
  5. Restart the client on a crash through the session.
- **Execution note:** Mostly packaging; prove it with an install and boot in a Tumbleweed VM, then on the box.
- **Test scenarios:**
  - The RPM installs on a clean Tumbleweed VM and the session starts the client full screen with no panel.
  - The process and window carry the `app.baander` identity.
  - Killing the client restarts it.
  - With an emulated TPM, the `baander` user opens `/dev/tpmrm0`, and the udev rule lets it open `/dev/cec0`.
  - Box step: a cold boot reaches the picker with no desktop visible.
- **Verification:** The VM boot passes in a recorded run; the box step runs in U26.

### U26. Box qualification

- **Goal:** One command on the box shows whether it meets R2 and the platform assumptions, and the owner can read the result on the TV.
- **Requirements:** R2, R15, R20, R33; Success Criteria.
- **Dependencies:** U25.
- **Files:** `ui/qt/tools/qualify/`, a new page under `docs-book/part-1-operator-guide/` for the TV box (setup, server address, adapter, arrival check, qualification, recovery), `ROADMAP.md` (narrow the native client item).
- **Approach:** Run each check and show a pass, fail or skip line on the TV:
  - HDR10 output at cold boot, after resume, and after a refresh-rate switch to 23.976 Hz and back to 60 Hz.
  - HEVC 10-bit and AV1 hardware decoding with dropped frames over 60 s.
  - Passthrough of AC-3, E-AC-3, DTS-HD and TrueHD.
  - Bit-perfect at 44.1 and 96 kHz.
  - CEC keys and wake.
  - Gamepad.
  - TPM presence, access as the `baander` user, and the time to sign 40 proofs, through the app's own key-store probe.
  - Kiosk boot.
- **Test scenarios:**
  - On the owner's desktop the tool reports CEC and TPM as skipped when absent, and every other check runs.
  - A failed HDR check names the KWin output state it saw.
- **Verification:** The owner runs it on the box with the TV and receiver attached, and every R2 check passes; the result and its date go into the commit that lands this unit.


### U27. Playback controls and settings

- **Goal:** Remote/web volume and queue commands drive the real player and queue, and the box settings UI controls refresh-rate matching, shows the key storage and server address.
- **Requirements:** R6, R14, R34; KTD8, KTD20.
- **Dependencies:** U12, U13, U17, U20, U22, U24.
- **Files:** `ui/qt/src/app/playback_adapter.*`, `app_controller.*`, `ui/qt/src/playback/`, `ui/qt/src/core/`, `ui/qt/qml/screens/`, tests.
- **Approach:**
  1. Map endpoint `volume` and `queue` commands onto the active engine/mpv and `PlaybackQueue`, report actual volume in observations and keep queue edits consistent across playback.
  2. Add a box settings screen/model reachable from the 10-foot shell showing refresh-rate matching (persisted atomically to the box config and applied live), key storage backend/status and server URL.
  3. Add remote-accessible volume control in Now Playing/Player.
- **Test scenarios:**
  - A volume command changes engine/mpv output and observations report the chosen value; queue commands add/move/remove/jump entries consistently.
  - Toggling refresh-rate matching persists to the config file and stops/starts engine mode switching live.
  - Box settings shows key backend/server address and navigates by remote; Now Playing/Player volume control changes the player volume.

### U28. Sidecar subtitles and disc presentation playback

- **Goal:** Sidecar subtitles delivered by the server render during playback, and disc-title presentation videos play with loop/skip/menu handoff.
- **Requirements:** R18, R19, R21; KTD25.
- **Dependencies:** U20, U21.
- **Files:** `ui/qt/src/playback/` (`video_playback_engine`, `disc_menu_client`), `ui/qt/qml/screens/`, tests.
- **Approach:**
  1. Read the server's `subtitleDelivery`/sidecar contract and load signed sidecar subtitle files into mpv with the right track selection/cleanup while preserving embedded stream and series choices.
  2. Feed downloaded disc presentation videos into mpv, honouring loop/mode/can-skip and returning to menu/title as the presentation ends or the user skips.
- **Test scenarios:**
  - A delivery with sidecar subtitle files adds/replaces the external subtitle tracks, cleans old ones up and falls back cleanly on a sidecar failure.
  - A disc presentation plays through mpv, loops or advances, skips on OK when allowed and returns to the menu on end/Back.

---

## Verification Contract

| Scope | Command or check | Applies to |
|---|---|---|
| PHP unit, functional, backend | `make test SUITE=unit`, `make test SUITE=functional`, `make test SUITE=backend` | U1 to U7 |
| Static gates on changed PHP | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` and `composer check:imports` | U1 to U7 |
| PostgreSQL integration | the Integration suite for the new tests, on the CI image | U3, U5, U6, U7 |
| OpenAPI and generated client | `composer openapi`, then `yarn generate:check` in `ui/web` | U2 to U7 |
| Web | `yarn typecheck`, `yarn lint` and `yarn test` in `ui/web` | U1, U2, U5 |
| Design tokens | `yarn build:check` and `yarn test` in `ui/design-tokens` | U8 |
| Client build and tests | `cmake --build` and `ctest` in `ui/qt` with `QT_QPA_PLATFORM=offscreen`, in the client CI job | U8 to U25 |
| Route manifest | the `ui/qt/api-routes.json` check against `openapi.json` | U8 onward |
| Media prefix check | the CI step that inspects the exported `docker/ffmpeg` FFmpeg and our libmpv build | U9, U25 |
| Preview integration | client integration tests against `make preview-url`, passed as an explicit base URL | U10 to U12, U16, U22 to U24 |
| Desktop HDR | the owner's HDR monitor on Plasma Wayland | U9, U13 |
| Box arrival | on the day the box arrives: install Tumbleweed with Plasma on Wayland, turn HDR on with `kscreen-doctor`, and play the prototype's HDR10 HEVC 10-bit clip and an AV1 clip in standalone mpv 0.42 (`gpu-next`, Vulkan, `target-colorspace-hint`) at cold boot and after resume; record the TV's HDR state, hardware decoding and dropped frames | the HDR stop condition; no unit |
| Box | `ui/qt/tools/qualify` on the box, read by the owner on the TV | U13, U14, U17, U25, U26 |

After each push, the session that pushed reports the full CI run on both remotes as started and checks it at the next checkpoint, as `AGENTS.md` requires.

---

## Definition of Done

- Every unit's test scenarios exist and pass at the tier its Verification line names.
- Phase A's server changes pass their suites and static gates, with `openapi.json` and the generated client regenerated and clean.
- The client CI job is green, the route manifest and media prefix checks pass, and `CheckSelection` assigns `ui/qt/**` to the client job alone.
- AE1 to AE10 each have a passing test that names them.
- The box passes `ui/qt/tools/qualify` for R2, and the owner has confirmed HDR, passthrough and the TV remote on screen.
- `CONCEPTS.md` carries the TV device client, the `tv` destination kind and the updated series audio choice entry.
- `ROADMAP.md` no longer lists what this plan delivered and narrows what remains, such as automatic updates.
- No code from abandoned spikes or approaches remains in the diff.
- Full 10-foot client scope (2026-12-19 revision: U14, U25-U28 and own `docker/ffmpeg` export) is implemented and verified as far as hardware permits; hardware-only box steps are documented as pending until the box/adapter arrive.
- The commit that lands the last unit removes this plan, per `AGENTS.md` "Workflow".
