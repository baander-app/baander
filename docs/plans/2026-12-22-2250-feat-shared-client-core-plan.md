---
title: Shared Client Core - Plan
type: feat
date: 2026-12-22
topic: shared-client-core
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Shared Client Core - Plan

## Goal Capsule

- **Objective:** a new Bånder client, first the SwiftUI app for Apple TV, gets sign-in, browsing, playback, parties and settings that behave like the Qt client's without writing those rules again, and a rule corrected once is corrected in every client.
- **Means:** a C++ library without Qt that holds the clients' domain rules, moved out of `ui/qt` part by part (KTD1, KTD6).
- **Product authority:** the owner's request and decisions of 2026-12-22, recorded under Key Decisions.
- **Authority:** AGENTS.md and the rules it names, then the Product Contract, then the Key Technical Decisions.
- **Stop conditions:**
  - A unit needs a change to an API answer, a socket message or an OAuth scope: record it as an open item in `ROADMAP.md` and skip that part.
  - A move would remove or narrow a capability of the Qt client.
  - A move would make stored sessions, keys, downloads or settings of an existing client unreadable.
- **Execution profile:** no pull requests. Each unit lands on `master` as one or more verified commits and is pushed to `origin` and `baander-github`. The Qt client stays installable after every landing.
- **Who finishes:** `ce-work` implements. `ce-simplify-code` runs after each phase and `ce-code-review` before the feature is declared complete.

---

## Product Contract

### Summary

The Qt client's rules move into `packages/baander-client-core`, a C++ library that builds and is tested without Qt. The Qt app keeps its screens, windows, networking, key stores and players, and calls the library directly. Clients in Swift, Kotlin and C# use a small C interface on top of it. The move goes area by area, and after each area the Qt client works as before.

### Problem Frame

The planned Apple TV app cannot be written in Qt. Today every client rule is tied to Qt: 45,000 lines of C++ in `ui/qt/src` use Qt types throughout, and the desktop shell holds more rules in QML, where 118 files call server routes directly. An Apple TV app would have to write all of it again, and a later iOS, Android or Windows app a third time.

The two shells of the Qt client already show what happens then. They disagree on which season a series opens at, on the name of season 0, on how a length is written, and on what happens when two devices change the player settings at once.

### Key Decisions

- **Core before the remaining Qt features** (session-settled: user-directed — chosen over finishing the party dialogs and the windowed film player first: they would be written twice). Governs R3, R9.
- **Each app supplies networking, secure key storage and the player** (session-settled: user-directed — chosen over a core with its own HTTP and WebSocket library: Apple's own networking, Keychain and player stay usable). Governs R4.
- **A small C interface for other languages; the Qt app uses the C++ directly** (session-settled: user-directed — chosen over Swift calling the C++ directly: it depends on Swift's evolving C++ support and does not help other languages). Governs R5.
- **The Apple TV app is for a household** (session-settled: user-approved — chosen over one signed-in account, which would leave everyone at the TV sharing one history, and over the user profiles of the Apple TV itself: the Qt client's TV mode already works this way). The app opens with a member picker, each person pairs by approving a code on their phone, and a PIN is optional. Governs R12.
- **One answer where the two shells disagree.** Each case is settled in U17 to U19. Governs R8.

### Requirements

**The library**

- R1. The core builds and passes its tests on a machine without Qt.
- R2. A program written in C can sign in, read the library, receive live updates and drive playback through the core, using only the public C header.
- R3. The core holds every rule that two clients would share: sessions and tokens, what is asked of the server and how its answers are read, the states of playback, queues, parties, downloads and household members, what a member may do, and the facts and sentences a screen shows. Drawing, navigation, input, windows, decoding and operating system services stay in the apps.
- R4. The core makes no operating system call for networking, files, keys, time or playback. It asks the app through the platform services of KTD4.
- R5. Swift, Kotlin and C# clients use the C interface. The Qt client uses the C++ classes.

- R12. A client in another language can be a household's: through the C interface it lists the members, pairs one by code, switches between them, sets and checks PINs, signs a member out, and reads and plays as the active member. It gets this from the same rules as the Qt client's TV mode.

**The Qt client during and after the move**

- R6. After every landing the Qt client has the same features, screens and server requests as before. Its QML keeps the properties, functions and signals it uses until phase 4 replaces them.
- R7. Sessions, keys, members, PINs, downloads, queues and settings stored by an existing Qt client stay valid.
- R8. A rule has one implementation. A failure has one code and one sentence, which every client shows.
- R9. New client rules are written in the core. The Qt app gains no new server route outside the core.

**Security**

- R10. Tokens, keys and PIN records reach storage only through the private storage service. Credentials and signed media addresses appear in no log line.
- R11. The core sends credentials only to the origin of the signed-in server.

### Success Criteria

- The Swift package in `packages/baander-client-core/swift` signs in, lists albums and follows a playback session in its own tests on macOS, and compiles for tvOS, without any rule written in Swift.
- The same package pairs two members by code, locks one with a PIN, and switches between them in its tests.
- `ui/qt/src` and `ui/qt/qml` contain no server route.

### Scope Boundaries

**Deferred to Follow-Up Work**

- The Apple TV app itself, its adapters for `URLSession`, Keychain and `AVPlayer`, and its publishing.
- Bindings for Kotlin and C#. The C interface follows the rules those languages need (KTD9).

**Considered and not built**

- The web app and Electron keep their TypeScript. Compiling the core to WebAssembly would change a client that works; a wish to retire the web rules would reopen this.
- A plugin or generator for typed bindings. The C interface carries JSON, so a new operation needs no new C function. A second binding with many hand-written types would reopen this.
- Separate inputs for an app that is put to sleep. tvOS suspends an app within seconds, and stopping and starting the live connection by name covers that. State that must be written at that moment would reopen this.
- Asynchronous signing. Every current key store and the Secure Enclave API sign synchronously. A key store that asks the person before each signature would reopen this.
- `ui/rn` and Essentia stay out of scope.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **One static library, `packages/baander-client-core`, in the namespace `baander::client`.** It has its own CMake project beside `packages/baander-audio-core`, and `ui/qt` adds it with `add_subdirectory`, tests included.
- KTD2. **C++23 without the parts Apple's toolchain lacks.** GCC with libstdc++ and Clang with libc++ both build it on Linux from U1 on. `std::move_only_function`, `std::generator`, `std::function_ref` and reflection are unavailable on Apple platforms, and `std::from_chars` for floating point needs tvOS 26, so the core uses none of them. The Qt app stays at C++26.
- KTD3. **Plain value types.** Text is UTF-8 in `std::string`, bytes are `std::string`, times are `std::chrono` values. JSON is the core's own value type `Json`: an accessor of the wrong type returns the default, equality is deep and ignores key order, 64-bit integers survive, and output is compact with sorted keys, as `QJsonValue` behaves today. nlohmann/json 3.12 parses and prints numbers inside one source file and appears in no header.
- KTD4. **Platform services are abstract classes the app implements** (session-settled: user-directed — chosen over a core that brings its own networking: see Key Decisions). High-Level Technical Design lists them. The core has no global state, so one process can hold several signed-in accounts.
- KTD5. **One thread, one loop.** All calls into the core and all callbacks out of it happen on the thread that runs its `Loop`. `Loop` holds the task queue and the timers and needs from the app only two clocks and one wake-up. The Qt app, the C interface and the tests run the same `Loop`; tests move its clock by hand. An answer never arrives inside the call that asked for it, and an object that is gone receives none. Functions without state, such as the loudness measurement, may run on any thread.
- KTD6. **The Qt classes become adapters, one area at a time.** A class whose rules move keeps its name, properties, functions and signals when QML or unmoved C++ uses it, and only converts types and forwards. A class that nobody else uses is deleted. QML changes only in phases 4 and 5.
- KTD7. **Tests move with their rules.** Core tests use doctest, in-memory platform services and the manual clock, and wait for nothing. A Qt test stays when it covers an adapter, real sockets, libmpv or QML. Until a class has moved whole, its Qt test keeps running against the adapter.
- KTD8. **The player is one interface with optional abilities.** The core commands items by id and receives events with that id. Abilities that `AVPlayer` lacks (live filter chain, exclusive output, exact gapless playback, audio delay, external subtitle files, output devices, analysis) are asked for before use, and the rules work without them.
- KTD9. **The C interface carries JSON messages** (session-settled: user-directed — chosen over Swift calling the C++ directly: see Key Decisions). The app creates a client with a table of platform functions, calls named operations, watches named states, and gets one stream of ordered events. A call and an event may carry one body of bytes with its media type beside the JSON, for artwork and uploads. Every entry only queues work; the core works and calls the app inside `run`, so a call from within a callback is safe. Strings carry a length, tables start with a size, completions carry an id and a late one does nothing, and no exception crosses the boundary. `destroy` cancels every open request, socket and wake-up through the app's table, then releases the app's data once; the handle is invalid afterwards.
- KTD10. **Reads, actions and states have names.** One registry in the core maps a name such as `playlists.rename` to its operation. QML in phases 4 and 5 and the C interface both use it, so a client never holds a route.
- KTD11. **Failures and labels carry a code and an English sentence from the core.** The clients are English today; the code lets a later client translate.
- KTD12. **Two checks hold the boundary.** The core's include check allows the standard library, the core, `third_party` and the loudness meter of `packages/baander-audio-core` only. A route check on `ui/qt` keeps a list of files that still contain server routes, fails when a file is added or its count grows, and ends empty.

### High-Level Technical Design

The layers. Arrows show who calls whom; the core reaches an app only through the platform services.

```mermaid
flowchart TB
  QML[Qt screens in QML] --> QA[Qt adapters: QObject classes]
  QA --> CORE[Client core, C++23]
  SW[SwiftUI screens] --> SP[Swift package]
  SP --> CI[C interface: JSON messages]
  CI --> CORE
  CORE --> PS{{Platform services}}
  PS --> QS[Qt: QNetworkAccessManager, QWebSocket, TPM and key files, libmpv]
  PS --> AS[Apple: URLSession, Keychain, AVPlayer]
  CORE --> AC[baander-audio-core: loudness meter]
```

The platform services an app supplies:

| Service | What the core asks | Notes |
|---|---|---|
| Host of the loop | monotonic time that counts sleep, wall time, random bytes, "wake me at T" | one timer; a new request replaces the old |
| HTTP | start a request, cancel it; the head comes back, then the whole body | inactivity timeout, size limit, redirects on or off per request. A request may name a sink of the app, such as a file at an offset or a player's byte source: the app waits after the head until the core says go on, then moves the body at the sink's pace and reports progress and the end. These bytes do not pass through the core. |
| WebSocket | open with origin and size limit, send text, close | open, text, closed and failed come back |
| Keys | create, load, remove, sign bytes, public JWK, algorithm | EdDSA or ES256; a missing key is its own failure |
| Storage | read, write whole, remove, list by name | three kinds: private, durable and small, cache that may vanish; a missing entry and a failed read are different answers |
| Player | KTD8 | supplied from U10 on |
| Files for downloads | a sink at an offset, hash, free space, rename | absent on a platform without lasting storage, which turns downloads off |
| PIN hashing | Argon2id with given parameters | only for household members |
| Log | one line with a level | R10 |

A request from a Swift screen. Work happens only inside `run`.

```mermaid
sequenceDiagram
  participant S as Swift
  participant C as C interface
  participant K as Core
  participant A as App networking
  S->>C: call(id, "library.albums", params)
  C-->>S: returns at once, asks for a wake-up
  S->>C: run()
  C->>K: read albums
  K->>K: refresh the token once when it is due
  K->>A: http_start(request 7, signed proof)
  A-->>C: http_head, http_body (request 7)
  S->>C: run()
  C->>K: answer
  K-->>S: event {reply id, value or failure}
```

How one area moves while the Qt client keeps working:

```mermaid
flowchart LR
  A[Rules in Qt class] --> B[Port rules and their tests to the core]
  B --> C[Qt class forwards to the core]
  C --> D{Used by QML or unmoved C++?}
  D -->|yes| E[Stays as adapter]
  D -->|no| F[Deleted]
```

### Assumptions

- Of the two open parts of the [desktop parity plan](2026-12-22-1725-feat-qt-desktop-parity-plan.md), the windowed film player starts when phase 2 has landed, because it needs only playback. The party dialogs start when U25 (party rooms) has landed and use its named operations. Earlier they would need routes in QML, which U25 would replace.
- The lowest Apple target is tvOS 17 with the current Xcode. The build job on a macOS runner proves it.
- The core supplies the same English sentences the desktop shell shows today. Where Qt's transport text appeared (`Error transferring …`), the server's message replaces it.

### Sequencing

Phases run in the owner's order: sign-in, API and live updates; playback, queue and parties; downloads; library and settings logic now in QML; admin. Within a phase, units without a mutual dependency run in parallel.

- Phase 1: U1 → U2 → U3, U5 in parallel → U4 → U6.
- Phase 2: U7, and U8 after U3 and U5 → U9, U10 → U11 → U12 → U13 → U14. Then the windowed film player.
- U26 follows U14 and U16, and U27 follows U26 and the rest of U14.
- Phase 3: U15.
- Phase 4: U16 → U17 and U25 in parallel → U18, U19, U20, U21 in parallel. The party dialogs follow U25.
- Phase 5: U22, U23 → U24.

### Risks

| Risk | Answer |
|---|---|
| A moved rule changes behaviour unseen | The Qt tests of a class pass unchanged before and after it forwards to the core. Where the code holds a deliberate behaviour without a Qt test, that test is written first and passes on the present class. The core's tests cover the same cases. |
| Order of events differs between Qt's loop and the core's | The adapters keep Qt's order where a test covers it: `tokensChanged` before the waiting requests, transfer events only after the call returned. |
| Sign-in or session loss for the owner's installed client | R7 has a test with files written by the client before the move. The previous binary is kept until the new one has started with them. |
| The core compiles on Linux and fails on Apple platforms | Clang with libc++ on Linux from U1, the macOS and tvOS job from U6. |
| The player interface is shaped with libmpv and a fake player only | The abilities of KTD8 name what `AVPlayer` lacks. The Apple TV app begins with its player adapter, and the player part of the C interface may change until that adapter works. |
| Conversions between Qt and core types cost time on large pages | Adapters convert only when the core reports a change. U16 measures a page of 1,000 rows against the present code. |

### Sources

- Inventories of `ui/qt` at `5f8a99ee6`: 15,785 lines in `src/core`, 16,498 in `src/playback`, 5,258 in `src/app`, 4,617 in `src/desktop`, 1,338 in `src/downloads`; QML names 412 route strings in 118 files.
- [Realm Core's C interface](https://github.com/realm/realm-core/blob/master/src/realm.h) takes HTTP, WebSocket, timers and scheduler from the app, as planned here. Its recorded faults, [a timer freed twice](https://github.com/realm/realm-core/issues/6993) and [deadlocks from calls inside a callback](https://github.com/realm/realm-core/issues/7183), are the reason for the ids and the queued entries of KTD9.
- [TDLib's JSON interface](https://github.com/tdlib/td/blob/master/td/telegram/td_json_client.h) and [mpv's client interface](https://github.com/mpv-player/mpv/blob/master/include/mpv/client.h) show the ordered event stream and the wake-up.
- [Apple's C++ support](https://developer.apple.com/xcode/cpp/) and [libc++ availability](https://github.com/llvm/llvm-project/blob/main/libcxx/include/__configuration/availability.h) for KTD2.
- [tvOS limits lasting local storage](https://developer.apple.com/documentation/foundation/userdefaults/sizelimitexceedednotification) to about 500 KB of preferences, hence the three kinds of storage. [The Secure Enclave](https://developer.apple.com/documentation/cryptokit/secureenclave) has P-256 and no Ed25519, hence ES256.

---

## Output Structure

```text
packages/baander-client-core/
  CMakeLists.txt
  README.md
  include/baander/client/      C++ headers by area: base, platform, api, auth, live, media, playback, party, members, downloads, library, settings, admin
  include/baander_client.h     C interface (U6)
  src/                         same areas; src/c for the C interface
  third_party/                 nlohmann/json, doctest, qrcodegen, with licences
  tests/                       same areas; tests/support for the in-memory services and the fake server
  tests/c/                     a C program against the C interface
  swift/                       Swift package (U6)
  scripts/                     include check
ui/qt/src/core/bridge/         conversions and the Qt implementations of the platform services
```

---

## Implementation Units

| Unit | Title | Key files | Depends on |
|---|---|---|---|
| U1 | Package, base types and the DPoP proof | `packages/baander-client-core`, `ui/qt/src/core/bridge` | - |
| U2 | API client and failures | `src/api`, `ui/qt/src/core/api_client.*` | U1 |
| U3 | Storage, key choice, stored sessions and members, pending logouts | `src/auth`, `ui/qt/src/desktop` | U2 |
| U4 | Sign-in flows | `src/auth`, `ui/qt/src/desktop/desktop_auth_controller.*` | U3 |
| U5 | Live socket and live updates | `src/live` | U2 |
| U6 | C interface, Swift package, Apple build | `include/baander_client.h`, `swift` | U4, U5 |
| U7 | Media rules without a player | `src/media` | U2 |
| U8 | Queue, authority and playback session | `src/playback` | U3, U5 |
| U9 | Parties | `src/party` | U8 |
| U10 | Player interface and music playback | `src/playback` | U7, U8 |
| U11 | Video playback | `src/playback` | U3, U10 |
| U12 | Disc menus | `src/playback` | U5, U11 |
| U13 | Coordination of playback | `src/playback`, `ui/qt/src/app` | U9, U11, U12 |
| U14 | Household members | `src/members` | U4, U13 |
| U15 | Downloads | `src/downloads` | U3, U7 |
| U16 | Named reads and actions | `src/library`, `ui/qt/src/desktop` | U5, U13 |
| U17 | Music, movie, TV and search facts | `src/library` | U16 |
| U18 | Playlists, lyrics, radio, notifications | `src/library` | U17 |
| U19 | Settings, account and equalizer | `src/settings` | U17 |
| U20 | Download pages | `src/downloads` | U15, U17 |
| U21 | Metadata editing and matching | `src/library` | U17 |
| U22 | Admin: people, clients and libraries | `src/admin` | U21 |
| U23 | Admin: operations | `src/admin` | U16 |
| U24 | Close-out | `ui/qt`, docs | all |
| U25 | Party rooms | `src/party` | U9, U16 |
| U26 | A household's client for other languages | `src/app`, `src/c`, `swift` | U14, U16 |
| U27 | A household that plays | `src/app`, `src/members`, `src/c`, `swift` | U13, U14, U26 |

### Phase 1: sign-in, API client, live updates

### U1. Package, base types and the DPoP proof

- **Goal:** the library exists, builds without Qt on two compilers, and its first rule runs in the Qt client.
- **Requirements:** R1, R3, R4, R7; KTD1 to KTD6, KTD12.
- **Dependencies:** none.
- **Files:**
  - Create `packages/baander-client-core/CMakeLists.txt`, `README.md`, `scripts/check-includes.mjs`, `third_party/`.
  - Create `src/base/` and `include/baander/client/base/`: `json`, `loop`, `timer`, `signal`, `scope`, `url`, `encoding` (base64url), `sha256`, `uuid`, `text`; `include/baander/client/platform/`: `keys`, `log`; `src/auth/`: `dpop_proof`, `signature_format`.
  - Create `tests/base/*_test.cpp`, `tests/auth/dpop_proof_test.cpp`, `tests/support/manual_host.h`, `tests/support/fake_keys.h`.
  - Create `ui/qt/src/core/bridge/convert.h`, `qt_loop_host.*`; modify `ui/qt/CMakeLists.txt`, `ui/qt/src/core/CMakeLists.txt`, `key_store.h`, `dpop_proof.*`, `file_key_store.*`, `ed25519_key.*`, `tpm_key_store.*`, `keychain_key_storage.*`, `wincred_key_storage.*`.
  - Delete `ui/qt/src/core/base64url.*`, `signature_format.*` once their callers use the core.
  - Create `docs-book/part-2-developer-guide/development/client-core.md` and `.agents/rules/client-core.md` with the rule of R9 and the layers, and name the rule in `AGENTS.md`. U6 and U16 add how a named operation is written.
  - Create `.github/workflows/client-core.yml`, modelled on `audio-core.yml`: Linux with GCC and with Clang and libc++, Windows with MSVC.
- **Approach:**
  1. `Loop` orders tasks first in, first out, and timers by due time, then by start. A timer that is stopped or restarted in the same turn does not fire for its old time. A repeating timer whose periods passed while the loop did not run, as during sleep, fires once and is next due one period later, as `QTimer` does.
  2. `Signal` tolerates connecting, disconnecting and deleting the sender while it calls its listeners. `Scope` belongs to an object, and callbacks made through it end with the object.
  3. `Url` covers what the client uses: resolving a path against the server, removing query and fragment, percent encoding and building a query.
  4. The Qt key stores implement the core's key interface, so `DpopKey` and `KeyStore` have one definition.
  5. A debug build stops when the core is called from a second thread.
- **Test scenarios:**
  - `Json`: `{"a":1}["b"].string()` is empty; `9007199254740993` survives parse and print; objects with the same members in another order are equal; invalid UTF-8 in a string is printed with the replacement character; input nested 10,000 deep is refused and does not overflow the stack.
  - `Loop`: a task posted by a task runs in the same `run`; a repeating timer fires once when the clock jumps three periods, and three times, in due order with another timer, when the clock stops at each due time; a timer stopped by an earlier task of the same turn does not fire.
  - `Signal`: a listener that disconnects itself, one that disconnects the next, and one that deletes the sender.
  - `Scope`: a callback of a deleted object does not run.
  - `Url`: resolves `/api/x?q=a%20b` against `https://baander.app:8443`; keeps a literal IPv6 host; the RFC 3986 reference examples.
  - `sha256` and base64url: the published test vectors.
  - DPoP proof: the cases of `tests/core/tst_dpop_proof.cpp`, with a fixed clock and a key that records what it signed.
  - Integration: the Qt test verifies a proof made with a real Ed25519 key, and loads a key file written before this unit.
- **Verification:** the core's tests pass with GCC and with Clang and libc++ in an image without Qt, and with the address and undefined-behaviour sanitizers. All Qt tests pass.

### U2. API client and failures

- **Goal:** requests, token refresh, nonces and error texts follow one set of rules for every client.
- **Requirements:** R3, R4, R8, R10, R11; KTD4, KTD5, KTD11.
- **Dependencies:** U1.
- **Files:**
  - Create `include/baander/client/platform/http.h`, `src/api/`: `api_client`, `failure`, `tokens`, `query`; `tests/api/*_test.cpp`; `tests/support/fake_http.h`.
  - Create `ui/qt/src/core/bridge/qt_http.*`; modify `ui/qt/src/core/api_client.*` (adapter), `ui/qt/src/desktop/desktop_error.*`, `ui/qt/src/desktop/desktop_api.*`, `ui/qt/src/app/desktop_image_provider.*`.
  - Move `ui/qt/tests/core/tst_api_client.cpp` cases; the Qt test keeps those about real sockets, streaming and cancelling.
- **Approach:**
  1. Keep: one refresh for all waiting requests, 30 s leeway, one retry after a nonce demand, one after a 401, the refusal when the account changed in between, and `tokensChanged` before the waiting requests go out.
  2. The answer says whether the server was reached, timed out or refused, so callers stop guessing from texts.
  3. An address of another origin is requested without credentials. A request that carries credentials, in a header or in its body, is sent with redirects off, and a 3xx answer is a failure that names the new address.
  4. The HTTP service supports sinks from the start. A demand for a nonce or a refused token is answered before the sink receives anything, so a stream is retried like any other request.
  5. The image provider asks from Qt's image thread today, while `ApiClient` lives on the main thread. It hands the request over and answers from there.
- **Test scenarios:**
  - Three requests with an expired token cause one refresh and then three requests with the new token; `tokensChanged` comes first.
  - A refused refresh fails all three with the server's reason and reports the rejection once.
  - A `use_dpop_nonce` answer is retried once with the nonce; a second one is returned.
  - The key changes while a refresh is out: the waiting requests fail with the account message and the late answer stores nothing.
  - A request without credentials answers after the call returned, not inside it.
  - Destroying the client during a request means no callback.
  - `Retry-After` as seconds and as a date; an answer that is not JSON; an empty body; the server's message wins over the general sentence.
  - An absolute address on another host carries neither `Authorization` nor `DPoP`.
  - A 307 answer to a sign-in, a refresh and a signed read causes no second request.
  - A request with a sink: nothing is written before the core says go on; an error answer arrives as a whole body and not in the sink.
  - Integration, Qt: `tst_api_client` streams a body in parts and a deleted stream aborts the reply; an image loads while the provider is called from another thread.
- **Verification:** all users of `ApiClient` in `ui/qt/src` compile unchanged except those named, and the Qt suite passes.

### U3. Storage, key choice, stored sessions and members, pending logouts

- **Goal:** where credentials live and how a session ends is decided in the core.
- **Requirements:** R3, R7, R10, R11; KTD4.
- **Dependencies:** U2.
- **Files:**
  - Create `include/baander/client/platform/storage.h`, `src/auth/`: `key_storage`, `session_store`, `member_store`, `pending_logouts`, `device_identity`; `tests/auth/*_test.cpp`; `tests/support/fake_storage.h`.
  - Create `ui/qt/src/core/bridge/qt_storage.*` over `secure_file.*`; modify `ui/qt/src/core/key_storage.*`, `device_identity.*`, `member_store.*`, `ui/qt/src/desktop/desktop_auth_store.*`, `pending_logouts.*`.
- **Approach:**
  1. Storage names map to the present file paths. The JSON inside keeps its form, except that the session and each member gain the origin of their server, as pending logouts have it.
  2. An entry without a server takes the configured address when it is first loaded. An entry of another server sends nothing and asks for a new sign-in; it works again when the address returns.
  3. The probe of the TPM stays with the Qt key store. Private entries keep mode 0600 and the checks of `secure_file`.
  4. The stored files that the tests of U3, U8 and U15 read are written by the client at `9ddaba4e4` for invented accounts, never copied from an installed client.
- **Test scenarios:**
  - A session file, a members file and a pending logout written by the client at `9ddaba4e4` are read unchanged.
  - A session and a member stored for another server send no request; with the first address back they work without a sign-in.
  - An entry that exists and cannot be read is reported as such and is not overwritten.
  - The storage cases of `tst_member_store`.
  - A new key falls back to the file store when the native store fails its probe; a stored entry is loaded with the store it names.
  - A logout that fails for lack of a server is kept, retried after 2 s with doubling up to 300 s, obeys `Retry-After`, and at most 20 are kept.
  - A logout saves the rotated token before it is used.
  - A write that fails keeps the earlier entry and reports the failure.
- **Verification:** the installed client starts signed in with the owner's existing files after the update.

### U4. Sign-in flows

- **Goal:** password, second factor, registration, guest, reset, e-mail verification, device approval, delegated clients and the device flow run in the core.
- **Requirements:** R3, R6, R8; KTD6.
- **Dependencies:** U3.
- **Files:** create `src/auth/account_session.*`, `src/auth/device_flow.*`, tests beside them; modify `ui/qt/src/desktop/desktop_auth_controller.*`, `ui/qt/src/core/device_flow.*`; move the rule cases of `tests/desktop/tst_desktop_auth*` and `tests/core/tst_device_flow.cpp`; move `qrcodegen` and `qr_code` to the core.
- **Approach:** the controller keeps its 46 properties and 24 functions and mirrors the core's state. The device flow keeps its codes, renewal and slower polling, needs no browser, and saves the member through the store of U3.
- **Test scenarios:**
  - Password, then a wrong and a right second factor; the pending step survives the wrong one.
  - Registration that needs verification ends in the verify step; a server that is not set up opens the first-run step.
  - Two sign-in attempts in a row: the answer of the first changes nothing.
  - Logout while offline signs out locally and leaves one pending logout.
  - Device flow: `slow_down` adds 5 s, an expired code is renewed, approval by another member than expected is refused, and the unused key is removed.
  - The guest and the delegated client paths as in the present tests.
- **Verification:** signing in, out and in again works in the client against the preview server.

### U5. Live socket and live updates

- **Goal:** every client learns of changes the same way.
- **Requirements:** R3, R4; KTD5.
- **Dependencies:** U2.
- **Files:** create `include/baander/client/platform/web_socket.h`, `src/live/`: `live_socket`, `live_updates`, `families`; `tests/live/*_test.cpp`; `tests/support/fake_web_socket.h`; create `ui/qt/src/core/bridge/qt_web_socket.*`; modify `ui/qt/src/core/live_socket.*`, `ui/qt/src/desktop/desktop_live.*`.
- **Approach:** the 22 families and what depends on them become a table. The shared fixture `tests/Fixtures/LiveUpdates/protocol.json` drives the parser in the core. Live updates take the session through an interface, not from the sign-in class.
- **Test scenarios:**
  - Ticket, connect, subscribe; a refused ticket retries from 1 s up to 30 s.
  - A silent connection is replaced after its deadline, and a recovery read asks for what was missed.
  - Every message of the protocol fixture, and each malformed one is ignored with the connection kept.
  - A change of `albums` marks its dependent families and no other.
  - Sign-out closes the socket, and an event already queued changes nothing.
- **Verification:** a change made in the web app on the preview server appears in the Qt client without a reload.

### U6. C interface, Swift package and Apple build

- **Goal:** a client in another language can sign in, read and follow live updates, and a build proves it on Apple's toolchain.
- **Requirements:** R2, R5, R10; KTD9, KTD10.
- **Dependencies:** U4, U5.
- **Files:** create `include/baander_client.h`, `src/c/`: `client`, `registry`, `platform_services`; `tests/c/interface_test.c`, `tests/c/lifetime_test.cpp`; `swift/Package.swift`, `swift/Sources/BaanderClient/`, `swift/Tests/`; extend `.github/workflows/client-core.yml` with a macOS job that tests the Swift package and builds the library and the package for the tvOS device and simulator.
- **Approach:**
  1. Functions: version, create, destroy, run, call, watch, unwatch, and the completions for HTTP and socket. U10 adds those for the player.
  2. The first names cover the server address, sign-in in all its steps, a plain read, an image, live updates and the session state. The image read takes the address found in a row and accepts only the server's origin. Each later unit registers its own names and adds them to the C test.
  3. The Swift package wraps the handle in one main-actor class, forms the C callbacks outside it, and offers `call` and `watch` with `Codable` values. It contains no rule.
- **Test scenarios:**
  - The C program, compiled as C, signs in against in-memory services, reads albums and a cover, and receives a live change.
  - A call made inside an event callback is carried out in the next `run`.
  - `destroy` inside a callback, and with a request, a socket and a wake-up open: each is cancelled through the table, no further callback comes, and the user data is released once.
  - A completion for an unknown, finished or cancelled id does nothing and returns its status.
  - The app completes a request inside `http_start`.
  - A malformed message yields a failure event with its call id.
  - An exception thrown in the core arrives as a failure event.
  - Swift: sign in, read and watch with fake services on the main actor, with strict concurrency checking on. A request that is open when the client goes completes afterwards without effect.
- **Verification:** the macOS job passes, or its failure and cause are recorded in `ROADMAP.md`. The address sanitizer reports nothing for the lifetime cases.

### Phase 2: playback, queue, parties

### U7. Media rules without a player

- **Goal:** what to ask for, which tracks to choose and how sound is shaped follow one set of rules.
- **Requirements:** R3, R8; KTD3, KTD8.
- **Dependencies:** U2.
- **Files:** create `src/media/` for the rules of `media_delivery`, `media_preferences`, `music_preferences`, `audio_settings`, `equalizer_chain` (mathematics and stage order), `loudness_measure` (measurement and cache rules), `queue_navigation`, `music_recovery`, `viewing_progress`, `series_track_preferences`, `player_preferences_sync`, `subtitle_assets`, `stream_signer`, `audio_outputs`, `viewing_model`, `viewing_client`, `lyrics_model` (parser and active line), `closestOutputMode` and `downloadDeviceCapabilities`; tests beside them; modify the matching files in `ui/qt/src/playback` and `ui/qt/src/core`.
- **Approach:** device capabilities come from the app as data, since they describe its decoder. The filter text for libmpv stays in the Qt app and is built from the core's stages. A table replaces `QLocale` for language names.
- **Test scenarios:** the cases of `tst_equalizer_chain`, `tst_media_preferences`, `tst_loudness`, `tst_media_delivery`, `tst_viewing_progress`, `tst_series_preferences`, `tst_subtitle_assets`, `tst_lyrics_model`, `tst_viewing_client` and `tst_viewing_model`, and:
  - An audio-preference answer with a value outside its range is clamped, and `visualizerMode` survives a save.
  - Language codes `da`, `dan`, `pt-BR` and an unknown one.
  - Recovery: no answer to the probe backs off from 1 to 15 s and gives up after 120 s; time the computer slept does not count; an answer with a failing load ends the track.
- **Verification:** filter text for the saved profiles of the equalizer tests is identical before and after.

### U8. Queue, authority and playback session

- **Goal:** the queue, who drives playback, and playback shared between devices are core state.
- **Requirements:** R3, R6, R7; KTD5, KTD7.
- **Dependencies:** U3, U5.
- **Files:** create `src/playback/`: `playback_queue`, `playback_authority`, `endpoint_client`, `session_client`, `recovery_store`, `song_lookup`, `video_title`, `music_queue_store`; `tests/support/fake_playback_server.h`; tests beside them; modify the matching files in `ui/qt/src/core` and `ui/qt/src/playback/music_queue_store.*`.
- **Execution note:** port the fake playback server to the in-memory services first, and show that the ported tests fail on an empty session client.
- **Approach:** the lock that decides which process recovers a session stays in the Qt app as a question the core asks. Track entries stay open JSON values, because the queue is stored and handed back whole.
- **Test scenarios:** the cases of `tst_playback_session_client`, `tst_live_playback` and `tst_engine_playback_adapter` that concern the session, and:
  - A 409 rebuilds the operation on the new revision once.
  - A second process does not recover the session.
  - A queue stored by the client at `9ddaba4e4` is restored.
- **Verification:** taking over and sending playback between two clients works on the preview server.

### U9. Parties

- **Goal:** following, hosting and synchronising with a party are core rules.
- **Requirements:** R3, R6; KTD5.
- **Dependencies:** U8.
- **Files:** create `src/party/`: `party_clock`, `party_client`, `party_playback`; `tests/support/fake_party_server.h`; tests beside them; modify `ui/qt/src/core/party_client.*`, `ui/qt/src/playback/party_sync.*`.
- **Test scenarios:** the 15 cases of `tst_party_client` and the 22 of `tst_party_sync`, and:
  - The clock sample with the shortest round trip wins; an offset jump after the computer slept is corrected.
  - A member without control cannot seek; the request ends with the reason's sentence.
  - A held start is resolved by leaving, adding and cancelling.
- **Verification:** the desktop party tests of the Qt app pass on the adapter.

### U10. Player interface and music playback

- **Goal:** the core plays a music queue on any player that implements the interface.
- **Requirements:** R3, R4, R6; KTD8.
- **Dependencies:** U7, U8.
- **Files:** create `include/baander/client/platform/player.h`, `src/playback/music_playback.*`, `tests/support/fake_player.h`, `tests/playback/music_playback_test.cpp`; modify `ui/qt/src/playback/music_engine.*`, `encoded_track_streams.*`, `audio_analysis.*`; create `ui/qt/src/playback/mpv_music_player.*`; extend `include/baander_client.h`, `src/c/platform_services` and `tests/c/interface_test.c` with the player.
- **Approach:** the core decides the item, the following item, gain, crossfade, recovery and play reports. The mpv class keeps the playlist, filters, exclusive output, devices and the byte source of encoded tracks, which is a sink of the HTTP service. The sound driver becomes a value the app supplies per platform; it is fixed to `pipewire` on every system today.
- **Test scenarios:** the rule cases of `tst_music_engine`, `tst_music_local_playback`, `tst_music_party` and `tst_audio_outputs`, and:
  - A late "ended" event of the previous item changes nothing.
  - A player without the following-item ability: the next track starts after the end, and the queue advances once.
  - A player without filters: normalisation uses the single gain, and the settings report which parts have no effect.
  - The same track ends early twice at the same position: that is its end.
- **Verification:** `tst_music_mpv` passes with real libmpv.

### U11. Video playback

- **Goal:** choosing a delivery, keeping an encoded session alive, resuming and moving on to the next episode are core rules.
- **Requirements:** R3, R6; KTD8.
- **Dependencies:** U3, U10.
- **Files:** create `src/playback/`: `encoded_session`, `video_playback`, `video_session`; `src/members/`: `watch_together`, `watch_together_reporter`; tests beside them; modify `ui/qt/src/playback/video_playback_engine.*`, `video_player_session.*`, `ui/qt/src/core/watch_together.*`, `watch_together_reporter.*`; create `ui/qt/src/playback/mpv_video_player.*`.
- **Approach:** move `EncodedSession` first (sign, poll, heartbeat, release), then the delivery states, then the session with tracks, intro, credits and next episode. Subtitle files reach the player as bytes with a name. For a player that cannot load them, the core asks the server for a picture with the subtitle in it, and asks again at the same position when the subtitle or its timing changes. Screen choice, refresh rate and render context stay in the Qt app.
- **Test scenarios:** the rule cases of `tst_playback_engine`, `tst_player_session` and `tst_watch_together`, and:
  - An encoded session answers 410: playback asks for a new one at the same position.
  - An early end renegotiates once and fails after a second load without progress.
  - A failed subtitle load keeps the film playing and says so.
  - A player without external subtitles: a subtitle chosen during the film leads to a new delivery with the subtitle in the picture at the same position.
- **Verification:** `tst_mpv` passes; a film with subtitles plays, seeks and resumes on the preview server.

### U12. Disc menus

- **Goal:** a disc menu runs from the core.
- **Requirements:** R3, R6; KTD5.
- **Dependencies:** U5, U11.
- **Files:** create `src/playback/disc_menu.*` and its test; modify `ui/qt/src/playback/disc_menu_client.*`.
- **Approach:** the app writes the media the menu names and hands the player a local file. The clock comes from the loop.
- **Test scenarios:** the nine cases of `tst_disc_menu`, and: an older revision is ignored; pointer moves are merged and a press is not; the menu counts as lost after 45 s without an answer.
- **Verification:** `tst_disc_menu` passes on the adapter.

### U13. Coordination of playback

- **Goal:** which engine plays, for which account, and what may be started is decided in the core.
- **Requirements:** R3, R6; KTD6, KTD10.
- **Dependencies:** U9, U11, U12.
- **Files:** create `src/playback/`: `playback_coordinator`, `playback_commands` (from `app/playback_adapter`), `party_player`, `now_playing`; `src/library/title_pages.*`; tests beside them; modify `ui/qt/src/app/app_controller.*`, `playback_adapter.*`, `party_player.*`, `now_playing.*`, `viewing_bridge.*`; register playback, queue and party in the C interface; extend `packages/baander-client-core/swift/Tests/`.
- **Approach:** `AppController` keeps its 86 properties and owns the shell parts: mode, box settings, wake, PIN screens. `title_pages` reports the loaded title, and `AppController` keeps the check of who may watch together until U14 moves it. Shutdown keeps its two steps.
- **Test scenarios:** the rule cases of `tst_app_controller`, `tst_desktop_destinations`, `tst_desktop_party` and `tst_now_playing`, and:
  - Starting a film while music plays stops the music and keeps its queue.
  - A radio station started while following a party asks first.
  - The C program starts a queue, skips, and receives the state of each step.
  - Swift: the package follows a playback session through its states with fake services.
- **Verification:** all Qt tests pass, and music, a film and a party work in the client on the preview server.

### U14. Household members

- **Goal:** members, PINs, sending playback and watching together are core rules, so that another TV client has them.
- **Requirements:** R3, R6, R7, R10; KTD4.
- **Dependencies:** U4, U13.
- **Files:** create `src/members/` for `member_manager`, `member_api`, `pin_store`, `pin_service`, `active_member`, `member_live_session(s)`, `offline_report_queue`, `send_arbitrator`, `watch_together_access` and the two member lists; tests beside them; modify the matching files in `ui/qt/src/core` and `ui/qt/src/app/app_controller.*`.
- **Approach:** the PIN record keeps its Argon2id form. `BoxConfig` keeps its files in the Qt app and gives the server address rule to the core.
- **Test scenarios:** the cases of `tst_member_pin`, `tst_member_switch` and `tst_send_arbitrator`, and:
  - Five wrong PINs lock for 60 s, also after a restart; a clock set back does not unlock.
  - A PIN record that exists and cannot be read keeps the member locked, and no new PIN replaces it without the approval on the phone.
  - A switch releases the previous member before the next one starts.
  - A member removed while a report is under way: the late answer changes nothing.
- **Verification:** all TV tests of the Qt app pass.

### U26. A household's client for other languages

- **Goal:** the Apple TV app can be the client of a whole household.
- **Requirements:** R2, R5, R7, R10, R12; KTD4, KTD9, KTD10.
- **Dependencies:** U14, U16.
- **Files:** create `include/baander/client/app/household_client.h`, `src/app/household_client.cpp`, `src/app/member_names.*`; extend `include/baander_client.h` and `src/c` with the choice between the two clients and with the platform service for PIN hashing; extend `tests/c/interface_test.c`, `swift/Sources/BaanderClient` and `swift/Tests`; tests in `tests/app`.
- **Approach:**
  1. `HouseholdClient` stands beside `PersonalClient` and puts together the member rules of U14. The app says at creation which of the two it wants. Both add the same names for the server's data, which belong to the active member.
  2. New names: `members`, `members.pair`, `members.choose`, `members.leave`, `members.setPin`, `members.unlock` and `members.signOut`. The state of a pairing has the code, the address and the QR code as rows of modules, so an app draws it itself.
  3. The names of a signed-in person that make no sense on a shared device, such as a password sign-in, do not exist there and answer `unknown_name`.
  4. A platform that has no PIN hashing gives none. Members then have no PIN, and the state says so.
- **Test scenarios:**
  - Two members pair by code. Switching shows each one their own rows, and an answer for the first that comes after the switch reaches nobody.
  - A member with a PIN stays locked until the right one is given. Five wrong ones lock for 60 s, also through the C interface and after a restart.
  - Signing the active member out returns to the picker and leaves the other one signed in.
  - A code that expires is replaced while the state is watched, and not after the app stops watching.
  - Swift: pair, choose, read albums, switch.
- **Verification:** the C program and the Swift tests cover the scenarios on Linux and macOS, and the package compiles for tvOS.

### U27. A household that plays

- **Goal:** the Apple TV app plays what a member starts on it and what is sent to it, by the same rules as the Qt client's TV mode.
- **Requirements:** R2, R3, R5, R7; KTD4, KTD6, KTD9.
- **Dependencies:** U13, U14, U26.
- **Files:** extend `src/app/household_client.cpp` and `src/app/playback_names.*`; `src/members/send_arbitrator.*` and `watch_together_access.*` from U14; tests in `tests/app` and `tests/c`; `swift/Tests`; `client-core.md`.
- **Approach:**
  1. `HouseholdClient` gives the app's player to the players of U13, with the active member as their account. Each member's live session announces the device as a destination only when the app plays.
  2. What is sent to a member who is not on the screen follows the send arbitrator, which also asks for that member's PIN. The state of the waiting send has a name of its own.
  3. A member switch ends what plays, as in the Qt client, and the last position is still reported for the member who watched.
  4. An app that gives no player stays a household client without playback names, as now.
- **Test scenarios:**
  - A film starts from a member's page and its progress is reported for that member, also after a switch.
  - A send for the other member starts after the current title is left; a send for a member with a PIN waits for the PIN.
  - The device is offline: progress is kept and reported later for the right member.
  - The C program receives a send and answers it with a fake player.
- **Verification:** the scenarios pass in the core's suite with both compilers and in the Swift package.

### Phase 3: downloads

### U15. Downloads

- **Goal:** download, resume, verify and offline playback follow the core on platforms that can keep files.
- **Requirements:** R3, R4, R7, R10.
- **Dependencies:** U3, U7.
- **Files:** create `include/baander/client/platform/files.h`, `src/downloads/`: `manifest`, `paths`, `transfers`, `offline_progress`, `account_downloads`; tests beside them; modify `ui/qt/src/downloads/*`, `ui/qt/src/desktop/desktop_downloads.*`.
- **Approach:** the core plans the parts, judges the head of each answer, checks and refuses. The app writes each body into the file through a sink, hashes on its own threads and reports back. The Qt sink keeps the bounded read buffer of `transfer_engine` and HTTP/1.1, so a slow disk slows the server. A client without the files service reports downloads as unavailable.
- **Test scenarios:** the rule cases of `tst_download_manifest`, `tst_transfer_engine` and `tst_desktop_downloads`, and:
  - A manifest and a partial file written by the client at `9ddaba4e4` resume.
  - A changed file on the server (416, other validator) restarts once.
  - Low space pauses and continues; a wrong hash is refused.
  - Qt: with a file that writes slowly, at most one block is read ahead. This test is written first and passes on the present `transfer_engine`.
  - Progress made offline is sent only for its own account.
  - A title with `CON`, a trailing dot and combining characters gets a legal name on every system.
- **Verification:** a film downloaded from the preview server plays with the server stopped.

### Phase 4: library and settings logic now in QML

### U16. Named reads and actions

- **Goal:** a screen names what it wants and gets rows, states and failures; it knows no route.
- **Requirements:** R3, R5, R8, R9; KTD10, KTD12.
- **Dependencies:** U5, U13.
- **Files:** create `src/library/`: `resource`, `paged_resource`, `action`, `reload_schedule`; tests beside them; create `ui/qt/src/desktop/client_read.*`, `client_paged_read.*`, `client_actions.*`; replace the insides of `DesktopLiveReload.qml`, `DesktopLiveRead.qml`, `DesktopPagedRead.qml`, `MusicApi.qml`, `OpsApi.qml`, `OpsCursorRead.qml`, `OpsOffsetRead.qml`, `DesktopRowModel.qml`; create `ui/qt/scripts/check-domain-routes.mjs` with its list; move `ui/qt/api-routes.json` and its check to the package.
- **Approach:** one paged read handles page, offset and cursor. The present rules hold: read only while shown, collect for 100 ms, space reads by 500 ms, keep the value when a refresh fails, let the newest read win, return to the last page when the list shrank. The QML helpers keep their properties until U17 to U23 replace each use.
- **Test scenarios:** the cases of `tst_desktop_live_reload`, `tst_desktop_row_model` and the helper cases of `tst_desktop_live_pages`, and:
  - A page hidden during a change reads once when shown.
  - A refresh of three shown cursor pages swaps them in one step.
  - Two saves with one revision: the second gives a conflict with keep and adopt.
  - The route check fails for a new route in a QML file and for a raised count.
- **Verification:** opening a page of 1,000 albums takes no longer than before, measured in the client.

### U17. Music, movies, TV, people and search

- **Goal:** both shells and every later client show the same facts about a title and start it the same way.
- **Requirements:** R3, R8; KTD10, KTD11.
- **Dependencies:** U16.
- **Files:** create `src/library/`: `music`, `movies`, `series`, `people`, `search`, `viewing`, `favorites`, `media_facts`; tests beside them; modify the screens in `ui/qt/qml/desktop/screens/{music,movies,tv,media}`, `SearchPage.qml`, `PeoplePage.qml`, `PersonDetailPage.qml`, `common/ExtrasRecentHomePage.qml`, `DesktopItemContextMenu.qml`, `ui/qt/qml/desktop/shell/{DesktopDetailsView,DesktopRecentItems,DesktopSpotlight}.qml`, `ui/qt/qml/screens`, and `ui/qt/src/core/catalog_*`, `ui/qt/src/desktop/desktop_image_source.*`.
- **Approach:** the settled differences: a length is `1:05` and `1:02:05`; an episode is `S01 E02`; season 0 is "Specials"; a series opens at the season of the next episode, else at the first numbered season, and a season named by the link wins. A play that must first read songs starts only when nothing newer was asked.
- **Test scenarios:**
  - Each settled difference, with one case per former answer.
  - Playing an artist with 250 songs reads all pages and starts at the chosen song; an unavailable song is left out.
  - Continue-watching rows vanish when their time runs out.
  - Favourite and watched change the row after the server's answer, and keep it on a refusal.
  - Search: the answer of an earlier word arriving late is dropped.
- **Verification:** the routes of these screens are gone from the list; the browsing pages of both shells look as before on the preview server.

### U18. Playlists, lyrics, radio and notifications

- **Goal:** these areas run from the core.
- **Requirements:** R3, R8; KTD10.
- **Dependencies:** U17.
- **Files:** create `src/library/`: `playlists`, `lyrics`, `radio`, `notifications`, `recommendations`; tests beside them; modify `ui/qt/qml/desktop/screens/music/Music{Playlist*,Lyrics*,Radio*,AddTo*}.qml`, the playlist actions of `DesktopItemContextMenu.qml`, `screens/radio`, `shell/DesktopRadioController.qml`, `settings/DesktopNotificationCenter.qml`, `ui/qt/qml/screens/NowPlayingScreen.qml`.
- **Approach:** one LRC parser replaces three. Radio keeps the order by reliability and the change to the next stream on failure.
- **Test scenarios:**
  - A smart playlist with 51 rules, a name of 256 characters and a value of 256 are refused with their sentence.
  - Reordering on an old revision reloads and says so.
  - LRC with several times per line, an offset and an empty line.
  - A station whose first stream fails plays its second and reports one start and one stop.
- **Verification:** the routes of these screens are gone from the list.

### U19. Settings, account and equalizer

- **Goal:** settings, sidebars, devices, account security and the equalizer editor run from the core.
- **Requirements:** R3, R8, R10; KTD10.
- **Dependencies:** U17.
- **Files:** create `src/settings/`: `preferences`, `sidebar`, `devices`, `account`, `connections`, `equalizer`; tests beside them; modify `ui/qt/qml/desktop/screens/settings`, `ui/qt/qml/desktop/shell/DesktopSidebar.qml`, `DesktopSidebarModel.qml`, `EqualizerPage.qml`, `screens/equalizer/EqualizerModel.qml`, `EqualizerPlayback.qml`.
- **Approach:** one conflict rule with two uses. A change made while playing (volume, shuffle) is applied again on the new version. A change made in the settings dialog asks which one to keep, as the web app does. The equalizer page and the filter chain use one response calculation.
- **Test scenarios:**
  - Volume changed on two devices ends with the later one and no question; a setting edited on both asks.
  - Import and export of a profile in Bånder's and Equalizer APO's form give the same profile; an invalid line names its number.
  - The response at 1 kHz of the page's curve equals that of the filter chain.
  - The last passkey of an account without a password cannot be removed.
- **Verification:** the routes of these screens are gone from the list; the cases of `tst_desktop_equalizer` pass in the core.

### U20. Download pages

- **Goal:** the pages around downloads run from the core.
- **Requirements:** R3, R8; KTD10.
- **Dependencies:** U15, U17.
- **Files:** extend `src/downloads/` with `requests`, `presets`, `download_rows`; tests beside them; modify `ui/qt/qml/desktop/screens/downloads`.
- **Test scenarios:**
  - Local and server downloads of one title form one row; a deleted one disappears at once.
  - The device is registered on its first download and not again.
- **Verification:** the routes of these screens are gone from the list.

### U25. Party rooms

- **Goal:** the pages around parties run from the core, and the open party dialogs have named operations to use.
- **Requirements:** R3, R8; KTD10.
- **Dependencies:** U9, U16.
- **Files:** extend `src/party/` with `rooms`, `invitations`, `standing`, `recap`, `reasons`; tests beside them; modify `ui/qt/qml/desktop/screens/party`, `DesktopPartyActions.qml`.
- **Approach:** the party state comes from the live connection where the client follows the party, and from a read every 5 s elsewhere, because no live family covers parties. One table gives each refusal its sentence. The operations include those the party dialogs need: inviting by name and link, join requests, ready check, making another member host, removing one, and ending.
- **Test scenarios:**
  - Every reason code of the party client has a sentence, and an unknown one a general sentence.
  - A person without the hosting permission sees no host action.
  - Joining while in another party reports that first, and joins after leaving.
- **Verification:** the routes of these screens are gone from the list.

### U21. Metadata editing and matching

- **Goal:** editing, matching, merging and duplicates run from the core.
- **Requirements:** R3, R8; KTD10.
- **Dependencies:** U17.
- **Files:** create `src/library/`: `metadata_draft`, `movie_edit`, `music_match`, `video_match`, `duplicates`; tests beside them; modify `ui/qt/qml/desktop/screens/metadata`, `movies/DesktopMovieEditDialog.qml`, `movies/MoviesCollection*.qml`, `admin/library/{MusicBrainzMatchDialog,VideoMatchDialog,DuplicatesTab,VideoMatchReviewSection}.qml`.
- **Approach:** covers and movie artwork go through a named action with a byte body. The check of the type and the limit of 10 MB move with it.
- **Test scenarios:**
  - A draft saves only edited fields after 800 ms, and once more when the person leaves the page.
  - A field changed on both sides is a conflict; fields changed on one side merge.
  - A match on an old choice asks to reload, and a busy one says so.
  - Clearing a movie field sends it as cleared, and an unchanged one is not sent.
- **Verification:** the routes of these screens are gone from the list.

### Phase 5: admin

### U22. Admin: people, clients and libraries

- **Goal:** user, OAuth client, login block and library administration run from the core.
- **Requirements:** R3, R8, R10; KTD10.
- **Dependencies:** U21.
- **Files:** create `src/admin/`: `users`, `oauth_clients`, `login_blocks`, `libraries`, `genres`, `lyrics_jobs`; tests beside them; modify `ui/qt/qml/desktop/screens/admin/{security,library}` and `AdminLibraryDetailPage.qml`.
- **Test scenarios:** redirect addresses and key sets that the server refuses are refused with the same reason; an open draft is not overwritten by a refresh; a one-time secret is given once and is in no state afterwards; a path outside the allowed folders is refused.
- **Verification:** the routes of these screens are gone from the list.

### U23. Admin: operations

- **Goal:** jobs, scheduler, server settings, health, statistics, logs, spans, parties and radio administration run from the core.
- **Requirements:** R3, R8, R9; KTD10.
- **Dependencies:** U16.
- **Files:** create `src/admin/`: `jobs`, `scheduler`, `server_settings`, `diagnostics`, `analytics`, `logs`, `spans`; tests beside them; modify `ui/qt/qml/desktop/screens/admin/{ops,logs}`, `AdminLogsPage.qml`, `AdminSpansPage.qml`, `AdminPartiesPage.qml`, `AdminRadioPage.qml`.
- **Test scenarios:** log lines from history and tail merge in order without doubles and stop at 5,000; a span whose parent is missing becomes a root; a setting outside its range names the range; a destructive action carries its confirmation.
- **Verification:** the routes of these screens are gone from the list.

### U24. Close-out

- **Goal:** no domain rule is left in the Qt app, and the documents describe the result.
- **Requirements:** R3, R8, R9; KTD12.
- **Dependencies:** all others, U25 to U27 included.
- **Files:** `ui/qt/scripts/check-domain-routes.mjs` (the list is gone), unused adapters and QML helpers, `docs-book/part-2-developer-guide/development/client-core.md`, `native-client.md`, `ui/qt/README.md`, `STRATEGY.md`, `ROADMAP.md`, `.agents/rules/client-core.md`, `AGENTS.md`.
- **Approach:** the rule of R9 and the way to add a named operation are in the developer guide and the agent rules since U1, U6 and U16, and are checked here against the result.
- **Test expectation:** none, because this unit removes unused code and changes documents. The existing suites cover it.
- **Verification:** the Definition of Done.

---

## Verification Contract

| Check | Command | When |
|---|---|---|
| Core, GCC and Clang with libc++ | configure `packages/baander-client-core` with each compiler, build, `ctest` in an image without Qt | every unit |
| Core with sanitizers | the same with `BAANDER_CLIENT_SANITIZE=ON` | every unit |
| Boundary | `node packages/baander-client-core/scripts/check-includes.mjs`; from U16 `node ui/qt/scripts/check-domain-routes.mjs` | every unit |
| Qt client | configure `ui/qt` with `BAANDER_QT_REQUIRE_MPV=ON`, build, `ctest` | every unit |
| Qt audits | `check-api-routes.mjs`, `check-layout-colors.mjs`, `check-typography.mjs` | every unit that changes QML or routes |
| Client in use | the client against the worktree's preview server, with screenshots of the screens the unit touches | units that change a sign-in, playback or page |
| Installed client | the client installed from the landed commit starts with the existing session | every landing |
| Windows, macOS, tvOS | `.github/workflows/client-core.yml`; started and read at the next landing, not waited for | from U1 and U6 |

A unit's commit message states the counts of the core and Qt suites and what was not checked.

## Definition of Done

- Every unit is landed, and its verification has been met or its gap is an item in `ROADMAP.md`.
- The Success Criteria hold: the Swift package's tests pass on macOS, it compiles for tvOS, and the Qt app contains no server route.
- The Qt client's test count has not dropped by a behaviour: each removed Qt test names its core test in the commit that removes it.
- The core's public headers, the README and the developer guide describe how to add an operation and how an app supplies the services.
- No unused adapter, helper or abandoned attempt is left.
- `CONCEPTS.md` defines the client core and platform services. `ROADMAP.md` drops the finished items, and the commit that lands U24 removes this plan.
