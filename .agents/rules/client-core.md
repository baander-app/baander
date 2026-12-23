# Client core conventions

Applies to `packages/baander-client-core` and to rules in `ui/qt`. The
[client core guide](../../docs-book/part-2-developer-guide/development/client-core.md)
explains the design.

- Write a new client rule in the core, never in QML and not in a Qt class: what is asked of
  the server, how its answer is read, states and their changes, permissions, and the facts
  and sentences a screen shows. Drawing, navigation, input, windows and operating system
  services stay in the app.
- A screen reads and changes the server's data by a name of the core. Never add a route to QML
  or to a Qt class; `node ui/qt/scripts/check-domain-routes.mjs` counts the ones that are left.
  When a file lost routes, run it with `--write`. A route the core calls has its entry in
  `packages/baander-client-core/api-routes.json`.
- The core includes the standard library and its own headers only, and in
  `src/media/loudness.cpp` the loudness meter of `packages/baander-audio-core`. `node
  packages/baander-client-core/scripts/check-includes.mjs` checks this. A rule that needs
  the network, a file, a key, a clock or a player asks for it through an interface in
  `include/baander/client/platform`.
- Use one thread. Answer after the asking call returned, and make callbacks through the
  object's `Scope`. Never pass a raw `this` to a callback without one.
- Keep to C++23 as Apple's oldest supported systems have it. The check lists the names to
  avoid.
- Test with doctest, the services in `tests/support` and the manual clock. A test that
  sleeps or opens a socket belongs to the Qt client.
- Conversions between Qt's types and the core's go through `ui/qt/src/core/bridge/convert.h`.
