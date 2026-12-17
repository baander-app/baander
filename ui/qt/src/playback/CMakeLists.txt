qt_add_library(playback STATIC playback.cpp)
target_include_directories(playback PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(playback PUBLIC core Qt6::Core)
