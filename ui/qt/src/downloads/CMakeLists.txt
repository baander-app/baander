qt_add_library(downloads STATIC
    download_paths.cpp download_paths.h
    download_manifest.cpp download_manifest.h
    offline_progress_queue.cpp offline_progress_queue.h
    transfer_engine.cpp transfer_engine.h
)
target_include_directories(downloads PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(downloads PUBLIC core Qt6::Core Qt6::Network)
