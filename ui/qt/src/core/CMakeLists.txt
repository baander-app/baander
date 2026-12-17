qt_add_library(core STATIC identity.cpp identity.h)
target_include_directories(core PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(core PUBLIC Qt6::Core)
