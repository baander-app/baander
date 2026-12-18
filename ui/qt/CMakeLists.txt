cmake_minimum_required(VERSION 3.21)

project(baander-qt VERSION 0.1.0 LANGUAGES CXX)

set(CMAKE_CXX_STANDARD 20)
set(CMAKE_CXX_STANDARD_REQUIRED ON)

find_package(Qt6 6.12 REQUIRED COMPONENTS Core Gui Network Qml Quick Test QuickTest)
find_package(OpenSSL REQUIRED COMPONENTS Crypto)
qt_standard_project_setup(REQUIRES 6.12)
# Each QML module's build output sits under its URI path, where qmllint and the test runner look for it.
set(QT_QML_OUTPUT_DIRECTORY "${CMAKE_BINARY_DIR}/qml")

enable_testing()

# core and playback stay free of QML so that their Qt Tests run without a scene graph.
add_subdirectory(src/core)
add_subdirectory(src/playback)
add_subdirectory(src/input)
add_subdirectory(qml/Theme)
add_subdirectory(qml/components)
add_subdirectory(qml/screens)
add_subdirectory(src/app)
add_subdirectory(tests)
