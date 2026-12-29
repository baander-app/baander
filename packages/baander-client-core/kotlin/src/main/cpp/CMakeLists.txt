cmake_minimum_required(VERSION 3.25)

project(baander-client-jni LANGUAGES C CXX)

set(BAANDER_CLIENT_BUILD_TESTS OFF CACHE BOOL "" FORCE)
# For Audio Core, which goes into the shared library too.
set(CMAKE_POSITION_INDEPENDENT_CODE ON)
add_subdirectory(../../../.. baander-client-core EXCLUDE_FROM_ALL)

# No other thread helps with a hash.
set(ARGON2 ../../../../third_party/argon2)
add_library(argon2 STATIC
    ${ARGON2}/src/argon2.c
    ${ARGON2}/src/blake2/blake2b.c
    ${ARGON2}/src/core.c
    ${ARGON2}/src/encoding.c
    ${ARGON2}/src/ref.c
)
target_include_directories(argon2 SYSTEM PUBLIC ${ARGON2}/include)
target_compile_definitions(argon2 PRIVATE ARGON2_NO_THREADS)
# The client's thread waits for the hash, which takes many times longer without optimization.
target_compile_options(argon2 PRIVATE -O2)

add_library(baander-client-jni SHARED
    argon2id.cpp
    java.cpp
    library.cpp
    platform.cpp
    player.cpp
)
target_compile_options(baander-client-jni PRIVATE $<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-Wall;-Wextra;-Wpedantic;-Wshadow;-Wconversion>)
target_link_libraries(baander-client-jni PRIVATE argon2 baander::client)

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
