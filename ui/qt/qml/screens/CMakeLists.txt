qt_add_library(screens STATIC)
qt_add_qml_module(screens
    URI Baander.Screens
    VERSION 1.0
    QML_FILES
        QrCodeView.qml
        SignInScreen.qml
)
target_link_libraries(screens PUBLIC componentsplugin themeplugin Qt6::Quick)
