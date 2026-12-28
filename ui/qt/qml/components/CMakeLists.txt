# The desktop's components contain the same file.
set(server_picture "${CMAKE_CURRENT_SOURCE_DIR}/../pictures/ServerPicture.qml")
set_source_files_properties("${server_picture}" PROPERTIES QT_RESOURCE_ALIAS ServerPicture.qml)

qt_add_library(components STATIC)
qt_add_qml_module(components
    URI Baander.Components
    VERSION 1.0
    QML_FILES
        AppShell.qml
        ArtworkImage.qml
        CastList.qml
        DetailActions.qml
        DetailHeader.qml
        FocusButton.qml
        FocusList.qml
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
        PosterHeader.qml
        Prompt.qml
        Rail.qml
        TileSize.qml
        TypeText.qml
        "${server_picture}"
)
target_link_libraries(components PUBLIC themeplugin typographyplugin Qt6::Quick)
