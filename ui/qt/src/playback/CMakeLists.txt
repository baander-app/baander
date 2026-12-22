qt_add_library(playback STATIC
    media_delivery.cpp media_delivery.h
    viewing_progress.cpp viewing_progress.h
    refresh_rate.cpp refresh_rate.h
    display_mode_controller.cpp display_mode_controller.h
    kscreen_display_mode_controller.cpp
    output_capabilities.cpp output_capabilities.h
    window_modes.h
    media_backend.cpp media_backend.h
    mpv_player.cpp mpv_player.h
    stream_signer.cpp stream_signer.h
    media_preferences.cpp media_preferences.h
    series_track_preferences.cpp series_track_preferences.h
    video_playback_engine.cpp video_playback_engine.h
    subtitle_assets.cpp subtitle_assets.h
    video_player_session.cpp video_player_session.h
    disc_menu_client.cpp disc_menu_client.h
    music_preferences.cpp music_preferences.h
    equalizer_chain.cpp equalizer_chain.h
    loudness_measure.cpp loudness_measure.h
    audio_settings.cpp audio_settings.h
    audio_outputs.cpp audio_outputs.h
    audio_analysis.cpp audio_analysis.h
    encoded_track_streams.cpp encoded_track_streams.h
    queue_navigation.cpp queue_navigation.h
    music_recovery.cpp music_recovery.h
    player_preferences_sync.cpp player_preferences_sync.h
    music_queue_store.cpp music_queue_store.h
    music_engine.cpp music_engine.h
    party_sync.cpp party_sync.h
)
target_include_directories(playback PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(playback PUBLIC core Qt6::Core Qt6::Network PRIVATE baander-audio-core)
if(APPLE)
    target_sources(playback PRIVATE display_mode_controller_mac.cpp)
    target_link_libraries(playback PRIVATE "-framework CoreGraphics" "-framework CoreFoundation" "-framework CoreVideo")
endif()
if(WIN32)
    target_sources(playback PRIVATE display_mode_controller_win.cpp)
    target_link_libraries(playback PRIVATE User32)
endif()
if(CMAKE_CXX_COMPILER_ID MATCHES "GNU|Clang")
    target_compile_options(playback PRIVATE -ffp-contract=off)
endif()
if(BAANDER_QT_HAVE_FFMPEG)
    target_compile_definitions(playback PRIVATE BAANDER_QT_HAVE_FFMPEG=1)
    target_link_libraries(playback PRIVATE baander::qt_ffmpeg)
endif()
