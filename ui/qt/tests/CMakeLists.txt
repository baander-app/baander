qt_add_executable(tst_identity core/tst_identity.cpp)
target_link_libraries(tst_identity PRIVATE core Qt6::Test)
add_test(NAME tst_identity COMMAND tst_identity)

qt_add_executable(tst_dpop_proof core/tst_dpop_proof.cpp)
target_link_libraries(tst_dpop_proof PRIVATE core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_dpop_proof COMMAND tst_dpop_proof)

qt_add_executable(tst_key_storage core/tst_key_storage.cpp)
target_link_libraries(tst_key_storage PRIVATE core Qt6::Test OpenSSL::Crypto)
add_test(NAME tst_key_storage COMMAND tst_key_storage)

qt_add_executable(tst_api_client core/tst_api_client.cpp)
target_link_libraries(tst_api_client PRIVATE core Qt6::Test)
add_test(NAME tst_api_client COMMAND tst_api_client)

qt_add_executable(tst_qml qml/tst_qml.cpp)
target_link_libraries(tst_qml PRIVATE themeplugin componentsplugin Qt6::Quick Qt6::QuickTest)
# tst_qml.cpp imports the static Theme plugin; the import scan would only look for Qt's shared plugins.
set_target_properties(tst_qml PROPERTIES QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_compile_definitions(tst_qml PRIVATE QUICK_TEST_SOURCE_DIR="${CMAKE_CURRENT_SOURCE_DIR}/qml")
add_test(NAME tst_qml COMMAND tst_qml)

set_tests_properties(tst_identity tst_dpop_proof tst_key_storage tst_api_client tst_qml PROPERTIES ENVIRONMENT QT_QPA_PLATFORM=offscreen)
