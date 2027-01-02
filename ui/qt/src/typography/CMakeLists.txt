qt_add_library(typographycore STATIC
    fonts.cpp fonts.h)
target_include_directories(typographycore PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}/..")
target_link_libraries(typographycore PUBLIC Qt6::Core Qt6::Gui)

set(BAANDER_QT_FONTS_DIR "${CMAKE_CURRENT_SOURCE_DIR}/../../fonts")
set(BAANDER_QT_FONT_FILES
    Geist.woff2
    GeistMono.woff2
    NotoSans.woff2
    NotoSansMono.woff2
    NotoSansThai.woff2
    NotoSansMyanmar.woff2
    NotoSansSC.woff2
    NotoSansTC.woff2
    NotoSansJP.woff2
    NotoSansKR.woff2
)
# The typefaces of simple text in books. The book view alone loads them.
file(GLOB BAANDER_QT_READING_FONTS CONFIGURE_DEPENDS RELATIVE "${BAANDER_QT_FONTS_DIR}" "${BAANDER_QT_FONTS_DIR}/reading/*.woff2")
set(BAANDER_QT_FONT_PATHS "")
foreach(font IN LISTS BAANDER_QT_FONT_FILES BAANDER_QT_READING_FONTS ITEMS reading/typefaces.css)
    set(font_path "${BAANDER_QT_FONTS_DIR}/${font}")
    set_source_files_properties("${font_path}" PROPERTIES QT_RESOURCE_ALIAS "${font}")
    list(APPEND BAANDER_QT_FONT_PATHS "${font_path}")
endforeach()
qt_add_resources(typographycore "fonts"
    PREFIX "/baander/fonts"
    BASE "${BAANDER_QT_FONTS_DIR}"
    FILES ${BAANDER_QT_FONT_PATHS})
