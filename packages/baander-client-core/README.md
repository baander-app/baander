# Bånder client core

The rules Bånder's native clients share, as a C++23 library without Qt: how a request is
signed and answered, how a session ends, what plays next, what a member may do. The Qt
client in `ui/qt` calls its C++ classes. The [developer guide](../../docs-book/part-2-developer-guide/development/client-core.md)
explains the layers and how a rule moves here from `ui/qt`.

## Build and test

CMake 3.25 and a compiler with C++23 and its standard library: GCC 14, Clang 18 with
libc++, Xcode 16 or Visual Studio 2022. The build takes the loudness meter from
`packages/baander-audio-core`; there is nothing else to install.

```sh
cmake -S packages/baander-client-core -B packages/baander-client-core/cmake-build -G Ninja
cmake --build packages/baander-client-core/cmake-build
ctest --test-dir packages/baander-client-core/cmake-build --output-on-failure
node packages/baander-client-core/scripts/check-includes.mjs
```

`-DBAANDER_CLIENT_SANITIZE=ON` adds the address and undefined-behaviour sanitizers.
The Qt client's build includes the library and its tests.

## Layout

| Path | Contents |
|---|---|
| `include/baander/client/base` | JSON, text, addresses, times, hashing, QR codes, the loop, timers, signals and scopes |
| `include/baander/client/platform` | What the app supplies |
| `include/baander/client/auth` | DPoP proofs, the choice of a key store, the signed-in account and its sign-in, the sign-in of a shared device, stored sessions and members, pending logouts |
| `include/baander/client/api` | Requests to the server, tokens and failures |
| `include/baander/client/live` | The live connection and what a change on the server makes stale |
| `include/baander/client/media` | What plays and how: movies and series, delivery and signing, tracks, subtitles, watched progress; for music the outputs, the equalizer's stages, loudness, lyrics, the order of a queue and recovery from an interruption |
| `include/baander/client/members` | The PINs of the members of a shared device |
| `include/baander/client/playback` | The music queue and its stored copy, who controls playback, and the titles of what plays |
| `src` | The implementation, in the same areas |
| `tests` | doctest suites in the same areas; `tests/support` has the services in memory, `tests/stored` entries that an earlier client wrote |
| `third_party` | nlohmann/json 3.12.0, used only by `src/base/json.cpp`, Project Nayuki's QR code generator 1.8.0, used only by `src/base/qr_code.cpp`, and doctest 2.5.3, used only by the tests |
