qt_add_library(desktop STATIC
    desktop_server_config.cpp desktop_server_config.h
    desktop_settings.cpp desktop_settings.h
    desktop_appearance.cpp desktop_appearance.h
    window_placement.cpp window_placement.h
    server_discovery.cpp server_discovery.h
    desktop_auth_controller.cpp desktop_auth_controller.h
    desktop_downloads.cpp desktop_downloads.h
    desktop_live.cpp desktop_live.h
    desktop_client.cpp desktop_client.h
    client_names.h
    client_script.cpp client_script.h
    desktop_image_source.cpp desktop_image_source.h
    file_manager.cpp file_manager.h
    desktop_files.cpp desktop_files.h
)
target_include_directories(desktop PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(desktop PUBLIC core Qt6::Core Qt6::Network Qt6::Qml PRIVATE Qt6::Gui)
if(UNIX AND NOT APPLE)
    find_package(Qt6 QUIET OPTIONAL_COMPONENTS DBus)
    if(TARGET Qt6::DBus)
        target_compile_definitions(desktop PRIVATE BAANDER_QT_HAVE_DBUS=1)
        target_link_libraries(desktop PRIVATE Qt6::DBus)
    endif()
endif()
