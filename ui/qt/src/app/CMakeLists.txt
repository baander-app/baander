qt_add_executable(app main.cpp)
set_target_properties(app PROPERTIES OUTPUT_NAME baander)
# Qt's own QML plugins are shared libraries; main.cpp imports the one static plugin itself.
qt_add_qml_module(app URI Baander.App VERSION 1.0 NO_IMPORT_SCAN QML_FILES Main.qml)
target_link_libraries(app PRIVATE core playback input themeplugin Qt6::Gui Qt6::Quick)
