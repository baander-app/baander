# Frontend, Browser, and Audio Testing

Use this page to run web unit tests and application browser checks against an
isolated preview, and to test the native Bånder Audio Core
codec. Use the focused guides for other browser checks:

- [Web audio testing](web-audio-testing.md): audio graph, spectrum and Equalizer calibration.
- [Authentication and typography harnesses](browser-harnesses.md): isolated transport and font checks.
- [Web store debugging](web-store-debugging.md): store isolation, tracing and historical captures.
- [The engine for books](../development/book-view.md#tests): places, turning, selection and layout of EPUB books.

## Frontend Testing

The web frontend uses Vitest:

```bash
cd ui/web
yarn test              # Run tests
yarn test:watch        # Watch mode
yarn test:coverage     # With coverage
```

In a development build, styled-components appends each rule to its `<style>`
element as a text node, and jsdom reparses the whole element after every
insertion. A first render therefore costs time quadratic in its rule count: on
CI the app shell's first render took about 4.5 seconds under coverage, close to
the 5-second test timeout. `vite.config.ts` sets `SC_DISABLE_SPEEDY=false` for
Vitest, so styled-components inserts each rule through the CSSOM, as production
builds do. The text of its `<style>` element is therefore empty in tests: read
injected rules from `document.styleSheets`, or render through `renderWithCss` in
`src/shared/theme/__tests__/css-text.tsx`.

For application browser tests, start this worktree's isolated preview and supply
its URL explicitly:

```bash
make preview-up
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless
```

The runner does not provision an app or fall back to `baander.test`. Preview source
media is read-only and writable state is isolated; workers use the snapshot from
`make preview-up`. The local `.test` preview names are the explicit exception to
the `baander.app` fixture rule for this application browser workflow. The
browser-auth, audio-graph, store-debug and typography suites bring their own
disposable servers and configurations, so this runner leaves them out.
See [Frontend Development](../development/frontend-development.md) for more details.

Give each preview one run at a time. The server fixtures work through `make exec`,
which holds the preview's lifecycle lock, so a second run against the same preview waits
for the first one's fixture and its tests time out. The specs also share the seeded
administrator: a theme that one spec saves reaches the open pages of another. To split
the suite, start a second preview from another worktree and give each half its own URL.
`live-updates/capacity.spec.ts` measures times, so it needs a host without other load,
and two cases of `live-updates/recovery.spec.ts` reload and restart the preview itself.

A spec that plays media signs in as a fixture user. The listening session belongs to the
account, and a page that goes away while it plays keeps the session, so playback as the
administrator depends on what ran before. `player/player.spec.ts` shows the pattern.

Chromium on the host aborts every open request with `net::ERR_NETWORK_CHANGED` when a
Docker container or network starts or stops, because that adds or removes a network
interface. On a host where other containers come and go, run the browsers in
Playwright's container, whose network namespace does not change. The container joins the
gateway's network and resolves the preview's name to the gateway:

```bash
url="$(make preview-url)"
gateway="$(docker ps --filter name=baander-development-gateway --format '{{.Names}}')"
network="${gateway%-gateway-1}"
address="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$network\").IPAddress}}" "$gateway")"
docker run -d --rm --init --name baander-browsers --network "$network" \
  --add-host "${url#https://}:$address" -p 127.0.0.1:38421:38421 \
  --user "$(id -u):$(id -g)" -e HOME=/tmp --shm-size 2g --security-opt label=disable \
  -v "$PWD/ui/web/node_modules:/tests/node_modules:ro" -w /tests \
  mcr.microsoft.com/playwright:v1.64.1-noble \
  node node_modules/playwright/cli.js run-server --port 38421 --host 0.0.0.0
PW_TEST_CONNECT_WS_ENDPOINT=ws://127.0.0.1:38421/ \
  PW_TEST_CONNECT_EXPOSE_NETWORK='<loopback>' E2E_BASE_URL="$url" \
  yarn --cwd ui/web e2e:headless --project=chromium
docker stop baander-browsers
```

The image's version is the one of `@playwright/test` in `ui/web/package.json`. A spec
that reads a downloaded file saves it with `saveAs()`, since `path()` names a file on
the browser's side.

The preview serves the app through the Vite dev server, where React's development
build alone can take more than 100 ms to answer an input. `playback-waiting.spec.ts`
therefore asserts its 100 ms acknowledgement checks only against a production build
and otherwise only reports the times. Build the app and pass the output directory's
absolute path as `E2E_PRODUCTION_BUNDLE`. The contexts the spec prepares with
`serveProductionBundle` from `tests/e2e/production-bundle.ts` then load that build in
place of the dev server's modules, while the preview still serves the page, the API
and the media. Rebuild after changing `ui/web/src`.

```bash
yarn --cwd ui/web vite build --outDir "$PWD/var/web-dist" --emptyOutDir
E2E_PRODUCTION_BUNDLE="$PWD/var/web-dist" E2E_BASE_URL="$(make preview-url)" \
  yarn --cwd ui/web e2e:headless tests/e2e/playback-destinations/playback-waiting.spec.ts
```

Checks that use the shared seeded administrator assign a fresh browser device
token to each context and remove only that run's device registrations after the
browsers close. The fixture verifies that `E2E_BASE_URL` matches this worktree's
managed preview. Cleanup also runs after test failure or logout; a cleanup failure
fails the run and retains its ownership manifest. Existing saved devices and
historical rows remain untouched. The lifecycle is described in the
[browser-test guide](../../../ui/web/tests/e2e/README.md#saved-browser-devices).

For focused styling checks against that preview, run:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/styling tests/e2e/settings/preferences.spec.ts tests/e2e/layout/layout.spec.ts
```

The styling suite uses the real login flow with a fresh server fixture user. The
`emptyCatalog` and `populatedCatalog` fixtures in `tests/e2e/styling/fixtures.ts`
create a fixture run and sign its admin in. They set `superAdmin` so administration
specs can reach views only a super admin sees.

The fresh account has no listening session or saved preferences. The preview's
own accounts therefore cannot change what a test sees. Deterministic catalog GET
fixtures cover empty and populated views without library scans or
authentication-store injection. The listening session accepts only songs the server
knows and answers 422 to any other, so the populated catalog puts its long and
non-Latin titles on three 30-second songs the fixture's `catalog` operation creates;
album and playlist IDs stay invented. Because every test starts and removes a fixture
run through the preview's fixture executor, the suite runs one worker at a time. Its DOM appearance
matrix checks all 32 mood/accent combinations; separate Settings tests exercise
saved preferences through the application. Playback and mocked command-palette cases
block service workers so the fixtures can intercept requests deterministically;
login remains real. Screenshots, geometry, keyboard focus, reduced-motion and
computed-contrast assertions cover selected routes, controls, overlays and viewport
sizes, not every application state. See the
[browser-test guide](../../../ui/web/tests/e2e/README.md) for scope and audio precautions.

The recessed music footer has a focused rendering check:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/styling/footer-material.spec.ts
```

It checks every mood/accent combination against pixels from the painted surface,
including the gradient, rather than treating the background as a flat color.
Samples come from the empty right padding at the labels' and controls' vertical
positions; artwork, glyph edges and shadow borders are excluded. This sampling
assumes the centerpiece's background varies vertically. A future horizontal or
localized reflection would require different sampling. The shared flat-background
contrast helper does not certify gradients.

The same spec captures desktop and narrow layouts with seek focus visible.
Geometry checks cover the compact footer height, vertical alignment and contained
controls. A desktop pixel check includes the lower lip when comparing the
centerpiece's top and bottom gaps. Review those captures at normal size to judge
the subtle recess and lower edge.
Browser pixels establish rendered contrast, not the near-black behavior of a
physical OLED panel; record hardware observations separately when available.

The footer specs sign in as a server fixture user and play that fixture's own song,
through the `pausedFooter` fixture in `tests/e2e/styling/footer-playback.ts`.

The well handoff between the footer and the sidebar notification pane has its own
spec:

```bash
E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless \
  tests/e2e/styling/well-handoff.spec.ts
```

It reads painted pixels at 390px and 1280px in the four moods. In the open pane it
samples the inset upper edge and the lower lip. In the footer centerpiece it samples
the empty right padding, which is shaded with a lip at rest and spans at most one
level while the pane is open; a flat face can span one level because the browser
dithers the gradient it is painted with. The spec also checks four things: label
contrast over the pane's shading and on the flat centerpiece; that the pane's fade
and the centerpiece's shading report the same duration and easing; that both are
immediate when reduced motion is requested; and that Escape returns focus to the
bell. A last case checks that the admin bell's outage entry, which holds no well, keeps
the muted text colour; it lists the entry at once with `listOutageEntry` from
`tests/e2e/live-updates/recovery-fixtures.ts`, without waiting the two counted minutes
the application waits.

`tests/e2e/settings/sign-in-conflict.spec.ts` signs one fixture user in on a second,
fresh browser while the first holds a listening session, and holds the second
browser's first read of the layout or player preferences for three seconds, so the
session's track or volume always arrives first. Preference writes stay real in both
browsers: a write refused for its stale version is one way a "Settings conflict"
dialog appears, and a stubbed write would hide it.

The codec has CTest suites:

```bash
cd packages/baander-audio-core
mkdir -p cmake-build && cd cmake-build && cmake .. -DCMAKE_BUILD_TYPE=Release && make && ctest
```

The CTest suites check the standard tables, the MDCT, bitstream coding,
decoder behaviour on hand-built and damaged streams, encode/decode roundtrips
at every sample rate and rate-control mode, rate control, the coding tools
(noise substitution, intensity stereo, TNS) in the encoder's streams, and
interoperability with FFmpeg's encoder and decoder when `ffmpeg` is on
`PATH`; the interop suite skips otherwise.
