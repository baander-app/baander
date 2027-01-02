cmake_minimum_required(VERSION 3.25)

project(baander-client-core VERSION 0.1.0 LANGUAGES C CXX)

option(BAANDER_CLIENT_BUILD_TESTS "Build the test suite" ON)
option(BAANDER_CLIENT_SANITIZE "Build with the address and undefined-behaviour sanitizers" OFF)

add_library(baander-client STATIC
    src/admin/analytics.cpp
    src/admin/diagnostics.cpp
    src/admin/figures.cpp
    src/admin/genres.cpp
    src/admin/intros.cpp
    src/admin/jobs.cpp
    src/admin/libraries.cpp
    src/admin/log_sources.cpp
    src/admin/logs.cpp
    src/admin/lyrics_jobs.cpp
    src/admin/media.cpp
    src/admin/metadata_sync.cpp
    src/admin/oauth_clients.cpp
    src/admin/scheduler.cpp
    src/admin/server_settings.cpp
    src/admin/spans.cpp
    src/admin/users.cpp
    src/api/answer.cpp
    src/api/api_client.cpp
    src/api/failure.cpp
    src/api/query.cpp
    src/api/tokens.cpp
    src/app/app_client.cpp
    src/app/admin_library_names.cpp
    src/app/admin_operations_names.cpp
    src/app/admin_people_names.cpp
    src/app/audiobook_names.cpp
    src/app/book_names.cpp
    src/app/device_player.cpp
    src/app/download_names.cpp
    src/app/favorite_names.cpp
    src/app/household_client.cpp
    src/app/household_playback_names.cpp
    src/app/library_names.cpp
    src/app/live_names.cpp
    src/app/lyrics_names.cpp
    src/app/member_names.cpp
    src/app/metadata_names.cpp
    src/app/music_names.cpp
    src/app/named_changes.cpp
    src/app/notification_names.cpp
    src/app/party_names.cpp
    src/app/personal_client.cpp
    src/app/personal_player.cpp
    src/app/playback_names.cpp
    src/app/playlist_names.cpp
    src/app/podcast_names.cpp
    src/app/radio_names.cpp
    src/app/reader_names.cpp
    src/app/reading_names.cpp
    src/app/registry.cpp
    src/app/saved_file.cpp
    src/app/search_names.cpp
    src/app/server_names.cpp
    src/app/server_search_names.cpp
    src/app/session_names.cpp
    src/app/settings_names.cpp
    src/app/shown_title.cpp
    src/app/spoken_library.cpp
    src/app/steps.cpp
    src/app/video_names.cpp
    src/auth/account_session.cpp
    src/auth/device_flow.cpp
    src/auth/device_identity.cpp
    src/auth/dpop_proof.cpp
    src/auth/key_storage.cpp
    src/auth/member_store.cpp
    src/auth/pending_key.cpp
    src/auth/pending_logouts.cpp
    src/auth/server_address.cpp
    src/auth/session_store.cpp
    src/auth/signature_format.cpp
    src/base/encoding.cpp
    src/base/json.cpp
    src/base/loop.cpp
    src/base/qr_code.cpp
    src/base/sha256.cpp
    src/base/text.cpp
    src/base/time.cpp
    src/base/timer.cpp
    src/base/url.cpp
    src/base/uuid.cpp
    src/c/client.cpp
    src/c/household.cpp
    src/c/interface.cpp
    src/c/platform_player.cpp
    src/c/platform_services.cpp
    src/downloads/account_downloads.cpp
    src/downloads/download_estimate.cpp
    src/downloads/download_form.cpp
    src/downloads/download_list.cpp
    src/downloads/download_rows.cpp
    src/downloads/download_text.cpp
    src/downloads/manifest.cpp
    src/downloads/offline_progress.cpp
    src/downloads/paths.cpp
    src/downloads/presets.cpp
    src/downloads/requests.cpp
    src/downloads/transfers.cpp
    src/library/account_entry.cpp
    src/library/artwork_color.cpp
    src/library/audiobooks.cpp
    src/library/book_files.cpp
    src/library/book_finds.cpp
    src/library/book_marks.cpp
    src/library/book_outline.cpp
    src/library/book_reader.cpp
    src/library/book_view.cpp
    src/library/books.cpp
    src/library/correction_form.cpp
    src/library/duplicates.cpp
    src/library/favorites.cpp
    src/library/find_steps.cpp
    src/library/gestures.cpp
    src/library/images.cpp
    src/library/issue_label.cpp
    src/library/issue_reader.cpp
    src/library/last_searches.cpp
    src/library/listening.cpp
    src/library/lyrics.cpp
    src/library/media_facts.cpp
    src/library/member_marks.cpp
    src/library/metadata_draft.cpp
    src/library/metadata_form.cpp
    src/library/movie_edit.cpp
    src/library/movies.cpp
    src/library/music.cpp
    src/library/music_comparison.cpp
    src/library/music_match.cpp
    src/library/music_tracks.cpp
    src/library/named_routes.cpp
    src/library/own_changes.cpp
    src/library/page_geometry.cpp
    src/library/page_marks.cpp
    src/library/page_paragraphs.cpp
    src/library/page_pictures.cpp
    src/library/page_search.cpp
    src/library/page_spreads.cpp
    src/library/page_strip.cpp
    src/library/page_words.cpp
    src/library/people.cpp
    src/library/playlists.cpp
    src/library/podcasts.cpp
    src/library/pointer_way.cpp
    src/library/radio.cpp
    src/library/reader_hands.cpp
    src/library/reader_pages.cpp
    src/library/reader_selection.cpp
    src/library/reader_view.cpp
    src/library/reading.cpp
    src/library/reading_positions.cpp
    src/library/reload_schedule.cpp
    src/library/resource.cpp
    src/library/search.cpp
    src/library/search_kinds.cpp
    src/library/series.cpp
    src/library/text_column.cpp
    src/library/time_in_sight.cpp
    src/library/title_pages.cpp
    src/library/versioned_document.cpp
    src/library/video_match.cpp
    src/library/viewing.cpp
    src/library/wheel_turns.cpp
    src/library/word_selection.cpp
    src/live/account_live.cpp
    src/live/families.cpp
    src/live/live_message.cpp
    src/live/live_socket.cpp
    src/live/live_updates.cpp
    src/live/server_announcements.cpp
    src/media/audio_outputs.cpp
    src/media/audio_settings.cpp
    src/media/delivery.cpp
    src/media/display_mode.cpp
    src/media/download_capabilities.cpp
    src/media/episode_flow.cpp
    src/media/compressor_curve.cpp
    src/media/equalizer_chain.cpp
    src/media/language.cpp
    src/media/loudness.cpp
    src/media/lyrics.cpp
    src/media/music_preferences.cpp
    src/media/playback_information.cpp
    src/media/player_preferences_sync.cpp
    src/media/queue_navigation.cpp
    src/media/series_track_preferences.cpp
    src/media/signed_url.cpp
    src/media/sound_chain.cpp
    src/media/stream_recovery.cpp
    src/media/stream_signing.cpp
    src/media/subtitle_assets.cpp
    src/media/track_choice.cpp
    src/media/viewing.cpp
    src/media/viewing_client.cpp
    src/media/viewing_progress.cpp
    src/members/account_reports.cpp
    src/members/active_member.cpp
    src/members/household_playback.cpp
    src/members/member_api.cpp
    src/members/member_live_session.cpp
    src/members/member_live_sessions.cpp
    src/members/member_manager.cpp
    src/members/member_picker.cpp
    src/members/member_settings.cpp
    src/members/offline_report_queue.cpp
    src/members/pin_service.cpp
    src/members/pin_store.cpp
    src/members/send_arbitrator.cpp
    src/members/watch_together.cpp
    src/members/watch_together_access.cpp
    src/members/watch_together_reporter.cpp
    src/party/parties.cpp
    src/party/party_attendance.cpp
    src/party/party_client.cpp
    src/party/party_clock.cpp
    src/party/party_countdown.cpp
    src/party/party_entry.cpp
    src/party/party_playback.cpp
    src/party/party_view.cpp
    src/party/reasons.cpp
    src/party/recap.cpp
    src/party/standing.cpp
    src/playback/device_party_player.cpp
    src/playback/disc_menu.cpp
    src/playback/encoded_session.cpp
    src/playback/endpoint_client.cpp
    src/playback/episode_file.cpp
    src/playback/music_playback.cpp
    src/playback/music_queue_store.cpp
    src/playback/now_playing.cpp
    src/playback/playback_adapter.cpp
    src/playback/playback_authority.cpp
    src/playback/playback_commands.cpp
    src/playback/playback_coordinator.cpp
    src/playback/playback_queue.cpp
    src/playback/radio_player.cpp
    src/playback/recovery_store.cpp
    src/playback/session_client.cpp
    src/playback/shared_player.cpp
    src/playback/song_lookup.cpp
    src/playback/spoken_controls.cpp
    src/playback/spoken_item.cpp
    src/playback/spoken_player.cpp
    src/playback/track_sources.cpp
    src/playback/video_playback.cpp
    src/playback/video_session.cpp
    src/playback/video_title.cpp
    src/settings/account.cpp
    src/settings/appearance.cpp
    src/settings/equalizer.cpp
    src/settings/equalizer_files.cpp
    src/settings/preferences.cpp
    src/settings/quality_limit.cpp
    src/settings/sidebar.cpp
    third_party/qrcodegen/qrcodegen.cpp
)
add_library(baander::client ALIAS baander-client)
target_compile_features(baander-client PUBLIC cxx_std_23)
set_target_properties(baander-client PROPERTIES CXX_EXTENSIONS OFF POSITION_INDEPENDENT_CODE ON)
target_include_directories(baander-client PUBLIC include PRIVATE src)
target_include_directories(baander-client SYSTEM PRIVATE third_party)
target_compile_options(baander-client PRIVATE
    $<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-Wall;-Wextra;-Wpedantic;-Wshadow;-Wconversion>
    $<$<CXX_COMPILER_ID:MSVC>:/W4;/utf-8>)
# The equalizer has the same coefficients on processors with a fused multiply-add as on others.
target_compile_options(baander-client PRIVATE $<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-ffp-contract=off>)

# Audio Core has the loudness meter and the limiter. An app that uses the library too adds it before this package.
if(NOT TARGET baander-audio-core)
    foreach(part ENCODER DECODER TESTS TOOLS)
        set(BAC_AAC_BUILD_${part} OFF CACHE BOOL "" FORCE)
    endforeach()
    if(APPLE AND NOT CMAKE_OSX_ARCHITECTURES)
        # Otherwise it builds for two processors, with the vector code of this one.
        set(CMAKE_OSX_ARCHITECTURES "${CMAKE_SYSTEM_PROCESSOR}")
    endif()
    add_subdirectory(../baander-audio-core baander-audio-core EXCLUDE_FROM_ALL)
endif()
target_link_libraries(baander-client PRIVATE baander-audio-core)
# The sound chain and its limiter run while music plays and are too slow without optimization.
set_source_files_properties(src/media/sound_chain.cpp PROPERTIES COMPILE_OPTIONS "$<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-O2>")
set_source_files_properties(../baander-audio-core/src/limiter.cpp TARGET_DIRECTORY baander-audio-core
    PROPERTIES COMPILE_OPTIONS "$<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-O2>")
# Its warnings are its authors' to judge.
set_source_files_properties(third_party/qrcodegen/qrcodegen.cpp PROPERTIES COMPILE_OPTIONS "$<IF:$<CXX_COMPILER_ID:MSVC>,/W0,-w>")

if(BAANDER_CLIENT_SANITIZE)
    target_compile_options(baander-client PUBLIC -fsanitize=address,undefined -fno-sanitize-recover=all)
    target_link_options(baander-client PUBLIC -fsanitize=address,undefined)
    # MSVC ends the temporaries in the range of a for loop before its body. With GCC's extension of their
    # lifetime, the sanitizer would miss a loop over a part of one.
    target_compile_options(baander-client PUBLIC
        $<$<AND:$<COMPILE_LANG_AND_ID:CXX,GNU>,$<VERSION_GREATER_EQUAL:$<CXX_COMPILER_VERSION>,15>>:-fno-range-for-ext-temps>)
    target_compile_options(baander-audio-core PRIVATE -fsanitize=address,undefined -fno-sanitize-recover=all)
endif()

if(BAANDER_CLIENT_BUILD_TESTS)
    enable_testing()
    add_subdirectory(tests)
endif()
