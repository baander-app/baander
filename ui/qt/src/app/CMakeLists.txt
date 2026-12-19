qt_add_library(appsupport STATIC
    app_controller.cpp app_controller.h
    display_identifier.cpp display_identifier.h
    ui_mode_store.cpp ui_mode_store.h
    playback_adapter.cpp playback_adapter.h
    viewing_bridge.cpp viewing_bridge.h)
target_include_directories(appsupport PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(appsupport PUBLIC core playback input Qt6::Core Qt6::Gui Qt6::Network Qt6::WebSockets)

qt_add_executable(app main.cpp playback_overlay.cpp playback_overlay.h
    desktop_image_provider.cpp desktop_image_provider.h)
set_target_properties(app PROPERTIES OUTPUT_NAME baander)
set_source_files_properties("${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.svg" PROPERTIES QT_RESOURCE_ALIAS app.baander.svg)
qt_add_resources(app "app_icon" PREFIX "/icons" FILES "${CMAKE_CURRENT_LIST_DIR}/../../icons/app.baander.svg")
# Qt's own QML plugins are shared libraries; main.cpp imports the one static plugin itself.
qt_add_qml_module(app URI Baander.App VERSION 1.0 NO_IMPORT_SCAN QML_FILES Main.qml)
target_compile_definitions(app PRIVATE BAANDER_QT_INPUT_CONF_PATH="${CMAKE_CURRENT_SOURCE_DIR}/input.conf")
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
