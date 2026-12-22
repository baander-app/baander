cmake_minimum_required(VERSION 3.25)

project(baander-client-core VERSION 0.1.0 LANGUAGES CXX)

option(BAANDER_CLIENT_BUILD_TESTS "Build the test suite" ON)
option(BAANDER_CLIENT_SANITIZE "Build with the address and undefined-behaviour sanitizers" OFF)

add_library(baander-client STATIC
    src/api/answer.cpp
    src/api/api_client.cpp
    src/api/failure.cpp
    src/api/query.cpp
    src/api/tokens.cpp
    src/auth/device_identity.cpp
    src/auth/dpop_proof.cpp
    src/auth/key_storage.cpp
    src/auth/member_store.cpp
    src/auth/pending_logouts.cpp
    src/auth/session_store.cpp
    src/auth/signature_format.cpp
    src/base/encoding.cpp
    src/base/json.cpp
    src/base/loop.cpp
    src/base/sha256.cpp
    src/base/text.cpp
    src/base/time.cpp
    src/base/timer.cpp
    src/base/url.cpp
    src/base/uuid.cpp
    src/live/families.cpp
    src/live/live_message.cpp
    src/live/live_socket.cpp
    src/live/live_updates.cpp
)
add_library(baander::client ALIAS baander-client)
target_compile_features(baander-client PUBLIC cxx_std_23)
set_target_properties(baander-client PROPERTIES CXX_EXTENSIONS OFF POSITION_INDEPENDENT_CODE ON)
target_include_directories(baander-client PUBLIC include)
target_include_directories(baander-client SYSTEM PRIVATE third_party)
target_compile_options(baander-client PRIVATE
    $<$<CXX_COMPILER_ID:GNU,Clang,AppleClang>:-Wall;-Wextra;-Wpedantic;-Wshadow;-Wconversion>
    $<$<CXX_COMPILER_ID:MSVC>:/W4;/utf-8>)

if(BAANDER_CLIENT_SANITIZE)
    target_compile_options(baander-client PUBLIC -fsanitize=address,undefined -fno-sanitize-recover=all)
    target_link_options(baander-client PUBLIC -fsanitize=address,undefined)
endif()

if(BAANDER_CLIENT_BUILD_TESTS)
    enable_testing()
    add_subdirectory(tests)
endif()
