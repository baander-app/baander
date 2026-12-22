qt_add_library(desktop STATIC
    desktop_server_config.cpp desktop_server_config.h
    desktop_settings.cpp desktop_settings.h
    server_discovery.cpp server_discovery.h
    desktop_error.cpp desktop_error.h
    desktop_auth_store.cpp desktop_auth_store.h
    desktop_auth_controller.cpp desktop_auth_controller.h
    desktop_api.cpp desktop_api.h
    desktop_image_source.cpp desktop_image_source.h
)
target_include_directories(desktop PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(desktop PUBLIC core Qt6::Core Qt6::Network Qt6::Qml)
