# Native client claim sources

This ledger covers `native-client.php`. Every behaviour claim is stated by the
developer guide's [Native Client](../../../docs-book/part-2-developer-guide/development/native-client.md)
page, which is built from the Qt client sources and the packaging scripts.

| Page copy | Source and corroboration |
| --- | --- |
| Native Qt 6.12/C++26 client, desktop and TV shells in one process, live switching keeps playback, queue, lyrics and live sessions | `native-client.md` "Native Client" and "Build and start"; `ui/qt/src/app/Main.qml`, `ui/qt/src/app/main.cpp` |
| Build and launch with `--mode desktop` or `--mode tv`; `--help` and `--version` exit before a window | `native-client.md` "Build and start"; `ui/qt/src/app/ui_mode_store.cpp`, `ui/qt/src/app/main.cpp` |
| libmpv playback, queue, custom DSP chain, refresh-rate and sidecar handling, films inside the desktop window, native output and render-context video, lyrics | `native-client.md` "Shared engines"; `ui/qt/src/playback/music_engine.cpp`, `ui/qt/src/playback/video_playback_engine.cpp`, `ui/qt/src/core/lyrics_model.cpp` |
| Position updates coalesced to 100 ms, direct position reads, pending value cleared on load/seek/stop | `native-client.md` "Responsive updates"; `ui/qt/src/playback/mpv_player.cpp`, `tst_mpv.cpp` coalescing test |
| Artwork requested at display size times device pixel ratio, cached, provider scales before caching | `native-client.md` "Responsive updates"; `ui/qt/qml/desktop/components/DesktopArtwork.qml`, `ui/qt/src/app/desktop_image_provider.cpp` |
| Visualizer timer only runs while visible, active, playing and in particle mode; hidden fullscreen lyrics inactive; response modes repaint on changes | `native-client.md` "Responsive updates"; `ui/qt/qml/desktop/screens/equalizer/DesktopVisualizer.qml`, `DesktopLyricsOverlay.qml` |
| Active-line search skips empty synced lyrics and unchanged position/state | `native-client.md` "Responsive updates"; `ui/qt/src/core/lyrics_model.cpp` |
| Pre-release build requirement, C++26 compiler, libmpv media prefix, no measurement of paused or bit-perfect playback | `native-client.md` "Native Client", "Build and start" and "Shared engines"; `ui/qt/CMakeLists.txt`; `ui/qt/README.md` build and visualizer notes |
| Packaging scripts, signing secrets, release workflow and prerelease tags | `native-client.md` "Packaging and release builds"; `ui/qt/README.md`; `.github/workflows/qt-release.yaml` |

The page adds no computed benchmark or numerical performance comparison.
