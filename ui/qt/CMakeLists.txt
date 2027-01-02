cmake_minimum_required(VERSION 3.25)

# The oldest macOS the client runs on, which Info.plist names too. docker/ffmpeg/build-qt-media-native.py has it for the
# media libraries. CMake reads it before the first language.
set(CMAKE_OSX_DEPLOYMENT_TARGET "15.0" CACHE STRING "The oldest macOS the client runs on")

project(baander-qt VERSION 0.1.0 LANGUAGES CXX)
set(BAANDER_QT_VERSION "${PROJECT_VERSION}" CACHE STRING "The version that the client says it has, which a release sets to its own")

set(CMAKE_CXX_STANDARD 26)
set(CMAKE_CXX_STANDARD_REQUIRED ON)

if(APPLE)
    enable_language(OBJCXX)
endif()

find_package(Qt6 6.12 REQUIRED COMPONENTS Core Gui Network WebSockets Qml Quick QuickControls2 Widgets OpenGL Test QuickTest)
find_package(OpenSSL REQUIRED COMPONENTS Crypto)
find_package(PkgConfig QUIET)
if(PkgConfig_FOUND)
    pkg_check_modules(SDL3 QUIET IMPORTED_TARGET sdl3)
endif()
qt_standard_project_setup(REQUIRES 6.12)
# With Qt Widgets the setup turns this on, and it takes ui_mode_store.h for the output of a form.
set(CMAKE_AUTOUIC OFF)
# Each QML module's build output sits under its URI path, where qmllint and the test runner look for it.
set(QT_QML_OUTPUT_DIRECTORY "${CMAKE_BINARY_DIR}/qml")

enable_testing()

include(cmake/BaanderQtMedia.cmake)

# The client core holds the rules this app shares with other clients; its tests run with this app's.
add_subdirectory("${CMAKE_CURRENT_SOURCE_DIR}/../../packages/baander-client-core"
    "${CMAKE_BINARY_DIR}/baander-client-core")

# core and playback stay free of QML so that their Qt Tests run without a scene graph.
add_subdirectory(src/core)
add_subdirectory(src/playback)
add_subdirectory(src/typography)
if(TARGET mpv::libmpv)
    target_link_libraries(playback PUBLIC mpv::libmpv)
    target_compile_definitions(playback PUBLIC BAANDER_QT_HAVE_MPV=1)
endif()
add_subdirectory(src/input)
add_subdirectory(src/desktop)
add_subdirectory(src/platform)
add_subdirectory(src/books)
add_subdirectory(qml/Theme)
add_subdirectory(qml/typography)
add_subdirectory(qml/components)
add_subdirectory(qml/screens)
add_subdirectory(qml/desktop/theme)
add_subdirectory(qml/desktop/components)
add_subdirectory(qml/desktop/screens)
add_subdirectory(qml/desktop/shell)
add_subdirectory(qml/desktop/auth)
add_subdirectory(src/app)
add_subdirectory(tools/qualify)
add_subdirectory(tests)
if(TARGET mpv::libmpv)
    add_executable(tst_mpv_link cmake/tst_mpv_link.cpp)
    target_link_libraries(tst_mpv_link PRIVATE mpv::libmpv)
    add_test(NAME tst_mpv_link COMMAND tst_mpv_link)
    if(WIN32)
        baander_qt_media_deploy_dlls(tst_mpv_link)
    endif()
    if(BAANDER_QT_MEDIA_CHECK_COMMAND)
        add_test(NAME qt_media_check COMMAND ${BAANDER_QT_MEDIA_CHECK_COMMAND})
    endif()
    if(TARGET baander::qt_ffmpeg AND TARGET baander::qt_bac)
        add_executable(tst_qt_media_link cmake/tst_qt_media_link.cpp)
        target_link_libraries(tst_qt_media_link PRIVATE mpv::libmpv baander::qt_ffmpeg baander::qt_bac)
        add_test(NAME tst_qt_media_link COMMAND tst_qt_media_link)
        if(WIN32)
            baander_qt_media_deploy_dlls(tst_qt_media_link)
        endif()
    endif()
endif()
