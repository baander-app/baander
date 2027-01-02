qt_add_library(appsupport STATIC
    app_controller.cpp app_controller.h
    member_client.cpp member_client.h
    display_identifier.cpp display_identifier.h
    ui_mode_store.cpp ui_mode_store.h
    now_playing.cpp now_playing.h
    system_integration.cpp system_integration.h
    system_quit.cpp system_quit.h
    termination_signals.cpp termination_signals.h)
target_include_directories(appsupport PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(appsupport PUBLIC core desktop playback input platform Qt6::Core Qt6::Gui Qt6::Network Qt6::WebSockets)

qt_add_executable(app main.cpp playback_overlay.cpp playback_overlay.h
    desktop_image_provider.cpp desktop_image_provider.h
    page_picture_provider.cpp page_picture_provider.h
    start_check.cpp start_check.h)
set_target_properties(app PROPERTIES OUTPUT_NAME baander)
foreach(_baander_icon IN ITEMS app.baander.svg app.baander.ico app.baander.icns)
    set_source_files_properties("${CMAKE_CURRENT_LIST_DIR}/../../icons/${_baander_icon}"
        PROPERTIES QT_RESOURCE_ALIAS "${_baander_icon}")
endforeach()
qt_add_resources(app "app_icon" PREFIX "/icons"
    FILES
        "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.svg"
        "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.ico"
        "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.icns")
if(WIN32)
    enable_language(RC)
    file(TO_CMAKE_PATH "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.ico" _baander_icon_path)
    set(BAANDER_APP_ICON "${_baander_icon_path}")
    configure_file("${CMAKE_CURRENT_SOURCE_DIR}/baander.rc.in" "${CMAKE_CURRENT_BINARY_DIR}/baander.rc" @ONLY)
    target_sources(app PRIVATE "${CMAKE_CURRENT_BINARY_DIR}/baander.rc")
    set_target_properties(app PROPERTIES WIN32_EXECUTABLE TRUE)
endif()
if(APPLE)
    configure_file("${CMAKE_CURRENT_SOURCE_DIR}/Info.plist.in" "${CMAKE_CURRENT_BINARY_DIR}/Info.plist" @ONLY)
    set_source_files_properties("${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.icns"
        PROPERTIES MACOSX_PACKAGE_LOCATION "Resources")
    target_sources(app PRIVATE "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.icns")
    set_target_properties(app PROPERTIES
        MACOSX_BUNDLE TRUE
        MACOSX_BUNDLE_INFO_PLIST "${CMAKE_CURRENT_BINARY_DIR}/Info.plist"
        MACOSX_BUNDLE_BUNDLE_NAME "Bånder"
        MACOSX_BUNDLE_GUI_IDENTIFIER "app.baander"
        MACOSX_BUNDLE_ICON_FILE "app.baander.icns"
        MACOSX_BUNDLE_BUNDLE_VERSION "${PROJECT_VERSION}"
        MACOSX_BUNDLE_SHORT_VERSION_STRING "${PROJECT_VERSION}"
        MACOSX_BUNDLE_COPYRIGHT "Copyright Bånder")
endif()
# Qt's own QML plugins are shared libraries; main.cpp imports the one static plugin itself.
qt_add_qml_module(app URI Baander.App VERSION 1.0 NO_IMPORT_SCAN QML_FILES Main.qml)
target_compile_definitions(app PRIVATE
    BAANDER_QT_INPUT_CONF_PATH="${CMAKE_CURRENT_SOURCE_DIR}/input.conf"
    BAANDER_QT_VERSION="${BAANDER_QT_VERSION}")
find_package(LayerShellQt QUIET)
if(TARGET LayerShellQt::Interface)
    target_compile_definitions(app PRIVATE BAANDER_QT_HAVE_LAYERSHELLQT=1)
    target_link_libraries(app PRIVATE LayerShellQt::Interface)
    message(STATUS "baander-qt app: LayerShellQt overlay enabled")
else()
    message(STATUS "baander-qt app: LayerShellQt not found; desktop fallback")
endif()
target_link_libraries(app PRIVATE appsupport core playback input typographycore themeplugin screensplugin componentsplugin typographyplugin desktop_themeplugin desktop_componentsplugin desktop_screensplugin desktop_shellplugin desktop desktopauthplugin Qt6::Gui Qt6::Quick Qt6::QuickControls2)
baander_qt_media_deploy_dlls(app)
if(APPLE)
    target_link_libraries(appsupport PRIVATE "-framework CoreGraphics" "-framework CoreFoundation")
endif()
