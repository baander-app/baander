---
title: Qt Desktop Parity with the Electron Client - Plan
type: feat
date: 2026-12-22
topic: qt-desktop-parity
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Qt Desktop Parity with the Electron Client - Plan

## Goal Capsule

- **Objective:** a person who moves from the Electron desktop app to the Qt desktop client can still do everything they did before, including watching downloaded titles without a server.
- **Means:** native services behind small C++ interfaces (KTD1 to KTD6), with the existing QML screens extended on top of them. Server contracts stay as they are.
- **Product authority:** the owner's request of 2026-12-22: features were added to the desktop client that the Qt client lacks, and the Qt client must not miss any.
- **Authority:** AGENTS.md and the rules it names, then the Product Contract, then the Key Technical Decisions.
- **Stop conditions:**
  - A unit needs a change to an API answer, a socket message or an OAuth scope: record it under Open Questions and skip that part.
  - A change would remove or narrow a capability of TV mode, which shares `ui/qt/src/core` and `ui/qt/src/playback`.
  - Media libraries and disc backups are the user's data: mount them read-only.
- **Execution profile:** no pull requests. Each unit lands on `master` as a verified commit and is pushed to `origin` and `baander-github`.
- **Who finishes:** `ce-work` implements. `ce-simplify-code` runs after each phase and `ce-code-review` before the feature is declared complete.

---

## Product Contract

### Summary

The Electron app hosts the web app and adds a desktop runtime. The Qt client's desktop mode was built to match the web app before offline downloads landed, and a source comparison at `212cce1cf` found further gaps and defects. This plan closes them.

### Problem Frame

Four source reviews compared every web feature and the Electron main process with `ui/qt/qml/desktop` and `ui/qt/src`. The Qt client lacks whole features (offline downloads, live updates, playing on another device, following a party, operating system media controls). It also has defects in features that look present: playing a disc's film opens its menu, a play count is recorded only for the first track of a queue, and tracks that need transcoding fail.

### Requirements

**Playback that looks present but is wrong**

- R1. Play, Resume and Start Over on a disc title start the film; the disc menu has its own control, and a playing title can return to it. Mouse, keys and the Blu-ray pop-up menu work in disc menus.
- R2. Progress is recorded against the episode, movie or extra that was played, whatever the series length.
- R3. Retry after a failure continues the current title at the position where it failed. A failed track-choice save or subtitle load leaves the video playing.
- R4. Music that needs transcoding plays. Every started track is recorded as played. Play works after a queue ends or a track fails.
- R5. A dropped connection during music shows its state and recovers at the same position.
- R6. Shuffle, repeat, volume, mute, crossfade and the queue behave as in the web app and survive a restart.
- R7. Every failed action a person starts shows a message.

**Offline downloads**

- R8. A member downloads a movie, episode, extra or disc title from its menu or page, with the choices, estimate and reasons the web dialog shows, or in one action with the device's default preset.
- R9. Transfers resume, are verified by SHA-256, pause on low disk space, and can be paused, resumed, deleted and shown in the file manager.
- R10. A member saves, renames, deletes and defaults presets for the device.
- R11. The downloads page shows sizes, total, free space and the folder, and lets the person change the folder.
- R12. A finished download plays with no server, signed out included, with its audio tracks, subtitles and chapters. A start with no reachable server opens the downloads page.
- R13. Offline progress reaches the server when its account is signed in again, and is not sent for another account.
- R14. An administrator sees and discards members' downloads.

**Live, devices and parties**

- R15. Pages update by themselves for the same data families as the web app, and a long outage is announced.
- R16. A person sends playback to another device, controls it, returns it, and can use the Qt client as a destination. Interrupted local playback can be recovered after a restart.
- R17. A party plays in the Qt client in sync, and party entry, invitation, switching, ready check, host confirmations, requests, notices and recap match the web app.

**Desktop integration**

- R18. The operating system's media panel and media keys control music, radio, video and party playback, with title, artist, artwork and position.
- R19. A tray icon, playback and application menus, a single running instance, `baander://` activation and display sleep inhibition during video work as in Electron.
- R20. Server setup finds servers on the local network, and a setting turns hardware decoding off.

**Shell, catalog, equalizer, settings and administration**

- R21. The keyboard shortcuts, quick search, queue editing, context panel, sidebar recents and radio player of the web shell exist.
- R22. An administrator edits song, album and artist metadata, artwork and field locks, matches with MusicBrainz, searches lyrics and merges duplicates from the catalog.
- R23. The video player offers chapters, timeline previews, the buffered range, subtitle and audio timing, subtitle appearance, waiting messages, the resume notice and the web player's keys.
- R24. The equalizer is heard while it is edited, its graph can be dragged, profiles import and export as files, outputs can be chosen with their assigned profile, and analysis shows the real signal.
- R25. Settings and account surfaces cover companion pairing, listing and deleting passkeys, the email verification gate, preference conflicts, device rename conflicts and logout delivery.
- R26. The admin area has the remaining web controls listed in U21.
- R27. Music pages browse, sort, remember views and play as in the web app (U16), and artist Shuffle shuffles.
- R28. Movie, TV and search pages match the web app, including playing songs from search, paging, restored scroll position, version details and the metadata providers' required attribution.

### Acceptance Examples

- AE1. **Covers R1.** Given a DVD with a menu and a saved position of 40:00, when the member presses Resume, then the film plays from 40:00; pressing Disc menu then opens the menu.
- AE2. **Covers R2.** Given a series with 180 episodes, when the member plays episode 150, then the progress report names that episode's ID.
- AE3. **Covers R4.** Given a queue of three tracks played to the end, then three plays are recorded, and pressing play restarts the last track.
- AE4. **Covers R9.** Given a transfer stopped at 40%, when it resumes and the file's ETag is unchanged, then only the remainder is requested. When the ETag changed, the file starts again.
- AE5. **Covers R12, R13.** Given two finished downloads and no network, when the app starts signed out, then the downloads page opens and both play. When that member signs in again, one progress report per title is sent with the time it was observed.
- AE6. **Covers R17.** Given a watch party with a member in a browser and one in Qt, when the browser member seeks, then the Qt client follows and stays present past 60 s.

### Scope Boundaries

**Not gaps, because the Electron app lacks them too**

- Passkey sign-in, registration and step-up with a passkey: `webauthn-utils.ts` reports no support in Electron. The Qt client keeps its note.
- AirPlay needs Safari. Google Cast's web sender cannot renew from Electron's `file://` page. Chromecast and DLNA renderers appear through the companion as ordinary destinations (R16, R25).
- Preference history and the create-artist dialog: no web page mounts them.
- The mediator debug panel is an internal tool of the web app. The browser equalizer recovery prompt migrates browser-local settings that Qt never had.
- Electron's reload, developer tools, page zoom and File > Open items act on the web page; no renderer code consumes File > Open or a deep link's contents.

**Considered and not built**

- The metadata editor for non-administrators: the web app shows it to everyone, but the server requires `ROLE_ADMIN`. Qt shows it to administrators only.
- Importing Electron's download manifest: files stay on disk as plain MP4 files, and there are no installations to migrate.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Downloads are a C++ library, `ui/qt/src/downloads`, free of QML.** It holds the manifest, the transfer engine and the offline progress queue, mirroring `ui/electron/src/main/services/downloads`. A thin QObject in `ui/qt/src/desktop` exposes it. The installation's device ID is a persistent UUID in `ui/qt/src/core`, shared by download registration and the playback endpoint. State is one JSON file written with `core::writePrivateFile` (atomic, mode 0600) because it holds transfer capabilities, scoped by server origin and user ID. The transfer URL is a capability, so transfers send neither a token nor a DPoP proof, never leave the account's origin and follow no redirect.
- KTD2. **mpv reads tracks and chapters of a finished file.** Electron parses MP4 because Chromium cannot list them. The Qt client plays the local file through the engine and takes audio, subtitle and chapter lists from mpv, so the manifest stores none.
- KTD3. **Offline playback is a separate path of the video engine.** It loads a local file without delivery negotiation, heartbeats or the server's progress route, and reports progress to the offline queue. It works with no API client.
- KTD4. **Desktop mode owns one live session on the signed-in API client.** `LiveSocket` is reused. A `DesktopLive` object subscribes to families, runs recovery after a reconnect, and gives QML one `changed(families)` signal. The server names families only, so a page reloads the data it shows from them; no page opens a socket. The UI mode decides which account the shared engines use: in desktop mode the engines, disc menu client and lyrics model use the signed-in desktop client, even when a TV member is active, and in TV mode the active member. A mode switch stops playback and rebinds them.
- KTD5. **The destination and party clients live in `ui/qt/src/core` and drive the existing engines.** `PlaybackEndpointClient` is generalised to a plain `ApiClient`; the member-specific `SendArbitrator` stays in TV mode. One authority at a time owns the engines: local, remote destination or party.
- KTD6. **Operating system media controls sit behind one interface with a backend per platform:** MPRIS over Qt D-Bus on Linux, `SystemMediaTransportControls` on Windows, `MPNowPlayingInfoCenter` on macOS. The tray uses `QSystemTrayIcon`, which requires `QApplication`. Windows and macOS backends compile only on those systems, which no current check builds; the commit says so.
- KTD7. **Analysis taps the decoded signal through an mpv audio filter** whose metadata the engine reads; the meter code in `baander-audio-core` supplies loudness. If the exported libmpv lacks the filters, U19 records that and keeps today's labelled visualizer.
- KTD8. **The local queue is stored on the device,** as the web app does, scoped by account. Server-held playback is recovered through the destination client (U9).
- KTD9. **Shared QML helpers come first.** U3 adds one toast path, one UUID helper and one movie and episode menu, which later units use instead of adding their own.

### High-Level Technical Design

```mermaid
flowchart LR
  subgraph QML[Desktop QML]
    Pages; Player[Player bar and video overlay]; DlPage[Downloads page]
  end
  subgraph Desktop[src/desktop]
    Auth[DesktopAuthController]; Live[DesktopLive]; DlObj[DesktopDownloads]
  end
  subgraph Services
    Dl[src/downloads]; Dest[Destination client]; Party[Party client]; Os[OS media controls]
  end
  Engines[Music and video engines]
  Auth --> Live --> Pages
  Live --> Dest & Party
  DlPage --> DlObj --> Dl
  Dl -- local file --> Engines
  Engines -- offline progress --> Dl
  Player --> Engines
  Dest & Party --> Engines
  Os <--> Engines
```

### Assumptions

- The check image `baander-qt-check:desktop2` exists on the lead's machine only. It has the packages CI installs. A unit that adds a Qt module updates `.github/workflows/ci.yaml`, `qt-release.yaml` and the RPM specification too.
- A disc title's extra has a server ID the client can name, as the web app's `DiscMenuOverlay` does.

### Sequencing

Phase 1 (U1 to U3) fixes defects and adds the shared helpers. Phase 2 (U4 to U7) delivers offline downloads. Phase 3 (U8 to U11) adds live updates, destinations and parties. Phase 4 (U12, U13) is desktop integration. Phase 5 (U14 to U21) covers the remaining surfaces and can run in parallel where files do not overlap. U22 closes the plan. U1 to U10 and U12 to U21 have landed. U24 starts after phase 2 of the [client core plan](2026-12-22-2250-feat-shared-client-core-plan.md) and U11 after that plan's U25, so that neither is written twice. The lead owns `AppController`, `main.cpp`, `api-routes.json` and the CMake lists while units run in parallel.

---

## Implementation Units

| Unit | Title | Main files | Depends on |
|---|---|---|---|
| U1 | Video playback correctness | `src/app/app_controller.*`, `src/playback/video_*`, player QML | none |
| U2 | Music engine correctness | `src/playback/music_*`, `media_delivery.cpp`, `src/core/{api_client,playback_queue}.*` | U1 |
| U3 | Shared helpers and small defects | `qml/desktop/shell`, `DesktopPartyActions.qml` | none |
| U4 | Download service | `src/downloads` | none |
| U5 | Download page, dialog, presets and actions | `qml/desktop/screens/downloads` | U3, U4 |
| U6 | Offline player, start-up and progress replay | `src/playback`, `src/desktop`, downloads QML | U1, U4, U5 |
| U7 | Admin downloads tab | `screens/admin/ops` | none |
| U8 | Desktop live updates | `src/desktop/desktop_live.*`, page QML | none |
| U9 | Playback destinations | `src/core`, player bar | U1, U2, U4, U8 |
| U10 | Party playback | `src/core`, `src/playback` | U8, U9 |
| U11 | Party entry and session surfaces | `screens/party` | U3, U8, U10 |
| U12 | Media controls, tray, menus, single instance | `src/platform`, `src/app` | U1, U2, U10 |
| U13 | Discovery and hardware decoding setting | `src/desktop`, settings QML | none |
| U14 | Shortcuts, quick search, queue and context panel | `qml/desktop/shell` | U2 |
| U15 | Metadata editing, lyrics search, duplicates | `screens`, `shell/DesktopContextPanel.qml` | U3, U14 |
| U16 | Music browsing and radio | `screens/music` | U3, U15 |
| U17 | Video player controls | player QML, `src/playback` | U1 |
| U18 | Movie, TV and search pages | `screens/movies`, `screens/tv`, `SearchPage.qml` | U1, U3 |
| U19 | Equalizer, outputs and analysis | `screens/equalizer`, `music_engine.*` | U2 |
| U20 | Settings, account and notifications | `screens/settings`, `qml/desktop/auth` | U8 |
| U21 | Remaining admin controls | `screens/admin` | U8, U15 |
| U22 | Documentation and close-out | `ui/qt/README.md`, `ROADMAP.md`, `STRATEGY.md` | all |
| U24 | Film player inside the window | `src/playback`, `src/app`, player QML | U17 |

Paths below are relative to `ui/qt` unless they start with another top-level directory. Tests go under `tests/<area>` for C++ and `tests/qml` for QML.

### U1. Video playback correctness

**Goal:** starting, failing, retrying and returning to a disc menu act on the right title, position and account.

**Requirements:** R1, R2, R3. AE1, AE2.

**Dependencies:** none.

**Files:** `src/app/app_controller.{h,cpp}`, `src/playback/video_player_session.cpp`, `src/playback/video_playback_engine.cpp`, `src/playback/disc_menu_client.cpp`, `qml/desktop/screens/player/DesktopVideoPlayerOverlay.qml`, `qml/desktop/screens/player/DesktopDiscMenuOverlay.qml`, `qml/desktop/screens/movies/MovieDetailPage.qml`, the two TV detail pages, `tests/app`, `tests/playback`, `tests/qml`.

**Approach:**
1. Play a title directly from every play action; open a disc menu only through its own invokable. TV mode keeps its present behaviour.
2. Pass episode ID and title from QML instead of searching the first 100 episodes.
3. Update the retry request with the current title and last position, also after autoplay.
4. Separate player errors that end playback from messages shown beside it.
5. Bind the engines to the account of the current mode (KTD4).
6. Add the return-to-menu button, pointer selection and the pop-up menu control. On a menu failure, offer to play the film.

**Test scenarios:**
- Resume at 2400 s on a video with a disc menu loads the film at 2400 s; the menu action opens the menu.
- An episode absent from the loaded list is reported under the ID the page passed.
- An error at 900 s then Retry loads at 900 s; after autoplay, Retry loads the second episode.
- With an active TV member and another account signed in on the desktop, desktop mode sends delivery and progress requests as the desktop account, and TV mode as the member.
- A failed sidecar subtitle leaves the state playing and shows a message.
- A click on a menu button sends the pointer position in the menu's coordinates.

**Verification:** the scenarios pass, and TV-mode player tests are unchanged.

### U2. Music engine correctness

**Goal:** all library formats play, plays are recorded, and queue state persists.

**Requirements:** R4, R5, R6. AE3.

**Dependencies:** U1.

**Files:** `src/playback/music_engine.{h,cpp}`, `src/playback/media_delivery.cpp`, `src/core/api_client.*`, `src/playback/media_backend.*`, `src/playback/mpv_player.*`, `src/playback/music_preferences.cpp`, `src/core/playback_queue.*`, `qml/desktop/shell/DesktopPlaybackState.qml`, `qml/desktop/shell/DesktopNowPlayingBar.qml`, `qml/desktop/screens/music/MusicPlayer.qml`, `tests/playback`, `tests/core`.

**Approach:**
1. Play an encoded delivery from `/api/stream/track?id=&format=`. The route has no signed form and needs the token and a fresh DPoP proof on every request, so add a streaming GET to `ApiClient` and feed its bytes to mpv through a libmpv stream callback. mpv never receives the server's address. A running encode has no byte ranges, so a reconnect requests the track again and skips to the held position. The loudness worker opens URLs itself and skips encoded tracks. Offer the codecs and containers mpv decodes.
2. Record each started track from the engine and remove the list-level post.
3. Make play restart the current track when the engine is idle or in error.
4. Retry a network failure with backoff for up to 120 s at the held position, and expose the recovery state.
5. Implement the shuffle bag, repeat off, all and one, and restart-after-3-s for Previous, following `player-queue-navigation.ts`.
6. Apply and save volume, mute, shuffle, repeat and crossfade; keep the queue per KTD8.

**Test scenarios:**
- An encoded answer streams the negotiated format through the authenticated client, with a new proof for each request.
- Three tracks with auto-advance give three play records; a seek gives none.
- Play after the queue ends restarts the last track.
- A failure at 60 s reconnects at 60 s; after 120 s without success the error shows.
- Shuffle plays each track once before repeating; repeat one repeats.
- Previous at 5 s restarts the track, at 1 s goes back.
- A new engine with the same account restores queue, index and volume; another account does not.

**Verification:** the scenarios pass, and TV music tests still pass.

### U3. Shared helpers and small defects

**Goal:** failures become visible and three broken controls work.

**Requirements:** R7, R17, R27, R28.

**Dependencies:** none.

**Files:** `qml/desktop/components/DesktopText.qml`, `qml/desktop/shell/DesktopShell.qml`, `qml/desktop/shell/DesktopToastOverlay.qml`, `qml/desktop/screens/DesktopItemContextMenu.qml`, `DesktopPartyActions.qml`, a shared movie and episode menu extracted from `DesktopMovieCard.qml`, `music/MusicArtistDetailPage.qml`, `movies/MoviesCollectionsPage.qml`, `tests/qml`.

**Approach:** KTD9. Send a UUID as the party `requestId` and let guests add. Shuffle an artist on the first press. Set `DesktopText` to plain text, with an explicit override only for the client's own markup. Scroll to franchises when the route asks for them.

**Test scenarios:**
- A failed favourite, playlist or party request shows one toast with the server's message.
- The party queue request carries a valid UUID.
- Artist Shuffle with no cached songs starts a shuffled queue.
- A server-supplied name containing an `<img>` tag shows literally and causes no request.

**Verification:** the scenarios pass.

### U4. Download service

**Goal:** the client stores verified files and keeps their state across restarts.

**Requirements:** R9, R11, R13. AE4.

**Dependencies:** none.

**Files:** new `src/downloads/{download_manifest,transfer_engine,offline_progress_queue,download_paths}.{h,cpp}`, `src/core/device_identity.{h,cpp}`, `src/desktop/desktop_downloads.{h,cpp}`, `tests/downloads`.

**Approach:** KTD1. Follow `TransferEngine.ts` for ranges, `If-Range`, one restart after 416, low-space pauses, interrupted recovery and checksum failure. Hash in a worker thread. Confirm with `POST /api/downloads/{id}/fetched` after the rename, and repeat an undelivered confirmation at the next start. The default folder is `Baander` in the user's videos folder.

**Execution note:** write the engine against a local HTTP server test double first; the failure paths are the point of the unit.

**Test scenarios:**
- A stopped transfer sends `Range` and `If-Range`; a 200 answer truncates and starts again.
- A 206 with another start offset fails without writing.
- A wrong checksum leaves no final file, and Resume starts from zero.
- Less free space than remaining bytes pauses with `low_space`.
- A redirect or a URL on another origin is refused.
- Titles with `/`, `..`, reserved names and duplicates give distinct names inside the folder.
- A manifest stored as transferring loads as paused and interrupted; a damaged manifest is kept aside, not overwritten.
- Two accounts never see each other's entries or progress.
- The state file has mode 0600 after the first write and after a replacement.
- A newer observation replaces an older one for the same video, never the reverse.

**Verification:** the scenarios pass without a scene graph.

### U5. Download page, dialog, presets and actions

**Goal:** a member can start and manage downloads wherever the web app offers it.

**Requirements:** R8, R9, R10, R11.

**Dependencies:** U3, U4.

**Files:** `qml/desktop/screens/downloads/{DownloadsPage,DownloadDialog,PresetPicker,DownloadRow}.qml`, the shared menu from U3, movie, episode, extras and disc surfaces, `src/playback/output_capabilities.cpp`, `api-routes.json`, `tests/qml`.

**Approach:** split the present 1852-line page: choices and estimate move into the dialog. Device capabilities come from the mpv decoder list and the display, not from fixed values. Register the device when it is new. A finished server row starts its transfer by itself, as `use-downloads` does. The page shows each size, the total, the free space and the folder, opens a folder picker, and each finished row can be shown in the file manager.

**Test scenarios:**
- Refused choices show the server's reason.
- The default preset starts in one action; a 409 opens the dialog with that reason.
- Creating, renaming, defaulting and deleting a preset each send one request; `name_taken` shows beside the name.
- A row that becomes ready starts its transfer once.
- Deleting asks first and removes the file.
- Changing the folder affects later downloads only; an unwritable folder is refused with a message.
- Free space and total update after a transfer and a deletion; Show in folder names the finished file.

**Verification:** the scenarios pass, and a download completes against the preview server.

### U6. Offline player, start-up and progress replay

**Goal:** downloads play without a server and their progress returns.

**Requirements:** R12, R13. AE5.

**Dependencies:** U1, U4, U5.

**Files:** `src/playback/video_playback_engine.*`, `src/playback/video_player_session.*`, `src/desktop/desktop_downloads.*`, `qml/desktop/shell/DesktopRoot.qml`, `qml/desktop/auth/LoginScreen.qml`, `qml/desktop/screens/downloads`, `tests/playback`, `tests/desktop`.

**Approach:** KTD2, KTD3. Probe liveness once at start. Signed out, the page lists the accounts that hold downloads. Replay sends each report with its own `reportedAt`; a refusal that cannot succeed later discards the report.

**Test scenarios:**
- A generated MP4 with two audio tracks, subtitles and chapters plays with no API client, and its tracks can be selected.
- Pausing and ending enqueue one report with the observation time.
- An unreachable server opens downloads; a reachable one opens the usual page.
- Signing in as the same user replays; another user's sign-in sends nothing.
- A 404 discards the report, a network error keeps it.

**Verification:** the scenarios pass, and the app plays a download with the network off.

### U7. Admin downloads tab

**Goal:** administrators see and discard downloads.

**Requirements:** R14.

**Dependencies:** none.

**Files:** new `qml/desktop/screens/admin/ops/AdminMediaDownloadsTab.qml`, `admin/AdminMediaPage.qml`, `api-routes.json`, `tests/qml`.

**Approach:** follow `AdminDownloadsPage.tsx`, including the storage limit and the discard dialog's text about files on devices. The route answers every download at once, so there is no paging.

**Test scenarios:**
- Rows, owner, state and storage use show.
- Discard asks first, sends one DELETE and reloads; a refusal shows its message.

**Verification:** the scenarios pass.

### U8. Desktop live updates

**Goal:** open pages follow changes made elsewhere.

**Requirements:** R15.

**Dependencies:** none.

**Files:** new `src/desktop/desktop_live.{h,cpp}`, `src/app/main.cpp`, page QML in `screens`, `tests/desktop`, `tests/qml`.

**Approach:** KTD4. Follow `ui/web/src/shared/live/{protocol,transport,recovery}.ts` and the `live-descriptors.ts` files for families. Views the web app samples get the same interval while visible. A page with an open draft keeps the draft and offers the server's version. The disc menu client uses this socket in desktop mode.

**Test scenarios:**
- Sign-in subscribes and sign-out closes; a changed account opens a new session.
- `live.changed` for a family reloads a visible page once and marks a hidden page stale.
- A reset or reconnect runs recovery before pages reload.
- 15 s without a session shows a notice; 2 min adds the bell entry.

**Verification:** the scenarios pass, and a playlist renamed in a browser changes in the Qt client.

### U9. Playback destinations

**Goal:** playback moves between this client and other devices.

**Requirements:** R16.

**Dependencies:** U1, U2, U4, U8.

**Files:** new `src/core/playback_session_client.{h,cpp}`, `src/core/playback_endpoint_client.*`, `src/core/member_live_session.*`, a destination menu in `qml/desktop/components`, `DesktopNowPlayingBar.qml`, `DesktopPlaybackState.qml`, the video overlay, `tests/core`.

**Approach:** KTD5. Follow `playback-session-coordinator.ts` and `playback-local-recovery.ts` for transfer, reconcile, override and recovery states.

**Test scenarios:**
- A transfer stops local playback only after the destination acknowledges it.
- An uncertain transfer offers check and "Play here anyway".
- While a remote device plays, the bar shows its state and its buttons send control requests.
- An incoming transfer starts the engine at the given queue and position.
- After a restart with an open local session, recovery resumes or reports why not.
- TV member endpoints behave as before.

**Verification:** the scenarios pass, and a track moves from a browser to Qt and back against the preview.

### U10. Party playback

**Goal:** the party's media plays in this client in sync.

**Requirements:** R17. AE6.

**Dependencies:** U8, U9.

**Files:** new `src/core/party_client.{h,cpp}`, `src/playback/party_sync.{h,cpp}`, `src/app/playback_adapter.*`, `tests/core`, `tests/playback`.

**Approach:** KTD5. Follow `party-clock.ts`, `party-sync-engine.ts` and `party-playback-controller.ts` for clock offset, drift thresholds, buffering reports and step out. Follow `party-socket.ts` for entry: a socket open sends `party.join` without a device ID, and only starting, joining or choosing to play here names this device, because that makes it the member's following device.

**Test scenarios:**
- Clock offset is computed from the sample with the shortest round trip.
- Small drift changes speed, large drift seeks; both follow the web thresholds.
- A socket reconnect enters the room without a device ID, and another device that follows the party keeps playing.
- Reports keep the participant present past 60 s.
- Seeking without control steps the member out instead of moving the party.
- Leaving returns the engines to local control.

**Verification:** AE6 holds against the preview.

### U11. Party entry and session surfaces

**Goal:** the party controls of the web app exist.

**Requirements:** R17.

**Dependencies:** U3, U8, U10, and U25 of the client core plan, whose named operations the dialogs use.

**Files:** `qml/desktop/screens/party`, `DesktopNowPlayingBar.qml`, `DesktopShell.qml`, `DesktopNotificationsPanel.qml`, detail pages, `api-routes.json`, `tests/qml`.

**Approach:** add invitation by link and name, "Invite people" from the current playback with its queue and position, the switch and leave-to-play prompts, the bar chip, join-request and removal notices, automatic recap at the end, ready check with counts and countdown, confirmations for End, Make host and Remove, drag reorder, "added by", the room link and its copy button, and a link to invitations.

**Test scenarios:**
- Inviting a found person sends one PUT; the link copies in full.
- Starting from a playing video sends its position.
- Joining while in another party asks, leaves, then joins.
- An ended party opens its recap with the reason.
- End party does nothing until confirmed.
- A start that a party holds opens a dialog with leave, add and cancel, in place of the present toast.

**Verification:** the scenarios pass.

### U12. Media controls, tray, menus and single instance

**Goal:** the operating system can control the client.

**Requirements:** R18, R19.

**Dependencies:** U1, U2, U10.

**Files:** new `src/platform/{media_controls,mpris_controls,tray_controller,single_instance,sleep_inhibitor}.*`, Windows and macOS backends, `src/app/main.cpp`, `packaging/app.baander.desktop`, macOS and Windows package files, CI and RPM package lists, `tests/platform`.

**Approach:** KTD6. A second launch passes its arguments to the first over a per-user local socket and exits. `baander://` activates the window. The menu carries play and pause, next, previous, seek by 10 s, preferences, full screen, documentation, report an issue and quit. Inhibit display sleep only while video plays. TV kiosk mode gets no tray and no menu.

**Test scenarios:**
- On a private D-Bus, a player client reads metadata and position, and Next, Pause and Seek reach the engine.
- Radio offers no seek; a party without control offers no seek.
- A second instance raises the first and exits with 0; a stale socket does not block a start.
- Sleep inhibition starts with video and ends on pause, stop and exit.

**Verification:** the scenarios pass on Linux; the commit names the backends that were not compiled.

### U13. Discovery and hardware decoding setting

**Goal:** setup finds a server and decoding can be switched.

**Requirements:** R20.

**Dependencies:** none.

**Files:** new `src/desktop/server_discovery.{h,cpp}`, the server setup screen, `src/playback/output_capabilities.cpp`, `screens/SettingsPage.qml`, `tests/desktop`.

**Approach:** follow `discovery.service.ts` for the UDP message on port 41234 and its validation. A found address goes through `DesktopServerConfig::normalize` and is only offered, never chosen by itself. Announced names show through `DesktopText`, and a plain HTTP server carries the unencrypted warning Electron's setup page shows. The setting changes mpv's `hwdec` from the next start of playback.

**Test scenarios:**
- A valid answer lists one server; repeated answers do not duplicate it; malformed or oversized answers are ignored.
- An `http://` answer shows the unencrypted warning.
- Leaving the screen stops the broadcast.
- The switch off gives `hwdec=no` and survives a restart.

**Verification:** the scenarios pass.

### U14. Shortcuts, quick search, queue and context panel

**Goal:** the shell offers the web shell's controls.

**Requirements:** R21.

**Dependencies:** U2.

**Files:** `qml/desktop/shell/{DesktopShell,DesktopShortcutsOverlay,DesktopContextPanel,DesktopNowPlayingBar,DesktopSidebar,DesktopSidebarModel}.qml`, new `DesktopSpotlight.qml`, `src/playback/music_engine.h`, `tests/qml`.

**Approach:** take keys from `shortcut-definitions.ts` and ignore them while a text field has focus. Ctrl+K opens quick search. The queue removes, clears and reorders through `applyQueueEdit`. The lyrics tab seeks and centres. Details follow a selected album, artist, song or movie. The panel resizes, closes on Escape and closes itself in narrow windows. The sidebar shows five recent items per media type.

**Test scenarios:**
- Space toggles playback, and types a space in a search field.
- Removing the playing row starts the next one; reordering keeps the playing track.
- Quick search ignores an answer older than the latest query.
- Selecting an album shows its tracks; clicking a lyric line seeks.

**Verification:** the scenarios pass.

### U15. Metadata editing, lyrics search and duplicates

**Goal:** administrators maintain music from the catalog.

**Requirements:** R22.

**Dependencies:** U3, U14.

**Files:** new `qml/desktop/screens/metadata/*.qml`, `DesktopContextPanel.qml`, `DesktopItemContextMenu.qml`, `music/MusicLyricsDialog.qml`, `music/MusicAlbumDetailPage.qml`, `admin/library/{MusicBrainzMatchDialog,DuplicatesTab}.qml`, `api-routes.json`, `tests/qml`.

**Approach:** take fields from `field-config.ts`, with autosave, conflict choice, field locks and artwork through `DesktopApi::upload`. Reuse the MusicBrainz dialog for songs and artists. Extract the merge dialog from the duplicates tab. Lyrics search applies a result; timestamps can be hidden.

**Test scenarios:**
- Editing a title sends one PATCH with only that field; a conflict offers both values.
- Locking a field sends `lockedFields`.
- An 11 MB or unsupported image is refused before upload.
- A member without the admin role sees no edit entry.
- Applying a lyrics result updates the open lyrics.

**Verification:** the scenarios pass.

### U16. Music browsing and radio

**Goal:** music pages behave as in the web app and radio outlives its page.

**Requirements:** R21, R27.

**Dependencies:** U3, U15.

**Files:** `qml/desktop/screens/music/*.qml`, new `shell/DesktopRadioController.qml`, `DesktopNowPlayingBar.qml`, `tests/qml`.

**Approach:** move station, session and stream fallback into the shell-level controller, with logo, country, genres, LIVE and Stop in the bar. Add the playing marker, column resize and reorder, remembered views, the home radio row, rows that fail separately, double-click play, list and header menus, album facts, the person link, collapsible decades and last-played time.

**Test scenarios:**
- Leaving the radio page keeps the station, its fallback and Stop.
- One failed home request leaves the other rows.
- Column widths and order return after a restart.
- Double-click plays an album once.

**Verification:** the scenarios pass.

### U17. Video player controls

**Goal:** the player offers the web player's controls.

**Requirements:** R23.

**Dependencies:** U1.

**Files:** `src/playback/{media_preferences,video_player_session,video_playback_engine}.*`, `DesktopVideoPlayerOverlay.qml`, new `DesktopVideoTimeline.qml`, `tests/playback`, `tests/qml`.

**Approach:** follow `CinemaTimeline.tsx`, `CinemaSettings.tsx` and `playback-waiting-text.ts`. Offsets range from -10 s to 10 s in 100 ms steps. Escape closes a panel, then full screen, then the player.

**Test scenarios:**
- A chapter choice seeks to its start; the current title follows position.
- Hovering picks the right preview tile at the first, last and a middle interval; an unavailable preview shows the time only.
- A subtitle offset applies at once and resets to zero.
- Resuming shows the notice, and Start Over seeks to zero.

**Verification:** the scenarios pass, with a screenshot of the timeline preview.

### U18. Movie, TV and search pages

**Goal:** movie, TV and search pages match the web app.

**Requirements:** R7, R28.

**Dependencies:** U1, U3.

**Files:** `screens/movies`, `screens/tv`, `screens/SearchPage.qml`, `shell/DesktopRouter.qml`, `tests/qml`.

**Approach:** play songs from search with the results as queue, and add the item menus. Page Continue Watching and Up Next. Use the shared menu on viewing cards, the featured movie, list rows, detail pages and episodes. Restore scroll and focus on Back. Add tagline, language, version details, external links and the TMDB and TheTVDB attribution.

**Test scenarios:**
- Clicking the third song result plays it with all results queued.
- "Show more" requests offset 20 and appends.
- Back returns to the same scroll position and focused card.
- A TMDB title shows the required notice and link.

**Verification:** the scenarios pass.

### U19. Equalizer, outputs and analysis

**Goal:** the equalizer is audible, direct and shows the signal.

**Requirements:** R24.

**Dependencies:** U2.

**Files:** `src/playback/music_engine.*`, new `src/playback/audio_analysis.*`, `screens/equalizer/*.qml`, `tests/playback`, `tests/qml`.

**Approach:** KTD7. Apply edits to the engine at once and save separately. Points drag and move with arrow keys. Outputs come from mpv's device list; a choice loads its assigned profile, and a lost output falls back and returns.

**Execution note:** first prove on the exported libmpv which filter metadata is available.

**Test scenarios:**
- Moving a band changes the filter chain before Save; Discard restores it.
- An arrow key moves a point by one step.
- A profile exported to a file imports unchanged; an invalid file shows why.
- Choosing an output loads its profile; disconnecting returns to the default.
- A generated 1 kHz tone peaks in the 1 kHz bin.

**Verification:** the scenarios pass.

### U20. Settings, account and notifications

**Goal:** account and settings surfaces are complete.

**Requirements:** R25.

**Dependencies:** U8.

**Files:** `screens/settings`, `qml/desktop/auth`, `shell/DesktopRoot.qml`, `DesktopNotificationsPanel.qml`, `DesktopNotificationCenter.qml`, `src/desktop/desktop_auth_controller.*`, `api-routes.json`, `tests/desktop`, `tests/qml`.

**Approach:** add companion codes, list and unpairing, passkey list and deletion after the password or TOTP step-up Qt already has, the verification gate with resend, check again and re-read on focus, the conflict choice for audio, player and layout, and the device rename conflict. Notifications open their subject and the badge follows the live family. For an undelivered logout, follow `pending-logout.ts`. The entry is a 0600 file with its server origin, tokens and key reference, and the key stays until the entry is removed. Delivery uses its own `ApiClient` fixed to that origin. It refreshes on expiry or a 401, saves rotated tokens before sending, and removes the entry only when the logout is confirmed, the refresh is refused or the key is unusable.

**Test scenarios:**
- A pairing code shows once; unpairing asks first.
- Keeping the local side of a layout 409 saves with `currentVersion`; keeping the server's side applies it, and the next save succeeds.
- The last passkey of an account without a password cannot be deleted.
- An unverified account sees the gate until a re-read shows it verified.
- Logout with no network signs out at once, and the request is sent at the next start.
- An entry with an expired access token refreshes, then logs out; a 503 keeps the entry; after a server change nothing from it reaches the new address.
- A security notification opens the security page and is marked read.

**Verification:** the scenarios pass.

### U21. Remaining admin controls

**Goal:** the admin area has the web controls it lacks.

**Requirements:** R26.

**Dependencies:** U8, U15.

**Files:** `qml/desktop/screens/admin`, `tests/qml`.

**Approach:** add recent alerts and card links on the dashboard, cron presets with a description, analytics range presets, several log channels with sources, copy, keyboard selection and match highlighting, waterfall collapse, zoom and summary, covers in duplicate groups, full track pairing in the MusicBrainz comparison, "Find Duplicates" in the album menu, and a Refresh button where the web page has one and the Qt tab does not.

**Test scenarios:**
- A preset fills the cron fields, and the text describes `0 3 * * 1`.
- The 24 h preset requests a 24 h range.
- Two log channels merge in time order.
- Collapsing a span hides its descendants.

**Verification:** the scenarios pass.

### U22. Documentation and close-out

**Goal:** documents state what the Qt client does.

**Requirements:** all.

**Dependencies:** all units.

**Files:** `ui/qt/README.md`, `docs-book/part-2-developer-guide/development/native-client.md`, the user guide pages that describe the desktop app, `ROADMAP.md`, `STRATEGY.md`, `CONCEPTS.md`, this plan.

**Approach:** correct the README sections on downloads, passkeys and known gaps. List what was not verified on real Windows, macOS or party hardware in `ROADMAP.md`. Remove this plan with the last unit.

**Test expectation:** none -- documentation only.

**Verification:** links resolve, and no document claims a gap this plan closed.

### U24. Film player inside the window

**Goal:** a film can play inside the client's window on KDE and other Wayland desktops, and fill the screen on request.

**Requirements:** R23.

**Dependencies:** U17.

**Files:** `src/playback`, `src/app/main.cpp`, `DesktopVideoPlayerOverlay.qml`, `ui/qt/README.md`, `tests/playback`, `tests/qml`.

**Approach:** the window draws the film through mpv's render context (`MpvVideoSurface`). Full screen keeps mpv's own window with HDR output. The engine changes between them at the current position. The overlay loses its `windowable` restriction. `SIGTERM` ends the client through `QCoreApplication::quit()`, so that a running session is released.

**Test scenarios:**
- Changing between window and full screen keeps the position, the tracks and the pause state.
- A film started in the window leaves full screen by Escape without ending.
- `SIGTERM` during a film releases its encoded session.

**Verification:** a film changes both ways on a Plasma session, with screenshots.

---

## Verification Contract

| Check | When |
|---|---|
| Build with `-DBAANDER_QT_REQUIRE_MPV=ON` and full `ctest`, `QT_QPA_PLATFORM=offscreen`, in the Tumbleweed check image | each unit |
| `node packages/baander-client-core/scripts/check-api-routes.mjs` and its test | each unit that adds a route |
| QML lint targets that the build runs | each QML unit |
| Screenshot of changed pages at wide and narrow widths | each visible change |
| A run against this checkout's preview server | U5, U6, U8, U9, U10 |
| `git diff --check` and the commit-claims rules | each commit |

A test that fails on unchanged `master` is recorded with its output and is not counted against a unit.

## Definition of Done

- Every requirement R1 to R28 holds, or `ROADMAP.md` names the open part and why.
- `ce-code-review` has run over the feature and its justified findings are applied.
- TV mode's tests pass unchanged unless a unit states why one changed.
- No abandoned code from a dropped approach remains.
- All units are on `master` at both remotes, and this plan is removed.

## Open Questions

- **Deferred:** whether `baander://` links should do more than raise the window. No current client consumes a link's contents.
- **Deferred:** whether mouse movement over mpv's own window raises the volume on Wayland, because `src/app/input.conf` maps it to "up". U1 checks this on a running client.
