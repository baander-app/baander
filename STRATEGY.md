# Bånder Product Strategy

> Self-hosted media server. Music and movies first, with TV and disc backups; magazines, newspapers and comics; audiobooks and podcasts; expanding to ebooks, concerts.
> Own your library. Beautiful UX. Open source.

---

## Vision

Bånder is the self-hosted media server for people who care about their library and their experience. It combines the media management power of Plex/Jellyfin with the UX polish of Spotify/Apple — without subscriptions, data harvesting, or vendor lock-in.

The differentiator isn't any single feature. It's doing everything well: metadata-rich library management, beautiful playback interfaces, smart recommendations, and precise editing tools — all on hardware you control.

## Target Users

### Primary: The host who also listens
Runs the server on their own hardware and is its main listener and viewer. Browses, searches and plays a large collection of their own files. Wants speed and quality, and expects the UI to get out of the way and let the content speak. Also manages the library, users and infrastructure, and wants control and reliability there: visibility into scan progress, transcode queues, storage usage and user activity.

### Secondary: Household members and guests
Have their own accounts on the host's server and browse, search and play the libraries shared with them. Where their needs conflict with the host's, the host's come first.

### Tertiary: Developer
Extends or integrates. Wants clean APIs, good documentation, and straightforward deployment.

## Competitive Positioning

| Competitor | What they do well | Where they fall short | Bånder's answer |
|------------|-------------------|----------------------|------------------|
| Plex | Polish, discovery, broad device support | Enshittification, ads in paid product, phone-home requirements | No tracking, no ads, no account requirements |
| Jellyfin | Open source, community, no tracking | UI feels like a web app, metadata management is manual and clunky | Design-first UI, excellent metadata editing, Blurhash-derived dynamic theming |
| Navidrome | Lightweight, Subsonic-compatible | Music only, basic UI, no recommendations | Full media scope, smart recs, visual polish |
| Spotify/Apple Music | Discovery, UX, social | You don't own anything, rental model | Ownership + great UX |
| Subsonic/Airsonic | Mature API, client ecosystem | Dated architecture, poor performance | Modern async stack (Swoole), fast API |

**Core positioning:** The self-hosted media server with a UX worth switching for.

## What's Built

### Music — Production-Grade

The music vertical is substantially complete end-to-end. This is not alpha-quality — it's close to beta.

| Area | Backend | Frontend | Notes |
|------|---------|----------|-------|
| **Catalog browsing** | Catalog context (Song, Album, Artist — 6 aggregates), PGroonga full-text search | 110 files, 6 view modes (Grid, List, Column Browser, Activity, Timeline, Discover), context menus, metadata editing, duplicate merging | Full browse/search/edit flow |
| **Audio playback** | Transcode context (FFmpeg, HLS/DASH, Swoole process pool) | Queue management, shuffle/repeat, volume, WASM audio processing, activity tracking, progress bar | Play → listen end-to-end |
| **Radio** | Radio context (IPRD station sync, country subscriptions, starred stations) | Station browser, country picker, stream fallback, player integration (pauses music on radio start) | Fully functional |
| **Equalizer** | — (client-side processing) | 13 files — parametric EQ, band EQ, profiles, A/B compare panel, processing controls | Audiophile-grade |
| **Lyrics** | Lyrics context (LRCLIB anti-corruption layer, synced lyrics) | Fullscreen overlay, LRC parser, audio-lyric synchronization | Synced + unsynced |
| **Metadata** | Metadata context (Discogs, MusicBrainz, Last.fm, Spotify, CoverArtArchive, TasteDive adapters) | Inline + bulk metadata editing, provider selection, cover art management | 6 external providers |
| **Library management** | Library context (scan orchestration, path validation, stats) | Library CRUD, scan polling, path validation, stats panel | Admin + user-facing |
| **Admin dashboard** | 18+ contexts expose admin endpoints | 102 files — dashboard, job monitor, scheduler, user CRUD, genre management, duplicate detection, diagnostics, rate limiters, activity log, login blocks | SSE real-time feeds, charts |
| **Auth** | Auth context (OAuth2, WebAuthn/passkeys, TOTP, role-based ACL) | Login, register, passkey management, protected routes | 9 domain events |
| **Settings** | UserPreference context (audio, layout, player prefs, server-side sync) | Volume normalization (LUFS targets), EQ integration, account management, passkey management | Conflict detection, history |
| **Notifications** | Notification context (push, webhooks with Discord/Slack) | SSE-based bell icon, popout list | |
| **Session** | Session context (device identity, listening sessions) | Device management, session transfer | |
| **Watch parties and jams** | Party context: watch parties for movies and episodes, jams for songs, a shared party queue, invitations and party rooms, WebSocket sync on Swoole | Party rooms, queue, invitations and join requests (`features/party`) | Landed 2026-12-13; [open items](ROADMAP.md#watch-parties-and-jams) |
| **Recommendations** | Recommendation context (domain services, background jobs) | Discover view, recommendation cards | Uses old positional-arg pattern (migration pending) |
| **Playlists** | Playlist context (Playlist, SmartPlaylist, collaborator entities) | Add-to-playlist dialog, smart playlist editor | Functional but thin |
| **Native client** | — | Qt client in `ui/qt`: a desktop mode with the web app's pages, downloads, parties and administration, and a TV mode for a remote. Its rules live in the C++ client core (`packages/baander-client-core`), which later native apps share | Runs on Linux; [open items](ROADMAP.md#native-qt-client) |
| **Spotlight search** | — | Keyboard-driven global search overlay | |

### Shared Infrastructure

| Asset | What it is | Why it matters |
|-------|-----------|----------------|
| **Generated API client** | 32K lines auto-generated from OpenAPI spec via Orval | Every backend endpoint has typed TypeScript bindings. Zero drift between API and frontend. |
| **Design language** | `ui/DESIGN.md` — 255 lines covering layout, typography, color, motion, components, anti-patterns | Authoritative. When in doubt, the doc wins. Reference era: Apple 2010–2020. |
| **Mediator bus** | Custom event bus with devtools, store registry | Decoupled feature communication |
| **DPoP (RFC 9449)** | Shared crypto layer — proof generation, key pair management, IndexedDB auth storage | Security-grade auth |
| **Video player** | Web video player on dash.js and hls.js, loaded on demand, with quality tiers, subtitles and the disc menu overlay | Video streams without a custom player package; the earlier `baander-player` package is gone. |

### Video — Movies, TV and Disc Backups

Music and movies are the main browser workflows; other media categories have incomplete workflows ([README](README.md#current-status)).

| Area | Backend | Frontend | Notes |
|------|---------|----------|-------|
| **Movies** | Catalog movie placements, Transcode video pipeline (copy and encode delivery, quality tiers, subtitles) | Movies Home, browse, Movie Details, video player | A main browser workflow |
| **TV** | Episodic viewing (resume, Up Next across seasons), Skip Intro analysis per library | TV Home, series detail, episode playback | Workflow incomplete ([episodic viewing](ROADMAP.md#episodic-viewing), [Skip Intro](ROADMAP.md#skip-intro-for-tv-episodes)) |
| **Disc backups** | DVD and Blu-ray ISO or folder backups as library sources, titles bound to Videos, exact DVD entry-point seeks, disc subtitles burned in, a confined runtime for the authored DVD, HDMV and BD-J menus | Disc menu overlay in Movie Details and the player | Landed 2026-12-02; open items in the [disc playback checkpoint](ROADMAP.md#disc-playback-checkpoint-2026-12-02-night) |

### Other Media — Aspirational

| Media Type | Status |
|------------|--------|
| Magazines, newspapers and comics | PDF, CBZ, CBR, CB7 and CBT files as titles and issues, with a reader in the web app, the desktop app and the Android app on phones and tablets |
| Audiobooks | Files on the disk as books with chapters, in the web app, the desktop app and the Android app on phones and tablets |
| eBooks | EPUB files without copy protection, with a reader in the web app, the desktop app and the Android app on phones and tablets |
| Concerts | Placeholder page; the movie and concert code is groundwork kept correct for this |
| Podcasts | Subscriptions to feeds, whose episodes the server fetches, and episodes on the disk as shows; in the web app, the desktop app and the Android app on phones and tablets |

## Work Tracks & Bounded Context Mapping

### Track 1: Library & Metadata
*The foundation. Everything depends on this being right.*

- **Contexts:** Library, Catalog, Metadata, Filesystem
- **Maturity:** Mature (Catalog, Metadata) / Partial (Library — no state object)
- **Focus:** Fast scanning, rich metadata extraction, multi-source providers, manual editing UI, disc backups as library sources
- **Coupling:** Library publishes the files a scan found, and the context that owns the titles imports them, so a new media type adds a file filter and an import and changes neither Library's scan nor Catalog. Doctrine foreign keys to Auth remain.

### Track 2: Playback & Streaming
*The core experience. This is what users do most.*

- **Contexts:** Media, Transcode, Radio
- **Maturity:** Mature (Transcode, Radio) / Partial (Media)
- **Focus:** Playback that starts fast and never hangs or leaks a worker, for music, movies, TV and discs: audio streaming, video copy and encode delivery with quality tiers and subtitles, disc titles and authored menus, internet radio

### Track 3: Discovery & Social
*The engagement layer. Keeps people in the app.*

- **Contexts:** Recommendation, Playlist, Activity, Lyrics, Party
- **Maturity:** Partial (Lyrics most complete; watch parties and jams have [open items](ROADMAP.md#watch-parties-and-jams))
- **Focus:** Watch parties and jams, playlists that look and work well, content-based and collaborative recommendations, smart playlists, listening and viewing history, synced lyrics
- **Gate:** New features in this track wait while play-to-picture time or failed and stalled plays miss their [targets](#key-metrics). Fixes to shipped features do not wait.
- **Tech debt:** Recommendation uses old positional-arg aggregate pattern. Migration to state-object pattern pending.

### Track 4: Clients & Reach
*A UX worth switching for has to reach every device, at home and away, with no vendor account between people and their server.*

- **Contexts:** Auth, UserPreference, Session, Discovery, Shared, Notification, Command, Scheduler, QoL
- **Beyond `src/`:** `relay/` (the registry relay; Bånder hosts the official one), `ui/qt` (native desktop and TV client), `ui/android` (native Android app for phones, tablets and Android TV, not released yet), `packages/baander-client-core` (the rules native clients share), `ui/site` (the public website and feature pages), `docs-book` (operator and developer guides). An Apple TV app and native iOS and HarmonyOS apps are planned.
- **Maturity:** Mature (Auth) / Partial (UserPreference, Session, Notification, Scheduler, registry relay) / Utility (Shared, Command)
- **Focus:** Devices first: a native Android app, then native iOS and HarmonyOS apps, an Apple TV app beside the Qt client's TV mode, casting to TVs through AirPlay, Chromecast and DLNA, and the registry relay, which lets a client find a server by its public identity. They rest on a platform that is multi-user from day one: OAuth2, WebAuthn and DPoP sign-in and their security hardening, per-user preferences, session and device management, the API surface and generated client, real-time updates, scheduled tasks, and capacity bounded by transcode slots. The website and guides are how people find, judge and run Bånder: they present features truthfully, with every claim sourced from shipped code or maintained documentation, and keep up with the product.

## Technical Debt

| Item | Context | Impact | When to address |
|------|---------|--------|-----------------|
| Recommendation old pattern | Recommendation | Uses positional-arg constructors instead of state-object pattern. Inconsistent with codebase conventions. | Cleanup |
| Contexts without state objects | Media, Playlist, Activity, Notification, Library | Inconsistent with mature contexts (Auth, Catalog, Transcode, Party all use state objects). | Ongoing |
| Published events with no consumers | Party, Playlist, Transcode, Catalog | Many domain events fire but nothing listens. Dead event infrastructure. | When consumers are needed |

## Product Principles

1. **Content is the interface.** The UI gets out of the way. Album art, movie posters, book covers do the visual heavy lifting.
2. **Metadata is a first-class citizen.** Rich metadata isn't optional — it's the product. Multiple providers, merge strategies, and excellent editing tools.
3. **Speed is a feature.** Swoole async runtime, PGroonga full-text search, Redis caching — the architecture exists to make things fast. The UX must reflect that.
4. **Own your library.** No phone-home, no accounts you don't control, no DRM. The server is yours.
5. **Progressive disclosure.** Simple by default, powerful on demand. The casual listener sees a clean interface. The power user gets batch editing, advanced filters, and keyboard shortcuts.
6. **Open source, free forever.** No freemium gating. No premium tier. Community-driven.

## Technology Foundation

| Layer | Choice | Why |
|-------|--------|-----|
| Runtime | PHP 8.5 + Swoole (async coroutines) | Worker reuse, persistent connections, sub-millisecond request routing |
| Framework | Symfony 8 | Mature DI, Messenger for CQRS, Doctrine ORM integration |
| Database | PostgreSQL 18 + PGroonga | Full-text search without external service |
| Cache/PubSub | Redis | Tag-aware cache, Messenger transport, SSE pub/sub |
| Frontend | React + TypeScript + Vite + Tailwind v4 | Fast DX, type-safe, design-system-ready |
| Native clients | Qt 6.12 on a C++ client core without Qt | libmpv playback and a TV mode; one set of client rules for Qt, SwiftUI and later apps |
| Transcoding | FFmpeg via Swoole CPU process pool | Non-blocking, bounded concurrency |
| API | REST + OpenAPI (Nelmio) → Orval codegen | Standard, documented, zero-drift typed client |
| Deployment | Docker Compose | Nginx + Swoole + PostgreSQL + Redis. Frontend dev server on host. |

## Key Metrics

*Targets, not readings. Playback reliability comes first.*

| Metric | Target | Why it matters | How to measure |
|--------|--------|----------------|----------------|
| Play-to-picture time | Music < 200 ms; movies, TV and disc titles < 10 s | Pressing Play must feel dependable before anything else matters | Browser checks: Play click to the player's first `playing` (`firstPlayingAfterLoadMs`); the worker's per-start timing log for the server side |
| Failed or stalled plays | Rare enough that a household never notices | A Play that never starts, stalls or leaves a worker busy undoes every other feature | Transcode session outcomes (failed, cancelled before playing, expired) and the player's error and stall reports |
| Search latency | < 100 ms p95 | Must feel instant, like local files | PGroonga query timing |

## Current State

**Pre-release, in daily use by the developer.** Music and movies are the main browser workflows; TV and disc backups are newer and less complete. Installation runs the published images or builds them from source, and the [README](README.md#current-status) records the verification limits.

- **Backend:** 22 bounded contexts under `src/`.
- **Video:** Movies, TV episodes and DVD/Blu-ray disc backups play in the browser through copy or encode delivery; disc backups also offer their authored menus (since 2026-12-02).
- **Native client:** The Qt client is the desktop app, with a TV mode beside it, and runs on Linux. Its macOS and Windows packages and the TV box have not run on real hardware.
- **Mobile:** A native Android app for phones, tablets and Android TV plays music, radio, films, series, audiobooks and podcasts online (`ui/android`). It has run on emulators only and is not released yet. A native HarmonyOS app is planned after it, and a native iOS app is planned.
- **Status:** Internal daily use on the developer's own instance. Not yet released.

## Near-Term Goals

Polish music and movies for daily use. Playback reliability comes first.

1. **Playback reliability** — music, movies, TV and disc titles start fast, never hang, never leave a worker busy, and seek and resume correctly.
2. **Great metadata** — music and movie metadata that needs no manual fixing, with excellent editing when it does.
3. **Music plays trouble-free** — gapless, correct stream handoff, queue persistence across sessions.
4. **Playlists look and work well.**
5. **TV and episodes** — the TV workflow at movie quality: episodic viewing, Skip Intro, next episode.
6. **Disc experience** — DVD and Blu-ray menus, chapters, subtitles and audio choices that feel like the real disc.

## Out of Scope

- Essentia: no plans, fixes, CI jobs or gates, with no end date
- User-generated content / upload flows
- Federation between Bånder instances
- Full compatibility with other products' client protocols. The approved Subsonic-compatible API is a bridge for independent music clients to a member's library, playlists and play queue; Bånder's own apps remain the primary client path.

_Resist a change when_ it would make another product's app the primary way people use their library instead of Bånder's own clients.
