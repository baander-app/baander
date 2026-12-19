qt_add_library(typography STATIC)
set_source_files_properties(Typography.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
qt_add_qml_module(typography
    URI Baander.Typography
    VERSION 1.0
    QML_FILES
        Typography.qml
)
target_link_libraries(typography PUBLIC Qt6::Quick)
