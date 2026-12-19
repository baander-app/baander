qt_add_library(input STATIC
    cec_wake.cpp cec_wake.h
    gamepad.cpp gamepad.h
    input_manager.cpp input_manager.h
    key_mapping.cpp key_mapping.h)
target_include_directories(input PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(input PUBLIC Qt6::Gui)
if(TARGET PkgConfig::SDL3)
    target_link_libraries(input PRIVATE PkgConfig::SDL3)
    target_compile_definitions(input PUBLIC BAANDER_QT_HAVE_SDL3=1)
    message(STATUS "baander-qt input: SDL3 gamepad backend enabled")
else()
    message(STATUS "baander-qt input: SDL3 not found; gamepad input disabled")
endif()
