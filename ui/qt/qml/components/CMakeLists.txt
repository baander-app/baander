qt_add_library(components STATIC)
qt_add_qml_module(components
    URI Baander.Components
    VERSION 1.0
    QML_FILES
        AppShell.qml
        DetailHeader.qml
        FocusButton.qml
        FocusRing.qml
        Focusable.qml
        LetterStrip.qml
        ListState.qml
        MediaGrid.qml
        MediaRow.qml
        MediaTile.qml
        NavigationStack.qml
        OnScreenKeyboard.qml
        Panel.qml
        Prompt.qml
        Rail.qml
        TypeText.qml
)
target_link_libraries(components PUBLIC themeplugin typographyplugin Qt6::Quick)
