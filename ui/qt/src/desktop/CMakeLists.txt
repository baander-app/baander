qt_add_library(desktop STATIC
    desktop_server_config.cpp desktop_server_config.h
    desktop_settings.cpp desktop_settings.h
    server_discovery.cpp server_discovery.h
    desktop_error.cpp desktop_error.h
    desktop_auth_store.cpp desktop_auth_store.h
    pending_logouts.cpp pending_logouts.h
    desktop_auth_controller.cpp desktop_auth_controller.h
    desktop_api.cpp desktop_api.h
    desktop_downloads.cpp desktop_downloads.h
    desktop_live.cpp desktop_live.h
    desktop_image_source.cpp desktop_image_source.h
    file_manager.cpp file_manager.h
    desktop_files.cpp desktop_files.h
)
target_include_directories(desktop PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(desktop PUBLIC core downloads Qt6::Core Qt6::Network Qt6::Qml PRIVATE Qt6::Gui)
if(UNIX AND NOT APPLE)
    find_package(Qt6 QUIET OPTIONAL_COMPONENTS DBus)
    if(TARGET Qt6::DBus)
        target_compile_definitions(desktop PRIVATE BAANDER_QT_HAVE_DBUS=1)
        target_link_libraries(desktop PRIVATE Qt6::DBus)
    endif()
endif()
