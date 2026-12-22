add_executable(baander_client_tests
    main.cpp
    api/api_client_test.cpp
    api/failure_test.cpp
    api/query_test.cpp
    api/tokens_test.cpp
    auth/device_identity_test.cpp
    auth/dpop_proof_test.cpp
    auth/key_storage_test.cpp
    auth/member_store_test.cpp
    auth/pending_logouts_test.cpp
    auth/session_store_test.cpp
    auth/signature_format_test.cpp
    base/base_test.cpp
    base/json_test.cpp
    base/loop_test.cpp
    base/url_test.cpp
    live/families_test.cpp
    live/live_message_test.cpp
    live/live_socket_test.cpp
    live/live_updates_test.cpp
)
target_link_libraries(baander_client_tests PRIVATE baander::client)
target_include_directories(baander_client_tests PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}")
target_include_directories(baander_client_tests SYSTEM PRIVATE ../third_party)
target_compile_definitions(baander_client_tests PRIVATE
    BAANDER_REPOSITORY_FIXTURES="${CMAKE_CURRENT_SOURCE_DIR}/../../../tests/Fixtures"
    BAANDER_STORED_ENTRIES="${CMAKE_CURRENT_SOURCE_DIR}/stored"
    # doctest declares the standard streams itself otherwise, and MSVC's string_view needs their definition.
    DOCTEST_CONFIG_USE_STD_HEADERS)
target_compile_options(baander_client_tests PRIVATE $<$<CXX_COMPILER_ID:MSVC>:/utf-8>)
add_test(NAME baander_client COMMAND baander_client_tests)
