qt_add_library(platform STATIC
    media_player.h
    media_controls.h
    application_menu.cpp application_menu.h
    tray_controller.cpp tray_controller.h
    window_buttons.cpp window_buttons.h
    library_path.cpp library_path.h
    single_instance.cpp single_instance.h
    sleep_inhibitor.cpp sleep_inhibitor.h
    wake_monitor.cpp wake_monitor.h
)
target_include_directories(platform PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(platform PUBLIC Qt6::Core Qt6::Gui Qt6::Network Qt6::Widgets PRIVATE core)

if(APPLE)
    # AppKit includes headers of Apple's SDK that add values of two enumerations, which C++26 forbids.
    set_source_files_properties(media_controls_mac.mm PROPERTIES COMPILE_OPTIONS "-fobjc-arc;-std=gnu++23")
    target_sources(platform PRIVATE media_controls_mac.mm)
    target_link_libraries(platform PRIVATE "-framework AppKit" "-framework MediaPlayer" "-framework IOKit"
        "-framework CoreFoundation")
elseif(WIN32)
    include(CheckIncludeFileCXX)
    check_include_file_cxx(winrt/Windows.Media.h BAANDER_QT_HAVE_CPPWINRT)
    if(BAANDER_QT_HAVE_CPPWINRT)
        target_sources(platform PRIVATE media_controls_win.cpp)
        target_link_libraries(platform PRIVATE runtimeobject ole32 oleaut32 User32)
    else()
        target_sources(platform PRIVATE media_controls_none.cpp)
        message(STATUS "baander-qt platform: C++/WinRT not found; no system media controls")
    endif()
else()
    find_package(Qt6 QUIET OPTIONAL_COMPONENTS DBus)
    if(TARGET Qt6::DBus)
        target_sources(platform PRIVATE mpris_controls.cpp)
        # The headers name D-Bus members.
        target_compile_definitions(platform PUBLIC BAANDER_QT_HAVE_DBUS=1)
        target_link_libraries(platform PUBLIC Qt6::DBus)
    else()
        target_sources(platform PRIVATE media_controls_none.cpp)
        message(STATUS "baander-qt platform: Qt D-Bus not found; no system media controls")
    endif()
endif()
