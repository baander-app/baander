add_executable(baander_client_tests
    main.cpp
    auth/dpop_proof_test.cpp
    auth/signature_format_test.cpp
    base/base_test.cpp
    base/json_test.cpp
    base/loop_test.cpp
    base/url_test.cpp
)
target_link_libraries(baander_client_tests PRIVATE baander::client)
target_include_directories(baander_client_tests PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}")
target_include_directories(baander_client_tests SYSTEM PRIVATE ../third_party)
add_test(NAME baander_client COMMAND baander_client_tests)
