add_executable(baander_client_tests
    admin/analytics_test.cpp
    admin/diagnostics_test.cpp
    admin/figures_test.cpp
    admin/genres_test.cpp
    admin/intros_test.cpp
    admin/jobs_test.cpp
    admin/libraries_test.cpp
    admin/log_sources_test.cpp
    admin/logs_test.cpp
    admin/media_test.cpp
    admin/metadata_sync_test.cpp
    admin/oauth_clients_test.cpp
    admin/scheduler_test.cpp
    admin/server_settings_test.cpp
    admin/spans_test.cpp
    admin/users_test.cpp
    api/api_client_test.cpp
    api/failure_test.cpp
    api/query_test.cpp
    api/tokens_test.cpp
    app/admin_library_names_test.cpp
    app/admin_operations_names_test.cpp
    app/admin_people_names_test.cpp
    app/download_names_test.cpp
    app/household_client_test.cpp
    app/household_playback_names_test.cpp
    app/library_names_test.cpp
    app/lyrics_names_test.cpp
    app/metadata_names_test.cpp
    app/music_names_test.cpp
    app/notification_names_test.cpp
    app/outage_test.cpp
    app/party_names_test.cpp
    app/personal_client_test.cpp
    app/playback_names_test.cpp
    app/playlist_names_test.cpp
    app/radio_names_test.cpp
    app/registry_test.cpp
    app/search_names_test.cpp
    app/server_search_names_test.cpp
    app/settings_names_test.cpp
    app/video_names_test.cpp
    auth/account_session_test.cpp
    auth/device_flow_test.cpp
    auth/device_identity_test.cpp
    auth/dpop_proof_test.cpp
    auth/key_storage_test.cpp
    auth/member_store_test.cpp
    auth/pending_logouts_test.cpp
    auth/server_address_test.cpp
    auth/session_store_test.cpp
    auth/signature_format_test.cpp
    base/base_test.cpp
    base/json_test.cpp
    base/loop_test.cpp
    base/qr_code_test.cpp
    base/url_test.cpp
    c/services_test.cpp
    downloads/account_downloads_test.cpp
    downloads/download_form_test.cpp
    downloads/download_list_test.cpp
    downloads/download_rows_test.cpp
    downloads/manifest_test.cpp
    downloads/offline_progress_test.cpp
    downloads/paths_test.cpp
    downloads/presets_test.cpp
    downloads/requests_test.cpp
    downloads/transfers_test.cpp
    library/catalog_test.cpp
    library/duplicates_test.cpp
    library/favorites_test.cpp
    library/images_test.cpp
    library/lyrics_test.cpp
    library/media_facts_test.cpp
    library/metadata_draft_test.cpp
    library/movie_edit_test.cpp
    library/music_match_test.cpp
    library/music_test.cpp
    library/music_tracks_test.cpp
    library/named_routes_test.cpp
    library/own_changes_test.cpp
    library/people_test.cpp
    library/playlists_test.cpp
    library/radio_test.cpp
    library/reload_schedule_test.cpp
    library/resource_test.cpp
    library/search_test.cpp
    library/series_test.cpp
    library/title_pages_test.cpp
    library/versioned_document_test.cpp
    library/video_match_test.cpp
    live/families_test.cpp
    live/live_message_test.cpp
    live/live_socket_test.cpp
    live/live_updates_test.cpp
    live/server_announcements_test.cpp
    main.cpp
    media/audio_outputs_test.cpp
    media/audio_settings_test.cpp
    media/delivery_test.cpp
    media/display_mode_test.cpp
    media/download_capabilities_test.cpp
    media/episode_flow_test.cpp
    media/compressor_curve_test.cpp
    media/equalizer_chain_test.cpp
    media/language_test.cpp
    media/loudness_test.cpp
    media/lyrics_test.cpp
    media/music_preferences_test.cpp
    media/playback_information_test.cpp
    media/player_preferences_sync_test.cpp
    media/queue_navigation_test.cpp
    media/series_track_preferences_test.cpp
    media/stream_recovery_test.cpp
    media/stream_signing_test.cpp
    media/subtitle_assets_test.cpp
    media/track_choice_test.cpp
    media/viewing_client_test.cpp
    media/viewing_progress_test.cpp
    media/viewing_test.cpp
    members/active_member_test.cpp
    members/member_api_test.cpp
    members/member_lists_test.cpp
    members/member_live_session_test.cpp
    members/member_live_sessions_test.cpp
    members/member_manager_test.cpp
    members/offline_report_queue_test.cpp
    members/pin_service_test.cpp
    members/pin_store_test.cpp
    members/send_arbitrator_test.cpp
    members/watch_together_access_test.cpp
    members/watch_together_test.cpp
    party/party_client_test.cpp
    party/party_clock_test.cpp
    party/party_playback_test.cpp
    party/reasons_test.cpp
    party/standing_test.cpp
    platform/player_test.cpp
    playback/device_party_player_test.cpp
    playback/disc_menu_test.cpp
    playback/encoded_session_test.cpp
    playback/endpoint_client_test.cpp
    playback/music_interruption_test.cpp
    playback/music_limit_test.cpp
    playback/music_playback_test.cpp
    playback/music_queue_store_test.cpp
    playback/music_sound_test.cpp
    playback/now_playing_test.cpp
    playback/playback_adapter_test.cpp
    playback/playback_authority_test.cpp
    playback/playback_commands_test.cpp
    playback/playback_coordinator_test.cpp
    playback/playback_queue_test.cpp
    playback/radio_player_test.cpp
    playback/recovery_store_test.cpp
    playback/session_client_test.cpp
    playback/shared_player_test.cpp
    playback/song_lookup_test.cpp
    playback/track_sources_test.cpp
    playback/video_playback_test.cpp
    playback/video_session_test.cpp
    playback/video_title_test.cpp
    settings/account_test.cpp
    settings/appearance_test.cpp
    settings/equalizer_files_test.cpp
    settings/equalizer_test.cpp
    settings/quality_limit_test.cpp
    settings/sidebar_test.cpp
    # The sound chain of the Kotlin layer, whose filters are measured against the curve of the equalizer.
    ../kotlin/src/main/cpp/sound_chain.cpp
    ../../baander-audio-core/src/limiter.cpp
    kotlin/sound_chain_test.cpp
)
target_link_libraries(baander_client_tests PRIVATE baander::client)
target_include_directories(baander_client_tests PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}" ../src ../kotlin/src/main/cpp ../../baander-audio-core/include)
target_include_directories(baander_client_tests SYSTEM PRIVATE ../third_party)
target_compile_definitions(baander_client_tests PRIVATE
    BAANDER_REPOSITORY_FIXTURES="${CMAKE_CURRENT_SOURCE_DIR}/../../../tests/Fixtures"
    BAANDER_STORED_ENTRIES="${CMAKE_CURRENT_SOURCE_DIR}/stored"
    # doctest declares the standard streams itself otherwise, and MSVC's string_view needs their definition.
    DOCTEST_CONFIG_USE_STD_HEADERS)
target_compile_options(baander_client_tests PRIVATE $<$<CXX_COMPILER_ID:MSVC>:/utf-8>)
add_test(NAME baander_client COMMAND baander_client_tests)

# An app in C, compiled as C.
add_executable(baander_client_c_test c/interface_test.c)
set_target_properties(baander_client_c_test PROPERTIES
    C_STANDARD 11 C_STANDARD_REQUIRED ON C_EXTENSIONS OFF
    # The C compiler can be of another make than the C++ one, which links.
    POSITION_INDEPENDENT_CODE ON)
target_link_libraries(baander_client_c_test PRIVATE baander::client)
target_compile_options(baander_client_c_test PRIVATE
    $<$<C_COMPILER_ID:GNU,Clang,AppleClang>:-Wall;-Wextra;-Wpedantic;-Wshadow>)
# strcpy and its kin are standard C.
target_compile_definitions(baander_client_c_test PRIVATE $<$<C_COMPILER_ID:MSVC>:_CRT_SECURE_NO_WARNINGS>)
add_test(NAME baander_client_c COMMAND baander_client_c_test)
