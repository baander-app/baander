cmake_minimum_required(VERSION 3.25)

project(baander-client-jni LANGUAGES C CXX)

set(BAANDER_CLIENT_BUILD_TESTS OFF CACHE BOOL "" FORCE)
# For Audio Core, which goes into the shared library too.
set(CMAKE_POSITION_INDEPENDENT_CODE ON)
add_subdirectory(../../../.. baander-client-core EXCLUDE_FROM_ALL)

add_library(baander-client-jni SHARED
    java.cpp
    library.cpp
    platform.cpp
    player.cpp
)
target_compile_options(baander-client-jni PRIVATE $<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-Wall;-Wextra;-Wpedantic;-Wshadow;-Wconversion>)
target_link_libraries(baander-client-jni PRIVATE baander::client)

if(NOT ANDROID)
    find_package(JNI REQUIRED COMPONENTS JVM)
    target_link_libraries(baander-client-jni PRIVATE JNI::JNI)
endif()

# Everything but JNI_OnLoad is found through RegisterNatives.
if(APPLE)
    target_link_options(baander-client-jni PRIVATE LINKER:-exported_symbol,_JNI_OnLoad)
else()
    target_link_options(baander-client-jni PRIVATE LINKER:--version-script=${CMAKE_CURRENT_SOURCE_DIR}/exports.map)
    set_property(TARGET baander-client-jni APPEND PROPERTY LINK_DEPENDS ${CMAKE_CURRENT_SOURCE_DIR}/exports.map)
endif()
