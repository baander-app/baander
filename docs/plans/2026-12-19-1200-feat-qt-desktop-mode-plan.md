---
title: Qt Desktop Mode - Full Web Parity Plan
type: feat
date: 2026-12-19
topic: qt-desktop-mode
artifact_contract: ce-unified-plan/v1
execution: code
---

# Qt Desktop Mode - Full Web Parity Plan

## Goal

Give the native Qt client a desktop mode that looks and works like Bånder's web app, as a real resizable desktop window, and lets one application switch live between the 10-foot TV mode and desktop mode while keeping the signed-in state and playback. The owner chose **full web parity** for the first desktop UI and **live switching with a persisted default**.

## Product Contract

### Scope

- **Modes:** one `baander` binary hosts both shells. TV mode keeps the existing full-screen/kiosk 10-foot UI and box flow. Desktop mode is a normal resizable window with native window chrome and the web app's layout: left navigation sidebar, search, media-type switcher (Music, Movies, TV, Podcasts, Concerts, Ebooks), main content area, context panel (Now Playing, Queue, Details, Lyrics), and bottom Now Playing bar.
- **Live switch:** a Settings/mode menu switches between TV and desktop shells without restarting the process; the active signed-in member, queue, current playback, volume and live sockets stay alive. The selected mode persists in the user's desktop config; `--mode tv|desktop` overrides at startup; the TV box session defaults to TV, normal desktop installs default to desktop. The TV box RPM launches TV mode; desktop packaging launches desktop mode.
- **Auth:** desktop mode uses first-party web authentication (password login, register, forgot/reset password, email verification, guest setup, OAuth consent/device authorization as applicable) with a stored DPoP key and tokens, profile/roles, refresh/logout. Password/guest paths are implemented; platform WebAuthn passkeys are documented as a gap unless a suitable Linux Qt path is available.
- **Full web parity:** every member-facing web area and the admin/management areas are represented in desktop mode with working data/actions:
  - Music: home rows, albums, artists, songs, genres, browse, playlists, favourites/loves, radio, detail screens, playlist editing, search, now playing/queue/lyrics/visualizer/equalizer integration.
  - Movies/TV: homes, browse, genres, people, collections, franchises, favourites, recently watched, directors, movie/TV detail and credits, episode/season detail, player integration.
  - Player/layout: web-like now-playing bar, queue/context panels, lyrics, visualizer, radio playback, Video player/movie/watch-together overlays where they apply.
  - Settings/account: appearance/theme/accent, layout/sidebar config and editor, playback/audio/equalizer preferences, devices/sign-ins, connections, notifications, profile/account/security settings.
  - Admin: overview, library management, security/users/OAuth clients/login blocks, media/transcode/storage, radio admin, analytics, settings, logs/spans, parties.
  - Other web areas: Podcasts, Concerts, Ebooks, Radio, Party invitations/rooms/link, notifications/spotlight/keyboard shortcuts, plus desktop-only parity for offline downloads/discovery where already in Electron.
- **Boundaries:** Electron stays until desktop Qt replaces it; TV box hardware-only checks remain pending. Server API contracts should be reused unchanged; any missing server capability is reported rather than faked.

### Verification

- Desktop foundation: QML/Qt tests for theme/components/shell layout, navigation/sidebar/media selector/router, mode switch preserving active playback/queue and persisted config/CLI default, TV mode non-regression.
- Auth: local HTTP tests for DPoP login/nonce retry, token refresh/logout/session restore, register/reset/verify/guest endpoints and QML auth screens; preview integration where practical.
- Feature areas: Qt model/QML tests with local HTTP fixtures and offscreen Qt Quick rendering for every listed route/major action; existing 48-test suite remains green; route manifest updated for all new API calls; packaging/CI build updates for Quick Controls/Layouts dependencies.
- Full verification on Linux desktop + TV mode; hardware box checks remain from the 10-foot plan.

### Units

| Unit | Summary | Main areas |
|---|---|---|
| D1 | Desktop foundation: persisted/CLI mode, TV/desktop windows, desktop design tokens, UI kit, shell layout/sidebar/media switcher/context panel/now-playing bar, router and placeholders | `ui/qt/qml/desktop/`, `ui/qt/src/app/`, `ui/qt/qml/desktop/theme/`, design tokens |
| D2 | Desktop auth/session/API bridge: first-party login/register/reset/verify/guest/logout/refresh/profile/roles/server config, QObject/QML API bridge and auth screens | `ui/qt/src/desktop/`, `ui/qt/qml/desktop/auth/` |
| D3 | Desktop music library and player: all Music routes/actions, playlists/favourites/radio, queue/lyrics/equalizer/visualizer integration | `ui/qt/qml/desktop/screens/music/`, `src/desktop/` |
| D4 | Desktop movies/TV and video player: all Movies/TV routes/details/actions and playback/player integration | `ui/qt/qml/desktop/screens/movies/`, `tv/`, `player/` |
| D5 | Desktop settings, account and sidebar editor: settings pages, preferences, account/security/devices/connections, sidebar configuration, notifications | `ui/qt/qml/desktop/screens/settings/`, `src/desktop/` |
| D6 | Desktop extras: radio/podcasts/concerts/ebooks, party, visualizer, keyboard shortcuts/spotlight, Electron offline-download/discovery parity | `ui/qt/qml/desktop/screens/`, `src/desktop/` |
| D7 | Desktop admin parity: admin overview/library/security/media/radio/analytics/settings/logs/spans/parties | `ui/qt/qml/desktop/screens/admin/`, `src/desktop/` |
| D8 | Desktop packaging, CI and verification: Qt Controls/quick dependencies, desktop launch/default, parity/regression tests, preview verification | packaging, CI, tests, docs |

### Parity Inventory

The web router and generated client define the surface to match. Shell routes:
`/music`, `/music/albums[/:publicId]`, `/music/artists[/:publicId]`, `/music/songs[/:publicId]`,
`/music/genres`, `/music/browse`, `/music/playlists[/:publicId]`, `/music/favorites`, `/music/radio`;
`/movies`, `/movies/browse`, `/movies/genres`, `/movies/people`, `/movies/collections[/:publicId]`,
`/movies/franchises/:collectionId`, `/movies/favorites`, `/movies/recent`, `/movies/directors[/:publicId]`,
`/movies/:publicId`; `/tv`, `/tv/shows`, `/tv/browse`, `/tv/series/:publicId`, `/tv/episodes/:publicId`;
`/people[/:publicId]`; `/search`; `/equalizer`; `/settings`; `/party/invitations`, `/party/rooms[/:publicId]`,
`/party/:publicId`; `/podcasts`, `/concerts`, `/ebooks`; `/admin` and its library, security, media, radio,
analytics, settings, logs, spans and parties pages. Public auth routes are `/login`, `/register`,
`/forgot-password`, `/reset-password`, `/verify-email`, `/guest-setup`, `/device` and `/oauth/authorize`.

- **Music (D3):** home recently played/added/for-you rows from `/api/activity/history`,
  `/api/recommendations/for-you`, `/api/user/recent` and `/api/recommendations/`; album/artist/song/genre
  browse/detail with paging and filters; loves through `/api/user/{albums,artists,songs}/loved`;
  playlists through `/api/playlists/` (create, smart rules, edit, delete, add songs, collaborators/share);
  search composes `/api/albums/`, `/api/artists/` and `/api/songs/` with `q`; radio uses
  `/api/radio/countries`, `/stations`, `/subscriptions`, `/starred` and `/session`; history and play
  reporting use `/api/activity/play`, `/api/activity/history`. Admin-only inline metadata/cover editing and
  lyrics fetch/search/apply are gated by role like the web.
- **Movies and TV (D4):** movie discovery, browse, genres, people, collections, franchises, favourites,
  recent and directors through `/api/movies/*`, `/api/user/movies/*`, `/api/user/continue-watching`,
  `/api/user/up-next` and `/api/activity/watched/*`; series/episodes through `/api/tv/series*` and
  `/api/tv/episodes*`; credits, extras and intro segments use their movie/TV subroutes. Playback uses
  `/api/videos/{publicId}/playback-information`, `/api/stream/delivery`, transcode sessions and the existing
  Qt video/disc engines, including movie/disc menu overlays. Global people routes use `/api/people`.
- **Settings, account and layout (D5):** settings preferences use `/api/user/settings/{key}`,
  `/api/user/theme-mood/`, `/api/user/accent-color/`, `/api/user/subtitle-preferences`,
  `/api/user/audio-preferences/`, `/api/user/player-preferences/` and `/api/user/layout-preferences/`.
  Account/security uses `/api/auth/me*`, email/password/TOTP routes, passkey routes (platform WebAuthn
  unavailable without an extra stack; show the limitation and keep password/TOTP fallback), devices
  `/api/devices*`, signed-in devices `/api/user/signed-in-devices*`, notifications `/api/notifications/*`
  and sidebar config `/api/user/sidebar-config/{mediaType}`. The sidebar editor, keyboard shortcuts and
  notification panel match the web shell.
- **Extras (D6):** radio is functional as above. `/podcasts`, `/concerts` and `/ebooks` are home pages
  showing recent items from `/api/user/recent`; the server has no dedicated media APIs for them, so the
  desktop pages must not invent browse/playback actions. Party uses `/api/party/sessions/*`,
  `/api/party/rooms/*`, invitations, members, commands, reports, recap and queue endpoints plus the shared
  live socket; host controls follow `party.may_host` and non-guest eligibility. Visualizer is client-side
  rendering integrated with the audio player/equalizer. Offline downloads use `/api/downloads` list, create,
  cancel, retry, `/api/downloads/choices` and `/api/downloads/estimates` (plus estimate reads); transfer,
  fetch confirmation, device presets and offline replay depend on the open
  [offline downloads plan](2026-12-16-2020-feat-offline-downloads-plan.md) (U12, U13, U17, U19) and Electron
  currently has only the runtime/media-protocol groundwork, so desktop UI implements the available
  choice/estimate/download-management surface and reports the transfer/offline-playback dependency instead
  of faking it.
- **Admin (D7):** `AdminRoute` admits admin or super-admin; super-admin-only pages match the server.
  Overview/dashboard/jobs/scheduler/rate limits/diagnostics use `/api/debug/*`, `/api/monitor/*`,
  `/api/admin/scheduler/*`, `/api/admin/recommendations/*`, `/api/transcode/sessions/` and
  `/api/admin/media/*`. Library covers libraries, metadata/video matching (including invoke/apply review),
  genres, duplicates and lyrics admin through `/api/libraries*`, `/api/admin/metadata/*`,
  `/api/admin/video-matches/*`, `/api/genres*`, `/api/admin/albums/duplicates` and `/api/admin/lyrics/*`.
  Security covers users, login blocks and OAuth clients through `/api/admin/users/*`,
  `/api/admin/login-blocks*` and `/api/admin/oauth/clients*`. Media covers transcode sessions and storage
  stats/missing checks/prune. Radio lists `/api/radio/stations` and `/api/radio/countries`. Analytics
  covers activity and recommendations endpoints. Settings covers `/api/admin/settings*`, definitions and
  `/api/debug/config-check`. Logs and spans use `/api/admin/logs/*` and `/api/debug/spans` (logs/spans
  super-admin only); parties use `/api/admin/parties*`, `/api/admin/party-rooms*` (super-admin).
- **Known web/server gaps:** sidebar schemas contain dead links under `/podcasts/*`, `/concerts/*`,
  `/ebooks/*` and `/music/recommended`; unhandled paths in the desktop router should redirect to the media
  home rather than render fake pages. Web TOTP management, push notifications, user OAuth client management,
  webhooks, playback preference history/rollback and server-push UI have no web page; they stay out of
  desktop parity unless added to the shared server contract. Passkeys show as unavailable in the desktop
  client. Auth screens, notifications, device/OAuth consent pages and existing TV screens are kept.

### Assumptions

- Server exposes the web app's routes to the first-party SPA client; desktop auth uses the same SPA client identity from configuration/default (`AUTH_SPA_CLIENT_ID` in development/preview), with DPoP proof and nonce handling.
- The desktop shell can share the existing Qt engines (`MusicEngine`, `VideoPlaybackEngine`, `PlaybackQueue`, live sockets) and member/playback domain; it does not reimplement protocol or playback engines.
- Local server address is configurable for desktop (env/file/UI); preview/dev hosts use the mkcert CA or explicit config.
- Admin pages are shown only to accounts with admin/super-admin roles, matching web route guards.
- Full parity is delivered in successive verified waves; each wave lands as commits on `master` and reports exact gaps, especially hardware/WebAuthn/CI steps unavailable locally.
