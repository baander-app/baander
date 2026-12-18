qt_add_library(playback STATIC
    media_delivery.cpp media_delivery.h
    viewing_progress.cpp viewing_progress.h
    refresh_rate.cpp refresh_rate.h
    output_capabilities.cpp output_capabilities.h
    window_modes.h
    media_backend.cpp media_backend.h
    mpv_player.cpp mpv_player.h
    stream_signer.cpp stream_signer.h
    media_preferences.cpp media_preferences.h
    series_track_preferences.cpp series_track_preferences.h
    video_playback_engine.cpp video_playback_engine.h
    video_player_session.cpp video_player_session.h
)
target_include_directories(playback PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(playback PUBLIC core Qt6::Core)
