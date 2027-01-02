qt_add_executable(tst_identity core/tst_identity.cpp)
target_link_libraries(tst_identity PRIVATE core Qt6::Test)
add_test(NAME tst_identity COMMAND tst_identity)

qt_add_executable(tst_device_identity core/tst_device_identity.cpp)
target_link_libraries(tst_device_identity PRIVATE core Qt6::Test)
add_test(NAME tst_device_identity COMMAND tst_device_identity)

qt_add_executable(tst_client_bridge core/tst_client_bridge.cpp)
target_link_libraries(tst_client_bridge PRIVATE core Qt6::Test)
add_test(NAME tst_client_bridge COMMAND tst_client_bridge)

qt_add_executable(tst_dpop_proof core/tst_dpop_proof.cpp)
target_link_libraries(tst_dpop_proof PRIVATE core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_dpop_proof COMMAND tst_dpop_proof)

qt_add_executable(tst_key_storage core/tst_key_storage.cpp)
target_link_libraries(tst_key_storage PRIVATE core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_key_storage COMMAND tst_key_storage)

qt_add_executable(tst_secure_file core/tst_secure_file.cpp private_file.h)
target_link_libraries(tst_secure_file PRIVATE core Qt6::Test)
add_test(NAME tst_secure_file COMMAND tst_secure_file)

qt_add_executable(tst_qt_files core/tst_qt_files.cpp)
target_link_libraries(tst_qt_files PRIVATE core Qt6::Test)
add_test(NAME tst_qt_files COMMAND tst_qt_files)

qt_add_executable(tst_qt_http core/tst_qt_http.cpp)
target_link_libraries(tst_qt_http PRIVATE core Qt6::Test)
add_test(NAME tst_qt_http COMMAND tst_qt_http)

qt_add_executable(tst_qt_web_socket core/tst_qt_web_socket.cpp)
target_link_libraries(tst_qt_web_socket PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_qt_web_socket COMMAND tst_qt_web_socket)

qt_add_executable(tst_api_client core/tst_api_client.cpp)
target_link_libraries(tst_api_client PRIVATE core Qt6::Test)
add_test(NAME tst_api_client COMMAND tst_api_client)

qt_add_executable(tst_box_config core/tst_box_config.cpp)
target_link_libraries(tst_box_config PRIVATE core Qt6::Test)
add_test(NAME tst_box_config COMMAND tst_box_config)

qt_add_executable(tst_device_flow core/tst_device_flow.cpp)
target_link_libraries(tst_device_flow PRIVATE core Qt6::Test)
add_test(NAME tst_device_flow COMMAND tst_device_flow)

qt_add_executable(tst_member_store core/tst_member_store.cpp)
target_link_libraries(tst_member_store PRIVATE core Qt6::Test)
add_test(NAME tst_member_store COMMAND tst_member_store)

qt_add_executable(tst_member_pin core/tst_member_pin.cpp)
target_link_libraries(tst_member_pin PRIVATE core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_member_pin COMMAND tst_member_pin)

qt_add_executable(tst_member_switch core/tst_member_switch.cpp)
target_link_libraries(tst_member_switch PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_member_switch COMMAND tst_member_switch)

qt_add_executable(tst_live_playback core/tst_live_playback.cpp)
target_link_libraries(tst_live_playback PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_live_playback COMMAND tst_live_playback)

qt_add_executable(tst_playback_session_client core/tst_playback_session_client.cpp)
target_link_libraries(tst_playback_session_client PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_playback_session_client COMMAND tst_playback_session_client)

qt_add_executable(tst_playback_queue core/tst_playback_queue.cpp)
target_link_libraries(tst_playback_queue PRIVATE core Qt6::Test)
add_test(NAME tst_playback_queue COMMAND tst_playback_queue)

qt_add_executable(tst_song_lookup core/tst_song_lookup.cpp)
target_link_libraries(tst_song_lookup PRIVATE core Qt6::Test)
add_test(NAME tst_song_lookup COMMAND tst_song_lookup)

qt_add_executable(tst_send_arbitrator core/tst_send_arbitrator.cpp)
target_link_libraries(tst_send_arbitrator PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_send_arbitrator COMMAND tst_send_arbitrator)

qt_add_executable(tst_watch_together core/tst_watch_together.cpp)
target_link_libraries(tst_watch_together PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_watch_together COMMAND tst_watch_together)

qt_add_executable(tst_playback_overlay
    app/tst_playback_overlay.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/playback_overlay.cpp)
set_target_properties(tst_playback_overlay PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_include_directories(tst_playback_overlay PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/../src")
target_link_libraries(tst_playback_overlay PRIVATE core playback Qt6::Test Qt6::Gui Qt6::Quick)
add_test(NAME tst_playback_overlay COMMAND tst_playback_overlay)

# Skips itself without OpenGL: start it by hand in a graphical session.
qt_add_executable(tst_mpv_video_surface
    app/tst_mpv_video_surface.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/mpv_video_surface.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/mpv_video_surface.h)
set_target_properties(tst_mpv_video_surface PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_link_libraries(tst_mpv_video_surface PRIVATE core playback Qt6::Test Qt6::OpenGL Qt6::Quick)
add_test(NAME tst_mpv_video_surface COMMAND tst_mpv_video_surface)

qt_add_executable(tst_desktop_image_provider
    app/tst_desktop_image_provider.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/desktop_image_provider.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/desktop_image_provider.h
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/page_picture_provider.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/page_picture_provider.h)
set_target_properties(tst_desktop_image_provider PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_link_libraries(tst_desktop_image_provider PRIVATE desktop core Qt6::Test Qt6::Gui Qt6::Quick)
add_test(NAME tst_desktop_image_provider COMMAND tst_desktop_image_provider)

qt_add_executable(tst_input_mapping input/tst_input_mapping.cpp)
target_link_libraries(tst_input_mapping PRIVATE input Qt6::Test)
add_test(NAME tst_input_mapping COMMAND tst_input_mapping)

qt_add_executable(tst_input_manager input/tst_input_manager.cpp)
set_target_properties(tst_input_manager PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_link_libraries(tst_input_manager PRIVATE input Qt6::Test Qt6::Quick)
add_test(NAME tst_input_manager COMMAND tst_input_manager)

if(TARGET PkgConfig::SDL3)
    qt_add_executable(tst_sdl3_gamepad input/tst_sdl3_gamepad.cpp)
    target_link_libraries(tst_sdl3_gamepad PRIVATE input PkgConfig::SDL3 Qt6::Test)
    add_test(NAME tst_sdl3_gamepad COMMAND tst_sdl3_gamepad)
endif()

qt_add_executable(tst_app_controller app/tst_app_controller.cpp)
target_link_libraries(tst_app_controller PRIVATE appsupport core playback Qt6::Test Qt6::WebSockets)
add_test(NAME tst_app_controller COMMAND tst_app_controller)

qt_add_executable(tst_desktop_destinations app/tst_desktop_destinations.cpp)
target_link_libraries(tst_desktop_destinations PRIVATE appsupport core playback Qt6::Test Qt6::WebSockets)
add_test(NAME tst_desktop_destinations COMMAND tst_desktop_destinations)

qt_add_executable(tst_desktop_party app/tst_desktop_party.cpp)
target_link_libraries(tst_desktop_party PRIVATE appsupport core playback Qt6::Test Qt6::WebSockets)
add_test(NAME tst_desktop_party COMMAND tst_desktop_party)

qt_add_executable(tst_now_playing app/tst_now_playing.cpp)
target_link_libraries(tst_now_playing PRIVATE appsupport core playback Qt6::Test Qt6::WebSockets)
add_test(NAME tst_now_playing COMMAND tst_now_playing)

qt_add_executable(tst_application_menu platform/tst_application_menu.cpp)
target_link_libraries(tst_application_menu PRIVATE platform Qt6::Test)
add_test(NAME tst_application_menu COMMAND tst_application_menu)

qt_add_executable(tst_window_buttons platform/tst_window_buttons.cpp)
target_link_libraries(tst_window_buttons PRIVATE platform Qt6::Test)
add_test(NAME tst_window_buttons COMMAND tst_window_buttons)

qt_add_executable(tst_library_path platform/tst_library_path.cpp)
target_link_libraries(tst_library_path PRIVATE platform Qt6::Test)
add_test(NAME tst_library_path COMMAND tst_library_path)

qt_add_executable(tst_file_stream books/tst_file_stream.cpp ../src/books/file_stream.cpp ../src/books/file_stream.h)
target_link_libraries(tst_file_stream PRIVATE books Qt6::Test)
add_test(NAME tst_file_stream COMMAND tst_file_stream)

# A view of another version, where the program that looks for one finds it: in its own folder, or beside a bundle on macOS.
add_library(other_book_view MODULE books/other_version.cpp books/other_version.json)
target_link_libraries(other_book_view PRIVATE books)
set_target_properties(other_book_view PROPERTIES AUTOMOC ON PREFIX "" OUTPUT_NAME "baander-book-view"
    LIBRARY_OUTPUT_DIRECTORY "${CMAKE_CURRENT_BINARY_DIR}/other_version")
qt_add_executable(tst_book_view_loader books/tst_book_view_loader.cpp)
target_link_libraries(tst_book_view_loader PRIVATE desktop Qt6::Test)
string(REPLACE "-" "~" _packaged_version "${BAANDER_QT_VERSION}")
target_compile_definitions(tst_book_view_loader PRIVATE PACKAGED_VERSION="${_packaged_version}")
set_target_properties(tst_book_view_loader PROPERTIES RUNTIME_OUTPUT_DIRECTORY "${CMAKE_CURRENT_BINARY_DIR}/other_version")
if(APPLE)
    set_target_properties(other_book_view PROPERTIES SUFFIX ".dylib")
    set_target_properties(tst_book_view_loader PROPERTIES MACOSX_BUNDLE TRUE)
endif()
add_dependencies(tst_book_view_loader other_book_view)
add_test(NAME tst_book_view_loader COMMAND tst_book_view_loader)
if(WIN32)
    # The media libraries lie beside the other programs.
    set_tests_properties(tst_book_view_loader PROPERTIES
        ENVIRONMENT_MODIFICATION "PATH=path_list_append:${CMAKE_RUNTIME_OUTPUT_DIRECTORY}")
endif()

if(TARGET book_view_module)
    qt_add_executable(tst_book_view_module books/tst_book_view_module.cpp)
    target_link_libraries(tst_book_view_module PRIVATE books platform playback typographycore Qt6::Network Qt6::Quick Qt6::Test)
    target_compile_definitions(tst_book_view_module PRIVATE
        BAANDER_BOOK_VIEW_MODULE="$<TARGET_FILE:book_view_module>" BAANDER_QT_VERSION="${BAANDER_QT_VERSION}")
    set_target_properties(tst_book_view_module PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
    add_dependencies(tst_book_view_module book_view_module)
    add_test(NAME tst_book_view_module COMMAND tst_book_view_module)
    # A container lets no process make the namespaces that the sandbox of the browser view is built from.
    set_tests_properties(tst_book_view_module PROPERTIES ENVIRONMENT "QT_QPA_PLATFORM=offscreen;QTWEBENGINE_DISABLE_SANDBOX=1")
endif()

qt_add_executable(tst_single_instance platform/tst_single_instance.cpp)
target_link_libraries(tst_single_instance PRIVATE platform Qt6::Test)
target_compile_definitions(tst_single_instance PRIVATE BAANDER_APP_BINARY="$<TARGET_FILE:app>")
add_dependencies(tst_single_instance app)
add_test(NAME tst_single_instance COMMAND tst_single_instance)


# It starts the client itself, which finds its view for books beside it or reports that it is missing.
qt_add_executable(tst_start_check app/tst_start_check.cpp)
target_link_libraries(tst_start_check PRIVATE Qt6::Test)
target_compile_definitions(tst_start_check PRIVATE BAANDER_APP_BINARY="$<TARGET_FILE:app>"
    BAANDER_HAS_LIBMPV=$<IF:$<TARGET_EXISTS:mpv::libmpv>,true,false>
    BAANDER_HAS_BOOKS=$<IF:$<TARGET_EXISTS:book_view_module>,true,false>
    BAANDER_HAS_GAMEPADS=$<IF:$<TARGET_EXISTS:PkgConfig::SDL3>,true,false>)
add_dependencies(tst_start_check app)
if(TARGET book_view_module)
    add_dependencies(tst_start_check book_view_module)
endif()
add_test(NAME tst_start_check COMMAND tst_start_check)

qt_add_executable(tst_ui_mode_store app/tst_ui_mode_store.cpp)
target_link_libraries(tst_ui_mode_store PRIVATE appsupport Qt6::Test)
add_test(NAME tst_ui_mode_store COMMAND tst_ui_mode_store)

qt_add_executable(tst_desktop_integration qml/tst_desktop_integration.cpp)
target_link_libraries(tst_desktop_integration
    PRIVATE appsupport core playback input desktop
    themeplugin typographyplugin componentsplugin screensplugin
    desktop_themeplugin desktop_componentsplugin desktop_screensplugin desktop_shellplugin desktopauthplugin
    Qt6::Quick Qt6::QuickControls2 Qt6::Test Qt6::WebSockets)
target_include_directories(tst_desktop_integration PRIVATE
    "${CMAKE_CURRENT_SOURCE_DIR}/app" "${CMAKE_CURRENT_SOURCE_DIR}/core" "${CMAKE_CURRENT_SOURCE_DIR}/../src")
target_compile_definitions(tst_desktop_integration PRIVATE
    BAANDER_QT_MAIN_QML_PATH="${CMAKE_CURRENT_SOURCE_DIR}/../src/app/Main.qml")
set_target_properties(tst_desktop_integration PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_desktop_integration COMMAND tst_desktop_integration)

qt_add_executable(tst_member_api core/tst_member_api.cpp)
target_link_libraries(tst_member_api PRIVATE core Qt6::Test)
add_test(NAME tst_member_api COMMAND tst_member_api)

qt_add_executable(tst_lyrics_model core/tst_lyrics_model.cpp)
target_link_libraries(tst_lyrics_model PRIVATE core Qt6::Test)
add_test(NAME tst_lyrics_model COMMAND tst_lyrics_model)

qt_add_executable(tst_fonts typography/tst_fonts.cpp)
target_link_libraries(tst_fonts PRIVATE typographycore Qt6::Test Qt6::Gui)
add_test(NAME tst_fonts COMMAND tst_fonts)

qt_add_executable(tst_late_fonts typography/tst_late_fonts.cpp)
target_link_libraries(tst_late_fonts PRIVATE typographycore Qt6::Test Qt6::Gui)
add_test(NAME tst_late_fonts COMMAND tst_late_fonts)

qt_add_executable(tst_qml qml/tst_qml.cpp qml/facts.h qml/held_key.h qml/pointer_shape.h qml/screen_reader.h qml/scripted_book_view.h qml/scripted_client.cpp qml/scripted_client.h
    qml/scripted_downloads.cpp qml/scripted_downloads.h
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/page_picture_provider.cpp
    ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/page_picture_provider.h)
target_link_libraries(tst_qml PRIVATE playback desktop typographycore themeplugin typographyplugin componentsplugin screensplugin desktop_themeplugin desktop_componentsplugin desktop_shellplugin desktop_screensplugin Qt6::Quick Qt6::QuickTest)
# The key of the client core's own tests signs the requests of ScriptedClient.
target_include_directories(tst_qml PRIVATE "${PROJECT_SOURCE_DIR}/../../packages/baander-client-core/tests")
# tst_qml.cpp imports the static Theme plugin; the import scan would only look for Qt's shared plugins.
set_target_properties(tst_qml PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_compile_definitions(tst_qml PRIVATE QUICK_TEST_SOURCE_DIR="${CMAKE_CURRENT_SOURCE_DIR}/qml")
# One CTest entry per file, so they run side by side.
file(GLOB qml_test_files CONFIGURE_DEPENDS "${CMAKE_CURRENT_SOURCE_DIR}/qml/tst_*.qml")
foreach(file IN LISTS qml_test_files)
    cmake_path(GET file STEM name)
    add_test(NAME "qml/${name}" COMMAND tst_qml -input "${file}")
    list(APPEND qml_tests "qml/${name}")
endforeach()
# A page finds its position again when its first frames are late, too.
add_test(NAME qml/late_frames COMMAND tst_qml -input "${CMAKE_CURRENT_SOURCE_DIR}/qml/tst_desktop_page_position.qml")
set_tests_properties(qml/late_frames PROPERTIES ENVIRONMENT "QT_QPA_PLATFORM=offscreen;QT_QPA_UPDATE_IDLE_TIME=100")
# Covers keep their size on a screen with two device pixels per pixel.
add_test(NAME qml/artwork_at_scale_2 COMMAND tst_qml -input "${CMAKE_CURRENT_SOURCE_DIR}/qml/tst_artwork_size.qml")
set_tests_properties(qml/artwork_at_scale_2 PROPERTIES ENVIRONMENT "QT_QPA_PLATFORM=offscreen;QT_SCALE_FACTOR=2")
# The papers of the reader and the marks on them are drawn without a graphics card, too.
add_test(NAME qml/paper_without_graphics_card COMMAND tst_qml -input "${CMAKE_CURRENT_SOURCE_DIR}/qml/tst_desktop_reading.qml"
    DesktopReading::test_the_paper_colours_the_page_and_moves_nothing DesktopReading::test_lines_that_overlap_are_one_colour
    DesktopReading::test_a_highlight_is_ink_on_the_page)
set_tests_properties(qml/paper_without_graphics_card PROPERTIES ENVIRONMENT "QT_QPA_PLATFORM=offscreen;QT_QUICK_BACKEND=software")

qt_add_executable(tst_now_playing_integration qml/tst_now_playing_integration.cpp)
target_link_libraries(tst_now_playing_integration
    PRIVATE themeplugin typographyplugin componentsplugin screensplugin core playback Qt6::Quick Qt6::Test)
set_target_properties(tst_now_playing_integration PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_now_playing_integration COMMAND tst_now_playing_integration)

qt_add_executable(tst_equalizer_integration qml/tst_equalizer_integration.cpp qml/scripted_client.cpp qml/scripted_client.h
    qml/scripted_downloads.cpp qml/scripted_downloads.h)
target_link_libraries(tst_equalizer_integration
    PRIVATE desktop_themeplugin desktop_componentsplugin desktop_screensplugin typographyplugin desktop core playback
    Qt6::Quick Qt6::QuickControls2 Qt6::Test)
target_include_directories(tst_equalizer_integration PRIVATE "${PROJECT_SOURCE_DIR}/../../packages/baander-client-core/tests")
set_target_properties(tst_equalizer_integration PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_equalizer_integration COMMAND tst_equalizer_integration)

foreach(tv_app_test tst_app_integration tst_tv_focus)
    qt_add_executable(${tv_app_test} qml/${tv_app_test}.cpp qml/app_qml_fixture.h
        ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/desktop_image_provider.cpp
        ${CMAKE_CURRENT_SOURCE_DIR}/../src/app/desktop_image_provider.h)
    target_link_libraries(${tv_app_test}
        PRIVATE themeplugin typographyplugin typographycore componentsplugin screensplugin appsupport desktop core playback Qt6::Quick Qt6::Test Qt6::WebSockets)
    target_include_directories(${tv_app_test} PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/app" "${CMAKE_CURRENT_SOURCE_DIR}/core" "${CMAKE_CURRENT_SOURCE_DIR}/../src")
    set_target_properties(${tv_app_test} PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
    add_test(NAME ${tv_app_test} COMMAND ${tv_app_test})
endforeach()


qt_add_executable(tst_desktop_server_config desktop/tst_desktop_server_config.cpp)
target_link_libraries(tst_desktop_server_config PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_server_config COMMAND tst_desktop_server_config)

qt_add_executable(tst_desktop_discovery desktop/tst_server_discovery.cpp)
target_link_libraries(tst_desktop_discovery PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_discovery COMMAND tst_desktop_discovery)

qt_add_executable(tst_desktop_appearance desktop/tst_desktop_appearance.cpp)
target_link_libraries(tst_desktop_appearance PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_appearance COMMAND tst_desktop_appearance)

qt_add_executable(tst_window_placement desktop/tst_window_placement.cpp)
target_link_libraries(tst_window_placement PRIVATE desktop core Qt6::Gui Qt6::Test)
add_test(NAME tst_window_placement COMMAND tst_window_placement)

qt_add_executable(tst_client_script desktop/tst_client_script.cpp)
target_link_libraries(tst_client_script PRIVATE desktop core Qt6::Qml Qt6::Test)
add_test(NAME tst_client_script COMMAND tst_client_script)

qt_add_executable(tst_desktop_auth desktop/tst_desktop_auth.cpp desktop/desktop_test_helpers.h)
target_link_libraries(tst_desktop_auth PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_auth COMMAND tst_desktop_auth)

qt_add_executable(tst_desktop_pending_logouts desktop/tst_desktop_pending_logouts.cpp desktop/desktop_test_helpers.h)
target_link_libraries(tst_desktop_pending_logouts PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_pending_logouts COMMAND tst_desktop_pending_logouts)

qt_add_executable(tst_download_transfers downloads/tst_download_transfers.cpp downloads/transfer_server.h)
target_compile_definitions(tst_download_transfers PRIVATE
    BAANDER_STORED_ENTRIES="${CMAKE_CURRENT_SOURCE_DIR}/../../../packages/baander-client-core/tests/stored")
target_link_libraries(tst_download_transfers PRIVATE core Qt6::Test)
add_test(NAME tst_download_transfers COMMAND tst_download_transfers)

qt_add_executable(tst_desktop_downloads desktop/tst_desktop_downloads.cpp desktop/desktop_test_helpers.h
    downloads/transfer_server.h)
target_link_libraries(tst_desktop_downloads PRIVATE desktop core Qt6::Test)
add_test(NAME tst_desktop_downloads COMMAND tst_desktop_downloads)

find_program(BAANDER_DBUS_RUN_SESSION NAMES dbus-run-session)
# These three speak with the desktop over D-Bus. Windows and macOS have calls of their own for it and no D-Bus.
if(TARGET Qt6::DBus AND BAANDER_DBUS_RUN_SESSION)
    # dbus-daemon refuses a user without a passwd entry, as in a container started with a bare uid.
    execute_process(COMMAND "${BAANDER_DBUS_RUN_SESSION}" -- "${CMAKE_COMMAND}" -E true
        RESULT_VARIABLE BAANDER_DBUS_SESSION_RESULT OUTPUT_QUIET ERROR_QUIET)
    qt_add_executable(tst_file_manager desktop/tst_file_manager.cpp)
    target_link_libraries(tst_file_manager PRIVATE desktop Qt6::DBus Qt6::Gui Qt6::Test)
    qt_add_executable(tst_mpris_controls platform/tst_mpris_controls.cpp)
    target_link_libraries(tst_mpris_controls PRIVATE appsupport core playback Qt6::DBus Qt6::Test Qt6::WebSockets)
    qt_add_executable(tst_system_integration platform/tst_system_integration.cpp)
    target_link_libraries(tst_system_integration PRIVATE appsupport core playback Qt6::DBus Qt6::Test Qt6::WebSockets)
    foreach(name IN ITEMS tst_file_manager tst_mpris_controls tst_system_integration)
        if(BAANDER_DBUS_SESSION_RESULT EQUAL 0)
            add_test(NAME ${name} COMMAND "${BAANDER_DBUS_RUN_SESSION}" -- $<TARGET_FILE:${name}>)
            set_tests_properties(${name} PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=offscreen)
        else()
            message(STATUS "baander-qt tests: no D-Bus session can start; ${name} is built but not registered")
        endif()
    endforeach()
endif()

qt_add_executable(tst_desktop_live desktop/tst_desktop_live.cpp desktop/desktop_test_helpers.h)
target_link_libraries(tst_desktop_live
    PRIVATE desktop core desktop_themeplugin typographyplugin desktop_componentsplugin
    Qt6::Quick Qt6::QuickControls2 Qt6::Test Qt6::WebSockets)
set_target_properties(tst_desktop_live PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_desktop_live COMMAND tst_desktop_live)

qt_add_executable(tst_desktop_auth_qml desktop/tst_desktop_auth_qml.cpp qml/held_key.h qml/screen_reader.h)
target_link_libraries(tst_desktop_auth_qml
    PRIVATE desktop core themeplugin desktop_themeplugin desktop_componentsplugin typographyplugin desktopauthplugin Qt6::Quick Qt6::QuickTest Qt6::Qml)
target_compile_definitions(tst_desktop_auth_qml PRIVATE
    QUICK_TEST_SOURCE_DIR="${CMAKE_CURRENT_SOURCE_DIR}/desktop/qml")
set_target_properties(tst_desktop_auth_qml PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_desktop_auth_qml COMMAND tst_desktop_auth_qml)

qt_add_executable(tst_viewing_progress playback/tst_viewing_progress.cpp)
target_link_libraries(tst_viewing_progress PRIVATE playback core Qt6::Test)
add_test(NAME tst_viewing_progress COMMAND tst_viewing_progress)

qt_add_executable(tst_refresh_rate playback/tst_refresh_rate.cpp)
target_link_libraries(tst_refresh_rate PRIVATE playback core Qt6::Test)
add_test(NAME tst_refresh_rate COMMAND tst_refresh_rate)

qt_add_executable(tst_display_mode_controller playback/tst_display_mode_controller.cpp)
target_link_libraries(tst_display_mode_controller PRIVATE playback core Qt6::Test)
add_test(NAME tst_display_mode_controller COMMAND tst_display_mode_controller)

qt_add_executable(tst_output_options playback/tst_output_options.cpp)
target_link_libraries(tst_output_options PRIVATE playback core Qt6::Test)
add_test(NAME tst_output_options COMMAND tst_output_options)

qt_add_executable(tst_playback_engine playback/tst_playback_engine.cpp)
target_link_libraries(tst_playback_engine PRIVATE playback core Qt6::Test)
add_test(NAME tst_playback_engine COMMAND tst_playback_engine)

qt_add_executable(tst_sound_output_watch playback/tst_sound_output_watch.cpp)
target_link_libraries(tst_sound_output_watch PRIVATE playback Qt6::Test)
add_test(NAME tst_sound_output_watch COMMAND tst_sound_output_watch)

qt_add_executable(tst_mpv playback/tst_mpv.cpp)
target_link_libraries(tst_mpv PRIVATE playback core Qt6::Gui Qt6::Test)
target_compile_definitions(tst_mpv PRIVATE BAANDER_QT_FFMPEG="${BAANDER_QT_MEDIA_PREFIX_RESOLVED}/bin/ffmpeg")
add_test(NAME tst_mpv COMMAND tst_mpv)

qt_add_executable(tst_mpv_resilience playback/tst_mpv_resilience.cpp)
target_link_libraries(tst_mpv_resilience PRIVATE playback core Qt6::Test)
add_test(NAME tst_mpv_resilience COMMAND tst_mpv_resilience)

qt_add_executable(tst_media_certificates playback/tst_media_certificates.cpp)
target_link_libraries(tst_media_certificates PRIVATE playback core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_media_certificates COMMAND tst_media_certificates)

qt_add_executable(tst_mpv_video_player playback/tst_mpv_video_player.cpp)
target_link_libraries(tst_mpv_video_player PRIVATE playback core Qt6::Test)
add_test(NAME tst_mpv_video_player COMMAND tst_mpv_video_player)

qt_add_executable(tst_player_session playback/tst_player_session.cpp)
target_link_libraries(tst_player_session PRIVATE playback core Qt6::Test)
add_test(NAME tst_player_session COMMAND tst_player_session)

qt_add_executable(tst_music_preferences playback/tst_music_preferences.cpp)
target_link_libraries(tst_music_preferences PRIVATE playback core Qt6::Test)
add_test(NAME tst_music_preferences COMMAND tst_music_preferences)

qt_add_executable(tst_loudness playback/tst_loudness.cpp)
target_link_libraries(tst_loudness PRIVATE playback core Qt6::Test)
add_test(NAME tst_loudness COMMAND tst_loudness)

qt_add_executable(tst_mpv_music_player playback/tst_mpv_music_player.cpp)
target_link_libraries(tst_mpv_music_player PRIVATE playback core Qt6::Test)
add_test(NAME tst_mpv_music_player COMMAND tst_mpv_music_player)

qt_add_executable(tst_music_engine playback/tst_music_engine.cpp)
target_link_libraries(tst_music_engine PRIVATE playback core Qt6::Test)
add_test(NAME tst_music_engine COMMAND tst_music_engine)

qt_add_executable(tst_music_local_playback playback/tst_music_local_playback.cpp)
target_link_libraries(tst_music_local_playback PRIVATE playback core Qt6::Test)
add_test(NAME tst_music_local_playback COMMAND tst_music_local_playback)

qt_add_executable(tst_music_mpv playback/tst_music_mpv.cpp)
target_link_libraries(tst_music_mpv PRIVATE playback core Qt6::Test)
add_test(NAME tst_music_mpv COMMAND tst_music_mpv)

qt_add_executable(tst_spoken_mpv playback/tst_spoken_mpv.cpp)
target_link_libraries(tst_spoken_mpv PRIVATE playback core Qt6::Test)
add_test(NAME tst_spoken_mpv COMMAND tst_spoken_mpv)

qt_add_executable(tst_party_sync playback/tst_party_sync.cpp)
target_link_libraries(tst_party_sync PRIVATE playback core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_party_sync COMMAND tst_party_sync)

qt_add_executable(tst_audio_outputs playback/tst_audio_outputs.cpp)
target_link_libraries(tst_audio_outputs PRIVATE playback core Qt6::Test)
add_test(NAME tst_audio_outputs COMMAND tst_audio_outputs)

qt_add_executable(tst_audio_analysis playback/tst_audio_analysis.cpp)
target_link_libraries(tst_audio_analysis PRIVATE playback core Qt6::Test)
if(BAANDER_QT_HAVE_FFMPEG)
    target_compile_definitions(tst_audio_analysis PRIVATE BAANDER_QT_HAVE_FFMPEG=1)
    target_link_libraries(tst_audio_analysis PRIVATE baander::qt_ffmpeg)
endif()
add_test(NAME tst_audio_analysis COMMAND tst_audio_analysis)

qt_add_executable(tst_disc_menu playback/tst_disc_menu.cpp)
target_link_libraries(tst_disc_menu PRIVATE playback core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_disc_menu COMMAND tst_disc_menu)

qt_add_executable(tst_qualify qualify/tst_qualify.cpp)
target_link_libraries(tst_qualify PRIVATE qualifycore core playback Qt6::Test)
target_compile_definitions(tst_qualify PRIVATE
    BAANDER_QUALIFY_BINARY="$<TARGET_FILE:qualify>")
add_dependencies(tst_qualify qualify)
add_test(NAME tst_qualify COMMAND tst_qualify)

qt_add_executable(tst_qualify_qml qualify/tst_qualify_qml.cpp)
target_link_libraries(tst_qualify_qml PRIVATE
    qualifyuiplugin themeplugin typographyplugin componentsplugin Qt6::Quick Qt6::QuickTest)
target_compile_definitions(tst_qualify_qml PRIVATE
    QUICK_TEST_SOURCE_DIR="${CMAKE_CURRENT_SOURCE_DIR}/qualify/qml")
set_target_properties(tst_qualify_qml PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
add_test(NAME tst_qualify_qml COMMAND tst_qualify_qml)

qt_add_executable(tst_preview_integration preview/tst_preview_integration.cpp)
target_link_libraries(tst_preview_integration PRIVATE core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_preview_integration COMMAND tst_preview_integration)
set_tests_properties(tst_preview_integration PROPERTIES TIMEOUT 240)

qt_add_executable(tst_preview_desktop preview/tst_preview_desktop.cpp)
target_link_libraries(tst_preview_desktop PRIVATE appsupport desktop core playback Qt6::Test Qt6::WebSockets)
add_test(NAME tst_preview_desktop COMMAND tst_preview_desktop)
set_tests_properties(tst_preview_desktop PROPERTIES TIMEOUT 400)

qt_add_executable(tst_preview_names preview/tst_preview_names.cpp)
target_link_libraries(tst_preview_names PRIVATE desktop core Qt6::Test Qt6::WebSockets)
add_test(NAME tst_preview_names COMMAND tst_preview_names)
set_tests_properties(tst_preview_names PROPERTIES TIMEOUT 400)

add_test(NAME tst_packaging COMMAND bash "${CMAKE_CURRENT_SOURCE_DIR}/../packaging/tests/check-packaging.sh")

find_program(BAANDER_NODE_EXECUTABLE NAMES node nodejs)
if(BAANDER_NODE_EXECUTABLE)
    add_test(NAME tst_typography_audit
        COMMAND "${BAANDER_NODE_EXECUTABLE}" "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-typography.mjs")
    add_test(NAME tst_typography_audit_self
        COMMAND "${BAANDER_NODE_EXECUTABLE}" --test "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-typography.test.mjs")
    add_test(NAME tst_layout_color_audit
        COMMAND "${BAANDER_NODE_EXECUTABLE}" "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-layout-colors.mjs")
    add_test(NAME tst_layout_color_audit_self
        COMMAND "${BAANDER_NODE_EXECUTABLE}" --test "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-layout-colors.test.mjs")
    add_test(NAME tst_object_literal_audit
        COMMAND "${BAANDER_NODE_EXECUTABLE}" "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-object-literals.mjs")
    add_test(NAME tst_object_literal_audit_self
        COMMAND "${BAANDER_NODE_EXECUTABLE}" --test "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-object-literals.test.mjs")
    add_test(NAME tst_accessible_names_audit
        COMMAND "${BAANDER_NODE_EXECUTABLE}" "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-accessible-names.mjs")
    add_test(NAME tst_accessible_names_audit_self
        COMMAND "${BAANDER_NODE_EXECUTABLE}" --test "${CMAKE_CURRENT_SOURCE_DIR}/../scripts/check-accessible-names.test.mjs")
endif()

set_tests_properties(tst_identity tst_dpop_proof tst_key_storage tst_api_client tst_box_config
    tst_device_flow tst_member_store tst_member_pin tst_member_switch tst_live_playback tst_send_arbitrator tst_playback_session_client tst_playback_queue tst_song_lookup
    tst_watch_together tst_playback_overlay tst_mpv_video_surface tst_desktop_image_provider tst_input_mapping tst_input_manager
    tst_app_controller tst_desktop_destinations tst_desktop_party tst_now_playing tst_application_menu tst_window_buttons tst_start_check tst_ui_mode_store tst_desktop_integration tst_member_api
    tst_lyrics_model ${qml_tests} tst_now_playing_integration tst_equalizer_integration tst_app_integration tst_tv_focus
    tst_viewing_progress tst_refresh_rate tst_output_options tst_playback_engine tst_sound_output_watch tst_mpv tst_mpv_resilience tst_media_certificates
    tst_mpv_video_player tst_player_session tst_music_preferences tst_loudness tst_mpv_music_player tst_music_engine tst_music_local_playback tst_music_mpv tst_spoken_mpv tst_party_sync tst_audio_outputs tst_audio_analysis
    tst_disc_menu tst_qualify tst_qualify_qml tst_preview_integration tst_preview_desktop tst_preview_names
    tst_desktop_server_config tst_desktop_discovery tst_desktop_auth tst_desktop_pending_logouts tst_desktop_live tst_desktop_auth_qml tst_fonts tst_window_placement tst_client_script
    tst_device_identity tst_secure_file tst_qt_files tst_download_transfers tst_desktop_downloads
    PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=offscreen)
set_tests_properties(tst_single_instance PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=offscreen)
# Qt's offscreen platform has OpenGL on Linux only.
if(WIN32)
    set_tests_properties(tst_mpv_video_surface PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=windows)
elseif(APPLE)
    set_tests_properties(tst_mpv_video_surface PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=cocoa)
endif()
if(WIN32 OR APPLE)
    # It skips itself without OpenGL, which would pass for a picture that was drawn.
    set_tests_properties(tst_mpv_video_surface PROPERTIES FAIL_REGULAR_EXPRESSION "This platform has no OpenGL")
endif()
# A container lets no process make the namespaces that the sandbox of the browser view is built from.
set_tests_properties(tst_start_check PROPERTIES ENVIRONMENT "QT_QPA_PLATFORM=offscreen;QTWEBENGINE_DISABLE_SANDBOX=1")
if(WIN32 OR APPLE)
    # Without this backend it skips every check that a film refuses a server it cannot trust.
    set_tests_properties(tst_media_certificates PROPERTIES FAIL_REGULAR_EXPRESSION "needs Qt's OpenSSL backend")
endif()
if(TARGET tst_sdl3_gamepad)
    set_tests_properties(tst_sdl3_gamepad PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=offscreen)
endif()
