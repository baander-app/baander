# Frontend Development

The web frontend lives in `ui/web/`. It is a single-page application built with React, TypeScript, and Vite, and it calls the backend API through a generated client.

## Package Manager

**Always use Yarn.** Never run `npm` commands in this project.

```bash
cd ui/web
yarn install
```

## Tech Stack

| Technology | Purpose |
|-----------|---------|
| React 19 | UI framework |
| TypeScript 6 | Type safety |
| Vite 8 | Build tool and dev server (HMR) |
| styled-components | Component styles and theme-driven CSS variables |
| TanStack Query v5 | Server state management (caching, refetching, mutations) |
| Zustand | Client-side UI state (stores for player, auth, etc.) |
| Orval | API client generation from OpenAPI spec |
| Axios | HTTP client (used by generated Orval client) |
| React Router v7 | Client-side routing |
| Radix UI | Accessible headless UI primitives |
| Shared UI primitives | Project components built on Radix UI and styled-components |
| cmdk | Command palette component |
| Lucide React + @lucide/lab | Icon library |
| i18next | Internationalization |
| Sonner | Toast notifications |
| @dnd-kit | Drag-and-drop (sortable lists, playlists) |
| @tanstack/react-virtual | Virtualized lists and grids (required for collections > 50 items) |
| hls.js, dash.js | Adaptive HLS and DASH playback, each loaded with the first stream that needs it |
| three | WebGL 3D rendering for audio visualizers |
| @fontsource-variable/* | Self-hosted Geist and Noto variable font families |

## Project Structure

```
ui/web/
├── src/
│   ├── main.tsx                  # App entry point
│   ├── App.tsx                   # Root component, router setup
│   ├── index.css                 # Generated design-token CSS imports
│   ├── features/                 # Feature modules (one per domain)
│   │   ├── admin/                #   Admin panel
│   │   ├── auth/                 #   Login, registration, protected routes
│   │   ├── catalog/              #   Artists, albums, songs, genres, search
│   │   ├── concerts/             #   Concert videos
│   │   ├── equalizer/            #   Audio equalizer
│   │   ├── layout/               #   App shell, sidebar, header
│   │   ├── library/              #   Library selection and management
│   │   ├── movies/               #   Movies and adaptive playback
│   │   ├── notification/         #   In-app notifications and push subscriptions
│   │   ├── player/               #   Audio/video playback, controls, equalizer
│   │   ├── playlist/             #   Playlist management
│   │   ├── podcasts/             #   Podcast shows and episodes
│   │   ├── radio/                #   Internet radio stations
│   │   ├── reading/              #   Magazines, newspapers and comics, and the reader
│   │   ├── session/              #   Devices, playback sessions, and party mode
│   │   ├── settings/             #   User settings and preferences
│   │   ├── tv/                   #   TV shows, seasons, and episodes
│   │   └── visualizer/           #   Real-time audio visualizers
│   └── shared/                   # Cross-feature shared code
│       ├── api-client/           #   Generated API client + Axios instance
│       │   ├── axios-instance.ts #   Custom Axios configuration
│       │   └── gen/endpoints/    #   Orval-generated hooks and types
│       ├── auth/                 #   IndexedDB credential store and DPoP lifecycle
│       ├── components/           #   Shared UI components
│       │   ├── ui/               #   Shared primitives (Button, Dialog, etc.)
│       │   ├── ErrorBoundary.tsx
│       │   ├── LoadingSkeleton.tsx
│       │   └── ...
│       ├── crypto/               #   Web Crypto and DPoP helpers
│       ├── drafts/               #   Unsaved edit draft retention
│       ├── hooks/                #   Shared React hooks
│       ├── i18n/                 #   Translation files and config
│       ├── lib/                  #   Shared utilities
│       ├── live/                 #   Live-update WebSocket and recovery coordinator
│       ├── stores/               #   Store wrappers (withStoreDebug, withNoopGuard, storage)
│       ├── theme/                #   ThemeProvider, GlobalStyles, textRole, theme resolution
│       ├── typography/           #   ContentText and script-aware typography
│       └── utils/                #   Formatting and domain helpers
├── tests/                        # Additional tests, setup, performance, browser suites
│   ├── setup.ts                  # Vitest global setup
│   ├── e2e/                      #   Playwright application and standalone browser suites
│   ├── features/                 #   Feature-level tests
│   ├── live-updates/             #   Live-update protocol, census, and recovery tests
│   ├── perf/                     #   Performance benchmarks
│   ├── shared/                   #   Shared component tests
│   └── typography/               #   Typography census and script rules
├── orval.config.ts               # Orval code generation config
├── vite.config.ts                # Vite build and dev server config
├── vitest.perf.config.ts         # Separate config for perf tests
├── tsconfig.json                 # TypeScript project references
├── components.json               # shadcn component configuration
└── package.json
```

A feature module uses the directories it needs from this set:

```
features/<name>/
├── components/     # Feature-specific React components
├── pages/          # Route-level page components
├── hooks/          # Feature-specific React hooks
├── services/       # Business logic, workers, external integrations
└── stores/         # Zustand stores (optional, for complex UI state)
```

Features may also have API modules, views, utilities, and colocated `__tests__/`.
[Frontend rules](../../../.agents/rules/frontend.md)
describe implementation conventions; [the design language](../../../ui/DESIGN.md)
defines the product's layout, interaction, accessibility, and visual requirements.
Use existing shared primitives and theme tokens rather than introducing Tailwind
utilities or copying current deviations from the design contract.

Each route in `src/features/layout/routes.tsx` names its page in `handle.title`, which
becomes the title of the browser tab. A page that shows one item calls
`useDocumentTitle` from `@/shared/hooks/use-document-title` with the name of the item.
`tests/features/layout/routes.test.tsx` fails for a route without a name.

## Dev Server

```bash
make preview-up
make preview-url
```

The preview runs Vite with HMR behind its HTTPS hostname. Follow the one-time host
setup in [Development Environment](../getting-started/development-environment.md) first,
then edit `ui/web/` in this worktree and open the URL returned by `make preview-url`. The preview's
web source is live; its immutable worker snapshot refreshes on `make preview-up`.

## Build

```bash
cd ui/web && yarn build
```

The build runs `yarn typecheck`, then `vite build`. Type checking covers the app and the streaming worker's separate TypeScript configuration. The output goes to `public/`, which the Symfony backend serves in production.

Beside each script, style sheet and WebAssembly module of 1 KB or more, the build stores a
Brotli and a gzip copy. The web server's static file handler sends the copy that the
browser's `Accept-Encoding` allows, so a gateway in front of it needs no compression of
its own.

Every visitor waits for the start files, the script and style sheet named in
`public/.vite/entrypoints.json`. Three parts of the app therefore load later:

- The admin pages, through the `lazy` routes in `src/features/layout/routes.tsx` and
  `src/features/admin/admin-area.ts`. An open page can ask for a file that an update has
  removed; such a route throws a `PageCodeError` and needs a parent with an
  `errorElement`. The parent must not be `lazy` itself: React Router shows no error
  element on a route whose own code failed to load.
- The reader of the Reading pages, through a `lazy` route of the same kind.
- The `@font-face` rules of the Chinese, Japanese and Korean fonts, after the first
  render.

`node scripts/verify-build.mjs` checks the build in `public/`: every file that the entry
points name exists, the stored copies of the start files match them, and the start files
take at most 560 kB in Brotli. Move a page that few people open into a chunk of its own
before you raise that budget.

## Scripts

| Command | Description |
|---------|-------------|
| `yarn dev` | Start Vite dev server with HMR |
| `yarn build` | Type check and production build |
| `yarn typecheck` | Check the app and streaming worker (`tsc -b && tsc -p tsconfig.worker.json`) |
| `yarn lint` | Run ESLint |
| `yarn preview` | Preview the production build locally |
| `yarn test` | Run all tests once |
| `yarn test:watch` | Run tests in watch mode |
| `yarn test:coverage` | Run tests with coverage report |
| `yarn test:perf` | Run performance benchmarks |
| `yarn generate` | Regenerate the API client from OpenAPI spec |
| `yarn generate:check` | Regenerate the API client and verify no uncommitted diff remains |
| `yarn test:browser-auth` | Run the Playwright browser authentication and DPoP transport suite |
| `yarn test:audio-graph` | Run the Playwright Web Audio graph and media recovery suite |
| `yarn test:store-debug` | Run the Playwright store isolation and debugger suite |
| `yarn test:typography` | Run the Playwright multi-script typography suite |
| `yarn test:push` | Run the Playwright push notification suite |
| `yarn e2e` | Run Playwright headed against an explicitly configured disposable app |
| `yarn e2e:headless` | Run Playwright against an explicitly configured disposable app |
| `yarn e2e:ui` | Open Playwright UI mode against an explicitly configured disposable app |
| `yarn e2e:debug` | Run Playwright in debug mode against an explicitly configured disposable app |

## API Client Generation

Orval reads the backend's OpenAPI spec (`openapi.json`) and generates typed React Query hooks and TypeScript types from it.

```bash
cd ui/web && yarn generate
```

Configuration is in `orval.config.ts`:

- **Input**: `openapi.json` at the project root (exported by the backend via Nelmio ApiDoc)
- **Output**: `src/shared/api-client/gen/endpoints/index.ts`
- **Client mode**: `react-query` (generates TanStack Query hooks)
- **HTTP layer**: Uses a custom Axios instance from `src/shared/api-client/axios-instance.ts`

Regenerate the client after a backend API change, such as a new endpoint or a changed request or response schema. The generated file is committed to version control.

## State Management

| Concern | Tool | When to use |
|---------|------|-------------|
| Server state (API data) | TanStack Query | Fetching, caching, mutating backend data |
| Client UI state | Zustand | Complex cross-component state (auth, player) |
| Local component state | React `useState`/`useReducer` | Component-scoped state |

### TanStack Query

The generated Orval hooks wrap TanStack Query. Use them directly in components:

```tsx
import { useGetArtistIndex } from '@/shared/api-client/gen/endpoints';

function ArtistsList() {
  const { data, isLoading } = useGetArtistIndex({ page: 1 });
  // ...
}
```

### Zustand Stores

Feature stores live in `features/<name>/stores/`. Create a store when many components share the state or it needs to outlive a component:

- Wrap store creators with outermost `withStoreDebug` from `@/shared/stores/` for opt-in development tracing.
- For persisted stores, use `withNoopGuard` inside `persist` and `createSelectiveJSONStorage` from `@/shared/stores/` with an explicit `partialize` projection that excludes DOM references and transient state.
- Keep the high-frequency playback clocks in `player-time-tracker` outside durable Zustand state: one for songs, and one for the time in a book or an episode.
- Authentication credentials and non-exportable DPoP keys use their own IndexedDB lifecycle (`features/auth/stores/auth-store.ts` and `src/shared/auth/`) rather than `localStorage`.

## Books and episodes in the player

The player bar shows a book or an episode while the playback session holds one ([Session](../contexts/session.md)). A page starts it with one call and needs no player state of its own:

```ts
import { playSpokenItem } from '@/features/player/services/spoken-controls'

playSpokenItem(book.publicId)        // where the member stopped, moved back by the length of the pause
playSpokenItem(book.publicId, 1200)  // at a time in the book, such as the start of a chapter
```

| Module of `features/player` | What it does |
|---|---|
| `services/spoken-controls.ts` | What a listener does: play, pause, skip, chapters, speed, sleep timer, back to the music. Each becomes a request to the session, so it also steers another device |
| `services/spoken-player.ts` | Plays the item in this tab, through the two audio elements of the music player: the next file loads in one while the other plays |
| `services/spoken-playback-adapter.ts` | Carries out the session's commands with it. Registering it is what gives the browser the capability `spoken` |
| `hooks/use-spoken-session.ts` | Shows what the session holds, and counts the time of another device on at its rate |
| `services/listening-reporter.ts` | Reports the position after 30 seconds of play, on pause and seek and at the end, later when the server was out of reach, and from a request signed ahead when the page goes away |
| `services/audiobook-positions.ts` | Reads and writes positions and speeds of audiobooks, behind the interface `ListeningPositions` |
| `stores/spoken-store.ts` | The open item, whether it plays, its rate and the sleep timer. `useSpokenTime()` has the time |

- `shownPlayer` is what the keyboard shortcuts control: the open book, or else the songs.
- A start or a resume asks the server for the member's place first. `requestPlayback()` announces what the listener does (`onListenerAction()`), and that ends a start that still waits. What a player tells by itself, such as the end of a book, goes through `sendPlaybackIntent()` and ends nothing.
- The length that a browser finds for a file differs from the server's by some milliseconds. An element at its end therefore counts as ended, whatever its time says: `play()` would begin the file again.
- An element reports a refusal of the server, such as an address that has expired after a day or a copy that failed, like a format that the browser does not know. The player therefore negotiates once more, and tells the server that the browser refused a source only when the same one is refused twice within a minute.
- The server needs longer than a command lives to copy or convert a long file. The player then answers the command as carried out, shows "Preparing…", stays silent and reports nothing until it can play at the member's position.
- Play starts in this tab when the active device cannot play books. The session moves here with the book in one transfer, so nothing else is heard.

## Icons

Use **only** `lucide-react` and `@lucide/lab`. No other icon libraries are permitted.

```tsx
import { Play, Pause, Heart } from 'lucide-react';
import { IconName } from '@lucide/lab';
```

## Path Aliases

Configured in `vite.config.ts` and `tsconfig.json`:

| Alias | Resolves to |
|-------|-------------|
| `@/` | `src/` |
| `@/shared` | `src/shared/` |

## Testing

Vitest runs in jsdom. Tests live both beside the implementation under `src/` (including `__tests__/`) and in `ui/web/tests/`. The configuration is in `vite.config.ts`; it excludes the separate Playwright suite under `tests/e2e/`.

```bash
cd ui/web && yarn test           # Run all tests once
cd ui/web && yarn test:watch     # Watch mode
cd ui/web && yarn test:coverage  # With coverage report
```

### Testing Stack

| Library | Purpose |
|---------|---------|
| Vitest | Test runner |
| jsdom | Browser environment simulation |
| @testing-library/react | Component rendering and interaction |
| @testing-library/user-event | Simulating user input |
| @testing-library/jest-dom | DOM assertion matchers |
| axios-mock-adapter | Mocking API requests |

### Setup

Global test setup is in `tests/setup.ts`, which runs before every test suite and configures matchers and mocks.

Playwright uses `tests/e2e/playwright.config.ts`. Set `E2E_BASE_URL` to an
isolated preview before running `yarn e2e:headless`:

```bash
make preview-up
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless
```

The script does not provision the app. Follow the test-domain and isolation requirements in
[AGENTS.md](../../../AGENTS.md). Browser tests are separate from the CI web step's
lint, Vitest, build, and build-verification checks.

## Component Library

Shared UI components live in `src/shared/components/ui/`. Their current styling uses styled-components; components such as dialogs and menus retain Radix behavior. They include:

Button, Card, Dialog, Sheet, Dropdown Menu, Context Menu, Command, Input, InputGroup, Textarea, Select, Slider, Switch, Tabs, Toggle, Tooltip, Scroll Area, Skeleton, Separator, Badge, Table, Toast (Sonner), and custom components like `DndSortable`, `FilterBar`, and `SortSelect`.

Theme resolution and global CSS variables live in `src/shared/theme/`; generated
design-token CSS is imported by `src/index.css`. Set interface typography with
`textRole(role)` from `@/shared/theme` and user/catalog content titles with
`ContentText` from `@/shared/typography` (passing the item's stored language and
choosing the tag via the `element` prop rather than `as`). `tests/typography/census.test.ts`
rejects literal font sizes, light weights, literal letter-spacing, and unapproved font
families. The retained `components.json`
contains shadcn generation metadata; it does not mean the current build uses
Tailwind. Read the actual primitive before changing its variants or behavior.

## Backend Integration

For authentication and endpoint contracts, see [Auth](../contexts/auth.md) and
[API Reference](api-reference.md). See [Live Updates](../architecture/live-updates.md) and
[Real-Time Patterns](../architecture/real-time-patterns.md)
for WebSocket and live synchronization, and [AGENTS.md](../../../AGENTS.md) for agent instructions.
