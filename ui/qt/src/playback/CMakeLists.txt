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
    trusted_roots.cpp trusted_roots.h
    mpv_video_player.cpp mpv_video_player.h
    sound_output_watch.cpp sound_output_watch.h
    video_playback_engine.cpp video_playback_engine.h
    video_player_session.cpp video_player_session.h
    disc_menu_client.cpp disc_menu_client.h
    music_preferences.cpp music_preferences.h
    loudness_measure.cpp loudness_measure.h
    audio_settings.cpp audio_settings.h
    audio_outputs.cpp audio_outputs.h
    audio_analysis.cpp audio_analysis.h
    encoded_track_streams.cpp encoded_track_streams.h
    sound_filter.cpp sound_filter.h sample_tap.h
    mpv_music_player.cpp mpv_music_player.h
    background_loudness_meter.cpp background_loudness_meter.h
    music_storage.cpp music_storage.h
    radio_player.cpp radio_player.h
    music_engine.cpp music_engine.h
    party_sync.cpp party_sync.h
)
target_include_directories(playback PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(playback PUBLIC core Qt6::Core Qt6::Network)
if(APPLE)
    target_sources(playback PRIVATE display_mode_controller_mac.cpp)
    # CoreVideo includes headers of Apple's SDK that add values of two enumerations, which C++26 forbids.
    set_source_files_properties(display_mode_controller_mac.cpp PROPERTIES COMPILE_OPTIONS -std=gnu++23)
    target_link_libraries(playback PRIVATE "-framework CoreGraphics" "-framework CoreFoundation" "-framework CoreVideo")
endif()
if(WIN32)
    target_sources(playback PRIVATE display_mode_controller_win.cpp)
    target_link_libraries(playback PRIVATE user32)
endif()
if(BAANDER_QT_HAVE_FFMPEG)
    target_compile_definitions(playback PRIVATE BAANDER_QT_HAVE_FFMPEG=1)
    target_link_libraries(playback PRIVATE baander::qt_ffmpeg)
endif()
