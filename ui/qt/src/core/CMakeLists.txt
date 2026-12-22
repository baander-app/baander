qt_add_library(core STATIC
    identity.cpp identity.h
    device_identity.cpp device_identity.h
    bridge/continuous_clock.cpp bridge/continuous_clock.h
    bridge/convert.cpp bridge/convert.h
    bridge/qt_http.cpp bridge/qt_http.h
    bridge/qt_storage.cpp bridge/qt_storage.h
    bridge/qt_loop_host.cpp bridge/qt_loop_host.h
    bridge/openssl_pin_hasher.cpp bridge/openssl_pin_hasher.h
    bridge/qt_web_socket.cpp bridge/qt_web_socket.h
    secure_file.cpp secure_file.h
    key_store.cpp key_store.h
    ed25519_key.cpp ed25519_key.h
    file_key_store.cpp file_key_store.h
    tpm_key_store.cpp tpm_key_store.h
    platform_key_store.cpp platform_key_store.h
    key_storage.cpp key_storage.h
    dpop_proof.cpp dpop_proof.h
    api_client.cpp api_client.h
    box_config.cpp box_config.h
    qr_code.cpp qr_code.h
    qrcodegen/qrcodegen.cpp qrcodegen/qrcodegen.hpp
    member_store.cpp member_store.h
    member_manager.cpp member_manager.h
    pin_store.cpp pin_store.h
    pin_service.cpp pin_service.h
    active_member.cpp active_member.h
    member_picker_model.cpp member_picker_model.h
    member_settings_model.cpp member_settings_model.h
    member_api.cpp member_api.h
    device_flow.cpp device_flow.h
    playback_adapter.cpp playback_adapter.h
    live_socket.cpp live_socket.h
    offline_report_queue.cpp offline_report_queue.h
    playback_authority.cpp playback_authority.h
    playback_endpoint_client.cpp playback_endpoint_client.h
    playback_recovery_store.cpp playback_recovery_store.h
    playback_session_client.cpp playback_session_client.h
    party_client.cpp party_client.h
    song_lookup.cpp song_lookup.h
    video_title.cpp video_title.h
    member_live_session.cpp member_live_session.h
    member_live_sessions.cpp member_live_sessions.h
    send_arbitrator.cpp send_arbitrator.h
    watch_together.cpp watch_together.h
    watch_together_access.cpp watch_together_access.h
    watch_together_reporter.cpp watch_together_reporter.h
    playback_queue.cpp playback_queue.h
    catalog_items.cpp catalog_items.h
    catalog_util.h
    catalog_home_model.cpp catalog_home_model.h
    catalog_grid_model.cpp catalog_grid_model.h
    catalog_detail_model.cpp catalog_detail_model.h
    catalog_search_model.cpp catalog_search_model.h
    lyrics_model.cpp lyrics_model.h
    viewing_model.cpp viewing_model.h
    viewing_client.cpp viewing_client.h
)
target_include_directories(core PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(core PUBLIC baander::client Qt6::Core Qt6::Network Qt6::WebSockets PRIVATE OpenSSL::Crypto)

# The TPM key store is built when tpm2-tss is available; otherwise the file backend is the only one.
find_package(PkgConfig QUIET)
if(PkgConfig_FOUND)
    pkg_check_modules(TSS2_ESYS QUIET IMPORTED_TARGET tss2-esys)
    pkg_check_modules(TSS2_TCTILDR QUIET IMPORTED_TARGET tss2-tctildr)
    if(TSS2_ESYS_FOUND AND TSS2_TCTILDR_FOUND)
        target_compile_definitions(core PRIVATE BAANDER_QT_HAVE_TPM2=1)
        target_link_libraries(core PRIVATE PkgConfig::TSS2_ESYS PkgConfig::TSS2_TCTILDR)
        message(STATUS "baander-qt core: TPM 2.0 key store enabled (tpm2-tss)")
    else()
        message(STATUS "baander-qt core: tpm2-tss not found; TPM key store disabled, file backend only")
    endif()
endif()

if(APPLE)
    target_sources(core PRIVATE keychain_key_storage.cpp keychain_key_storage.h)
    target_link_libraries(core PRIVATE "-framework Security" "-framework CoreFoundation")
endif()
if(WIN32)
    target_sources(core PRIVATE wincred_key_storage.cpp wincred_key_storage.h)
    target_link_libraries(core PRIVATE Advapi32 Crypt32)
endif()
