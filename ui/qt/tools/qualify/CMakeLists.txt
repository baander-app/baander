qt_add_library(qualifycore STATIC
    qualify.cpp qualify.h
    qualify_clips.cpp qualify_clips.h
    hdr_decode_probes.cpp
    audio_probes.cpp
    input_kiosk_probes.cpp
    system_probes.cpp system_probes.h
    system_probe_factories.h
)
target_include_directories(qualifycore PUBLIC "${CMAKE_CURRENT_SOURCE_DIR}")
target_link_libraries(qualifycore PUBLIC core playback Qt6::Core Qt6::Network)
if(BAANDER_QT_HAVE_FFMPEG)
    target_compile_definitions(qualifycore PRIVATE BAANDER_QT_QUALIFY_HAVE_LIBAV=1)
    target_include_directories(qualifycore PRIVATE "${BAANDER_QT_FFMPEG_INCLUDE_DIR}")
    target_link_libraries(qualifycore PRIVATE ${BAANDER_QT_FFMPEG_LIBRARIES})
endif()

qt_add_library(qualifyui STATIC)
qt_add_qml_module(qualifyui
    URI Baander.Qualify
    VERSION 1.0
    NO_IMPORT_SCAN
    QML_FILES
        qml/QualifyScreen.qml
        qml/QualifyWindow.qml
)
target_link_libraries(qualifyui PUBLIC themeplugin componentsplugin typographyplugin Qt6::Quick)

qt_add_executable(qualify main.cpp)
set_target_properties(qualify PROPERTIES
    OUTPUT_NAME baander-qualify
    QT_QML_MODULE_NO_IMPORT_SCAN TRUE)
target_link_libraries(qualify PRIVATE
    qualifycore qualifyuiplugin themeplugin componentsplugin typographyplugin
    Qt6::Gui Qt6::Quick Qt6::Qml)
