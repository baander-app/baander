# The browser view for books as a library of its own, which the app loads with the first book. The app links nothing of Qt
# WebEngine, because the TV mode is the same program and is installed without it.

add_library(books INTERFACE)
target_include_directories(books INTERFACE "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(books INTERFACE Qt6::Core)

option(BAANDER_QT_REQUIRE_BOOKS "Fail configure when the browser view for books cannot be built" OFF)
set(BAANDER_BOOK_ENGINE_DIR "${CMAKE_CURRENT_SOURCE_DIR}/../../../book-view/dist" CACHE PATH "The built page of the engine for books")
find_package(Qt6 QUIET OPTIONAL_COMPONENTS WebEngineQuick WebChannel)
set(reason "")
if(NOT TARGET Qt6::WebEngineQuick OR NOT TARGET Qt6::WebChannel)
    set(reason "Qt WebEngine is not installed")
elseif(NOT EXISTS "${BAANDER_BOOK_ENGINE_DIR}/host.js")
    set(reason "${BAANDER_BOOK_ENGINE_DIR} has no built engine")
endif()
if(reason)
    if(BAANDER_QT_REQUIRE_BOOKS)
        message(FATAL_ERROR "baander-qt books: ${reason}")
    endif()
    message(STATUS "baander-qt books: ${reason}; the app is built without its view for books")
    return()
endif()

add_library(book_view_module MODULE
    book_view_module.h
    file_stream.cpp file_stream.h
    web_view_module.cpp web_view_module.h)
if(UNIX AND NOT APPLE)
    target_sources(book_view_module PRIVATE first_dts.cpp)
endif()
# The app compares the version before it loads the library.
configure_file(book_view_module.json.in "${CMAKE_CURRENT_BINARY_DIR}/book_view_module.json" @ONLY)
target_include_directories(book_view_module PRIVATE "${CMAKE_CURRENT_BINARY_DIR}")
# The app looks for it in its own folder, which is the one of all programs where Windows needs the media libraries beside them.
set(_baander_app_dir "${CMAKE_BINARY_DIR}/src/app")
if(WIN32 AND CMAKE_RUNTIME_OUTPUT_DIRECTORY)
    set(_baander_app_dir "${CMAKE_RUNTIME_OUTPUT_DIRECTORY}")
endif()
set_target_properties(book_view_module PROPERTIES
    AUTOMOC ON
    PREFIX ""
    OUTPUT_NAME "baander-book-view"
    LIBRARY_OUTPUT_DIRECTORY "${_baander_app_dir}")
if(APPLE)
    set_target_properties(book_view_module PROPERTIES SUFFIX ".dylib")
endif()
target_link_libraries(book_view_module PRIVATE books Qt6::Quick Qt6::Qml Qt6::WebEngineQuick Qt6::WebChannel)
set_source_files_properties("${BAANDER_BOOK_ENGINE_DIR}/host.html" PROPERTIES QT_RESOURCE_ALIAS "host.html")
set_source_files_properties("${BAANDER_BOOK_ENGINE_DIR}/host.js" PROPERTIES QT_RESOURCE_ALIAS "host.js")
qt_add_resources(book_view_module "book_view" PREFIX "/baander/books"
    FILES BookWebView.qml connect.js "${BAANDER_BOOK_ENGINE_DIR}/host.html" "${BAANDER_BOOK_ENGINE_DIR}/host.js")
